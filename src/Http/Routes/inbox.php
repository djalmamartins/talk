<?php
declare(strict_types=1);

/**
 * Rotas do dia a dia do atendimento: quem sou eu, avisos, lista de conversas, busca, fila, contatos, etiquetas,
 * mensagens rápidas, relatórios, condomínios do ERP e o menu da mensagem (estrela, reagir, apagar, editar, encaminhar).
 */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'me' => $me] = $h;

    $r->get('/api/me', function () use ($app, $json, $me): never {
        $names = [];
        foreach ($app['db']->all('SELECT id, name FROM talk_users') as $u) {
            $names[(int) $u['id']] = $u['name'];
        }
        $json([
            'user' => ['id' => $me->userId, 'name' => $_SESSION['user_name'] ?? '', 'supervisor' => $me->supervisor,
                'agent_sectors' => $me->agentSectors, 'manager_sectors' => $me->managerSectors],
            'sectors' => $app['db']->all('SELECT id, name, menu_key, color FROM talk_sectors WHERE active = 1 ORDER BY menu_key'),
            'users' => $names,
            // para "Trocar atendente": quem atende em cada setor
            'staff' => $app['db']->all(
                "SELECT s.user_id, u.name, s.sector_id, s.role FROM talk_staff s JOIN talk_users u ON u.id = s.user_id
                  WHERE u.active = 1 AND u.is_bot = 0 ORDER BY u.name"
            ),
        ]);
    });
    $r->get('/api/notifications', fn () => $json($app['notifications']->for($me)));
    $r->get('/api/conversations', function () use ($app, $json, $me): never {
        $sector = isset($_GET['sector']) && $_GET['sector'] !== '' ? (int) $_GET['sector'] : null;
        $tag = isset($_GET['tag']) && $_GET['tag'] !== '' ? (int) $_GET['tag'] : null;
        $json($app['inbox']->list($me, (string) ($_GET['tab'] ?? 'pending'), $sector, tagId: $tag));
    });
    $r->get('/api/search', fn () => $json($app['inbox']->search($me, $_GET)));
    $r->get('/api/queue', fn () => $json($app['queue']->overview($me)));

    // condomínios e unidades do ERP para o "Cadastrar no ERP" (o ERP é a fonte; nada fica guardado aqui)
    $r->get('/api/erp/condominios', fn () => $json(['items' => $app['contact_register']->condominiums()]));
    $r->get('/api/erp/condominios/{id}/unidades', fn (array $p) => $json(['items' => $app['contact_register']->units($p['id'])]));

    // contatos
    $cb = $app['contactbook'];
    $r->get('/api/contacts', fn () => $json($cb->list($me, $_GET)));
    $r->get('/api/contacts/{id}', fn (array $p) => $json($cb->show($me, $p['id'])));
    $r->post('/api/contacts/{id}/rename', fn (array $p) => $json($cb->rename($me, $p['id'], (string) ($body()['name'] ?? ''))));
    $r->post('/api/contacts/{id}/block', function (array $p) use ($cb, $me, $json, $body): never {
        $b = $body();
        $json($cb->block($me, $p['id'], isset($b['reason']) ? (string) $b['reason'] : null));
    });
    $r->post('/api/contacts/{id}/unblock', fn (array $p) => $json($cb->unblock($me, $p['id'])));

    // etiquetas e mensagens rápidas
    $r->get('/api/tags', fn () => $json($app['contacts']->tags()));
    $r->post('/api/tags', fn () => $json($app['contacts']->saveTag($me, $body())));
    $r->post('/api/tags/{id}', fn (array $p) => $json($app['contacts']->saveTag($me, $body(), $p['id'])));
    $r->post('/api/tags/{id}/delete', function (array $p) use ($app, $me, $json): never {
        $app['contacts']->deleteTag($me, $p['id']);
        $json(['ok' => true]);
    });
    $r->get('/api/quick-messages', fn () => $json($app['quick']->available($me)));
    $r->post('/api/quick-messages', fn () => $json($app['quick']->save($me, $body())));
    $r->post('/api/quick-messages/{id}', fn (array $p) => $json($app['quick']->save($me, $body(), $p['id'])));
    $r->post('/api/quick-messages/{id}/delete', function (array $p) use ($app, $me, $json): never {
        $app['quick']->delete($me, $p['id']);
        $json(['ok' => true]);
    });

    // relatórios
    $r->get('/api/reports', fn () => $json($app['reports']->summary($me, $_GET)));
    $r->get('/api/reports/export.csv', function () use ($app, $me): never {
        $csvBody = $app['reports']->exportCsv($me, $_GET);
        $day = static fn (string $k): string => (string) preg_replace('/[^0-9-]/', '', (string) ($_GET[$k] ?? ''));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="atendimentos-' . $day('from') . '-' . $day('to') . '.csv"');
        echo $csvBody;
        exit;
    });

    // estrela na mensagem do atendimento (1.20.0): só para quem marcou
    $r->post('/api/messages/{id}/star', fn (array $p) => $json($app['favorites']->star($me, $p['id'], (bool) ($body()['on'] ?? true))));
    // menu da mensagem (1.13.0): reagir, apagar, editar, encaminhar (atendimento e grupos) e responder em particular
    foreach (['messages' => false, 'groups/messages' => true] as $prefix => $group) {
        $svc = $group ? $app['groups'] : $app['menu'];
        $r->post("/api/$prefix/{id}/react", fn (array $p) => $json($svc->react($me, $p['id'], (string) ($body()['emoji'] ?? ''))));
        $r->post("/api/$prefix/{id}/delete", fn (array $p) => $json(['ok' => true] + ($svc->revoke($me, $p['id']) ?? [])));
        $r->post("/api/$prefix/{id}/edit", fn (array $p) => $json(['ok' => true] + ($svc->edit($me, $p['id'], (string) ($body()['text'] ?? '')) ?? [])));
        $r->post("/api/$prefix/{id}/forward", fn (array $p) => $json(['sent' => $app['menu']->forward($me, $group ? 'grupo' : 'conversa', $p['id'], (array) ($body()['to'] ?? []))]));
    }
    // destinos para encaminhar: conversas que a pessoa pode responder e os grupos
    $r->get('/api/forward-targets', function () use ($app, $json, $me): never {
        $q = trim((string) ($_GET['q'] ?? ''));
        $convs = array_values(array_filter(
            array_merge($app['inbox']->list($me, 'mine', null, 60), $app['inbox']->list($me, 'pending', null, 60)),
            static fn ($c) => $q === '' || mb_stripos((string) $c['contact_name'] . ' ' . $c['phone'] . ' ' . $c['protocol'], $q) !== false
        ));
        $json(['conversations' => array_map(static fn ($c) => ['id' => (int) $c['id'], 'name' => $c['contact_name'] ?: $c['phone'], 'phone' => $c['phone'],
            'protocol' => $c['protocol'], 'contact_id' => (int) $c['contact_id'], 'photo_at' => $c['contact_photo_at'], 'status' => $c['status']], array_slice($convs, 0, 40)),
            'groups' => array_map(static fn ($g) => ['id' => $g['id'], 'name' => $g['name'], 'photo_at' => $g['photo_at']], array_slice($app['groups']->list($q !== '' ? $q : null), 0, 40))]);
    });
};
