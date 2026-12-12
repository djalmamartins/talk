<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\GroupService;
use ConnectTalk\Service\InboxQuery;
use ConnectTalk\Service\MessageMenu;
use ConnectTalk\Service\OutboxWorker;
use ConnectTalk\Service\WebhookHandler;

/** Menu da mensagem como o do WhatsApp (1.13.0): reagir, responder citando, encaminhar, apagar e editar. */
final class MessageMenuTest extends DbTestCase
{
    private GroupService $groups;
    private MessageMenu $menu;
    private WebhookHandler $webhook;
    private int $ana;
    private int $beto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->groups = new GroupService($this->db, $this->gateways(), new EventBus($this->db), null, $this->media);
        $this->menu = new MessageMenu($this->db, $this->gateways(), new EventBus($this->db), new AccessPolicy(), $this->svc, $this->groups);
        $this->webhook = new WebhookHandler($this->gateways(), $this->svc, $this->groups, $this->menu);
        $this->ana = $this->db->insert('talk_users', ['name' => 'Ana Lima', 'email' => 'ana@exemplo.test', 'password_hash' => 'x']);
        $this->beto = $this->db->insert('talk_users', ['name' => 'Beto Reis', 'email' => 'beto@exemplo.test', 'password_hash' => 'x']);
    }

    private function hook(string $event, array $data): void
    {
        $r = $this->webhook->handle($this->channelId, (string) json_encode(['event' => $event, 'data' => $data]), ['X-Talk-Secret' => 's3cret']);
        $this->assertSame(200, $r['status']);
    }

    private function me(?int $id = null): StaffMember
    {
        return new StaffMember($id ?? $this->ana, false, [$this->sectors['Financeiro']]);
    }

    /** Conversa no Financeiro, aceita pela Ana. @return int id da conversa */
    private function openConv(string $phone = '5531999998888'): int
    {
        $this->routed('quero a segunda via do boleto', $phone);
        $cid = (int) $this->db->one('SELECT c.id FROM talk_conversations c JOIN talk_contacts ct ON ct.id = c.contact_id WHERE ct.phone = ?', [$phone])['id'];
        $this->svc->accept($cid, $this->me());
        return $cid;
    }

    private function send(int $cid, string $text, ?int $replyTo = null): int
    {
        $id = $this->svc->reply($cid, $this->me(), $text, 'Ana', $replyTo);
        (new OutboxWorker($this->db, $this->gateways(), new EventBus($this->db), $this->media))->runOnce();
        return $id;
    }

    private function msgs(int $cid): array
    {
        return (new InboxQuery($this->db, new AccessPolicy()))->messages($this->me(), $cid);
    }

    public function testRespostaCitandoSaiComoResponderDoWhatsapp(): void
    {
        $cid = $this->openConv();
        $in = (int) $this->db->one("SELECT id FROM talk_messages WHERE conversation_id = ? AND direction = 'in'", [$cid])['id'];
        $this->send($cid, 'Segue a segunda via.', $in);
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/message/sendText/connect', $call['url']);
        $this->assertSame('5531999998888@s.whatsapp.net', $call['body']['number']);
        $this->assertSame('IN1', $call['body']['quoted']['key']['id']);
        $this->assertFalse($call['body']['quoted']['key']['fromMe']);
        $this->assertSame("*Ana:*\nSegue a segunda via.", $call['body']['text']);
        $all = $this->msgs($cid);
        $last = end($all);
        $this->assertSame($in, $last['reply_to']['id']);
        $this->assertSame('quero a segunda via do boleto', $last['reply_to']['body']);

        // citação de outra conversa é recusada
        $other = $this->openConv('5531977776666');
        $this->expectException(DomainError::class);
        $this->svc->reply($other, $this->me(), 'x', null, $in);
    }

    public function testClienteRespondeCitandoEReageSemCriarMensagemNova(): void
    {
        $cid = $this->openConv();
        $out = $this->send($cid, 'Qual o apartamento?');
        $pid = $this->db->one('SELECT provider_message_id p FROM talk_messages WHERE id = ?', [$out])['p'];
        $this->hook('messages.upsert', ['key' => ['id' => 'IN9', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false], 'pushName' => 'Maria',
            'message' => ['extendedTextMessage' => ['text' => '302', 'contextInfo' => ['stanzaId' => $pid]]]]);
        $count = (int) $this->db->one('SELECT COUNT(*) n FROM talk_messages WHERE conversation_id = ?', [$cid])['n'];
        $this->hook('messages.upsert', ['key' => ['id' => 'R1', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false], 'pushName' => 'Maria',
            'message' => ['reactionMessage' => ['key' => ['id' => $pid, 'fromMe' => true], 'text' => '👍']]]);
        $this->assertSame($count, (int) $this->db->one('SELECT COUNT(*) n FROM talk_messages WHERE conversation_id = ?', [$cid])['n'], 'reação não vira mensagem');
        $msgs = $this->msgs($cid);
        $byId = array_column($msgs, null, 'id');
        $this->assertSame('👍', $byId[$out]['reaction_in']);
        $this->assertSame($out, $msgs[array_key_last($msgs)]['reply_to']['id']);
        // tirou a reação
        $this->hook('messages.upsert', ['key' => ['id' => 'R2', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false],
            'message' => ['reactionMessage' => ['key' => ['id' => $pid], 'text' => '']]]);
        $this->assertNull(array_column($this->msgs($cid), null, 'id')[$out]['reaction_in']);
    }

    public function testAtendenteReage(): void
    {
        $cid = $this->openConv();
        $in = (int) $this->db->one("SELECT id FROM talk_messages WHERE conversation_id = ? AND direction = 'in'", [$cid])['id'];
        $this->menu->react($this->me(), $in, '❤️');
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/message/sendReaction/connect', $call['url']);
        $this->assertSame(['remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false, 'id' => 'IN1'], $call['body']['key']);
        $this->assertSame('❤️', $call['body']['reaction']);
        $this->assertSame('❤️', array_column($this->msgs($cid), null, 'id')[$in]['reaction_out']);
        foreach (['abc', '<b>', str_repeat('😀', 9)] as $bad) {
            try {
                $this->menu->react($this->me(), $in, $bad);
                $this->fail("aceitou $bad");
            } catch (DomainError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testApagarParaTodosSoAPropriaEDentroDoPrazo(): void
    {
        $cid = $this->openConv();
        $out = $this->send($cid, 'Mensagem errada');
        try {
            $this->menu->revoke(new StaffMember($this->beto, false, [$this->sectors['Financeiro']]), $out);
            $this->fail('outro atendente apagou');
        } catch (DomainError $e) {
            $this->assertSame(403, $e->getCode());
        }
        $this->menu->revoke($this->me(), $out);
        $call = end($this->http->calls);
        $this->assertSame('DELETE', $call['method']);
        $this->assertStringEndsWith('/chat/deleteMessageForEveryone/connect', $call['url']);
        $this->assertTrue($call['body']['fromMe']);
        $row = array_column($this->msgs($cid), null, 'id')[$out];
        $this->assertTrue($row['deleted']);
        $this->assertNull($row['body']);
        $this->assertSame("*Ana:*\nMensagem errada", $this->db->one('SELECT body FROM talk_messages WHERE id = ?', [$out])['body'], 'o texto fica guardado');

        $old = $this->send($cid, 'Antiga');
        $this->db->run('UPDATE talk_messages SET created_at = NOW() - INTERVAL 3 DAY WHERE id = ?', [$old]);
        $this->expectExceptionMessage('2 dias');
        $this->menu->revoke($this->me(), $old);
    }

    public function testEditarMantemAAssinaturaEGuardaOOriginal(): void
    {
        $cid = $this->openConv();
        $out = $this->send($cid, 'Boleto vence dia 10');
        $this->menu->edit($this->me(), $out, 'Boleto vence dia 15');
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/chat/updateMessage/connect', $call['url']);
        $this->assertSame("*Ana:*\nBoleto vence dia 15", $call['body']['text']);
        $row = $this->db->one('SELECT body, original_body, edited_at FROM talk_messages WHERE id = ?', [$out]);
        $this->assertSame("*Ana:*\nBoleto vence dia 15", $row['body']);
        $this->assertSame("*Ana:*\nBoleto vence dia 10", $row['original_body']);
        $this->assertTrue(array_column($this->msgs($cid), null, 'id')[$out]['edited']);

        $this->db->run('UPDATE talk_messages SET created_at = NOW() - INTERVAL 16 MINUTE WHERE id = ?', [$out]);
        $this->expectExceptionMessage('15 minutos');
        $this->menu->edit($this->me(), $out, 'de novo');
    }

    public function testClienteApagaOuEditaPeloWhatsapp(): void
    {
        $cid = $this->openConv();
        $this->hook('messages.upsert', ['key' => ['id' => 'IN7', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false],
            'message' => ['conversation' => 'meu cpf é 123']]);
        $this->hook('messages.upsert', ['key' => ['id' => 'IN8', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false],
            'message' => ['conversation' => 'apto 30']]);
        $this->hook('messages.edited', ['key' => ['id' => 'IN7', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false], 'type' => 'REVOKE']);
        $this->hook('messages.edited', ['key' => ['id' => 'IN8', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false], 'type' => 'MESSAGE_EDIT',
            'editedMessage' => ['conversation' => 'apto 302']]);
        $by = array_column($this->msgs($cid), null, 'id');
        $ids = array_column($this->db->all("SELECT id, provider_message_id p FROM talk_messages WHERE provider_message_id IN ('IN7','IN8')"), 'id', 'p');
        $this->assertTrue($by[$ids['IN7']]['deleted']);
        $this->assertNull($by[$ids['IN7']]['body']);
        $this->assertSame('apto 302', $by[$ids['IN8']]['body']);
        $this->assertTrue($by[$ids['IN8']]['edited']);
        // a outra forma da Evolution avisar que apagou (messages.delete)
        $this->hook('messages.upsert', ['key' => ['id' => 'IN10', 'remoteJid' => '5531999998888@s.whatsapp.net', 'fromMe' => false], 'message' => ['conversation' => 'x']]);
        $this->hook('messages.delete', ['remoteJid' => '5531999998888@s.whatsapp.net', 'id' => 'IN10', 'fromMe' => false, 'status' => 'DELETED']);
        $this->assertNotNull($this->db->one("SELECT deleted_at FROM talk_messages WHERE provider_message_id = 'IN10'")['deleted_at']);
    }

    public function testEncaminharParaOutraConversaEParaUmGrupo(): void
    {
        $a = $this->openConv();
        $b = $this->openConv('5531977776666');
        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363001@g.us', 'name' => 'Aurora']);
        $out = $this->send($a, 'O síndico pediu para avisar da obra.');

        $this->assertSame(2, $this->menu->forward($this->me(), 'conversa', $out, [['kind' => 'conversa', 'id' => $b], ['kind' => 'grupo', 'id' => $gid]]));
        $fw = $this->db->one('SELECT body, forwarded, author_user_id FROM talk_messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 1', [$b]);
        $this->assertSame('O síndico pediu para avisar da obra.', $fw['body'], 'sem a assinatura de quem escreveu');
        $this->assertSame(1, (int) $fw['forwarded']);
        $grp = end($this->http->calls);
        $this->assertSame('120363001@g.us', $grp['body']['number']);
        $this->assertTrue($this->groups->messages($gid)['items'][0]['forwarded']);

        // de outro setor não encaminha (sem acesso à conversa de destino)
        $this->expectException(DomainError::class);
        $this->menu->forward(new StaffMember($this->beto, false, [$this->sectors['Manutenção']]), 'conversa', $out, [['kind' => 'conversa', 'id' => $b]]);
    }

    public function testEncaminharArquivoRecebido(): void
    {
        $a = $this->openConv();
        $b = $this->openConv('5531977776666');
        $file = $this->media->save("%PDF-1.4\n%%EOF", 'application/pdf', 'boleto.pdf');
        $mid = $this->db->insert('talk_messages', ['conversation_id' => $a, 'direction' => 'in', 'type' => 'document', 'body' => 'boleto.pdf',
            'media_path' => $file['path'], 'media_mime' => $file['mime'], 'media_name' => $file['name'], 'media_size' => $file['size'], 'provider_message_id' => 'DOC1', 'ack' => 'received']);
        $this->menu->forward($this->me(), 'conversa', $mid, [['kind' => 'conversa', 'id' => $b]]);
        (new OutboxWorker($this->db, $this->gateways(), new EventBus($this->db), $this->media))->runOnce();
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/message/sendMedia/connect', $call['url']);
        $this->assertSame('5531977776666', $call['body']['number']);
        $this->assertSame('boleto.pdf', $call['body']['fileName']);
    }

    public function testGrupoReacoesArquivoEResponderEmParticular(): void
    {
        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363001@g.us', 'name' => 'Aurora']);
        $this->hook('messages.upsert', ['key' => ['id' => 'G1', 'remoteJid' => '120363001@g.us', 'participant' => '5531988887777@s.whatsapp.net', 'fromMe' => false],
            'pushName' => 'Bruno', 'message' => ['conversation' => 'O portão quebrou']]);
        foreach (['5531911112222', '5531933334444'] as $i => $p) {
            $this->hook('messages.upsert', ['key' => ['id' => 'GR' . $i, 'remoteJid' => '120363001@g.us', 'participant' => "$p@s.whatsapp.net", 'fromMe' => false],
                'message' => ['reactionMessage' => ['key' => ['id' => 'G1'], 'text' => '😮']]]);
        }
        $items = $this->groups->messages($gid)['items'];
        $this->assertCount(1, $items, 'reação não vira mensagem no grupo');
        $this->assertSame(['😮' => 2], $items[0]['reactions']);

        // a Connect reage: a chave leva quem escreveu
        $this->groups->react(new StaffMember($this->ana), $items[0]['id'], '🙏');
        $call = end($this->http->calls);
        $this->assertSame('5531988887777@s.whatsapp.net', $call['body']['key']['participant']);
        $this->assertSame('🙏', $this->groups->messages($gid)['items'][0]['reaction_out']);

        // responder em particular: o telefone de quem escreveu e o trecho
        $p = $this->groups->privateTarget($items[0]['id']);
        $this->assertSame(['phone' => '5531988887777', 'name' => 'Bruno', 'quote' => 'O portão quebrou'], $p);

        // arquivo no grupo: sai pela Evolution para o grupo e aparece na conversa
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->groups->sendFile(new StaffMember($this->ana), $gid, $png, 'image/png', 'foto.png', 'Olha o portão');
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/message/sendMedia/connect', $call['url']);
        $this->assertSame('120363001@g.us', $call['body']['number']);
        $gi = $this->groups->messages($gid)['items'];
        $last = end($gi);
        $this->assertSame('image', $last['type']);
        $this->assertSame('/media/grupo/' . $last['id'], $last['media']['url']);
        $this->assertSame('image/png', $this->groups->mediaFor($last['id'])['media_mime']);

        // encaminhar mensagem do grupo para uma conversa
        $cid = $this->openConv();
        $this->menu->forward($this->me(), 'grupo', $items[0]['id'], [['kind' => 'conversa', 'id' => $cid]]);
        $this->assertSame('O portão quebrou', $this->db->one('SELECT body FROM talk_messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 1', [$cid])['body']);

        // a Connect apaga a própria mensagem no grupo; o participante apaga a dele
        $this->db->run("UPDATE talk_group_messages SET provider_message_id = 'OUTX' WHERE id = ?", [$last['id']]);
        $this->groups->revoke(new StaffMember($this->ana), $last['id']);
        $this->hook('messages.edited', ['key' => ['id' => 'G1', 'remoteJid' => '120363001@g.us', 'participant' => '5531988887777@s.whatsapp.net'], 'type' => 'REVOKE']);
        $after = array_column($this->groups->messages($gid)['items'], null, 'id');
        $this->assertTrue($after[$last['id']]['deleted']);
        $this->assertNull($after[$last['id']]['media']);
        $this->assertTrue($after[$items[0]['id']]['deleted']);
        $this->assertNull($after[$items[0]['id']]['body']);
    }

    public function testResponderEmParticularSemTelefoneAvisa(): void
    {
        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363001@g.us', 'name' => 'Aurora']);
        $this->hook('messages.upsert', ['key' => ['id' => 'G1', 'remoteJid' => '120363001@g.us', 'participant' => '99887766@lid', 'fromMe' => false],
            'message' => ['conversation' => 'oi']]);
        $this->expectExceptionMessage('telefone');
        $this->groups->privateTarget($this->groups->messages($gid)['items'][0]['id']);
    }

    public function testMidiaQueChegaNoGrupoEBaixadaParaVerNoTalk(): void
    {
        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363001@g.us', 'name' => 'Aurora']);
        $this->hook('messages.upsert', ['key' => ['id' => 'GA1', 'remoteJid' => '120363001@g.us', 'participant' => '5531988887777@s.whatsapp.net', 'fromMe' => false],
            'pushName' => 'Bruno', 'message' => ['imageMessage' => ['mimetype' => 'image/png', 'url' => 'https://mmg.whatsapp.net/x', 'mediaKey' => 'k', 'caption' => 'portão']]]);
        $m = $this->groups->messages($gid)['items'][0];
        $this->assertSame('pending', $m['media']['state']);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $this->http->responses[] = ['status' => 201, 'body' => json_encode(['base64' => $png, 'mimetype' => 'image/png'])];
        $this->assertSame(1, $this->groups->fetchMedia());
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/chat/getBase64FromMediaMessage/connect', $call['url']);
        $this->assertSame('GA1', $call['body']['message']['key']['id']);
        $m = $this->groups->messages($gid)['items'][0];
        $this->assertSame('ok', $m['media']['state']);
        $this->assertSame('image/png', $this->groups->mediaFor($m['id'])['media_mime']);
        $this->assertSame('portão', $m['body']);
    }

    public function testCartaoDeContatoNoAtendimentoENoGrupo(): void
    {
        $cid = $this->openConv();
        $this->menu->sendContact($this->me(), $cid, 'Portaria Aurora', '(31) 3333-4444');
        (new OutboxWorker($this->db, $this->gateways(), new EventBus($this->db), $this->media))->runOnce();
        $call = end($this->http->calls);
        $this->assertStringEndsWith('/message/sendContact/connect', $call['url']);
        $this->assertSame([['fullName' => 'Portaria Aurora', 'wuid' => '553133334444', 'phoneNumber' => '+553133334444']], $call['body']['contact']);
        $this->assertSame('sent', $this->db->one("SELECT ack FROM talk_messages WHERE type = 'contact'")['ack']);

        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363001@g.us', 'name' => 'Aurora']);
        $this->groups->sendContact(new StaffMember($this->ana), $gid, 'Síndico', '5531988887777');
        $this->assertSame('120363001@g.us', end($this->http->calls)['body']['number']);
        $this->expectExceptionMessage('telefone inválido');
        $this->groups->sendContact(new StaffMember($this->ana), $gid, 'X', '123');
    }
}
