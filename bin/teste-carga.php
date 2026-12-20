<?php
declare(strict_types=1);

// Teste de carga do Talk (pedido do Djalma em 13/12/2026): "3 pessoas atendendo e 5000 mensagens em 1 hora,
// de umas 1000 pessoas". Responde se o aparelho (Raspberry Pi 4) aguenta e onde aperta.
//
// Roda só na instalação de teste separada (deploy/carga, TALK_CARGA=1), NUNCA na de produção:
//   bash tools/carga/rodar.sh                      faz tudo (sobe, prepara, roda, confere, resume e desliga)
//
// Por partes (dentro da instalação de teste):
//   php bin/teste-carga.php preparar               canal de teste, 3 atendentes e o arquivo /carga/config.json
//   php bin/teste-carga.php rodar [opções]         manda as mensagens pelo webhook e simula os atendentes
//   php bin/teste-carga.php conferir               confere no banco se todas as mensagens foram gravadas
//
// Opções do rodar: --mensagens=5000 --contatos=1000 --minutos=60 --atendentes=3 --pensar=20 (segundos que o atendente
// leva para escrever cada resposta) --nome=normal (nome do resultado em /carga/resultado-NOME.json)
//
// Cenário escolas (pedido do Djalma em 20/12/2026: Connect + 20 escolas, 50 mil interações por dia):
//   preparar --escolas=20 --equipe=2 --grupos=200 --historico-grupos=900000
//     cada escola ganha um número (canal) e um setor só dela, com diretora e secretaria; 200 grupos (turmas e condomínios)
//   rodar --grupos-pct=60 --perfil=escola --observadores=21 --atendentes=43
//     60% das mensagens caem nos grupos (rajadas de recados), o resto em atendimentos (1/3 Connect, 2/3 escolas);
//     perfil escola = o movimento de um dia letivo (7h às 20h, picos na entrada, no almoço e na saída) espremido em
//     --minutos; observadores = quantas pessoas deixam a tela Grupos aberta (uma aba a mais, com o seu tempo real)
//
// Segurança: os clientes têm número de teste (DDD 00, Phone::isTest): o WhatsApp de verdade (TestNumberGuard) e o
// ERP (TestSafeDirectory) recusam esses números, então nada sai do Talk mesmo se apontarem para outro lugar.

const CARGA_DIR = '/carga';
const CARGA_PREFIX = '55009'; // 55 + DDD 00 + 9: número de teste (Phone::TEST_PREFIX + 9)

$cmd = $argv[1] ?? 'ajuda';
$opts = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opts[$m[1]] = $m[2];
    }
}
$dir = getenv('CARGA_DIR') ?: CARGA_DIR;

