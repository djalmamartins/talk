<?php
declare(strict_types=1);

/**
 * Rotas fora da API: webhooks do WhatsApp (sem login), entrada do app do celular, login (pelo ERP ou por senha),
 * logout, tempo real (SSE), arquivos das conversas e o simulador do laboratório. As telas ficam em pages.php.
 *
 * $h traz as funções do index.php: json, view, body, upload, csrf, user (exige login).
 */

use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Gateway\TestNumberGuard;
use ConnectTalk\Http\Router;
use ConnectTalk\Service\AppTokens;

return static function (Router $r, array $app, array $h, bool $isLab): void {
    ['json' => $json, 'view' => $view, 'body' => $body, 'upload' => $upload, 'csrf' => $csrf, 'user' => $user] = $h;

    // ------------------------------------------------------------ webhooks (sem login)
    $r->get('/webhook/{id}', function (array $p) use ($app) {
        $gw = $app['gateways']->forChannel($p['id']);
        $gw = $gw instanceof TestNumberGuard ? $gw->inner() : $gw;
        $challenge = $gw instanceof CloudApiGateway ? $gw->verifySubscription($_GET) : null;
        http_response_code($challenge === null ? 403 : 200);
        echo $challenge ?? 'forbidden';
        exit;
    });
    $r->post('/webhook/{id}', function (array $p) use ($app, $json) {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $res = $app['webhook']->handle($p['id'], (string) file_get_contents('php://input'), $headers);
        $json(['processed' => $res['processed']], $res['status']);
    });

    // ------------------------------------------------------------ app do Talk no celular (docs/app-movel.md), antes do login
    // Como o app entra: GET /api/app/config diz se é pelo ERP ou por senha.
    $r->get('/api/app/config', fn () => $json(['name' => 'Connect Talk', 'login' => $app['erp_login']->enabled() ? 'erp' : 'senha', 'scheme' => APP_SCHEME]));
    // Login pelo ERP: o app abre /app/entrar?state=… no navegador do sistema; daqui vai ao ERP, que devolve a
    // /ambiente/entrar/talk/{código}; lá o Talk manda o navegador de volta ao app (connecttalk://entrar?code=…&state=…).
    $r->get('/app/entrar', function () use ($app) {
        $state = (string) ($_GET['state'] ?? '');
        if (!$app['erp_login']->enabled() || !AppTokens::validState($state)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Abra o login pelo app do Connect Talk.';
            exit;
        }
        $_SESSION['app_state'] = $state;
        header('Cache-Control: no-store, private');
        header('Location: ' . $app['erp_web_url'] . '/ambiente/talk');
        exit;
    });
    // o app troca o código de uso único pelo token do aparelho
    $r->post('/api/app/token', function () use ($app, $json, $body) {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($app['login']->blocked('app-code', $ip)) {
            $json(['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.'], 429);
        }
        $in = $body();
        $res = $app['app_tokens']->redeem((string) ($in['code'] ?? ''), (string) ($in['state'] ?? ''),
            (string) ($in['device'] ?? ''), (string) ($in['platform'] ?? ''));
        if ($res === null) {
            $app['login']->failed('app-code', $ip);
            $json(['error' => 'O login venceu. Tente entrar de novo.'], 401);
        }
        $json(['token' => $res['token'], 'user' => ['id' => $res['user_id'], 'name' => $app['staff']->name($res['user_id'])]]);
    });
    // laboratório e TALK_LOGIN=senha: e-mail e senha do Talk direto no app
    $r->post('/api/app/login', function () use ($app, $json, $body) {
        if ($app['erp_login']->enabled()) {
            $json(['error' => 'Entre pelo Connect ERP.'], 409);
        }
        $in = $body();
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($app['login']->blocked($email, $ip)) {
            $json(['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.'], 429);
        }
        $u = $app['login']->check($email, (string) ($in['password'] ?? ''));
        if ($u === null) {
            $app['login']->failed($email, $ip);
            $json(['error' => 'E-mail ou senha inválidos.'], 401);
        }
        $app['login']->succeeded($email);
        $token = $app['app_tokens']->issue((int) $u['id'], (string) ($in['device'] ?? ''), (string) ($in['platform'] ?? ''));
        $json(['token' => $token, 'user' => ['id' => (int) $u['id'], 'name' => $u['name']]]);
    });

    // ------------------------------------------------------------ login
    $erpLogin = $app['erp_login']->enabled();
    $erpUrl = $app['erp_web_url'] . '/ambiente/talk';
    // Login pelo ERP (ADR 0006): o ERP confere senha, 2FA e talk.access e devolve o código de uso único para cá.
    $r->get('/ambiente/entrar/talk/{code:[a-f0-9]{64}}', function (array $p) use ($app, $view, $isLab, $erpLogin, $erpUrl) {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer'); // o código está na URL
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!$erpLogin) {
            header('Location: /login');
            exit;
        }
        $fail = static function (int $status, string $error) use ($view, $isLab, $erpUrl): never {
            http_response_code($status);
            $view('login', ['error' => $error, 'isLab' => $isLab, 'erpLogin' => $erpUrl]);
        };
        if ($app['login']->blocked('erp-sso', $ip)) {
            $fail(429, 'Muitas tentativas. Espere 15 minutos e tente de novo.');
        }
        try {
            $who = $app['erp_login']->exchange($p['code'], $ip);
        } catch (\Throwable $e) {
            error_log('[talk] login pelo ERP: ' . $e->getMessage());
            $fail(502, 'Não foi possível falar com o Connect ERP agora. Tente de novo em instantes.');
        }
        if ($who === null) {
            $app['login']->failed('erp-sso', $ip);
            $fail(403, 'Seu usuário do ERP não tem acesso ao Talk, ou o link venceu. Peça a permissão "Atendimento por WhatsApp" ao administrador e entre de novo.');
        }
        // login começado pelo app: o navegador do celular volta ao app com um código de uso único, sem sessão na web
        if (!empty($_SESSION['app_state'])) {
            $state = (string) $_SESSION['app_state'];
            unset($_SESSION['app_state']);
            $code = $app['app_tokens']->issueLoginCode((int) $who['id'], $state);
            header('Location: ' . APP_SCHEME . '://entrar?code=' . $code . '&state=' . rawurlencode($state));
            exit;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $who['id'];
        $_SESSION['user_name'] = $who['name'];
        $_SESSION['auth_at'] = time();
        $_SESSION['erp_checked_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        header('Location: /');
        exit;
    });
    if ($erpLogin) {
        // só o botão "Entrar pelo Connect ERP"; senha do Talk não vale
        $r->get('/login', fn () => $view('login', ['error' => null, 'isLab' => $isLab, 'erpLogin' => $erpUrl]));
        $r->post('/login', fn () => $view('login', ['error' => 'Entre pelo Connect ERP.', 'isLab' => $isLab, 'erpLogin' => $erpUrl]));
    }
    $r->get('/login', fn () => $view('login', ['error' => null, 'isLab' => $isLab]));
    $r->post('/login', function () use ($app, $view, $csrf, $isLab) {
        $csrf();
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($app['login']->blocked($email, $ip)) {
            http_response_code(429);
            $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.', 'isLab' => $isLab]);
        }
        $u = $app['login']->check($email, (string) ($_POST['password'] ?? ''));
        if ($u !== null) {
            $app['login']->succeeded($email);
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $u['id'];
            $_SESSION['user_name'] = $u['name'];
            $_SESSION['auth_at'] = time();
            header('Location: /');
            exit;
        }
        $app['login']->failed($email, $ip);
        $view('login', ['error' => 'E-mail ou senha inválidos.', 'isLab' => $isLab]);
    });
    $r->post('/logout', function () use ($csrf) {
        $csrf();
        session_destroy();
        header('Location: /login');
        exit;
    });

    // ------------------------------------------------------------ tempo real
    $r->get('/events', function () use ($app, $user, $isLab) {
        $me = $user();
        session_write_close(); // não travar a sessão enquanto o stream está aberto
        $app['queue']->touch($me->userId); // presença: conectado = online (o stream reconecta a cada ~25 s)
        $last = (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['last'] ?? 0);
        if ($last === 0) {
            $last = $app['events']->lastId();
        }
        // laboratório: sem worker, o próprio stream faz a triagem da Jack e os envios a cada ~2 s
        $app['sse']->stream($me, $last, tick: $isLab ? static function () use ($app): void {
            $app['conversations']->triage();
            $app['worker']->runOnce();
        } : null);
        exit;
    });

    // ------------------------------------------------------------ arquivos (com conferência de acesso)
    $r->get('/media/{id}', function (array $p) use ($app, $user) {
        $me = $user();
        session_write_close();
        $file = $app['inbox']->mediaFor($me, $p['id']);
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
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($abs));
        header('X-Content-Type-Options: nosniff');
        if ($mime !== 'application/pdf') { // o leitor de PDF do navegador não abre com sandbox
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
        }
        header('Cache-Control: private, max-age=86400');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes(preg_replace('/[^\x20-\x7E]/', '_', $name), '"\\') . "\"; filename*=UTF-8''" . rawurlencode($name));
        readfile($abs);
        exit;
    });

    // ------------------------------------------------------------ simulador (só laboratório)
    if (!$isLab) {
        return;
    }
    $r->post('/lab/simulate', function () use ($app, $json, $body, $upload, $csrf, $user) {
        $user();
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
        $id = $app['lab']->inbound((int) ($b['channel_id'] ?? 0), (string) ($b['phone'] ?? '5531999990001'), $text,
            ($b['name'] ?? '') ?: null, $file);
        $json(['conversation_id' => $id]);
    });
    $r->get('/lab/customer', function () use ($app, $json, $user) {
        $user();
        $json($app['lab']->customerView((string) ($_GET['phone'] ?? '')));
    });
};
