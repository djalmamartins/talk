<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Contracts\ChargeDirectory;
use ConnectTalk\Contracts\ContactDirectory;
use ConnectTalk\Erp\NullChargeDirectory;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\SecondCopy;

/** Botão "2ª via" (ADR 0005): boletos do ERP na conversa, enviados ao cliente pelo atendente. */
final class SecondCopyTest extends DbTestCase
{
    private object $erp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = $this->makeService(new class implements ContactDirectory {
            public function findByPhone(array $c): ?array
            {
                return in_array('5531999998888', $c, true) ? ['person_id' => 77, 'name' => 'João Morador', 'details' => []] : null;
            }
        });
        $this->erp = new class implements ChargeDirectory {
            public array $asked = [];
            public array $list = [[
                'id' => 501, 'condominium' => 'Residencial Jardins', 'unit' => 'A - 101', 'competence' => '2026-11', 'due_on' => '2026-11-10',
                'amount_cents' => 45090, 'digitable_line' => '23790.00000 00000.000000 00000.000000 1 00000000045090',
                'pix_copy_paste' => '00020126PIXFICTICIO', 'portal_url' => 'https://app.connect.lab/boletos/88', 'pdf_available' => false,
            ]];
            public bool $down = false;
            public ?string $pdf = "%PDF-1.4\n% boleto fictício\n";
            public bool $pdfDown = false;
            public array $pdfAsked = [];
            public function chargePdf(int $personId, string $phone, int $chargeId): ?string
            {
                $this->pdfAsked[] = [$personId, $phone, $chargeId];
                if ($this->pdfDown) {
                    throw new \RuntimeException('ERP respondeu 502: O banco não devolveu o PDF agora.');
                }
                return $this->pdf;
            }
            public function openCharges(int $personId, string $phone): ?array
            {
                if ($this->down) {
                    throw new \RuntimeException('ERP respondeu 503');
                }
                $this->asked[] = [$personId, $phone];
                return $this->list;
            }
        };
    }

    private function copy(?ChargeDirectory $dir = null): SecondCopy
    {
        return new SecondCopy($this->db, new AccessPolicy(), $this->svc, $dir ?? $this->erp);
    }

    public function test_lista_e_envia_o_boleto_ao_cliente(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $ana = $this->agent(10, 'Financeiro');
        $r = $this->copy()->list($ana, $id);
        $this->assertTrue($r['available']);
        $this->assertSame('R$ 450,90', $r['charges'][0]['amount']);
        $this->assertSame('11/2026', $r['charges'][0]['reference']);
        $this->assertSame([77, '5531999998888'], $this->erp->asked[0]);

        $r = $this->copy()->send($ana, $id, 501, 'Ana');
        $this->assertStringStartsWith('Foi só o texto: o ERP não ofereceu o PDF', $r['warning']);
        $this->assertSame([], $this->erp->pdfAsked, 'sem pdf_available nem pede o PDF ao ERP');
        $out = $this->lastOutbound($id);
        $this->assertStringStartsWith("*Ana:*\nSegue a 2ª via do boleto do Residencial Jardins, unidade A - 101:", $out);
        $this->assertStringContainsString("Vencimento: 10/11/2026\nValor: R$ 450,90", $out);
        $this->assertStringContainsString("*Linha digitável:*\n23790.00000", $out);
        $this->assertStringContainsString("*Pix copia e cola:*\n00020126PIXFICTICIO", $out);
        $this->assertSame('open', $this->conv($id)['status'], 'mandar a 2ª via aceita a conversa da fila');
    }

    public function test_envia_o_pdf_do_boleto_depois_do_texto(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $ana = $this->agent(10, 'Financeiro');
        $this->erp->list[0]['pdf_available'] = true;
        $this->assertTrue($this->copy()->list($ana, $id)['charges'][0]['pdf_available']);

        $r = $this->copy()->send($ana, $id, 501, 'Ana');
        $this->assertNull($r['warning']);
        $this->assertNotNull($r['pdf_message_id']);
        $this->assertSame([[77, '5531999998888', 501]], $this->erp->pdfAsked);
        $pdf = $this->db->one('SELECT * FROM talk_messages WHERE id = ?', [$r['pdf_message_id']]);
        $this->assertSame('out', $pdf['direction']);
        $this->assertSame('document', $pdf['type']);
        $this->assertStringContainsString('boleto-2026-11.pdf', json_encode($pdf, JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThan($r['message_id'], $r['pdf_message_id'], 'o PDF vai depois do texto');

        // atendente desmarcou o PDF: só o texto, sem perguntar ao ERP
        $this->erp->pdfAsked = [];
        $r = $this->copy()->send($ana, $id, 501, 'Ana', false);
        $this->assertNull($r['pdf_message_id']);
        $this->assertNull($r['warning']);
        $this->assertSame([], $this->erp->pdfAsked);
    }

    public function test_link_que_abre_sem_login_no_lugar_do_app(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $this->erp->list[0]['download_url'] = 'https://erp.connect.lab/boleto/501.77.3.1796000000.abc';
        $this->copy()->send($this->agent(10, 'Financeiro'), $id, 501, 'Ana', false);
        $out = $this->lastOutbound($id);
        $this->assertStringContainsString("*Baixar o boleto em PDF:*\nhttps://erp.connect.lab/boleto/501.77.3.1796000000.abc", $out);
        $this->assertStringNotContainsString('aplicativo do morador', $out, 'o link do app pede login');
    }

    public function test_pdf_que_falha_nao_desfaz_o_texto(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $ana = $this->agent(10, 'Financeiro');
        $this->erp->list[0]['pdf_available'] = true;
        $this->erp->pdfDown = true;
        $r = $this->copy()->send($ana, $id, 501, 'Ana');
        $this->assertNull($r['pdf_message_id']);
        $this->assertStringContainsString('o PDF não veio do banco', $r['warning']);
        $this->assertStringContainsString('Linha digitável', $this->lastOutbound($id), 'o texto já foi');

        $this->erp->pdfDown = false;
        $this->erp->pdf = null;   // ERP disse 404/409
        $this->assertStringContainsString('não liberou o PDF', $this->copy()->send($ana, $id, 501, 'Ana')['warning']);
    }

    /** A rota POST /api/conversations/{id}/charges trocava a ordem (int no lugar do atendente): TypeError no lab em 07/12. */
    public function test_rota_passa_o_atendente_e_depois_a_conversa(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Routes/conversations.php');
        $this->assertStringContainsString("second_copy']->send(\$me, \$p['id'],", $index);
        $this->assertStringContainsString("second_copy']->list(\$me, \$p['id'])", $index);
    }

    public function test_nome_do_arquivo(): void
    {
        $this->assertSame('boleto-2026-11.pdf', SecondCopy::fileName(['id' => 9, 'competence' => '2026-11']));
        $this->assertSame('boleto-9.pdf', SecondCopy::fileName(['id' => 9, 'competence' => '']));
    }

    public function test_boleto_que_saiu_do_erp_nao_e_enviado(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $this->erp->list = [];
        $this->expectException(DomainError::class);
        $this->expectExceptionMessage('não está mais em aberto');
        $this->copy()->send($this->agent(10, 'Financeiro'), $id, 501);
    }

    public function test_outro_setor_nao_ve_os_boletos(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $this->expectExceptionMessage('Conversa não encontrada');
        $this->copy()->list($this->agent(11, 'Manutenção'), $id);
    }

    public function test_sem_cadastro_sem_erp_ou_erp_fora_do_ar_explica(): void
    {
        $unknown = $this->routed('preciso da segunda via do boleto', '5511912345678');
        $this->assertStringContainsString('não identificado', $this->copy()->list($this->agent(10, 'Financeiro'), $unknown)['reason']);

        $id = $this->routed('boleto atrasado');
        $this->assertStringContainsString('ERP_API_URL', $this->copy(new NullChargeDirectory())->list($this->agent(10, 'Financeiro'), $id)['reason']);

        $this->erp->list = [];
        $this->assertStringContainsString('Nenhum boleto em aberto', $this->copy()->list($this->agent(10, 'Financeiro'), $id)['reason']);

        $this->erp->down = true;
        try {
            $this->copy()->list($this->agent(10, 'Financeiro'), $id);
            $this->fail('ERP fora do ar precisa avisar');
        } catch (DomainError $e) {
            $this->assertSame(503, $e->getCode());
        }
    }
}
