<?php
declare(strict_types=1);

/** Grupos do WhatsApp (1.12.0): toda a equipe com acesso ao Talk acompanha e responde, fora da fila. */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'upload' => $upload, 'me' => $me] = $h;
    $g = $app['groups'];
    $base = '/api/groups/{id}';

    $r->get('/api/groups', fn () => $json(['items' => $g->list($_GET['q'] ?? null, ($_GET['marcacoes'] ?? '') === '1')]));
    $messages = fn (array $p) => $json($g->messages($p['id'], isset($_GET['before']) ? (int) $_GET['before'] : null)
        + ['me' => ['id' => $me->userId, 'supervisor' => $me->supervisor]]);
    $r->get($base, $messages);
    $r->get("$base/messages", $messages);
    // "Dados do grupo", mídia/links/docs e pesquisar (como no WhatsApp)
    $r->get("$base/details", fn (array $p) => $json($g->details($p['id'])));
    $r->get("$base/media", fn (array $p) => $json($g->media($p['id'])));
    $r->get("$base/search", fn (array $p) => $json(['items' => $g->search($p['id'], (string) ($_GET['q'] ?? ''))]));
    // cadastros novos do ERP sem convite (sugestão; a equipe confirma)
    $r->get("$base/suggestions", fn (array $p) => $json($g->suggestions($p['id'], max(1, min(180, (int) ($_GET['dias'] ?? 30))))));
    // convite para entrar no grupo (só com a Connect administradora): GET diz se dá e mostra os últimos, POST manda
    $r->get("$base/invite", fn (array $p) => $json($g->inviteInfo($p['id'])));
    $r->post("$base/invite", function (array $p) use ($g, $json, $body, $me): never {
        $b = $body();
        $json($g->invite($me, $p['id'], !empty($b['contact_id']) ? (int) $b['contact_id'] : null,
            isset($b['phone']) ? (string) $b['phone'] : null, isset($b['text']) ? (string) $b['text'] : null,
            isset($b['name']) ? (string) $b['name'] : null), 201);
    });
    // condomínio do ERP ligado ao grupo e as assembleias dele (para a enquete virar prova na assembleia)
    $r->get("$base/assemblies", fn (array $p) => $json(['items' => $g->assemblies($p['id'])]));
    $r->post("$base/condominium", function (array $p) use ($g, $json, $body): never {
        $b = $body();
        $g->setCondominium($p['id'], !empty($b['id']) ? (int) $b['id'] : null, (string) ($b['name'] ?? ''));
        $json(['ok' => true]);
    });
    $r->post("$base/reply", function (array $p) use ($g, $json, $body, $me): never {
        $b = $body();
        $json($g->reply($me, $p['id'], (string) ($b['text'] ?? ''), isset($b['reply_to']) && $b['reply_to'] !== null ? (int) $b['reply_to'] : null,
            array_map('strval', (array) ($b['mentions'] ?? []))), 201);
    });
    $r->post("$base/attach", function (array $p) use ($g, $json, $upload, $me): never {
        [$bytes, $mime, $fname] = $upload();
        $json($g->sendFile($me, $p['id'], $bytes, $mime, $fname, isset($_POST['caption']) ? (string) $_POST['caption'] : null, ($_POST['voice'] ?? '') === '1'), 201);
    });
    $r->post("$base/contact", function (array $p) use ($g, $json, $body, $me): never { // cartão de contato (1.13.0)
        $b = $body();
        $json($g->sendContact($me, $p['id'], (string) ($b['name'] ?? ''), (string) ($b['phone'] ?? '')), 201);
    });
    $r->post("$base/poll", function (array $p) use ($g, $json, $body, $me): never {
        $b = $body();
        $json($g->poll($me, $p['id'], (string) ($b['question'] ?? ''), (array) ($b['options'] ?? []), !empty($b['multiple']),
            !empty($b['assembly_id']) ? ['assembly_id' => (int) $b['assembly_id'], 'item_id' => !empty($b['item_id']) ? (int) $b['item_id'] : null] : null), 201);
    });
    $r->post("$base/handled", fn (array $p) => $json(['handled' => $g->markHandled($me, $p['id'])]));
    $r->get('/api/group-polls/{id}', fn (array $p) => $json($g->pollResult($p['id'])));
    // responder em particular a quem escreveu no grupo: para onde vai e em quais setores a pessoa pode abrir
    $r->get('/api/groups/messages/{id}/private', function (array $p) use ($app, $g, $json, $me): never {
        $mine = $me->supervisor ? null : $me->sectors();
        $secs = array_values(array_filter($app['db']->all('SELECT id, name FROM talk_sectors WHERE active = 1 ORDER BY name'),
            static fn ($x) => $mine === null || in_array((int) $x['id'], $mine, true)));
        $json($g->privateTarget($p['id']) + ['sectors' => array_map(static fn ($x) => ['id' => (int) $x['id'], 'name' => $x['name']], $secs)]);
    });
};
