<?php
declare(strict_types=1);

/** App do celular depois do login: endereço de notificação do aparelho e Sair (só com o token do app). */

use ConnectTalk\Http\Router;

return static function (Router $r, array $app, array $h): void {
    ['json' => $json, 'body' => $body, 'appToken' => $appToken] = $h;
    $r->before('/api/app/', function () use ($appToken, $json): void {
        if ($appToken === null) {
            $json(['error' => 'Só pelo app.'], 400);
        }
    });
    $r->post('/api/app/push', function () use ($app, $json, $body, $appToken): never {
        $app['app_tokens']->setPushToken($appToken['id'], (string) ($body()['push_token'] ?? ''));
        $json(['ok' => true]);
    });
    $r->post('/api/app/logout', function () use ($app, $json, $appToken): never {
        $app['app_tokens']->revoke($appToken['id']);
        $json(['ok' => true]);
    });
};
