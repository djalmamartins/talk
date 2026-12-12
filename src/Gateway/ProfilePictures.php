<?php
declare(strict_types=1);

namespace ConnectTalk\Gateway;

/** Foto do perfil no WhatsApp (pessoa ou grupo). Só QR Code: a API oficial da Meta não entrega a foto de ninguém. */
interface ProfilePictures
{
    /**
     * Endereço temporário da foto (o WhatsApp troca o link de tempos em tempos), ou null quando a pessoa não tem foto
     * ou esconde a foto de quem não está nos contatos dela.
     * @param string $jidOrPhone telefone só com dígitos (5531…) ou o jid do grupo (…@g.us)
     */
    public function profilePictureUrl(string $jidOrPhone): ?string;
}
