<?php
declare(strict_types=1);

/**
 * Rotas da Jack: acertos (stats) e o Serviço da Jack (o que ela fez, o que não fez, respostas e sugestões de melhoria).
 * Jack desligada: tudo some (404), menos os acertos. O serviço é só para supervisor e gerentes de setor.
 */

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Http\Router;

return static function (Router $r, array $app, StaffMember $me, callable $json, callable $body): void {
    $boss = $me->supervisor || $me->managerSectors !== [];
    $r->before('/api/jack/', function (string $path) use ($app, $json, $boss): void {
        if ($path === '/api/jack/stats') {
            return;
        }
        if ($app['jack']->mode() === 'off') {
            $json(['error' => 'A Jack está desligada.'], 404);
        }
        if (!$boss) {
            $json(['error' => 'Só supervisor e gerentes acompanham o serviço da Jack.'], 403);
        }
    });

    $r->get('/api/jack/stats', function () use ($app, $me, $json, $boss) {
        if (!$boss) {
            $json(['error' => 'Só supervisor e gerentes veem os acertos da Jack.'], 403);
        }
        // gerente vê só o que passou pelos setores dele; supervisor vê tudo
        $json($app['jack']->stats(max(1, min(365, (int) ($_GET['days'] ?? 30))), $me->supervisor ? null : $me->managerSectors));
    });

    $monitor = $app['jack_monitor'];
    // erro de quem preencheu = 422; conversa ou sugestão que não existe (ou de outro setor) = 404
    $guarded = static function (callable $fn, int $notFound = 404) use ($json): never {
        try {
            $json(...$fn());
        } catch (\InvalidArgumentException $e) {
            $json(['error' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            $json(['error' => $e->getMessage()], $notFound);
        }
    };
    // sugestões para a Jack melhorar
    $r->post('/api/jack/service/{id}/feedback', function (array $p) use ($monitor, $me, $body, $guarded) {
        $b = $body();
        $guarded(fn () => [$monitor->suggest($me, $p['id'], (string) ($b['kind'] ?? 'outro'), (string) ($b['text'] ?? ''),
            !empty($b['expected_sector_id']) ? (int) $b['expected_sector_id'] : null), 201]);
    });
    $r->get('/api/jack/feedback', fn () => $json($monitor->suggestions($me, (string) ($_GET['status'] ?? 'nova'))));
    $r->post('/api/jack/feedback/{id}/status', fn (array $p) => $guarded(
        fn () => [$monitor->review($me, $p['id'], (string) ($body()['status'] ?? ''))],
        $me->supervisor ? 404 : 403,
    ));
    $r->get('/api/jack/service', fn () => $json($monitor->overview($me, (int) ($_GET['days'] ?? 1), (string) ($_GET['filter'] ?? 'all'),
        mb_substr((string) ($_GET['q'] ?? ''), 0, 60))));
    $r->get('/api/jack/service/{id}', function (array $p) use ($monitor, $me, $json) {
        $d = $monitor->detail($me, $p['id']);
        $d === null ? $json(['error' => 'Conversa não encontrada.'], 404) : $json($d);
    });
};
