<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Support\Db;

/**
 * Login único com o usuário do ERP (ADR 0006 do Talk, ADR 0643 do ERP).
 *
 * O botão "Entrar pelo Connect ERP" leva a ERP_WEB_URL/ambiente/talk. O ERP confere a senha e o 2FA e a permissão
 * talk.access (dada pelo papel ou liberada no cadastro do usuário) e devolve o navegador a /ambiente/entrar/talk/{código}.
 * Aqui o código vira o funcionário por POST /talk/staff/login (escopo staff.login do token).
 *
 * - O perfil do Talk é achado pelo erp_user_id; se não tiver, pelo e-mail (o supervisor criado no bin/setup.php);
 *   se não existir, nasce sem setor, e o supervisor escolhe o papel e os setores em Equipe e setores.
 * - Perfil desativado no Talk não entra, mesmo com acesso no ERP.
 * - revalidate(): de tempos em tempos pergunta ao ERP se o acesso continua; ERP fora do ar não derruba ninguém.
 */
final class ErpLogin
{
    /** ERP fora do ar: pergunta de novo depois deste tempo (segundos), não a cada pedido. */
    public const RETRY_SECONDS = 120;

    public function __construct(private Db $db, private ?ErpApi $erp, private bool $on, private int $everySeconds = 600, private string $erpWebUrl = '')
    {
    }

    /** Login só pelo ERP? (TALK_LOGIN=erp, o padrão quando há ERP_API_URL e ERP_WEB_URL) */
    public function enabled(): bool
    {
        return $this->on && $this->erp !== null;
    }

    /**
     * Troca o código pelo usuário do Talk.
     * @return array{id:int, name:string}|null null = código inválido/vencido ou sem acesso
     * @throws \RuntimeException ERP fora do ar ou token sem o escopo staff.login
     */
    public function exchange(string $code, ?string $ip = null): ?array
    {
        if (!$this->enabled() || !preg_match('/^[a-f0-9]{64}$/', $code)) {
            return null;
        }
        $r = $this->erp->call('POST', '/talk/staff/login', ['code' => $code]);
        $who = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : null;
        if ($r['status'] !== 200 || $who === null || (int) ($who['id'] ?? 0) <= 0) {
            return null;
        }
        return $this->fromErp($who, $ip);
    }

    /**
     * Login na tela do Talk com o e-mail (ou CPF) e a senha do ERP (ADR 0761 do ERP): o ERP confere senha, 2FA,
     * limite de tentativas e talk.access. A senha só passa por aqui; nada dela fica gravado.
     * Recusa vira DomainError com a mensagem do ERP; 428 = falta o código do autenticador.
     */
    public function passwordLogin(string $login, string $password, ?string $otp, ?string $ip): array
    {
        if (!$this->enabled()) {
            throw new DomainError('Login pelo ERP desligado.', 409);
        }
        try {
            $r = $this->erp->call('POST', '/talk/staff/password-login', array_filter(['login' => trim($login), 'password' => $password,
                'otp' => $otp !== null && trim($otp) !== '' ? trim($otp) : null, 'ip' => $ip], fn ($v) => $v !== null));
        } catch (\ConnectTalk\Erp\ErpError $e) {
            if ($e->status === 403 && str_contains($e->erpMessage, 'escopo')) {
                error_log('[talk] login com senha: ' . $e->getMessage());
                throw new DomainError('O Talk ainda não pode entrar pelo ERP (token sem staff.login). Use o botão Entrar pelo Connect ERP.', 502);
            }
            throw new DomainError($e->erpMessage !== '' ? $e->erpMessage : 'E-mail ou senha inválidos.', in_array($e->status, [401, 403, 428, 429], true) ? $e->status : 401);
        }
        $who = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : null;
        $out = $r['status'] === 200 && $who !== null && (int) ($who['id'] ?? 0) > 0 ? $this->fromErp($who, $ip) : null;
        if ($out === null) {
            throw new DomainError('Seu usuário do ERP não pode entrar no Talk. Fale com o supervisor.', 403);
        }
        return $out;
    }

