<?php
declare(strict_types=1);

namespace ConnectTalk\Gateway;

use ConnectTalk\Domain\SendResult;

/** O que um número precisa para a tela Grupos: responder no grupo, criar enquete e saber o nome do grupo. Só QR Code. */
interface GroupMessenger
{
    /**
     * @param ?array{id:string, text:?string, participant:?string} $quoted mensagem respondida (aparece citada no WhatsApp)
     * @param list<string> $mentioned telefones marcados com @ (1.21.0); o texto leva "@telefone" e o WhatsApp mostra o nome
     */
    public function sendGroupText(string $groupJid, string $text, ?array $quoted = null, array $mentioned = []): SendResult;

    /** @param list<string> $options 2 a 12 opções */
    public function sendGroupPoll(string $groupJid, string $question, array $options, bool $multiple): SendResult;

    /** Nome (assunto) do grupo, ou null se o WhatsApp não disser. */
    public function groupSubject(string $groupJid): ?string;

    /**
     * Membros do grupo (para saber quem ainda não votou na enquete). O WhatsApp novo identifica pelo LID; quando a
     * Evolution sabe, vem o telefone ao lado.
     * @return list<array{jid:string, phone:?string, lid:?string, name:?string, admin:bool}>
     */
    public function groupParticipants(string $groupJid): array;

    /**
     * Link de convite do grupo (https://chat.whatsapp.com/…). O WhatsApp só entrega para administrador do grupo:
     * sem ser admin, lança GatewayException.
     */
    public function groupInviteLink(string $groupJid): string;

    /**
     * Dados do grupo como o WhatsApp mostra: assunto, descrição, quantos membros, quando foi criado e se só admins
     * escrevem. null quando o WhatsApp não responde.
     * @return ?array{subject:?string, description:?string, size:int, created_at:?int, announce:bool}
     */
    public function groupInfo(string $groupJid): ?array;
}
