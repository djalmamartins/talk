<?php
declare(strict_types=1);

namespace ConnectTalk\Erp;

/** O ERP respondeu com erro (status HTTP e a mensagem que ele mandou, para o atendente saber o motivo). */
final class ErpError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $erpMessage, string $message)
    {
        parent::__construct($message);
    }
}
