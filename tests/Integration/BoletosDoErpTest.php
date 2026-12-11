<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Service\BoletosDoErp;
use ConnectTalk\Service\BulkLimits;
use ConnectTalk\Service\CampaignService;
use ConnectTalk\Service\ChannelService;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;

/**
 * Boletos do mês agendados no ERP (ADR 0010): importa o agendamento uma vez, manda o modelo com o PDF e o botão de link,
 * obedece ao limite e à qualidade do número na Meta e devolve o resultado ao ERP.
 */
final class BoletosDoErpTest extends DbTestCase
{
    private int $official;
    private FakeHttpClient $erpHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->erpHttp = new FakeHttpClient();
        $this->official = $this->db->insert('talk_channels', [
            'name' => 'Avisos', 'kind' => 'official', 'purpose' => 'bulk',
            'config_encrypted' => $this->crypto->encrypt(['phone_number_id' => '1098', 'business_account_id' => '777', 'access_token' => 'tok', 'app_secret' => 's', 'verify_token' => 'v']),
        ]);
        $this->db->insert('talk_templates', ['channel_id' => $this->official, 'name' => 'boleto_mensal', 'language' => 'pt_BR', 'category' => 'UTILITY',
            'body' => 'Olá, {{1}}! Segue o boleto do condomínio {{2}}, unidade {{3}}, referente a {{4}}. Valor: R$ {{5}}. Vencimento: {{6}}.',
            'header_format' => 'DOCUMENT', 'url_button' => 1, 'variables' => 6, 'status' => 'APPROVED']);
    }

    private function erp(): ErpApi
    {
        return new ErpApi($this->erpHttp, 'http://erp.test/api/v1', 'ctk_x');
    }

    private function boletos(bool $on = true): BoletosDoErp
    {
        return new BoletosDoErp($this->db, $this->erp(), $on, 'boleto_mensal', 'Financeiro', 600);
    }

    private function camps(int $fallbackLimit = 250): CampaignService
    {
        return new CampaignService($this->db, $this->gateways(), false, new BulkLimits($this->db, $this->gateways(), $fallbackLimit), $this->erp());
    }

    private function item(int $id, string $phone, string $unit, string $name = 'MARIA DA SILVA'): array
    {
        return ['id' => $id, 'bank_charge_id' => 500 + $id, 'resident_id' => 70 + $id, 'name' => $name, 'first_name' => ucfirst(strtolower(explode(' ', $name)[0])),
            'phone' => $phone, 'condominium' => 'Residencial Jardins', 'unit' => $unit, 'competence' => '2026-12', 'due_on' => '2026-12-10',
            'amount_cents' => 123456, 'digitable_line' => '00190.0000', 'pix_copy_paste' => null, 'pdf_available' => true, 'link_token' => "77.$id.9.1798000000.abc"];
    }

    private function claim(array ...$items): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => [['id' => 31, 'condominium_id' => 4, 'condominium' => 'Residencial Jardins',
            'competence' => '2026-12', 'send_at' => '2026-12-08 09:00:00', 'items' => $items]]])];
    }

    /** Limite e qualidade do número já guardados (sem consultar a Meta no teste). */
    private function metaSays(string $quality, ?int $limit): void
    {
        $this->db->run('INSERT INTO talk_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()',
            ['bulk_limits_' . $this->official, json_encode(['quality' => $quality, 'limit' => $limit, 'at' => 1])]);
    }

    public function test_regras_puras(): void
    {
        $this->assertSame(['Maria', 'Residencial Jardins', 'A - 101', '12/2026', '1.234,56', '10/12/2026'], BoletosDoErp::params($this->item(1, '5531999990001', 'A - 101')));
        $this->assertSame('boleto-2026-12-a-101.pdf', BoletosDoErp::fileName(['competence' => '2026-12', 'unit' => 'A - 101']));
        $this->assertSame('boleto-2026-12-bloco-b-casa-3.pdf', BoletosDoErp::fileName(['competence' => '2026-12', 'unit' => 'Bloco B - Casa 3']));
        $this->assertSame(250, CloudApiGateway::tierLimit('TIER_250'));
        $this->assertSame(2000, CloudApiGateway::tierLimit('TIER_2K'));
        $this->assertSame(100000, CloudApiGateway::tierLimit('TIER_100K'));
        $this->assertNull(CloudApiGateway::tierLimit('TIER_UNLIMITED'));
        $this->assertSame(250, CloudApiGateway::tierLimit('NOVO_NOME'), 'Nome desconhecido = o limite mais baixo.');
    }

    public function test_desligado_nao_chama_o_erp(): void
    {
        $this->assertSame(['imported' => 0, 'reported' => 0], $this->boletos(false)->run());
        $this->assertSame([], $this->erpHttp->calls);
    }

    public function test_importa_uma_vez_com_as_variaveis_e_quem_pediu_para_sair_fica_de_fora(): void
    {
        $this->db->insert('talk_contacts', ['phone' => '5531999990002', 'name' => 'Bia', 'opt_out_at' => date('Y-m-d H:i:s')]);
        $this->erpHttp->responses = [$this->claim($this->item(1, '5531999990001', 'A - 101'), $this->item(2, '5531999990002', 'A - 102', 'BIA'),
            $this->item(3, '5531999990001', 'A - 103'))];
        $this->assertSame(1, $this->boletos()->run()['imported']);
        $this->assertSame('POST', $this->erpHttp->calls[0]['method']);
        $this->assertStringEndsWith('/talk/billing-dispatches/claim', $this->erpHttp->calls[0]['url']);

        $c = $this->db->one('SELECT * FROM talk_campaigns WHERE erp_dispatch_id = 31');
        $this->assertSame(['boletos', 'running', 'Boletos 12/2026 · Residencial Jardins'], [$c['kind'], $c['status'], $c['name']]);
        $this->assertSame($this->sectors['Financeiro'], (int) $c['sector_id'], 'Respostas caem no Financeiro.');
        $rows = $this->db->all('SELECT phone, status, skip_reason, params, erp_item_id, extra FROM talk_campaign_recipients WHERE campaign_id = ? ORDER BY erp_item_id', [$c['id']]);
        $this->assertSame(['queued', 'skipped', 'queued'], array_column($rows, 'status'), 'Dono de duas unidades recebe os dois boletos.');
        $this->assertSame('pediu para sair', $rows[1]['skip_reason']);
        $this->assertSame(['Maria', 'Residencial Jardins', 'A - 101', '12/2026', '1.234,56', '10/12/2026'], json_decode($rows[0]['params'], true));
        $this->assertSame(['link_token' => '77.1.9.1798000000.abc', 'filename' => 'boleto-2026-12-a-101.pdf'], json_decode($rows[0]['extra'], true));

        // o ERP manda de novo o mesmo envio (ainda "enviando"): não duplica
        $this->erpHttp->responses = [$this->claim($this->item(1, '5531999990001', 'A - 101'))];
        $this->assertSame(0, $this->boletos()->run()['imported']);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM talk_campaigns')['n']);
    }

    public function test_sem_o_modelo_aprovado_nao_importa(): void
    {
        $this->db->run("UPDATE talk_templates SET status = 'PENDING'");
        $this->erpHttp->responses = [$this->claim($this->item(1, '5531999990001', 'A - 101'))];
        $this->assertSame(0, $this->boletos()->run()['imported']);
        $this->assertNull($this->db->one('SELECT id FROM talk_campaigns'));
    }

    public function test_envia_o_pdf_no_cabecalho_e_o_link_no_botao_e_devolve_o_resultado(): void
    {
        $this->metaSays('GREEN', 1000);
        $this->erpHttp->responses = [$this->claim($this->item(1, '5531999990001', 'A - 101'), $this->item(2, '5531999990002', 'A - 102'))];
        $this->boletos()->run();
        $this->erpHttp->responses = [['status' => 200, 'body' => '%PDF-1.4 boleto'], ['status' => 404, 'body' => '{"error":{"code":"not_found"}}']];
        $this->http->responses = [['status' => 200, 'body' => '{"id":"MEDIA1"}'], ['status' => 200, 'body' => '{"messages":[{"id":"wamid.B1"}]}']];
        $this->assertSame(1, $this->camps()->runDue());

        $this->assertStringEndsWith('/talk/billing-dispatches/31/items/1/pdf', $this->erpHttp->calls[1]['url']);
        $this->assertStringEndsWith('/1098/media', $this->http->calls[0]['url'], 'Sobe o PDF na Meta.');
        $send = $this->http->calls[1]['body'];
        $this->assertSame('boleto_mensal', $send['template']['name']);
        [$header, $body, $button] = $send['template']['components'];
        $this->assertSame(['type' => 'document', 'document' => ['id' => 'MEDIA1', 'filename' => 'boleto-2026-12-a-101.pdf']], $header['parameters'][0]);
        $this->assertSame('1.234,56', $body['parameters'][4]['text']);
        $this->assertSame(['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => '77.1.9.1798000000.abc']]], $button);
        $statuses = array_column($this->db->all('SELECT erp_item_id, status FROM talk_campaign_recipients ORDER BY erp_item_id'), 'status', 'erp_item_id');
        $this->assertSame([1 => 'sent', 2 => 'skipped'], $statuses, 'Boleto pago antes do envio (404 no PDF) não sai.');
        $c = $this->db->one('SELECT id, status FROM talk_campaigns');
        $this->assertSame('done', $c['status']);

        // resultado ao ERP: um pedido com os dois e o fim do envio
        $this->erpHttp->calls = [];
        $this->erpHttp->responses = [['status' => 200, 'body' => '{"data":[]}'], ['status' => 200, 'body' => '{"data":{"changed":2}}']];
        $this->assertSame(2, $this->boletos()->run()['reported']);
        $post = $this->erpHttp->calls[1];
        $this->assertStringEndsWith('/talk/billing-dispatches/31/results', $post['url']);
        $this->assertTrue($post['body']['finished']);
        $this->assertSame([['id' => 1, 'status' => 'sent'], ['id' => 2, 'status' => 'skipped', 'reason' => 'boleto pago ou fora da lista']], $post['body']['items']);

        // a Meta confirma a leitura depois: vai só o que mudou, sem "finished" de novo
        $this->db->run("UPDATE talk_campaign_recipients SET status = 'read' WHERE erp_item_id = 1");
        $this->erpHttp->calls = [];
        $this->erpHttp->responses = [['status' => 200, 'body' => '{"data":[]}'], ['status' => 200, 'body' => '{"data":{"changed":1}}']];
        $this->assertSame(1, $this->boletos()->run()['reported']);
        $this->assertSame(['items' => [['id' => 1, 'status' => 'read']], 'finished' => false], $this->erpHttp->calls[1]['body']);
        $this->erpHttp->calls = [];
        $this->erpHttp->responses = [['status' => 200, 'body' => '{"data":[]}']];
        $this->assertSame(0, $this->boletos()->run()['reported']);
        $this->assertCount(1, $this->erpHttp->calls, 'Nada novo: só o claim.');
    }

    public function test_limite_do_dia_e_qualidade_baixa_da_meta(): void
    {
        $this->erpHttp->responses = [$this->claim($this->item(1, '5531999990001', 'A - 101'), $this->item(2, '5531999990002', 'A - 102'))];
        $this->boletos()->run();
        $this->db->run("UPDATE talk_templates SET header_format = NULL"); // sem PDF neste teste

        // limite de 1 pessoa/24h (95% = 0): nada sai, o envio continua "running" esperando a janela
        $this->metaSays('GREEN', 1);
        $this->assertSame(0, $this->camps()->runDue());
        $this->assertSame('running', $this->db->one('SELECT status FROM talk_campaigns')['status']);
        $this->assertSame([], $this->http->calls);

        // limite de 2 (95% = 1): sai um
        $this->metaSays('GREEN', 2);
        $this->http->responses = [['status' => 200, 'body' => '{"messages":[{"id":"wamid.L1"}]}']];
        $this->assertSame(1, $this->camps()->runDue());

        // qualidade baixa: pausa com o motivo; retomar limpa o motivo
        $this->metaSays('RED', null);
        $this->db->run('UPDATE talk_campaigns SET last_batch_at = NOW() - INTERVAL 61 SECOND');
        $this->assertSame(0, $this->camps()->runDue());
        $c = $this->db->one('SELECT id, status, pause_reason FROM talk_campaigns');
        $this->assertSame('paused', $c['status']);
        $this->assertStringContainsString('qualidade do número como baixa', $c['pause_reason']);
        $this->assertNull($this->camps()->resume(new StaffMember(1, true), (int) $c['id'])['pause_reason']);
    }

    public function test_meta_pede_calma_e_tenta_depois_e_spam_pausa(): void
    {
        $this->metaSays('GREEN', null);
        $this->erpHttp->responses = [$this->claim($this->item(1, '5531999990001', 'A - 101'), $this->item(2, '5531999990002', 'A - 102'))];
        $this->boletos()->run();
        $this->db->run("UPDATE talk_templates SET header_format = NULL");
        $this->http->responses = [['status' => 429, 'body' => '{"error":{"code":130429,"message":"Rate limit hit"}}']];
        $this->assertSame(0, $this->camps()->runDue());
        $r = $this->db->one('SELECT status, retry_at FROM talk_campaign_recipients WHERE erp_item_id = 1');
        $this->assertSame('queued', $r['status'], 'Ritmo da Meta: não é falha.');
        $this->assertNotNull($r['retry_at']);
        $this->assertCount(1, $this->http->calls, 'O resto da leva espera.');

        $this->db->run('UPDATE talk_campaigns SET last_batch_at = NOW() - INTERVAL 61 SECOND');
        $this->http->responses = [['status' => 400, 'body' => '{"error":{"code":131048,"message":"Spam rate limit hit"}}']];
        $this->camps()->runDue();
        $c = $this->db->one('SELECT status, pause_reason FROM talk_campaigns');
        $this->assertSame('paused', $c['status']);
        $this->assertStringContainsString('131048', $c['pause_reason']);
    }

    public function test_supervisor_escolhe_o_numero_que_envia_os_boletos(): void
    {
        $outro = $this->db->insert('talk_channels', [
            'name' => 'Boletos', 'kind' => 'official', 'purpose' => 'both',
            'config_encrypted' => $this->crypto->encrypt(['phone_number_id' => '2098', 'business_account_id' => '777', 'access_token' => 'tok', 'app_secret' => 's', 'verify_token' => 'v']),
        ]);
        $svc = new ChannelService($this->db, $this->crypto, $this->gateways(), 'https://talk.test/');
        $sup = new StaffMember(1, true);
        // sem escolha: o primeiro oficial de envio em massa, como antes
        $this->assertSame($this->official, (int) BoletosDoErp::channel($this->db)['id']);
        $this->assertTrue(array_column($svc->list($sup), 'sends_boletos', 'id')[$this->official]);

        $svc->setBoletos($sup, $outro);
        $this->assertSame($outro, (int) BoletosDoErp::channel($this->db)['id']);
        $flags = array_column($svc->list($sup), 'sends_boletos', 'id');
        $this->assertTrue($flags[$outro]);
        $this->assertFalse($flags[$this->official]);

        // QR Code e quem não é supervisor não podem
        foreach ([[$sup, $this->channelId], [new StaffMember(5, false, [$this->sectors['Financeiro']]), $this->official]] as [$who, $id]) {
            try {
                $svc->setBoletos($who, $id);
                $this->fail('deveria recusar');
            } catch (DomainError) {
            }
        }
        $this->assertSame($outro, (int) BoletosDoErp::channel($this->db)['id']);

        // o escolhido desativado: volta para o automático
        $this->db->run("UPDATE talk_channels SET status = 'disabled' WHERE id = ?", [$outro]);
        $this->assertSame($this->official, (int) BoletosDoErp::channel($this->db)['id']);
    }
}
