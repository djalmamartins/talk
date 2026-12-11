<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\InboxQuery;
use ConnectTalk\Service\OutboxWorker;

final class MediaTest extends DbTestCase
{
    // PNG 1x1 de verdade (o tipo é conferido pelo conteúdo)
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private function worker(): OutboxWorker
    {
        return new OutboxWorker($this->db, $this->gateways(), new EventBus($this->db), $this->media);
    }

    public function test_atendente_envia_pdf_com_legenda_assinada_e_worker_manda_pela_evolution(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $ana = $this->agent(2, 'Financeiro');
        $this->db->run('DELETE FROM talk_outbox'); // a mensagem da Jack não interessa aqui
        $msgId = $this->svc->sendFile($id, $ana, self::PDF, 'application/pdf', 'boleto nov.pdf', 'Segue o boleto', 'Ana');

        $m = $this->db->one('SELECT * FROM talk_messages WHERE id = ?', [$msgId]);
        $this->assertSame('document', $m['type']);
        $this->assertSame("*Ana:*\nSegue o boleto", $m['body']);
        $this->assertSame('boleto nov.pdf', $m['media_name']);
        $this->assertFileExists($this->mediaRoot . '/' . $m['media_path']);
        $this->assertSame('open', $this->conv($id)['status'], 'enviar arquivo assume a conversa, como responder');

        $this->assertSame(1, $this->worker()->runOnce());
        $call = end($this->http->calls);
        $this->assertSame('http://evo:8080/message/sendMedia/connect', $call['url']);
        $this->assertSame('document', $call['body']['mediatype']);
        $this->assertSame('boleto nov.pdf', $call['body']['fileName']);
        $this->assertSame(self::PDF, base64_decode($call['body']['media']));
        $this->assertSame('sent', $this->db->one('SELECT ack FROM talk_messages WHERE id = ?', [$msgId])['ack']);
    }

    public function test_recusa_tipo_nao_aceito_tamanho_e_quem_nao_tem_acesso(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        foreach (["<html><script>alert(1)</script></html>", "MZ\x90\x00executavel"] as $bad) {
            try {
                $this->svc->sendFile($id, $this->agent(2, 'Financeiro'), $bad, 'image/png', 'foto.png');
                $this->fail('deveria recusar');
            } catch (DomainError $e) {
                $this->assertStringContainsString('Tipo de arquivo', $e->getMessage());
            }
        }
        try {
            $this->svc->sendFile($id, $this->agent(4, 'Manutenção'), base64_decode(self::PNG), 'image/png', 'x.png');
            $this->fail('outro setor não envia');
        } catch (DomainError $e) {
            $this->assertSame(403, $e->getCode());
        }
        $this->assertDirectoryDoesNotExist($this->mediaRoot . '/media', 'nada gravado quando recusa');
        $this->expectExceptionMessage('16 MB');
        $this->svc->sendFile($id, $this->agent(2, 'Financeiro'), str_repeat('a', 16 * 1024 * 1024 + 1), 'text/plain', 'grande.txt');
    }

    public function test_audio_vai_sem_legenda_pela_rota_de_audio(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $this->db->run('DELETE FROM talk_outbox');
        $ogg = "OggS\x00\x02" . str_repeat("\x00", 20) . "\x01\x1eOpusHead" . str_repeat("\x00", 40);
        $msgId = $this->svc->sendFile($id, $this->agent(2, 'Financeiro'), $ogg, 'audio/ogg', 'audio.ogg', 'ignorada', 'Ana');
        $m = $this->db->one('SELECT type, body, media_mime FROM talk_messages WHERE id = ?', [$msgId]);
        $this->assertSame(['audio', null, 'audio/ogg'], [$m['type'], $m['body'], $m['media_mime']]);
        $this->worker()->runOnce();
        $this->assertSame('http://evo:8080/message/sendWhatsAppAudio/connect', end($this->http->calls)['url']);
    }

