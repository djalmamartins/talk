<?php
declare(strict_types=1);

/** Equipe (supervisor): pessoas, setores, auditoria, equipe vinda do ERP e a própria senha. */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'me' => $me] = $h;
    $team = $app['team'];

    $r->post('/api/me/password', function () use ($team, $json, $body, $me): never {
        $b = $body();
        $team->changeOwnPassword($me->userId, (string) ($b['current'] ?? ''), (string) ($b['new'] ?? ''));
        $_SESSION['auth_at'] = time(); // esta sessão continua; as outras caem
        $json(['ok' => true]);
    });
    // Equipe vinda do ERP (1.5.0): só o supervisor puxa a lista
    $r->post('/api/team/erp-sync', function () use ($app, $json, $me): never {
        if (!$me->supervisor) {
            $json(['error' => 'Só o supervisor atualiza a equipe.'], 403);
        }
        try {
            $json($app['erp_login']->syncTeam($me->userId, $_SERVER['REMOTE_ADDR'] ?? null));
        } catch (\Throwable $e) {
            error_log('[talk] equipe do ERP: ' . $e->getMessage());
            $json(['error' => 'Não foi possível buscar a equipe no Connect ERP agora.'], 502);
        }
    });
    // Jack desligada: ela não aparece na equipe
    $r->get('/api/team/users', fn () => $json(array_values(array_filter($team->users($me),
        static fn (array $u): bool => $app['jack']->mode() !== 'off' || empty($u['bot'])))));
    $r->post('/api/team/users', fn () => $json($team->saveUser($me, $body())));
    $r->get('/api/team/users/{id}', fn (array $p) => $json($team->user($me, $p['id'])));
    // quem muda o próprio cadastro continua logado, com o nome novo
    $self = static function (int $uid, array $res) use ($me): array {
        if ($uid === $me->userId) {
            $_SESSION['auth_at'] = time();
            $_SESSION['user_name'] = $res['name'];
        }
        return $res;
    };
    $r->post('/api/team/users/{id}', fn (array $p) => $json($self($p['id'], $team->saveUser($me, $body(), $p['id']))));
    $r->post('/api/team/users/{id}/activate', fn (array $p) => $json($self($p['id'], $team->setActive($me, $p['id'], true))));
    $r->post('/api/team/users/{id}/deactivate', fn (array $p) => $json($self($p['id'], $team->setActive($me, $p['id'], false))));
    $r->get('/api/team/sectors', fn () => $json($team->sectors($me)));
    $r->post('/api/team/sectors', fn () => $json($team->saveSector($me, $body())));
    $r->get('/api/team/sectors/{id}', fn (array $p) => $json($team->sector($me, $p['id'])));
    $r->post('/api/team/sectors/{id}', fn (array $p) => $json($team->saveSector($me, $body(), $p['id'])));
    $r->post('/api/team/sectors/{id}/activate', fn (array $p) => $json($team->setSectorActive($me, $p['id'], true)));
    $r->post('/api/team/sectors/{id}/deactivate', fn (array $p) => $json($team->setSectorActive($me, $p['id'], false)));
    $r->get('/api/team/audit', fn () => $json($team->auditLog($me, (int) ($_GET['limit'] ?? 50))));
};
