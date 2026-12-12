<?php
declare(strict_types=1);

namespace ConnectTalk\Domain;

/**
 * Mensagem de um grupo do WhatsApp (QR Code). Nunca vira atendimento, chamado nem entra na fila (1.12.0):
 * vai só para a tela Grupos, onde a equipe acompanha e responde.
 */
final class GroupMessage
{
    /**
     * @param list<string> $mentioned jids marcados na mensagem (@5531…@s.whatsapp.net ou @…@lid)
     */
    public function __construct(
        public readonly string $groupJid,
        public readonly string $providerMessageId,
        public readonly bool $fromMe,
        public readonly ?string $senderJid,
        public readonly ?string $senderName,
        public readonly string $type,           // text, image, audio, video, document, contact, location, poll, other
        public readonly ?string $body,
        public readonly array $mentioned = [],
        public readonly ?string $quotedId = null,         // id da mensagem respondida
        public readonly ?string $quotedParticipant = null, // quem escreveu a mensagem respondida
        public readonly ?string $mediaMime = null,         // foto, áudio, vídeo ou arquivo (1.13.0: o Talk baixa)
        /** o que a Evolution precisa para baixar a mídia (a mensagem inteira, com a chave de decifrar) */
        public readonly ?array $mediaSource = null,
    ) {
    }
}
