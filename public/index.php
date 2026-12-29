<?php
declare(strict_types=1);

/**
 * Front controller do Connect Talk (aplicação própria, hospedada separada do ERP).
 * Fala com o ERP só por API REST (ver docs/api-erp.md).
 */

use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Service\DomainError;

$app = require __DIR__ . '/../bootstrap.php';
$env = $app['env'];
$isLab = $env('APP_ENV') === 'lab';

// Atrás do proxy de produção (Caddy no docker-compose): HTTPS e IP do cliente vêm dos cabeçalhos.
// Só vale com TRUST_PROXY=1 (senão qualquer um forjaria o IP e driblaria o limite de tentativas de login).
// 1.27.0 (kit de segurança do ERP, 7a): o IP é o primeiro, lido da direita, que não é de proxy confiável
// (TRUSTED_PROXIES; vazio = rede interna do Docker). Antes valia o primeiro do cabeçalho, que o próprio navegador escreve.
if ($env('TRUST_PROXY') === '1') {
    $trusted = \ConnectTalk\Support\ClientIp::parseList((string) $env('TRUSTED_PROXIES', ''));
    $fromProxy = \ConnectTalk\Support\ClientIp::inAny((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $trusted ?: ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7']);
    if ($fromProxy && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        $_SERVER['HTTPS'] = 'on';
    }
    $_SERVER['REMOTE_ADDR'] = \ConnectTalk\Support\ClientIp::resolve((string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), $trusted);
}

// verificação de saúde (Docker e monitoramento): banco respondendo e worker vivo; sem sessão
if (rtrim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $hb = $app['db']->one("SELECT TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age FROM talk_settings WHERE name = 'worker_heartbeat'");
        $age = $hb ? (int) $hb['age'] : null;
        echo json_encode(['ok' => true, 'version' => \ConnectTalk\Support\Version::NUMBER, 'db' => 'ok', 'worker' => ['ok' => $age !== null && $age <= 90, 'seconds_since' => $age]]);
    } catch (\Throwable) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'db' => 'erro']);
    }
    exit;
}

// 1.27.0 (kit de segurança do ERP, 16 e 18): o Talk é todo privado (nada indexado) e só a própria tela usa o microfone
header('X-Robots-Tag: noindex, nofollow');
header('Permissions-Policy: camera=(), microphone=(self), geolocation=(), payment=(), usb=()');
$path0 = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/') ?: '/';
// trava contra robôs: ferramentas de ataque, robôs de IA e sondagem (wp-login.php, .env...) antes de qualquer rota
$blockedBy = $app['bot_guard']->screen($path0, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
if ($blockedBy !== null) {
    http_response_code($blockedBy[0]);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $blockedBy[0] === 404 ? 'Não encontrado' : 'Acesso negado';
    exit;
}

// 1.18.7: em produção com HTTPS, o navegador passa a usar só HTTPS neste domínio (HSTS), também atrás do túnel
if (!$isLab && !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000');
}
$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/') ?: '/';

// App do Talk no celular (docs/app-movel.md): Authorization: Bearer tka_… no lugar do cookie, só na API, no tempo real
// e nos arquivos. Sem sessão PHP: $_SESSION vira só a memória deste pedido, e o CSRF não se aplica (não há cookie).
$appToken = null;
$authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($authHeader === '' && function_exists('getallheaders')) {
    $authHeader = (string) (array_change_key_case(getallheaders())['authorization'] ?? '');
}
if (preg_match('/^Bearer\s+(\S+)$/', $authHeader, $bm)
    && (str_starts_with($path, '/api/') || $path === '/events' || str_starts_with($path, '/media/'))) {
    $appToken = $app['app_tokens']->authenticate($bm[1]);
    if ($appToken === null) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Entre de novo no app.']);
        exit;
    }
    $_SESSION = ['user_id' => $appToken['user_id'], 'user_name' => $appToken['name'], 'auth_at' => $appToken['created_at'],
        'erp_checked_at' => $appToken['erp_checked_at'], 'csrf' => bin2hex(random_bytes(16))];
} else {
    session_name('talk_session');
    session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']), 'samesite' => 'Lax']);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
}

// excesso de pedidos (5 min): por pessoa/aparelho quando logado, por IP sem login; webhooks, saúde e tempo real ficam fora
$tooMany = $app['bot_guard']->rate($path, $method, (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
    $appToken !== null ? 't:' . $appToken['id'] : (!empty($_SESSION['user_id']) ? 'u:' . (int) $_SESSION['user_id'] : null));
if ($tooMany !== null) {
    http_response_code(429);
    header('Retry-After: ' . $tooMany[2]);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Muitos pedidos em pouco tempo. Aguarde alguns minutos.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$json = static function ($data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};
// envio acima do post_max_size: o PHP descarta o corpo inteiro (sem $_POST/$_FILES); avisa em vez de "sessão expirada"
if ($method === 'POST' && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
    && str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data')) {
    $json(['error' => 'Arquivo maior que 16 MB.'], 413);
}
$body = static fn (): array => json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
// sessão vale enquanto o usuário está ativo e a senha não mudou depois do login
$sessionOk = static function () use ($app, $appToken): bool {
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $checked = (int) ($_SESSION['erp_checked_at'] ?? 0);
    $before = $checked;
    $erpOk = $app['erp_login']->revalidate((int) $_SESSION['user_id'], $checked); // tirou talk.access no ERP: sai em minutos
    $_SESSION['erp_checked_at'] = $checked;
    if ($appToken !== null) {
        if (!$erpOk) {
            $app['app_tokens']->revoke($appToken['id']);
            return false;
        }
        if ($checked !== $before) {
            $app['app_tokens']->saveErpCheck($appToken['id'], $checked);
        }
        return $app['login']->sessionValid((int) $_SESSION['user_id'], (int) ($_SESSION['auth_at'] ?? 0));
    }
    if (!$erpOk || !$app['login']->sessionValid((int) $_SESSION['user_id'], (int) ($_SESSION['auth_at'] ?? 0))) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        return false;
    }
    return true;
};
$user = static function () use ($app, $json, $sessionOk) {
    if (!$sessionOk()) {
        $json(['error' => 'Faça login.'], 401);
    }
    return $app['staff']->find((int) $_SESSION['user_id']);
};
$csrf = static function () use ($json, $appToken): void {
    if ($appToken !== null) {
        return; // app: token no cabeçalho, sem cookie, então não há CSRF
    }
    $t = $_SERVER['HTTP_X_CSRF'] ?? $_POST['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf'], (string) $t)) {
        $json(['error' => 'Sessão expirada, recarregue a página.'], 403); // 419 não existe no Apache (vira 500)
    }
};
// arquivo enviado pelo formulário (campo "file"): [conteúdo, mime declarado, nome]
$upload = static function () use ($json): array {
    $f = $_FILES['file'] ?? null;
    if (!$f || is_array($f['error'])) {
        $json(['error' => 'Escolha um arquivo.'], 422);
    }
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        $json(['error' => 'Arquivo maior que 16 MB.'], 422);
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        $json(['error' => 'Falha no envio do arquivo.'], 422);
    }
    return [(string) file_get_contents($f['tmp_name']), (string) $f['type'], (string) $f['name']];
};
// endereço que abre o app no celular (connecttalk://entrar); muda só se o app for publicado com outro
define('APP_SCHEME', preg_match('/^[a-z][a-z0-9+.-]{2,30}$/', (string) $env('APP_SCHEME', '')) ? (string) $env('APP_SCHEME') : 'connecttalk');
// versão dos arquivos de tela: muda a cada atualização, e o navegador não fica com CSS/JS velho
define('TALK_ASSET_V', (string) max(array_map('filemtime', array_merge([__FILE__], glob(__DIR__ . '/assets/*.css') ?: [], glob(__DIR__ . '/assets/*.js') ?: []))));
$view = static function (string $name, array $vars = []) use ($app): never {
    $vars['csrf'] ??= $_SESSION['csrf'];
    // o menu lateral mostra "Conexão WhatsApp" só para o supervisor
    $sm = !empty($_SESSION['user_id']) ? $app['staff']->find((int) $_SESSION['user_id']) : null;
    $vars['isSupervisor'] = $sm !== null && $sm->supervisor;
    $vars['canBulk'] = $sm !== null && ($sm->supervisor || $sm->managerSectors);
    $vars['roleLabel'] = $sm === null ? '' : ($sm->supervisor ? 'Supervisor' : ($sm->managerSectors ? 'Gerente de setor' : 'Atendente'));
    $me = $sm !== null ? $app['db']->one('SELECT email, photo_url FROM talk_users WHERE id = ?', [$sm->userId]) : null;
    $vars['userEmail'] = (string) ($me['email'] ?? '');
    $vars['userPhoto'] = $me['photo_url'] ?? null; // foto do perfil no ERP (ADR 0739 do ERP)
    $vars['systems'] = \ConnectTalk\Service\ErpLogin::switcher($app['systems'], $_SESSION['erp_envs'] ?? null, (string) $app['env']('ERP_WEB_URL', ''), !empty($_SESSION['erp_session_key']));
    $vars['jackOn'] = $app['jack']->mode() !== 'off'; // 1.5.0: Jack desligada some de todas as telas
    $vars['erpLoginOn'] = $app['erp_login']->enabled(); // login pelo ERP: sem senha do Talk (Trocar senha some)
    if ($name === 'login') {
        $_SESSION['login_form_at'] = microtime(true); // prova de pessoa: hora em que a tela de entrada abriu (1.27.0)
    }
    extract($vars);
    header('Content-Type: text/html; charset=utf-8');
    // 1.18.7: segunda barreira contra script injetado (ex.: texto malicioso vindo do WhatsApp). Só roda JS dos nossos
    // arquivos; estilo inline fica liberado (cores das etiquetas); imagens https para a foto do perfil vinda do ERP.
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob: https:; media-src 'self' blob:; connect-src 'self'; font-src 'self' data:; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
    header('Referrer-Policy: same-origin');
    require __DIR__ . "/../views/$name.php";
    exit;
};
// no laboratório o envio é instantâneo: processa a fila ao final da requisição
if ($isLab) {
    register_shutdown_function(static function () use ($app): void {
        try {
            $app['conversations']->triage();
            $app['schedules']->runDue();
            $app['campaigns']->runDue();
            $app['worker']->runOnce();
            $app['worker']->fetchMedia();
            $app['groups']->syncErp();
            if ($app['push_on']) {
                $app['push']->run();
            }
        } catch (\Throwable $e) {
            error_log('[talk] worker: ' . $e->getMessage());
        }
    });
}

