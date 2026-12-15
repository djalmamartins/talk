<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function test_acha_rota_pelo_metodo_e_extrai_parametros(): void
    {
        $r = new Router();
        $got = null;
        $r->get('/api/conversations/{id}', function (array $p) use (&$got) { $got = ['detalhe', $p]; });
        $r->post('/api/conversations/{id}/contact-notes/{note}/delete', function (array $p) use (&$got) { $got = ['apaga', $p]; });

        $this->assertTrue($r->dispatch('GET', '/api/conversations/12'));
        $this->assertSame(['detalhe', ['id' => 12]], $got);
        $this->assertTrue($r->dispatch('POST', '/api/conversations/3/contact-notes/9/delete'));
        $this->assertSame(['apaga', ['id' => 3, 'note' => 9]], $got);
    }

    public function test_nao_acha_metodo_errado_nem_parametro_que_nao_e_numero(): void
    {
        $r = new Router();
        $r->post('/api/conversations/{id}/accept', fn () => null);
        $this->assertFalse($r->dispatch('GET', '/api/conversations/1/accept'), 'GET não executa ação (sem CSRF)');
        $this->assertFalse($r->dispatch('POST', '/api/conversations/abc/accept'));
        $this->assertFalse($r->dispatch('POST', '/api/conversations/1/accept/x'));
    }

    public function test_parametro_com_regex_fica_texto(): void
    {
        $r = new Router();
        $got = null;
        $r->get('/ambiente/entrar/talk/{code:[a-f0-9]{64}}', function (array $p) use (&$got) { $got = $p; });
        $code = str_repeat('ab', 32);
        $this->assertTrue($r->dispatch('GET', "/ambiente/entrar/talk/$code"));
        $this->assertSame(['code' => $code], $got);
        $this->assertFalse($r->dispatch('GET', '/ambiente/entrar/talk/' . str_repeat('z', 64)));
        $this->assertFalse($r->dispatch('GET', '/ambiente/entrar/talk/abc'));
    }

    public function test_before_roda_para_o_prefixo_antes_das_rotas(): void
    {
        $r = new Router();
        $log = [];
        $r->before('/api/jack/', function (string $path) use (&$log) { $log[] = "antes $path"; });
        $r->get('/api/jack/service', function () use (&$log) { $log[] = 'rota'; });
        $r->get('/api/me', function () use (&$log) { $log[] = 'me'; });
        $r->dispatch('GET', '/api/jack/service');
        $r->dispatch('GET', '/api/me');
        $r->dispatch('POST', '/api/jack/nada');
        $this->assertSame(['antes /api/jack/service', 'rota', 'me', 'antes /api/jack/nada'], $log);
    }

    public function test_allowed_diz_os_metodos_do_caminho(): void
    {
        $r = new Router();
        $r->get('/api/groups/{id}/invite', fn () => null);
        $r->post('/api/groups/{id}/invite', fn () => null);
        $r->post('/api/groups/{id}/reply', fn () => null);
        $this->assertSame(['POST'], $r->allowed('/api/groups/7/reply'));
        $this->assertSame(['GET', 'POST'], $r->allowed('/api/groups/7/invite'));
        $this->assertSame([], $r->allowed('/api/groups/7/nada'));
    }
}
