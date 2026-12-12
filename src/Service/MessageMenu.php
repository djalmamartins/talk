<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Domain\MessageEvent;
use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Gateway\GatewayFactory;
use ConnectTalk\Gateway\MessageControls;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Support\Db;

/**
 * Menu da mensagem no atendimento, como o do WhatsApp (1.13.0): reagir, apagar para todos, editar e encaminhar
 * (para outra conversa ou grupo). Responder citando vai pelo reply() do ConversationService. Também aplica o que
 * chega do WhatsApp: reação do cliente, mensagem apagada ou editada por ele.
 * Apagar e editar guardam o texto original no banco (auditoria); só a tela deixa de mostrar.
 */
final class MessageMenu
{
    public const REVOKE_HOURS = 48;   // o WhatsApp deixa apagar para todos por cerca de 2 dias
    public const EDIT_MINUTES = 15;   // e editar por 15 minutos
    public const FORWARD_MAX = 5;     // destinos por vez

    public function __construct(
        private Db $db,
        private GatewayFactory $gateways,
        private EventBus $events,
        private AccessPolicy $policy,
        private ConversationService $conversations,
        private ?GroupService $groups = null,
    ) {
    }

    public function react(StaffMember $u, int $messageId, string $emoji): array
    {
        $emoji = self::checkEmoji($emoji);
        [$m, $conv, $phone] = $this->target($u, $messageId);
        $this->controls((int) $conv['channel_id'])->react($phone . '@s.whatsapp.net', (string) $m['provider_message_id'], $m['direction'] === 'out', null, $emoji);
        $this->db->run('UPDATE talk_messages SET reaction_out = ? WHERE id = ?', [$emoji !== '' ? $emoji : null, $messageId]);
        $this->updated($conv, $messageId, $u->userId);
        return ['id' => $messageId, 'reaction' => $emoji !== '' ? $emoji : null];
    }

    public function revoke(StaffMember $u, int $messageId): void
    {
        [$m, $conv, $phone] = $this->target($u, $messageId);
        self::checkOwn($u, $m['direction'], $m['author_user_id'] !== null ? (int) $m['author_user_id'] : null, (string) $m['created_at'], self::REVOKE_HOURS * 60, 'apagar');
        $this->controls((int) $conv['channel_id'])->revoke($phone . '@s.whatsapp.net', (string) $m['provider_message_id']);
        $this->db->run('UPDATE talk_messages SET deleted_at = NOW(), deleted_by = ? WHERE id = ?', [$u->userId, $messageId]);
        $this->updated($conv, $messageId, $u->userId);
    }

    /** Edita o texto. A assinatura (*Nome:*) da mensagem original continua na frente. */
    public function edit(StaffMember $u, int $messageId, string $text): void
    {
        $text = self::checkText($text);
        [$m, $conv, $phone] = $this->target($u, $messageId);
        if ($m['type'] !== 'text' || $m['media_path'] !== null) {
            throw new DomainError('Só dá para editar mensagem de texto.');
        }
        self::checkOwn($u, $m['direction'], $m['author_user_id'] !== null ? (int) $m['author_user_id'] : null, (string) $m['created_at'], self::EDIT_MINUTES, 'editar');
        $sign = preg_match('/^(\*[^*\n]{1,80}:\*\n)/u', (string) $m['body'], $s) ? $s[1] : '';
        $body = $sign . $text;
        $this->controls((int) $conv['channel_id'])->edit($phone . '@s.whatsapp.net', (string) $m['provider_message_id'], $body);
        $this->db->run('UPDATE talk_messages SET original_body = COALESCE(original_body, body), body = ?, edited_at = NOW() WHERE id = ?', [$body, $messageId]);
        $this->updated($conv, $messageId, $u->userId);
    }

