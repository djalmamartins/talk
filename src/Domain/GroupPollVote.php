<?php
declare(strict_types=1);

namespace ConnectTalk\Domain;

/**
 * Voto numa enquete de grupo (1.12.0). A Evolution 2.3.7+ decifra o voto quando guarda as mensagens no banco dela
 * (DATABASE_SAVE_DATA_NEW_MESSAGE) e manda as opções já pelo nome. Lista vazia = a pessoa tirou o voto.
 */
final class GroupPollVote
{
    /** @param list<string> $options */
    public function __construct(
        public readonly string $groupJid,
        public readonly string $providerMessageId,
        public readonly string $pollProviderId,
        public readonly string $voterJid,
        public readonly ?string $voterName,
        public readonly array $options,
        public readonly bool $fromMe = false,
    ) {
    }
}
