<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Erp\ErpRegistry;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;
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

        // @menção (1.21.0): só vai quem aparece no texto, e telefone inválido não passa
        $this->groups->reply(new StaffMember($this->ana), $gid, 'Oi @5531988887777, já vamos', null, ['5531988887777', '5531911112222', '12']);
        $this->assertSame(['5531988887777'], end($this->http->calls)['body']['mentioned']);
        $this->db->run("DELETE FROM talk_group_messages WHERE direction = 'out' AND body LIKE 'Oi @%'");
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

    private function erpGroups(FakeHttpClient $erpHttp): GroupService
    {
        $g = new GroupService($this->db, $this->gateways(), new EventBus($this->db), new ErpRegistry(new ErpApi($erpHttp, 'https://erp.test/api/v1', 'ctk_x')));
        $this->webhook = new WebhookHandler($this->gateways(), $this->svc, $g);
        return $g;
    }

    private static function assemblyList(): array
    {
        return ['status' => 200, 'body' => (string) json_encode(['data' => [['id' => 9, 'title' => 'AGO 2026', 'status' => 'open',
            'items' => [['id' => 31, 'position' => 1, 'title' => 'Aprovação das contas'], ['id' => 32, 'position' => 2, 'title' => 'Obra do portão']]]]])];
    }

    public function test_enquete_ligada_a_assembleia_guarda_votos_como_prova_no_erp(): void
    {
        $erpHttp = new FakeHttpClient();
        $groups = $this->erpGroups($erpHttp);
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $groups->list()[0]['id'];
        $me = new StaffMember($this->ana);

        // sem condomínio escolhido não liga
        try {
            $groups->poll($me, $gid, 'Aprova a obra?', ['Sim', 'Não'], false, ['assembly_id' => 9]);
            $this->fail('deveria pedir o condomínio');
        } catch (DomainError $e) {
            $this->assertStringContainsString('condomínio', $e->getMessage());
        }
        $this->assertSame(0, $this->rows('talk_group_polls'));

        $groups->setCondominium($gid, 4, 'Residencial Jardins');
        $erpHttp->responses[] = self::assemblyList();
        try {
            $groups->poll($me, $gid, 'Aprova a obra?', ['Sim', 'Não'], false, ['assembly_id' => 9, 'item_id' => 99]);
            $this->fail('item fora da pauta');
        } catch (DomainError) {
            $this->addToAssertionCount(1);
        }
        $erpHttp->responses[] = self::assemblyList();
        $groups->poll($me, $gid, 'Aprova a obra?', ['Sim', 'Não'], false, ['assembly_id' => 9, 'item_id' => 32]);
        $this->assertStringEndsWith('/talk/condominiums/4/assemblies', end($erpHttp->calls)['url']);
        $poll = $this->db->one('SELECT * FROM talk_group_polls');
        $this->assertSame('pending', $poll['erp_status']);
        $this->assertSame('2. Obra do portão', $poll['erp_item_title']);
        $pollMsg = (string) $this->db->one("SELECT provider_message_id FROM talk_group_messages WHERE type = 'poll'")['provider_message_id'];

        // votos (a Evolution 2.3.7 manda a opção pelo nome); a pessoa mudou de ideia; opção estranha é ignorada
        $vote = fn (string $id, string $who, array $opts) => $this->hook(['id' => $id, 'participant' => $who],
            ['pollUpdateMessage' => ['pollCreationMessageKey' => ['id' => $pollMsg], 'vote' => ['selectedOptions' => $opts]]]);
        $vote('V1', '5531988887777@s.whatsapp.net', ['Não']);
        $vote('V2', '5531988887777@s.whatsapp.net', ['Sim']);
        $vote('V2', '5531988887777@s.whatsapp.net', ['Sim']); // reenvio
        $vote('V3', '99887766@lid', ['Sim', 'Talvez']);
        // voto em enquete que o Talk não criou fica de fora
        $this->hook(['id' => 'V4', 'participant' => '5531977776666@s.whatsapp.net'],
            ['pollUpdateMessage' => ['pollCreationMessageKey' => ['id' => 'CELULAR'], 'vote' => ['selectedOptions' => ['A']]]]);
        $this->assertSame(3, $this->rows('talk_group_poll_votes'));
        $this->assertSame(0, $this->rows('talk_conversations'));

        $item = array_values(array_filter($groups->messages($gid)['items'], static fn ($m) => $m['type'] === 'poll'))[0];
        $this->assertSame([['option' => 'Sim', 'votes' => 2, 'faces' => ['Bruno', 'Bruno']], ['option' => 'Não', 'votes' => 0, 'faces' => []]], $item['poll']['tally']);
        $this->assertSame(2, $item['poll']['voters']);
        $this->assertSame('pending', $item['poll']['erp']['status']);

        // worker: registra a enquete e manda os votos, cada um com o id do Talk (idempotente no ERP)
        $erpHttp->responses[] = ['status' => 201, 'body' => '{"data":{"id":77}}'];
        $erpHttp->responses[] = ['status' => 200, 'body' => '{"data":{"received":3,"duplicates":0}}'];
        $this->assertSame(['polls' => 1, 'votes' => 3], $groups->syncErp());
        [$reg, $votes] = array_slice($erpHttp->calls, -2);
        $this->assertStringEndsWith('/talk/polls', $reg['url']);
        $this->assertSame(['talk_poll_id' => (int) $poll['id'], 'condominium_id' => 4, 'assembly_id' => 9, 'item_id' => 32],
            array_intersect_key($reg['body'], array_flip(['talk_poll_id', 'condominium_id', 'assembly_id', 'item_id'])));
        $this->assertSame(['Sim', 'Não'], $reg['body']['options']);
        $this->assertStringEndsWith('/talk/polls/' . $poll['id'] . '/votes', $votes['url']);
        $this->assertSame(['5531988887777', '5531988887777', null], array_column($votes['body']['votes'], 'voter_phone'));
        $this->assertSame(['Sim'], $votes['body']['votes'][2]['options'], 'opção que não existe não vai');
        $this->assertSame(['polls' => 0, 'votes' => 0], $groups->syncErp(), 'nada repetido');

        $vote('V5', '5531977776666@s.whatsapp.net', ['Não']);
        $erpHttp->responses[] = ['status' => 200, 'body' => '{"data":{"received":1,"duplicates":0}}'];
        $this->assertSame(['polls' => 0, 'votes' => 1], $groups->syncErp());
    }

    public function test_erp_fora_do_ar_tenta_de_novo_e_depois_avisa(): void
    {
        $erpHttp = new FakeHttpClient();
        $groups = $this->erpGroups($erpHttp);
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $groups->list()[0]['id'];
        $groups->setCondominium($gid, 4, 'Residencial Jardins');
        $erpHttp->responses[] = self::assemblyList();
        $groups->poll(new StaffMember($this->ana), $gid, 'Aprova?', ['Sim', 'Não'], false, ['assembly_id' => 9]);

        for ($i = 1; $i <= 5; $i++) {
            $erpHttp->responses[] = ['status' => 503, 'body' => '{"error":{"message":"manutenção"}}'];
            $this->assertSame(['polls' => 0, 'votes' => 0], $groups->syncErp());
        }
        $poll = $this->db->one('SELECT * FROM talk_group_polls');
        $this->assertSame('failed', $poll['erp_status']);
        $this->assertStringContainsString('manutenção', (string) $poll['erp_error']);
        $calls = count($erpHttp->calls);
        $groups->syncErp();
        $this->assertCount($calls, $erpHttp->calls, 'depois de falhar de vez, não insiste');

        // token sem o escopo: mensagem clara
        $erpHttp->responses[] = ['status' => 403, 'body' => '{"error":{"code":"forbidden"}}'];
        try {
            $groups->assemblies($gid);
            $this->fail('deveria avisar do escopo');
        } catch (DomainError $e) {
            $this->assertStringContainsString('polls.write', $e->getMessage());
        }
    }

    public function test_resultado_da_enquete_mostra_quem_votou_em_que_e_quem_nao_votou(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531966665555@s.whatsapp.net'], ['conversation' => 'oi'], 'Dora');
        $gid = $this->groups->list()[0]['id'];
        $this->groups->poll(new StaffMember($this->ana), $gid, 'Aprova a obra?', ['Sim', 'Não'], false);
        $poll = $this->db->one('SELECT p.id, m.provider_message_id FROM talk_group_polls p JOIN talk_group_messages m ON m.id = p.message_id');
        $vote = fn (string $id, string $who, array $opts, string $name) => $this->hook(['id' => $id, 'participant' => $who],
            ['pollUpdateMessage' => ['pollCreationMessageKey' => ['id' => $poll['provider_message_id']], 'vote' => ['selectedOptions' => $opts]]], $name);
        $vote('V1', '5531988887777@s.whatsapp.net', ['Não'], 'Bruno');
        $vote('V2', '5531988887777@s.whatsapp.net', ['Sim'], 'Bruno'); // mudou de ideia: vale o último
        $vote('V3', '99887766@lid', ['Sim'], 'Carla');
        $vote('V4', '5531955554444@s.whatsapp.net', ['Não'], 'Fábio');
        $vote('V5', '5531955554444@s.whatsapp.net', [], 'Fábio'); // tirou o voto

        // membros do grupo pela Evolution: id em LID com o telefone ao lado, só LID, só telefone, e a própria Connect
        $this->http->responses[] = ['status' => 200, 'body' => (string) json_encode(['participants' => [
            ['id' => '5531900001111@s.whatsapp.net', 'admin' => 'superadmin'],
            ['id' => '111@lid', 'phoneNumber' => '5531988887777@s.whatsapp.net', 'admin' => null],
            ['id' => '99887766@lid', 'admin' => null],
            ['id' => '5531966665555@s.whatsapp.net', 'admin' => 'admin'],
            ['id' => '222@lid', 'name' => 'Edu', 'admin' => null],
            ['id' => '333@lid', 'phoneNumber' => '5531955554444@s.whatsapp.net'],
        ]])];
        $r = $this->groups->pollResult((int) $poll['id']);
        $this->assertStringContainsString('/group/participants/', end($this->http->calls)['url']);
        $this->assertSame([['option' => 'Sim', 'votes' => 2, 'percent' => 100], ['option' => 'Não', 'votes' => 0, 'percent' => 0]], $r['tally']);
        $this->assertSame(2, $r['voters']);
        $this->assertSame(5, $r['members'], 'a Connect não conta');
        $this->assertSame(['Bruno', 'Carla'], array_column($r['voted'], 'name'));
        $this->assertSame([['Sim'], ['Sim']], array_column($r['voted'], 'options'));
        $this->assertTrue($r['voted'][0]['changed']);
        $this->assertSame('5531988887777', $r['voted'][0]['phone']);
        $this->assertSame([['name' => 'Dora', 'phone' => '5531966665555', 'admin' => true], ['name' => 'Edu', 'phone' => null, 'admin' => false],
            ['name' => 'Fábio', 'phone' => '5531955554444', 'admin' => false]], $r['pending'], 'quem tirou o voto volta para os que não votaram');
        $this->assertNull($r['members_error']);

        // WhatsApp não respondeu: o placar e os votos aparecem, a lista de quem falta fica com o motivo
        $this->http->responses[] = ['status' => 500, 'body' => '{"message":"Connection Closed"}'];
        $r = $this->groups->pollResult((int) $poll['id']);
        $this->assertNull($r['pending']);
        $this->assertNull($r['members']);
        $this->assertStringContainsString('Connection Closed', (string) $r['members_error']);
        $this->assertCount(2, $r['voted']);

        try {
            $this->groups->pollResult(999);
            $this->fail('enquete inexistente');
        } catch (DomainError) {
            $this->addToAssertionCount(1);
        }
    }

    private function participants(array $list): void
    {
        $this->http->responses[] = ['status' => 200, 'body' => (string) json_encode(['participants' => $list])];
    }

    public function test_convite_manda_o_link_do_grupo_no_privado_e_registra(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $this->db->run('UPDATE talk_groups SET name = ?', ['Residencial Jardins']);
        $gid = $this->groups->list()[0]['id'];
        $cid = $this->db->insert('talk_contacts', ['name' => 'Marina Souza', 'phone' => '5531977001122', 'erp_person_id' => 42]);
        $ana = new StaffMember($this->ana);

        // a Connect é admin: o WhatsApp entrega o link
        $this->http->responses[] = ['status' => 200, 'body' => '{"inviteUrl":"https://chat.whatsapp.com/AbC123","inviteCode":"AbC123"}'];
        $info = $this->groups->inviteInfo($gid);
        $this->assertTrue($info['can_invite']);
        $this->assertStringContainsString('/group/inviteCode/', end($this->http->calls)['url']);

        $this->participants([['id' => '5531900001111@s.whatsapp.net', 'admin' => 'superadmin'], ['id' => '5531988887777@s.whatsapp.net']]);
        $this->http->responses[] = ['status' => 200, 'body' => '{"inviteUrl":"https://chat.whatsapp.com/AbC123"}'];
        $r = $this->groups->invite($ana, $gid, $cid, null);
        $sent = end($this->http->calls);
        $this->assertStringContainsString('/message/sendText/', $sent['url']);
        $this->assertSame('5531977001122', $sent['body']['number'], 'vai no privado da pessoa, não no grupo');
        $this->assertStringContainsString('Olá Marina!', $sent['body']['text']);
        $this->assertStringContainsString('*Residencial Jardins*', $sent['body']['text']);
        $this->assertStringEndsWith("\n\nhttps://chat.whatsapp.com/AbC123", $sent['body']['text']);
        $this->assertSame('Marina Souza', $r['name']);
        $this->assertSame('sent', $r['invites'][0]['status']);
        $this->assertSame('Ana Lima', $r['invites'][0]['by']);
        $this->assertSame(0, $this->rows('talk_conversations'), 'convite não abre atendimento');

        // logo de novo para o mesmo número: barra (clique duplo)
        try {
            $this->groups->invite($ana, $gid, null, '(31) 97700-1122');
            $this->fail('repetido');
        } catch (DomainError $e) {
            $this->assertStringContainsString('acabou de receber', $e->getMessage());
        }

        // número digitado de quem já está no grupo (sem o 9 no WhatsApp)
        $this->participants([['id' => '553188887777@s.whatsapp.net']]);
        try {
            $this->groups->invite($ana, $gid, null, '31 98888-7777');
            $this->fail('já é membro');
        } catch (DomainError $e) {
            $this->assertSame('Esse número já está no grupo.', $e->getMessage());
        }

        // número digitado, recado próprio; número inválido; número de teste
        $this->participants([]);
        $this->http->responses[] = ['status' => 200, 'body' => '{"inviteUrl":"https://chat.whatsapp.com/AbC123"}'];
        $r = $this->groups->invite($ana, $gid, null, '31 96666-0000', 'Oi! Segue o grupo do prédio.');
        $this->assertSame("Oi! Segue o grupo do prédio.\n\nhttps://chat.whatsapp.com/AbC123", end($this->http->calls)['body']['text']);
        $this->assertNull($r['name']);
        foreach (['123', '5500911112222'] as $bad) {
            try {
                $this->groups->invite($ana, $gid, null, $bad);
                $this->fail("número $bad");
            } catch (DomainError) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(2, $this->rows('talk_group_invites'));
    }

    public function test_sem_ser_admin_nao_convida_e_explica(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $this->groups->list()[0]['id'];
        $this->http->responses[] = ['status' => 400, 'body' => '{"status":400,"response":{"message":["not-authorized"]}}'];
        $info = $this->groups->inviteInfo($gid);
        $this->assertFalse($info['can_invite']);
        $this->assertStringContainsString('administrador', (string) $info['reason']);

        $this->participants([]);
        $this->http->responses[] = ['status' => 400, 'body' => '{"status":400,"response":{"message":["not-authorized"]}}'];
        try {
            $this->groups->invite(new StaffMember($this->ana), $gid, null, '31 96666-0000');
            $this->fail('sem admin');
        } catch (DomainError $e) {
            $this->assertStringContainsString('administrador', $e->getMessage());
        }
        $this->assertSame(0, $this->rows('talk_group_invites'), 'nada saiu');
    }

    public function test_dados_do_grupo_com_membros_admins_e_cadastro_do_erp(): void
    {
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'Vejam https://exemplo.test/ata.pdf'], 'Bruno');
        $this->hook(['id' => 'G2', 'participant' => '5531988887777@s.whatsapp.net'], ['imageMessage' => ['caption' => 'portão']], 'Bruno');
        $gid = $this->groups->list()[0]['id'];
        $this->db->insert('talk_contacts', ['name' => 'Carla Dias', 'phone' => '5531977776666', 'erp_person_id' => 7,
            'erp_snapshot' => json_encode(['condominio' => 'Residencial Jardins', 'unidade' => 'Apto 101'])]);

        $this->http->responses[] = ['status' => 200, 'body' => (string) json_encode(['id' => '120363001@g.us', 'subject' => 'Jardins - Moradores',
            'desc' => 'Grupo oficial do condomínio', 'size' => 4, 'creation' => 1765000000, 'announce' => false])];
        $this->participants([
            ['id' => '111@lid', 'phoneNumber' => '5531988887777@s.whatsapp.net'],
            ['id' => '5531977776666@s.whatsapp.net', 'admin' => 'admin'],
            ['id' => '5531900001111@s.whatsapp.net', 'admin' => 'superadmin'],
            ['id' => '222@lid'],
        ]);
        $d = $this->groups->details($gid);
        $this->assertNull($d['error']);
        $this->assertSame('Jardins - Moradores', $d['name'], 'o nome do WhatsApp atualiza o Talk');
        $this->assertSame('Grupo oficial do condomínio', $d['description']);
        $this->assertSame(4, $d['size']);
        $this->assertTrue($d['connect_admin']);
        $this->assertSame(['Você (Connect)', 'Carla Dias', 'Bruno', null], array_column($d['members'], 'name'), 'você, admins, nomes, sem nome');
        $this->assertSame('Residencial Jardins Apto 101', $d['members'][1]['erp']);
        $this->assertTrue($d['members'][1]['admin']);
        $this->assertSame(['media' => 1, 'links' => 1, 'docs' => 0], $d['media']);

        $m = $this->groups->media($gid);
        $this->assertSame('https://exemplo.test/ata.pdf', $m['links'][0]['url']);
        $this->assertSame('image', $m['media'][0]['type']);
        $this->assertSame(['Vejam https://exemplo.test/ata.pdf'], array_column($this->groups->search($gid, 'ATA'), 'body'));
        $this->assertSame([], $this->groups->search($gid, 'x'), 'busca com 1 letra não roda');

        // WhatsApp fora: o resto aparece com o motivo
        $this->http->responses[] = ['status' => 500, 'body' => '{}'];
        $this->http->responses[] = ['status' => 500, 'body' => '{"message":"Connection Closed"}'];
        $d = $this->groups->details($gid);
        $this->assertNull($d['members']);
        $this->assertStringContainsString('Connection Closed', (string) $d['error']);
        $this->assertSame('Jardins - Moradores', $d['name']);
    }

    public function test_cadastros_novos_do_erp_viram_sugestao_de_convite(): void
    {
        $erpHttp = new FakeHttpClient();
        $groups = $this->erpGroups($erpHttp);
        $this->hook(['id' => 'G1', 'participant' => '5531988887777@s.whatsapp.net'], ['conversation' => 'oi']);
        $gid = $groups->list()[0]['id'];

        $s = $groups->suggestions($gid);
        $this->assertFalse($s['available']);
        $this->assertStringContainsString('condomínio', (string) $s['reason'], 'sem condomínio escolhido não pergunta ao ERP');
        $this->assertSame([], $erpHttp->calls);

        $groups->setCondominium($gid, 12, 'Residencial Jardins');
        $this->db->insert('talk_group_invites', ['group_id' => $gid, 'phone' => '5531955554444', 'user_id' => $this->ana, 'status' => 'sent']);
        $erpHttp->responses[] = ['status' => 200, 'body' => (string) json_encode(['data' => [
            ['id' => 1, 'name' => 'Marina Costa', 'phone' => '31977001122', 'relationship' => 'tenant', 'unit' => 'B 204', 'registered_at' => '2026-12-10 10:00:00'],
            ['id' => 2, 'name' => 'Bruno Já Membro', 'phone' => '5531988887777', 'relationship' => 'owner', 'unit' => 'A 101', 'registered_at' => '2026-12-09 10:00:00'],
            ['id' => 3, 'name' => 'Fábio Convidado', 'phone' => '5531955554444', 'relationship' => 'owner', 'unit' => null, 'registered_at' => '2026-12-08 10:00:00'],
            ['id' => 4, 'name' => 'Teste', 'phone' => '5500911112222', 'relationship' => 'owner', 'unit' => null, 'registered_at' => '2026-12-08 10:00:00'],
        ]])];
        $this->participants([['id' => '111@lid', 'phoneNumber' => '553188887777@s.whatsapp.net']]);
        $s = $groups->suggestions($gid);
        $this->assertStringContainsString('/talk/condominiums/12/new-residents?days=30', $erpHttp->calls[0]['url']);
        $this->assertTrue($s['available']);
        $this->assertSame(['Marina Costa'], array_column($s['pending'], 'name'));
        $this->assertSame('5531977001122', $s['pending'][0]['phone']);
        $this->assertSame([['Bruno Já Membro', 'member'], ['Fábio Convidado', 'invited']], array_map(static fn ($d) => [$d['name'], $d['status']], $s['done']));
        $this->assertSame(0, $this->rows('talk_outbox'), 'sugerir não manda nada');

        // a equipe confirma: o convite sai com o nome do ERP
        $this->participants([]);
        $this->http->responses[] = ['status' => 200, 'body' => '{"inviteUrl":"https://chat.whatsapp.com/AbC123"}'];
        $r = $groups->invite(new StaffMember($this->ana), $gid, null, '5531977001122', null, 'Marina Costa');
        $this->assertSame('Marina Costa', $r['name']);
        $this->assertStringContainsString('Olá Marina!', end($this->http->calls)['body']['text']);

        // ERP sem o escopo: explica
        $erpHttp->responses[] = ['status' => 403, 'body' => '{"error":{"code":"insufficient_scope","message":"Este token não tem o escopo people.read."}}'];
        $s = $groups->suggestions($gid);
        $this->assertFalse($s['available']);
        $this->assertStringContainsString('people.read', (string) $s['reason']);
    }
}
