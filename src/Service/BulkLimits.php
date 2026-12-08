<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Gateway\CloudApiGateway;
use ConnectTalk\Gateway\GatewayFactory;
use ConnectTalk\Gateway\TestNumberGuard;
use ConnectTalk\Support\Db;

/**
 * Quanto o número da API oficial ainda pode mandar agora (ADR 0010). Não é para "escapar" de nada: é obedecer ao limite
 * que a própria Meta dá ao número e parar quando a qualidade cai, para o número não ser restringido.
 *
 * - Limite: pessoas diferentes por 24 h (250, 1.000/2.000, 10.000, 100.000 ou sem limite), lido da Meta a cada
 *   CACHE_SECONDS; sem resposta, BULK_DAILY_LIMIT (padrão 250). Usa só MARGIN do limite, para sobrar para o dia a dia.
 * - Qualidade: RED (baixa) pausa os envios em massa do número, com o motivo, até alguém retomar.
 * - Conta quem recebeu nas últimas 24 h em todos os envios do número (enviado, entregue ou lido).
 */
final class BulkLimits
{
    public const CACHE_SECONDS = 600;
    public const MARGIN = 0.95;

    public function __construct(private Db $db, private GatewayFactory $gateways, private int $fallbackLimit = 250)
    {
    }

    /** @return array{quality:string, limit:?int, remaining:?int, sent_24h:int} remaining null = sem limite */
    public function allowance(int $channelId): array
    {
        $info = $this->info($channelId);
        $sent = (int) ($this->db->one(
            "SELECT COUNT(DISTINCT r.phone) AS n FROM talk_campaign_recipients r JOIN talk_campaigns c ON c.id = r.campaign_id
              WHERE c.channel_id = ? AND r.status IN ('sent','delivered','read') AND r.sent_at >= NOW() - INTERVAL 24 HOUR",
            [$channelId]
        )['n'] ?? 0);
        $remaining = $info['limit'] === null ? null : max(0, (int) floor($info['limit'] * self::MARGIN) - $sent);
        return ['quality' => $info['quality'], 'limit' => $info['limit'], 'remaining' => $remaining, 'sent_24h' => $sent];
    }

    /** @return array{quality:string, limit:?int} */
    private function info(int $channelId): array
    {
        $key = 'bulk_limits_' . $channelId;
        $row = $this->db->one('SELECT value, TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age FROM talk_settings WHERE name = ?', [$key]);
        if ($row && (int) $row['age'] < self::CACHE_SECONDS) {
            $v = json_decode((string) $row['value'], true) ?: [];
            return ['quality' => (string) ($v['quality'] ?? 'UNKNOWN'), 'limit' => array_key_exists('limit', $v) ? ($v['limit'] === null ? null : (int) $v['limit']) : $this->fallbackLimit];
        }
        $info = ['quality' => 'UNKNOWN', 'limit' => $this->fallbackLimit];
        try {
            $gw = $this->gateways->forChannel($channelId);
            $gw = $gw instanceof TestNumberGuard ? $gw->inner() : $gw;
            if ($gw instanceof CloudApiGateway) {
                $l = $gw->limits();
                $info = ['quality' => $l['quality'], 'limit' => $l['limit']];
            }
        } catch (\Throwable $e) {
            error_log('[talk] limite da Meta indisponível: ' . $e->getMessage());
        }
        // "at" muda o valor a cada consulta: sem isso o updated_at não anda quando nada mudou e a Meta seria consultada sempre
        $this->db->run('INSERT INTO talk_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$key, json_encode($info + ['at' => microtime(true)])]);
        return $info;
    }
}
