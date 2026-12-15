<?php
declare(strict_types=1);

/**
 * Jack (assistente): acertos e o Serviço da Jack (o que ela fez, o que não fez, sugestões). Só supervisor e gerentes;
 * gerente vê só o que passou pelos setores dele. Com a Jack desligada, tudo aqui responde 404 (menos os acertos).
 */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'me' => $me] = $h;

    $r->get('/api/jack/stats', function () use ($app, $json, $me): never {
        if (!$me->supervisor && $me->managerSectors === []) {
            $json(['error' => 'Só supervisor e gerentes veem os acertos da Jack.'], 403);
        }
        $json($app['jack']->stats(max(1, min(365, (int) ($_GET['days'] ?? 30))), $me->supervisor ? null : $me->managerSectors));
    });
    $r->before('/api/jack/', function (string $path) use ($app, $json, $me): void {
        if ($path === '/api/jack/stats') {
            return;
        }
        if ($app['jack']->mode() === 'off') {
            $json(['error' => 'A Jack está desligada.'], 404);
        }
        if (!$me->supervisor && $me->managerSectors === []) {
            $json(['error' => 'Só supervisor e gerentes acompanham o serviço da Jack.'], 403);
        }
    });
    // sugestões para a Jack melhorar
    $r->post('/api/jack/service/{id}/feedback', function (array $p) use ($app, $json, $body, $me): never {
        $b = $body();
        try {
            $json($app['jack_monitor']->suggest($me, $p['id'], (string) ($b['kind'] ?? 'outro'), (string) ($b['text'] ?? ''),
                !empty($b['expected_sector_id']) ? (int) $b['expected_sector_id'] : null), 201);
        } catch (\InvalidArgumentException $e) {
            $json(['error' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            $json(['error' => $e->getMessage()], 404);
        }
    });
    $r->get('/api/jack/feedback', fn () => $json($app['jack_monitor']->suggestions($me, (string) ($_GET['status'] ?? 'nova'))));
    $r->post('/api/jack/feedback/{id}/status', function (array $p) use ($app, $json, $body, $me): never {
        try {
            $json($app['jack_monitor']->review($me, $p['id'], (string) ($body()['status'] ?? '')));
        } catch (\InvalidArgumentException $e) {
            $json(['error' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            $json(['error' => $e->getMessage()], $me->supervisor ? 404 : 403);
        }
    });
    $r->get('/api/jack/service', fn () => $json($app['jack_monitor']->overview($me, (int) ($_GET['days'] ?? 1),
        (string) ($_GET['filter'] ?? 'all'), mb_substr((string) ($_GET['q'] ?? ''), 0, 60))));
    $r->get('/api/jack/service/{id}', function (array $p) use ($app, $json, $me): never {
        $d = $app['jack_monitor']->detail($me, $p['id']);
        $d === null ? $json(['error' => 'Conversa não encontrada.'], 404) : $json($d);
    });
};
