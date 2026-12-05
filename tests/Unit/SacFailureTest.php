<?php
declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Erp\ErpError;
use ConnectTalk\Service\ConversationService;
use PHPUnit\Framework\TestCase;

/** Abrir chamado falhou: o atendente vê o motivo, não só "o SAC não respondeu". */
final class SacFailureTest extends TestCase
{
    public function test_motivo_do_erp_aparece_para_o_atendente(): void
    {
        $this->assertSame('O SAC recusou o chamado: O morador não pertence a esta unidade. (ERP 422).',
            ConversationService::sacFailure(new ErpError(422, 'O morador não pertence a esta unidade.', 'x')));
        $this->assertStringContainsString('ERP_API_TOKEN', ConversationService::sacFailure(new ErpError(403, '', 'x')));
        $this->assertStringContainsString('(ERP 500)', ConversationService::sacFailure(new ErpError(500, 'Não foi possível', 'x')));
        $this->assertStringContainsString('Connection refused', ConversationService::sacFailure(new \RuntimeException('HTTP falhou: Failed to connect: Connection refused')));
        $this->assertSame('O SAC do ERP não respondeu. Tente de novo em instantes.', ConversationService::sacFailure(new \RuntimeException('ERP 503')));
    }
}
