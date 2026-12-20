<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Domain\GroupMessage;
use ConnectTalk\Domain\GroupPollVote;
use ConnectTalk\Erp\ErpRegistry;
use ConnectTalk\Domain\StaffMember;
use ConnectTalk\Gateway\GatewayFactory;
use ConnectTalk\Realtime\EventBus;
use ConnectTalk\Support\Db;
use ConnectTalk\Support\Phone;

/**
 * Grupos do WhatsApp (1.12.0, pedido do Djalma em 11/12/2026): "sem abrir chamado, sem entrar na fila".
 * Mensagem de grupo nunca passa pelo ConversationService: fica em talk_groups/talk_group_messages, a equipe acompanha
 * na tela Grupos, responde no grupo e vê em destaque quando alguém marca (menciona) o número da Connect ou responde
 * a uma mensagem dela. Só números QR Code (a API oficial não entrega grupos).
 */
final class GroupService
{
    public const POLL_MIN = 2;
    public const POLL_MAX = 12;

    public const ERP_TRIES = 5;

    public function __construct(private Db $db, private GatewayFactory $gateways, private EventBus $events, private ?ErpRegistry $erp = null,
        private ?\ConnectTalk\Media\MediaStore $media = null)
    {
    }

    // ------------------------------------------------------------ menu da mensagem (1.13.0)

    /** Reação da Connect a uma mensagem do grupo ($emoji vazio tira a reação). */
    public function react(StaffMember $u, int $messageId, string $emoji): array
    {
        $emoji = MessageMenu::checkEmoji($emoji);
        [$m, $g] = $this->target($messageId);
        $this->controls((int) $g['channel_id'])->react((string) $g['jid'], (string) $m['provider_message_id'], $m['direction'] === 'out',
            $m['direction'] === 'in' ? $m['sender_jid'] : null, $emoji);
        $this->db->run('UPDATE talk_group_messages SET reaction_out = ? WHERE id = ?', [$emoji !== '' ? $emoji : null, $messageId]);
        $this->events->publish('group.message', null, null, $u->userId, ['group_id' => (int) $g['id'], 'message_id' => $messageId, 'mention' => false]);
        return ['id' => $messageId, 'reaction' => $emoji !== '' ? $emoji : null];
    }

    /** Apaga para todos no grupo uma mensagem da Connect (até 2 dias depois, como o WhatsApp). O texto fica guardado. */
    public function revoke(StaffMember $u, int $messageId): void
    {
        [$m, $g] = $this->target($messageId);
        MessageMenu::checkOwn($u, $m['direction'], $m['user_id'] !== null ? (int) $m['user_id'] : null, (string) $m['created_at'], MessageMenu::REVOKE_HOURS * 60, 'apagar');
        $this->controls((int) $g['channel_id'])->revoke((string) $g['jid'], (string) $m['provider_message_id']);
        $this->db->run('UPDATE talk_group_messages SET deleted_at = NOW(), deleted_by = ? WHERE id = ?', [$u->userId, $messageId]);
        $this->events->publish('group.message', null, null, $u->userId, ['group_id' => (int) $g['id'], 'message_id' => $messageId, 'mention' => false]);
    }

    /** Edita o texto de uma mensagem da Connect no grupo (até 15 minutos). O texto anterior fica guardado. */
    public function edit(StaffMember $u, int $messageId, string $text): void
    {
        $text = MessageMenu::checkText($text);
        [$m, $g] = $this->target($messageId);
        if ($m['type'] !== 'text') {
            throw new DomainError('Só dá para editar mensagem de texto.');
        }
        MessageMenu::checkOwn($u, $m['direction'], $m['user_id'] !== null ? (int) $m['user_id'] : null, (string) $m['created_at'], MessageMenu::EDIT_MINUTES, 'editar');
        $this->controls((int) $g['channel_id'])->edit((string) $g['jid'], (string) $m['provider_message_id'], $text);
        $this->db->run('UPDATE talk_group_messages SET original_body = COALESCE(original_body, body), body = ?, edited_at = NOW() WHERE id = ?', [$text, $messageId]);
        $this->events->publish('group.message', null, null, $u->userId, ['group_id' => (int) $g['id'], 'message_id' => $messageId, 'mention' => false]);
    }

