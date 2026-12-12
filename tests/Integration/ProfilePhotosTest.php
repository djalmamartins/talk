<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Integration;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Service\AccessPolicy;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Service\InboxQuery;
use ConnectTalk\Service\ProfilePhotos;

/** Foto do perfil do WhatsApp de contatos e grupos (1.13.0): busca na Evolution, cópia local e reaproveitamento. */
final class ProfilePhotosTest extends DbTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . 'foto-1';
    private const JPEG2 = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . 'foto-2';

    private ProfilePhotos $photos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->photos = new ProfilePhotos($this->db, $this->gateways(), $this->http, $this->mediaRoot);
    }

    private function withPhoto(string $bytes): void
    {
        $this->http->responses[] = ['status' => 200, 'body' => json_encode(['wuid' => 'x', 'profilePictureUrl' => 'https://pps.whatsapp.net/v/t61/abc.jpg?oe=1'])];
        $this->http->responses[] = ['status' => 200, 'body' => $bytes];
    }

    private function contact(): array
    {
        return $this->db->one('SELECT * FROM talk_contacts WHERE phone = ?', ['5531999998888']);
    }

    public function testBaixaAFotoDoContatoEGuardaACopia(): void
    {
        $this->routed('quero a segunda via do boleto');
        $this->withPhoto(self::JPEG);
        $this->assertSame(1, $this->photos->run());

        $this->assertStringEndsWith('/chat/fetchProfilePictureUrl/connect', $this->http->calls[0]['url']);
        $this->assertSame(['number' => '5531999998888@s.whatsapp.net'], $this->http->calls[0]['body']); // JID inteiro: a Evolution não mexe no 9º dígito
        $this->assertSame('GET', $this->http->calls[1]['method']);
        $c = $this->contact();
        $this->assertSame('media/fotos/c' . $c['id'] . '.jpg', $c['photo_path']);
        $this->assertNotNull($c['photo_at']);
        [$abs, $mime] = $this->photos->file('contato', (int) $c['id']);
        $this->assertSame('image/jpeg', $mime);
        $this->assertSame(self::JPEG, file_get_contents($abs));

        // a lista de conversas e a fila levam a data da foto (a tela monta o endereço)
        $rows = (new InboxQuery($this->db, new AccessPolicy()))->list(new StaffMember(1, true, []), 'pending');
        $this->assertSame($c['photo_at'], $rows[0]['contact_photo_at']);
        $this->assertSame((int) $c['id'], (int) $rows[0]['contact_id']);

        // já conferido: não pergunta de novo antes do prazo
        $this->assertSame(0, $this->photos->run());
    }

    public function testMesmaFotoNaoMudaADataEFotoNovaMuda(): void
    {
        $this->inbound('oi');
        $this->withPhoto(self::JPEG);
        $this->photos->run();
        $this->db->run("UPDATE talk_contacts SET photo_at = '2026-01-01 10:00:00', photo_checked_at = NOW() - INTERVAL 2 DAY");
        $this->withPhoto(self::JPEG);
        $this->photos->run();
        $this->assertSame('2026-01-01 10:00:00', $this->contact()['photo_at']);

        $this->db->run('UPDATE talk_contacts SET photo_checked_at = NOW() - INTERVAL 2 DAY');
        $this->withPhoto(self::JPEG2);
        $this->photos->run();
        $this->assertNotSame('2026-01-01 10:00:00', $this->contact()['photo_at']);
        [$abs] = $this->photos->file('contato', (int) $this->contact()['id']);
        $this->assertSame(self::JPEG2, file_get_contents($abs));
    }

    public function testSemFotoOuFotoEscondidaFicaALetra(): void
    {
        $this->inbound('oi');
        $this->withPhoto(self::JPEG);
        $this->photos->run();
        $id = (int) $this->contact()['id'];
        [$abs] = $this->photos->file('contato', $id);

        // a pessoa tirou a foto (ou escondeu): apaga a cópia
        $this->db->run('UPDATE talk_contacts SET photo_checked_at = NOW() - INTERVAL 2 DAY');
        $this->http->responses[] = ['status' => 200, 'body' => json_encode(['wuid' => 'x', 'profilePictureUrl' => null])];
        $this->http->responses[] = ['status' => 200, 'body' => json_encode(['wuid' => 'x', 'profilePictureUrl' => null])];
        $before = count($this->http->calls);
        $this->photos->run();
        $this->assertSame('553199998888@s.whatsapp.net', $this->http->calls[$before + 1]['body']['number']); // tentou também sem o 9
        $this->assertNull($this->contact()['photo_path']);
        $this->assertNull($this->contact()['photo_at']);
        $this->assertFileDoesNotExist($abs);
        $this->expectException(DomainError::class);
        $this->photos->file('contato', $id);
    }

    public function testArquivoQueNaoEImagemERecusado(): void
    {
        $this->inbound('oi');
        $this->withPhoto('<html>não é foto</html>');
        $this->photos->run();
        $this->assertNull($this->contact()['photo_path']);
    }

    public function testFalhaDaEvolutionMantemAFotoETentaDeNovoEmUmaHora(): void
    {
        $this->inbound('oi');
        $this->withPhoto(self::JPEG);
        $this->photos->run();
        $this->db->run('UPDATE talk_contacts SET photo_checked_at = NOW() - INTERVAL 2 DAY');
        $this->http->responses[] = ['status' => 500, 'body' => '{}'];
        $this->photos->run();
        $c = $this->contact();
        $this->assertNotNull($c['photo_path'], 'falha passageira não apaga a foto');
        $age = (int) $this->db->one('SELECT TIMESTAMPDIFF(MINUTE, photo_checked_at, NOW()) m FROM talk_contacts WHERE id = ?', [$c['id']])['m'];
        $this->assertGreaterThanOrEqual(22 * 60, $age); // volta a ser conferido em ~1 h (prazo de 24 h)
        $this->assertLessThan(24 * 60, $age);
    }

    public function testFotoDoGrupo(): void
    {
        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363000000000001@g.us', 'name' => 'Condomínio Aurora']);
        $this->withPhoto(self::JPEG);
        $this->assertSame(1, $this->photos->run());
        $this->assertSame(['number' => '120363000000000001@g.us'], $this->http->calls[0]['body']);
        [$abs, $mime] = $this->photos->file('grupo', $gid);
        $this->assertSame('image/jpeg', $mime);
        $this->assertStringEndsWith('/media/fotos/g' . $gid . '.jpg', $abs);
    }

    public function testFotoDeQuemEscreveNoGrupo(): void
    {
        $gid = $this->db->insert('talk_groups', ['channel_id' => $this->channelId, 'jid' => '120363000000000001@g.us', 'name' => 'Condomínio Aurora',
            'photo_checked_at' => date('Y-m-d H:i:s')]);
        $this->db->insert('talk_group_messages', ['group_id' => $gid, 'direction' => 'in', 'provider_message_id' => 'GM1',
            'sender_jid' => '5531988887777@s.whatsapp.net', 'sender_name' => 'Jordane', 'type' => 'text', 'body' => 'oi', 'status' => 'received']);
        $this->withPhoto(self::JPEG);
        $this->assertSame(1, $this->photos->run());
        $this->assertSame(['number' => '5531988887777@s.whatsapp.net'], $this->http->calls[0]['body']); // o JID como veio, sem mexer
        $mp = $this->db->one('SELECT * FROM talk_member_photos WHERE jid = ?', ['5531988887777@s.whatsapp.net']);
        $this->assertSame('media/fotos/m' . $mp['id'] . '.jpg', $mp['photo_path']);
        [$abs] = $this->photos->file('membro', (int) $mp['id']);
        $this->assertSame(self::JPEG, file_get_contents($abs));
        // membro de grupo não vira contato (grupo não abre atendimento)
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM talk_contacts')['n']);
    }

    public function testCaminhoAdulteradoNaoServeArquivo(): void
    {
        $this->inbound('oi');
        $id = (int) $this->contact()['id'];
        $this->db->run("UPDATE talk_contacts SET photo_path = '../../etc/passwd' WHERE id = ?", [$id]);
        $this->expectException(DomainError::class);
        $this->photos->file('contato', $id);
    }

    public function testJidsDoContato(): void
    {
        $this->assertSame(['5531999998888@s.whatsapp.net', '553199998888@s.whatsapp.net'], ProfilePhotos::jids('5531999998888'));
        $this->assertSame(['553188887777@s.whatsapp.net', '5531988887777@s.whatsapp.net'], ProfilePhotos::jids('553188887777'));
        $this->assertSame(['12345@lid'], ProfilePhotos::jids('12345@lid'));
        $this->assertSame(['14155550100@s.whatsapp.net'], ProfilePhotos::jids('14155550100'));
    }
}