    /** Liga (ou cria) o perfil do Talk ao funcionário que o ERP devolveu e traz ambientes, foto e chave de sessão. */
    private function fromErp(array $who, ?string $ip): ?array
    {
        $erpId = (int) $who['id'];
        $email = mb_strtolower(trim((string) ($who['email'] ?? '')));
        $name = mb_substr(trim((string) ($who['name'] ?? '')) ?: $email, 0, 100);
        $admin = !empty($who['admin']);

        $r = $this->db->transaction(function () use ($erpId, $email, $name, $ip): ?array {
            $u = $this->db->one('SELECT * FROM talk_users WHERE erp_user_id = ? AND is_bot = 0 LIMIT 1', [$erpId]);
            if (!$u && $email !== '') {
                // só liga pelo e-mail um perfil que ainda não é de outra pessoa do ERP
                $u = $this->db->one('SELECT * FROM talk_users WHERE email = ? AND erp_user_id IS NULL AND is_bot = 0', [$email]);
                if ($u) {
                    $this->db->run('UPDATE talk_users SET erp_user_id = ? WHERE id = ?', [$erpId, (int) $u['id']]);
                    $this->audit((int) $u['id'], 'erp_link', ['erp_user_id' => $erpId], $ip);
                }
            }
            if (!$u) {
                if ($email === '' || $this->db->one('SELECT id FROM talk_users WHERE email = ?', [$email])) {
                    return null; // e-mail já usado por outro perfil ligado a outra conta do ERP: o supervisor resolve
                }
                // senha aleatória que ninguém conhece: com o login pelo ERP ela não é usada
                $id = $this->db->insert('talk_users', [
                    'name' => $name, 'email' => $email, 'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                    'erp_user_id' => $erpId, 'active' => 1,
                ]);
                $this->audit($id, 'erp_first_login', ['erp_user_id' => $erpId], $ip);
                return ['id' => $id, 'name' => $name];
            }
            if ((int) $u['active'] !== 1) {
                return null;
            }
            if ($name !== '' && $name !== $u['name']) {
                $this->db->run('UPDATE talk_users SET name = ? WHERE id = ?', [$name, (int) $u['id']]);
            }
            return ['id' => (int) $u['id'], 'name' => $name ?: (string) $u['name']];
        });
        if ($r !== null && $admin) {
            $this->makeSupervisor((int) $r['id'], $ip);
        }
        if ($r !== null) {
            $r['environments'] = self::environments($who['environments'] ?? null);
            // chave do login para trocar de ambiente sem pedir o login do ERP de novo (ADR 0759 do ERP)
            $r['session_key'] = is_string($who['session_key'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $who['session_key']) ? $who['session_key'] : null;
            if (array_key_exists('photo', $who)) {
                $this->db->run('UPDATE talk_users SET photo_url = ? WHERE id = ?', [self::photo($who['photo'], $this->erpWebUrl), (int) $r['id']]);
            }
        }
        return $r;
    }

    /**
     * Endereço para o navegador entrar em outro ambiente já logado (ADR 0759 do ERP): o ERP confere a chave do login,
     * a permissão e devolve /ambiente/entrar/{ambiente}/{código} no host do ambiente. null = use o link direto do ERP.
     */
    public function handoff(string $key, ?string $sessionKey): ?string
    {
        if ($this->erp === null || $sessionKey === null || !preg_match('/^[a-z][a-z0-9_-]{1,30}$/', $key) || $this->erpWebUrl === '') {
            return null;
        }
        try {
            $r = $this->erp->call('POST', '/talk/staff/handoff', ['session_key' => $sessionKey, 'environment' => $key, 'erp_web_url' => rtrim($this->erpWebUrl, '/')]);
        } catch (\Throwable $e) {
            error_log('[talk] troca de ambiente: ' . $e->getMessage());
            return null;
        }
        $url = (string) ($r['data']['data']['url'] ?? '');
        return $r['status'] === 200 && preg_match('#^https?://[^\s"\'<>]+$#i', $url) && strlen($url) <= 600 ? $url : null;
    }

    /** Só link http(s) vira foto; o resto (ou null) mostra as iniciais. */
    public static function photo(mixed $url, string $erpWebUrl = ''): ?string
    {
        $url = is_string($url) ? trim($url) : '';
        if ($url === '' || strlen($url) > 500 || !preg_match('#^https?://[^\s"\'<>]+$#i', $url)) {
            return null;
        }
        // O ERP monta o link com o endereço por onde o Talk o chamou (no lab, host.docker.internal) ou com o de
        // produção; quem abre a foto é o navegador, então vale o endereço web do ERP (ERP_WEB_URL) com o mesmo caminho.
        $base = rtrim(trim($erpWebUrl), '/');
        if ($base !== '' && preg_match('#^https?://[^/\s]+$#i', $base)) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = parse_url($url, PHP_URL_QUERY);
            $url = $base . ($path !== '' ? $path : '/') . ($query ? '?' . $query : '');
        }
        return strlen($url) <= 500 ? $url : null;
    }

