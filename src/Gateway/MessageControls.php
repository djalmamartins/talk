<?php
declare(strict_types=1);

namespace ConnectTalk\Gateway;

use ConnectTalk\Domain\SendResult;

/**
 * Menu da mensagem (1.13.0): reagir, responder citando, apagar para todos e editar. Só QR Code (Evolution) e o
 * laboratório; a API oficial da Meta fica de fora por enquanto. $remoteJid: 5531…@s.whatsapp.net ou …@g.us.
 */
interface MessageControls
{
    /** $emoji vazio tira a reação. $participant: quem escreveu a mensagem, em grupo. */
    public function react(string $remoteJid, string $messageId, bool $fromMe, ?string $participant, string $emoji): void;

    /** Apaga para todos uma mensagem nossa. */
    public function revoke(string $remoteJid, string $messageId): void;

    /** Edita o texto de uma mensagem nossa (o WhatsApp deixa até 15 minutos depois). */
    public function edit(string $remoteJid, string $messageId, string $text): void;

    /**
     * Texto respondendo (citando) uma mensagem.
     * @param array{id:string, fromMe:bool, participant:?string, text:?string} $quoted
     */
    public function sendQuoted(string $remoteJid, string $text, array $quoted): SendResult;

    /** Cartão de contato (nome e telefone), como o "Contato" do clipe do WhatsApp. */
    public function sendContact(string $remoteJid, string $name, string $phone): SendResult;
}