try {
    // conta que não existe também confere um hash (de uma senha que ninguém sabe), para o tempo de resposta não
    // revelar quem tem conta (kit de segurança do ERP, 6)
    $dummyHash = '$2y$10$D.v7hNSLnY9YTESgtEwtFuYt6gzCr9c3uJvuSXXczwMUQ6xn6gplm';
    // ---------------------------------------------------------------- webhooks (sem login)
    if (preg_match('#^/webhook/(\d+)$#', $path, $m)) {
        $channel = (int) $m[1];
        if ($method === 'GET') {
            $gw = $app['gateways']->forChannel($channel);
            $gw = $gw instanceof \ConnectTalk\Gateway\TestNumberGuard ? $gw->inner() : $gw;
            $challenge = $gw instanceof CloudApiGateway ? $gw->verifySubscription($_GET) : null;
            http_response_code($challenge === null ? 403 : 200);
            echo $challenge ?? 'forbidden';
            exit;
        }
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $r = $app['webhook']->handle($channel, (string) file_get_contents('php://input'), $headers);
        $json(['processed' => $r['processed']], $r['status']);
    }

    // ---------------------------------------------------------------- app do Talk no celular (docs/app-movel.md)
    // Como o app entra: GET /api/app/config diz se é pelo ERP ou por senha.
    if ($path === '/api/app/config' && $method === 'GET') {
        $json(['name' => 'Connect Talk', 'login' => $app['erp_login']->enabled() ? 'erp' : 'senha', 'scheme' => APP_SCHEME]);
    }
    // Login pelo ERP: o app abre /app/entrar?state=… no navegador do sistema; daqui vai ao ERP, que devolve a
    // /ambiente/entrar/talk/{código}; lá o Talk manda o navegador de volta ao app (connecttalk://entrar?code=…&state=…).
    if ($path === '/app/entrar' && $method === 'GET') {
        $state = (string) ($_GET['state'] ?? '');
        if (!$app['erp_login']->enabled() || !\ConnectTalk\Service\AppTokens::validState($state)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Abra o login pelo app do Connect Talk.';
            exit;
        }
        $_SESSION['app_state'] = $state;
        header('Cache-Control: no-store, private');
        header('Location: ' . $app['erp_web_url'] . '/ambiente/talk');
        exit;
    }
    // o app troca o código de uso único pelo token do aparelho
    if ($path === '/api/app/token' && $method === 'POST') {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($app['login']->blocked('app-code', $ip)) {
            $json(['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.'], 429);
        }
        $in = $body();
        $r = $app['app_tokens']->redeem((string) ($in['code'] ?? ''), (string) ($in['state'] ?? ''),
            (string) ($in['device'] ?? ''), (string) ($in['platform'] ?? ''));
        if ($r === null) {
            $app['login']->failed('app-code', $ip);
            $json(['error' => 'O login venceu. Tente entrar de novo.'], 401);
        }
        $json(['token' => $r['token'], 'user' => ['id' => $r['user_id'], 'name' => $app['db']->one('SELECT name FROM talk_users WHERE id = ?', [$r['user_id']])['name'] ?? '']]);
    }
    // laboratório e TALK_LOGIN=senha: e-mail e senha do Talk direto no app
    if ($path === '/api/app/login' && $method === 'POST') {
        if ($app['erp_login']->enabled()) {
            $json(['error' => 'Entre pelo Connect ERP.'], 409);
        }
        $in = $body();
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($app['login']->blocked($email, $ip)) {
            $json(['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.'], 429);
        }
        $release = $app['login']->hold($email);
        register_shutdown_function($release);
        $pass = (string) ($in['password'] ?? '');
        $u = mb_strlen($pass) <= 40 ? $app['db']->one('SELECT * FROM talk_users WHERE email = ? AND active = 1 AND is_bot = 0', [$email]) : null;
        $ok = password_verify($pass, $u['password_hash'] ?? $dummyHash);
        if (!$u || !$ok) {
            $app['login']->failed($email, $ip);
            $json(['error' => 'Credenciais inválidas. Confira os dados e tente novamente.'], 401);
        }
        $app['login']->succeeded($email);
        $token = $app['app_tokens']->issue((int) $u['id'], (string) ($in['device'] ?? ''), (string) ($in['platform'] ?? ''));
        $json(['token' => $token, 'user' => ['id' => (int) $u['id'], 'name' => $u['name']]]);
    }

    // ---------------------------------------------------------------- login
    // Prova de pessoa (kit de segurança do ERP, 18): campo armadilha site_url escondido e tempo mínimo de 1,5 s desde
    // que a tela abriu. Envio sem a hora marcada (robô que posta direto) também é recusado.
    $humanCheck = static function (): bool {
        $at = $_SESSION['login_form_at'] ?? null;
        unset($_SESSION['login_form_at']);
        $trap = $_POST['site_url'] ?? '';
        return is_string($trap) && $trap === '' && is_float($at) && microtime(true) - $at >= 1.5;
    };
    // sessão do Talk para quem o ERP liberou (pelo código de /ambiente/talk ou pela senha do ERP na tela do Talk)
    $erpSession = static function (array $who): never {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $who['id'];
        $_SESSION['user_name'] = $who['name'];
        $_SESSION['auth_at'] = time();
        $_SESSION['erp_checked_at'] = time();
        $_SESSION['erp_envs'] = $who['environments'] ?? null; // alternador: só os ambientes que a pessoa abre no ERP
        $_SESSION['erp_session_key'] = $who['session_key'] ?? null; // troca de ambiente sem pedir o login do ERP de novo
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        header('Location: /');
        exit;
    };
    // Login pelo ERP (ADR 0006): o ERP confere senha, 2FA e talk.access e devolve o código de uso único para cá.
    if (preg_match('#^/ambiente/entrar/talk/([a-f0-9]{64})$#', $path, $m) && $method === 'GET') {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer'); // o código está na URL
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!$app['erp_login']->enabled()) {
            header('Location: /login');
            exit;
        }
        if ($app['login']->blocked('erp-sso', $ip)) {
            http_response_code(429);
            $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.', 'isLab' => $isLab, 'erpLogin' => $app['erp_web_url'] . '/ambiente/talk']);
        }
        try {
            $who = $app['erp_login']->exchange($m[1], $ip);
        } catch (\Throwable $e) {
            error_log('[talk] login pelo ERP: ' . $e->getMessage());
            http_response_code(502);
            $view('login', ['error' => 'Não foi possível falar com o Connect ERP agora. Tente de novo em instantes.', 'isLab' => $isLab, 'erpLogin' => $app['erp_web_url'] . '/ambiente/talk']);
        }
        if ($who === null) {
            $app['login']->failed('erp-sso', $ip);
            http_response_code(403);
            $view('login', ['error' => 'Seu usuário do ERP não tem acesso ao Talk, ou o link venceu. Peça a permissão "Atendimento por WhatsApp" ao administrador e entre de novo.',
                'isLab' => $isLab, 'erpLogin' => $app['erp_web_url'] . '/ambiente/talk']);
        }
        // login começado pelo app: o navegador do celular volta ao app com um código de uso único, sem sessão na web
        if (!empty($_SESSION['app_state'])) {
            $state = (string) $_SESSION['app_state'];
            unset($_SESSION['app_state']);
            $code = $app['app_tokens']->issueLoginCode((int) $who['id'], $state);
            header('Location: ' . APP_SCHEME . '://entrar?code=' . $code . '&state=' . rawurlencode($state));
            exit;
        }
        $erpSession($who);
    }
    if ($path === '/login' && $app['erp_login']->enabled()) {
        // e-mail (ou CPF) e senha do ERP, conferidos pelo ERP (ADR 0761 do ERP), ou o botão "Entrar pelo Connect ERP"
        $erpVars = ['isLab' => $isLab, 'erpLogin' => $app['erp_web_url'] . '/ambiente/talk', 'erpPassword' => true];
        if ($method === 'POST') {
            $csrf();
            $login = mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 160);
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if (!$humanCheck()) {
                http_response_code(400);
                $view('login', ['error' => 'Não deu para confirmar o envio. Confira os dados e clique em Entrar de novo.', 'email' => $login] + $erpVars);
            }
            $release = $app['login']->hold($login); // 50 pedidos juntos na mesma conta não passam todos antes do 1º erro
            if ($app['login']->blocked(mb_strtolower($login), $ip)) {
                $release();
                http_response_code(429);
                $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.', 'email' => $login] + $erpVars);
            }
            register_shutdown_function($release);
            try {
                $who = $app['erp_login']->passwordLogin($login, (string) ($_POST['password'] ?? ''), (string) ($_POST['otp'] ?? ''), $ip);
            } catch (DomainError $e) {
                if ($e->getCode() !== 428) {
                    $app['login']->failed(mb_strtolower($login), $ip);
                }
                http_response_code($e->getCode() === 428 ? 200 : 401);
                $view('login', ['error' => $e->getMessage(), 'email' => $login, 'askOtp' => $e->getCode() === 428] + $erpVars);
            } catch (\Throwable $e) {
                error_log('[talk] login com senha: ' . $e->getMessage());
                http_response_code(502);
                $view('login', ['error' => 'Não foi possível falar com o Connect ERP agora. Tente de novo em instantes.', 'email' => $login] + $erpVars);
            }
            $app['login']->succeeded(mb_strtolower($login));
            $erpSession($who);
        }
        $view('login', ['error' => null] + $erpVars);
    }
    if ($path === '/login') {
        if ($method === 'POST') {
            $csrf();
            $email = mb_strtolower(mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 160));
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if (!$humanCheck()) {
                http_response_code(400);
                $view('login', ['error' => 'Não deu para confirmar o envio. Confira os dados e clique em Entrar de novo.', 'isLab' => $isLab]);
            }
            $release = $app['login']->hold($email);
            register_shutdown_function($release);
            if ($app['login']->blocked($email, $ip)) {
                http_response_code(429);
                $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.', 'isLab' => $isLab]);
            }
            $pass = (string) ($_POST['password'] ?? '');
            $u = mb_strlen($pass) <= 40 ? $app['db']->one('SELECT * FROM talk_users WHERE email = ? AND active = 1 AND is_bot = 0', [$email]) : null; // a Jack não entra
            $ok = password_verify($pass, $u['password_hash'] ?? $dummyHash);
            if ($u && $ok) {
                $app['login']->succeeded($email);
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $u['id'];
                $_SESSION['user_name'] = $u['name'];
                $_SESSION['auth_at'] = time();
                header('Location: /');
                exit;
            }
            $app['login']->failed($email, $ip);
            $view('login', ['error' => 'Credenciais inválidas. Confira os dados e tente novamente.', 'isLab' => $isLab]);
        }
        $view('login', ['error' => null, 'isLab' => $isLab]);
    }
    if ($path === '/logout' && $method === 'POST') {
        $csrf();
        session_destroy();
        header('Location: /login');
        exit;
    }
    // troca de ambiente pelo alternador (ADR 0759 do ERP): o ERP emite o código de uso único e o navegador entra já logado
    if (preg_match('#^/ambiente/([a-z][a-z0-9_-]{1,30})$#', $path, $m) && $method === 'GET') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $url = $app['erp_login']->handoff($m[1], $_SESSION['erp_session_key'] ?? null);
        header('Location: ' . ($url ?? rtrim((string) $app['env']('ERP_WEB_URL', ''), '/') . '/ambiente/' . $m[1]));
        exit;
    }
    // a página inicial é a Fila de atendimento (pedido do Djalma, 22/11/2026); Atendimentos fica em
    // /atendimentos. Links antigos com parâmetros (/?c=ID do chamado no SAC, /?aba=, /?abrir=) seguem abrindo Atendimentos.
    if ($path === '/' && ($_SERVER['QUERY_STRING'] ?? '') === '') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('queue', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/' || $path === '/atendimentos') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('inbox', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/grupos') { // grupos do WhatsApp: acompanhar e responder, fora da fila (1.12.0)
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('groups', ['isLab' => $isLab, 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/contatos') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('contacts', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/agendamentos') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('schedules', ['isLab' => $isLab, 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/envios') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $me = $app['staff']->find((int) $_SESSION['user_id']);
        if (!$me->supervisor && !$me->managerSectors) {
            header('Location: /');
            exit;
        }
        $view('campaigns', ['isLab' => $isLab, 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/configuracoes') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        if (!$app['staff']->find((int) $_SESSION['user_id'])->supervisor) {
            header('Location: /');
            exit;
        }
        $view('settings', ['isLab' => $isLab, 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/equipe') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        if (!$app['staff']->find((int) $_SESSION['user_id'])->supervisor) {
            header('Location: /');
            exit;
        }
        $view('team', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/conexoes') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        if (!$app['staff']->find((int) $_SESSION['user_id'])->supervisor) {
            header('Location: /');
            exit;
        }
        $view('channels', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/painel') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('reports', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/servico' && $app['jack']->mode() === 'off') {
        header('Location: /');
        exit;
    }
    if ($path === '/servico') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $me = $app['staff']->find((int) $_SESSION['user_id']);
        if (!$me->supervisor && !$me->managerSectors) {
            header('Location: /');
            exit;
        }
        $view('service', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }
    if ($path === '/fila') {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $view('queue', ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
    }

    // ---------------------------------------------------------------- tempo real
    if ($path === '/events') {
        $me = $user();
        session_write_close(); // não travar a sessão enquanto o stream está aberto
        $app['queue']->touch($me->userId); // presença: conectado = online (o stream reconecta a cada ~25 s)
        $last = (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['last'] ?? 0);
        if ($last === 0) {
            $last = (int) ($app['db']->one('SELECT COALESCE(MAX(id),0) m FROM talk_events')['m']);
        }
        // laboratório: sem worker, o próprio stream faz a triagem da Jack e os envios a cada ~2 s
        $app['sse']->stream($me, $last, tick: $isLab ? static function () use ($app): void {
            $app['conversations']->triage();
            $app['worker']->runOnce();
        } : null);
        exit;
    }

    // ---------------------------------------------------------------- foto do perfil do WhatsApp (1.13.0)
    // contato ou grupo; só com login (web ou app). O ?v= muda quando a foto muda, então o navegador guarda por um dia.
    if (preg_match('#^/media/foto/(contato|grupo|membro)/(\d+)$#', $path, $m)) {
        $user();
        session_write_close();
        [$abs, $mime] = $app['photos']->file($m[1], (int) $m[2]);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($abs));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, max-age=86400');
        readfile($abs);
        exit;
    }

    // ---------------------------------------------------------------- arquivos (com conferência de acesso)
    // /media/grupo/{id}: arquivo que o Talk mandou num grupo (1.13.0); grupos são de toda a equipe
    if (preg_match('#^/media/(grupo/)?(\d+)$#', $path, $m)) {
        $me = $user();
        session_write_close();
        $file = $m[1] !== '' ? $app['groups']->mediaFor((int) $m[2]) : $app['inbox']->mediaFor($me, (int) $m[2]);
        $abs = $app['media']->absolute((string) $file['media_path']);
        $mime = (string) $file['media_mime'];
        // ?como=m4a: o app do iPhone pede o áudio do WhatsApp (Ogg/Opus) numa cópia que o aparelho toca
        if (($_GET['como'] ?? '') === 'm4a' && ($m4a = $app['media']->m4a($abs, $mime)) !== null) {
            $abs = $m4a;
            $mime = 'audio/mp4';
            $file['media_name'] = preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', (string) ($file['media_name'] ?: 'audio')) . '.m4a';
        }
        $inline = preg_match('#^(image/(jpeg|png|webp)|audio/|video/|application/pdf$)#', $mime) === 1;
        $name = (string) ($file['media_name'] ?: basename($abs));
        // Faixa de bytes (Range): o Safari só toca áudio e vídeo quando o servidor responde 206 com o pedaço pedido
        $size = (int) filesize($abs);
        $from = 0;
        $to = $size - 1;
        if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $rg) && ($rg[1] !== '' || $rg[2] !== '')) {
            if ($rg[1] === '') {
                $from = max(0, $size - (int) $rg[2]); // últimos N bytes
            } else {
                $from = (int) $rg[1];
                $to = $rg[2] !== '' ? min((int) $rg[2], $size - 1) : $size - 1;
            }
            if ($from > $to || $from >= $size) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }
            http_response_code(206);
            header("Content-Range: bytes $from-$to/$size");
        }
        header('Accept-Ranges: bytes');
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . ($to - $from + 1));
        header('X-Content-Type-Options: nosniff');
        if ($mime !== 'application/pdf') { // o leitor de PDF do navegador não abre com sandbox
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
        }
        header('Cache-Control: private, max-age=86400');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes(preg_replace('/[^\x20-\x7E]/', '_', $name), '"\\') . "\"; filename*=UTF-8''" . rawurlencode($name));
        if ($from === 0 && $to === $size - 1) {
            readfile($abs);
        } else {
            $fh = fopen($abs, 'rb');
            fseek($fh, $from);
            for ($left = $to - $from + 1; $left > 0 && !feof($fh); $left -= 65536) {
                echo fread($fh, min(65536, $left));
            }
            fclose($fh);
        }
        exit;
    }

    // ---------------------------------------------------------------- API
    if (str_starts_with($path, '/api/')) {
        $me = $user();
        if ($method !== 'GET') {
            $csrf();
        }
        $svc = $app['conversations'];

        // app: endereço de notificação do aparelho e Sair (só com o token do app)
        if (str_starts_with($path, '/api/app/')) {
            if ($appToken === null) {
                $json(['error' => 'Só pelo app.'], 400);
            }
            if ($path === '/api/app/push' && $method === 'POST') {
                $app['app_tokens']->setPushToken($appToken['id'], (string) ($body()['push_token'] ?? ''));
                $json(['ok' => true]);
            }
            if ($path === '/api/app/logout' && $method === 'POST') {
                $app['app_tokens']->revoke($appToken['id']);
                $json(['ok' => true]);
            }
        }

        if ($path === '/api/me') {
            $names = [];
            foreach ($app['db']->all('SELECT id, name FROM talk_users') as $r) {
                $names[(int) $r['id']] = $r['name'];
            }
            $json([
                'user' => ['id' => $me->userId, 'name' => $_SESSION['user_name'] ?? '', 'supervisor' => $me->supervisor,
                    'agent_sectors' => $me->agentSectors, 'manager_sectors' => $me->managerSectors],
                'sectors' => $app['db']->all('SELECT id, name, menu_key, color FROM talk_sectors WHERE active = 1 ORDER BY menu_key'),
                'users' => $names,
                // para "Trocar atendente": quem atende em cada setor
                'staff' => $app['db']->all(
                    "SELECT s.user_id, u.name, s.sector_id, s.role FROM talk_staff s JOIN talk_users u ON u.id = s.user_id
                      WHERE u.active = 1 AND u.is_bot = 0 ORDER BY u.name"
                ),
            ]);
        }
        if ($path === '/api/notifications') {
            $json($app['notifications']->for($me));
        }
        if ($path === '/api/conversations') {
            $sector = isset($_GET['sector']) && $_GET['sector'] !== '' ? (int) $_GET['sector'] : null;
            $tag = isset($_GET['tag']) && $_GET['tag'] !== '' ? (int) $_GET['tag'] : null;
            $json($app['inbox']->list($me, (string) ($_GET['tab'] ?? 'pending'), $sector, tagId: $tag));
        }
        if ($path === '/api/jack/stats') {
            if (!$me->supervisor && $me->managerSectors === []) {
                $json(['error' => 'Só supervisor e gerentes veem os acertos da Jack.'], 403);
            }
            // gerente vê só o que passou pelos setores dele; supervisor vê tudo
            $json($app['jack']->stats(max(1, min(365, (int) ($_GET['days'] ?? 30))), $me->supervisor ? null : $me->managerSectors));
        }
        // Serviço da Jack: o que ela faz, o que não fez, respostas, ideia e procedimento (só leitura)
        if (str_starts_with($path, '/api/jack/') && $app['jack']->mode() === 'off') {
            $json(['error' => 'A Jack está desligada.'], 404);
        }
        if (str_starts_with($path, '/api/jack/') && $path !== '/api/jack/stats' && !$me->supervisor && $me->managerSectors === []) {
            $json(['error' => 'Só supervisor e gerentes acompanham o serviço da Jack.'], 403);
        }
        // sugestões para a Jack melhorar
        if (preg_match('#^/api/jack/service/(\d+)/feedback$#', $path, $m) && $method === 'POST') {
            $b = $body();
            try {
                $json($app['jack_monitor']->suggest($me, (int) $m[1], (string) ($b['kind'] ?? 'outro'), (string) ($b['text'] ?? ''),
                    !empty($b['expected_sector_id']) ? (int) $b['expected_sector_id'] : null), 201);
            } catch (\InvalidArgumentException $e) {
                $json(['error' => $e->getMessage()], 422);
            } catch (\DomainException $e) {
                $json(['error' => $e->getMessage()], 404);
            }
        }
        if ($path === '/api/jack/feedback') {
            $json($app['jack_monitor']->suggestions($me, (string) ($_GET['status'] ?? 'nova')));
        }
        if (preg_match('#^/api/jack/feedback/(\d+)/status$#', $path, $m) && $method === 'POST') {
            try {
                $json($app['jack_monitor']->review($me, (int) $m[1], (string) ($body()['status'] ?? '')));
            } catch (\InvalidArgumentException $e) {
                $json(['error' => $e->getMessage()], 422);
            } catch (\DomainException $e) {
                $json(['error' => $e->getMessage()], $me->supervisor ? 404 : 403);
            }
        }
        if ($path === '/api/jack/service' || preg_match('#^/api/jack/service/(\d+)$#', $path, $m)) {
            if ($path === '/api/jack/service') {
                $json($app['jack_monitor']->overview($me, (int) ($_GET['days'] ?? 1), (string) ($_GET['filter'] ?? 'all'), mb_substr((string) ($_GET['q'] ?? ''), 0, 60)));
            }
            $d = $app['jack_monitor']->detail($me, (int) $m[1]);
            $d === null ? $json(['error' => 'Conversa não encontrada.'], 404) : $json($d);
        }
        // condomínios e unidades do ERP para o "Cadastrar no ERP" (o ERP é a fonte; nada fica guardado aqui)
        if ($path === '/api/erp/condominios' && $method === 'GET') {
            $json(['items' => $app['contact_register']->condominiums()]);
        }
        if (preg_match('#^/api/erp/condominios/(\d+)/unidades$#', $path, $m) && $method === 'GET') {
            $json(['items' => $app['contact_register']->units((int) $m[1])]);
        }
        if ($path === '/api/contacts') {
            $json($app['contactbook']->list($me, $_GET));
        }
        if (preg_match('#^/api/contacts/(\d+)(?:/(rename|block|unblock))?$#', $path, $m)) {
            $cb = $app['contactbook'];
            $cid = (int) $m[1];
            $action = $m[2] ?? null;
            if ($action === null && $method === 'GET') {
                $json($cb->show($me, $cid));
            }
            if ($method === 'POST') {
                $b = $body();
                $json(match ($action) {
                    'rename' => $cb->rename($me, $cid, (string) ($b['name'] ?? '')),
                    'block' => $cb->block($me, $cid, isset($b['reason']) ? (string) $b['reason'] : null),
                    'unblock' => $cb->unblock($me, $cid),
                    default => throw new DomainError('Ação inválida.', 404),
                });
            }
        }
        if ($path === '/api/templates') {
            $json($method === 'POST' ? $app['campaigns']->saveTemplate($me, $body()) : $app['campaigns']->templates($me));
        }
        if ($path === '/api/templates/sync' && $method === 'POST') {
            $json($app['campaigns']->syncTemplates($me, (int) ($body()['channel_id'] ?? 0)));
        }
        if (preg_match('#^/api/templates/(\d+)(/delete)?$#', $path, $m) && $method === 'POST') {
            if (!empty($m[2])) {
                $app['campaigns']->deleteTemplate($me, (int) $m[1]);
                $json(['ok' => true]);
            }
            $json($app['campaigns']->saveTemplate($me, $body(), (int) $m[1]));
        }
        if ($path === '/api/campaigns') {
            $json($method === 'POST' ? $app['campaigns']->save($me, $body()) : $app['campaigns']->list($me));
        }
        if ($path === '/api/campaigns/preview' && $method === 'POST') {
            $json($app['campaigns']->preview($me, $body()));
        }
        if (preg_match('#^/api/campaigns/(\d+)(?:/(start|pause|resume|cancel|recipients))?$#', $path, $m)) {
            $cid = (int) $m[1];
            $cs = $app['campaigns'];
            $json(match (true) {
                ($m[2] ?? '') === 'recipients' => $cs->recipients($me, $cid, (string) ($_GET['status'] ?? '')),
                $method === 'GET' => $cs->one($me, $cid),
                ($m[2] ?? '') === 'start' => $cs->start($me, $cid),
                ($m[2] ?? '') === 'pause' => $cs->pause($me, $cid),
                ($m[2] ?? '') === 'resume' => $cs->resume($me, $cid),
                ($m[2] ?? '') === 'cancel' => $cs->cancel($me, $cid),
                default => $cs->save($me, $body(), $cid),
            });
        }
        if ($path === '/api/conversations/start' && $method === 'POST') { // nova conversa (app): manda agora
            $json($app['schedules']->sendNow($me, $body()), 201);
        }
        if ($path === '/api/schedules') {
            $json($method === 'POST' ? $app['schedules']->save($me, $body())
                : ['items' => $app['schedules']->list($me, $_GET), 'counts' => $app['schedules']->counts($me)]);
        }
        if (preg_match('#^/api/schedules/(\d+)(?:/(cancel))?$#', $path, $m)) {
            $sid = (int) $m[1];
            $json(match (true) {
                $method === 'GET' => $app['schedules']->one($me, $sid),
                ($m[2] ?? '') === 'cancel' => $app['schedules']->cancel($me, $sid),
                default => $app['schedules']->save($me, $body(), $sid),
            });
        }
        if ($path === '/api/settings/hours') {
            $json($method === 'POST' ? $app['hours']->save($me, $body()) : $app['hours']->overview($me));
        }
        if ($path === '/api/settings/holidays' && $method === 'POST') {
            $json($app['hours']->addHoliday($me, $body()));
        }
        if ($path === '/api/settings/holidays/import' && $method === 'POST') {
            $json($app['hours']->importNational($me, (int) ($body()['year'] ?? 0)));
        }
        if (preg_match('#^/api/settings/holidays/(\d+)/delete$#', $path, $m) && $method === 'POST') {
            $json($app['hours']->deleteHoliday($me, (int) $m[1]));
        }
        if ($path === '/api/me/password' && $method === 'POST') {
            $b = $body();
            $app['team']->changeOwnPassword($me->userId, (string) ($b['current'] ?? ''), (string) ($b['new'] ?? ''));
            $_SESSION['auth_at'] = time(); // esta sessão continua; as outras caem
            $json(['ok' => true]);
        }
        if ($path === '/api/team/erp-sync' && $method === 'POST') {
            // Equipe vinda do ERP (1.5.0): só o supervisor puxa a lista
            if (!$me->supervisor) {
                $json(['error' => 'Só o supervisor atualiza a equipe.'], 403);
            }
            try {
                $json($app['erp_login']->syncTeam($me->userId, $_SERVER['REMOTE_ADDR'] ?? null));
            } catch (\Throwable $e) {
                error_log('[talk] equipe do ERP: ' . $e->getMessage());
                $json(['error' => 'Não foi possível buscar a equipe no Connect ERP agora.'], 502);
            }
        }
        if ($path === '/api/team/users') {
            // Jack desligada: ela não aparece na equipe
            $json($method === 'POST' ? $app['team']->saveUser($me, $body())
                : array_values(array_filter($app['team']->users($me), static fn (array $u): bool => $app['jack']->mode() !== 'off' || empty($u['bot']))));
        }
        if (preg_match('#^/api/team/users/(\d+)(?:/(activate|deactivate))?$#', $path, $m)) {
            $uid = (int) $m[1];
            if ($method === 'GET') {
                $json($app['team']->user($me, $uid));
            }
            $r = match ($m[2] ?? '') {
                '' => $app['team']->saveUser($me, $body(), $uid),
                'activate' => $app['team']->setActive($me, $uid, true),
                'deactivate' => $app['team']->setActive($me, $uid, false),
            };
            if ($uid === $me->userId) {
                $_SESSION['auth_at'] = time();
                $_SESSION['user_name'] = $r['name'];
            }
            $json($r);
        }
        if ($path === '/api/team/sectors') {
            $json($method === 'POST' ? $app['team']->saveSector($me, $body()) : $app['team']->sectors($me));
        }
        if (preg_match('#^/api/team/sectors/(\d+)(?:/(activate|deactivate))?$#', $path, $m)) {
            $sid = (int) $m[1];
            $json(match (true) {
                $method === 'GET' => $app['team']->sector($me, $sid),
                ($m[2] ?? '') === 'activate' => $app['team']->setSectorActive($me, $sid, true),
                ($m[2] ?? '') === 'deactivate' => $app['team']->setSectorActive($me, $sid, false),
                default => $app['team']->saveSector($me, $body(), $sid),
            });
        }
        if ($path === '/api/team/audit') {
            $json($app['team']->auditLog($me, (int) ($_GET['limit'] ?? 50)));
        }
        if ($path === '/api/channels') {
            $json($method === 'POST' ? $app['channels']->save($me, $body()) : $app['channels']->list($me));
        }
        if (preg_match('#^/api/channels/(\d+)(?:/(connect|state|logout|default|boletos|toggle|delete|simulate-scan))?$#', $path, $m)) {
            $ch = $app['channels'];
            $cid = (int) $m[1];
            $action = $m[2] ?? '';
            if ($action === '' && $method === 'GET') {
                $json($ch->one($me, $cid));
            }
            if ($method !== 'POST') {
                $json(['error' => 'Use POST.'], 405);
            }
            if ($action === 'delete') {
                $ch->delete($me, $cid);
                $json(['ok' => true]);
            }
            $json(match ($action) {
                '' => $ch->save($me, $body(), $cid),
                'connect' => $ch->connect($me, $cid),
                'state' => $ch->refresh($me, $cid),
                'logout' => $ch->logout($me, $cid),
                'default' => $ch->setDefault($me, $cid),
                'boletos' => $ch->setBoletos($me, $cid),
                'toggle' => $ch->toggle($me, $cid),
                'simulate-scan' => $ch->simulateScan($me, $cid),
            });
        }
        if ($path === '/api/reports') {
            $json($app['reports']->summary($me, $_GET));
        }
        if ($path === '/api/reports/export.csv') {
            $csvBody = $app['reports']->exportCsv($me, $_GET);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="atendimentos-' . preg_replace('/[^0-9-]/', '', (string) ($_GET['from'] ?? '')) . '-' . preg_replace('/[^0-9-]/', '', (string) ($_GET['to'] ?? '')) . '.csv"');
            echo $csvBody;
            exit;
        }
        if ($path === '/api/queue') {
            $json($app['queue']->overview($me));
        }
        if ($path === '/api/tags') {
            $json($method === 'POST' ? $app['contacts']->saveTag($me, $body()) : $app['contacts']->tags());
        }
        if (preg_match('#^/api/tags/(\d+)(/delete)?$#', $path, $m) && $method === 'POST') {
            if (!empty($m[2])) {
                $app['contacts']->deleteTag($me, (int) $m[1]);
                $json(['ok' => true]);
            }
            $json($app['contacts']->saveTag($me, $body(), (int) $m[1]));
        }
        if (preg_match('#^/api/conversations/(\d+)/contact-notes/(\d+)/delete$#', $path, $m) && $method === 'POST') {
            $app['contacts']->deleteNote($me, (int) $m[1], (int) $m[2]);
            $json(['ok' => true]);
        }
        if ($path === '/api/quick-messages') {
            $json($method === 'POST' ? $app['quick']->save($me, $body()) : $app['quick']->available($me));
        }
        if (preg_match('#^/api/quick-messages/(\d+)(/delete)?$#', $path, $m) && $method === 'POST') {
            if (!empty($m[2])) {
                $app['quick']->delete($me, (int) $m[1]);
                $json(['ok' => true]);
            }
            $json($app['quick']->save($me, $body(), (int) $m[1]));
        }
        // grupos do WhatsApp (1.12.0): toda a equipe com acesso ao Talk acompanha e responde
        if ($path === '/api/groups' && $method === 'GET') {
            $json(['items' => $app['groups']->list($_GET['q'] ?? null, ($_GET['marcacoes'] ?? '') === '1')]);
        }
        if (preg_match('#^/api/groups/(\d+)/(condominium|assemblies)$#', $path, $m)) {
            $gid = (int) $m[1];
            if ($m[2] === 'assemblies') {
                $json(['items' => $app['groups']->assemblies($gid)]);
            }
            if ($method !== 'POST') {
                $json(['error' => 'Use POST.'], 405);
            }
            $b = $body();
            $app['groups']->setCondominium($gid, !empty($b['id']) ? (int) $b['id'] : null, (string) ($b['name'] ?? ''));
            $json(['ok' => true]);
        }
        // estrela na mensagem do atendimento (1.20.0): só para quem marcou
        if (preg_match('#^/api/messages/(\d+)/star$#', $path, $m) && $method === 'POST') {
            $json($app['favorites']->star($me, (int) $m[1], (bool) ($body()['on'] ?? true)));
        }
        // menu da mensagem (1.13.0): reagir, apagar, editar, encaminhar (atendimento e grupos) e responder em particular
        if (preg_match('#^/api/(messages|groups/messages)/(\d+)/(react|delete|edit|forward|private)$#', $path, $m)) {
            $mid = (int) $m[2];
            $group = $m[1] === 'groups/messages';
            $b = $method === 'POST' ? $body() : [];
            if ($m[3] === 'private' && $group) {
                $mine = $me->supervisor ? null : $me->sectors();
                $secs = array_values(array_filter($app['db']->all('SELECT id, name FROM talk_sectors WHERE active = 1 ORDER BY name'),
                    static fn ($x) => $mine === null || in_array((int) $x['id'], $mine, true)));
                $json($app['groups']->privateTarget($mid) + ['sectors' => array_map(static fn ($x) => ['id' => (int) $x['id'], 'name' => $x['name']], $secs)]);
            }
            if ($method !== 'POST') {
                $json(['error' => 'Use POST.'], 405);
            }
            match ($m[3]) {
                'react' => $json($group ? $app['groups']->react($me, $mid, (string) ($b['emoji'] ?? '')) : $app['menu']->react($me, $mid, (string) ($b['emoji'] ?? ''))),
                'delete' => $json(['ok' => true] + ($group ? ($app['groups']->revoke($me, $mid) ?? []) : ($app['menu']->revoke($me, $mid) ?? []))),
                'edit' => $json(['ok' => true] + ($group ? ($app['groups']->edit($me, $mid, (string) ($b['text'] ?? '')) ?? []) : ($app['menu']->edit($me, $mid, (string) ($b['text'] ?? '')) ?? []))),
                'forward' => $json(['sent' => $app['menu']->forward($me, $group ? 'grupo' : 'conversa', $mid, (array) ($b['to'] ?? []))]),
                default => $json(['error' => 'Rota não encontrada.'], 404),
            };
        }
        // destinos para encaminhar: conversas que a pessoa pode responder e os grupos
        if ($path === '/api/forward-targets' && $method === 'GET') {
            $q = trim((string) ($_GET['q'] ?? ''));
            $convs = array_values(array_filter(
                array_merge($app['inbox']->list($me, 'mine', null, 60), $app['inbox']->list($me, 'pending', null, 60)),
                static fn ($c) => $q === '' || mb_stripos((string) $c['contact_name'] . ' ' . $c['phone'] . ' ' . $c['protocol'], $q) !== false
            ));
            $json(['conversations' => array_map(static fn ($c) => ['id' => (int) $c['id'], 'name' => $c['contact_name'] ?: $c['phone'], 'phone' => $c['phone'],
                'protocol' => $c['protocol'], 'contact_id' => (int) $c['contact_id'], 'photo_at' => $c['contact_photo_at'], 'status' => $c['status']], array_slice($convs, 0, 40)),
                'groups' => array_map(static fn ($g) => ['id' => $g['id'], 'name' => $g['name'], 'photo_at' => $g['photo_at']], array_slice($app['groups']->list($q !== '' ? $q : null), 0, 40))]);
        }
        if (preg_match('#^/api/(conversations|groups)/(\d+)/contact$#', $path, $m) && $method === 'POST') { // cartão de contato (1.13.0)
            $b = $body();
            $json($m[1] === 'groups' ? $app['groups']->sendContact($me, (int) $m[2], (string) ($b['name'] ?? ''), (string) ($b['phone'] ?? ''))
                : ['message_id' => $app['menu']->sendContact($me, (int) $m[2], (string) ($b['name'] ?? ''), (string) ($b['phone'] ?? ''))], 201);
        }
        if (preg_match('#^/api/groups/(\d+)/attach$#', $path, $m) && $method === 'POST') {
            [$bytes, $mime, $fname] = $upload();
            $json($app['groups']->sendFile($me, (int) $m[1], $bytes, $mime, $fname, isset($_POST['caption']) ? (string) $_POST['caption'] : null, ($_POST['voice'] ?? '') === '1'), 201);
        }
        // "Dados do grupo", mídia/links/docs e pesquisar (como no WhatsApp)
        if (preg_match('#^/api/groups/(\d+)/(details|media|search)$#', $path, $m) && $method === 'GET') {
            $gid = (int) $m[1];
            match ($m[2]) {
                'details' => $json($app['groups']->details($gid)),
                'media' => $json($app['groups']->media($gid)),
                'search' => $json(['items' => $app['groups']->search($gid, (string) ($_GET['q'] ?? ''))]),
            };
        }
        // cadastros novos do ERP sem convite (sugestão; a equipe confirma)
        if (preg_match('#^/api/groups/(\d+)/suggestions$#', $path, $m) && $method === 'GET') {
            $json($app['groups']->suggestions((int) $m[1], max(1, min(180, (int) ($_GET['dias'] ?? 30)))));
        }
        // convite para entrar no grupo (só com a Connect administradora): GET diz se dá e mostra os últimos, POST manda
        if (preg_match('#^/api/groups/(\d+)/invite$#', $path, $m)) {
            if ($method === 'GET') {
                $json($app['groups']->inviteInfo((int) $m[1]));
            }
            $b = $body();
            $json($app['groups']->invite($me, (int) $m[1], !empty($b['contact_id']) ? (int) $b['contact_id'] : null,
                isset($b['phone']) ? (string) $b['phone'] : null, isset($b['text']) ? (string) $b['text'] : null,
                isset($b['name']) ? (string) $b['name'] : null), 201);
        }
        if (preg_match('#^/api/group-polls/(\d+)$#', $path, $m) && $method === 'GET') {
            $json($app['groups']->pollResult((int) $m[1]));
        }
        if (preg_match('#^/api/groups/(\d+)(?:/(messages|reply|poll|handled))?$#', $path, $m)) {
            $gid = (int) $m[1];
            $b = $method === 'POST' ? $body() : [];
            match ($m[2] ?? 'messages') {
                'messages' => $json($app['groups']->messages($gid, isset($_GET['before']) ? (int) $_GET['before'] : null) + ['me' => ['id' => $me->userId, 'supervisor' => $me->supervisor]]),
                'reply' => $method === 'POST' ? $json($app['groups']->reply($me, $gid, (string) ($b['text'] ?? ''), isset($b['reply_to']) && $b['reply_to'] !== null ? (int) $b['reply_to'] : null, array_map('strval', (array) ($b['mentions'] ?? []))), 201) : $json(['error' => 'Use POST.'], 405),
                'poll' => $method === 'POST' ? $json($app['groups']->poll($me, $gid, (string) ($b['question'] ?? ''), (array) ($b['options'] ?? []), !empty($b['multiple']),
                    !empty($b['assembly_id']) ? ['assembly_id' => (int) $b['assembly_id'], 'item_id' => !empty($b['item_id']) ? (int) $b['item_id'] : null] : null), 201) : $json(['error' => 'Use POST.'], 405),
                'handled' => $method === 'POST' ? $json(['handled' => $app['groups']->markHandled($me, $gid)]) : $json(['error' => 'Use POST.'], 405),
            };
        }
        if ($path === '/api/search') {
            $json($app['inbox']->search($me, $_GET));
        }
        if (preg_match('#^/api/conversations/(\d+)(?:/(\w+))?$#', $path, $m)) {
            $id = (int) $m[1];
            $action = $m[2] ?? null;
            $b = $method === 'POST' ? $body() : [];
            switch ($action) {
                case null:
                    $conv = $svc->get($id);
                    $messages = $app['inbox']->messages($me, $id);
                    $contact = $app['db']->one('SELECT id, name, phone, photo_at, erp_person_id, erp_snapshot FROM talk_contacts WHERE id = ?', [$conv['contact_id']]);
                    $json(['conversation' => $conv, 'contact' => $contact, 'messages' => $messages,
                        'can_act' => $app['policy']->canAct($me, $conv),
                        'pinned' => (bool) $app['db']->one('SELECT 1 AS x FROM talk_conversation_pins WHERE user_id = ? AND conversation_id = ?', [$me->userId, $id])]);
                case 'messages': // mais antigas, ao rolar para cima (1.19.0)
                    $json(['messages' => $app['inbox']->messages($me, $id, isset($_GET['before']) ? (int) $_GET['before'] : null)]);
                case 'pin': // fixar no topo da lista (1.20.0)
                    $json($app['favorites']->pin($me, $id, (bool) ($b['on'] ?? true)));
                case 'starred': // favoritas da pessoa nesta conversa (1.20.0)
                    $json(['messages' => $app['favorites']->starred($me, $id)]);
                case 'find': // busca dentro da conversa (1.19.0)
                    $json(['results' => $app['inbox']->searchIn($me, $id, (string) ($_GET['q'] ?? ''))]);
                case 'accept':
                    $json($svc->accept($id, $me));
                case 'status':
                    $json($svc->setStatus($id, $me, (string) ($b['status'] ?? '')));
                case 'priority':
                    $json($svc->setPriority($id, $me, (string) ($b['priority'] ?? '')));
                case 'panel':
                    $json($app['contacts']->panel($me, $id) + ['sac' => $svc->sacStatus($id, $me)]);
                case 'history':
                    $json($app['contacts']->history($me, $id, (int) ($_GET['pagina'] ?? 1)));
                case 'tags':
                    $json($app['contacts']->setContactTags($me, $id, (array) ($b['tag_ids'] ?? [])));
                case 'contactnotes':
                    $json($app['contacts']->addNote($me, $id, (string) ($b['body'] ?? '')));
                case 'attach':
                    [$bytes, $mime, $fname] = $upload();
                    $json(['message_id' => $svc->sendFile($id, $me, $bytes, $mime, $fname, isset($_POST['caption']) ? (string) $_POST['caption'] : null,
                        ($_POST['sign'] ?? '1') !== '0' ? explode(' (', (string) ($_SESSION['user_name'] ?? ''))[0] : null,
                        ($_POST['voice'] ?? '') === '1')]);
                case 'reply':
                    $json(['message_id' => $svc->reply($id, $me, (string) ($b['text'] ?? ''), ($b['sign'] ?? true) ? explode(' (', (string) ($_SESSION['user_name'] ?? ''))[0] : null,
                        !empty($b['reply_to']) ? (int) $b['reply_to'] : null)]);
                case 'transfer':
                    $json($svc->transfer(
                        $id,
                        $me,
                        (int) ($b['sector_id'] ?? 0),
                        isset($b['note']) ? (string) $b['note'] : null,
                        !empty($b['user_id']) ? (int) $b['user_id'] : null,
                        !isset($b['keep_history']) || (bool) $b['keep_history'],
                    ));
                case 'close':
                    $json($svc->close($id, $me, $b['resolution'] ?? null));
                case 'charges': // 2ª via do boleto (GET lista; POST envia o escolhido ao cliente)
                    if ($method === 'POST') {
                        $json($app['second_copy']->send($me, $id, (int) ($b['charge_id'] ?? 0),
                            ($b['sign'] ?? true) ? explode(' (', (string) ($_SESSION['user_name'] ?? ''))[0] : null,
                            !isset($b['pdf']) || (bool) $b['pdf']));
                    }
                    $json($app['second_copy']->list($me, $id));
                case 'register':
                    $json($app['contact_register']->register($me, $id, $b, $_SESSION['erp_session_key'] ?? null));
                case 'ticket':
                    $json($svc->openTicketNow($id, $me, (string) ($b['subject'] ?? ''), (string) ($b['description'] ?? ''), ($b['sector_id'] ?? null) ? (int) $b['sector_id'] : null));
                case 'notes':
                    $json(['message_id' => $svc->addNote($id, $me, (string) ($b['note'] ?? ''))]);
                case 'read':
                    $svc->markRead($id, $me);
                    $json(['ok' => true]);
            }
        }
        $json(['error' => 'Rota não encontrada.'], 404);
    }

    // ---------------------------------------------------------------- simulador (só laboratório)
    if ($isLab && str_starts_with($path, '/lab/')) {
        $user();
        if ($path === '/lab/simulate' && $method === 'POST') {
            $csrf();
            $b = $body();
            $text = trim((string) ($b['text'] ?? ''));
            $file = null;
            if (!empty($_FILES['file'])) {
                [$bytes, $mime, $fname] = $upload();
                $file = $app['media']->save($bytes, $mime, $fname);
            }
            if ($text === '' && $file === null) {
                $json(['error' => 'Escreva a mensagem.'], 422);
            }
            // número de destino: o simulado escolhido (ex.: o do plantão da Manutenção) ou o primeiro simulado
            $channel = (int) ($app['db']->one("SELECT id FROM talk_channels WHERE kind = 'lab' AND id = ?", [(int) ($b['channel_id'] ?? 0)])
                ?? $app['db']->one("SELECT id FROM talk_channels WHERE kind = 'lab' ORDER BY is_default DESC, id LIMIT 1"))['id'];
            $pid = 'SIM-' . bin2hex(random_bytes(8));
            $type = $file['type'] ?? 'text';
            $id = $app['conversations']->handleInbound($channel, new InboundMessage(
                $pid, (string) ($b['phone'] ?? '5531999990001'), $type,
                $type === 'document' ? $file['name'] : ($text !== '' ? $text : null), ($b['name'] ?? '') ?: null
            ));
            if ($file !== null) { // no laboratório o arquivo já está aqui: grava direto, sem "baixar do WhatsApp"
                $app['db']->run('UPDATE talk_messages SET media_path = ?, media_mime = ?, media_name = ?, media_size = ? WHERE provider_message_id = ?',
                    [$file['path'], $file['mime'], $file['name'], $file['size'], $pid]);
            }
            $json(['conversation_id' => $id]);
        }
        if ($path === '/lab/customer') {
            $phone = preg_replace('/\D+/', '', (string) ($_GET['phone'] ?? ''));
            $rows = $app['db']->all(
                "SELECT m.id, m.direction, m.type, m.body, m.media_path, m.media_name, m.ack, m.created_at, c.protocol FROM talk_messages m
                 JOIN talk_conversations c ON c.id = m.conversation_id JOIN talk_contacts ct ON ct.id = c.contact_id
                 WHERE ct.phone = ? AND m.direction <> 'internal' ORDER BY m.id DESC LIMIT 40",
                [\ConnectTalk\Support\Phone::normalize($phone)]
            );
            // o cliente só vê o que já foi enviado; "digitando…" enquanto houver mensagem na fila
            $rows = array_values(array_filter(array_reverse($rows), fn ($r) => $r['direction'] !== 'out' || $r['ack'] !== 'pending'));
            $typing = (bool) $app['db']->one(
                "SELECT o.id FROM talk_outbox o WHERE o.to_phone = ? AND o.status IN ('queued','sending')
                   AND (o.typing_seconds = 0 AND o.next_attempt_at > NOW()) LIMIT 1",
                [\ConnectTalk\Support\Phone::normalize($phone)]
            );
            $json(['messages' => $rows, 'typing' => $typing]);
        }
    }

    http_response_code(404);
    echo 'Não encontrado';
} catch (DomainError $e) {
    $json(['error' => $e->getMessage()], $e->getCode() ?: 422);
} catch (\Throwable $e) {
    error_log('[talk] ' . $e);
    $json(['error' => $isLab ? $e->getMessage() : 'Erro interno.'], 500);
}
