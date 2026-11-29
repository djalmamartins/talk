<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Contracts\SacConversation;
use ConnectTalk\Support\Db;
use ConnectTalk\Support\Phone;

/**
 * Conversa do chamado nos dois sentidos com o SAC do ERP (ADR 0008; ADR 0634 do ERP). Roda no worker.
 *
 * - pullReplies(): o que a equipe respondeu no SAC (só o público; nota interna nunca vem) vai ao cliente pelo WhatsApp,
 *   assinado com o primeiro nome de quem respondeu, e aparece na conversa do Talk marcado como "SAC". Entra na conversa
 *   aberta da pessoa naquele número; sem conversa aberta, na conversa do chamado (que continua encerrada).
 *   O cursor fica em talk_settings 'sac_feed_after'; sac_message_id único impede mandar duas vezes.
 * - forwardInbound(): o que o cliente escreve na conversa que tem chamado, depois de aberto o chamado, entra no chamado
 *   como resposta de quem pediu (o ERP volta o chamado para atendimento e avisa a equipe), e o que o atendente responde
 *   entra como nota interna (ADR 0727 do ERP), sem mudar a situação. Idempotente por "tlk-msg-{id}".
 *
 * ERP fora do ar não trava nada: registra o erro e tenta de novo na próxima volta.
 */
final class SacSync
{
    public const CURSOR = 'sac_feed_after';
    /** Mensagem do cliente mais velha que isso não vai mais ao chamado (evita despejar histórico depois de dias fora). */
    public const FORWARD_WINDOW_HOURS = 48;

    public function __construct(
        private Db $db,
        private ?SacConversation $sac,
        private ConversationService $conversations,
        private ?\Closure $logger = null,
    ) {
    }

    public function enabled(): bool
    {
        return $this->sac !== null;
    }

    /** Uma volta: respostas do SAC para o WhatsApp e mensagens do WhatsApp para o SAC. Devolve quantas passaram. */
    public function run(): int
    {
        if ($this->sac === null) {
            return 0;
        }
        return $this->pullReplies() + $this->forwardInbound();
    }

    public function pullReplies(int $maxPages = 5): int
    {
        if ($this->sac === null) {
            return 0;
        }
        $sent = 0;
        // primeira volta (Talk recém-instalado ou ligado agora ao SAC): só marca onde está, sem reenviar o que a equipe
        // respondeu antes; dali em diante tudo o que chegar vai ao cliente
        $first = $this->db->one('SELECT value FROM talk_settings WHERE name = ?', [self::CURSOR]) === null;
        for ($page = 0; $page < ($first ? 50 : $maxPages); $page++) {
            $after = $this->cursor();
            try {
                $r = $this->sac->replies($after);
            } catch (\Throwable $e) {
                $this->log('respostas do SAC: ' . $e->getMessage());
                return $sent;
            }
            if ($r === null) {
                return $sent;
            }
            foreach ($first ? [] : $r['items'] as $item) {
                $sent += $this->deliver($item) ? 1 : 0;
            }
            if ($r['next_after'] > $after || $first) {
                $this->db->run(
                    "INSERT INTO talk_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)",
                    [self::CURSOR, (string) $r['next_after']]
                );
            }
            if ($first && $r['has_more'] && $r['next_after'] > $after) {
                continue;
            }
            if (!$r['has_more'] || $r['next_after'] <= $after) {
                break;
            }
        }
        return $sent;
    }

    public function forwardInbound(int $limit = 20): int
    {
        if ($this->sac === null) {
            return 0;
        }
        // do cliente (in) e do atendente (out com autor; não as respostas do SAC nem os textos automáticos sem autor)
        $rows = $this->db->all(
            "SELECT m.id, m.direction, m.type, m.body, m.media_name, c.helpdesk_ticket_id, u.name AS author
               FROM talk_messages m JOIN talk_conversations c ON c.id = m.conversation_id
               LEFT JOIN talk_users u ON u.id = m.author_user_id
              WHERE (m.direction = 'in' OR (m.direction = 'out' AND m.author_user_id IS NOT NULL AND m.type NOT IN ('sac_reply', 'rating_ask')))
                AND m.sac_forwarded_at IS NULL AND c.helpdesk_ticket_id IS NOT NULL
                AND m.id > COALESCE(c.helpdesk_from_message_id, 0)
                AND m.created_at >= NOW() - INTERVAL " . self::FORWARD_WINDOW_HOURS . " HOUR
              ORDER BY m.id LIMIT " . (int) $limit
        );
        $done = 0;
        foreach ($rows as $m) {
            $text = self::inboundText($m);
            try {
                if ($text !== '') {
                    $staff = $m['direction'] === 'out';
                    $this->sac->post((int) $m['helpdesk_ticket_id'], 'tlk-msg-' . $m['id'], $staff ? self::unsign($text) : $text,
                        $staff ? 'staff' : 'customer', $staff ? trim((string) preg_replace('/\s*\(.*\)$/', '', (string) $m['author'])) : null);
                }
            } catch (\Throwable $e) {
                $this->log('mensagem ' . $m['id'] . ' para o SAC: ' . $e->getMessage());
                break; // mantém a ordem: tenta de novo na próxima volta a partir desta
            }
            // 404 (chamado fora do alcance do Talk) também marca: não adianta tentar de novo
            $this->db->run('UPDATE talk_messages SET sac_forwarded_at = NOW() WHERE id = ?', [$m['id']]);
            $done++;
        }
        return $done;
    }