if ($cmd === 'preparar' || $cmd === 'conferir') {
    if (getenv('TALK_CARGA') !== '1') {
        fwrite(STDERR, "Só na instalação de teste de carga (TALK_CARGA=1, deploy/carga). Nunca na produção.\n");
        exit(1);
    }
    $app = require __DIR__ . '/../bootstrap.php';
    $db = $app['db'];
    if ($cmd === 'preparar') {
        exit(carga_preparar($app, $db, $dir, (int) ($opts['historico'] ?? 0), [
            'escolas' => max(0, (int) ($opts['escolas'] ?? 0)),
            'equipe' => max(1, (int) ($opts['equipe'] ?? 2)),
            'grupos' => max(0, (int) ($opts['grupos'] ?? 0)),
            'historico_grupos' => max(0, (int) ($opts['historico-grupos'] ?? 0)),
        ]));
    }
    exit(carga_conferir($db, $dir));
}
if ($cmd === 'rodar') {
    $cfg = json_decode((string) @file_get_contents("$dir/config.json"), true);
    if (!is_array($cfg)) {
        fwrite(STDERR, "Rode antes: php bin/teste-carga.php preparar\n");
        exit(1);
    }
    $nome = preg_replace('/[^a-z0-9_-]/i', '', (string) ($opts['nome'] ?? 'normal')) ?: 'normal';
    $r = (new CargaRunner($cfg, [
        'nome' => $nome,
        'mensagens' => max(1, (int) ($opts['mensagens'] ?? 5000)),
        'contatos' => max(1, (int) ($opts['contatos'] ?? 1000)),
        'minutos' => max(0.1, (float) ($opts['minutos'] ?? 60)),
        'atendentes' => max(0, min(count($cfg['agents']), (int) ($opts['atendentes'] ?? 3))),
        'pensar' => max(1, (float) ($opts['pensar'] ?? 20)),
        'grupos_pct' => max(0, min(100, (float) ($opts['grupos-pct'] ?? 0))),
        'perfil' => ($opts['perfil'] ?? 'plano') === 'escola' ? 'escola' : 'plano',
        'observadores' => max(0, min(count($cfg['agents']), (int) ($opts['observadores'] ?? 0))),
    ]))->run();
    file_put_contents("$dir/resultado-$nome.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo carga_resumo($r);
    exit(0);
}
fwrite(STDERR, "Uso: php bin/teste-carga.php preparar|rodar|conferir  (veja o topo do arquivo)\n");
exit(1);

// ------------------------------------------------------------------------------------------------ preparar e conferir

function carga_preparar(array $app, $db, string $dir, int $historico, array $x = []): int
{
    $x += ['escolas' => 0, 'equipe' => 2, 'grupos' => 0, 'historico_grupos' => 0];
    // setores como o bin/setup.php cria (Geral recebe tudo; com a Jack desligada, quem pega é a equipe)
    if (!$db->one('SELECT id FROM talk_sectors LIMIT 1')) {
        foreach ([['Financeiro', 'financeiro', '1'], ['Administrativo', 'administrativo', '2'], ['Manutenção', 'manutencao', '3']] as [$n, $k, $menu]) {
            $db->insert('talk_sectors', ['name' => $n, 'jack_key' => $k, 'menu_key' => $menu]);
        }
    }
    if (!$db->one("SELECT id FROM talk_sectors WHERE jack_key = 'geral' OR menu_key = '0'")) {
        $db->insert('talk_sectors', ['name' => 'Geral', 'jack_key' => 'geral', 'menu_key' => '0']);
    }
    $sectors = array_map(static fn ($r) => (int) $r['id'], $db->all('SELECT id FROM talk_sectors WHERE active = 1'));

    // número de QR Code de teste: recebe pelo webhook com o segredo; o motor aponta para lugar nenhum (porta 9)
    $secret = bin2hex(random_bytes(16));
    $cfg = ['instance' => 'carga', 'webhook_secret' => $secret, 'base_url' => 'http://127.0.0.1:9', 'api_key' => 'carga'];
    $ch = $db->one("SELECT id FROM talk_channels WHERE name = 'Carga (teste)'");
    if ($ch) {
        $channelId = (int) $ch['id'];
        $db->run('UPDATE talk_channels SET config_encrypted = ? WHERE id = ?', [$app['crypto']->encrypt($cfg), $channelId]);
    } else {
        $channelId = $db->insert('talk_channels', ['name' => 'Carga (teste)', 'kind' => 'qrcode', 'purpose' => 'attendance',
            'phone' => '5500900000000', 'config_encrypted' => $app['crypto']->encrypt($cfg), 'status' => 'active']);
    }
    $db->run("UPDATE talk_channels SET connection_state = 'connected', is_default = IF(id = ?, 1, 0)", [$channelId]);

    // 3 atendentes (senha nova a cada preparo), atendentes em todos os setores
    $agents = [];
    foreach ([1, 2, 3] as $n) {
        $email = "atendente$n@carga.teste";
        $pass = bin2hex(random_bytes(8));
        $u = $db->one('SELECT id FROM talk_users WHERE email = ?', [$email]);
        if ($u) {
            $id = (int) $u['id'];
            $db->run('UPDATE talk_users SET password_hash = ?, active = 1 WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
        } else {
            $id = $db->insert('talk_users', ['name' => "Atendente $n (carga)", 'email' => $email, 'password_hash' => password_hash($pass, PASSWORD_DEFAULT)]);
        }
        foreach ($sectors as $sid) {
            if (!$db->one('SELECT id FROM talk_staff WHERE user_id = ? AND sector_id = ?', [$id, $sid])) {
                $db->insert('talk_staff', ['user_id' => $id, 'sector_id' => $sid, 'role' => 'agent']);
            }
        }
        $agents[] = ['email' => $email, 'password' => $pass, 'quem' => 'Connect'];
    }
    // Cenário escolas (20/12/2026): cada escola tem o seu número (canal) e o seu setor; só a equipe dela (diretora,
    // secretaria...) vê a fila dela. A Connect continua com o número "Carga (teste)" e a fila do Geral.
    $channels = [['id' => $channelId, 'secret' => $secret, 'quem' => 'Connect']];
    if ($x['escolas'] > 0) {
        // o Geral é a fila que TODOS veem: com escolas, a Connect fica no setor dela, senão a diretora pega cliente da Connect
        $db->run('UPDATE talk_channels SET sector_id = ? WHERE id = ?', [$sectors[0], $channelId]);
    }
    for ($e = 1; $e <= $x['escolas']; $e++) {
        $sname = "Escola $e (carga)";
        $sid = (int) ($db->one('SELECT id FROM talk_sectors WHERE name = ?', [$sname])['id']
            ?? $db->insert('talk_sectors', ['name' => $sname, 'menu_key' => (string) (100 + $e)]));
        $esecret = bin2hex(random_bytes(16));
        $ecfg = ['instance' => "carga-escola-$e", 'webhook_secret' => $esecret, 'base_url' => 'http://127.0.0.1:9', 'api_key' => 'carga'];
        $cname = "Escola $e (teste)";
        $ech = $db->one('SELECT id FROM talk_channels WHERE name = ?', [$cname]);
        if ($ech) {
            $eid = (int) $ech['id'];
            $db->run('UPDATE talk_channels SET config_encrypted = ?, sector_id = ? WHERE id = ?', [$app['crypto']->encrypt($ecfg), $sid, $eid]);
        } else {
            $eid = $db->insert('talk_channels', ['name' => $cname, 'kind' => 'qrcode', 'purpose' => 'attendance', 'sector_id' => $sid,
                'phone' => '55009' . str_pad((string) (90000000 + $e), 8, '0', STR_PAD_LEFT), 'config_encrypted' => $app['crypto']->encrypt($ecfg), 'status' => 'active']);
        }
        $db->run("UPDATE talk_channels SET connection_state = 'connected' WHERE id = ?", [$eid]);
        $channels[] = ['id' => $eid, 'secret' => $esecret, 'quem' => "Escola $e"];
        for ($n = 1; $n <= $x['equipe']; $n++) {
            $email = "escola$e-$n@carga.teste";
            $pass = bin2hex(random_bytes(8));
            $u = $db->one('SELECT id FROM talk_users WHERE email = ?', [$email]);
            if ($u) {
                $id = (int) $u['id'];
                $db->run('UPDATE talk_users SET password_hash = ?, active = 1 WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
            } else {
                $id = $db->insert('talk_users', ['name' => ($n === 1 ? 'Diretora' : 'Secretaria ' . ($n - 1)) . " escola $e (carga)", 'email' => $email,
                    'password_hash' => password_hash($pass, PASSWORD_DEFAULT)]);
            }
            if (!$db->one('SELECT id FROM talk_staff WHERE user_id = ? AND sector_id = ?', [$id, $sid])) {
                $db->insert('talk_staff', ['user_id' => $id, 'sector_id' => $sid, 'role' => 'agent']);
            }
            $agents[] = ['email' => $email, 'password' => $pass, 'quem' => "Escola $e"];
        }
    }
    // grupos (turmas, pais, professores): 90% nos números das escolas, o resto no da Connect; já com nome, para a tela
    // Grupos não perguntar ao motor do WhatsApp (que no teste não existe)
    $groups = [];
    for ($g = 1; $g <= $x['grupos']; $g++) {
        $ch = $x['escolas'] > 0 && $g % 10 !== 0 ? $channels[1 + ($g % $x['escolas'])] : $channels[0];
        $jid = '1203630' . str_pad((string) $g, 11, '0', STR_PAD_LEFT) . '@g.us';
        $db->run('INSERT IGNORE INTO talk_groups (channel_id, jid, name, name_checked_at) VALUES (?, ?, ?, NOW())',
            [$ch['id'], $jid, ($ch['quem'] === 'Connect' ? 'Condomínio' : 'Turma') . " $g (carga)"]);
        $groups[] = ['channel' => $ch['id'], 'jid' => $jid];
    }
    if ($historico > 0) {
        carga_historico($db, $channelId, $historico);
    }
    if ($x['historico_grupos'] > 0 && $groups) {
        carga_historico_grupos($db, $x['historico_grupos']);
    }
    @mkdir($dir, 0775, true);
    $round = 'C' . date('mdHis');
    file_put_contents("$dir/config.json", json_encode([
        'url' => getenv('CARGA_URL') ?: 'http://app', 'channel' => $channelId, 'secret' => $secret, 'round' => $round, 'agents' => $agents,
        'channels' => $channels, 'groups' => $groups,
    ], JSON_PRETTY_PRINT));
    $n = (int) $db->one('SELECT COUNT(*) n FROM talk_messages')['n'];
    $ng = (int) $db->one('SELECT COUNT(*) n FROM talk_group_messages')['n'];
    echo sprintf("Pronto: %d números, %d pessoas na equipe, %d grupos, rodada %s; já no banco: %d mensagens de atendimento e %d de grupo. Arquivo %s/config.json\n",
        count($channels), count($agents), count($groups), $round, $n, $ng, $dir);
    return 0;
}

/** Banco com histórico (conversas encerradas), para as listas não rodarem num banco vazio. */
function carga_historico($db, int $channelId, int $messages): void
{
    $have = (int) $db->one("SELECT COUNT(*) n FROM talk_messages WHERE provider_message_id LIKE 'HIST-%'")['n'];
    $perConv = 8;
    for ($done = $have; $done < $messages;) {
        $db->transaction(function () use ($db, $channelId, $perConv, &$done, $messages): void {
            for ($k = 0; $k < 100 && $done < $messages; $k++) {
                $n = intdiv($done, $perConv) + 1;
                $phone = '55008' . str_pad((string) $n, 8, '0', STR_PAD_LEFT); // DDD 00: número de teste
                $cid = $db->one('SELECT id FROM talk_contacts WHERE phone = ?', [$phone])['id']
                    ?? $db->insert('talk_contacts', ['phone' => $phone, 'name' => "Histórico $n"]);
                $when = date('Y-m-d H:i:s', time() - random_int(2, 180) * 86400);
                $conv = $db->insert('talk_conversations', ['protocol' => 'HIST' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
                    'channel_id' => $channelId, 'contact_id' => $cid, 'status' => 'closed', 'last_message_at' => $when, 'closed_at' => $when]);
                for ($i = 0; $i < $perConv; $i++, $done++) {
                    $db->insert('talk_messages', ['conversation_id' => $conv, 'direction' => $i % 2 ? 'out' : 'in', 'type' => 'text',
                        'body' => 'mensagem antiga de teste ' . $i, 'provider_message_id' => "HIST-$n-$i", 'ack' => 'read', 'created_at' => $when]);
                }
            }
        });
    }
    echo "Histórico: $messages mensagens antigas.\n";
}

/** Mensagens antigas nos grupos (o Pi de verdade junta 30 mil por dia), gravadas em lotes para não demorar horas. */
function carga_historico_grupos($db, int $messages): void
{
    $have = (int) $db->one("SELECT COUNT(*) n FROM talk_group_messages WHERE provider_message_id LIKE 'HISTG-%'")['n'];
    $ids = array_map(static fn ($r) => (int) $r['id'], $db->all('SELECT id FROM talk_groups'));
    $t0 = microtime(true);
    for ($done = $have; $done < $messages;) {
        $vals = [];
        $params = [];
        for ($k = 0; $k < 2000 && $done < $messages; $k++, $done++) {
            $g = $ids[$done % count($ids)];
            $when = date('Y-m-d H:i:s', time() - random_int(3600, 180 * 86400));
            $vals[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($params, $g, 'in', "HISTG-$done", '55008' . str_pad((string) ($done % 3000), 8, '0', STR_PAD_LEFT) . '@s.whatsapp.net',
                'Responsável ' . ($done % 3000), 'text', 'recado antigo de teste na turma ' . $done, $when);
        }
        $db->run('INSERT INTO talk_group_messages (group_id, direction, provider_message_id, sender_jid, sender_name, type, body, created_at) VALUES '
            . implode(',', $vals), $params);
    }
    echo sprintf("Histórico dos grupos: %d mensagens antigas (%.0f s).\n", $messages, microtime(true) - $t0);
}

function carga_conferir($db, string $dir): int
{
    $cfg = json_decode((string) @file_get_contents("$dir/config.json"), true) ?: [];
    $round = (string) ($cfg['round'] ?? '');
    $sent = 0;
    foreach (glob("$dir/resultado-*.json") ?: [] as $f) {
        $r = json_decode((string) file_get_contents($f), true) ?: [];
        if (($r['round'] ?? '') === $round) {
            // todas as que o "WhatsApp" mandou, também as que deram erro ou demoraram demais para responder
            $sent += (int) ($r['webhook']['ok'] ?? 0) + (int) ($r['webhook']['erros'] ?? 0);
        }
    }
    $savedConv = (int) $db->one('SELECT COUNT(*) n FROM talk_messages WHERE provider_message_id LIKE ?', ["$round-%"])['n'];
    $savedGroup = (int) $db->one('SELECT COUNT(*) n FROM talk_group_messages WHERE provider_message_id LIKE ?', ["$round-%"])['n'];
    $saved = $savedConv + $savedGroup;
    $conv = $db->one("SELECT COUNT(*) n, SUM(status = 'pending') fila, SUM(status = 'open') abertas, SUM(status = 'closed') encerradas
                        FROM talk_conversations c JOIN talk_contacts ct ON ct.id = c.contact_id WHERE ct.phone LIKE ?", [CARGA_PREFIX . '%']);
    $events = (int) $db->one('SELECT COUNT(*) n FROM talk_events')['n'];
    $size = $db->one("SELECT ROUND(SUM(data_length + index_length) / 1048576, 1) mb FROM information_schema.tables WHERE table_schema = DATABASE()")['mb'];
    $groupsTotal = (int) $db->one('SELECT COUNT(*) n FROM talk_group_messages')['n'];
    $out = ['round' => $round, 'webhooks_ok' => $sent, 'mensagens_gravadas' => $saved, 'de_atendimento' => $savedConv, 'de_grupo' => $savedGroup,
        'mensagens_de_grupo_no_banco' => $groupsTotal, 'conversas' => (int) $conv['n'],
        'na_fila' => (int) $conv['fila'], 'em_atendimento' => (int) $conv['abertas'], 'encerradas' => (int) $conv['encerradas'],
        'eventos_tempo_real' => $events, 'banco_mb' => (float) $size];
    file_put_contents("$dir/conferencia.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "Conferência no banco: $saved de $sent mensagens enviadas foram gravadas ($savedConv de atendimento, $savedGroup de grupo)"
        . ($saved === $sent ? ' (nenhuma perdida)' : ' (FALTAM ' . ($sent - $saved) . ')') . "\n";
    echo "Conversas: {$out['conversas']} ({$out['na_fila']} na fila, {$out['em_atendimento']} em atendimento, {$out['encerradas']} encerradas)\n";
    echo "Eventos do tempo real na tabela: $events · banco com {$out['banco_mb']} MB\n";
    return $saved === $sent ? 0 : 2;
}

// ------------------------------------------------------------------------------------------------ resumo

function carga_pct(array $v, float $p): ?float
{
    if (!$v) {
        return null;
    }
    sort($v);
    return $v[(int) min(count($v) - 1, floor($p * count($v)))];
}

function carga_stats(array $v): array
{
    return ['n' => count($v), 'p50' => carga_pct($v, .5), 'p95' => carga_pct($v, .95), 'p99' => carga_pct($v, .99), 'max' => $v ? max($v) : null];
}

function carga_resumo(array $r): string
{
    $ms = static fn ($s) => $s === null ? '—' : (($s < 1 ? round($s * 1000) . ' ms' : round($s, 1) . ' s'));
    $line = static fn (string $t, array $s) => sprintf("  %-34s %s (metade até %s, 95%% até %s, pior %s)\n", $t, $s['n'] . 'x', $ms($s['p50']), $ms($s['p95']), $ms($s['max']));
    $o = "\n=== Teste de carga: {$r['nome_rodada']} ===\n";
    $o .= sprintf("Mensagens: %d de %d contatos; o teste durou %.1f min (%.2f mensagens por segundo); atendentes: %d\n",
        $r['webhook']['ok'] + $r['webhook']['erros'], $r['parametros']['contatos'], $r['duracao_s'] / 60, $r['taxa_por_s'], $r['parametros']['atendentes']);
    $o .= $line('Webhook (WhatsApp -> Talk)', $r['webhook']['tempo']);
    if (isset($r['pico_por_s'])) {
        $o .= sprintf("Minuto mais forte: %.1f mensagens por segundo\n", $r['pico_por_s']);
    }
    $o .= $line('Mensagem aparecer na tela (SSE)', $r['sse']['atraso']);
    if (!empty($r['grupos']['webhooks_ok'])) {
        $o .= sprintf("Grupos: %d mensagens recebidas; %d pessoas com a tela Grupos aberta\n", $r['grupos']['webhooks_ok'], $r['grupos']['observadores']);
        $o .= $line('Mensagem de grupo aparecer na tela', $r['grupos']['atraso_na_tela']);
    }
    $o .= $line('Telas e ações dos atendentes', $r['api']['tempo']);
    foreach ($r['api']['por_tipo'] as $t => $s) {
        $o .= $line("   - $t", $s);
    }
    $o .= sprintf("Erros: webhook %d, telas %d, tempo real caiu %d vezes. Atendimentos: %d aceitos, %d respostas, %d encerrados.\n",
        $r['webhook']['erros'], $r['api']['erros'], $r['sse']['quedas'], $r['atendentes']['aceitos'], $r['atendentes']['respostas'], $r['atendentes']['encerrados']);
    $o .= "Veredito: {$r['veredito']}\n";
    return $o;
}

// ------------------------------------------------------------------------------------------------ o teste

/**
 * Um processo só, com curl_multi: o "WhatsApp" manda os webhooks no horário marcado (sem esperar a resposta do
 * anterior, como a Evolution) e cada atendente se comporta como a tela Atendimentos (app.js): tempo real aberto
 * (/events), a cada evento recarrega "Meus" + fila + a conversa aberta, sino a cada 15 s, e atende a fila.
 */
final class CargaRunner
{
    private \CurlMultiHandle $mh;
    /** @var array<int, array{kind:string, t0:float, cb:?callable, buf:string, agent:?int, label:string}> */
    private array $req = [];
    private array $sentAt = [];
    private array $webhookT = [];
    private int $webhookErr = 0;
    private int $webhookOk = 0;
    private array $sseDelay = [];
    private array $sseSeen = [];
    private int $sseDrops = 0;
    private array $apiT = [];
    private array $apiByType = [];
    private int $apiErr = 0;
    private array $apiErrSamples = [];
    private array $agents = [];
    private array $observers = [];
    private array $groupDelay = [];
    private array $groupSeen = [];
    private int $groupOk = 0;
    private array $done = ['accept' => 0, 'reply' => 0, 'close' => 0];
    private array $timeline = [];
    private float $start;

    public function __construct(private array $cfg, private array $p)
    {
        $this->mh = curl_multi_init();
        curl_multi_setopt($this->mh, CURLMOPT_MAX_HOST_CONNECTIONS, 400);
    }

    public function run(): array
    {
        $url = rtrim($this->cfg['url'], '/');
        // 1) atendentes entram (como o app: e-mail e senha -> token; sem CSRF)
        for ($i = 0; $i < $this->p['atendentes']; $i++) {
            $this->agents[$i] = ['token' => $this->login($i), 'last' => 0, 'sse' => null, 'sseBuf' => '', 'refreshAt' => null, 'inflight' => 0,
                'pending' => [], 'current' => null, 'step' => 'idle', 'stepAt' => 0.0, 'replies' => 0,
                // cada navegador abriu numa hora: o sino de 15 em 15 s não bate em todos no mesmo instante
                'notifAt' => mt_rand(0, 15000) / 1000, 'busy' => false];
        }
        // tela Grupos aberta (outra aba das mesmas pessoas: uma escola, uma pessoa)
        for ($j = 0; $j < $this->p['observadores']; $j++) {
            $i = $this->observerAgent($j);
            $this->observers[$j] = ['agent' => $i, 'token' => $this->agents[$i]['token'] ?? $this->login($i), 'last' => 0, 'sse' => null, 'sseBuf' => '',
                'refreshAt' => null, 'current' => null, 'inflight' => 0];
        }
        // 2) horário de cada mensagem: cada contato começa num momento e manda as seguintes com intervalos de 1 a 3 min
        $plan = $this->schedule();
        $duration = $this->p['minutos'] * 60;
        $this->start = microtime(true);
        foreach (array_keys($this->agents) as $i) {
            $this->openSse($i);
        }
        foreach (array_keys($this->observers) as $j) {
            $this->openSse($j, true);
        }
        $next = 0;
        $lastTick = 0.0;
        $endAt = null;
        while (true) {
            $now = microtime(true) - $this->start;
            // mensagens que já deviam ter saído
            while ($next < count($plan) && $plan[$next][0] <= $now) {
                if ($plan[$next][1] === 'g') {
                    $this->sendGroupWebhook($next, $plan[$next][2], $plan[$next][3]);
                } else {
                    $this->sendWebhook($next, $plan[$next][2], $plan[$next][3]);
                }
                $next++;
            }
            foreach (array_keys($this->agents) as $i) {
                $this->agentTick($i, $now);
            }
            foreach (array_keys($this->observers) as $j) {
                $this->observerTick($j, $now);
            }
            if ($now - $lastTick >= 10) {
                $lastTick = $now;
                $this->timeline[] = ['t' => (int) $now, 'enviadas' => $next, 'em_voo' => count($this->req)];
                fprintf(STDERR, "[%5ds] %d/%d mensagens, webhook p95 %s, tela p95 %s, erros %d/%d\n", $now, $next, count($plan),
                    self::fmt(carga_pct(array_slice($this->webhookT, -500), .95)), self::fmt(carga_pct(array_slice($this->apiT, -300), .95)), $this->webhookErr, $this->apiErr);
            }
            if ($next >= count($plan) && $endAt === null) {
                $endAt = $now + 30; // 30 s para os últimos eventos chegarem às telas
            }
            if ($endAt !== null && $now >= $endAt) {
                break;
            }
            $this->pump(0.05);
        }
        $total = microtime(true) - $this->start;
        // fecha o que sobrou aberto (streams)
        foreach ($this->req as $id => $r) {
            curl_multi_remove_handle($this->mh, $r['h']);
        }
        $ok = $this->webhookOk;
        $res = [
            'nome_rodada' => sprintf('%d mensagens (%d%% em grupos), %d contatos, %.0f min (%s), %d na equipe, %d com Grupos aberto', $this->p['mensagens'],
                $this->p['grupos_pct'], $this->p['contatos'], $this->p['minutos'], $this->p['perfil'] === 'escola' ? 'dia letivo' : 'ritmo constante',
                $this->p['atendentes'], $this->p['observadores']),
            'round' => $this->cfg['round'], 'parametros' => $this->p, 'duracao_s' => round($total, 1),
            'taxa_por_s' => round($this->p['mensagens'] / max(1, $duration), 2),
            'webhook' => ['ok' => $ok, 'erros' => $this->webhookErr, 'tempo' => carga_stats($this->webhookT)],
            'sse' => ['atraso' => carga_stats($this->sseDelay), 'quedas' => $this->sseDrops, 'mensagens_vistas' => count($this->sseSeen),
                'mensagens_de_atendimento' => $ok - $this->groupOk],
            'grupos' => ['webhooks_ok' => $this->groupOk, 'atraso_na_tela' => carga_stats($this->groupDelay), 'vistas_na_tela' => count($this->groupSeen),
                'observadores' => count($this->observers)],
            'pico_por_s' => $this->peakRate($plan),
            'api' => ['tempo' => carga_stats($this->apiT), 'erros' => $this->apiErr, 'exemplos_erro' => array_slice($this->apiErrSamples, 0, 10),
                'por_tipo' => array_map(static fn ($v) => carga_stats($v), $this->apiByType)],
            'atendentes' => ['aceitos' => $this->done['accept'], 'respostas' => $this->done['reply'], 'encerrados' => $this->done['close']],
            'linha_do_tempo' => $this->timeline,
        ];
        $res['veredito'] = self::verdict($res);
        return $res;
    }

    private static function fmt(?float $s): string
    {
        return $s === null ? '—' : ($s < 1 ? round($s * 1000) . 'ms' : round($s, 1) . 's');
    }

    /** Aguenta = nada perdido, webhook rápido, a mensagem aparece em poucos segundos e as telas respondem. */
    private static function verdict(array $r): string
    {
        $wh = $r['webhook']['tempo']['p95'] ?? 99;
        $sse = $r['sse']['atraso']['p95'] ?? 99;
        $api = $r['api']['tempo']['p95'] ?? 99;
        $errRate = ($r['webhook']['erros'] + $r['api']['erros']) / max(1, $r['webhook']['ok'] + $r['webhook']['erros'] + $r['api']['tempo']['n']);
        if ($r['sse']['mensagens_vistas'] < ($r['sse']['mensagens_de_atendimento'] ?? $r['webhook']['ok'])) {
            return 'NÃO AGUENTA nessas condições (mensagens que não apareceram na tela)';
        }
        if ($r['webhook']['erros'] === 0 && $errRate < 0.001 && $wh < 1 && $sse < 4 && $api < 1.5) {
            return 'AGUENTA com folga';
        }
        if ($r['webhook']['erros'] === 0 && $errRate < 0.01 && $wh < 3 && $sse < 10 && $api < 4) {
            return 'AGUENTA, mas no limite (telas e tempo real ficam lentos)';
        }
        return 'NÃO AGUENTA nessas condições';
    }

    /**
     * Horário de cada mensagem: [segundo, 'c', contato, n-ésima do contato] ou [segundo, 'g', grupo, quem escreveu].
     * @return list<array{float, string, int, int}>
     */
    private function schedule(): array
    {
        mt_srand(20261213);
        $rnd = static fn () => mt_rand() / mt_getrandmax();
        $dur = $this->p['minutos'] * 60;
        $n = $this->p['mensagens'];
        $groups = count($this->cfg['groups'] ?? []);
        $ng = $groups > 0 ? (int) round($n * $this->p['grupos_pct'] / 100) : 0;
        $nc = $n - $ng;
        $plan = [];
        if ($nc > 0) {
            $c = min($this->p['contatos'], $nc);
            $per = array_fill(1, $c, intdiv($nc, $c));
            for ($k = 1; $k <= $nc % $c; $k++) {
                $per[$k]++;
            }
            foreach ($per as $contact => $count) {
                // começa em algum momento do teste; as próximas vêm a cada 1 a 3 min (proporcional se o teste for curto)
                $gap = min(120.0, $dur / max(1, $count) / 2);
                $t = $rnd() * max(1.0, $dur - $gap * ($count - 1));
                for ($k = 0; $k < $count; $k++) {
                    $plan[] = [min($t, $dur), 'c', $contact, $k];
                    $t += $gap * (0.5 + $rnd());
                }
            }
        }
        // grupos: rajadas (a professora manda um recado e 3 a 25 pais respondem em seguida, no mesmo grupo)
        for ($left = $ng; $left > 0;) {
            $burst = min($left, mt_rand(3, 25));
            $g = mt_rand(0, $groups - 1);
            $t = $rnd() * $dur;
            for ($k = 0; $k < $burst; $k++) {
                $plan[] = [min($t + $k * 0.001, $dur), 'g', $g, mt_rand(1, 40)];
            }
            $left -= $burst;
        }
        usort($plan, static fn ($a, $b) => $a[0] <=> $b[0]);
        // a ordem fica; o horário segue o ritmo pedido: constante (a taxa média fica a pedida) ou o de um dia letivo
        foreach ($plan as $i => &$row) {
            $row[0] = $this->profileTime(($i + 0.5) / max(1, count($plan))) * $dur;
        }
        return $plan;
    }

    /** Dia letivo, das 7h às 20h: % das mensagens em cada hora (entrada, almoço e saída mais fortes). Soma 100. */
    private const DIA_LETIVO = [10, 9, 7, 7, 8, 11, 8, 7, 7, 7, 9, 6, 4];

    /** Fração do dia (0 a 1) em que sai a mensagem que está na fração $q da fila. */
    private function profileTime(float $q): float
    {
        if ($this->p['perfil'] !== 'escola') {
            return $q;
        }
        $w = self::DIA_LETIVO;
        $acc = 0.0;
        foreach ($w as $h => $pct) {
            $f = $pct / 100;
            if ($q <= $acc + $f || $h === count($w) - 1) {
                return ($h + min(1.0, ($q - $acc) / $f)) / count($w);
            }
            $acc += $f;
        }
        return $q;
    }

    /** Maior taxa num minuto do teste (mensagens por segundo). */
    private function peakRate(array $plan): float
    {
        $per = [];
        foreach ($plan as $row) {
            $m = (int) floor($row[0] / 60);
            $per[$m] = ($per[$m] ?? 0) + 1;
        }
        return $per ? round(max($per) / 60, 2) : 0.0;
    }

    /** Número (canal) de cada contato: 1 em cada 3 fala com a Connect, os outros com uma das escolas. */
    private function channelOf(int $contact): array
    {
        $chs = $this->cfg['channels'] ?? [['id' => $this->cfg['channel'], 'secret' => $this->cfg['secret']]];
        if (count($chs) === 1 || $contact % 3 === 0) {
            return $chs[0];
        }
        return $chs[1 + ($contact % (count($chs) - 1))];
    }

    private function postWebhook(int $seq, array $ch, string $body, bool $group): void
    {
        $this->sentAt[$seq] = microtime(true);
        $this->http('POST', rtrim($this->cfg['url'], '/') . '/webhook/' . $ch['id'], $body,
            ['Content-Type: application/json', 'X-Talk-Secret: ' . $ch['secret']], 'webhook', null, function (int $code, string $out, float $t) use ($group): void {
                if ($code === 200) {
                    $this->webhookOk++;
                    $this->groupOk += $group ? 1 : 0;
                    $this->webhookT[] = $t;
                } else {
                    $this->webhookErr++;
                    $this->apiErrSamples[] = ($group ? 'webhook grupo ' : 'webhook ') . "$code " . substr($out, 0, 120);
                }
            }, 30);
    }

    private function sendWebhook(int $seq, int $contact, int $k): void
    {
        $phone = CARGA_PREFIX . str_pad((string) $contact, 8, '0', STR_PAD_LEFT);
        $id = $this->cfg['round'] . '-' . $this->p['nome'] . '-' . $seq; // único por rodada e por parte (o Talk ignora id repetido)
        $texts = ['bom dia, preciso da segunda via do boleto', 'o elevador do bloco B parou', 'qual o horário da assembleia?',
            'tem vazamento na garagem', 'obrigado', 'pode me mandar o protocolo?', 'a taxa deste mês veio errada', 'ok'];
        $body = json_encode(['event' => 'messages.upsert', 'instance' => 'carga', 'data' => [
            'key' => ['remoteJid' => "$phone@s.whatsapp.net", 'fromMe' => false, 'id' => $id],
            'pushName' => "Cliente Carga $contact", 'messageType' => 'conversation', 'messageTimestamp' => time(),
            'message' => ['conversation' => $texts[($contact + $k) % count($texts)] . " #m$seq"],
        ]], JSON_UNESCAPED_UNICODE);
        $this->postWebhook($seq, $this->channelOf($contact), $body, false);
    }

    /** Mensagem num grupo, como a Evolution manda (remoteJid do grupo + participant de quem escreveu). */
    private function sendGroupWebhook(int $seq, int $g, int $who): void
    {
        $grp = $this->cfg['groups'][$g];
        $ch = null;
        foreach ($this->cfg['channels'] as $c) {
            if ((int) $c['id'] === (int) $grp['channel']) {
                $ch = $c;
            }
        }
        $phone = '55007' . str_pad((string) ($g * 100 + $who), 8, '0', STR_PAD_LEFT); // DDD 00: número de teste
        $texts = ['Bom dia, amanhã tem aula normal?', 'Obrigada, professora!', 'Qual o material da prova?', 'Meu filho vai faltar hoje',
            'Recebido 👍', 'A reunião de pais é que horas?', 'Bom dia a todos', 'Alguém achou um casaco azul?'];
        $body = json_encode(['event' => 'messages.upsert', 'instance' => 'carga', 'data' => [
            'key' => ['remoteJid' => $grp['jid'], 'fromMe' => false, 'id' => $this->cfg['round'] . '-' . $this->p['nome'] . '-' . $seq,
                'participant' => "$phone@s.whatsapp.net"],
            'pushName' => "Responsável $who", 'messageType' => 'conversation', 'messageTimestamp' => time(),
            'message' => ['conversation' => $texts[($g + $who + $seq) % count($texts)] . " #g$seq"],
        ]], JSON_UNESCAPED_UNICODE);
        $this->postWebhook($seq, $ch ?? $this->cfg['channels'][0], $body, true);
    }

    private function login(int $i): string
    {
        $a = $this->cfg['agents'][$i];
        $r = $this->sync('POST', rtrim($this->cfg['url'], '/') . '/api/app/login',
            ['email' => $a['email'], 'password' => $a['password'], 'device' => 'carga', 'platform' => 'web']);
        if (empty($r['token'])) {
            throw new \RuntimeException("Atendente {$a['email']} não entrou: " . json_encode($r));
        }
        return $r['token'];
    }

    /** Quem deixa a tela Grupos aberta: a 1ª pessoa de cada lugar (Connect, escola 1, escola 2...). */
    private function observerAgent(int $j): int
    {
        $first = [];
        foreach ($this->cfg['agents'] as $i => $a) {
            $first[$a['quem'] ?? 'Connect'] ??= $i;
        }
        $first = array_values($first);
        return $first[$j % count($first)];
    }

    /** Tela Grupos (groups.js): a cada group.message, 400 ms depois, recarrega a lista e o grupo aberto. */
    private function observerTick(int $j, float $now): void
    {
        $o = &$this->observers[$j];
        if ($o['sse'] === null) {
            $this->openSse($j, true);
        }
        if ($o['refreshAt'] === null || $now < $o['refreshAt'] || $o['inflight'] > 2) {
            return;
        }
        $o['refreshAt'] = null;
        // a lista mostra a última mensagem de cada grupo: conta como "apareceu na tela" também
        $this->obsApi($j, '/api/groups', 'grupos: lista', function (string $out): void {
            foreach (json_decode($out, true)['items'] ?? [] as $it) {
                $this->groupSaw((string) ($it['preview'] ?? ''));
            }
        });
        if ($o['current'] !== null) {
            $this->obsApi($j, '/api/groups/' . $o['current'] . '/messages', 'grupos: conversa', function (string $out): void {
                $items = json_decode($out, true)['items'] ?? [];
                foreach ($items as $it) {
                    $this->groupSaw((string) ($it['body'] ?? ''));
                }
            });
        }
    }

    private function groupSaw(string $text): void
    {
        if (preg_match('/#g(\d+)$/', $text, $m)) {
            $seq = (int) $m[1];
            if (isset($this->sentAt[$seq]) && !isset($this->groupSeen[$seq])) {
                $this->groupSeen[$seq] = true;
                $this->groupDelay[] = microtime(true) - $this->sentAt[$seq];
            }
        }
    }

    private function obsApi(int $j, string $path, string $label, ?callable $cb = null): void
    {
        $this->observers[$j]['inflight']++;
        $this->http('GET', rtrim($this->cfg['url'], '/') . $path, null,
            ['Authorization: Bearer ' . $this->observers[$j]['token'], 'Accept: application/json'], $label, null,
            function (int $code, string $out, float $t) use ($j, $label, $cb): void {
                $this->observers[$j]['inflight']--;
                $this->apiT[] = $t;
                $this->apiByType[$label][] = $t;
                if ($code !== 200) {
                    $this->apiErr++;
                    $this->apiErrSamples[] = "$label $code " . substr($out, 0, 160);
                } elseif ($cb) {
                    $cb($out);
                }
            }, 30);
    }

    // ---------------------------------------------------------------- atendentes

    private function agentTick(int $i, float $now): void
    {
        $a = &$this->agents[$i];
        if ($a['sse'] === null) {
            $this->openSse($i);
        }
        // a tela recarrega 150 ms depois do último evento (app.js scheduleRefresh); o navegador abre até ~6 conexões
        if ($a['refreshAt'] !== null && $now >= $a['refreshAt'] && $a['inflight'] < 5) {
            $a['refreshAt'] = null;
            $this->refresh($i);
        }
        if ($now >= $a['notifAt']) { // sino (topbar.js: a cada 15 s)
            $a['notifAt'] = $now + 15;
            $this->api($i, 'GET', '/api/notifications', null, 'sino');
        }
        if ($a['busy'] || $now < $a['stepAt']) {
            return;
        }
        switch ($a['step']) {
            case 'idle': // pega o mais antigo da fila que a tela mostra
                $pick = $a['pending'] ? array_pop($a['pending']) : null;
                if ($pick === null) {
                    $a['stepAt'] = $now + 3;
                    if ($a['refreshAt'] === null && $a['inflight'] === 0) {
                        $a['refreshAt'] = $now;
                    }
                    return;
                }
                $a['busy'] = true;
                $this->api($i, 'POST', "/api/conversations/$pick/accept", [], 'aceitar', function (int $code) use ($i, $pick): void {
                    $a = &$this->agents[$i];
                    $a['busy'] = false;
                    if ($code === 200) {
                        $this->done['accept']++;
                        $a['current'] = $pick;
                        $a['replies'] = 0;
                        $a['step'] = 'reply';
                        $a['stepAt'] = microtime(true) - $this->start + $this->p['pensar'];
                        $this->api($i, 'GET', "/api/conversations/$pick", null, 'abrir conversa');
                        $this->api($i, 'POST', "/api/conversations/$pick/read", [], 'marcar lida');
                    }
                    // 4xx: outro atendente pegou antes; tenta o próximo na volta
                }, true);
                return;
            case 'reply':
                $a['busy'] = true;
                $conv = $a['current'];
                $this->api($i, 'POST', "/api/conversations/$conv/reply", ['text' => 'Olá! Aqui é da Connect (teste de carga). Já estou vendo para você.', 'sign' => true],
                    'responder', function (int $code) use ($i): void {
                        $a = &$this->agents[$i];
                        $a['busy'] = false;
                        if ($code === 200) {
                            $this->done['reply']++;
                        }
                        $a['replies']++;
                        $a['step'] = $a['replies'] >= 2 ? 'close' : 'reply';
                        $a['stepAt'] = microtime(true) - $this->start + $this->p['pensar'];
                    }, true);
                return;
            case 'close':
                $a['busy'] = true;
                $conv = $a['current'];
                $this->api($i, 'POST', "/api/conversations/$conv/close", [], 'encerrar', function (int $code) use ($i): void {
                    $a = &$this->agents[$i];
                    $a['busy'] = false;
                    if ($code === 200) {
                        $this->done['close']++;
                    }
                    $a['current'] = null;
                    $a['step'] = 'idle';
                    $a['stepAt'] = microtime(true) - $this->start + 2;
                }, true);
                return;
        }
    }

    /** O que a tela Atendimentos (aba Meus) busca a cada evento: Meus, a fila em cima e a conversa aberta. */
    private function refresh(int $i): void
    {
        $this->api($i, 'GET', '/api/conversations?tab=mine&sector=&tag=', null, 'lista Meus');
        $this->api($i, 'GET', '/api/conversations?tab=pending&sector=&tag=', null, 'lista da fila', function (int $code, string $out) use ($i): void {
            $rows = $code === 200 ? (json_decode($out, true) ?: []) : [];
            // a lista vem do mais recente para o mais antigo; o atendente pega o de baixo (esperando há mais tempo)
            $this->agents[$i]['pending'] = array_map(static fn ($r) => (int) $r['id'], $rows);
        });
        if ($this->agents[$i]['current'] !== null) {
            $this->api($i, 'GET', '/api/conversations/' . $this->agents[$i]['current'], null, 'abrir conversa');
        }
    }

    private function openSse(int $i, bool $obs = false): void
    {
        if ($obs) {
            $a = &$this->observers[$i];
        } else {
            $a = &$this->agents[$i];
        }
        $h = curl_init(rtrim($this->cfg['url'], '/') . '/events');
        $headers = ['Authorization: Bearer ' . $a['token'], 'Accept: text/event-stream'];
        if ($a['last'] > 0) {
            $headers[] = 'Last-Event-ID: ' . $a['last'];
        }
        curl_setopt_array($h, [CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_WRITEFUNCTION => function ($h, string $chunk) use ($i, $obs): int {
                $obs ? $this->obsChunk($i, $chunk) : $this->sseChunk($i, $chunk);
                return strlen($chunk);
            }]);
        $a['sse'] = (int) $h;
        $this->req[(int) $h] = ['h' => $h, 'kind' => 'sse', 't0' => microtime(true), 'cb' => null, 'agent' => $i, 'label' => 'sse', 'obs' => $obs];
        curl_multi_add_handle($this->mh, $h);
    }

    private function sseChunk(int $i, string $chunk): void
    {
        $a = &$this->agents[$i];
        $a['sseBuf'] .= $chunk;
        while (($p = strpos($a['sseBuf'], "\n\n")) !== false) {
            $block = substr($a['sseBuf'], 0, $p);
            $a['sseBuf'] = substr($a['sseBuf'], $p + 2);
            $type = null;
            $data = '';
            foreach (explode("\n", $block) as $l) {
                if (str_starts_with($l, 'id:')) {
                    $a['last'] = (int) trim(substr($l, 3));
                } elseif (str_starts_with($l, 'event:')) {
                    $type = trim(substr($l, 6));
                } elseif (str_starts_with($l, 'data:')) {
                    $data .= substr($l, 5);
                }
            }
            if ($type === null || $type === 'ping') {
                continue;
            }
            $d = json_decode(trim($data), true) ?: [];
            if ($type === 'message.created' && ($d['direction'] ?? '') === 'in' && preg_match('/#m(\d+)$/', (string) ($d['body'] ?? ''), $m)) {
                $seq = (int) $m[1];
                if (isset($this->sentAt[$seq]) && !isset($this->sseSeen[$seq])) {
                    $this->sseSeen[$seq] = true; // conta o primeiro atendente que viu (todos veem o Geral)
                    $this->sseDelay[] = microtime(true) - $this->sentAt[$seq];
                }
            }
            if (in_array($type, ['conversation.created', 'conversation.updated', 'conversation.transferred', 'message.created', 'message.ack', 'message.media', 'message.updated'], true)) {
                $a['refreshAt'] = microtime(true) - $this->start + 0.15;
            }
        }
    }

    /** Tempo real da aba Grupos: só group.message interessa (segue o grupo com movimento, como quem clica nele). */
    private function obsChunk(int $j, string $chunk): void
    {
        $o = &$this->observers[$j];
        $o['sseBuf'] .= $chunk;
        while (($p = strpos($o['sseBuf'], "\n\n")) !== false) {
            $block = substr($o['sseBuf'], 0, $p);
            $o['sseBuf'] = substr($o['sseBuf'], $p + 2);
            $type = null;
            $data = '';
            foreach (explode("\n", $block) as $l) {
                if (str_starts_with($l, 'id:')) {
                    $o['last'] = (int) trim(substr($l, 3));
                } elseif (str_starts_with($l, 'event:')) {
                    $type = trim(substr($l, 6));
                } elseif (str_starts_with($l, 'data:')) {
                    $data .= substr($l, 5);
                }
            }
            if ($type !== 'group.message') {
                continue;
            }
            $d = json_decode(trim($data), true) ?: [];
            if (!empty($d['group_id'])) {
                $o['current'] = (int) $d['group_id'];
            }
            $o['refreshAt'] = microtime(true) - $this->start + 0.4;
        }
    }

    // ---------------------------------------------------------------- HTTP

    private function api(int $i, string $method, string $path, ?array $body, string $label, ?callable $cb = null, bool $action = false): void
    {
        $this->agents[$i]['inflight']++;
        $this->http($method, rtrim($this->cfg['url'], '/') . $path, $body === null ? null : json_encode($body),
            ['Authorization: Bearer ' . $this->agents[$i]['token'], 'Content-Type: application/json', 'Accept: application/json'], $label, $i,
            function (int $code, string $out, float $t) use ($i, $label, $cb, $action): void {
                $this->agents[$i]['inflight']--;
                $this->apiT[] = $t;
                $this->apiByType[$label][] = $t;
                // aceitar uma conversa que outro já pegou (409/422) é normal com 3 pessoas na mesma fila
                if ($code >= 500 || $code === 0 || ($code >= 400 && !$action)) {
                    $this->apiErr++;
                    $this->apiErrSamples[] = "$label $code " . substr($out, 0, 160);
                }
                if ($cb) {
                    $cb($code, $out, $t);
                }
            }, 30);
    }

    private function http(string $method, string $url, ?string $body, array $headers, string $label, ?int $agent, callable $cb, int $timeout): void
    {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10]);
        if ($body !== null) {
            curl_setopt($h, CURLOPT_POSTFIELDS, $body);
        }
        $this->req[(int) $h] = ['h' => $h, 'kind' => 'http', 't0' => microtime(true), 'cb' => $cb, 'agent' => $agent, 'label' => $label];
        curl_multi_add_handle($this->mh, $h);
    }

    /** Uma chamada fora do laço (login). */
    private function sync(string $method, string $url, array $body): array
    {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body)]);
        $out = (string) curl_exec($h);
        return json_decode($out, true) ?: ['erro' => curl_getinfo($h, CURLINFO_HTTP_CODE) . ' ' . substr($out, 0, 200)];
    }

    private function pump(float $wait): void
    {
        curl_multi_exec($this->mh, $running);
        curl_multi_select($this->mh, $wait);
        curl_multi_exec($this->mh, $running);
        while ($info = curl_multi_info_read($this->mh)) {
            $h = $info['handle'];
            $r = $this->req[(int) $h] ?? null;
            unset($this->req[(int) $h]);
            curl_multi_remove_handle($this->mh, $h);
            if ($r === null) {
                continue;
            }
            $t = microtime(true) - $r['t0'];
            if ($r['kind'] === 'sse') {
                // o stream fecha sozinho a cada ~25 s (normal); antes disso ou com erro, é queda
                $code = curl_getinfo($h, CURLINFO_HTTP_CODE);
                if ($code !== 200 || $t < 20) {
                    $this->sseDrops++;
                    $this->apiErrSamples[] = "sse $code depois de " . round($t, 1) . 's ' . curl_error($h);
                }
                if (!empty($r['obs'])) {
                    $this->observers[$r['agent']]['sse'] = null;
                    continue;
                }
                $this->agents[$r['agent']]['sse'] = null; // reconecta no próximo giro (o EventSource espera 2 s; aqui na hora)
                continue;
            }
            $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
            ($r['cb'])($code, (string) curl_multi_getcontent($h), $t);
        }
    }
}
