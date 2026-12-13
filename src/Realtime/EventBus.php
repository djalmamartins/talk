<?php
declare(strict_types=1);

namespace ConnectTalk\Realtime;

use ConnectTalk\Support\Db;

/**
 * Publica eventos para as telas. Hoje grava em talk_events e o endpoint SSE lê.
 * Se um dia trocar por Centrifugo, só esta classe muda.
 */
class EventBus
{
    public function __construct(private Db $db)
    {
    }

    public function publish(string $type, ?int $conversationId, ?int $sectorId, ?int $userId, array $payload = []): int
    {
        return $this->db->insert('talk_events', [
            'type' => $type,
            'conversation_id' => $conversationId,
            'sector_id' => $sectorId,
            'user_id' => $userId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Apaga eventos velhos (1.18.4): o tempo real só lê os recentes, e sem limpeza a tabela crescia para sempre no SSD
     * do Pi. Apaga em lotes para não travar a tabela. Os ids continuam subindo (o MariaDB guarda o AUTO_INCREMENT).
     * Devolve quantos apagou.
     */
    public function purge(int $days = 7, int $batch = 5000): int
    {
        $total = 0;
        do {
            $n = $this->db->run(
                'DELETE FROM talk_events WHERE created_at < NOW() - INTERVAL ' . max(1, $days) . ' DAY ORDER BY id LIMIT ' . max(1, $batch)
            )->rowCount();
            $total += $n;
        } while ($n >= $batch);
        return $total;
    }
}
