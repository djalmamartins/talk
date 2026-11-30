<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Contracts\ContactDirectory;

/** Cadastro do contato conferido de novo no ERP a cada 12 h (1.7.0): mudou de unidade, o Talk fica sabendo. */
final class ErpContactRefreshTest extends DbTestCase
{
    private function directory(): object
    {
        return new class implements ContactDirectory {
            public int $calls = 0;
            public ?array $person = ['person_id' => 5, 'name' => 'Maria Silva', 'details' => ['condominio' => 'Res. Jardins', 'unidade' => 'A 101']];
            public function findByPhone(array $p): ?array { $this->calls++; return $this->person; }
        };
    }

    private function snapshot(): array
    {
        return json_decode((string) $this->db->one("SELECT erp_snapshot FROM talk_contacts WHERE phone = '5531999998888'")['erp_snapshot'], true);
    }

    public function test_confere_de_novo_so_depois_de_12_horas(): void
    {
        $dir = $this->directory();
        $this->svc = $this->makeService($dir);
        $this->inbound('oi');
        $this->inbound('tudo bem?');
        $this->assertSame(1, $dir->calls); // dentro das 12 h não pergunta de novo

        $dir->person['details']['unidade'] = 'B 202';
        $this->db->run("UPDATE talk_contacts SET erp_checked_at = NOW() - INTERVAL 13 HOUR");
        $this->inbound('mudei de apartamento');
        $this->assertSame(2, $dir->calls);
        $this->assertSame('B 202', $this->snapshot()['unidade']);
    }

    public function test_erp_sem_resposta_mantem_o_que_ja_se_sabia(): void
    {
        $dir = $this->directory();
        $this->svc = $this->makeService($dir);
        $this->inbound('oi');
        $dir->person = null; // ERP fora do ar
        $this->db->run("UPDATE talk_contacts SET erp_checked_at = NOW() - INTERVAL 13 HOUR");
        $this->inbound('alô');
        $this->assertSame('A 101', $this->snapshot()['unidade']);
        $this->assertSame(5, (int) $this->db->one("SELECT erp_person_id FROM talk_contacts WHERE phone = '5531999998888'")['erp_person_id']);
    }
}
