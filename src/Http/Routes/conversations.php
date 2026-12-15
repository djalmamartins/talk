<?php
declare(strict_types=1);

/**
 * Uma conversa: abrir, mensagens antigas, busca, fixar, favoritas, painel do contato, histórico, responder, anexar,
 * nota, transferir, encerrar, 2ª via, cadastro no ERP, chamado no SAC. Ler é GET; mudar é POST (com CSRF na web).
 */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'upload' => $upload, 'me' => $me] = $h;
    $svc = $app['conversations'];
    // assinatura das mensagens: o primeiro nome de quem mandou ("Djalma (Supervisor)" vira "Djalma")
    $signer = static fn (): string => explode(' (', (string) ($_SESSION['user_name'] ?? ''))[0];
    $base = '/api/conversations/{id}';

    // nova conversa (app): manda agora
    $r->post('/api/conversations/start', fn () => $json($app['schedules']->sendNow($me, $body()), 201));

    // ------------------------------------------------------------ ler
    $r->get($base, function (array $p) use ($app, $svc, $json, $me): never {
        $conv = $svc->get($p['id']);
        $messages = $app['inbox']->messages($me, $p['id']);
        $contact = $app['db']->one('SELECT id, name, phone, photo_at, erp_person_id, erp_snapshot FROM talk_contacts WHERE id = ?', [$conv['contact_id']]);
        $json(['conversation' => $conv, 'contact' => $contact, 'messages' => $messages,
            'can_act' => $app['policy']->canAct($me, $conv),
            'pinned' => (bool) $app['db']->one('SELECT 1 AS x FROM talk_conversation_pins WHERE user_id = ? AND conversation_id = ?', [$me->userId, $p['id']])]);
    });
    // mais antigas, ao rolar para cima (1.19.0)
    $r->get("$base/messages", fn (array $p) => $json(['messages' => $app['inbox']->messages($me, $p['id'], isset($_GET['before']) ? (int) $_GET['before'] : null)]));
    $r->get("$base/starred", fn (array $p) => $json(['messages' => $app['favorites']->starred($me, $p['id'])])); // favoritas (1.20.0)
    $r->get("$base/find", fn (array $p) => $json(['results' => $app['inbox']->searchIn($me, $p['id'], (string) ($_GET['q'] ?? ''))])); // busca (1.19.0)
    $r->get("$base/panel", fn (array $p) => $json($app['contacts']->panel($me, $p['id']) + ['sac' => $svc->sacStatus($p['id'], $me)]));
    $r->get("$base/history", fn (array $p) => $json($app['contacts']->history($me, $p['id'], (int) ($_GET['pagina'] ?? 1))));
    $r->get("$base/charges", fn (array $p) => $json($app['second_copy']->list($me, $p['id']))); // 2ª via: boletos em aberto

    // ------------------------------------------------------------ mudar
    $r->post("$base/pin", fn (array $p) => $json($app['favorites']->pin($me, $p['id'], (bool) ($body()['on'] ?? true)))); // fixar (1.20.0)
    $r->post("$base/accept", fn (array $p) => $json($svc->accept($p['id'], $me)));
    $r->post("$base/status", fn (array $p) => $json($svc->setStatus($p['id'], $me, (string) ($body()['status'] ?? ''))));
    $r->post("$base/priority", fn (array $p) => $json($svc->setPriority($p['id'], $me, (string) ($body()['priority'] ?? ''))));
    $r->post("$base/tags", fn (array $p) => $json($app['contacts']->setContactTags($me, $p['id'], (array) ($body()['tag_ids'] ?? []))));
    $r->post("$base/contactnotes", fn (array $p) => $json($app['contacts']->addNote($me, $p['id'], (string) ($body()['body'] ?? ''))));
    $r->post("$base/contact-notes/{note}/delete", function (array $p) use ($app, $json, $me): never {
        $app['contacts']->deleteNote($me, $p['id'], $p['note']);
        $json(['ok' => true]);
    });
    $r->post("$base/attach", function (array $p) use ($svc, $json, $upload, $me, $signer): never {
        [$bytes, $mime, $fname] = $upload();
        $json(['message_id' => $svc->sendFile($p['id'], $me, $bytes, $mime, $fname, isset($_POST['caption']) ? (string) $_POST['caption'] : null,
            ($_POST['sign'] ?? '1') !== '0' ? $signer() : null, ($_POST['voice'] ?? '') === '1')]);
    });
    $r->post("$base/reply", function (array $p) use ($svc, $json, $body, $me, $signer): never {
        $b = $body();
        $json(['message_id' => $svc->reply($p['id'], $me, (string) ($b['text'] ?? ''), ($b['sign'] ?? true) ? $signer() : null,
            !empty($b['reply_to']) ? (int) $b['reply_to'] : null)]);
    });
    // cartão de contato (1.13.0)
    $r->post("$base/contact", function (array $p) use ($app, $json, $body, $me): never {
        $b = $body();
        $json(['message_id' => $app['menu']->sendContact($me, $p['id'], (string) ($b['name'] ?? ''), (string) ($b['phone'] ?? ''))], 201);
    });
    $r->post("$base/transfer", function (array $p) use ($svc, $json, $body, $me): never {
        $b = $body();
        $json($svc->transfer($p['id'], $me, (int) ($b['sector_id'] ?? 0), isset($b['note']) ? (string) $b['note'] : null,
            !empty($b['user_id']) ? (int) $b['user_id'] : null, !isset($b['keep_history']) || (bool) $b['keep_history']));
    });
    $r->post("$base/close", fn (array $p) => $json($svc->close($p['id'], $me, $body()['resolution'] ?? null)));
    // 2ª via: manda o boleto escolhido ao cliente
    $r->post("$base/charges", function (array $p) use ($app, $json, $body, $me, $signer): never {
        $b = $body();
        $json($app['second_copy']->send($me, $p['id'], (int) ($b['charge_id'] ?? 0), ($b['sign'] ?? true) ? $signer() : null,
            !isset($b['pdf']) || (bool) $b['pdf']));
    });
    $r->post("$base/register", fn (array $p) => $json($app['contact_register']->register($me, $p['id'], $body(), $_SESSION['erp_session_key'] ?? null)));
    $r->post("$base/ticket", function (array $p) use ($svc, $json, $body, $me): never {
        $b = $body();
        $json($svc->openTicketNow($p['id'], $me, (string) ($b['subject'] ?? ''), (string) ($b['description'] ?? ''),
            ($b['sector_id'] ?? null) ? (int) $b['sector_id'] : null));
    });
    $r->post("$base/notes", fn (array $p) => $json(['message_id' => $svc->addNote($p['id'], $me, (string) ($body()['note'] ?? ''))]));
    $r->post("$base/read", function (array $p) use ($svc, $json, $me): never {
        $svc->markRead($p['id'], $me);
        $json(['ok' => true]);
    });
};
