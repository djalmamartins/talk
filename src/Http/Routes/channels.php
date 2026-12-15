<?php
declare(strict_types=1);

/** Conexões do WhatsApp (supervisor): números, QR Code, estado, número padrão, envio de boletos. */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'me' => $me] = $h;
    $ch = $app['channels'];

    $r->get('/api/channels', fn () => $json($ch->list($me)));
    $r->post('/api/channels', fn () => $json($ch->save($me, $body())));
    $r->get('/api/channels/{id}', fn (array $p) => $json($ch->one($me, $p['id'])));
    $r->post('/api/channels/{id}', fn (array $p) => $json($ch->save($me, $body(), $p['id'])));
    $r->post('/api/channels/{id}/delete', function (array $p) use ($ch, $json, $me): never {
        $ch->delete($me, $p['id']);
        $json(['ok' => true]);
    });
    foreach (['connect' => 'connect', 'state' => 'refresh', 'logout' => 'logout', 'default' => 'setDefault', 'boletos' => 'setBoletos',
        'toggle' => 'toggle', 'simulate-scan' => 'simulateScan'] as $action => $fn) {
        $r->post("/api/channels/{id}/$action", fn (array $p) => $json($ch->$fn($me, $p['id'])));
    }
};