    /**
     * Itens do alternador de sistemas: com a lista do ERP, os ambientes que a pessoa abre (cada link passa pelo
     * /ambiente/{chave} do ERP, que confere a permissão de novo); sem ela, o alternador fixo de antes.
     * @param list<array{key:string,label:string,description:string,href:?string,current:bool}> $fallback
     */
    public static function switcher(array $fallback, ?array $envs, string $erpWebUrl, bool $viaTalk = false): array
    {
        $base = rtrim($erpWebUrl, '/');
        if ($envs === null || $base === '') {
            return $fallback;
        }
        $out = [];
        foreach ($envs as $e) {
            $talk = $e['key'] === 'talk';
            // com a chave do login, o Talk pede ao ERP o código de uso único (/ambiente/{chave} do Talk); sem ela, o link do ERP
            $out[] = ['key' => $e['key'], 'label' => $talk ? 'Connect Talk' : $e['label'], 'description' => $e['description'],
                'href' => $talk ? '/' : ($viaTalk ? '/ambiente/' : $base . '/ambiente/') . $e['key'], 'current' => $talk];
        }
        if (!in_array('talk', array_column($out, 'key'), true)) {
            $out[] = ['key' => 'talk', 'label' => 'Connect Talk', 'description' => 'Atendimento pelo WhatsApp', 'href' => '/', 'current' => true];
        }
        return $out;
    }

