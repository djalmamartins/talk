<?php
declare(strict_types=1);

/**
 * Front controller do Connect Talk (aplicação própria, hospedada separada do ERP).
 * Fala com o ERP só por API REST (ver docs/api-erp.md).
 */

use ConnectTalk\Http\Router;
use ConnectTalk\Service\DomainError;

$app = require __DIR__ . '/../bootstrap.php';
$env = $app['env'];
$isLab = $env('APP_ENV') === 'lab';

// HTTPS e IP do cliente atrás do proxy (TRUST_PROXY=1): tratados no bootstrap.php, antes de montar os serviços.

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
    $h = ['json' => $json, 'body' => $body, 'upload' => $upload, 'csrf' => $csrf, 'user' => $user, 'view' => $view,
        'sessionOk' => $sessionOk, 'isLab' => $isLab, 'appToken' => $appToken];

    // ---------------------------------------------------------------- telas e rotas fora da API (src/Http/Routes/)
    $web = new Router();
    foreach (['web', 'pages'] as $area) {
        (require __DIR__ . "/../src/Http/Routes/$area.php")($web, $app, $h);
    }
    if ($web->dispatch($method, $path)) {
        exit;
    }

    // ---------------------------------------------------------------- API: login e, fora de GET, CSRF
    if (str_starts_with($path, '/api/')) {
        $h['me'] = $user();
        if ($method !== 'GET') {
            $csrf();
        }
        $api = new Router();
        foreach (['app', 'inbox', 'jack', 'conversations', 'groups', 'team', 'channels', 'campaigns', 'settings'] as $area) {
            (require __DIR__ . "/../src/Http/Routes/$area.php")($api, $app, $h);
        }
        if (!$api->dispatch($method, $path)) {
            $allowed = $api->allowed($path); // o caminho existe com outro método (ex.: ação por GET)
            $allowed === [] ? $json(['error' => 'Rota não encontrada.'], 404) : $json(['error' => 'Use ' . implode(' ou ', $allowed) . '.'], 405);
        }
        exit;
    }

    http_response_code(404);
    echo 'Não encontrado';
} catch (DomainError $e) {
    $json(['error' => $e->getMessage()], $e->getCode() ?: 422);
} catch (\Throwable $e) {
    error_log('[talk] ' . $e);
    $json(['error' => $isLab ? $e->getMessage() : 'Erro interno.'], 500);
}