    /** Baixa as fotos, áudios, vídeos e arquivos que chegaram nos grupos (até 3 tentativas cada). @return int baixados */
    public function fetchMedia(int $limit = 5): int
    {
        if ($this->media === null) {
            return 0;
        }
        $rows = $this->db->all("SELECT m.id, m.group_id, m.type, m.body, m.media_path, m.media_mime, m.media_source, g.channel_id
                                  FROM talk_group_messages m JOIN talk_groups g ON g.id = m.group_id
                                 WHERE m.media_path LIKE 'pending:%' ORDER BY m.id LIMIT " . (int) $limit);
        $done = 0;
        foreach ($rows as $r) {
            $rest = substr((string) $r['media_path'], strlen('pending:'));
            [$tries, $ref] = preg_match('/^(\d):(.+)$/s', $rest, $mm) ? [(int) $mm[1], $mm[2]] : [0, $rest];
            if ($this->db->run('UPDATE talk_group_messages SET media_path = ? WHERE id = ? AND media_path = ?', [mb_substr('fetching:' . $ref, 0, 255), $r['id'], $r['media_path']])->rowCount() !== 1) {
                continue; // outro worker pegou
            }
            try {
                $source = $r['media_source'] !== null ? json_decode((string) $r['media_source'], true) : null;
                $got = $this->gateways->forChannel((int) $r['channel_id'])->downloadMedia($ref, is_array($source) ? $source : null);
                $file = $this->media->save($got['bytes'], $got['mime'] ?? $r['media_mime'], $r['type'] === 'document' ? $r['body'] : null);
                $this->db->run('UPDATE talk_group_messages SET media_path = ?, media_mime = ?, media_name = ?, media_size = ?, media_source = NULL WHERE id = ?',
                    [$file['path'], $file['mime'], $file['name'], $file['size'], $r['id']]);
                $done++;
            } catch (\Throwable $e) {
                error_log('[talk] mídia do grupo ' . $r['id'] . ': ' . $e->getMessage());
                $next = $tries + 1 >= 3 ? 'failed:' . $ref : 'pending:' . ($tries + 1) . ':' . $ref;
                $this->db->run("UPDATE talk_group_messages SET media_path = ?, media_source = IF(? LIKE 'failed:%', NULL, media_source) WHERE id = ?", [mb_substr($next, 0, 255), $next, $r['id']]);
                if (!str_starts_with($next, 'failed:')) {
                    continue;
                }
            }
            $this->events->publish('group.message', null, null, null, ['group_id' => (int) $r['group_id'], 'message_id' => (int) $r['id'], 'mention' => false]);
        }
        return $done;
    }

    /** Cartão de contato (nome e telefone) no grupo. */
    public function sendContact(StaffMember $u, int $groupId, string $name, string $phone): array
    {
        [$name, $phone] = MessageMenu::checkContact($name, $phone);
        $g = $this->find($groupId);
        $c = $this->controls((int) $g['channel_id']);
        $body = "👤 $name\n$phone";
        $id = $this->db->insert('talk_group_messages', ['group_id' => $groupId, 'direction' => 'out', 'user_id' => $u->userId,
            'type' => 'contact', 'body' => $body, 'status' => 'sending']);
        $this->send($id, fn () => $c->sendContact((string) $g['jid'], $name, $phone));
        $this->afterSend($u, $groupId, $id, self::preview('contact', $name));
        return $this->one($id);
    }

    /** Envia um arquivo (ou áudio gravado, $voice) no grupo. */
    public function sendFile(StaffMember $u, int $groupId, string $bytes, ?string $mime, ?string $name, ?string $caption, bool $voice = false): array
    {
        if ($this->media === null) {
            throw new DomainError('Envio de arquivos não configurado.', 500);
        }
        $g = $this->find($groupId);
        $this->messenger((int) $g['channel_id']);
        if ($voice) {
            [$bytes, $mime] = $this->media->voiceNote($bytes, $mime);
            $caption = null;
            $name = 'audio-' . date('Ymd-His') . ($mime === 'audio/ogg' ? '.ogg' : '');
        }
        $caption = trim((string) $caption);
        if (mb_strlen($caption) > 1000) {
            throw new DomainError('Legenda: até 1000 caracteres.');
        }
        $file = $this->media->save($bytes, $mime, $name);
        if ($voice && $file['type'] !== 'audio') {
            throw new DomainError('A gravação não é um áudio.');
        }
        return $this->sendStored($u, $g, $file, $file['type'] === 'audio' ? null : ($caption !== '' ? $caption : null), false);
    }

    /**
     * Encaminha para o grupo: texto ou arquivo já guardado no Talk. $file: path, mime, name, size, type.
     * @return array{id:int, status:string}
     */
    public function forwardInto(StaffMember $u, int $groupId, ?string $body, ?array $file): array
    {
        $g = $this->find($groupId);
        if ($file !== null) {
            return $this->sendStored($u, $g, $file, $body, true);
        }
        $text = MessageMenu::checkText((string) $body);
        $gw = $this->messenger((int) $g['channel_id']);
        $id = $this->db->insert('talk_group_messages', ['group_id' => $groupId, 'direction' => 'out', 'user_id' => $u->userId,
            'type' => 'text', 'body' => $text, 'status' => 'sending', 'forwarded' => 1]);
        $this->send($id, fn () => $gw->sendGroupText((string) $g['jid'], $text));
        $this->afterSend($u, $groupId, $id, self::preview('text', $text));
        return $this->one($id);
    }

    private function sendStored(StaffMember $u, array $g, array $file, ?string $caption, bool $forwarded): array
    {
        $gw = $this->gateways->forChannel((int) $g['channel_id']);
        $this->messenger((int) $g['channel_id']); // número ativo e de QR Code
        $id = $this->db->insert('talk_group_messages', ['group_id' => (int) $g['id'], 'direction' => 'out', 'user_id' => $u->userId,
            'type' => $file['type'], 'body' => $caption, 'status' => 'sending', 'forwarded' => $forwarded ? 1 : 0,
            'media_path' => $file['path'], 'media_mime' => $file['mime'], 'media_name' => $file['name'], 'media_size' => $file['size'] ?? null]);
        $gw = $gw instanceof \ConnectTalk\Gateway\TestNumberGuard ? $gw->inner() : $gw;
        $this->send($id, fn () => $gw->sendMedia((string) $g['jid'], (string) $file['type'], $this->media->absolute((string) $file['path']),
            (string) $file['mime'], (string) $file['name'], $caption));
        $this->afterSend($u, (int) $g['id'], $id, self::preview((string) $file['type'], $caption));
        return $this->one($id);
    }

    /**
     * Mensagem do grupo para encaminhar: texto e, se foi enviada pelo Talk, o arquivo.
     * @return array{body:?string, file:?array, type:string}
     */
    public function forwardSource(int $messageId): array
    {
        $m = $this->db->one('SELECT * FROM talk_group_messages WHERE id = ?', [$messageId]);
        if (!$m || $m['deleted_at'] !== null) {
            throw new DomainError('Mensagem não encontrada.', 404);
        }
        if (str_starts_with((string) $m['media_path'], 'media/')) {
            return ['type' => $m['type'], 'body' => $m['body'], 'file' => ['path' => $m['media_path'], 'mime' => $m['media_mime'], 'name' => $m['media_name'],
                'size' => $m['media_size'], 'type' => $m['type']]];
        }
        if (in_array($m['type'], ['image', 'audio', 'video', 'document'], true)) {
            throw new DomainError('O arquivo ainda não foi baixado do WhatsApp. Tente de novo daqui a pouco.');
        }
        if (trim((string) $m['body']) === '') {
            throw new DomainError('Mensagem sem texto para encaminhar.');
        }
        return ['type' => 'text', 'body' => (string) $m['body'], 'file' => null];
    }

    /** Arquivo enviado pelo Talk no grupo, para ver na tela. @return array{media_path:string, media_mime:string, media_name:?string} */
    public function mediaFor(int $messageId): array
    {
        $m = $this->db->one('SELECT media_path, media_mime, media_name FROM talk_group_messages WHERE id = ? AND deleted_at IS NULL', [$messageId]);
        if (!$m || !str_starts_with((string) $m['media_path'], 'media/')) {
            throw new DomainError('Arquivo não encontrado.', 404);
        }
        return $m;
    }

    /** Responder em particular: quem escreveu no grupo (telefone) e um trecho, para abrir a conversa com a pessoa. */
    public function privateTarget(int $messageId): array
    {
        $m = $this->db->one("SELECT id, sender_jid, sender_name, body, type FROM talk_group_messages WHERE id = ? AND direction = 'in'", [$messageId]);
        if (!$m) {
            throw new DomainError('Mensagem não encontrada.', 404);
        }
        $phone = self::phoneOf($m['sender_jid']);
        if ($phone === null) {
            throw new DomainError('O WhatsApp não mostrou o telefone desta pessoa (só um código interno): responda pelo celular.');
        }
        return ['phone' => $phone, 'name' => $m['sender_name'], 'quote' => mb_substr(trim((string) ($m['body'] ?: self::preview((string) $m['type'], null))), 0, 200)];
    }

    /** Reação, mensagem apagada ou editada que chegou do WhatsApp num grupo. */
    public function applyEvent(int $channelId, \ConnectTalk\Domain\MessageEvent $e): void
    {
        $m = $this->db->one('SELECT m.id, m.group_id, m.reactions, m.direction FROM talk_group_messages m JOIN talk_groups g ON g.id = m.group_id
                              WHERE g.channel_id = ? AND g.jid = ? AND m.provider_message_id = ?', [$channelId, (string) $e->groupJid, $e->targetId]);
        if (!$m) {
            return;
        }
        if ($e->kind === 'reaction') {
            if ($e->fromMe) {
                $this->db->run('UPDATE talk_group_messages SET reaction_out = ? WHERE id = ?', [$e->value !== '' ? $e->value : null, $m['id']]);
            } else {
                $all = json_decode((string) $m['reactions'], true) ?: [];
                $who = (string) ($e->senderJid ?? '?');
                if ((string) $e->value === '') {
                    unset($all[$who]);
                } else {
                    $all[$who] = mb_substr((string) $e->value, 0, 16);
                }
                $json = $all ? json_encode(array_slice($all, -60, null, true), JSON_UNESCAPED_UNICODE) : null;
                $this->db->run('UPDATE talk_group_messages SET reactions = ? WHERE id = ?', [$json, $m['id']]);
            }
        } elseif ($e->kind === 'revoke') {
            $this->db->run('UPDATE talk_group_messages SET deleted_at = COALESCE(deleted_at, NOW()) WHERE id = ?', [$m['id']]);
        } elseif ($e->kind === 'edit') {
            $this->db->run('UPDATE talk_group_messages SET original_body = COALESCE(original_body, body), body = ?, edited_at = NOW() WHERE id = ?', [$e->value, $m['id']]);
        }
        $this->events->publish('group.message', null, null, null, ['group_id' => (int) $m['group_id'], 'message_id' => (int) $m['id'], 'mention' => false]);
    }

    /** @return array{0:array, 1:array} [mensagem, grupo] — a mensagem precisa ter saído pelo WhatsApp */
    private function target(int $messageId): array
    {
        $m = $this->db->one('SELECT * FROM talk_group_messages WHERE id = ?', [$messageId]);
        if (!$m || $m['deleted_at'] !== null) {
            throw new DomainError('Mensagem não encontrada.', 404);
        }
        if ($m['provider_message_id'] === null) {
            throw new DomainError('Esta mensagem ainda não saiu pelo WhatsApp.');
        }
        return [$m, $this->find((int) $m['group_id'])];
    }

    private function controls(int $channelId): \ConnectTalk\Gateway\MessageControls
    {
        if (!$this->canSend($channelId)) {
            throw new DomainError('O número deste grupo está desativado em Conexão WhatsApp.');
        }
        $c = $this->gateways->controlsFor($channelId);
        if ($c === null) {
            throw new DomainError('Este número não faz isso (só QR Code).');
        }
        return $c;
    }

    /** Guarda a mensagem que chegou do grupo (ou que a Connect mandou pelo celular). */
    public function receive(int $channelId, GroupMessage $m): void
    {
        // rajada no mesmo grupo (recado da escola e os pais respondendo): duas entradas juntas travavam uma à outra
        // no talk_groups (deadlock) e a mensagem se perdia; tenta de novo como o atendimento (teste de 20/12/2026)
        $this->db->transactionRetrying(function () use ($channelId, $m): void {
            $this->receiveOnce($channelId, $m);
        });
    }

    private function receiveOnce(int $channelId, GroupMessage $m): void
    {
        $group = $this->groupFor($channelId, $m->groupJid);
        // trava a linha do grupo ANTES de gravar: assim duas mensagens do mesmo grupo entram uma depois da outra, em vez
        // de cada uma pegar a trava compartilhada da chave estrangeira e as duas quererem subir para exclusiva (deadlock)
        $this->db->one('SELECT id FROM talk_groups WHERE id = ? FOR UPDATE', [$group]);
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
            // foto, áudio, vídeo ou arquivo: o worker baixa (1.13.0), como no atendimento
            'media_path' => $m->mediaSource !== null ? 'pending:' . $m->providerMessageId : null,
            'media_mime' => $m->mediaMime,
            'media_source' => $m->mediaSource !== null ? json_encode($m->mediaSource, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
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
            "SELECT g.id, g.name, g.jid, g.photo_at, g.last_message_at, g.last_preview, g.unread, ch.name AS channel_name,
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
                'last_message_at' => $r['last_message_at'], 'preview' => $r['last_preview'], 'unread' => (int) $r['unread'], 'mentions' => (int) $r['mentions'], 'photo_at' => $r['photo_at']];
        }
        return $out;
    }

    /** Mensagens do grupo (as últimas $limit, ou as anteriores a $before). Abrir zera as novas. */
    public function messages(int $groupId, ?int $before = null, int $limit = 80): array
    {
        $g = $this->find($groupId);
        $rows = $this->db->all(
            'SELECT m.id, m.direction, m.sender_jid, m.sender_name, m.type, m.body, m.mentions_us, m.handled_at, m.reply_to_id, m.status, m.last_error,
                    m.created_at, m.user_id, m.reactions, m.reaction_out, m.forwarded, m.deleted_at, m.edited_at, m.media_path, m.media_mime, m.media_name, m.media_size,
                    u.name AS user_name, mp.id AS photo_id, mp.photo_at AS sender_photo_at, r.body AS reply_body, r.sender_name AS reply_sender, r.deleted_at AS reply_deleted
               FROM talk_group_messages m
               LEFT JOIN talk_users u ON u.id = m.user_id
               LEFT JOIN talk_member_photos mp ON mp.jid = m.sender_jid AND m.direction = \'in\' AND mp.photo_path IS NOT NULL
               LEFT JOIN talk_group_messages r ON r.id = m.reply_to_id
              WHERE m.group_id = ?' . ($before !== null ? ' AND m.id < ' . (int) $before : '') . '
              ORDER BY m.id DESC LIMIT ' . max(1, min(200, $limit)),
            [$groupId]
        );
        // zera as novas só se houver: com 20 pessoas no mesmo grupo e os pais respondendo em rajada, o UPDATE em toda
        // abertura travava com a mensagem chegando (deadlock) e dava erro na tela e no webhook (teste de 20/12/2026)
        if ((int) ($g['unread'] ?? 0) > 0) {
            try {
                $this->db->run('UPDATE talk_groups SET unread = 0 WHERE id = ? AND unread > 0', [$groupId]);
            } catch (\PDOException $e) {
                if (!\ConnectTalk\Support\Db::isRetryable($e)) {
                    throw $e;
                }
                // só o contador: na próxima abertura zera
            }
        }
        $polls = $this->pollsFor(array_map(static fn ($r) => (int) $r['id'], array_filter($rows, static fn ($r) => $r['type'] === 'poll')));
        $items = array_map(static fn (array $r) => [
            'id' => (int) $r['id'], 'direction' => $r['direction'], 'type' => $r['type'], 'body' => $r['body'],
            'sender' => $r['direction'] === 'out' ? ($r['user_name'] ?? $r['sender_name'] ?? 'Connect') : ($r['sender_name'] ?: self::phoneOf($r['sender_jid'])),
            'sender_phone' => $r['direction'] === 'in' ? self::phoneOf($r['sender_jid']) : null,
            'sender_key' => $r['direction'] === 'in' ? (string) $r['sender_jid'] : 'u' . $r['user_id'],
            'sender_photo' => $r['photo_id'] !== null ? ['id' => (int) $r['photo_id'], 'at' => $r['sender_photo_at']] : null,
            'mention' => (bool) $r['mentions_us'], 'handled' => $r['handled_at'] !== null,
            'reply_to' => $r['reply_to_id'] !== null ? ['id' => (int) $r['reply_to_id'], 'body' => $r['reply_deleted'] !== null ? null : $r['reply_body'], 'sender' => $r['reply_sender']] : null,
            'status' => $r['status'], 'error' => $r['last_error'], 'created_at' => $r['created_at'],
            'poll' => $polls[(int) $r['id']] ?? null,
            'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            // menu da mensagem (1.13.0): reações (emoji => quantas), a nossa, encaminhada, apagada e editada
            'reactions' => array_count_values(array_values(json_decode((string) $r['reactions'], true) ?: [])),
            'reaction_out' => $r['reaction_out'], 'forwarded' => (bool) $r['forwarded'],
            'deleted' => $r['deleted_at'] !== null, 'edited' => $r['edited_at'] !== null,
            'media' => $r['media_path'] !== null && $r['deleted_at'] === null ? [
                'state' => str_starts_with((string) $r['media_path'], 'media/') ? 'ok' : (str_starts_with((string) $r['media_path'], 'failed:') ? 'failed' : 'pending'),
                'url' => '/media/grupo/' . (int) $r['id'], 'mime' => $r['media_mime'], 'name' => $r['media_name'], 'size' => $r['media_size'] !== null ? (int) $r['media_size'] : null] : null,
        ], array_reverse($rows));
        // foto do número da Connect para os balões que saíram por ele (1.18.2)
        $own = $this->db->one("SELECT p.id, p.photo_at FROM talk_channels ch JOIN talk_member_photos p ON p.jid = CONCAT(ch.phone, '@s.whatsapp.net')
                                WHERE ch.id = ? AND p.photo_path IS NOT NULL", [(int) $g['channel_id']]);
        foreach ($items as &$it) {
            if ($it['direction'] === 'out' && $own !== null) {
                $it['sender_photo'] = ['id' => (int) $own['id'], 'at' => $own['photo_at']];
            }
            if ($it['deleted']) {
                $it['body'] = null; // apagada para todos: o texto fica no banco (auditoria), a tela mostra "apagada"
            }
        }
        unset($it);
        return ['group' => ['id' => (int) $g['id'], 'name' => $g['name'] ?: 'Grupo sem nome', 'photo_at' => $g['photo_at'] ?? null,
            'unread_before' => $before === null ? (int) ($g['unread'] ?? 0) : 0, 'can_send' => $this->canSend((int) $g['channel_id']),
            'erp_on' => $this->erp !== null,
            'condominium' => $g['erp_condominium_id'] !== null ? ['id' => (int) $g['erp_condominium_id'], 'name' => $g['erp_condominium_name']] : null], 'items' => $items];
    }

    /** Responde no grupo. Com $replyTo, cita a mensagem (quem marcou vê a resposta ligada a ela). Responder dá a marcação por atendida. */
    /** @param list<string> $mentions telefones marcados com @ (1.21.0); só valem os que aparecem no texto como "@telefone" */
    public function reply(StaffMember $u, int $groupId, string $text, ?int $replyTo = null, array $mentions = []): array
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
        $mentioned = [];
        foreach (array_slice($mentions, 0, 50) as $p) {
            $p = preg_replace('/\D/', '', (string) $p);
            if (strlen($p) >= 10 && strlen($p) <= 15 && str_contains($text, '@' . $p)) {
                $mentioned[$p] = $p;
            }
        }
        $mentioned = array_values($mentioned);
        $this->send($id, fn () => $gw->sendGroupText((string) $g['jid'], $text, $quoted, $mentioned));
        $this->afterSend($u, $groupId, $id, self::preview('text', $text));
        return $this->one($id);
    }

    /**
     * Cria uma enquete no grupo (só em grupos). $erpLink liga a enquete à assembleia do ERP, que guarda os votos como
     * prova (ADR 0825 do ERP): assembly_id e, se quiser, item_id; o grupo precisa ter o condomínio escolhido.
     * @param ?array{assembly_id:int, item_id?:?int} $erpLink
     */
    public function poll(StaffMember $u, int $groupId, string $question, array $options, bool $multiple, ?array $erpLink = null): array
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
        $link = $erpLink !== null && !empty($erpLink['assembly_id']) ? $this->checkLink($g, (int) $erpLink['assembly_id'], !empty($erpLink['item_id']) ? (int) $erpLink['item_id'] : null) : null;
        $gw = $this->messenger((int) $g['channel_id']);
        $body = '📊 ' . $question . "\n" . implode("\n", array_map(static fn ($o) => '◯ ' . $o, $options));
        $id = $this->db->insert('talk_group_messages', ['group_id' => $groupId, 'direction' => 'out', 'user_id' => $u->userId,
            'type' => 'poll', 'body' => $body, 'status' => 'sending']);
        $pollId = $this->db->insert('talk_group_polls', ['group_id' => $groupId, 'message_id' => $id, 'question' => $question,
            'options' => json_encode($options, JSON_UNESCAPED_UNICODE), 'multiple' => $multiple ? 1 : 0, 'created_by' => $u->userId] + ($link ?? []));
        $this->send($id, fn () => $gw->sendGroupPoll((string) $g['jid'], $question, $options, $multiple));
        if ($link !== null && $this->db->one('SELECT status FROM talk_group_messages WHERE id = ?', [$id])['status'] === 'sent') {
            $this->db->run("UPDATE talk_group_polls SET erp_status = 'pending' WHERE id = ?", [$pollId]);
        }
        $this->afterSend($u, $groupId, $id, '📊 ' . $question);
        return $this->one($id);
    }