    /**
     * Ambientes que o ERP diz que a pessoa abre (ADR 0739 do ERP), para o alternador de sistemas.
     * null = ERP antigo, sem a lista (o Talk mostra o alternador de antes).
     * @return list<array{key:string, label:string, description:string}>|null
     */
    public static function environments(mixed $list): ?array
    {
        if (!is_array($list)) {
            return null;
        }
        $out = [];
        foreach ($list as $e) {
            $key = is_array($e) ? (string) ($e['key'] ?? '') : '';
            if (!preg_match('/^[a-z][a-z0-9_-]{1,30}$/', $key)) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => mb_substr((string) ($e['label'] ?? $key), 0, 60), 'description' => mb_substr((string) ($e['description'] ?? ''), 0, 120)];
        }
        return $out;
    }

    /** Desenvolvedor e Administrador global do ERP (ADR 0739 do ERP) entram como supervisor: veem todos os setores. */
    private function makeSupervisor(int $userId, ?string $ip): void
    {
        if ($this->db->one("SELECT id FROM talk_staff WHERE user_id = ? AND role = 'supervisor'", [$userId])) {
            return;
        }
        $this->db->run("INSERT INTO talk_staff (user_id, sector_id, role) VALUES (?, NULL, 'supervisor')", [$userId]);
        $this->audit($userId, 'erp_admin_supervisor', ['user_id' => $userId], $ip);
    }

    /**
     * A sessão continua valendo? Pergunta ao ERP no máximo a cada $everySeconds (guarda a hora em $lastCheck).
     * false só quando o ERP responde que o acesso acabou; erro de rede mantém a sessão.
     */
    public function revalidate(int $userId, int &$lastCheck, ?int $now = null): bool
    {
        $now ??= time();
        if (!$this->enabled() || $now - $lastCheck < $this->everySeconds) {
            return true;
        }
        $u = $this->db->one('SELECT erp_user_id FROM talk_users WHERE id = ?', [$userId]);
        $erpId = (int) ($u['erp_user_id'] ?? 0);
        if ($erpId <= 0) {
            return false; // com o login pelo ERP, perfil sem conta do ERP não fica dentro
        }
        try {
            $r = $this->erp->call('GET', '/talk/staff/' . $erpId);
        } catch (\Throwable $e) {
            // ERP fora do ar: a pessoa segue dentro e só pergunta de novo daqui a RETRY_SECONDS (1.18.4). Antes, cada clique
            // e cada reconexão do tempo real esperavam o ERP de novo, e o Talk ficava lento enquanto o ERP estava fora.
            error_log('[talk] revalidar login no ERP: ' . $e->getMessage());
            $lastCheck = $now - max(0, $this->everySeconds - self::RETRY_SECONDS);
            return true;
        }
        $lastCheck = $now;
        return $r['status'] === 200 && ($r['data']['data']['active'] ?? false) === true;
    }

    /**
     * Equipe vinda do ERP (1.5.0): GET /talk/staff traz quem tem talk.access. Quem é novo entra sem setor (o supervisor
     * escolhe papel e setores aqui); nome e e-mail seguem o ERP; quem perdeu o acesso no ERP é desativado no Talk.
     * Não reativa quem o supervisor desativou.
     *
     * @return array{added:int, updated:int, deactivated:int, total:int}
     * @throws \RuntimeException ERP fora do ar ou token sem staff.login
     */
    public function syncTeam(?int $actorId = null, ?string $ip = null): array
    {
        if (!$this->enabled()) {
            return ['added' => 0, 'updated' => 0, 'deactivated' => 0, 'total' => 0];
        }
        $r = $this->erp->call('GET', '/talk/staff');
        $list = $r['status'] === 200 && is_array($r['data']['data'] ?? null) ? $r['data']['data'] : null;
        if ($list === null) {
            throw new \RuntimeException('O ERP não devolveu a lista da equipe.');
        }
        return $this->db->transaction(function () use ($list, $actorId, $ip): array {
            $out = ['added' => 0, 'updated' => 0, 'deactivated' => 0, 'total' => count($list)];
            $seen = [];
            foreach ($list as $p) {
                $erpId = (int) ($p['id'] ?? 0);
                $email = mb_strtolower(trim((string) ($p['email'] ?? '')));
                $name = mb_substr(trim((string) ($p['name'] ?? '')) ?: $email, 0, 100);
                if ($erpId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $seen[] = $erpId;
                $promote = !empty($p['admin']);
                $hasPhoto = array_key_exists('photo', $p);
                $photo = self::photo($p['photo'] ?? null, $this->erpWebUrl);
                $u = $this->db->one('SELECT * FROM talk_users WHERE erp_user_id = ? AND is_bot = 0 LIMIT 1', [$erpId])
                    ?? $this->db->one('SELECT * FROM talk_users WHERE email = ? AND erp_user_id IS NULL AND is_bot = 0', [$email]);
                if ($u === null) {
                    if ($this->db->one('SELECT id FROM talk_users WHERE email = ?', [$email])) {
                        continue; // e-mail já usado por outro perfil: o supervisor resolve
                    }
                    $id = $this->db->insert('talk_users', [
                        'name' => $name, 'email' => $email, 'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                        'erp_user_id' => $erpId, 'active' => 1,
                    ]);
                    $this->audit($actorId ?? $id, 'erp_sync_add', ['erp_user_id' => $erpId, 'user_id' => $id], $ip);
                    $promote && $this->makeSupervisor($id, $ip);
                    $hasPhoto && $this->db->run('UPDATE talk_users SET photo_url = ? WHERE id = ?', [$photo, $id]);
                    $out['added']++;
                    continue;
                }
                if ($hasPhoto && ($u['photo_url'] ?? null) !== $photo) {
                    $this->db->run('UPDATE talk_users SET photo_url = ? WHERE id = ?', [$photo, (int) $u['id']]);
                }
                if ($promote) {
                    $this->makeSupervisor((int) $u['id'], $ip);
                }
                $taken = $email !== $u['email'] && $this->db->one('SELECT id FROM talk_users WHERE email = ? AND id <> ?', [$email, (int) $u['id']]);
                if ((int) ($u['erp_user_id'] ?? 0) !== $erpId || $u['name'] !== $name || (!$taken && $u['email'] !== $email)) {
                    $this->db->run('UPDATE talk_users SET erp_user_id = ?, name = ?, email = ? WHERE id = ?',
                        [$erpId, $name, $taken ? $u['email'] : $email, (int) $u['id']]);
                    $out['updated']++;
                }
            }
            $gone = $this->db->all(
                'SELECT id, erp_user_id FROM talk_users WHERE active = 1 AND is_bot = 0 AND erp_user_id IS NOT NULL'
                . ($seen ? ' AND erp_user_id NOT IN (' . implode(',', array_map('intval', $seen)) . ')' : '')
            );
            foreach ($gone as $g) {
                $this->db->run('UPDATE talk_users SET active = 0 WHERE id = ?', [(int) $g['id']]);
                // os atendimentos abertos dela voltam para a fila do setor
                $this->db->run("UPDATE talk_conversations SET assigned_user_id = NULL, status = 'pending', queued_at = NOW() WHERE assigned_user_id = ? AND status = 'open'", [(int) $g['id']]);
                $this->audit($actorId ?? (int) $g['id'], 'erp_sync_off', ['erp_user_id' => (int) $g['erp_user_id'], 'user_id' => (int) $g['id']], $ip);
                $out['deactivated']++;
            }
            return $out;
        });
    }

    private function audit(int $userId, string $action, array $details, ?string $ip): void
    {
        $this->db->insert('talk_audit_log', [
            'user_id' => $userId, 'action' => $action, 'target_type' => 'user', 'target_id' => $userId,
            'details' => json_encode($details, JSON_UNESCAPED_UNICODE), 'ip' => $ip,
        ]);
    }
}
