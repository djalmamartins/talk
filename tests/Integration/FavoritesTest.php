<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\Favorites;
use ConnectTalk\Service\InboxQuery;

/** Fixar conversa e mensagem favorita (1.20.0): de cada atendente, com as regras de acesso da conversa. */
final class FavoritesTest extends DbTestCase
{
    public function test_fixar_ate_tres_no_topo_e_so_para_quem_fixou(): void
    {
        $sup = new StaffMember(1, true);
        $ids = [];
        foreach (['5531900000001', '5531900000002', '5531900000003', '5531900000004'] as $phone) {
            $ids[] = $this->routed('segunda via do boleto', $phone);
        }
        $inbox = new InboxQuery($this->db, new AccessPolicy());
        $fav = new Favorites($this->db, new AccessPolicy(), $inbox);
        $this->db->run("UPDATE talk_conversations SET status = 'open'");
        $fav->pin($sup, $ids[0], true);
        $this->assertSame($ids[0], (int) $inbox->list($sup, 'open')[0]['id'], 'a mais velha, fixada, fica no topo');
        $this->assertSame(1, (int) $inbox->list($sup, 'open')[0]['pinned']);
        $outro = new StaffMember(2, true);
        $this->assertSame(0, (int) $inbox->list($outro, 'open')[array_search($ids[0], array_map('intval', array_column($inbox->list($outro, 'open'), 'id')), true)]['pinned'], 'fixar é de cada um');
        $fav->pin($sup, $ids[1], true);
        $fav->pin($sup, $ids[2], true);
        try {
            $fav->pin($sup, $ids[3], true);
            $this->fail('quarta fixada');
        } catch (DomainError $e) {
            $this->assertStringContainsString('até 3', $e->getMessage());
        }
        $fav->pin($sup, $ids[0], false);
        $this->assertTrue($fav->pin($sup, $ids[3], true)['pinned']);
        $this->expectException(DomainError::class);
        $fav->pin($this->agent(20, 'Manutenção'), $ids[0], true); // não vê a conversa
    }

    public function test_estrela_na_mensagem(): void
    {
        $id = $this->routed('preciso da segunda via do boleto');
        $inbox = new InboxQuery($this->db, new AccessPolicy());
        $fav = new Favorites($this->db, new AccessPolicy(), $inbox);
        $ana = $this->agent(10, 'Financeiro');
        $mid = (int) $inbox->messages($ana, $id)[0]['id'];
        $fav->star($ana, $mid, true);
        $this->assertTrue($inbox->messages($ana, $id)[0]['starred']);
        $this->assertFalse($inbox->messages(new StaffMember(1, true), $id)[0]['starred'], 'estrela é de quem marcou');
        $this->assertSame([$mid], array_column($fav->starred($ana, $id), 'id'));
        $fav->star($ana, $mid, false);
        $this->assertSame([], $fav->starred($ana, $id));
        $this->expectException(DomainError::class);
        $fav->star($this->agent(20, 'Manutenção'), $mid, true);
    }
}
