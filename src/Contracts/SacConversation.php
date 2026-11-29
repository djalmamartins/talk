<?php
declare(strict_types=1);

namespace ConnectTalk\Contracts;

/**
 * A conversa do chamado nos dois sentidos com o SAC do ERP (ADR 0634 do ERP; docs/api-erp.md §5).
 * - replies(): o que a equipe respondeu no SAC nos chamados que o Talk abriu, para mandar ao cliente no WhatsApp.
 * - post(): a mensagem que o cliente mandou no WhatsApp entra no chamado (o ERP não duplica o mesmo $ref).
 */
interface SacConversation
{
    /**
     * @return array{items:list<array{id:int, ticket_id:int, author:string, body:string, attachments:int}>, next_after:int, has_more:bool}|null
     *         null = SAC não ligado
     */
    public function replies(int $after): ?array;

    /** @return bool false quando o ERP diz que o chamado não existe mais para o Talk (404) */
    public function post(int $ticketId, string $ref, string $text): bool;
}
