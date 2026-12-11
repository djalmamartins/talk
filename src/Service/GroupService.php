<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Domain\GroupMessage;
use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Gateway\GatewayFactory;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Support\Db;
use ConnectTalk\Support\Phone;

/**
 * Grupos do WhatsApp (1.11.0, pedido do Djalma em 11/12/2026): "sem abrir chamado, sem entrar na fila".
 * Mensagem de grupo nunca passa pelo ConversationService: fica em talk_groups/talk_group_messages, a equipe acompanha
 * na tela Grupos, responde no grupo e vê em destaque quando alguém marca (menciona) o número da Connect ou responde
 * a uma mensagem dela. Só números QR Code (a API oficial não entrega grupos).
 */
final class GroupService
{
    public const POLL_MIN = 2;
    public const POLL_MAX = 12;

    public function __construct(private Db $db, private GatewayFactory $gateways, private EventBus $events)
    {
    }

    /** Guarda a mensagem que chegou do grupo (ou que a Connect mandou pelo celular). */
    public function receive(int $channelId, GroupMessage $m): void
    {
        $group = $this->groupFor($channelId, $m->groupJid);
        if ($this->db->one('SELECT id FROM talk_group_messages WHERE group_id = ? AND provider_message_id = ?', [$group, $m->providerMessageId])) {
            return; // o WhatsApp reenviou
        }
        if ($m->fromMe) {
            // eco do que o Talk acabou de mandar: só liga o id, não duplica
            if ($m->senderJid !== null && str_ends_with($m->senderJid, '@lid')) {
                $this->learnSelf($channelId, $m->senderJid);
            }
            $echo = $this->db->one(
                "SELECT id FROM talk_group_messages WHERE group_id = ? AND direction = 'out' AND provider_message_id IS NULL
                   AND status IN ('sending','sent') AND created_at >= NOW() - INTERVAL 2 MINUTE AND COALESCE(body,'') = ? ORDER BY id DESC LIMIT 1",
                [$group, (string) $m->body]
            );
            if ($echo) {
                $this->db->run('UPDATE talk_group_messages SET provider_message_id = ? WHERE id = ?', [$m->providerMessageId, $echo['id']]);
                return;
            }
        }
        $mentions = !$m->fromMe && $this->mentionsUs($channelId, $group, $m);
        $id = $this->db->insert('talk_group_messages', [
            'group_id' => $group,
            'direction' => $m->fromMe ? 'out' : 'in',
            'provider_message_id' => $m->providerMessageId,
            'sender_jid' => $m->senderJid !== null ? mb_substr($m->senderJid, 0, 80) : null,
            'sender_name' => $m->fromMe ? 'Connect (celular)' : ($m->senderName !== null ? mb_substr($m->senderName, 0, 120) : null),
            'type' => $m->type,
            'body' => $m->body,
            'mentions_us' => $mentions ? 1 : 0,
            'reply_to_id' => $m->quotedId !== null ? ($this->db->one('SELECT id FROM talk_group_messages WHERE group_id = ? AND provider_message_id = ?', [$group, $m->quotedId])['id'] ?? null) : null,
            'status' => $m->fromMe ? 'sent' : 'received',
        ]);
        if ($m->fromMe) {
            $this->db->run('UPDATE talk_group_messages SET handled_at = NOW() WHERE group_id = ? AND mentions_us = 1 AND handled_at IS NULL', [$group]);
        }
        $this->db->run(
            'UPDATE talk_groups SET last_message_at = NOW(), last_preview = ?, unread = unread + ? WHERE id = ?',
            [mb_substr(self::preview($m->type, $m->body), 0, 160), $m->fromMe ? 0 : 1, $group]
        );
        $this->events->publish('group.message', null, null, null, ['group_id' => $group, 'message_id' => $id, 'mention' => $mentions]);
    }