    /**
     * "Dados do grupo" como no WhatsApp (12/12/2026, pedido do Djalma): foto, nome, quantos membros, descrição, membros
     * com os administradores e quem é cada um no cadastro do ERP, contagem de mídia/links/arquivos e se a Connect é admin
     * (só admin manda convite). O que vier do WhatsApp na hora; se ele não responder, o resto aparece e "error" diz o motivo.
     */
    public function details(int $groupId): array
    {
        $g = $this->find($groupId);
        $out = ['id' => (int) $g['id'], 'name' => $g['name'] ?: 'Grupo sem nome', 'photo_at' => $g['photo_at'] ?? null,
            'condominium' => $g['erp_condominium_id'] !== null ? ['id' => (int) $g['erp_condominium_id'], 'name' => $g['erp_condominium_name']] : null,
            'description' => null, 'created_at' => null, 'only_admins' => false, 'size' => null, 'members' => null, 'connect_admin' => null, 'error' => null,
            'media' => $this->mediaCounts($groupId)];
        try {
            $gw = $this->gateways->groupsFor((int) $g['channel_id']);
            if ($gw === null) {
                throw new DomainError('este número não lê grupos');
            }
            $info = $gw->groupInfo((string) $g['jid']);
            if ($info !== null) {
                $out['description'] = $info['description'];
                $out['created_at'] = $info['created_at'] !== null ? date('Y-m-d H:i:s', $info['created_at']) : null;
                $out['only_admins'] = $info['announce'];
                $out['size'] = $info['size'];
                if ($info['subject'] !== null && $info['subject'] !== $g['name']) {
                    $this->db->run('UPDATE talk_groups SET name = ?, name_checked_at = NOW() WHERE id = ?', [mb_substr($info['subject'], 0, 150), $groupId]);
                    $out['name'] = $info['subject'];
                }
            }
            [$selfPhones, $selfLids] = $this->selfIds((int) $g['channel_id']);
            $raw = $gw->groupParticipants((string) $g['jid']);
            $known = [];
            foreach ($this->db->all("SELECT sender_jid, sender_name FROM talk_group_messages WHERE group_id = ? AND direction = 'in' AND sender_name IS NOT NULL ORDER BY id", [$groupId]) as $r) {
                $known[self::idKey((string) $r['sender_jid'])] = $r['sender_name'];
            }
            $erp = $this->contactsByPhone(array_values(array_filter(array_column($raw, 'phone'))));
            $members = [];
            foreach ($raw as $m) {
                $me = ($m['phone'] !== null && in_array($m['phone'], $selfPhones, true)) || ($m['lid'] !== null && in_array($m['lid'], $selfLids, true));
                if ($me) {
                    $out['connect_admin'] = $m['admin'];
                }
                $c = $m['phone'] !== null ? ($erp[$m['phone']] ?? null) : null;
                $snap = $c !== null ? (json_decode((string) ($c['erp_snapshot'] ?? ''), true) ?: []) : [];
                $members[] = ['me' => $me, 'admin' => $m['admin'], 'phone' => $m['phone'],
                    'name' => $me ? 'Você (Connect)' : ($c['name'] ?? $m['name'] ?? $known[self::idKey($m['jid'])] ?? ($m['phone'] !== null ? $known['p:' . $m['phone']] ?? null : null)
                        ?? ($m['lid'] !== null ? $known['l:' . $m['lid']] ?? null : null)),
                    'contact_id' => $c !== null ? (int) $c['id'] : null, 'photo_at' => $c['photo_at'] ?? null,
                    'erp' => isset($snap['condominio']) ? trim($snap['condominio'] . ' ' . ($snap['unidade'] ?? '')) : null];
            }
            // como o WhatsApp: você primeiro, depois admins, depois por nome (sem nome por último)
            usort($members, static fn ($a, $b) => [$b['me'], $b['admin'], $a['name'] === null, mb_strtolower((string) $a['name'])]
                <=> [$a['me'], $a['admin'], $b['name'] === null, mb_strtolower((string) $b['name'])]);
            $out['members'] = $members;
            $out['size'] ??= count($members);
            if ($out['connect_admin'] === null && $members !== []) {
                $out['connect_admin'] = false; // a Connect não apareceu na lista (LID ainda não aprendido): o convite confere de novo
            }
        } catch (\Throwable $e) {
            $out['error'] = 'O WhatsApp não respondeu agora (' . mb_substr($e->getMessage(), 0, 120) . ').';
        }
        return $out;
    }

