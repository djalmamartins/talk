<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\ErpLogin;
use ConnectTalk\Service\TeamService;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;

/** Login único pelo ERP (ADR 0006): só quem o ERP libera (talk.access) entra; o ERP pode tirar o acesso depois. */
final class ErpLoginTest extends DbTestCase
{
    private FakeHttpClient $erpHttp;
    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->erpHttp = new FakeHttpClient();
        $this->code = str_repeat('ab', 32);
    }

    private function login(bool $on = true): ErpLogin
    {
        return new ErpLogin($this->db, new ErpApi($this->erpHttp, 'https://erp.connect.lab/api/v1', 'TOKEN'), $on, 600, 'https://erp.connect.lab/');
    }

    private function erpSays(int $status, ?array $data = null): void
    {
        $this->erpHttp->responses[] = ['status' => $status, 'body' => json_encode($data !== null ? ['data' => $data] : ['error' => ['code' => 'not_found']])];
    }

    public function test_primeiro_login_cria_o_perfil_sem_setor(): void
    {
        $this->erpSays(200, ['id' => 41, 'name' => 'Ana Lima', 'email' => 'ana@connect.com.br']);
        $who = $this->login()->exchange($this->code, '10.0.0.5');
        $u = $this->db->one('SELECT * FROM talk_users WHERE id = ?', [$who['id']]);
        $this->assertSame(41, (int) $u['erp_user_id']);
        $this->assertSame('ana@connect.com.br', $u['email']);
        $this->assertNull($this->db->one('SELECT id FROM talk_staff WHERE user_id = ?', [$who['id']]), 'Papel e setores: o supervisor escolhe.');
        $this->assertSame('POST', $this->erpHttp->calls[0]['method']);
        $this->assertSame('https://erp.connect.lab/api/v1/talk/staff/login', $this->erpHttp->calls[0]['url']);
        $this->assertSame(['code' => $this->code], $this->erpHttp->calls[0]['body']);
        $this->assertNotNull($this->db->one("SELECT id FROM talk_audit_log WHERE action = 'erp_first_login' AND target_id = ?", [$who['id']]));
    }

    public function test_desenvolvedor_do_erp_entra_como_supervisor(): void
    {
        $this->erpSays(200, ['id' => 7, 'name' => 'Djalma Martins', 'email' => 'dev@connect.com.br', 'admin' => true]);
        $who = $this->login()->exchange($this->code);
        $this->assertTrue((new \ConnectTalk\Service\StaffRepository($this->db))->find($who['id'])->supervisor);
        $this->erpSays(200, ['id' => 7, 'name' => 'Djalma Martins', 'email' => 'dev@connect.com.br', 'admin' => true]);
        $this->assertNull($who['environments'], 'ERP sem a lista: alternador de antes.');
        $this->login()->exchange($this->code); // segundo login não duplica
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) n FROM talk_staff WHERE user_id = ? AND role = 'supervisor'", [$who['id']])['n']);
    }

    public function test_alternador_so_com_os_ambientes_que_a_pessoa_abre(): void
    {
        $this->erpSays(200, ['id' => 8, 'name' => 'Bia', 'email' => 'bia@connect.com.br', 'environments' => [
            ['key' => 'erp', 'label' => 'ERP Connect Condomínios', 'description' => 'Gestão administrativa'],
            ['key' => 'talk', 'label' => 'Talk', 'description' => 'Atendimento por WhatsApp'],
            ['key' => '../x', 'label' => 'ruim'],
        ]]);
        $who = $this->login()->exchange($this->code);
        $this->assertSame(['erp', 'talk'], array_column($who['environments'], 'key'));
        $items = ErpLogin::switcher([], $who['environments'], 'https://erp.connect.lab/');
        $this->assertSame('https://erp.connect.lab/ambiente/erp', $items[0]['href']);
        $this->assertSame(['/', true, 'Connect Talk'], [$items[1]['href'], $items[1]['current'], $items[1]['label']]);
        $this->assertNotContains('studio', array_column($items, 'key'));
        $fallback = [['key' => 'erp', 'href' => null]];
        $this->assertSame($fallback, ErpLogin::switcher($fallback, null, 'https://erp.connect.lab'));
    }

    public function test_foto_vem_do_erp(): void
    {
        $this->erpSays(200, ['id' => 9, 'name' => 'Caio', 'email' => 'caio@connect.com.br', 'photo' => 'https://erp.connect.lab/storage/avatars/9.jpg']);
        $who = $this->login()->exchange($this->code);
        $this->assertSame('https://erp.connect.lab/storage/avatars/9.jpg', $this->db->one('SELECT photo_url FROM talk_users WHERE id = ?', [$who['id']])['photo_url']);
        $this->erpSays(200, ['id' => 9, 'name' => 'Caio', 'email' => 'caio@connect.com.br', 'photo' => null]);
        $this->login()->exchange($this->code);
        $this->assertNull($this->db->one('SELECT photo_url FROM talk_users WHERE id = ?', [$who['id']])['photo_url'], 'Tirou a foto no ERP: some no Talk.');
        $this->assertNull(ErpLogin::photo('javascript:alert(1)'));
        $this->assertSame('https://erp.connect.lab/storage/images/cache/ana-80x80.webp?v=2',
            ErpLogin::photo('http://host.docker.internal:8088/storage/images/cache/ana-80x80.webp?v=2', 'https://erp.connect.lab/'), 'No lab, a foto abre pelo endereço web do ERP.');
        $this->assertNull(ErpLogin::photo('https://x/' . str_repeat('a', 600)));
    }

    public function test_troca_de_ambiente_pelo_codigo_do_erp(): void
    {
        $key = str_repeat('c', 64);
        $this->erpSays(200, ['id' => 8, 'name' => 'Bia', 'email' => 'bia@connect.com.br', 'session_key' => $key]);
        $who = $this->login()->exchange($this->code);
        $this->assertSame($key, $who['session_key']);
        $items = ErpLogin::switcher([], [['key' => 'erp', 'label' => 'ERP', 'description' => '']], 'https://erp.connect.lab', true);
        $this->assertSame('/ambiente/erp', $items[0]['href'], 'Passa pelo Talk, que pede o código ao ERP.');

        $this->erpSays(200, ['url' => 'https://erp.connect.lab/ambiente/entrar/erp/' . str_repeat('d', 64)]);
        $this->assertSame('https://erp.connect.lab/ambiente/entrar/erp/' . str_repeat('d', 64), $this->login()->handoff('erp', $key));
        $call = end($this->erpHttp->calls);
        $this->assertSame('https://erp.connect.lab/api/v1/talk/staff/handoff', $call['url']);
        $this->assertSame(['session_key' => $key, 'environment' => 'erp', 'erp_web_url' => 'https://erp.connect.lab'], $call['body']);

        $this->erpSays(404);
        $this->assertNull($this->login()->handoff('studio', $key), 'Recusado: cai no link direto do ERP.');
        $this->erpSays(200, ['url' => 'javascript:alert(1)']);
        $this->assertNull($this->login()->handoff('erp', $key));
        $this->assertNull($this->login()->handoff('erp', null), 'Sem a chave (ERP antigo), nem pergunta.');
    }

    public function test_login_com_a_senha_do_erp_na_tela_do_talk(): void
    {
        $this->erpSays(200, ['id' => 41, 'name' => 'Ana Lima', 'email' => 'ana@connect.com.br', 'session_key' => str_repeat('f', 64)]);
        $who = $this->login()->passwordLogin('ana@connect.com.br', 'Senha@123', '', '10.0.0.5');
        $this->assertSame(41, (int) $this->db->one('SELECT erp_user_id FROM talk_users WHERE id = ?', [$who['id']])['erp_user_id']);
        $this->assertSame(str_repeat('f', 64), $who['session_key']);
        $this->assertSame('https://erp.connect.lab/api/v1/talk/staff/password-login', $this->erpHttp->calls[0]['url']);
        $this->assertSame(['login' => 'ana@connect.com.br', 'password' => 'Senha@123', 'ip' => '10.0.0.5'], $this->erpHttp->calls[0]['body'], 'Sem otp vazio.');
        $this->assertNull($this->db->one("SELECT id FROM talk_audit_log WHERE details LIKE '%Senha@123%'"), 'A senha não fica gravada.');

        $this->erpHttp->responses[] = ['status' => 428, 'body' => json_encode(['error' => ['code' => 'otp_required', 'message' => 'Informe o código do aplicativo autenticador.']])];
        try {
            $this->login()->passwordLogin('ana@connect.com.br', 'Senha@123', null, '10.0.0.5');
            $this->fail('Pede o código.');
        } catch (DomainError $e) {
            $this->assertSame(428, $e->getCode());
        }
        $this->erpHttp->responses[] = ['status' => 401, 'body' => json_encode(['error' => ['code' => 'invalid_credentials', 'message' => 'E-mail ou senha inválidos, ou sem acesso ao Talk.']])];
        $this->expectExceptionMessage('E-mail ou senha inválidos, ou sem acesso ao Talk.');
        $this->login()->passwordLogin('ana@connect.com.br', 'errada', '123456', '10.0.0.5');
    }

    public function test_liga_pelo_email_o_supervisor_do_setup_e_depois_pelo_id(): void
    {
        $sup = $this->db->insert('talk_users', ['name' => 'Djalma', 'email' => 'djalma@connect.com.br', 'password_hash' => 'x']);
        $this->db->insert('talk_staff', ['user_id' => $sup, 'sector_id' => null, 'role' => 'supervisor']);
        $this->erpSays(200, ['id' => 7, 'name' => 'Djalma Martins', 'email' => 'djalma@connect.com.br']);
        $this->assertSame($sup, $this->login()->exchange($this->code)['id']);
        // trocou o e-mail no ERP: continua o mesmo perfil, pelo id
        $this->erpSays(200, ['id' => 7, 'name' => 'Djalma Martins', 'email' => 'outro@connect.com.br']);
        $this->assertSame($sup, $this->login()->exchange($this->code)['id']);
        $this->assertSame('Djalma Martins', $this->db->one('SELECT name FROM talk_users WHERE id = ?', [$sup])['name']);
    }

    public function test_recusa(): void
    {
        $this->erpSays(404);
        $this->assertNull($this->login()->exchange($this->code), 'ERP recusou (sem talk.access, vencido, usado).');
        $this->assertNull($this->login()->exchange('nao-e-codigo'), 'Código malformado nem vai ao ERP.');
        $this->assertCount(1, $this->erpHttp->calls);
        $this->assertNull($this->login(false)->exchange($this->code), 'TALK_LOGIN=senha.');

        $off = $this->db->insert('talk_users', ['name' => 'Saiu', 'email' => 'saiu@connect.com.br', 'password_hash' => 'x', 'erp_user_id' => 9, 'active' => 0]);
        $this->erpSays(200, ['id' => 9, 'name' => 'Saiu', 'email' => 'saiu@connect.com.br']);
        $this->assertNull($this->login()->exchange($this->code), 'Desativado no Talk não entra.');

        // e-mail de um perfil já ligado a outra conta do ERP: não toma o perfil
        $this->db->insert('talk_users', ['name' => 'Bia', 'email' => 'bia@connect.com.br', 'password_hash' => 'x', 'erp_user_id' => 10]);
        $this->erpSays(200, ['id' => 11, 'name' => 'Outra', 'email' => 'bia@connect.com.br']);
        $this->assertNull($this->login()->exchange($this->code));
        $this->assertGreaterThan(0, $off);
    }

    public function test_token_sem_escopo_ou_erp_fora_do_ar_avisam(): void
    {
        $this->erpHttp->responses[] = ['status' => 403, 'body' => json_encode(['error' => ['code' => 'insufficient_scope', 'message' => 'Este token não tem o escopo staff.login.']])];
        $this->expectException(\RuntimeException::class);
        $this->login()->exchange($this->code);
    }

    public function test_revalida_a_cada_10_minutos_e_mantem_se_o_erp_cair(): void
    {
        $id = $this->db->insert('talk_users', ['name' => 'Ana', 'email' => 'ana@connect.com.br', 'password_hash' => 'x', 'erp_user_id' => 41]);
        $login = $this->login();
        $checked = 1000;
        $this->assertTrue($login->revalidate($id, $checked, 1500), 'Antes de 10 minutos nem pergunta.');
        $this->assertCount(0, $this->erpHttp->calls);

        $this->erpSays(200, ['id' => 41, 'name' => 'Ana', 'email' => 'ana@connect.com.br', 'active' => true]);
        $this->assertTrue($login->revalidate($id, $checked, 1700));
        $this->assertSame(1700, $checked);
        $this->assertSame('https://erp.connect.lab/api/v1/talk/staff/41', $this->erpHttp->calls[0]['url']);

        $this->erpHttp->responses[] = new \RuntimeException('timeout');
        $this->assertTrue($login->revalidate($id, $checked, 2400), 'ERP fora do ar: a sessão continua.');
        $this->assertSame(2400 - 600 + ErpLogin::RETRY_SECONDS, $checked, 'Pergunta de novo só daqui a 2 minutos, não a cada pedido.');
        $calls = count($this->erpHttp->calls);
        $this->assertTrue($login->revalidate($id, $checked, 2401));
        $this->assertCount($calls, $this->erpHttp->calls, 'Com o ERP fora, o pedido seguinte não espera o ERP de novo.');

        $this->erpSays(200, ['id' => 41, 'name' => 'Ana', 'email' => 'ana@connect.com.br', 'active' => false]);
        $this->assertFalse($login->revalidate($id, $checked, 2400 + ErpLogin::RETRY_SECONDS), 'Tirou talk.access no ERP: sai.');

        $semErp = $this->db->insert('talk_users', ['name' => 'Local', 'email' => 'local@x.com', 'password_hash' => 'x']);
        $c = 0;
        $this->assertFalse($login->revalidate($semErp, $c, 5000), 'Com login pelo ERP, perfil sem conta do ERP não fica.');
        $this->assertTrue($this->login(false)->revalidate($semErp, $c, 5000));
    }

    public function test_sem_trocar_senha_com_login_pelo_erp(): void
    {
        $sup = $this->db->insert('talk_users', ['name' => 'Djalma', 'email' => 'sup@x.com', 'password_hash' => 'x', 'erp_user_id' => 7]);
        $team = new TeamService($this->db, new EventBus($this->db), '10.0.0.1', true);
        $this->expectException(DomainError::class);
        $team->changeOwnPassword($sup, 'x', 'novaSenha123');
    }

    public function test_equipe_vem_do_erp(): void
    {
        $ana = $this->db->insert('talk_users', ['name' => 'Ana', 'email' => 'ana@connect.com.br', 'password_hash' => 'x']); // cadastrada antes, pelo e-mail
        $old = $this->db->insert('talk_users', ['name' => 'Saiu', 'email' => 'saiu@connect.com.br', 'password_hash' => 'x', 'erp_user_id' => 9]);
        $conv = $this->inbound('oi');
        $this->db->run("UPDATE talk_conversations SET status = 'open', assigned_user_id = ? WHERE id = ?", [$old, $conv]);
        $this->erpSays(200, [['id' => 41, 'name' => 'Ana Lima', 'email' => 'ana@connect.com.br'], ['id' => 42, 'name' => 'Bruno', 'email' => 'bruno@connect.com.br']]);
        $r = $this->login()->syncTeam(1, '10.0.0.5');
        $this->assertSame(['added' => 1, 'updated' => 1, 'deactivated' => 1, 'total' => 2], $r);
        $this->assertSame('https://erp.connect.lab/api/v1/talk/staff', $this->erpHttp->calls[0]['url']);
        $this->assertSame(41, (int) $this->db->one('SELECT erp_user_id FROM talk_users WHERE id = ?', [$ana])['erp_user_id']);
        $this->assertSame('Ana Lima', $this->db->one('SELECT name FROM talk_users WHERE id = ?', [$ana])['name']);
        $this->assertNotNull($this->db->one("SELECT id FROM talk_users WHERE erp_user_id = 42 AND active = 1"));
        $this->assertSame(0, (int) $this->db->one('SELECT active FROM talk_users WHERE id = ?', [$old])['active'], 'Perdeu o acesso no ERP.');
        $this->assertSame('pending', $this->conv($conv)['status'], 'O atendimento dela volta para a fila.');

        // supervisor desativou a Ana no Talk: a próxima atualização não reativa
        $this->db->run('UPDATE talk_users SET active = 0 WHERE id = ?', [$ana]);
        $this->erpSays(200, [['id' => 41, 'name' => 'Ana Lima', 'email' => 'ana@connect.com.br'], ['id' => 42, 'name' => 'Bruno', 'email' => 'bruno@connect.com.br']]);
        $this->assertSame(['added' => 0, 'updated' => 0, 'deactivated' => 0, 'total' => 2], $this->login()->syncTeam());
        $this->assertSame(0, (int) $this->db->one('SELECT active FROM talk_users WHERE id = ?', [$ana])['active']);
    }

    public function test_equipe_no_modo_erp_so_muda_papel_e_setores(): void
    {
        $sup = $this->db->insert('talk_users', ['name' => 'Djalma', 'email' => 'sup@x.com', 'password_hash' => 'x', 'erp_user_id' => 7]);
        $this->db->insert('talk_staff', ['user_id' => $sup, 'sector_id' => null, 'role' => 'supervisor']);
        $ana = $this->db->insert('talk_users', ['name' => 'Ana Lima', 'email' => 'ana@connect.com.br', 'password_hash' => 'x', 'erp_user_id' => 41]);
        $team = new TeamService($this->db, new EventBus($this->db), '10.0.0.1', true);
        $team->saveUser(new StaffMember($sup, true), ['name' => 'Outro Nome', 'email' => 'outro@x.com', 'erp_user_id' => 99, 'role' => 'manager',
            'sector_ids' => [$this->sectors['Manutenção']]], $ana);
        $u = $this->db->one('SELECT * FROM talk_users WHERE id = ?', [$ana]);
        $this->assertSame(['Ana Lima', 'ana@connect.com.br', 41], [$u['name'], $u['email'], (int) $u['erp_user_id']]);
        $this->assertNotNull($this->db->one("SELECT id FROM talk_staff WHERE user_id = ? AND role = 'manager'", [$ana]));
        $this->expectException(DomainError::class);
        $team->saveUser(new StaffMember($sup, true), ['name' => 'Nova', 'email' => 'nova@x.com', 'role' => 'agent', 'sector_ids' => [$this->sectors['Financeiro']]]);
    }
}