    /**
     * Encaminha uma mensagem (texto ou arquivo) de uma conversa ou de um grupo para outras conversas ou grupos.
     * @param 'conversa'|'grupo' $fromKind
     * @param list<array{kind:string, id:int}> $targets
     * @return int quantos destinos receberam
     */
    public function forward(StaffMember $u, string $fromKind, int $messageId, array $targets): int
    {
        $targets = array_values(array_unique(array_map(static fn ($t) => ((string) ($t['kind'] ?? '')) . ':' . (int) ($t['id'] ?? 0), $targets)));
        if ($targets === []) {
            throw new DomainError('Escolha para quem encaminhar.');
        }
        if (count($targets) > self::FORWARD_MAX) {
            throw new DomainError('Encaminhe para até ' . self::FORWARD_MAX . ' destinos por vez.');
        }
        $src = $fromKind === 'grupo' ? $this->requireGroups()->forwardSource($messageId) : $this->forwardSource($u, $messageId);
        $n = 0;
        foreach ($targets as $t) {
            [$kind, $id] = explode(':', $t);
            if ($kind === 'conversa') {
                $this->conversations->forwardInto((int) $id, $u, $src['body'], $src['type'], $src['file']);
            } elseif ($kind === 'grupo') {
                $this->requireGroups()->forwardInto($u, (int) $id, $src['body'], $src['file']);
            } else {
                throw new DomainError('Destino inválido.');
            }
            $n++;
        }
        return $n;
    }

    /** Cartão de contato (nome e telefone) para o cliente: sai pela fila de envio. */
    public function sendContact(StaffMember $u, int $convId, string $name, string $phone): int
    {
        [$name, $phone] = self::checkContact($name, $phone);
        return $this->conversations->forwardInto($convId, $u, "👤 $name\n$phone", 'contact', null, false);
    }