    /**
     * "Mídia, links e docs": o que chegou no grupo que não é texto (a foto/arquivo em si fica no celular da Connect) e
     * as mensagens com link. @return array{media:list<array>, links:list<array>, docs:list<array>}
     */
    public function media(int $groupId): array
    {
        $this->find($groupId);
        $map = static fn (array $r) => ['id' => (int) $r['id'], 'type' => $r['type'], 'body' => $r['body'], 'created_at' => $r['created_at'],
            'sender' => $r['direction'] === 'out' ? ($r['user_name'] ?? 'Connect') : ($r['sender_name'] ?: self::phoneOf($r['sender_jid']))];
        $q = static fn (string $where) => "SELECT m.id, m.type, m.body, m.created_at, m.direction, m.sender_name, m.sender_jid, u.name AS user_name
            FROM talk_group_messages m LEFT JOIN talk_users u ON u.id = m.user_id WHERE m.group_id = ? AND $where ORDER BY m.id DESC LIMIT 100";
        $links = [];
        foreach ($this->db->all($q("m.body LIKE '%http%'"), [$groupId]) as $r) {
            preg_match_all('~https?://[^\s<>"\']+~u', (string) $r['body'], $mm);
            foreach ($mm[0] as $url) {
                $links[] = ['url' => rtrim($url, '.,;)')] + $map($r);
            }
        }
        return ['media' => array_map($map, $this->db->all($q("m.type IN ('image','video','audio')"), [$groupId])),
            'links' => $links, 'docs' => array_map($map, $this->db->all($q("m.type = 'document'"), [$groupId]))];
    }