    /** Lista dos grupos, com quantas mensagens novas e quantas marcações sem resposta. */
    public function list(?string $q = null, bool $onlyMentions = false): array
    {
        $this->fillNames();
        $where = '1=1';
        $params = [];
        if ($q !== null && trim($q) !== '') {
            $where .= ' AND (g.name LIKE ? OR g.jid LIKE ?)';
            $like = '%' . trim($q) . '%';
            $params = [$like, $like];
        }
        $rows = $this->db->all(
            "SELECT g.id, g.name, g.jid, g.last_message_at, g.last_preview, g.unread, ch.name AS channel_name,
                    (SELECT COUNT(*) FROM talk_group_messages gm WHERE gm.group_id = g.id AND gm.mentions_us = 1 AND gm.handled_at IS NULL) AS mentions
               FROM talk_groups g JOIN talk_channels ch ON ch.id = g.channel_id
              WHERE $where ORDER BY g.last_message_at DESC, g.id DESC LIMIT 300",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            if ($onlyMentions && (int) $r['mentions'] === 0) {
                continue;
            }
            $out[] = ['id' => (int) $r['id'], 'name' => $r['name'] ?: 'Grupo sem nome', 'channel' => $r['channel_name'],
                'last_message_at' => $r['last_message_at'], 'preview' => $r['last_preview'], 'unread' => (int) $r['unread'], 'mentions' => (int) $r['mentions']];
        }
        return $out;
    }

    /** Mensagens do grupo (as últimas $limit, ou as anteriores a $before). Abrir zera as novas. */
    public function messages(int $groupId, ?int $before = null, int $limit = 80): array
    {
        $g = $this->find($groupId);
        $rows = $this->db->all(
            'SELECT m.id, m.direction, m.sender_jid, m.sender_name, m.type, m.body, m.mentions_us, m.handled_at, m.reply_to_id, m.status, m.last_error,
                    m.created_at, u.name AS user_name, r.body AS reply_body, r.sender_name AS reply_sender
               FROM talk_group_messages m
               LEFT JOIN talk_users u ON u.id = m.user_id
               LEFT JOIN talk_group_messages r ON r.id = m.reply_to_id
              WHERE m.group_id = ?' . ($before !== null ? ' AND m.id < ' . (int) $before : '') . '
              ORDER BY m.id DESC LIMIT ' . max(1, min(200, $limit)),
            [$groupId]
        );
        $this->db->run('UPDATE talk_groups SET unread = 0 WHERE id = ?', [$groupId]);
        $items = array_map(static fn (array $r) => [
            'id' => (int) $r['id'], 'direction' => $r['direction'], 'type' => $r['type'], 'body' => $r['body'],
            'sender' => $r['direction'] === 'out' ? ($r['user_name'] ?? $r['sender_name'] ?? 'Connect') : ($r['sender_name'] ?: self::phoneOf($r['sender_jid'])),
            'sender_phone' => $r['direction'] === 'in' ? self::phoneOf($r['sender_jid']) : null,
            'mention' => (bool) $r['mentions_us'], 'handled' => $r['handled_at'] !== null,
            'reply_to' => $r['reply_to_id'] !== null ? ['id' => (int) $r['reply_to_id'], 'body' => $r['reply_body'], 'sender' => $r['reply_sender']] : null,
            'status' => $r['status'], 'error' => $r['last_error'], 'created_at' => $r['created_at'],
        ], array_reverse($rows));
        return ['group' => ['id' => (int) $g['id'], 'name' => $g['name'] ?: 'Grupo sem nome', 'can_send' => $this->canSend((int) $g['channel_id'])], 'items' => $items];
    }

    /** Responde no grupo. Com $replyTo, cita a mensagem (quem marcou vê a resposta ligada a ela). Responder dá a marcação por atendida. */
    public function reply(StaffMember $u, int $groupId, string $text, ?int $replyTo = null): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new DomainError('Escreva a resposta.');
        }
        if (mb_strlen($text) > 4000) {
            throw new DomainError('Resposta longa demais (até 4.000 caracteres).');
        }
        $g = $this->find($groupId);
        $gw = $this->messenger((int) $g['channel_id']);
        $quoted = null;
        if ($replyTo !== null) {
            $q = $this->db->one('SELECT id, provider_message_id, sender_jid, body FROM talk_group_messages WHERE id = ? AND group_id = ?', [$replyTo, $groupId]);
            if (!$q) {
                throw new DomainError('Mensagem respondida não encontrada.');
            }
            $quoted = ['id' => (string) $q['provider_message_id'], 'participant' => $q['sender_jid'], 'text' => $q['body']];
        }
        $id = $this->db->insert('talk_group_messages', ['group_id' => $groupId, 'direction' => 'out', 'user_id' => $u->userId,
            'type' => 'text', 'body' => $text, 'reply_to_id' => $replyTo, 'status' => 'sending']);
        $this->send($id, fn () => $gw->sendGroupText((string) $g['jid'], $text, $quoted));
        $this->afterSend($u, $groupId, $id, self::preview('text', $text));
        return $this->one($id);
    }

    /** Cria uma enquete no grupo (só em grupos). */
    public function poll(StaffMember $u, int $groupId, string $question, array $options, bool $multiple): array
    {
        $question = trim($question);
        $options = array_values(array_unique(array_filter(array_map(static fn ($o) => trim((string) $o), $options), static fn ($o) => $o !== '')));
        if ($question === '' || mb_strlen($question) > 255) {
            throw new DomainError('Escreva a pergunta da enquete (até 255 caracteres).');
        }
        if (count($options) < self::POLL_MIN || count($options) > self::POLL_MAX) {
            throw new DomainError('A enquete precisa de 2 a 12 opções diferentes.');
        }
        foreach ($options as $o) {
            if (mb_strlen($o) > 100) {
                throw new DomainError('Cada opção pode ter até 100 caracteres.');
            }
        }
        $g = $this->find($groupId);
        $gw = $this->messenger((int) $g['channel_id']);
        $body = '📊 ' . $question . "\n" . implode("\n", array_map(static fn ($o) => '◯ ' . $o, $options));
        $id = $this->db->insert('talk_group_messages', ['group_id' => $groupId, 'direction' => 'out', 'user_id' => $u->userId,
            'type' => 'poll', 'body' => $body, 'status' => 'sending']);
        $this->db->insert('talk_group_polls', ['group_id' => $groupId, 'message_id' => $id, 'question' => $question,
            'options' => json_encode($options, JSON_UNESCAPED_UNICODE), 'multiple' => $multiple ? 1 : 0, 'created_by' => $u->userId]);
        $this->send($id, fn () => $gw->sendGroupPoll((string) $g['jid'], $question, $options, $multiple));
        $this->afterSend($u, $groupId, $id, '📊 ' . $question);
        return $this->one($id);
    }

    /** "Já vi": dá as marcações do grupo por atendidas sem responder. */
    public function markHandled(StaffMember $u, int $groupId): int
    {
        $this->find($groupId);
        return $this->db->run('UPDATE talk_group_messages SET handled_at = NOW(), handled_by = ? WHERE group_id = ? AND mentions_us = 1 AND handled_at IS NULL',
            [$u->userId, $groupId])->rowCount();
    }

    /** Marcações ainda sem resposta (o sino e a bolinha do menu). */
    public function pendingMentions(): array
    {
        $r = $this->db->one(
            'SELECT COUNT(*) n, COUNT(DISTINCT group_id) g, MAX(id) last_id FROM talk_group_messages WHERE mentions_us = 1 AND handled_at IS NULL'
        );
        return ['count' => (int) $r['n'], 'groups' => (int) $r['g'], 'last_id' => (int) ($r['last_id'] ?? 0)];
    }

    // ------------------------------------------------------------------ internos

    private function groupFor(int $channelId, string $jid): int
    {
        $row = $this->db->one('SELECT id FROM talk_groups WHERE channel_id = ? AND jid = ?', [$channelId, $jid]);
        if ($row) {
            return (int) $row['id'];
        }
        $this->db->run('INSERT IGNORE INTO talk_groups (channel_id, jid) VALUES (?, ?)', [$channelId, $jid]);
        return (int) $this->db->one('SELECT id FROM talk_groups WHERE channel_id = ? AND jid = ?', [$channelId, $jid])['id'];
    }

    private function find(int $groupId): array
    {
        $g = $this->db->one('SELECT * FROM talk_groups WHERE id = ?', [$groupId]);
        if (!$g) {
            throw new DomainError('Grupo não encontrado.');
        }
        return $g;
    }

    private function canSend(int $channelId): bool
    {
        $ch = $this->db->one('SELECT status FROM talk_channels WHERE id = ?', [$channelId]);
        return ($ch['status'] ?? '') === 'active';
    }

    private function messenger(int $channelId): \ConnectTalk\Gateway\GroupMessenger
    {
        if (!$this->canSend($channelId)) {
            throw new DomainError('O número deste grupo está desativado em Conexão WhatsApp.');
        }
        $gw = $this->gateways->groupsFor($channelId);
        if ($gw === null) {
            throw new DomainError('Este número não envia para grupos (só QR Code).');
        }
        return $gw;
    }

    private function send(int $id, callable $fn): void
    {
        try {
            $res = $fn();
            $this->db->run("UPDATE talk_group_messages SET status = 'sent', provider_message_id = COALESCE(provider_message_id, ?) WHERE id = ?", [$res->providerMessageId, $id]);
        } catch (\Throwable $e) {
            $this->db->run("UPDATE talk_group_messages SET status = 'failed', last_error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 255), $id]);
        }
    }

    private function afterSend(StaffMember $u, int $groupId, int $id, string $preview): void
    {
        $this->db->run('UPDATE talk_group_messages SET handled_at = NOW(), handled_by = ? WHERE group_id = ? AND mentions_us = 1 AND handled_at IS NULL', [$u->userId, $groupId]);
        $this->db->run('UPDATE talk_groups SET last_message_at = NOW(), last_preview = ? WHERE id = ?', [mb_substr($preview, 0, 160), $groupId]);
        $this->events->publish('group.message', null, null, null, ['group_id' => $groupId, 'message_id' => $id, 'mention' => false]);
    }

    private function one(int $id): array
    {
        $r = $this->db->one('SELECT id, status, last_error FROM talk_group_messages WHERE id = ?', [$id]);
        if ($r['status'] === 'failed') {
            throw new DomainError('Não saiu pelo WhatsApp: ' . ($r['last_error'] ?? 'erro desconhecido') . '. Confira a conexão do número.');
        }
        return ['id' => (int) $r['id'], 'status' => $r['status']];
    }

    /** A mensagem marca a Connect? Menção ao número (ou ao código interno LID dele) ou resposta a uma mensagem nossa. */
    private function mentionsUs(int $channelId, int $groupId, GroupMessage $m): bool
    {
        [$phones, $lids] = $this->selfIds($channelId);
        $isUs = static function (?string $jid) use ($phones, $lids): bool {
            if ($jid === null || $jid === '') {
                return false;
            }
            if (str_ends_with($jid, '@lid')) {
                return in_array(explode('@', $jid)[0], $lids, true);
            }
            return $phones !== [] && in_array(Phone::normalize($jid), $phones, true);
        };
        foreach ($m->mentioned as $jid) {
            if ($isUs($jid)) {
                return true;
            }
        }
        if ($isUs($m->quotedParticipant)) {
            return true;
        }
        if ($m->quotedId !== null && $this->db->one("SELECT id FROM talk_group_messages WHERE group_id = ? AND provider_message_id = ? AND direction = 'out'", [$groupId, $m->quotedId])) {
            return true;
        }
        // texto "@5531…" sem a lista de marcados (versões antigas do WhatsApp)
        foreach ($phones as $p) {
            if (strlen($p) >= 12 && $m->body !== null && str_contains($m->body, '@' . $p)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0: list<string>, 1: list<string>} telefones (com e sem o 9) e LIDs do número */
    private function selfIds(int $channelId): array
    {
        $phone = (string) ($this->db->one('SELECT phone FROM talk_channels WHERE id = ?', [$channelId])['phone'] ?? '');
        $phones = $phone !== '' ? array_values(array_filter(Phone::candidates($phone), static fn ($p) => str_starts_with($p, '55'))) : [];
        $lids = json_decode((string) ($this->db->one('SELECT value FROM talk_settings WHERE name = ?', ['group_self_' . $channelId])['value'] ?? '[]'), true) ?: [];
        return [$phones, array_values(array_map('strval', $lids))];
    }

    /** O WhatsApp novo marca pelo LID: aprende o da Connect quando ela mesma escreve num grupo pelo celular. */
    private function learnSelf(int $channelId, string $lidJid): void
    {
        [, $lids] = $this->selfIds($channelId);
        $lid = explode('@', $lidJid)[0];
        if ($lid === '' || in_array($lid, $lids, true)) {
            return;
        }
        $lids[] = $lid;
        $this->db->run('INSERT INTO talk_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['group_self_' . $channelId, json_encode(array_slice($lids, -5))]);
    }

    /** Grupo sem nome: pergunta ao WhatsApp (até 5 por vez, e no máximo uma vez por hora cada). */
    private function fillNames(): void
    {
        $rows = $this->db->all('SELECT id, channel_id, jid FROM talk_groups WHERE name IS NULL AND (name_checked_at IS NULL OR name_checked_at < NOW() - INTERVAL 1 HOUR) LIMIT 5');
        foreach ($rows as $r) {
            $name = null;
            try {
                $name = $this->gateways->groupsFor((int) $r['channel_id'])?->groupSubject((string) $r['jid']);
            } catch (\Throwable $e) {
                error_log('[talk] nome do grupo: ' . $e->getMessage());
            }
            $this->db->run('UPDATE talk_groups SET name = ?, name_checked_at = NOW() WHERE id = ?', [$name !== null ? mb_substr($name, 0, 150) : null, $r['id']]);
        }
    }

    private static function phoneOf(?string $jid): ?string
    {
        if ($jid === null || !str_contains($jid, '@s.whatsapp.net')) {
            return null;
        }
        return explode('@', $jid)[0];
    }

    public static function preview(string $type, ?string $body): string
    {
        $label = ['image' => '📷 Foto', 'audio' => '🎤 Áudio', 'video' => '🎬 Vídeo', 'document' => '📄 Arquivo', 'contact' => '👤 Contato',
            'location' => '📍 Localização', 'poll' => '📊 Enquete', 'other' => 'Mensagem'][$type] ?? '';
        $body = trim((string) $body);
        if ($type === 'poll') {
            return '📊 ' . preg_replace('/^📊\s*/u', '', explode("\n", $body)[0]);
        }
        return $label !== '' && $type !== 'text' ? trim($label . ($body !== '' ? ': ' . $body : '')) : ($body !== '' ? $body : 'Mensagem');
    }
}
