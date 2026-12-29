<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Support\Db;

/**
 * Limite de tentativas de login (kit de segurança do ERP, seção 7a): 6 erros na mesma conta ou 30 no mesmo IP em
 * 15 minutos bloqueiam novas tentativas até a janela passar. Acerto limpa os erros daquela conta (o IP continua).
 *
 * 1.27.0: e-mail e IP não ficam mais em texto em talk_login_attempts: vão como HMAC-SHA256 com a TALK_KEY
 * ("account:" + e-mail minúsculo, "ip:" + IP). As linhas antigas, em texto, somem sozinhas em 1 dia.
 * hold() trava a conta (GET_LOCK) durante a conferência, para 50 pedidos ao mesmo tempo não passarem todos antes
 * do primeiro erro ser gravado. Só a conta é travada, nunca o IP (o escritório inteiro sai pelo mesmo IP).
 * Banco fora do ar não tranca ninguém: registra no log e segue.
 */
final class LoginGuard
{
    public const WINDOW_MINUTES = 15;
    public const MAX_PER_EMAIL = 6;
    public const MAX_PER_IP = 30;

    public function __construct(private Db $db, private string $key = '')
    {
        $this->key = $key !== '' ? $key : 'connect-talk-login-guard';
    }

    public function blocked(string $email, string $ip): bool
    {
        $w = self::WINDOW_MINUTES;
        try {
            $byEmail = (int) $this->db->one("SELECT COUNT(*) n FROM talk_login_attempts WHERE email = ? AND created_at >= NOW() - INTERVAL $w MINUTE", [$this->account($email)])['n'];
            $byIp = (int) $this->db->one("SELECT COUNT(*) n FROM talk_login_attempts WHERE ip = ? AND created_at >= NOW() - INTERVAL $w MINUTE", [$this->ip($ip)])['n'];
        } catch (\Throwable $e) {
            error_log('[talk] limite de login sem banco: ' . $e->getMessage());
            return false;
        }
        return $byEmail >= self::MAX_PER_EMAIL || $byIp >= self::MAX_PER_IP;
    }

    public function failed(string $email, string $ip): void
    {
        try {
            $this->db->insert('talk_login_attempts', ['email' => $this->account($email), 'ip' => $this->ip($ip)]);
            $this->db->run('DELETE FROM talk_login_attempts WHERE created_at < NOW() - INTERVAL 1 DAY');
        } catch (\Throwable $e) {
            error_log('[talk] limite de login sem banco: ' . $e->getMessage());
        }
    }

    public function succeeded(string $email): void
    {
        try {
            $this->db->run('DELETE FROM talk_login_attempts WHERE email = ?', [$this->account($email)]);
        } catch (\Throwable $e) {
            error_log('[talk] limite de login sem banco: ' . $e->getMessage());
        }
    }

    /**
     * Trava a conta enquanto confere a senha. Devolve a função que solta a trava (chame no finally).
     * Sem trava em 10 s, segue assim mesmo (falha aberta: o contador ainda limita).
     */
    public function hold(string $email): \Closure
    {
        $name = 'talk_login_' . substr($this->account($email), 0, 40);
        try {
            $got = (int) ($this->db->one('SELECT GET_LOCK(?, 10) AS ok', [$name])['ok'] ?? 0) === 1;
        } catch (\Throwable) {
            $got = false;
        }
        return function () use ($name, $got): void {
            if ($got) {
                try {
                    $this->db->one('SELECT RELEASE_LOCK(?) AS ok', [$name]);
                } catch (\Throwable) {
                }
            }
        };
    }

    /** cabe na coluna email (150) e não revela o e-mail */
    public function account(string $email): string
    {
        return hash_hmac('sha256', 'account:' . mb_strtolower(trim($email)), $this->key);
    }

    /** a coluna ip tem 45 caracteres: 40 dígitos do HMAC (160 bits) bastam */
    public function ip(string $ip): string
    {
        return substr(hash_hmac('sha256', 'ip:' . trim($ip), $this->key), 0, 40);
    }

    /**
     * Sessão ainda vale? Cai se o usuário foi desativado ou se a senha mudou depois do login.
     */
    public function sessionValid(int $userId, int $authAt): bool
    {
        $u = $this->db->one('SELECT active, UNIX_TIMESTAMP(password_changed_at) changed FROM talk_users WHERE id = ?', [$userId]);
        return $u && (int) $u['active'] === 1 && ($u['changed'] === null || (int) $u['changed'] <= $authAt);
    }
}
