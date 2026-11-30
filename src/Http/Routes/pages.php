<?php
declare(strict_types=1);

/**
 * Telas do sistema. Cada uma precisa de login; algumas só para supervisor ou para quem faz envio em massa.
 * Sem permissão volta para a página inicial; sem login vai para /login.
 *
 * A página inicial é a Fila de atendimento (pedido do Djalma, 22/11/2026); Atendimentos fica em /atendimentos.
 * Links antigos com parâmetros (/?c=ID do chamado no SAC, /?aba=, /?abrir=) seguem abrindo Atendimentos.
 */

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Http\Router;

return static function (Router $r, array $app, callable $view, callable $sessionOk, bool $isLab): void {
    $anyone = static fn (StaffMember $me): bool => true;
    $bulk = static fn (StaffMember $me): bool => $me->supervisor || (bool) $me->managerSectors;
    $supervisor = static fn (StaffMember $me): bool => $me->supervisor;

    $pages = [
        '/' => [static fn (): string => ($_SERVER['QUERY_STRING'] ?? '') === '' ? 'queue' : 'inbox', $anyone],
        '/atendimentos' => ['inbox', $anyone],
        '/contatos' => ['contacts', $anyone],
        '/agendamentos' => ['schedules', $anyone],
        '/envios' => ['campaigns', $bulk],
        '/configuracoes' => ['settings', $supervisor],
        '/equipe' => ['team', $supervisor],
        '/conexoes' => ['channels', $supervisor],
        '/painel' => ['reports', $anyone],
        '/fila' => ['queue', $anyone],
        '/servico' => ['service', $bulk],
    ];
    // Jack desligada (1.5.0): o Serviço da Jack some e o endereço volta para o início
    if ($app['jack']->mode() === 'off') {
        $r->get('/servico', static function (): never {
            header('Location: /');
            exit;
        });
    }
    foreach ($pages as $path => [$name, $allowed]) {
        $r->get($path, function () use ($app, $view, $sessionOk, $isLab, $name, $allowed): void {
            if (!$sessionOk()) {
                header('Location: /login');
                exit;
            }
            if (!$allowed($app['staff']->find((int) $_SESSION['user_id']))) {
                header('Location: /');
                exit;
            }
            $view(is_string($name) ? $name : $name(), ['isLab' => $isLab, 'userName' => $_SESSION['user_name'] ?? '']);
        });
    }
};
