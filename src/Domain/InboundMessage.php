<?php
declare(strict_types=1);

namespace ConnectTalk\Domain;

/** Mensagem recebida, já normalizada (independe do provedor). */
final class InboundMessage
{
    public function __construct(
        public readonly string $providerMessageId,
        public readonly string $fromPhone,
        public readonly string $type,          // text, image, audio, document, video, location, other
        public readonly ?string $body,
        public readonly ?string $contactName = null,
        public readonly ?string $mediaRef = null, // id/URL da mídia no provedor (download pelo worker)
        public readonly ?string $mediaMime = null,
        /** o que o provedor precisa para baixar a mídia depois (Evolution: a mensagem inteira, com a chave de decifrar) */
        public readonly ?array $mediaSource = null,
        /** id (no WhatsApp) da mensagem que o cliente respondeu citando (1.13.0) */
        public readonly ?string $quotedId = null,
    ) {
    }
}