    /** Pesquisar no grupo: mensagens com o texto, mais novas primeiro (até 50). */
    public function search(int $groupId, string $q): array
    {
        $this->find($groupId);
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $rows = $this->db->all(
            "SELECT m.id, m.direction, m.body, m.created_at, m.sender_name, m.sender_jid, u.name AS user_name FROM talk_group_messages m
               LEFT JOIN talk_users u ON u.id = m.user_id WHERE m.group_id = ? AND m.body LIKE ? ORDER BY m.id DESC LIMIT 50",
            [$groupId, '%' . addcslashes($q, '%_\\') . '%']
        );
        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'body' => $r['body'], 'created_at' => $r['created_at'],
            'sender' => $r['direction'] === 'out' ? ($r['user_name'] ?? 'Connect') : ($r['sender_name'] ?: self::phoneOf($r['sender_jid']))], $rows);
    }

    /**
     * Convite (12/12/2026, pedido do Djalma: "mais educado do que adicionar"): a tela abre o modal e pergunta se dá para
     * convidar. Só dá quando o número da Connect é administrador do grupo, porque o WhatsApp só entrega o link ao admin.
     * @return array{can_invite:bool, reason:?string, group:string, invites:list<array>}
     */
    public function inviteInfo(int $groupId): array
    {
        $g = $this->find($groupId);
        $reason = null;
        try {
            $this->inviteLink($g);
        } catch (DomainError $e) {
            $reason = $e->getMessage();
        }
        return ['can_invite' => $reason === null, 'reason' => $reason, 'group' => $g['name'] ?: 'Grupo sem nome', 'invites' => $this->invites($groupId)];
    }

    /**
     * Manda no privado da pessoa o link de convite do grupo; ela toca e entra se quiser. $contactId (contato do Talk, já
     * com o cadastro do ERP) ou $phone digitado. $text é o recado que vai antes do link (vazio = o texto padrão).
     */
    public function invite(StaffMember $u, int $groupId, ?int $contactId, ?string $phone, ?string $text = null, ?string $erpName = null): array
    {
        $g = $this->find($groupId);
        $name = null;
        if ($contactId !== null) {
            $c = $this->db->one('SELECT id, name, phone FROM talk_contacts WHERE id = ?', [$contactId]);
            if (!$c) {
                throw new DomainError('Contato não encontrado.');
            }
            $phone = (string) $c['phone'];
            $name = $c['name'] ?: null;
        }
        $phone = Phone::normalize((string) $phone);
        if (!preg_match('/^55\d{10,11}$/', $phone)) {
            throw new DomainError('Número inválido. Digite com DDD, por exemplo (31) 99999-8888.');
        }
        if (Phone::isTest($phone)) {
            throw new DomainError('Esse é um número de teste: convite não sai pelo WhatsApp.');
        }
        if ($contactId === null) {
            $c = $this->db->one('SELECT id, name FROM talk_contacts WHERE phone IN (' . implode(',', array_fill(0, count(Phone::candidates($phone)), '?')) . ') ORDER BY erp_person_id IS NULL, id LIMIT 1',
                Phone::candidates($phone));
            $contactId = $c ? (int) $c['id'] : null;
            $name = $c['name'] ?? (($erpName !== null && trim($erpName) !== '') ? mb_substr(trim($erpName), 0, 120) : null);
        }
        $text = trim((string) $text);
        if (mb_strlen($text) > 1000) {
            throw new DomainError('Recado longo demais (até 1.000 caracteres).');
        }
        $recent = $this->db->one("SELECT created_at FROM talk_group_invites WHERE group_id = ? AND phone = ? AND status = 'sent' AND created_at >= NOW() - INTERVAL 10 MINUTE",
            [$groupId, $phone]);
        if ($recent) {
            throw new DomainError('Esse número acabou de receber o convite deste grupo. Espere alguns minutos para mandar de novo.');
        }
        if ($this->isMember($g, $phone)) {
            throw new DomainError('Esse número já está no grupo.');
        }
        $link = $this->inviteLink($g);
        $message = ($text !== '' ? $text : self::inviteText($name, (string) ($g['name'] ?: 'da Connect'))) . "\n\n" . $link;
        $row = ['group_id' => $groupId, 'phone' => $phone, 'name' => $name !== null ? mb_substr($name, 0, 120) : null,
            'contact_id' => $contactId, 'user_id' => $u->userId];
        try {
            $res = $this->gateways->forChannel((int) $g['channel_id'])->sendText($phone, $message);
            $id = $this->db->insert('talk_group_invites', $row + ['status' => 'sent', 'provider_message_id' => $res->providerMessageId]);
        } catch (\Throwable $e) {
            $this->db->insert('talk_group_invites', $row + ['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 255)]);
            throw new DomainError('O convite não saiu pelo WhatsApp: ' . mb_substr($e->getMessage(), 0, 160) . '. Confira a conexão do número.');
        }
        return ['id' => $id, 'phone' => $phone, 'name' => $name, 'invites' => $this->invites($groupId)];
    }

    /**
     * "Cadastros novos sem convite" (12/12/2026, escolha do Djalma: "Sugerir e a equipe confirma"). Pergunta ao ERP
     * quem foi cadastrado no condomínio do grupo nos últimos $days dias e separa quem ainda precisa de convite de quem
     * já está no grupo ou já foi convidado. O Talk não manda nada sozinho: a equipe clica em Convidar.
     * @return array{available:bool, reason:?string, days:int, pending:list<array>, done:list<array>}
     */
    public function suggestions(int $groupId, int $days = 30): array
    {
        $g = $this->find($groupId);
        $out = ['available' => false, 'reason' => null, 'days' => $days, 'pending' => [], 'done' => []];
        if ($this->erp === null) {
            $out['reason'] = 'O Talk não está ligado ao ERP.';
            return $out;
        }
        if ($g['erp_condominium_id'] === null) {
            $out['reason'] = 'Escolha o condomínio deste grupo (menu ⋯) para ver os cadastros novos do ERP.';
            return $out;
        }
        try {
            $people = $this->erp->newResidents((int) $g['erp_condominium_id'], $days);
        } catch (\ConnectTalk\Erp\ErpError $e) {
            $out['reason'] = $e->status === 403
                ? 'O token do Talk no ERP não pode ler pessoas. Marque o escopo people.read em Integrações no ERP.'
                : 'O ERP não respondeu agora: ' . ($e->erpMessage ?: 'tente de novo.');
            return $out;
        }
        $out['available'] = true;
        $members = [];
        try {
            foreach ($this->gateways->groupsFor((int) $g['channel_id'])?->groupParticipants((string) $g['jid']) ?? [] as $m) {
                if ($m['phone'] !== null) {
                    array_push($members, ...Phone::candidates($m['phone']));
                }
            }
        } catch (\Throwable) {
            // sem a lista de membros, só o histórico de convites separa
        }
        $invited = [];
        foreach ($this->db->all("SELECT phone, MAX(created_at) at FROM talk_group_invites WHERE group_id = ? AND status = 'sent' GROUP BY phone", [$groupId]) as $r) {
            foreach (Phone::candidates((string) $r['phone']) as $c) {
                $invited[$c] = $r['at'];
            }
        }
        foreach ($people as $p) {
            $phone = Phone::normalize((string) ($p['phone'] ?? ''));
            if ($phone === '' || Phone::isTest($phone)) {
                continue;
            }
            $cands = Phone::candidates($phone);
            $row = ['erp_id' => (int) ($p['id'] ?? 0), 'name' => (string) ($p['name'] ?? ''), 'phone' => $phone,
                'relationship' => (string) ($p['relationship'] ?? ''), 'unit' => $p['unit'] ?? null, 'registered_at' => (string) ($p['registered_at'] ?? '')];
            $at = null;
            foreach ($cands as $c) {
                $at ??= $invited[$c] ?? null;
            }
            if (array_intersect($cands, $members) !== []) {
                $out['done'][] = $row + ['status' => 'member'];
            } elseif ($at !== null) {
                $out['done'][] = $row + ['status' => 'invited', 'invited_at' => $at];
            } else {
                $out['pending'][] = $row;
            }
        }
        return $out;
    }

    /** Texto padrão do convite (o atendente pode trocar no modal). */
    public static function inviteText(?string $name, string $group): string
    {
        $first = $name !== null && trim($name) !== '' ? ' ' . explode(' ', trim($name))[0] : '';
        return "Olá$first! Aqui é da Connect Condomínios. Você está convidado(a) para entrar no grupo *$group* no WhatsApp."
            . ' Para entrar, é só tocar no link abaixo e depois em "Entrar no grupo".';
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

    /** Condomínio do grupo no ERP (para ligar as enquetes às assembleias dele). null tira. */
    public function setCondominium(int $groupId, ?int $condominiumId, ?string $name): void
    {
        $this->find($groupId);
        $this->db->run('UPDATE talk_groups SET erp_condominium_id = ?, erp_condominium_name = ? WHERE id = ?',
            [$condominiumId ?: null, $condominiumId ? mb_substr(trim((string) $name), 0, 150) ?: null : null, $groupId]);
    }

    /** Assembleias não encerradas do condomínio do grupo, com a pauta (ERP). */
    public function assemblies(int $groupId): array
    {
        $g = $this->find($groupId);
        if ($this->erp === null) {
            throw new DomainError('O Talk não está ligado ao ERP.');
        }
        if ($g['erp_condominium_id'] === null) {
            throw new DomainError('Escolha primeiro o condomínio deste grupo.');
        }
        try {
            return $this->erp->assemblies((int) $g['erp_condominium_id']);
        } catch (\ConnectTalk\Erp\ErpError $e) {
            throw new DomainError($e->status === 403
                ? 'O token do Talk no ERP ainda não pode guardar enquetes. Marque o escopo polls.write em Integrações no ERP.'
                : 'O ERP não respondeu agora: ' . ($e->erpMessage ?: 'tente de novo.'));
        }
    }

    /**
     * Resultado da enquete para a equipe (12/12/2026, pedido do Djalma): placar, quem votou em quê (vale o último voto
     * de cada pessoa) e quem do grupo ainda não votou. Os membros vêm do WhatsApp na hora; se não vierem, o resto
     * aparece e "não votaram" fica sem lista, com o motivo. A Connect não entra na conta.
     */
    public function pollResult(int $pollId): array
    {
        $p = $this->db->one(
            'SELECT p.*, g.channel_id, g.jid AS group_jid, g.name AS group_name, m.created_at AS sent_at, u.name AS user_name
               FROM talk_group_polls p JOIN talk_groups g ON g.id = p.group_id JOIN talk_group_messages m ON m.id = p.message_id
               LEFT JOIN talk_users u ON u.id = p.created_by WHERE p.id = ?',
            [$pollId]
        );
        if (!$p) {
            throw new DomainError('Enquete não encontrada.');
        }
        $options = json_decode((string) $p['options'], true) ?: [];
        // último voto de cada pessoa (mudou de ideia: vale o mais novo; tirou o voto: fica sem escolha)
        $last = [];
        foreach ($this->db->all('SELECT voter_jid, voter_phone, voter_name, options, voted_at FROM talk_group_poll_votes WHERE poll_id = ? ORDER BY voted_at, id', [$pollId]) as $v) {
            $prev = $last[$v['voter_jid']] ?? null;
            $last[$v['voter_jid']] = ['jid' => $v['voter_jid'], 'phone' => $v['voter_phone'] ?? $prev['phone'] ?? null,
                'name' => $v['voter_name'] ?? $prev['name'] ?? null, 'options' => json_decode((string) $v['options'], true) ?: [],
                'voted_at' => $v['voted_at'], 'changed' => $prev !== null];
        }
        // nome de quem escreveu no grupo, para quem votou ou não votou sem nome
        $known = [];
        foreach ($this->db->all('SELECT sender_jid, sender_name FROM talk_group_messages WHERE group_id = ? AND direction = ? AND sender_name IS NOT NULL ORDER BY id', [$p['group_id'], 'in']) as $r) {
            $known[self::idKey((string) $r['sender_jid'])] = $r['sender_name'];
        }
        foreach ($last as $v) { // quem votou (mesmo que tenha tirado o voto) também ensina o nome
            if ($v['name'] !== null) {
                $known[self::idKey($v['jid'])] ??= $v['name'];
                if ($v['phone'] !== null) {
                    $known['p:' . $v['phone']] ??= $v['name'];
                }
            }
        }
        $count = array_fill_keys($options, 0);
        $voted = [];
        $votedKeys = [];
        foreach ($last as $v) {
            if ($v['options'] === []) {
                continue;
            }
            foreach ($v['options'] as $o) {
                if (isset($count[$o])) {
                    $count[$o]++;
                }
            }
            $keys = array_filter([self::idKey($v['jid']), $v['phone'] !== null ? 'p:' . $v['phone'] : null]);
            array_push($votedKeys, ...$keys);
            $voted[] = ['name' => $v['name'] ?? $known[self::idKey($v['jid'])] ?? null, 'phone' => $v['phone'] ?? self::phoneOf($v['jid']),
                'options' => $v['options'], 'voted_at' => $v['voted_at'], 'changed' => $v['changed']];
        }
        usort($voted, static fn ($a, $b) => strcasecmp((string) ($a['name'] ?? $a['phone'] ?? '~'), (string) ($b['name'] ?? $b['phone'] ?? '~')));

        $pending = null;
        $members = null;
        $membersError = null;
        try {
            $gw = $this->gateways->groupsFor((int) $p['channel_id']);
            if ($gw === null) {
                throw new DomainError('este número não lê grupos');
            }
            [$selfPhones, $selfLids] = $this->selfIds((int) $p['channel_id']);
            $pending = [];
            $members = 0;
            foreach ($gw->groupParticipants((string) $p['group_jid']) as $m) {
                if (($m['phone'] !== null && in_array($m['phone'], $selfPhones, true)) || ($m['lid'] !== null && in_array($m['lid'], $selfLids, true))) {
                    continue; // a própria Connect
                }
                $members++;
                $keys = array_filter([self::idKey($m['jid']), $m['phone'] !== null ? 'p:' . $m['phone'] : null, $m['lid'] !== null ? 'l:' . $m['lid'] : null]);
                if (array_intersect($keys, $votedKeys) !== []) {
                    continue;
                }
                $name = $m['name'];
                foreach ($keys as $k) {
                    $name ??= $known[$k] ?? null;
                }
                $pending[] = ['name' => $name, 'phone' => $m['phone'], 'admin' => $m['admin']];
            }
            usort($pending, static fn ($a, $b) => strcasecmp((string) ($a['name'] ?? '~' . $a['phone']), (string) ($b['name'] ?? '~' . $b['phone'])));
        } catch (\Throwable $e) {
            $pending = null;
            $members = null;
            $membersError = 'Não deu para ler os membros do grupo agora (' . mb_substr($e->getMessage(), 0, 120) . ').';
        }
        $total = count($voted);
        return [
            'id' => (int) $p['id'], 'group' => $p['group_name'] ?: 'Grupo sem nome', 'question' => $p['question'], 'multiple' => (bool) $p['multiple'],
            'sent_at' => $p['sent_at'], 'created_by' => $p['user_name'],
            'tally' => array_map(static fn ($o) => ['option' => $o, 'votes' => $count[$o],
                'percent' => $total > 0 ? (int) round($count[$o] * 100 / $total) : 0], $options),
            'voters' => $total, 'members' => $members, 'voted' => $voted, 'pending' => $pending, 'members_error' => $membersError,
            'erp' => $p['erp_assembly_id'] !== null ? ['status' => $p['erp_status'], 'assembly' => $p['erp_assembly_title'], 'item' => $p['erp_item_title'],
                'error' => $p['erp_status'] === 'failed' ? $p['erp_error'] : null] : null,
        ];
    }

    /** Voto que chegou do WhatsApp numa enquete criada pelo Talk. Enquete feita pelo celular fica de fora. */
    public function receiveVote(int $channelId, GroupPollVote $v): void
    {
        $poll = $this->db->one(
            'SELECT p.id, p.group_id, p.options FROM talk_group_polls p JOIN talk_group_messages m ON m.id = p.message_id
               JOIN talk_groups g ON g.id = p.group_id WHERE g.channel_id = ? AND g.jid = ? AND m.provider_message_id = ?',
            [$channelId, $v->groupJid, $v->pollProviderId]
        );
        if (!$poll || $v->voterJid === '') {
            return;
        }
        $allowed = json_decode((string) $poll['options'], true) ?: [];
        $options = array_values(array_intersect($v->options, $allowed));
        $phone = str_contains($v->voterJid, '@s.whatsapp.net') ? explode('@', $v->voterJid)[0] : null;
        $this->db->run('INSERT IGNORE INTO talk_group_poll_votes (poll_id, provider_message_id, voter_jid, voter_phone, voter_name, options) VALUES (?, ?, ?, ?, ?, ?)',
            [$poll['id'], $v->providerMessageId, mb_substr($v->voterJid, 0, 80), $phone, $v->voterName !== null ? mb_substr($v->voterName, 0, 120) : null,
                json_encode($options, JSON_UNESCAPED_UNICODE)]);
        $this->events->publish('group.message', null, null, null, ['group_id' => (int) $poll['group_id'], 'poll_id' => (int) $poll['id'], 'mention' => false]);
    }

    /**
     * Manda ao ERP as enquetes ligadas a uma assembleia e os votos que ainda não foram (worker, a cada ~30 s).
     * Erro do ERP: tenta de novo nas próximas rodadas; depois de ERP_TRIES, a enquete fica "falhou" com o motivo.
     * @return array{polls:int, votes:int}
     */
    public function syncErp(): array
    {
        if ($this->erp === null) {
            return ['polls' => 0, 'votes' => 0];
        }
        $done = ['polls' => 0, 'votes' => 0];
        $pending = $this->db->all(
            "SELECT p.*, g.name AS group_name, m.created_at AS sent_at, u.name AS user_name FROM talk_group_polls p
               JOIN talk_groups g ON g.id = p.group_id JOIN talk_group_messages m ON m.id = p.message_id
               LEFT JOIN talk_users u ON u.id = p.created_by WHERE p.erp_status = 'pending' ORDER BY p.id LIMIT 10"
        );
        foreach ($pending as $p) {
            try {
                $this->erp->registerPoll(['talk_poll_id' => (int) $p['id'], 'condominium_id' => (int) $p['erp_condominium_id'],
                    'assembly_id' => (int) $p['erp_assembly_id'], 'item_id' => $p['erp_item_id'] !== null ? (int) $p['erp_item_id'] : null,
                    'group_name' => $p['group_name'], 'question' => $p['question'], 'options' => json_decode((string) $p['options'], true) ?: [],
                    'multiple' => (bool) $p['multiple'], 'created_by_name' => $p['user_name'], 'sent_at' => date('c', strtotime((string) $p['sent_at']))]);
                $this->db->run("UPDATE talk_group_polls SET erp_status = 'synced', erp_error = NULL WHERE id = ?", [$p['id']]);
                $done['polls']++;
            } catch (\Throwable $e) {
                $tries = (int) $p['erp_tries'] + 1;
                $this->db->run('UPDATE talk_group_polls SET erp_tries = ?, erp_error = ?, erp_status = ? WHERE id = ?',
                    [$tries, mb_substr($e->getMessage(), 0, 255), $tries >= self::ERP_TRIES ? 'failed' : 'pending', $p['id']]);
                error_log('[talk] enquete ' . $p['id'] . ' no ERP: ' . $e->getMessage());
            }
        }
        $polls = $this->db->all(
            "SELECT DISTINCT v.poll_id FROM talk_group_poll_votes v JOIN talk_group_polls p ON p.id = v.poll_id
              WHERE v.erp_synced_at IS NULL AND p.erp_status = 'synced' LIMIT 20"
        );
        foreach ($polls as $row) {
            $votes = $this->db->all('SELECT * FROM talk_group_poll_votes WHERE poll_id = ? AND erp_synced_at IS NULL ORDER BY id LIMIT 200', [$row['poll_id']]);
            try {
                $this->erp->pollVotes((int) $row['poll_id'], array_map(static fn (array $v) => ['talk_vote_id' => (int) $v['id'],
                    'voter_jid' => $v['voter_jid'], 'voter_phone' => $v['voter_phone'], 'voter_name' => $v['voter_name'],
                    'options' => json_decode((string) $v['options'], true) ?: [], 'voted_at' => date('c', strtotime((string) $v['voted_at']))], $votes));
                $ids = implode(',', array_map(static fn ($v) => (int) $v['id'], $votes));
                $this->db->run("UPDATE talk_group_poll_votes SET erp_synced_at = NOW() WHERE id IN ($ids)");
                $done['votes'] += count($votes);
            } catch (\Throwable $e) {
                error_log('[talk] votos da enquete ' . $row['poll_id'] . ' no ERP: ' . $e->getMessage());
            }
        }
        return $done;
    }

    // ------------------------------------------------------------------ internos

    /** @return array{erp_assembly_id:int, erp_assembly_title:string, erp_item_id:?int, erp_item_title:?string, erp_condominium_id:int} */
    private function checkLink(array $g, int $assemblyId, ?int $itemId): array
    {
        if ($this->erp === null) {
            throw new DomainError('O Talk não está ligado ao ERP.');
        }
        if ($g['erp_condominium_id'] === null) {
            throw new DomainError('Escolha primeiro o condomínio deste grupo.');
        }
        foreach ($this->assemblies((int) $g['id']) as $a) {
            if ((int) $a['id'] !== $assemblyId) {
                continue;
            }
            $item = null;
            foreach ((array) ($a['items'] ?? []) as $i) {
                if ($itemId !== null && (int) $i['id'] === $itemId) {
                    $item = $i;
                }
            }
            if ($itemId !== null && $item === null) {
                throw new DomainError('Item da pauta não encontrado nesta assembleia.');
            }
            return ['erp_assembly_id' => $assemblyId, 'erp_assembly_title' => mb_substr((string) $a['title'], 0, 160),
                'erp_item_id' => $itemId, 'erp_item_title' => $item !== null ? mb_substr($item['position'] . '. ' . $item['title'], 0, 160) : null,
                'erp_condominium_id' => (int) $g['erp_condominium_id']];
        }
        throw new DomainError('Assembleia não encontrada (só valem as não encerradas do condomínio do grupo).');
    }

    /** @return array<string, array> contato do Talk (cadastro do ERP) de cada telefone, também sem/com o 9 */
    private function contactsByPhone(array $phones): array
    {
        $cands = [];
        foreach ($phones as $p) {
            foreach (Phone::candidates($p) as $c) {
                $cands[$c] = $p;
            }
        }
        if ($cands === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->all('SELECT * FROM talk_contacts WHERE phone IN (' . implode(',', array_fill(0, count($cands), '?')) . ') ORDER BY erp_person_id IS NULL, id',
            array_map('strval', array_keys($cands)));
        foreach ($rows as $r) {
            $out[$cands[$r['phone']] ?? ''] ??= $r;
        }
        unset($out['']);
        return $out;
    }

    /** @return array{media:int, links:int, docs:int} */
    private function mediaCounts(int $groupId): array
    {
        $r = $this->db->one("SELECT SUM(type IN ('image','video','audio')) media, SUM(type = 'document') docs, SUM(body LIKE '%http%') links
                               FROM talk_group_messages WHERE group_id = ?", [$groupId]);
        return ['media' => (int) ($r['media'] ?? 0), 'links' => (int) ($r['links'] ?? 0), 'docs' => (int) ($r['docs'] ?? 0)];
    }

    /** Link de convite, ou DomainError explicando que a Connect precisa ser administradora. */
    private function inviteLink(array $g): string
    {
        $gw = $this->messenger((int) $g['channel_id']);
        try {
            return $gw->groupInviteLink((string) $g['jid']);
        } catch (\Throwable $e) {
            error_log('[talk] link de convite do grupo ' . $g['id'] . ': ' . $e->getMessage());
            throw new DomainError('Só dá para enviar convite quando o número da Connect é administrador do grupo. Peça a um administrador para tornar a Connect admin no WhatsApp e tente de novo.');
        }
    }

    /** O número já está no grupo? Se não der para ler os membros agora, segue (o WhatsApp só mostra "Você já está no grupo"). */
    private function isMember(array $g, string $phone): bool
    {
        try {
            $members = $this->gateways->groupsFor((int) $g['channel_id'])?->groupParticipants((string) $g['jid']) ?? [];
        } catch (\Throwable) {
            return false;
        }
        $mine = Phone::candidates($phone);
        foreach ($members as $m) {
            if ($m['phone'] !== null && array_intersect(Phone::candidates($m['phone']), $mine) !== []) {
                return true;
            }
        }
        return false;
    }

    /** Últimos convites do grupo, para o modal mostrar quem já foi convidado. */
    private function invites(int $groupId): array
    {
        return array_map(static fn (array $r) => ['id' => (int) $r['id'], 'phone' => $r['phone'], 'name' => $r['name'], 'status' => $r['status'],
            'error' => $r['last_error'], 'by' => $r['user_name'], 'created_at' => $r['created_at']],
            $this->db->all('SELECT i.*, u.name AS user_name FROM talk_group_invites i LEFT JOIN talk_users u ON u.id = i.user_id
                             WHERE i.group_id = ? ORDER BY i.id DESC LIMIT 15', [$groupId]));
    }

    /** Placar e ligação com o ERP das enquetes destas mensagens. @param list<int> $messageIds @return array<int, array> */
    private function pollsFor(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $rows = $this->db->all('SELECT * FROM talk_group_polls WHERE message_id IN (' . implode(',', array_map('intval', $messageIds)) . ')');
        $out = [];
        foreach ($rows as $p) {
            $options = json_decode((string) $p['options'], true) ?: [];
            $last = [];
            $names = [];
            foreach ($this->db->all('SELECT voter_jid, voter_phone, voter_name, options FROM talk_group_poll_votes WHERE poll_id = ? ORDER BY voted_at, id', [$p['id']]) as $v) {
                // o mais recente primeiro na fila de rostinhos (como o WhatsApp)
                unset($last[$v['voter_jid']]);
                $last[$v['voter_jid']] = json_decode((string) $v['options'], true) ?: [];
                $names[$v['voter_jid']] = $v['voter_name'] ?? $names[$v['voter_jid']] ?? $v['voter_phone'];
            }
            $count = array_fill_keys($options, 0);
            $faces = array_fill_keys($options, []);
            $voters = 0;
            foreach (array_reverse($last, true) as $jid => $chosen) {
                $voters += $chosen !== [] ? 1 : 0;
                foreach ($chosen as $o) {
                    if (isset($count[$o])) {
                        $count[$o]++;
                        if (count($faces[$o]) < 3) {
                            $faces[$o][] = (string) ($names[$jid] ?? '?');
                        }
                    }
                }
            }
            $out[(int) $p['message_id']] = ['id' => (int) $p['id'], 'question' => $p['question'], 'multiple' => (bool) $p['multiple'],
                'tally' => array_map(static fn ($o) => ['option' => $o, 'votes' => $count[$o], 'faces' => $faces[$o]], $options), 'voters' => $voters,
                'erp' => $p['erp_assembly_id'] !== null ? ['status' => $p['erp_status'], 'assembly' => $p['erp_assembly_title'], 'item' => $p['erp_item_title'],
                    'error' => $p['erp_status'] === 'failed' ? $p['erp_error'] : null] : null];
        }
        return $out;
    }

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

    /** Chave para comparar a mesma pessoa vinda como telefone (p:) ou LID (l:). */
    private static function idKey(string $jid): string
    {
        $user = explode(':', explode('@', $jid)[0])[0];
        return (str_ends_with($jid, '@lid') ? 'l:' : 'p:') . $user;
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
