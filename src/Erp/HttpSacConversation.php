<?php
declare(strict_types=1);

namespace ConnectTalk\Erp;

use ConnectTalk\Contracts\SacConversation;

/** GET /talk/tickets?after= e POST /talk/tickets/{id}/messages do ERP (escopo tickets.write). */
final class HttpSacConversation implements SacConversation
{
    public function __construct(private ErpApi $api)
    {
    }

    public function replies(int $after): ?array
    {
        $r = $this->api->call('GET', '/talk/tickets?after=' . max(0, $after));
        if ($r['status'] === 404) {
            return null; // ERP antigo, sem o feed
        }
        $items = [];
        foreach ((array) ($r['data']['data'] ?? []) as $m) {
            if (!is_array($m) || empty($m['id']) || empty($m['ticket']['id'])) {
                continue;
            }
            $items[] = [
                'id' => (int) $m['id'],
                'ticket_id' => (int) $m['ticket']['id'],
                'author' => trim((string) ($m['author'] ?? '')) ?: 'Equipe Connect',
                'body' => trim((string) ($m['body'] ?? '')),
                'attachments' => (int) ($m['attachments'] ?? 0),
            ];
        }
        $meta = (array) ($r['data']['meta'] ?? []);
        $last = $items !== [] ? $items[count($items) - 1]['id'] : $after;
        return ['items' => $items, 'next_after' => max($after, (int) ($meta['next_after'] ?? $last)), 'has_more' => (bool) ($meta['has_more'] ?? false)];
    }

    public function post(int $ticketId, string $ref, string $text, string $from = 'customer', ?string $author = null): bool
    {
        $body = ['message' => $text, 'talk_message_id' => $ref];
        if ($from === 'staff') {
            $body += ['from' => 'staff', 'author' => (string) $author];
        }
        $r = $this->api->call('POST', "/talk/tickets/$ticketId/messages", $body);
        return $r['status'] !== 404;
    }
}
