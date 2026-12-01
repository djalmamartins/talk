<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Erp\ErpRegistry;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\ContactRegister;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;

/** "Cadastrar no ERP" (ADR 0745 do ERP): o ERP cadastra em nome do atendente; o Talk só liga o contato depois. */
final class ContactRegisterTest extends DbTestCase
{
    private FakeHttpClient $erpHttp;
    private ContactRegister $reg;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->erpHttp = new FakeHttpClient();
        $this->reg = new ContactRegister($this->db, new AccessPolicy(), new ErpRegistry(new ErpApi($this->erpHttp, 'https://erp.test/api/v1', 'ctk_x')));
        $this->key = str_repeat('e', 64);
    }

    private function mine(): int
    {
        $id = $this->routed('meu portão quebrou');
        $this->svc->accept($id, $this->agent(10, 'Manutenção'));
        return $id;
    }

    public function test_cadastra_no_erp_e_liga_o_contato(): void
    {
        $conv = $this->mine();
        $this->erpHttp->responses = [['status' => 201, 'body' => json_encode(['data' => ['id' => 55, 'name' => 'Maria Souza', 'relationship' => 'tenant', 'email' => null,
            'condominium' => ['id' => 3, 'name' => 'Residencial Alpha'], 'unit' => ['id' => 9, 'label' => 'A 101']]])]];
        $r = $this->reg->register($this->agent(10, 'Manutenção'), $conv, ['condominium_id' => 3, 'unit_id' => 9, 'relationship' => 'tenant', 'name' => 'Maria Souza', 'document' => '', 'email' => ''], $this->key);
        $this->assertSame(55, $r['erp_person_id']);
        $this->assertSame('https://erp.test/api/v1/talk/residents', $this->erpHttp->calls[0]['url']);
        $this->assertSame(['session_key' => $this->key, 'condominium_id' => 3, 'unit_id' => 9, 'relationship' => 'tenant', 'name' => 'Maria Souza', 'phone' => '5531999998888'], $this->erpHttp->calls[0]['body']);
        $ct = $this->db->one('SELECT c.* FROM talk_contacts c JOIN talk_conversations v ON v.contact_id = c.id WHERE v.id = ?', [$conv]);
        $this->assertSame(55, (int) $ct['erp_person_id']);
        $this->assertSame('Maria Souza', $ct['name']);
        $this->assertSame(['vinculo' => 'tenant', 'condominio' => 'Residencial Alpha', 'unidade' => 'A 101', 'condominio_id' => 3, 'unidade_id' => 9], json_decode($ct['erp_snapshot'], true));
        $this->assertNotNull($this->db->one("SELECT id FROM talk_audit_log WHERE action = 'erp_register_contact' AND target_id = ?", [(int) $ct['id']]));

        $this->expectExceptionMessage('já está no cadastro');
        $this->reg->register($this->agent(10, 'Manutenção'), $conv, ['name' => 'Outra'], $this->key);
    }

    public function test_o_erp_recusa_e_o_atendente_ve_o_motivo_sem_ligar_o_contato(): void
    {
        $conv = $this->mine();
        $this->erpHttp->responses = [['status' => 422, 'body' => json_encode(['error' => ['code' => 'validation_failed', 'message' => 'Este CPF/CNPJ já está cadastrado para outra pessoa.']])]];
        try {
            $this->reg->register($this->agent(10, 'Manutenção'), $conv, ['condominium_id' => 3, 'relationship' => 'owner', 'name' => 'Maria Souza', 'document' => '123'], $this->key);
            $this->fail('Deveria recusar.');
        } catch (DomainError $e) {
            $this->assertSame('Este CPF/CNPJ já está cadastrado para outra pessoa.', $e->getMessage());
        }
        $this->erpHttp->responses = [['status' => 403, 'body' => json_encode(['error' => ['code' => 'insufficient_scope', 'message' => 'Este token não tem o escopo people.write.']])]];
        try {
            $this->reg->register($this->agent(10, 'Manutenção'), $conv, ['condominium_id' => 3, 'relationship' => 'owner', 'name' => 'Maria Souza'], $this->key);
            $this->fail('Deveria recusar.');
        } catch (DomainError $e) {
            $this->assertStringContainsString('Integrações', $e->getMessage());
        }
        $this->assertNull($this->db->one('SELECT erp_person_id FROM talk_contacts WHERE erp_person_id IS NOT NULL'));
    }

    public function test_so_quem_pode_agir_e_com_a_chave_do_login(): void
    {
        $conv = $this->routed('meu portão quebrou');
        try {
            $this->reg->register($this->agent(11, 'Financeiro'), $conv, ['name' => 'Maria Souza'], $this->key);
            $this->fail('Outro setor não cadastra.');
        } catch (DomainError $e) {
            $this->assertSame(403, $e->getCode());
        }
        $this->svc->accept($conv, $this->agent(10, 'Manutenção'));
        $this->expectExceptionMessage('entre de novo');
        $this->reg->register($this->agent(10, 'Manutenção'), $conv, ['name' => 'Maria Souza'], null);
    }

    public function test_condominios_e_unidades_vem_do_erp(): void
    {
        $this->erpHttp->responses = [
            ['status' => 200, 'body' => json_encode(['data' => [['id' => 3, 'name' => 'Residencial Alpha']], 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 1]])],
            ['status' => 200, 'body' => json_encode(['data' => [['id' => 9, 'label' => 'A 101']], 'meta' => ['page' => 1, 'per_page' => 1, 'total' => 2]])],
            ['status' => 200, 'body' => json_encode(['data' => [['id' => 10, 'label' => 'A 102']], 'meta' => ['page' => 2, 'per_page' => 1, 'total' => 2]])],
        ];
        $this->assertSame([['id' => 3, 'name' => 'Residencial Alpha']], $this->reg->condominiums());
        $this->assertSame([9, 10], array_column($this->reg->units(3), 'id'), 'Todas as páginas de unidades.');
        $this->assertSame('https://erp.test/api/v1/talk/condominiums/3/units?page=2', $this->erpHttp->calls[2]['url']);
    }
}
