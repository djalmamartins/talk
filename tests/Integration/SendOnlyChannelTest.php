<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Service\ChannelService;
use ConnectTalk\Service\ConversationService;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Domain\StaffMember;

/**
 * Número que só envia (boletos, pedido do Djalma em 11/12/2026): quem escreve nele recebe um aviso uma vez por dia e a
 * conversa entra na fila pelo número da central; ninguém responde pelo número que só envia.
 */
final class SendOnlyChannelTest extends DbTestCase
{
    private int $boletos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->run("UPDATE talk_channels SET is_default = 1, phone = '5531988887777' WHERE id = ?", [$this->channelId]);
        $this->boletos = $this->db->insert('talk_channels', [
            'name' => 'Financeiro', 'kind' => 'official', 'purpose' => 'bulk',
            'config_encrypted' => $this->crypto->encrypt(['phone_number_id' => '1098', 'access_token' => 'tok', 'app_secret' => 's', 'verify_token' => 'v']),
        ]);
    }

    private function inboundOn(int $channel, string $text, string $phone = '5531999998888'): int
    {
        return (int) $this->svc->handleInbound($channel, new InboundMessage('SO' . bin2hex(random_bytes(6)), $phone, 'text', $text, 'Maria Silva'));
    }

    public function test_regras_puras(): void
    {
        $this->assertTrue(ConversationService::sendOnly(['kind' => 'official', 'purpose' => 'bulk']));
        $this->assertFalse(ConversationService::sendOnly(['kind' => 'official', 'purpose' => 'both']));
        $this->assertFalse(ConversationService::sendOnly(['kind' => 'qrcode', 'purpose' => 'bulk']));
        $this->assertStringContainsString('central de atendimento, (31) 98888-7777.', ConversationService::sendOnlyText(null, '5531988887777'));
        $this->assertSame('Chame no (31) 98888-7777', ConversationService::sendOnlyText(' Chame no {central} ', '5531988887777'));
    }

    public function test_mensagem_no_numero_dos_boletos_vai_para_a_central_com_um_aviso_por_dia(): void
    {
        $id = $this->inboundOn($this->boletos, 'recebi o boleto, mas o valor está errado');
        $conv = $this->conv($id);
        $this->assertSame($this->channelId, (int) $conv['channel_id']); // conversa na central
        $in = $this->db->one("SELECT via_channel_id FROM talk_messages WHERE conversation_id = ? AND direction = 'in'", [$id]);
        $this->assertSame($this->boletos, (int) $in['via_channel_id']);

        $out = $this->db->all("SELECT o.channel_id, m.body, m.via_channel_id FROM talk_outbox o JOIN talk_messages m ON m.id = o.message_id WHERE m.conversation_id = ?", [$id]);
        $notice = array_values(array_filter($out, fn ($o) => (int) $o['via_channel_id'] === $this->boletos));
        $this->assertCount(1, $notice);
        $this->assertSame($this->boletos, (int) $notice[0]['channel_id']); // o aviso sai pelo número dos boletos
        $this->assertStringContainsString('(31) 98888-7777', $notice[0]['body']);

        // segunda mensagem no mesmo dia: entra na mesma conversa, sem outro aviso (cada resposta da Meta custa)
        $this->assertSame($id, $this->inboundOn($this->boletos, 'alô?'));
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM talk_messages WHERE via_channel_id = ? AND direction = \'out\'', [$this->boletos])['n']);

        // texto próprio do aviso, para outra pessoa
        $this->db->run('UPDATE talk_channels SET auto_reply = ? WHERE id = ?', ['Fale com a central: {central}', $this->boletos]);
        $other = $this->inboundOn($this->boletos, 'oi', '5531977776666');
        $this->assertSame('Fale com a central: (31) 98888-7777', $this->lastOutbound($other));
    }

    public function test_ninguem_responde_pelo_numero_que_so_envia(): void
    {
        $conv = $this->db->insert('talk_conversations', ['protocol' => 'TLK202612110001', 'channel_id' => $this->boletos,
            'contact_id' => $this->db->insert('talk_contacts', ['phone' => '5531955554444', 'name' => 'João']), 'status' => 'open',
            'sector_id' => $this->sectors['Financeiro'], 'assigned_user_id' => 1, 'last_message_at' => date('Y-m-d H:i:s')]);
        $this->expectException(DomainError::class);
        $this->svc->reply($conv, new StaffMember(1, true), 'oi');
    }

    public function test_sem_central_o_numero_atende_como_antes(): void
    {
        $this->db->run("UPDATE talk_channels SET status = 'disabled' WHERE id = ?", [$this->channelId]);
        $id = $this->inboundOn($this->boletos, 'oi');
        $this->assertSame($this->boletos, (int) $this->conv($id)['channel_id']);
    }

    public function test_tela_salva_o_aviso_e_mostra_a_previa(): void
    {
        $svc = new ChannelService($this->db, $this->crypto, $this->gateways(), 'https://talk.test/');
        $c = $svc->save(new StaffMember(1, true), ['name' => 'Financeiro', 'purpose' => 'bulk', 'auto_reply' => "Chame a central {central}\r\n"], $this->boletos);
        $this->assertSame('Chame a central {central}', $c['auto_reply']);
        $this->assertTrue($c['send_only']);
        $this->assertSame('Chame a central (31) 98888-7777', $c['auto_reply_preview']);
    }
}