    /** @return array{0:string, 1:string} nome e telefone (só dígitos, com DDI) */
    public static function checkContact(string $name, string $phone): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $phone = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($phone) === 10 || strlen($phone) === 11) {
            $phone = '55' . $phone;
        }
        if ($name === '' || mb_strlen($name) > 80) {
            throw new DomainError('Contato: escreva o nome (até 80 letras).');
        }
        if (strlen($phone) < 12 || strlen($phone) > 15) {
            throw new DomainError('Contato: telefone inválido. Use DDD e número.');
        }
        return [$name, $phone];
    }

    /** Reação, mensagem apagada ou editada que o cliente fez no WhatsApp. */
    public function applyEvent(int $channelId, MessageEvent $e): void
    {
        if ($e->groupJid !== null) {
            $this->groups?->applyEvent($channelId, $e);
            return;
        }
        $m = $this->db->one('SELECT m.id, m.direction, c.id AS conv_id, c.sector_id FROM talk_messages m JOIN talk_conversations c ON c.id = m.conversation_id
                              WHERE m.provider_message_id = ?', [$e->targetId]);
        if (!$m) {
            return;
        }
        if ($e->kind === 'reaction') {
            $col = $e->fromMe ? 'reaction_out' : 'reaction_in'; // fromMe: reagimos pelo celular
            $this->db->run("UPDATE talk_messages SET $col = ? WHERE id = ?", [(string) $e->value !== '' ? mb_substr((string) $e->value, 0, 16) : null, $m['id']]);
        } elseif ($e->kind === 'revoke') {
            $this->db->run('UPDATE talk_messages SET deleted_at = COALESCE(deleted_at, NOW()) WHERE id = ?', [$m['id']]);
        } elseif ($e->kind === 'edit') {
            $this->db->run('UPDATE talk_messages SET original_body = COALESCE(original_body, body), body = ?, edited_at = NOW() WHERE id = ?', [$e->value, $m['id']]);
        }
        $this->events->publish('message.updated', (int) $m['conv_id'], $m['sector_id'] !== null ? (int) $m['sector_id'] : null, null, ['message_id' => (int) $m['id'], 'kind' => $e->kind]);
    }

    /** @return array{body:?string, file:?array, type:string} */
    private function forwardSource(StaffMember $u, int $messageId): array
    {
        $m = $this->db->one('SELECT * FROM talk_messages WHERE id = ?', [$messageId]);
        $conv = $m ? $this->db->one('SELECT * FROM talk_conversations WHERE id = ?', [$m['conversation_id']]) : null;
        if (!$m || !$this->policy->canView($u, $conv) || $m['direction'] === 'internal' || $m['deleted_at'] !== null) {
            throw new DomainError('Mensagem não encontrada.', 404);
        }
        $body = $m['body'] !== null ? (string) preg_replace('/^\*[^*\n]{1,80}:\*\n/u', '', (string) $m['body']) : null; // sem a assinatura de quem escreveu
        if ($m['media_path'] !== null) {
            if (!str_starts_with((string) $m['media_path'], 'media/')) {
                throw new DomainError('O arquivo ainda não foi baixado do WhatsApp.');
            }
            return ['type' => $m['type'], 'body' => $m['type'] === 'document' && $m['direction'] === 'in' ? null : $body,
                'file' => ['path' => $m['media_path'], 'mime' => $m['media_mime'], 'name' => $m['media_name'], 'size' => $m['media_size'], 'type' => $m['type']]];
        }
        if (trim((string) $body) === '') {
            throw new DomainError('Mensagem sem texto para encaminhar.');
        }
        return ['type' => 'text', 'body' => $body, 'file' => null];
    }

    /** @return array{0:array, 1:array, 2:string} [mensagem, conversa, telefone] */
    private function target(StaffMember $u, int $messageId): array
    {
        $m = $this->db->one('SELECT * FROM talk_messages WHERE id = ?', [$messageId]);
        $conv = $m ? $this->db->one('SELECT * FROM talk_conversations WHERE id = ?', [$m['conversation_id']]) : null;
        if (!$m || !$conv || $m['direction'] === 'internal' || $m['deleted_at'] !== null) {
            throw new DomainError('Mensagem não encontrada.', 404);
        }
        if (!$this->policy->canAct($u, $conv)) {
            throw new DomainError('Você não tem acesso a esta conversa.', 403);
        }
        if ($m['provider_message_id'] === null) {
            throw new DomainError('Esta mensagem ainda não saiu pelo WhatsApp.');
        }
        $phone = (string) $this->db->one('SELECT phone FROM talk_contacts WHERE id = ?', [$conv['contact_id']])['phone'];
        return [$m, $conv, $phone];
    }

    private function controls(int $channelId): MessageControls
    {
        $c = $this->gateways->controlsFor($channelId);
        if ($c === null) {
            throw new DomainError('Este número não faz isso pelo Talk (só números de QR Code).');
        }
        return $c;
    }

    private function requireGroups(): GroupService
    {
        return $this->groups ?? throw new DomainError('Grupos não configurados.', 500);
    }

    private function updated(array $conv, int $messageId, int $userId): void
    {
        $this->events->publish('message.updated', (int) $conv['id'], $conv['sector_id'] !== null ? (int) $conv['sector_id'] : null, $userId, ['message_id' => $messageId]);
    }

    /** Emoji da reação: um emoji (até 16 bytes, sem letras nem números); vazio tira a reação. */
    public static function checkEmoji(string $emoji): string
    {
        $emoji = trim($emoji);
        if ($emoji !== '' && (strlen($emoji) > 32 || mb_strlen($emoji) > 8 || preg_match('/[\p{L}\p{N}\s<>&"\'\/\\\\]/u', $emoji))) {
            throw new DomainError('Reação inválida.');
        }
        return $emoji;
    }

    public static function checkText(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            throw new DomainError('Escreva a mensagem.');
        }
        if (mb_strlen($text) > 4000) {
            throw new DomainError('Mensagem longa demais (até 4.000 caracteres).');
        }
        return $text;
    }

    /** Só a mensagem que a própria pessoa mandou pelo Talk (supervisor pode apagar qualquer uma nossa), dentro do prazo. */
    public static function checkOwn(StaffMember $u, string $direction, ?int $authorId, string $createdAt, int $minutes, string $what): void
    {
        if ($direction !== 'out') {
            throw new DomainError("Só dá para $what mensagem enviada pela Connect.");
        }
        if ($authorId !== $u->userId && !($u->supervisor && $what === 'apagar')) {
            throw new DomainError("Só quem enviou pode $what esta mensagem.", 403);
        }
        if (strtotime($createdAt) < time() - $minutes * 60) {
            throw new DomainError($what === 'editar' ? 'O WhatsApp só deixa editar até 15 minutos depois de enviar.' : 'O WhatsApp só deixa apagar para todos até 2 dias depois de enviar.');
        }
    }
}
