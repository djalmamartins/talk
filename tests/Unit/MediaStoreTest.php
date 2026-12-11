<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Media\MediaStore;
use ConnectTalk\Service\DomainError;
use ConnectTalk\Tests\Fixtures\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class MediaStoreTest extends TestCase
{
    public function test_nome_limpo_e_caminho_fora_de_media_recusado(): void
    {
        $this->assertSame('boleto.pdf', MediaStore::cleanName("bo\0leto.pdf", 'pdf'));
        $this->assertSame('..boleto.pdf', MediaStore::cleanName('../boleto.pdf', 'pdf'), 'barras somem; não sobe de pasta');
        $this->assertStringStartsWith('arquivo-', MediaStore::cleanName('', 'jpg'));
        $store = new MediaStore(sys_get_temp_dir());
        foreach (['../../etc/passwd', 'media/2026/11/x.php', '/etc/passwd'] as $bad) {
            try {
                $store->absolute($bad);
                $this->fail("aceitou $bad");
            } catch (DomainError $e) {
                $this->assertSame(404, $e->getCode());
            }
        }
    }

    public function test_api_oficial_sobe_o_arquivo_e_envia_pelo_id(): void
    {
        $http = new FakeHttpClient();
        $http->responses = [
            ['status' => 200, 'body' => '{"id":"MEDIA9"}'],
            ['status' => 200, 'body' => '{"messages":[{"id":"wamid.X"}]}'],
        ];
        $gw = new CloudApiGateway(['phone_number_id' => '123', 'access_token' => 't'], $http);
        $tmp = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($tmp, '%PDF-1.4');
        $r = $gw->sendMedia('5531999998888', 'document', $tmp, 'application/pdf', 'boleto.pdf', 'Segue');
        unlink($tmp);
        $this->assertSame('wamid.X', $r->providerMessageId);
        $this->assertSame('https://graph.facebook.com/v21.0/123/media', $http->calls[0]['url']);
        $this->assertSame(['id' => 'MEDIA9', 'caption' => 'Segue', 'filename' => 'boleto.pdf'], $http->calls[1]['body']['document']);
    }

    public function test_api_oficial_baixa_pela_url_temporaria(): void
    {
        $http = new FakeHttpClient();
        $http->responses = [
            ['status' => 200, 'body' => '{"url":"https://lookaside.fbsbx.com/x","mime_type":"image/jpeg"}'],
            ['status' => 200, 'body' => "\xFF\xD8\xFFbytes"],
        ];
        $got = (new CloudApiGateway(['phone_number_id' => '123', 'access_token' => 't'], $http))->downloadMedia('MID1');
        $this->assertSame("\xFF\xD8\xFFbytes", $got['bytes']);
        $this->assertSame('https://graph.facebook.com/v21.0/MID1', $http->calls[0]['url']);
        $this->assertSame('Bearer t', $http->calls[1]['headers']['Authorization']);
    }

    public function test_audio_do_whatsapp_ganha_copia_m4a_para_o_iphone(): void
    {
        $dir = sys_get_temp_dir() . '/talk-m4a-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $ogg = $dir . '/a.ogg';
        $store = new MediaStore($dir);
        $this->assertNull($store->m4a($dir . '/x.mp3', 'audio/mpeg'), 'MP3 já toca no iPhone');
        try {
            (new MediaStore($dir, ''))->m4a($ogg, 'audio/ogg');
            $this->fail('sem ffmpeg devia recusar');
        } catch (DomainError $e) {
            $this->assertSame(415, $e->getCode());
        }
        exec('command -v ffmpeg', $o, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('ffmpeg não instalado');
        }
        exec('ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=440:duration=1 -c:a libopus ' . escapeshellarg($ogg), $o, $rc);
        $this->assertSame(0, $rc);
        $out = $store->m4a($ogg, 'audio/ogg');
        $this->assertSame($ogg . '.m4a', $out);
        $this->assertStringContainsString('ftyp', file_get_contents($out, false, null, 0, 16), 'é um MP4/M4A');
        $mtime = filemtime($out);
        $this->assertSame($out, $store->m4a($ogg, 'audio/ogg'), 'a segunda vez reaproveita a cópia');
        $this->assertSame($mtime, filemtime($out));
        file_put_contents($dir . '/ruim.ogg', 'não é áudio');
        try {
            $store->m4a($dir . '/ruim.ogg', 'audio/ogg');
            $this->fail('arquivo quebrado devia falhar');
        } catch (DomainError $e) {
            $this->assertSame(415, $e->getCode());
            $this->assertFileDoesNotExist($dir . '/ruim.ogg.m4a');
        }
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function test_gravacao_do_navegador_vira_ogg_opus_e_sem_ffmpeg_segue_o_original(): void
    {
        $this->assertSame(['abc', 'audio/webm'], (new MediaStore(sys_get_temp_dir(), ''))->voiceNote('abc', 'audio/webm'));
        exec('command -v ffmpeg', $o, $rc);
        if ($rc !== 0) {
            $this->markTestSkipped('ffmpeg não instalado');
        }
        $store = new MediaStore(sys_get_temp_dir());
        $this->assertSame(['lixo', 'audio/webm'], $store->voiceNote('lixo', 'audio/webm'), 'falha na conversão: manda o original');
        foreach (['webm' => 'libopus', 'mp4' => 'aac'] as $fmt => $codec) {
            $f = tempnam(sys_get_temp_dir(), 'rec') . '.' . $fmt;
            exec('ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=300:duration=1 -c:a ' . $codec . ' -f ' . $fmt . ' ' . escapeshellarg($f), $o, $rc);
            $this->assertSame(0, $rc);
            [$bytes, $mime] = $store->voiceNote((string) file_get_contents($f), 'audio/' . $fmt);
            unlink($f);
            $this->assertSame('audio/ogg', $mime, $fmt);
            $this->assertStringStartsWith('OggS', $bytes);
            $this->assertStringContainsString('OpusHead', substr($bytes, 0, 200));
        }
    }
}
