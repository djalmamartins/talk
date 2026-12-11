<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Realtime\SseStream;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\GroupService;
use ConnectTalk\Service\Notifications;
use ConnectTalk\Service\WebhookHandler;

/** Grupos do WhatsApp (1.12.0): nunca abrem atendimento, chamado nem fila; tela Grupos acompanha e responde. */
final class GroupsTest extends DbTestCase
{
    private GroupService $groups;
    private WebhookHandler $webhook;
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->run('UPDATE talk_channels SET phone = ? WHERE id = ?', ['5531900001111', $this->channelId]);
        $this->groups = new GroupService($this->db, $this->gateways(), new EventBus($this->db));
        $this->webhook = new WebhookHandler($this->gateways(), $this->svc, $this->groups);
        $this->ana = $this->db->insert('talk_users', ['name' => 'Ana Lima', 'email' => 'ana@exemplo.test', 'password_hash' => 'x']);
    }

    private function hook(array $key, array $message, string $name = 'Bruno'): void
    {
        $r = $this->webhook->handle($this->channelId, (string) json_encode(['event' => 'messages.upsert', 'data' => [
            'key' => $key + ['remoteJid' => '120363001@g.us', 'fromMe' => false], 'pushName' => $name, 'message' => $message,
        ]]), ['X-Talk-Secret' => 's3cret']);
        $this->assertSame(200, $r['status']);
    }

    private function rows(string $table): int
    {
        return (int) $this->db->one("SELECT COUNT(*) n FROM $table")['n'];
    }

    public function test_mensagem_de_grupo_nao_abre_atendimento_nem_fila(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'Bom dia, pessoal']);
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'Bom dia, pessoal']); // reenvio
        $this->triage();

        $this->assertSame(0, $this->rows('talk_conversations'));
        $this->assertSame(0, $this->rows('talk_contacts'));
        $this->assertSame(0, $this->rows('talk_outbox'), 'ninguém recebe menu, aviso ou protocolo no grupo');
        $this->assertSame(1, $this->rows('talk_group_messages'));
        $list = $this->groups->list();
        $this->assertCount(1, $list);
        $this->assertSame(1, $list[0]['unread']);
        $this->assertSame(0, $list[0]['mentions']);
        $this->assertSame('Bom dia, pessoal', $list[0]['preview']);
    }

    public function test_marcacao_da_connect_fica_em_destaque_ate_responder(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'Alguém sabe da reunião?']);
        $this->hook(['id' => 'G2', 'participant' => '5531988887777@s.whatsapp.net'], ['extendedTextMessage' => ['text' => '@5531900001111 o portão quebrou',
            'contextInfo' => ['mentionedJid' => ['5531900001111@s.whatsapp.net']]]]);
        // número antigo sem o 9 também é a Connect
        $this->hook(['id' => 'G3', 'participant' => '5531977776666@s.whatsapp.net'], ['extendedTextMessage' => ['text' => 'oi',
            'contextInfo' => ['mentionedJid' => ['553100001111@s.whatsapp.net']]]], 'Carla');

        $this->assertSame(2, $this->groups->list()[0]['mentions']);
        $this->assertSame(2, $this->groups->pendingMentions()['count']);
        $gid = $this->groups->list()[0]['id'];
        $msgs = $this->groups->messages($gid)['items'];
        $this->assertSame([false, true, true], array_column($msgs, 'mention'));
        $this->assertSame('5531988887777', $msgs[1]['sender_phone']);
        $this->assertSame(0, $this->groups->list()[0]['unread'], 'abrir o grupo zera as novas');

        // sino: toda a equipe vê (atendente sem setor também)
        $n = (new Notifications($this->db, new AccessPolicy()))->for(new StaffMember($this->ana));
        $this->assertSame(['group'], array_column($n['items'], 'kind'));
        $this->assertSame(2, $n['items'][0]['count']);

        // responder citando a marcação: sai no grupo e dá as marcações por atendidas
        $this->groups->reply(new StaffMember($this->ana), $gid, 'Já chamamos o técnico.', $msgs[1]['id']);
        $sent = end($this->http->calls);
        $this->assertSame('120363001@g.us', $sent['body']['number']);
        $this->assertSame('G2', $sent['body']['quoted']['key']['id']);
        $this->assertSame(0, $this->groups->pendingMentions()['count']);
        $out = $this->db->one("SELECT * FROM talk_group_messages WHERE direction = 'out'");
        $this->assertSame('sent', $out['status']);
        $this->assertSame(0, $this->rows('talk_conversations'));

        // o eco da nossa resposta (fromMe) não duplica; responder a uma mensagem nossa conta como marcação
        $this->hook(['id' => (string) $out['provider_message_id'], 'fromMe' => true], ['conversation' => 'Já chamamos o técnico.']);
        $this->assertSame(1, $this->rows("talk_group_messages WHERE direction = 'out'"));
        $this->hook(['id' => 'G4', 'participant' => '5531988887777@s.whatsapp.net'], ['extendedTextMessage' => ['text' => 'Obrigado!',
            'contextInfo' => ['stanzaId' => (string) $out['provider_message_id']]]]);
        $this->assertSame(1, $this->groups->pendingMentions()['count']);
        $this->assertSame(1, $this->groups->markHandled(new StaffMember($this->ana), $gid));
        $this->assertSame(0, $this->groups->pendingMentions()['count']);
    }

    public function test_marcacao_pelo_codigo_lid_que_o_talk_aprende(): void
    {
        // a Connect escreveu no grupo pelo celular: o WhatsApp mostra o LID dela
        $this->hook(['id' => 'M1', 'fromMe' => true, 'participant' => '4455667788@lid'], ['conversation' => 'Aviso: falta de água amanhã']);
        $this->hook(['id' => 'G1', 'participant' => '99887766@lid'], ['extendedTextMessage' => ['text' => '@4455667788 até que horas?',
            'contextInfo' => ['mentionedJid' => ['4455667788@lid']]]]);
        $gid = $this->groups->list()[0]['id'];
        $msgs = $this->groups->messages($gid)['items'];
        $this->assertSame('out', $msgs[0]['direction']);
        $this->assertTrue($msgs[1]['mention']);
    }

    public function test_enquete_so_no_grupo_com_validacao(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $this->groups->list()[0]['id'];
        $me = new StaffMember($this->ana);
        foreach ([['', ['a', 'b']], ['Dia?', ['só uma']], ['Dia?', ['a', 'a']], ['Dia?', array_map('strval', range(1, 13))]] as [$q, $opts]) {
            try {
                $this->groups->poll($me, $gid, $q, $opts, false);
                $this->fail('deveria recusar');
            } catch (DomainError) {
                $this->addToAssertionCount(1);
            }
        }
        $this->groups->poll($me, $gid, 'Melhor dia para a limpeza?', ['Sábado', ' Domingo ', ''], true);
        $sent = end($this->http->calls);
        $this->assertStringEndsWith('/message/sendPoll/connect', $sent['url']);
        $this->assertSame(['Sábado', 'Domingo'], $sent['body']['values']);
        $this->assertSame(2, $sent['body']['selectableCount']);
        $poll = $this->db->one('SELECT * FROM talk_group_polls');
        $this->assertSame('["Sábado","Domingo"]', $poll['options']);
        $this->assertSame('📊 Melhor dia para a limpeza?', $this->groups->list()[0]['preview']);
    }

    public function test_falha_no_envio_avisa_e_fica_marcada(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $this->groups->list()[0]['id'];
        $this->http->responses[] = ['status' => 500, 'body' => '{"message":"desconectado"}'];
        try {
            $this->groups->reply(new StaffMember($this->ana), $gid, 'Olá');
            $this->fail('deveria avisar');
        } catch (DomainError $e) {
            $this->assertStringContainsString('desconectado', $e->getMessage());
        }
        $this->assertSame('failed', $this->db->one("SELECT status FROM talk_group_messages WHERE direction = 'out'")['status']);
    }

    public function test_numero_desativado_nao_responde_e_tempo_real_chega_a_todos(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $this->groups->list()[0]['id'];
        $events = (new SseStream($this->db, new AccessPolicy()))->fetch(new StaffMember($this->ana), 0);
        $this->assertContains('group.message', array_column($events, 'type'));

        $this->db->run("UPDATE talk_channels SET status = 'disabled' WHERE id = ?", [$this->channelId]);
        $this->assertFalse($this->groups->messages($gid)['group']['can_send']);
        $this->expectException(DomainError::class);
        $this->groups->reply(new StaffMember($this->ana), $gid, 'Olá');
    }
}
