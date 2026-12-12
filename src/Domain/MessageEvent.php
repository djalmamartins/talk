<?php
declare(strict_types=1);

namespace ConnectTalk\Domain;

/**
 * Algo que aconteceu com uma mensagem que já existe (1.13.0): reação (value = emoji; vazio = tirou a reação),
 * apagada para todos (revoke) ou editada (value = texto novo). groupJid preenchido quando é de grupo.
 */
final class MessageEvent
{
    public function __construct(
        public readonly string $kind,            // reaction | revoke | edit
        public readonly string $targetId,        // id (no WhatsApp) da mensagem alvo
        public readonly ?string $groupJid = null,
        public readonly ?string $senderJid = null,
        public readonly bool $fromMe = false,
        public readonly ?string $value = null,
    ) {
    }
}
