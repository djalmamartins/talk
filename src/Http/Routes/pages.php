<?php
declare(strict_types=1);

/**
 * Telas (HTML). Sem login vão para /login; as de supervisor (e de gerente, em Envios e Serviço da Jack) voltam para o
 * início quando a pessoa não pode. A página inicial é a Fila (pedido do Djalma, 22/11/2026); Atendimentos fica em
 * /atendimentos, e links antigos com parâmetros (/?c=, /?aba=, /?abrir=) seguem abrindo Atendimentos.
 */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['view' => $view, 'sessionOk' => $sessionOk, 'isLab' => $isLab] = $h;

    // $who: null = todos; 'supervisor'; 'manager' = supervisor ou gerente de setor
    $page = static function (string $view_, ?string $who = null) use ($app, $view, $sessionOk, $isLab): \Closure {
        return static function () use ($app, $view, $sessionOk, $isLab, $view_, $who): never {
            if (!$sessionOk()) {
                header('Location: /login');
                exit;
            }
            if ($who !== null) {
                $me = $app['staff']->find((int) $_SESSION['user_id']);
                if (!$me->supervisor && ($who === 'supervisor' || !$me->managerSectors)) {
                    header('Location: /');
                    exit;
                }
            }
            $view($view_, ['isLab' => $isLab, 'csrf' => $_SESSION['csrf'], 'userName' => $_SESSION['user_name'] ?? '']);
        };
    };
    $queue = $page('queue');
    $inbox = $page('inbox');
    $r->get('/', fn () => (($_SERVER['QUERY_STRING'] ?? '') === '' ? $queue : $inbox)());
    $r->get('/fila', $queue);
    $r->get('/atendimentos', $inbox);
    $r->get('/grupos', $page('groups')); // grupos do WhatsApp: acompanhar e responder, fora da fila (1.12.0)
    $r->get('/contatos', $page('contacts'));
    $r->get('/agendamentos', $page('schedules'));
    $r->get('/painel', $page('reports'));
    $r->get('/envios', $page('campaigns', 'manager'));
    $r->get('/configuracoes', $page('settings', 'supervisor'));
    $r->get('/equipe', $page('team', 'supervisor'));
    $r->get('/conexoes', $page('channels', 'supervisor'));
    $service = $page('service', 'manager');
    $r->get('/servico', function () use ($app, $service): never {
        if ($app['jack']->mode() === 'off') { // Jack desligada: a tela some
            header('Location: /');
            exit;
        }
        $service();
    });
};