    public function test_audio_gravado_no_talk_vira_nota_de_voz_ogg_e_recusa_o_que_nao_e_audio(): void
    {
        exec('command -v ffmpeg', $o, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('ffmpeg não instalado');
        }
        $webm = tempnam(sys_get_temp_dir(), 'rec') . '.webm';
        exec('ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=300:duration=1 -c:a libopus -f webm ' . escapeshellarg($webm), $o, $rc);
        $this->assertSame(0, $rc);
        $id = $this->routed('preciso da segunda via do boleto');
        $this->db->run('DELETE FROM talk_outbox');
        $ana = $this->agent(2, 'Financeiro');
        $msgId = $this->svc->sendFile($id, $ana, (string) file_get_contents($webm), 'audio/webm;codecs=opus', 'audio.webm', 'sem legenda', 'Ana', true);
        unlink($webm);
        $m = $this->db->one('SELECT type, body, media_mime, media_name, media_path FROM talk_messages WHERE id = ?', [$msgId]);
        $this->assertSame(['audio', null, 'audio/ogg'], [$m['type'], $m['body'], $m['media_mime']]);
        $this->assertMatchesRegularExpression('/^audio-\d{8}-\d{6}\.ogg$/', $m['media_name']);
        $this->assertStringStartsWith('OggS', (string) file_get_contents($this->mediaRoot . '/' . $m['media_path']));
        $this->worker()->runOnce();
        $call = end($this->http->calls);
        $this->assertSame('http://evo:8080/message/sendWhatsAppAudio/connect', $call['url']);
        $this->assertStringStartsWith('OggS', base64_decode($call['body']['audio']));

        try {
            $this->svc->sendFile($id, $ana, self::PDF, 'application/pdf', 'x.pdf', null, 'Ana', true);
            $this->fail('PDF como gravação devia ser recusado');
        } catch (DomainError $e) {
            $this->assertStringContainsString('não é um áudio', $e->getMessage());
        }
        try {
            $this->svc->sendFile($id, $this->agent(4, 'Manutenção'), "OggS\x00", 'audio/ogg', 'a.ogg', null, null, true);
            $this->fail('outro setor não grava nesta conversa');
        } catch (DomainError $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    public function test_imagem_recebida_e_baixada_pelo_worker_e_tenta_de_novo_quando_falha(): void
    {
        $this->svc->handleInbound($this->channelId, new InboundMessage('IMG1', '5531999998888', 'image', 'olha o vazamento', 'Maria', 'IMG1', 'image/jpeg'));
        $this->assertSame('pending:IMG1', $this->db->one("SELECT media_path FROM talk_messages WHERE provider_message_id = 'IMG1'")['media_path']);

        $this->http->responses[] = ['status' => 500, 'body' => '{}'];
        $w = $this->worker();
        $this->assertSame(0, $w->fetchMedia());
        $this->assertSame('pending:1:IMG1', $this->db->one("SELECT media_path FROM talk_messages WHERE provider_message_id = 'IMG1'")['media_path']);

        $this->http->responses[] = ['status' => 200, 'body' => json_encode(['base64' => self::PNG, 'mimetype' => 'image/png'])];
        $this->assertSame(1, $w->fetchMedia());
        $call = end($this->http->calls);
        $this->assertSame('http://evo:8080/chat/getBase64FromMediaMessage/connect', $call['url']);
        $this->assertSame('IMG1', $call['body']['message']['key']['id']);
        $m = $this->db->one("SELECT * FROM talk_messages WHERE provider_message_id = 'IMG1'");
        $this->assertMatchesRegularExpression('#^media/\d{4}/\d{2}/[a-f0-9]{32}\.png$#', $m['media_path']);
        $this->assertSame('image/png', $m['media_mime'], 'tipo pelo conteúdo, não pelo que veio declarado');
    }

    public function test_midia_que_nao_baixa_tres_vezes_fica_indisponivel(): void
    {
        $this->svc->handleInbound($this->channelId, new InboundMessage('DOC1', '5531999998888', 'document', 'contrato.pdf', 'Maria', 'DOC1', 'application/pdf'));
        $w = $this->worker();
        for ($i = 0; $i < 3; $i++) {
            $this->http->responses[] = ['status' => 404, 'body' => '{}'];
            $w->fetchMedia();
        }
        $this->assertSame('failed:DOC1', $this->db->one("SELECT media_path FROM talk_messages WHERE provider_message_id = 'DOC1'")['media_path']);
        $this->assertSame(0, $w->fetchMedia(), 'não tenta mais');
    }

    public function test_download_confere_setor_e_historico_oculto(): void
    {
        $this->svc->handleInbound($this->channelId, new InboundMessage('IMG2', '5531999998888', 'image', 'segunda via do boleto', 'Maria', 'IMG2', 'image/png'));
        $this->http->responses[] = ['status' => 200, 'body' => json_encode(['base64' => self::PNG, 'mimetype' => 'image/png'])];
        $this->worker()->fetchMedia();
        $id = (int) $this->db->one("SELECT conversation_id FROM talk_messages WHERE provider_message_id = 'IMG2'")['conversation_id'];
        $this->triage();
        $msgId = (int) $this->db->one("SELECT id FROM talk_messages WHERE provider_message_id = 'IMG2'")['id'];
        $q = new InboxQuery($this->db, new AccessPolicy());

        $this->assertStringStartsWith('media/', $q->mediaFor($this->agent(2, 'Financeiro'), $msgId)['media_path']);
        try {
            $q->mediaFor($this->agent(4, 'Manutenção'), $msgId);
            $this->fail('outro setor não baixa');
        } catch (DomainError $e) {
            $this->assertSame(403, $e->getCode());
        }

        // transferida sem manter histórico: quem recebe não vê a imagem antiga, nem paginando para trás
        $beto = 77;
        $this->db->run("INSERT INTO talk_users (id, name, email, password_hash) VALUES (77, 'Beto', 'beto@x', 'x')");
        $this->db->insert('talk_staff', ['user_id' => $beto, 'sector_id' => $this->sectors['Manutenção'], 'role' => 'agent']);
        $this->svc->transfer($id, new StaffMember(1, true), $this->sectors['Manutenção'], 'só o reparo', $beto, keepHistory: false);
        $agentBeto = $this->agent($beto, 'Manutenção');
        $this->assertSame([], $q->messages($agentBeto, $id, $msgId + 1), 'paginação respeita o histórico oculto');
        $this->expectExceptionCode(403);
        $q->mediaFor($agentBeto, $msgId);
    }

    public function test_audio_de_voz_recebido_vai_com_a_mensagem_inteira_para_a_evolution_decifrar(): void
    {
        // a Evolution não guarda mensagens: só pelo id ela responde "Message not found" (causa do áudio mudo em 11/12)
        $gw = $this->gateways()->forChannel($this->channelId);
        $webhook = json_encode(['event' => 'messages.upsert', 'data' => [
            'key' => ['remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false, 'id' => 'AUD1'], 'pushName' => 'Maria',
            'message' => ['audioMessage' => ['url' => 'https://mmg.whatsapp.net/x.enc', 'mimetype' => 'audio/ogg; codecs=opus',
                'mediaKey' => 'a2V5', 'directPath' => '/v/x.enc', 'ptt' => true, 'seconds' => 7]],
        ]]);
        $in = $gw->parseWebhook($webhook)[0];
        $this->assertSame('audio', $in->type);
        $this->svc->handleInbound($this->channelId, $in);
        $this->assertNotNull($this->db->one("SELECT media_source FROM talk_messages WHERE provider_message_id = 'AUD1'")['media_source']);

        $ogg = "OggS\x00\x02" . str_repeat("\x00", 20) . "\x01\x1eOpusHead" . str_repeat("\x00", 40);
        $this->http->responses[] = ['status' => 200, 'body' => json_encode(['base64' => base64_encode($ogg), 'mimetype' => 'audio/ogg; codecs=opus'])];
        $this->assertSame(1, $this->worker()->fetchMedia());
        $call = end($this->http->calls);
        $this->assertSame('AUD1', $call['body']['message']['key']['id']);
        $this->assertSame('a2V5', $call['body']['message']['message']['audioMessage']['mediaKey'], 'manda a chave de decifrar');
        $m = $this->db->one("SELECT * FROM talk_messages WHERE provider_message_id = 'AUD1'");
        $this->assertMatchesRegularExpression('#^media/\d{4}/\d{2}/[a-f0-9]{32}\.ogg$#', $m['media_path']);
        $this->assertSame('audio/ogg', $m['media_mime']);
        $this->assertNull($m['media_source'], 'apagada depois do download');
    }
}
