<?php
declare(strict_types=1);

/**
 * Rotas do app do celular depois do login (docs/app-movel.md): endereço de notificação do aparelho e Sair.
 * Só valem com o token do app (Authorization: Bearer). A entrada do app (config, token, login) fica em web.php.
 */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, ?array $appToken, callable $json, callable $body): void {
    $r->before('/api/app/', function () use ($appToken, $json): void {
        if ($appToken === null) {
            $json(['error' => 'Só pelo app.'], 400);
        }
    });
    $r->post('/api/app/push', function () use ($app, $appToken, $json, $body) {
        $app['app_tokens']->setPushToken($appToken['id'], (string) ($body()['push_token'] ?? ''));
        $json(['ok' => true]);
    });
    $r->post('/api/app/logout', function () use ($app, $appToken, $json) {
        $app['app_tokens']->revoke($appToken['id']);
        $json(['ok' => true]);
    });
};
