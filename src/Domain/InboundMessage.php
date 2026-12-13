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

    /**
     * Texto guardado de uma localização (1.20.1): "lat,lng" na primeira linha (a tela monta o link do mapa) e, se vier,
     * o nome e o endereço do lugar na segunda.
     */
    public static function locationBody(mixed $lat, mixed $lng, ?string $name = null, ?string $address = null): string
    {
        $place = trim(implode(' — ', array_filter([trim((string) $name), trim((string) $address)], static fn ($x) => $x !== '')));
        return sprintf('%s,%s', is_numeric($lat) ? (float) $lat : '', is_numeric($lng) ? (float) $lng : '') . ($place !== '' ? "\n" . mb_substr($place, 0, 300) : '');
    }
}
