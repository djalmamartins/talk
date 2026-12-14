<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\IncomingCall;
use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Service\ChannelService;
use ConnectTalk\Service\ConversationService;
use ConnectTalk\Service\WebhookHandler;

/**
 * Ligação no WhatsApp (pedido do Djalma em 13/12/2026): a Evolution recusa e responde com o aviso do número; o Talk
 * registra "Ligação recusada" na conversa, com a cópia do aviso, para a equipe ver.
 */
final class CallRejectTest extends DbTestCase
{
    private function channels(): ChannelService
    {
        return new ChannelService($this->db, $this->crypto, $this->gateways(), 'https://talk.connect.lab/');
    }

    private function messages(int $convId): array
    {
        return $this->db->all('SELECT direction, type, body, ack FROM talk_messages WHERE conversation_id = ? ORDER BY id', [$convId]);
    }

    public function test_ligacao_pelo_webhook_abre_a_conversa_com_o_balao_e_o_aviso(): void
    {
        $webhook = new WebhookHandler($this->gateways(), $this->svc);
        $body = json_encode(['event' => 'call', 'data' => ['id' => 'C1', 'from' => '5531999998888@s.whatsapp.net', 'status' => 'offer', 'isVideo' => false]]);
        $r = $webhook->handle($this->channelId, $body, ['X-Talk-Secret' => 's3cret']);
        $this->assertSame(['status' => 200, 'processed' => 1], $r);

        $conv = $this->db->one('SELECT c.* FROM talk_conversations c JOIN talk_contacts ct ON ct.id = c.contact_id WHERE ct.phone = ?', ['5531999998888']);
        $this->assertNotNull($conv);
        $msgs = $this->messages((int) $conv['id']);
        $this->assertSame(['in', 'call', '📞 Ligação de voz recusada'], [$msgs[0]['direction'], $msgs[0]['type'], $msgs[0]['body']]);
        $this->assertSame(['out', 'call_notice', ConversationService::CALL_TEXT, 'sent'], [$msgs[1]['direction'], $msgs[1]['type'], $msgs[1]['body'], $msgs[1]['ack']]);
        // o aviso já saiu pela Evolution: nada vai para a fila de envio do Talk com esse texto
        $this->assertNull($this->db->one("SELECT o.id FROM talk_outbox o JOIN talk_messages m ON m.id = o.message_id WHERE m.type = 'call_notice'"));

        // o mesmo evento repetido não duplica; o fim da ligação (reject) não conta
        $webhook->handle($this->channelId, $body, ['X-Talk-Secret' => 's3cret']);
        $webhook->handle($this->channelId, str_replace('"offer"', '"reject"', $body), ['X-Talk-Secret' => 's3cret']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) n FROM talk_messages WHERE type = 'call'")['n']);
    }

    public function test_ligacao_numa_conversa_aberta_entra_nela_sem_mexer_no_setor(): void
    {
        $id = $this->inbound('preciso da segunda via do boleto');
        $before = $this->conv($id);
        $this->assertSame($id, $this->svc->handleCall($this->channelId, new IncomingCall('C2', '5531999998888', true)));
        $after = $this->conv($id);
        $this->assertSame($before['sector_id'], $after['sector_id']);
        $this->assertSame($before['status'], $after['status']);
        $last = array_slice($this->messages($id), -2);
        $this->assertSame('🎥 Chamada de vídeo recusada', $last[0]['body']);
        $this->assertSame('call_notice', $last[1]['type']);
    }

    public function test_aviso_editavel_por_numero_e_enviado_para_a_evolution(): void
    {
        $this->db->run("UPDATE talk_channels SET phone = '5531988887777', connection_state = 'connected' WHERE id = ?", [$this->channelId]);
        $this->http->responses = [
            ['status' => 200, 'body' => '{"rejectCall":false,"groupsIgnore":false,"alwaysOnline":false,"readMessages":false,"readStatus":false,"syncFullHistory":false}'],
            ['status' => 201, 'body' => '{}'],
        ];
        $c = $this->channels()->save(new StaffMember(1, true), ['name' => 'Atendimento', 'phone' => '31988887777', 'call_reply' => " Só por mensagem, tá? \r\n"], $this->channelId);
        $this->assertSame('Só por mensagem, tá?', $c['call_reply']);
        $this->assertSame('Só por mensagem, tá?', $c['call_reply_preview']);
        $set = array_values(array_filter($this->http->calls, fn ($x) => str_contains($x['url'], '/settings/set/')));
        $this->assertCount(1, $set);
        $this->assertSame(['rejectCall' => true, 'msgCall' => 'Só por mensagem, tá?'], array_intersect_key($set[0]['body'], ['rejectCall' => 1, 'msgCall' => 1]));

        // a cópia na conversa usa o texto do número
        $id = (int) $this->svc->handleCall($this->channelId, new IncomingCall('C3', '5531977776666', false));
        $this->assertSame('Só por mensagem, tá?', $this->messages($id)[1]['body']);

        // em branco volta ao padrão
        $c = $this->channels()->save(new StaffMember(1, true), ['name' => 'Atendimento', 'phone' => '31988887777', 'call_reply' => '  '], $this->channelId);
        $this->assertNull($c['call_reply']);
        $this->assertSame(ConversationService::CALL_TEXT, $c['call_reply_preview']);
    }

    public function test_worker_ao_subir_configura_webhook_com_call_e_a_recusa(): void
    {
        $this->assertSame(1, $this->channels()->syncWebhooks());
        $urls = array_column($this->http->calls, 'url');
        $this->assertContains('http://evo:8080/webhook/set/connect', $urls);
        $this->assertContains('http://evo:8080/settings/set/connect', $urls);
        $hook = $this->http->calls[array_search('http://evo:8080/webhook/set/connect', $urls, true)];
        $this->assertContains('CALL', $hook['body']['webhook']['events']);
        $set = $this->http->calls[array_search('http://evo:8080/settings/set/connect', $urls, true)];
        $this->assertSame(ConversationService::CALL_TEXT, $set['body']['msgCall']);
        $this->assertTrue($set['body']['rejectCall']);
    }
}
