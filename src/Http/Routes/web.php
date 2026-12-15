<?php
declare(strict_types=1);

/**
 * Rotas fora da API e das telas: webhooks do WhatsApp, login (Talk, ERP e app do celular), troca de ambiente,
 * tempo real (SSE), arquivos e o simulador do laboratório. Cada função termina a resposta (exit).
 *
 * $h: json, body, upload, csrf, user, view, sessionOk, isLab, appToken (ver public/index.php).
 */

use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Http\Router;
use ConnectTalk\Service\AppTokens;
use ConnectTalk\Service\DomainError;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'upload' => $upload, 'csrf' => $csrf, 'user' => $user, 'view' => $view,
        'sessionOk' => $sessionOk, 'isLab' => $isLab] = $h;

    // ------------------------------------------------------------ webhooks (sem login)
    $webhook = function (array $p) use ($app, $json): never {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $gw = $app['gateways']->forChannel($p['channel']);
            $gw = $gw instanceof \ConnectTalk\Gateway\TestNumberGuard ? $gw->inner() : $gw;
            $challenge = $gw instanceof CloudApiGateway ? $gw->verifySubscription($_GET) : null;
            http_response_code($challenge === null ? 403 : 200);
            echo $challenge ?? 'forbidden';
            exit;
        }
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $res = $app['webhook']->handle($p['channel'], (string) file_get_contents('php://input'), $headers);
        $json(['processed' => $res['processed']], $res['status']);
    };
    $r->get('/webhook/{channel}', $webhook);
    $r->post('/webhook/{channel}', $webhook);

    // ------------------------------------------------------------ app do Talk no celular (docs/app-movel.md)
    // Como o app entra: GET /api/app/config diz se é pelo ERP ou por senha.
    $r->get('/api/app/config', fn () => $json(['name' => 'Connect Talk', 'login' => $app['erp_login']->enabled() ? 'erp' : 'senha', 'scheme' => APP_SCHEME]));
    // Login pelo ERP: o app abre /app/entrar?state=… no navegador do sistema; daqui vai ao ERP, que devolve a
    // /ambiente/entrar/talk/{código}; lá o Talk manda o navegador de volta ao app (connecttalk://entrar?code=…&state=…).
    $r->get('/app/entrar', function () use ($app): never {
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
    $r->post('/api/app/token', function () use ($app, $json, $body): never {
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
        $json(['token' => $res['token'], 'user' => ['id' => $res['user_id'], 'name' => $app['db']->one('SELECT name FROM talk_users WHERE id = ?', [$res['user_id']])['name'] ?? '']]);
    });
    // laboratório e TALK_LOGIN=senha: e-mail e senha do Talk direto no app
    $r->post('/api/app/login', function () use ($app, $json, $body): never {
        if ($app['erp_login']->enabled()) {
            $json(['error' => 'Entre pelo Connect ERP.'], 409);
        }
        $in = $body();
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($app['login']->blocked($email, $ip)) {
            $json(['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.'], 429);
        }
        $u = $app['db']->one('SELECT * FROM talk_users WHERE email = ? AND active = 1 AND is_bot = 0', [$email]);
        if (!$u || !password_verify((string) ($in['password'] ?? ''), $u['password_hash'])) {
            $app['login']->failed($email, $ip);
            $json(['error' => 'E-mail ou senha inválidos.'], 401);
        }
        $app['login']->succeeded($email);
        $token = $app['app_tokens']->issue((int) $u['id'], (string) ($in['device'] ?? ''), (string) ($in['platform'] ?? ''));
        $json(['token' => $token, 'user' => ['id' => (int) $u['id'], 'name' => $u['name']]]);
    });

    // ------------------------------------------------------------ login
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
    $erpLoginVars = fn (): array => ['isLab' => $isLab, 'erpLogin' => $app['erp_web_url'] . '/ambiente/talk'];
    // Login pelo ERP (ADR 0006): o ERP confere senha, 2FA e talk.access e devolve o código de uso único para cá.
    $r->get('/ambiente/entrar/talk/{code:[a-f0-9]{64}}', function (array $p) use ($app, $view, $erpSession, $erpLoginVars): never {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer'); // o código está na URL
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!$app['erp_login']->enabled()) {
            header('Location: /login');
            exit;
        }
        if ($app['login']->blocked('erp-sso', $ip)) {
            http_response_code(429);
            $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.'] + $erpLoginVars());
        }
        try {
            $who = $app['erp_login']->exchange($p['code'], $ip);
        } catch (\Throwable $e) {
            error_log('[talk] login pelo ERP: ' . $e->getMessage());
            http_response_code(502);
            $view('login', ['error' => 'Não foi possível falar com o Connect ERP agora. Tente de novo em instantes.'] + $erpLoginVars());
        }
        if ($who === null) {
            $app['login']->failed('erp-sso', $ip);
            http_response_code(403);
            $view('login', ['error' => 'Seu usuário do ERP não tem acesso ao Talk, ou o link venceu. Peça a permissão "Atendimento por WhatsApp" ao administrador e entre de novo.']
                + $erpLoginVars());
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
    });
    $login = function () use ($app, $view, $csrf, $isLab, $erpSession, $erpLoginVars): never {
        $post = $_SERVER['REQUEST_METHOD'] === 'POST';
        if ($app['erp_login']->enabled()) {
            // e-mail (ou CPF) e senha do ERP, conferidos pelo ERP (ADR 0761 do ERP), ou o botão "Entrar pelo Connect ERP"
            $erpVars = $erpLoginVars() + ['erpPassword' => true];
            if ($post) {
                $csrf();
                $login = mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 160);
                $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                if ($app['login']->blocked(mb_strtolower($login), $ip)) {
                    http_response_code(429);
                    $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.', 'email' => $login] + $erpVars);
                }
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
        if ($post) {
            $csrf();
            $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if ($app['login']->blocked($email, $ip)) {
                http_response_code(429);
                $view('login', ['error' => 'Muitas tentativas. Espere 15 minutos e tente de novo.', 'isLab' => $isLab]);
            }
            $u = $app['db']->one('SELECT * FROM talk_users WHERE email = ? AND active = 1 AND is_bot = 0', [$email]); // a Jack não entra
            if ($u && password_verify((string) ($_POST['password'] ?? ''), $u['password_hash'])) {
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
        }
        $view('login', ['error' => null, 'isLab' => $isLab]);
    };
    $r->get('/login', $login);
    $r->post('/login', $login);
    $r->post('/logout', function () use ($csrf): never {
        $csrf();
        session_destroy();
        header('Location: /login');
        exit;
    });
    // troca de ambiente pelo alternador (ADR 0759 do ERP): o ERP emite o código de uso único e o navegador entra já logado
    $r->get('/ambiente/{env:[a-z][a-z0-9_-]{1,30}}', function (array $p) use ($app, $sessionOk): never {
        if (!$sessionOk()) {
            header('Location: /login');
            exit;
        }
        $url = $app['erp_login']->handoff($p['env'], $_SESSION['erp_session_key'] ?? null);
        header('Location: ' . ($url ?? rtrim((string) $app['env']('ERP_WEB_URL', ''), '/') . '/ambiente/' . $p['env']));
        exit;
    });

    // ------------------------------------------------------------ tempo real
    $r->get('/events', function () use ($app, $user, $isLab): never {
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
    });

    // ------------------------------------------------------------ foto do perfil do WhatsApp (1.13.0)
    // contato ou grupo; só com login (web ou app). O ?v= muda quando a foto muda, então o navegador guarda por um dia.
    $r->get('/media/foto/{kind:contato|grupo|membro}/{id}', function (array $p) use ($app, $user): never {
        $user();
        session_write_close();
        [$abs, $mime] = $app['photos']->file($p['kind'], $p['id']);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($abs));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, max-age=86400');
        readfile($abs);
        exit;
    });

    // ------------------------------------------------------------ arquivos (com conferência de acesso)
    // /media/grupo/{id}: arquivo que o Talk mandou num grupo (1.13.0); grupos são de toda a equipe
    $media = function (array $p) use ($app, $user): never {
        $me = $user();
        session_write_close();
        $file = !empty($p['group']) ? $app['groups']->mediaFor($p['id']) : $app['inbox']->mediaFor($me, $p['id']);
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
    };
    $r->get('/media/{id}', $media);
    $r->get('/media/grupo/{id}', fn (array $p) => $media($p + ['group' => true]));

    // ------------------------------------------------------------ simulador (só laboratório)
    if (!$isLab) {
        return;
    }
    $r->before('/lab/', fn () => $user());
    $r->post('/lab/simulate', function () use ($app, $json, $body, $upload, $csrf): never {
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
    });
    $r->get('/lab/customer', function () use ($app, $json): never {
        $phone = \ConnectTalk\Support\Phone::normalize(preg_replace('/\D+/', '', (string) ($_GET['phone'] ?? '')));
        $rows = $app['db']->all(
            "SELECT m.id, m.direction, m.type, m.body, m.media_path, m.media_name, m.ack, m.created_at, c.protocol FROM talk_messages m
             JOIN talk_conversations c ON c.id = m.conversation_id JOIN talk_contacts ct ON ct.id = c.contact_id
             WHERE ct.phone = ? AND m.direction <> 'internal' ORDER BY m.id DESC LIMIT 40",
            [$phone]
        );
        // o cliente só vê o que já foi enviado; "digitando…" enquanto houver mensagem na fila
        $rows = array_values(array_filter(array_reverse($rows), fn ($x) => $x['direction'] !== 'out' || $x['ack'] !== 'pending'));
        $typing = (bool) $app['db']->one(
            "SELECT o.id FROM talk_outbox o WHERE o.to_phone = ? AND o.status IN ('queued','sending')
               AND (o.typing_seconds = 0 AND o.next_attempt_at > NOW()) LIMIT 1",
            [$phone]
        );
        $json(['messages' => $rows, 'typing' => $typing]);
    });
};
