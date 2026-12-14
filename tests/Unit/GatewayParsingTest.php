<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Domain\IncomingCall;
use ConnectTalk\Domain\StatusUpdate;
use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Gateway\EvolutionGateway;
use ConnectTalk\Gateway\GatewayException;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class GatewayParsingTest extends TestCase
{
    private function cloud(?FakeHttpClient $http = null): CloudApiGateway
    {
        return new CloudApiGateway(['phone_number_id' => '123', 'access_token' => 'TOKEN', 'app_secret' => 'segredo', 'verify_token' => 'vt'], $http ?? new FakeHttpClient());
    }

    public function test_cloud_api_le_mensagem_e_status(): void
    {
        $payload = json_encode(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '5531999998888', 'profile' => ['name' => 'Maria']]],
            'messages' => [['from' => '5531999998888', 'id' => 'wamid.A', 'type' => 'text', 'text' => ['body' => 'Olá']]],
            'statuses' => [['id' => 'wamid.B', 'status' => 'read']],
        ]]]]]]);
        $items = $this->cloud()->parseWebhook($payload);
        $this->assertInstanceOf(InboundMessage::class, $items[0]);
        $this->assertSame('Olá', $items[0]->body);
        $this->assertSame('Maria', $items[0]->contactName);
        $this->assertEquals(new StatusUpdate('wamid.B', 'read'), $items[1]);
    }

    public function test_cloud_api_confere_assinatura(): void
    {
        $body = '{"a":1}';
        $ok = 'sha256=' . hash_hmac('sha256', $body, 'segredo');
        $this->assertTrue($this->cloud()->verifyWebhook($body, ['X-Hub-Signature-256' => $ok]));
        $this->assertFalse($this->cloud()->verifyWebhook($body, ['X-Hub-Signature-256' => 'sha256=errado']));
        $this->assertFalse($this->cloud()->verifyWebhook($body, []));
    }

    public function test_cloud_api_verificacao_do_webhook(): void
    {
        $this->assertSame('42', $this->cloud()->verifySubscription(['hub_mode' => 'subscribe', 'hub_verify_token' => 'vt', 'hub_challenge' => '42']));
        $this->assertNull($this->cloud()->verifySubscription(['hub_mode' => 'subscribe', 'hub_verify_token' => 'x', 'hub_challenge' => '42']));
    }

    public function test_cloud_api_envia_modelo_para_boleto(): void
    {
        $http = new FakeHttpClient();
        $http->responses[] = ['status' => 200, 'body' => '{"messages":[{"id":"wamid.X"}]}'];
        $r = $this->cloud($http)->sendTemplate('5531999998888', 'boleto_disponivel', 'pt_BR', ['Maria', 'outubro', 'https://x/b'], 'fallback');
        $this->assertSame('wamid.X', $r->providerMessageId);
        $call = $http->calls[0];
        $this->assertSame('https://graph.facebook.com/v21.0/123/messages', $call['url']);
        $this->assertSame('Bearer TOKEN', $call['headers']['Authorization']);
        $this->assertSame('boleto_disponivel', $call['body']['template']['name']);
        $this->assertCount(3, $call['body']['template']['components'][0]['parameters']);
    }

    public function test_cloud_api_erro_vira_excecao(): void
    {
        $http = new FakeHttpClient();
        $http->responses[] = ['status' => 400, 'body' => '{"error":{"message":"Template not approved"}}'];
        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Template not approved');
        $this->cloud($http)->sendText('55', 'x');
    }

    public function test_evolution_le_mensagens_e_ignora_grupos_e_proprias(): void
    {
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], new FakeHttpClient());
        $mk = fn (string $jid, bool $fromMe, array $msg) => json_encode(['event' => 'messages.upsert', 'data' => ['key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => 'ID' . md5($jid . $fromMe)], 'pushName' => 'Zé', 'message' => $msg]]);

        $items = $gw->parseWebhook($mk('5531999998888@s.whatsapp.net', false, ['extendedTextMessage' => ['text' => 'oi']]));
        $this->assertSame('oi', $items[0]->body);
        $this->assertSame('5531999998888', $items[0]->fromPhone);
        // grupo nunca vira InboundMessage (atendimento): vem como GroupMessage, para a tela Grupos (1.12.0)
        $g = $gw->parseWebhook($mk('123@g.us', false, ['conversation' => 'grupo']));
        $this->assertCount(1, $g);
        $this->assertInstanceOf(\ConnectTalk\Domain\GroupMessage::class, $g[0]);
        $this->assertNotInstanceOf(InboundMessage::class, $g[0]);
        $this->assertSame([], $gw->parseWebhook($mk('5531999998888@s.whatsapp.net', true, ['conversation' => 'eu'])));

        $img = $gw->parseWebhook($mk('5531999998888@s.whatsapp.net', false, ['imageMessage' => ['caption' => 'foto do vazamento', 'mimetype' => 'image/jpeg']]));
        $this->assertSame('image', $img[0]->type);
        $this->assertSame('foto do vazamento', $img[0]->body);

        $ack = $gw->parseWebhook(json_encode(['event' => 'MESSAGES_UPDATE', 'data' => ['keyId' => 'K1', 'status' => 'DELIVERY_ACK']]));
        $this->assertEquals(new StatusUpdate('K1', 'delivered'), $ack[0]);
    }

    public function test_evolution_le_grupo_com_marcacao_resposta_e_enquete(): void
    {
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], new FakeHttpClient());
        $items = $gw->parseWebhook(json_encode(['event' => 'messages.upsert', 'data' => [
            'key' => ['remoteJid' => '120363@g.us', 'fromMe' => false, 'id' => 'G1', 'participant' => '99887766@lid', 'participantAlt' => '5531988887777@s.whatsapp.net'],
            'pushName' => 'Ana', 'message' => ['extendedTextMessage' => ['text' => '@5531900001111 o portão quebrou', 'contextInfo' => [
                'mentionedJid' => ['5531900001111@s.whatsapp.net'], 'stanzaId' => 'OUT9', 'participant' => '5531900001111@s.whatsapp.net']]],
        ]]));
        $m = $items[0];
        $this->assertSame('120363@g.us', $m->groupJid);
        $this->assertSame('5531988887777@s.whatsapp.net', $m->senderJid);
        $this->assertSame('Ana', $m->senderName);
        $this->assertSame(['5531900001111@s.whatsapp.net'], $m->mentioned);
        $this->assertSame('OUT9', $m->quotedId);
        $this->assertFalse($m->fromMe);

        $poll = $gw->parseWebhook(json_encode(['event' => 'messages.upsert', 'data' => ['key' => ['remoteJid' => '120363@g.us', 'fromMe' => true, 'id' => 'P1'],
            'message' => ['pollCreationMessageV3' => ['name' => 'Melhor dia?', 'options' => [['optionName' => 'Sábado'], ['optionName' => 'Domingo']]]]]]))[0];
        $this->assertSame('poll', $poll->type);
        $this->assertTrue($poll->fromMe);
        $this->assertSame("📊 Melhor dia?\n◯ Sábado\n◯ Domingo", $poll->body);
        // voto (Evolution 2.3.7+ decifra e manda o nome da opção); voto ainda cifrado vem sem opção
        $vote = fn (array $sel) => $gw->parseWebhook(json_encode(['event' => 'messages.upsert', 'data' => [
            'key' => ['remoteJid' => '120363@g.us', 'fromMe' => false, 'id' => 'V1', 'participant' => '5531988887777@s.whatsapp.net'], 'pushName' => 'Ana',
            'message' => ['pollUpdateMessage' => ['pollCreationMessageKey' => ['id' => 'P1'], 'vote' => ['selectedOptions' => $sel]]]]]))[0];
        $v = $vote(['Sábado']);
        $this->assertInstanceOf(\ConnectTalk\Domain\GroupPollVote::class, $v);
        $this->assertSame(['P1', 'V1', '5531988887777@s.whatsapp.net', 'Ana', ['Sábado']], [$v->pollProviderId, $v->providerMessageId, $v->voterJid, $v->voterName, $v->options]);
        $this->assertSame([], $vote([['type' => 'Buffer', 'data' => [1, 2]]])->options);
    }

    public function test_evolution_responde_no_grupo_citando_e_cria_enquete(): void
    {
        $http = new FakeHttpClient();
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], $http);
        $gw->sendGroupText('120363@g.us', 'Já vamos ver', ['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net', 'text' => 'o portão quebrou']);
        $this->assertSame('http://evo/message/sendText/i', $http->calls[0]['url']);
        $this->assertSame('120363@g.us', $http->calls[0]['body']['number']);
        $this->assertSame('G1', $http->calls[0]['body']['quoted']['key']['id']);
        $gw->sendGroupPoll('120363@g.us', 'Melhor dia?', ['Sábado', 'Domingo'], false);
        $this->assertSame('http://evo/message/sendPoll/i', $http->calls[1]['url']);
        $this->assertSame(['number' => '120363@g.us', 'name' => 'Melhor dia?', 'selectableCount' => 1, 'values' => ['Sábado', 'Domingo']], $http->calls[1]['body']);
        $http->responses[] = ['status' => 200, 'body' => json_encode(['subject' => 'Cond. Lafayette'])];
        $this->assertSame('Cond. Lafayette', $gw->groupSubject('120363@g.us'));
    }

    public function test_cloud_api_ignora_mensagem_de_grupo(): void
    {
        $payload = json_encode(['entry' => [['changes' => [['value' => [
            'messages' => [['from' => '5531999998888', 'id' => 'wamid.G', 'type' => 'text', 'group_id' => 'G123', 'text' => ['body' => 'no grupo']]],
        ]]]]]]);
        $this->assertSame([], $this->cloud()->parseWebhook($payload));
    }

    public function test_evolution_reconhece_figurinha_gif_contato_e_mensagem_temporaria(): void
    {
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], new FakeHttpClient());
        $mk = fn (array $msg) => $gw->parseWebhook(json_encode(['event' => 'messages.upsert', 'data' => ['key' => ['remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false, 'id' => 'X1'], 'message' => $msg]]))[0];

        $st = $mk(['stickerMessage' => ['mimetype' => 'image/webp', 'jpegThumbnail' => str_repeat('A', 500)]]);
        $this->assertSame(['image', 'X1', 'image/webp'], [$st->type, $st->mediaRef, $st->mediaMime]);
        $this->assertNull($st->mediaSource['message']['stickerMessage']['jpegThumbnail'], 'não guarda a miniatura');

        $gif = $mk(['videoMessage' => ['mimetype' => 'video/mp4', 'gifPlayback' => true]]);
        $this->assertSame(['video', 'X1'], [$gif->type, $gif->mediaRef]);

        $voz = $mk(['ephemeralMessage' => ['message' => ['audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'ptt' => true]]]]);
        $this->assertSame(['audio', 'X1'], [$voz->type, $voz->mediaRef]);
        $this->assertArrayHasKey('ephemeralMessage', $voz->mediaSource['message'], 'a Evolution desembrulha sozinha');

        $doc = $mk(['documentWithCaptionMessage' => ['message' => ['documentMessage' => ['fileName' => 'ata.pdf', 'mimetype' => 'application/pdf']]]]);
        $this->assertSame(['document', 'ata.pdf'], [$doc->type, $doc->body]);

        $vcard = "BEGIN:VCARD\nVERSION:3.0\nN:;Zé Síndico;;;\nFN:Zé Síndico\nitem1.TEL;waid=5531988887777:+55 31 98888-7777\nitem1.X-ABLabel:Celular\nEND:VCARD";
        $ct = $mk(['contactMessage' => ['displayName' => 'Zé Síndico', 'vcard' => $vcard]]);
        $this->assertSame(['contact', '👤 Zé Síndico: +55 31 98888-7777', null], [$ct->type, $ct->body, $ct->mediaRef]);
        $cts = $mk(['contactsArrayMessage' => ['contacts' => [['displayName' => 'A', 'vcard' => "FN:A\nTEL:111"], ['vcard' => "FN:B\nTEL;type=CELL:222"]]]]);
        $this->assertSame("👤 A: 111\n👤 B: 222", $cts->body);
    }

    public function test_evolution_baixa_midia_mandando_a_mensagem_inteira(): void
    {
        $http = new FakeHttpClient();
        $http->responses[] = ['status' => 200, 'body' => json_encode(['base64' => base64_encode('abc'), 'mimetype' => 'audio/ogg'])];
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], $http);
        $src = ['key' => ['id' => 'A1', 'remoteJid' => 'x@s.whatsapp.net'], 'message' => ['audioMessage' => ['mediaKey' => 'k']]];
        $this->assertSame('abc', $gw->downloadMedia('A1', $src)['bytes']);
        $this->assertSame($src, $http->calls[0]['body']['message']);
        // sem a mensagem (recebida antes desta versão), pede só pelo id, como antes
        $http->responses[] = ['status' => 200, 'body' => json_encode(['base64' => base64_encode('abc')])];
        $gw->downloadMedia('A2');
        $this->assertSame(['key' => ['id' => 'A2']], $http->calls[1]['body']['message']);
    }

    public function test_cloud_api_figurinha_e_contato(): void
    {
        $gw = $this->cloud();
        $wrap = fn (array $m) => json_encode(['entry' => [['changes' => [['value' => ['messages' => [$m + ['id' => 'w1', 'from' => '5531999998888']]]]]]]]);
        $st = $gw->parseWebhook($wrap(['type' => 'sticker', 'sticker' => ['id' => 'M1', 'mime_type' => 'image/webp']]))[0];
        $this->assertSame(['image', 'M1'], [$st->type, $st->mediaRef]);
        $ct = $gw->parseWebhook($wrap(['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Zé'], 'phones' => [['phone' => '+55 31 98888-7777']]]]]))[0];
        $this->assertSame(['contact', '👤 Zé: +55 31 98888-7777'], [$ct->type, $ct->body]);
    }

    public function test_evolution_exige_segredo(): void
    {
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's3'], new FakeHttpClient());
        $this->assertTrue($gw->verifyWebhook('{}', ['X-Talk-Secret' => 's3']));
        $this->assertFalse($gw->verifyWebhook('{}', ['X-Talk-Secret' => 'nao']));
    }

    public function test_evolution_espera_o_qr_que_o_whatsapp_manda_depois(): void
    {
        $http = new FakeHttpClient();
        $http->responses = [
            ['status' => 404, 'body' => '{}'],                                                  // número novo
            ['status' => 201, 'body' => '{"instance":{"status":"close"},"qrcode":{"count":0}}'], // criou, ainda sem QR
            ['status' => 201, 'body' => '{}'],                                                  // webhook/set
            ['status' => 200, 'body' => '{"instance":{"state":"connecting"}}'],                 // connectionState
            ['status' => 200, 'body' => '{"count":0}'],                                         // ainda gerando
            ['status' => 200, 'body' => '{"pairingCode":null,"code":"2@x","base64":"data:image/png;base64,QUJD","count":1}'],
        ];
        $naps = 0;
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'talk-1', 'api_key' => 'k', 'webhook_secret' => 's'], $http, 10, function () use (&$naps) { $naps++; });
        $r = $gw->connect('http://app/webhook/1', 's');
        $this->assertSame('data:image/png;base64,QUJD', $r['qr']);
        $this->assertSame(1, $naps);
        $this->assertSame('http://app/webhook/1', $http->calls[2]['body']['webhook']['url']);

        // sem resposta do WhatsApp: desiste depois do tempo e diz o que fazer
        $http->responses = array_merge([['status' => 200, 'body' => '{"instance":{"state":"connecting"}}'], ['status' => 200, 'body' => '{"instance":{"state":"connecting"}}']],
            array_fill(0, 4, ['status' => 200, 'body' => '{"count":0}']));
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'talk-1', 'api_key' => 'k'], $http, 3, fn () => null);
        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('não mandou o QR Code a tempo');
        $gw->connect();
    }

    public function test_evolution_troca_o_codigo_lid_pelo_telefone(): void
    {
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], new FakeHttpClient());
        $body = fn (array $key) => json_encode(['event' => 'messages.upsert', 'data' => ['key' => $key + ['fromMe' => false, 'id' => 'L1'],
            'pushName' => 'Djalma', 'message' => ['conversation' => 'bom dia, estamos sem água']]]);
        $this->assertSame('5531987235451', $gw->parseWebhook($body(['remoteJid' => '187743727853723@lid', 'remoteJidAlt' => '5531987235451@s.whatsapp.net', 'addressingMode' => 'lid']))[0]->fromPhone);
        $this->assertSame('5531987235451', $gw->parseWebhook($body(['remoteJid' => '187743727853723@lid', 'senderPn' => '5531987235451@s.whatsapp.net']))[0]->fromPhone);
        $this->assertSame('5531987235451', $gw->parseWebhook($body(['remoteJid' => '5531987235451@s.whatsapp.net']))[0]->fromPhone);
    }

    public function test_localizacao_guarda_coordenadas_e_nome_do_lugar(): void
    {
        // 1.20.1: a tela monta o cartão com o link do mapa a partir da primeira linha
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], new FakeHttpClient());
        $payload = json_encode(['event' => 'messages.upsert', 'data' => ['key' => ['remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false, 'id' => 'L1'],
            'message' => ['locationMessage' => ['degreesLatitude' => -19.93245, 'degreesLongitude' => -43.93812, 'name' => 'Portaria', 'address' => 'Rua A, 1']]]]);
        $this->assertSame("-19.93245,-43.93812\nPortaria — Rua A, 1", $gw->parseWebhook($payload)[0]->body);
        $live = json_encode(['event' => 'messages.upsert', 'data' => ['key' => ['remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false, 'id' => 'L2'],
            'message' => ['liveLocationMessage' => ['degreesLatitude' => -19.9, 'degreesLongitude' => -43.9]]]]);
        $this->assertSame('location', $gw->parseWebhook($live)[0]->type);
        $this->assertSame('-19.9,-43.9', $gw->parseWebhook($live)[0]->body);
        $cloud = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['from' => '5531999998888', 'id' => 'wamid.L', 'type' => 'location',
            'location' => ['latitude' => -19.5, 'longitude' => -43.5]]]]]]]]]);
        $this->assertSame('-19.5,-43.5', $this->cloud()->parseWebhook($cloud)[0]->body);
    }

    public function test_evolution_marca_pessoas_no_grupo(): void
    {
        // 1.21.0: @menção vai no campo "mentioned" da Evolution v2, também respondendo (citação)
        $http = new FakeHttpClient();
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], $http);
        $gw->sendGroupText('120363@g.us', 'Oi @5531966665555', null, ['5531966665555']);
        $this->assertSame(['number' => '120363@g.us', 'text' => 'Oi @5531966665555', 'mentioned' => ['5531966665555']], $http->calls[0]['body']);
        $gw->sendGroupText('120363@g.us', 'Oi @5531966665555', ['id' => 'G1', 'text' => 'x'], ['5531966665555']);
        $this->assertSame(['5531966665555'], $http->calls[1]['body']['mentioned']);
        $this->assertSame('G1', $http->calls[1]['body']['quoted']['key']['id']);
        $gw->sendGroupText('120363@g.us', 'sem marcação');
        $this->assertArrayNotHasKey('mentioned', $http->calls[2]['body']);
    }

    public function test_evolution_le_ligacao_recebida_so_no_offer(): void
    {
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], new FakeHttpClient());
        $call = fn (array $d) => $gw->parseWebhook(json_encode(['event' => 'call', 'data' => $d + ['id' => 'CALL1', 'from' => '5531999998888@s.whatsapp.net']]));
        $items = $call(['status' => 'offer', 'isVideo' => true]);
        $this->assertEquals([new IncomingCall('CALL1', '5531999998888', true)], $items);
        $this->assertEquals([new IncomingCall('CALL1', '5531999998888', false)], $call(['status' => 'offer', 'from' => '5531999998888:7@s.whatsapp.net']));
        $this->assertSame([], $call(['status' => 'reject']));      // fim da mesma ligação
        $this->assertSame([], $call(['status' => 'terminate']));
        $this->assertSame([], $call(['status' => 'offer', 'isGroup' => true]));
        $this->assertSame([], $call(['status' => 'offer', 'from' => '123456789@lid'])); // sem telefone
    }

    public function test_evolution_configura_recusa_de_ligacao_sem_mexer_no_resto(): void
    {
        $http = new FakeHttpClient();
        $http->responses = [
            ['status' => 200, 'body' => '{"rejectCall":false,"msgCall":"","groupsIgnore":false,"alwaysOnline":true,"readMessages":false,"readStatus":false,"syncFullHistory":false,"wavoipToken":null}'],
            ['status' => 201, 'body' => '{}'],
        ];
        $gw = new EvolutionGateway(['base_url' => 'http://evo', 'instance' => 'i', 'api_key' => 'k', 'webhook_secret' => 's'], $http);
        $this->assertTrue($gw->setCallSettings('Não atendemos ligação.'));
        $this->assertSame('http://evo/settings/find/i', $http->calls[0]['url']);
        $this->assertSame('http://evo/settings/set/i', $http->calls[1]['url']);
        $this->assertSame(['rejectCall' => true, 'msgCall' => 'Não atendemos ligação.', 'groupsIgnore' => false, 'alwaysOnline' => true,
            'readMessages' => false, 'readStatus' => false, 'syncFullHistory' => false], $http->calls[1]['body']);
        $this->assertContains('CALL', EvolutionGateway::WEBHOOK_EVENTS);
    }
}
