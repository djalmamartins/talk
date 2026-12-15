<?php
declare(strict_types=1);

/** Envio em massa (modelos da Meta e campanhas) e agendamentos. */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'me' => $me] = $h;
    $cs = $app['campaigns'];

    $r->get('/api/templates', fn () => $json($cs->templates($me)));
    $r->post('/api/templates', fn () => $json($cs->saveTemplate($me, $body())));
    $r->post('/api/templates/sync', fn () => $json($cs->syncTemplates($me, (int) ($body()['channel_id'] ?? 0))));
    $r->post('/api/templates/{id}', fn (array $p) => $json($cs->saveTemplate($me, $body(), $p['id'])));
    $r->post('/api/templates/{id}/delete', function (array $p) use ($cs, $json, $me): never {
        $cs->deleteTemplate($me, $p['id']);
        $json(['ok' => true]);
    });

    $r->get('/api/campaigns', fn () => $json($cs->list($me)));
    $r->post('/api/campaigns', fn () => $json($cs->save($me, $body())));
    $r->post('/api/campaigns/preview', fn () => $json($cs->preview($me, $body())));
    $r->get('/api/campaigns/{id}', fn (array $p) => $json($cs->one($me, $p['id'])));
    $r->post('/api/campaigns/{id}', fn (array $p) => $json($cs->save($me, $body(), $p['id'])));
    $r->get('/api/campaigns/{id}/recipients', fn (array $p) => $json($cs->recipients($me, $p['id'], (string) ($_GET['status'] ?? ''))));
    foreach (['start', 'pause', 'resume', 'cancel'] as $action) {
        $r->post("/api/campaigns/{id}/$action", fn (array $p) => $json($cs->$action($me, $p['id'])));
    }

    $sch = $app['schedules'];
    $r->get('/api/schedules', fn () => $json(['items' => $sch->list($me, $_GET), 'counts' => $sch->counts($me)]));
    $r->post('/api/schedules', fn () => $json($sch->save($me, $body())));
    $r->get('/api/schedules/{id}', fn (array $p) => $json($sch->one($me, $p['id'])));
    $r->post('/api/schedules/{id}', fn (array $p) => $json($sch->save($me, $body(), $p['id'])));
    $r->post('/api/schedules/{id}/cancel', fn (array $p) => $json($sch->cancel($me, $p['id'])));
};
