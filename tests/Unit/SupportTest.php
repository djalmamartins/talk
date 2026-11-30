<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Support\Crypto;
use ConnectTalk\Support\Phone;
use ConnectTalk\Support\Signature;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    public function test_normaliza_telefone(): void
    {
        $this->assertSame('5531999998888', Phone::normalize('(31) 99999-8888'));
        $this->assertSame('5531999998888', Phone::normalize('5531999998888@s.whatsapp.net'));
        $this->assertSame('5531999998888', Phone::normalize('+55 31 99999-8888'));
    }

    public function test_variacoes_com_e_sem_nono_digito(): void
    {
        $c = Phone::candidates('5531999998888');
        $this->assertContains('31999998888', $c);
        $this->assertContains('3199998888', $c);
        $this->assertContains('553199998888', $c);
        $this->assertContains('31999998888', Phone::candidates('553199998888'));
    }

    public function test_crypto_ida_e_volta(): void
    {
        $k = new Crypto(random_bytes(32));
        $enc = $k->encrypt(['token' => 'abc']);
        $this->assertStringNotContainsString('abc', $enc);
        $this->assertSame(['token' => 'abc'], $k->decrypt($enc));
        $this->expectException(\RuntimeException::class);
        (new Crypto(random_bytes(32)))->decrypt($enc);
    }

    public function test_assinatura_curta_do_atendente(): void
    {
        $this->assertSame('Maria', Signature::of('Maria (Financeiro)'));
        $this->assertSame('João Souza', Signature::of('João Souza'));
        $this->assertSame('', Signature::of(null));
    }

    public function test_planilha_nao_vira_formula(): void
    {
        $this->assertSame("'=HYPERLINK(\"x\")", \ConnectTalk\Service\ReportService::csvCell('=HYPERLINK("x")'));
        $this->assertSame("' @SOMA", \ConnectTalk\Service\ReportService::csvCell(' @SOMA'));
        $this->assertSame("'-1", \ConnectTalk\Service\ReportService::csvCell('-1'));
        $this->assertSame('Maria Silva', \ConnectTalk\Service\ReportService::csvCell('Maria Silva'));
        $this->assertSame('4,5', \ConnectTalk\Service\ReportService::csvCell('4,5'));
    }
}
