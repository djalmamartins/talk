<?php
declare(strict_types=1);

namespace ConnectTalk\Domain;

/**
 * Ligação (voz ou vídeo) que chegou no número de QR Code (1.22.0). A Evolution já recusou e mandou o aviso
 * (rejectCall + msgCall nas configurações da instância); o Talk só registra na conversa para a equipe ver.
 */
final class IncomingCall
{
    public function __construct(
        public readonly string $callId,
        public readonly string $fromPhone,
        public readonly bool $isVideo,
    ) {
    }
}
