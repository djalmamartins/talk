<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Support\Db;

/**
 * Fixar conversa e mensagem favorita (estrela), como no WhatsApp (1.20.0). Ficam no Talk e são de cada atendente;
 * nada vai para o cliente nem para o celular da Connect.
 */
final class Favorites
{
    public const MAX_PINS = 3; // o WhatsApp também deixa fixar 3

    public function __construct(private Db $db, private AccessPolicy $policy, private InboxQuery $inbox)
    {
    }

    public function pin(StaffMember $u, int $convId, bool $on): array
    {
        $conv = $this->db->one('SELECT * FROM talk_conversations WHERE id = ?', [$convId]);
        if (!$conv || !$this->policy->canView($u, $conv)) {
            throw new DomainError('Sem acesso a esta conversa.', 403);
        }
        if (!$on) {
            $this->db->run('DELETE FROM talk_conversation_pins WHERE user_id = ? AND conversation_id = ?', [$u->userId, $convId]);
            return ['pinned' => false];
        }
        $this->tidy($u);
        $n = (int) $this->db->one('SELECT COUNT(*) n FROM talk_conversation_pins WHERE user_id = ? AND conversation_id <> ?', [$u->userId, $convId])['n'];
        if ($n >= self::MAX_PINS) {
            throw new DomainError('Dá para fixar até ' . self::MAX_PINS . ' conversas. Desafixe uma antes.');
        }
        $this->db->run('INSERT IGNORE INTO talk_conversation_pins (user_id, conversation_id) VALUES (?, ?)', [$u->userId, $convId]);
        return ['pinned' => true];
    }

    /** Some com fixadas que a pessoa não vê mais (transferida para outro setor). */
    private function tidy(StaffMember $u): void
    {
        foreach ($this->db->all('SELECT c.* FROM talk_conversation_pins p JOIN talk_conversations c ON c.id = p.conversation_id WHERE p.user_id = ?', [$u->userId]) as $c) {
            if (!$this->policy->canView($u, $c)) {
                $this->db->run('DELETE FROM talk_conversation_pins WHERE user_id = ? AND conversation_id = ?', [$u->userId, (int) $c['id']]);
            }
        }
    }

    public function star(StaffMember $u, int $messageId, bool $on): array
    {
        $m = $this->db->one('SELECT id, conversation_id FROM talk_messages WHERE id = ?', [$messageId]);
        if (!$m) {
            throw new DomainError('Mensagem não encontrada.', 404);
        }
        // mesma regra de quem vê a mensagem (inclusive histórico oculto na transferência)
        $seen = $this->inbox->messages($u, (int) $m['conversation_id'], $messageId + 1, 1);
        if (!$seen || (int) $seen[0]['id'] !== $messageId) {
            throw new DomainError('Sem acesso a esta mensagem.', 403);
        }
        if ($on) {
            $this->db->run('INSERT IGNORE INTO talk_message_stars (user_id, message_id) VALUES (?, ?)', [$u->userId, $messageId]);
        } else {
            $this->db->run('DELETE FROM talk_message_stars WHERE user_id = ? AND message_id = ?', [$u->userId, $messageId]);
        }
        return ['id' => $messageId, 'starred' => $on];
    }

    /**
     * Favoritas da pessoa numa conversa, da mais nova para a mais velha (painel do contato).
     * @return list<array{id:int, direction:string, type:string, body:?string, created_at:string}>
     */
    public function starred(StaffMember $u, int $convId): array
    {
        $visible = array_column($this->inbox->messages($u, $convId, null, 1), 'id'); // confere o acesso
        unset($visible);
        $rows = $this->db->all(
            'SELECT m.id, m.direction, m.type, m.body, m.created_at FROM talk_message_stars s JOIN talk_messages m ON m.id = s.message_id
             WHERE s.user_id = ? AND m.conversation_id = ? AND m.deleted_at IS NULL ORDER BY m.id DESC LIMIT 100',
            [$u->userId, $convId]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
        }
        return $rows;
    }
}
