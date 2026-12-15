<?php
declare(strict_types=1);

/** Configurações: horário de atendimento e feriados. */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'me' => $me] = $h;
    $hours = $app['hours'];

    $r->get('/api/settings/hours', fn () => $json($hours->overview($me)));
    $r->post('/api/settings/hours', fn () => $json($hours->save($me, $body())));
    $r->post('/api/settings/holidays', fn () => $json($hours->addHoliday($me, $body())));
    $r->post('/api/settings/holidays/import', fn () => $json($hours->importNational($me, (int) ($body()['year'] ?? 0))));
    $r->post('/api/settings/holidays/{id}/delete', fn (array $p) => $json($hours->deleteHoliday($me, $p['id'])));
};
