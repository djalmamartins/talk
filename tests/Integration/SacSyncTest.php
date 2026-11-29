<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Contracts\Helpdesk;
use ConnectTalk\Contracts\SacConversation;
use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Erp\HttpSacConversation;
use ConnectTalk\Service\SacSync;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;

/** Conversa do chamado nos dois sentidos com o SAC (ADR 0007): resposta do SAC no WhatsApp e cliente no chamado. */
final class SacSyncTest extends DbTestCase
{
    protected bool $autoTicket = false;
    private object $sac;
    private SacSync $sync;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = $this->makeService(null, new class implements Helpdesk {
            public function open(array $c, array $ct, ?string $s): ?array { return ['id' => 77, 'protocol' => 'SAC202611290001', 'url' => 'https://erp.test/suporte/chamado/SAC202611290001?c=x']; }
            public function transfer(int $t, string $s, int $u, ?string $n): void {}
            public function close(int $t, int $u, ?string $r): void {}
            public function status(int $t): ?array { return ['status' => 'waiting_customer', 'label' => 'Aguardando você', 'last_reply_at' => null, 'url' => null]; }
        });
        $this->sac = new class implements SacConversation {
            /** @var list<list<array>> páginas que o ERP devolve, uma por chamada */
            public array $pages = [];
            public array $posted = [];
            public bool $down = false;
            public function replies(int $after): ?array
            {
                if ($this->down) { throw new \RuntimeException('ERP 503'); }
                $items = array_values(array_filter(array_shift($this->pages) ?? [], fn ($i) => $i['id'] > $after));
                return ['items' => $items, 'next_after' => $items ? end($items)['id'] : $after, 'has_more' => false];
            }
            public function post(int $ticketId, string $ref, string $text, string $from = 'customer', ?string $author = null): bool
            {
                if ($this->down) { throw new \RuntimeException('ERP 503'); }
                $this->posted[] = compact('ticketId', 'ref', 'text', 'from', 'author');
                return true;
            }
        };
        $this->sync = new SacSync($this->db, $this->sac, $this->svc, static fn () => null);
    }

    private function withTicket(): int
    {
        $id = $this->routed('meu portão quebrou');
        $this->svc->openTicketNow($id, $this->agent(10, 'Manutenção'), 'Portão quebrado', 'O portão da garagem não abre.');
        // o Talk já estava ligado: o cursor existe
        $this->db->run("INSERT INTO talk_settings (name, value) VALUES ('sac_feed_after', '0')");
        return $id;
    }

    private function reply(int $id, string $body, int $files = 0, int $ticket = 77): array
    {
        return ['id' => $id, 'ticket_id' => $ticket, 'author' => 'Carla', 'body' => $body, 'attachments' => $files];
    }

    public function test_resposta_do_sac_vai_ao_cliente_uma_vez_so(): void
    {
        $conv = $this->withTicket();
        $this->sac->pages = [[$this->reply(501, 'O técnico vai amanhã às 9h.')], [$this->reply(501, 'O técnico vai amanhã às 9h.')]];
        $this->assertSame(1, $this->sync->pullReplies());
        $this->assertSame(0, $this->sync->pullReplies()); // repetido pelo ERP: não manda de novo
        $out = $this->db->all("SELECT m.body, m.type FROM talk_messages m JOIN talk_outbox o ON o.message_id = m.id WHERE m.conversation_id = ? AND m.sac_message_id IS NOT NULL", [$conv]);
        $this->assertCount(1, $out);
        $this->assertSame('sac_reply', $out[0]['type']);
        $this->assertStringContainsString('*Carla · SAC SAC202611290001:*', $out[0]['body']);
        $this->assertStringContainsString('O técnico vai amanhã às 9h.', $out[0]['body']);
        $this->assertSame('501', $this->db->one("SELECT value FROM talk_settings WHERE name = 'sac_feed_after'")['value']);
    }

    public function test_anexo_manda_o_link_do_chamado(): void
    {
        $this->withTicket();
        $this->sac->pages = [[$this->reply(502, 'Segue o orçamento.', 2)]];
        $this->sync->pullReplies();
        $body = $this->db->one('SELECT body FROM talk_messages WHERE sac_message_id = 502')['body'];
        $this->assertStringContainsString('📎 2 anexos no chamado: https://erp.test/suporte/chamado/', $body);
    }

    public function test_primeira_volta_so_marca_o_cursor(): void
    {
        $id = $this->routed('meu portão quebrou');
        $this->svc->openTicketNow($id, $this->agent(10, 'Manutenção'), 'Portão quebrado', 'O portão da garagem não abre.');
        $this->sac->pages = [[$this->reply(400, 'Resposta antiga, de antes de ligar o Talk.')]];
        $this->assertSame(0, $this->sync->pullReplies());
        $this->assertSame('400', $this->db->one("SELECT value FROM talk_settings WHERE name = 'sac_feed_after'")['value']);
        $this->assertNull($this->db->one('SELECT id FROM talk_messages WHERE sac_message_id IS NOT NULL'));
    }

    public function test_cliente_responde_e_vai_ao_chamado_so_o_que_veio_depois(): void
    {
        $conv = $this->withTicket();
        $this->inbound('Amanhã às 9h está ótimo, obrigado');
        $this->assertSame(1, $this->sync->forwardInbound());
        $this->assertCount(1, $this->sac->posted); // "meu portão quebrou" já foi no texto do chamado
        $this->assertSame(77, $this->sac->posted[0]['ticketId']);
        $this->assertSame('Amanhã às 9h está ótimo, obrigado', $this->sac->posted[0]['text']);
        $this->assertMatchesRegularExpression('/^tlk-msg-\d+$/', $this->sac->posted[0]['ref']);
        $this->assertSame(0, $this->sync->forwardInbound()); // não manda de novo
        $this->assertNotNull($conv);
    }

    public function test_resposta_do_atendente_vai_ao_chamado_como_nota_sem_a_assinatura(): void
    {
        $conv = $this->withTicket();
        $ana = $this->agent(10, 'Manutenção');
        $this->db->run("INSERT INTO talk_users (id, name, email, password_hash) VALUES (10, 'Ana Souza (Manutenção)', 'ana@connect.test', 'x')");
        $this->svc->accept($conv, $ana);
        $this->svc->reply($conv, $ana, 'O técnico vai amanhã às 9h.', 'Ana');
        $this->inbound('Obrigado!');
        $this->assertSame(2, $this->sync->forwardInbound());
        $this->assertSame([
            ['text' => 'O técnico vai amanhã às 9h.', 'from' => 'staff', 'author' => 'Ana Souza'],
            ['text' => 'Obrigado!', 'from' => 'customer', 'author' => null],
        ], array_map(fn ($p) => ['text' => $p['text'], 'from' => $p['from'], 'author' => $p['author']], $this->sac->posted));
    }

    public function test_erp_fora_do_ar_tenta_de_novo_depois(): void
    {
        $this->withTicket();
        $this->inbound('alguma novidade?');
        $this->sac->down = true;
        $this->assertSame(0, $this->sync->run());
        $this->sac->down = false;
        $this->assertSame(1, $this->sync->forwardInbound());
    }

    public function test_conversa_encerrada_o_cliente_responde_e_continua_no_mesmo_chamado(): void
    {
        $conv = $this->withTicket();
        $ana = $this->agent(10, 'Manutenção');
        $this->svc->accept($conv, $ana);
        $this->svc->close($conv, $ana, null, false); // chamado aberto pelo botão continua no SAC
        $this->sac->pages = [[$this->reply(503, 'O técnico pode ir amanhã?')]];
        $this->assertSame(1, $this->sync->pullReplies());
        $this->assertSame('closed', $this->conv($conv)['status']);

        $novo = (int) $this->inbound('Pode sim');
        $this->assertNotSame($conv, $novo);
        $this->assertSame(77, (int) $this->conv($novo)['helpdesk_ticket_id']);
        $this->assertSame('SAC202611290001', $this->conv($novo)['helpdesk_protocol']);
        $this->sync->forwardInbound();
        $this->assertSame(['Pode sim'], array_column($this->sac->posted, 'text'));
    }

    public function test_conversa_nova_sem_resposta_recente_do_sac_nao_herda_o_chamado(): void
    {
        $conv = $this->withTicket();
        $ana = $this->agent(10, 'Manutenção');
        $this->svc->accept($conv, $ana);
        $this->svc->close($conv, $ana, null, false);
        $novo = (int) $this->inbound('outro assunto: quero reservar o salão');
        $this->assertNull($this->conv($novo)['helpdesk_ticket_id']);
    }

    public function test_arquivo_do_cliente_vira_indicacao_no_chamado(): void
    {
        $this->assertSame('[imagem pelo WhatsApp (está no Connect Talk)]', SacSync::inboundText(['type' => 'image', 'body' => '']));
        $this->assertSame("[documento pelo WhatsApp: conta.pdf (está no Connect Talk)]", SacSync::inboundText(['type' => 'document', 'body' => 'conta.pdf', 'media_name' => 'conta.pdf']));
        $this->assertSame("[imagem pelo WhatsApp (está no Connect Talk)]\nfoto do vazamento", SacSync::inboundText(['type' => 'image', 'body' => 'foto do vazamento']));
    }

    public function test_situacao_do_chamado_no_painel(): void
    {
        $conv = $this->withTicket();
        $s = $this->svc->sacStatus($conv, $this->agent(10, 'Manutenção'));
        $this->assertSame('Aguardando você', $s['label']);
    }

    public function test_cliente_da_api_le_o_feed_e_posta_a_mensagem(): void
    {
        $http = new FakeHttpClient();
        $http->responses = [
            ['status' => 200, 'body' => json_encode(['data' => [['id' => 9, 'ticket' => ['id' => 77], 'author' => 'Carla', 'body' => 'Oi', 'attachments' => 0]],
                'meta' => ['after' => 3, 'next_after' => 9, 'has_more' => false]])],
            ['status' => 201, 'body' => json_encode(['data' => ['message_id' => 10, 'status' => 'open', 'duplicate' => false]])],
            ['status' => 404, 'body' => ''],
        ];
        $api = new HttpSacConversation(new ErpApi($http, 'https://erp.test/api/v1/', 'ctk_x'));
        $r = $api->replies(3);
        $this->assertSame(9, $r['next_after']);
        $this->assertSame(77, $r['items'][0]['ticket_id']);
        $this->assertSame('https://erp.test/api/v1/talk/tickets?after=3', $http->calls[0]['url']);
        $this->assertTrue($api->post(77, 'tlk-msg-5', 'Pode sim'));
        $this->assertSame(['message' => 'Pode sim', 'talk_message_id' => 'tlk-msg-5'], $http->calls[1]['body']);
        $this->assertFalse($api->post(78, 'tlk-msg-6', 'Já avisei', 'staff', 'Ana'));
        $this->assertSame(['message' => 'Já avisei', 'talk_message_id' => 'tlk-msg-6', 'from' => 'staff', 'author' => 'Ana'], $http->calls[2]['body']);
    }
}