    /** Texto que vai ao chamado: arquivo vira a indicação do tipo (o arquivo fica no Talk). */
    public static function inboundText(array $m): string
    {
        $body = trim((string) ($m['body'] ?? ''));
        $kind = [
            'image' => 'imagem', 'audio' => 'áudio', 'video' => 'vídeo', 'document' => 'documento', 'sticker' => 'figurinha',
            'location' => 'localização', 'contact' => 'contato',
        ][(string) ($m['type'] ?? 'text')] ?? null;
        if ($kind === null) {
            return $body;
        }
        $name = (string) ($m['type'] ?? '') === 'document' ? trim((string) ($m['media_name'] ?? '')) : '';
        $tag = "[{$kind} pelo WhatsApp" . ($name !== '' ? ": {$name}" : '') . ' (está no Connect Talk)]';
        return $body !== '' && $body !== $name ? "{$tag}\n{$body}" : $tag;
    }

    /** Tira a assinatura "*Ana:*" do começo da resposta do atendente (o nome já vai à parte). */
    public static function unsign(string $text): string
    {
        return trim((string) preg_replace('/^\*[^*\n]{1,80}:\*\n/u', '', $text));
    }

    /** Texto que o cliente recebe no WhatsApp. */
    public static function replyText(array $item, string $ticketNumber, ?string $url): string
    {
        $text = '*' . $item['author'] . ' · SAC ' . $ticketNumber . ":*\n" . $item['body'];
        if ($item['attachments'] > 0) {
            $files = $item['attachments'] === 1 ? '1 anexo' : $item['attachments'] . ' anexos';
            $text .= "\n\n📎 {$files} no chamado" . ($url ? ": {$url}" : '.');
        }
        return trim($text);
    }

    private function deliver(array $item): bool
    {
        if ($item['body'] === '' && $item['attachments'] === 0) {
            return false;
        }
        return (bool) $this->db->transaction(function () use ($item): bool {
            if ($this->db->one('SELECT id FROM talk_messages WHERE sac_message_id = ?', [$item['id']])) {
                return false; // já mandada
            }
            $ticketConv = $this->db->one('SELECT * FROM talk_conversations WHERE helpdesk_ticket_id = ? ORDER BY id DESC LIMIT 1', [$item['ticket_id']]);
            if ($ticketConv === null) {
                return false; // chamado de outro Talk (ou apagado daqui)
            }
            $phone = (string) ($this->db->one('SELECT phone FROM talk_contacts WHERE id = ?', [$ticketConv['contact_id']])['phone'] ?? '');
            if ($phone === '' || Phone::isTest($phone)) {
                return false;
            }
            // a conversa aberta da pessoa naquele número, se houver; senão a do chamado
            $conv = $this->db->one(
                "SELECT * FROM talk_conversations WHERE contact_id = ? AND channel_id = ? AND status <> 'closed' ORDER BY id DESC LIMIT 1",
                [$ticketConv['contact_id'], $ticketConv['channel_id']]
            ) ?? $ticketConv;
            $msgId = $this->conversations->queueOutbound(
                $conv,
                self::replyText($item, ConversationService::ticketNumber($ticketConv), $ticketConv['helpdesk_url'] ?: null),
                null,
                'sac_reply'
            );
            $this->db->run('UPDATE talk_messages SET sac_message_id = ? WHERE id = ?', [$item['id'], $msgId]);
            if ((int) $conv['id'] !== (int) $ticketConv['id'] && $conv['helpdesk_ticket_id'] === null) {
                // a conversa aberta passa a acompanhar o chamado: a resposta do cliente vai ao SAC
                ConversationService::linkTicket($this->db, (int) $conv['id'], $ticketConv, $msgId);
            }
            if ($conv['status'] !== 'closed') {
                $this->db->run('UPDATE talk_conversations SET unread = unread + 1 WHERE id = ?', [$conv['id']]);
            }
            return true;
        });
    }

    private function cursor(): int
    {
        return (int) ($this->db->one('SELECT value FROM talk_settings WHERE name = ?', [self::CURSOR])['value'] ?? 0);
    }

    private function log(string $m): void
    {
        $this->logger ? ($this->logger)($m) : error_log('[talk] ' . $m);
    }
}
