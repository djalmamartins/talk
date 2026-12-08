<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Erp\ErpApi;
use ConnectTalk\Erp\ErpError;
use ConnectTalk\Support\Db;
use ConnectTalk\Support\Phone;

/**
 * Boletos do mês agendados no Connect ERP (ADR 0010 do Talk, ADR 0805 do ERP). O ERP decide quem recebe e quando; o
 * Talk só envia pelo número da API oficial e conta o resultado.
 *
 * - run() (worker, a cada BOLETOS_SYNC_SECONDS): pede ao ERP os envios que chegaram na hora (POST
 *   /talk/billing-dispatches/claim), cria um "envio em massa" (kind = boletos) para cada agendamento novo e devolve ao
 *   ERP a situação de cada boleto (POST /talk/billing-dispatches/{id}/results), com finished quando o envio termina.
 * - Modelo fixo da Meta (BOLETOS_MODELO, padrão boleto_mensal, categoria UTILITY): PDF no cabeçalho, variáveis
 *   {{1}} primeiro nome, {{2}} condomínio, {{3}} unidade, {{4}} mês (MM/AAAA), {{5}} valor (1.234,56) e {{6}} vencimento
 *   (DD/MM/AAAA), e botão "Ver boleto" com URL dinâmica …/boleto/{{1}}. Modelo com menos variáveis usa as primeiras.
 * - Quem pediu SAIR ou está bloqueado no Talk não recebe ("não enviado" com o motivo no ERP).
 * - Envio, pausa e cancelamento ficam na tela Envio em massa, como os outros envios; o ritmo é o da campanha
 *   (BOLETOS_POR_MINUTO) dentro do limite da Meta (BulkLimits).
 */
final class BoletosDoErp
{
    public const KIND = 'boletos';

    public function __construct(
        private Db $db,
        private ?ErpApi $erp,
        private bool $enabled,
        private string $templateName = 'boleto_mensal',
        private string $sectorName = 'Financeiro',
        private int $perMinute = 40,
    ) {
    }

    public function enabled(): bool
    {
        return $this->enabled && $this->erp !== null;
    }

    /** @return array{imported:int, reported:int} */
    public function run(): array
    {
        if (!$this->enabled()) {
            return ['imported' => 0, 'reported' => 0];
        }
        $imported = 0;
        $r = $this->erp->call('POST', '/talk/billing-dispatches/claim', []);
        foreach (is_array($r['data']['data'] ?? null) ? $r['data']['data'] : [] as $d) {
            if (is_array($d) && $this->import($d)) {
                $imported++;
            }
        }
        return ['imported' => $imported, 'reported' => $this->report()];
    }

    /**
     * Número que envia os boletos: o escolhido na tela Conexão WhatsApp (talk_settings.boletos_channel), se ainda for
     * da API oficial, ativo e de envio em massa; senão, o primeiro número oficial de envio em massa (como antes).
     * @return array{id:int|string}|null
     */
    public static function channel(Db $db): ?array
    {
        $chosen = $db->one("SELECT value FROM talk_settings WHERE name = 'boletos_channel'");
        $id = $chosen ? (int) json_decode((string) $chosen['value'], true) : 0;
        $usable = "kind = 'official' AND status = 'active' AND purpose IN ('bulk','both')";
        return ($id > 0 ? $db->one("SELECT id FROM talk_channels WHERE id = ? AND $usable", [$id]) : null)
            ?? $db->one("SELECT id FROM talk_channels WHERE $usable ORDER BY purpose = 'bulk' DESC, id LIMIT 1");
    }

    /** Valores das variáveis do modelo (regra pura). @return list<string> */
    public static function params(array $item): array
    {
        $cents = (int) ($item['amount_cents'] ?? 0);
        $competence = (string) ($item['competence'] ?? '');
        $due = (string) ($item['due_on'] ?? '');
        return [
            (string) (($item['first_name'] ?? '') ?: 'tudo bem'),
            (string) ($item['condominium'] ?? ''),
            (string) ($item['unit'] ?? ''),
            preg_match('/^(\d{4})-(\d{2})$/', $competence, $m) ? $m[2] . '/' . $m[1] : $competence,
            number_format($cents / 100, 2, ',', '.'),
            preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $due, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : $due,
        ];
    }

    /** Nome do PDF no WhatsApp: boleto-2026-12-a-101.pdf (regra pura). */
    public static function fileName(array $item): string
    {
        $unit = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) ($item['unit'] ?? '')) ?: ''), '-'));
        return 'boleto-' . preg_replace('/[^0-9-]/', '', (string) ($item['competence'] ?? '')) . ($unit !== '' ? '-' . $unit : '') . '.pdf';
    }

    /** Cria o envio de um agendamento do ERP (uma vez só por agendamento). */
    private function import(array $d): bool
    {
        $dispatchId = (int) ($d['id'] ?? 0);
        if ($dispatchId <= 0 || $this->db->one('SELECT id FROM talk_campaigns WHERE erp_dispatch_id = ?', [$dispatchId])) {
            return false;
        }
        $channel = self::channel($this->db);
        $tpl = $channel ? $this->db->one("SELECT id, variables FROM talk_templates WHERE channel_id = ? AND name = ? AND status = 'APPROVED' ORDER BY language = 'pt_BR' DESC LIMIT 1",
            [$channel['id'], $this->templateName]) : null;
        $sector = $this->db->one('SELECT id FROM talk_sectors WHERE name = ? AND active = 1', [$this->sectorName])
            ?? $this->db->one('SELECT id FROM talk_sectors WHERE active = 1 ORDER BY id LIMIT 1');
        if (!$channel || !$tpl || !$sector) {
            // sem número oficial ou sem o modelo aprovado: não importa e avisa; o ERP continua com o envio "enviando"
            error_log('[talk] boletos do ERP: falta ' . (!$channel ? 'o número da API oficial (envio em massa)' : (!$tpl ? "o modelo aprovado {$this->templateName} (Buscar modelos)" : 'um setor ativo')));
            return false;
        }
        $vars = (int) $tpl['variables'];
        $competence = (string) ($d['competence'] ?? '');
        $name = 'Boletos ' . (preg_match('/^(\d{4})-(\d{2})$/', $competence, $m) ? $m[2] . '/' . $m[1] : $competence) . ' · ' . mb_substr((string) ($d['condominium'] ?? ''), 0, 80);
        $this->db->transaction(function () use ($d, $dispatchId, $channel, $tpl, $sector, $vars, $name): void {
            $campaign = $this->db->insert('talk_campaigns', [
                'name' => mb_substr($name, 0, 120), 'kind' => self::KIND, 'erp_dispatch_id' => $dispatchId, 'channel_id' => (int) $channel['id'],
                'template_id' => (int) $tpl['id'], 'sector_id' => (int) $sector['id'], 'var_map' => '{}',
                'audience' => json_encode(['type' => 'erp', 'dispatch_id' => $dispatchId]), 'status' => 'running', 'per_minute' => max(1, min(600, $this->perMinute)),
                'created_by' => 0, 'started_at' => date('Y-m-d H:i:s'),
            ]);
            foreach (is_array($d['items'] ?? null) ? $d['items'] : [] as $item) {
                $phone = Phone::normalize((string) ($item['phone'] ?? ''));
                $contact = $phone !== '' ? $this->db->one('SELECT id, blocked_at, opt_out_at FROM talk_contacts WHERE phone = ?', [$phone]) : null;
                $skip = $phone === '' || !preg_match('/^55\d{10,11}$/', $phone) ? 'telefone inválido'
                    : ($contact && $contact['blocked_at'] !== null ? 'bloqueado' : ($contact && $contact['opt_out_at'] !== null ? 'pediu para sair' : null));
                $this->db->insert('talk_campaign_recipients', [
                    'campaign_id' => $campaign, 'contact_id' => $contact['id'] ?? null, 'phone' => $phone !== '' ? $phone : '0',
                    'name' => mb_substr((string) ($item['name'] ?? ''), 0, 150) ?: null,
                    'params' => json_encode(array_slice(self::params($item), 0, $vars), JSON_UNESCAPED_UNICODE),
                    'status' => $skip === null ? 'queued' : 'skipped', 'skip_reason' => $skip, 'erp_item_id' => (int) ($item['id'] ?? 0),
                    'extra' => json_encode(['link_token' => $item['link_token'] ?? null, 'filename' => self::fileName($item)]),
                ]);
            }
            if (!$this->db->one("SELECT id FROM talk_campaign_recipients WHERE campaign_id = ? AND status = 'queued' LIMIT 1", [$campaign])) {
                $this->db->run("UPDATE talk_campaigns SET status = 'done', finished_at = NOW() WHERE id = ?", [$campaign]);
            }
        });
        return true;
    }

    /** Conta ao ERP o que mudou; envio encerrado (concluído ou cancelado) e todo contado = finished. */
    private function report(): int
    {
        $reported = 0;
        foreach ($this->db->all("SELECT id, erp_dispatch_id, status, erp_finished_at FROM talk_campaigns
                                  WHERE kind = ? AND erp_dispatch_id IS NOT NULL AND (erp_finished_at IS NULL OR erp_finished_at > NOW() - INTERVAL 3 DAY)", [self::KIND]) as $c) {
            $rows = $this->db->all("SELECT id, erp_item_id, status, skip_reason, error FROM talk_campaign_recipients
                WHERE campaign_id = ? AND erp_item_id IS NOT NULL AND status IN ('sent','delivered','read','failed','skipped') AND (erp_reported IS NULL OR erp_reported <> status)
                ORDER BY id LIMIT 500", [$c['id']]);
            $ended = in_array($c['status'], ['done', 'canceled'], true);
            $finish = $ended && $c['erp_finished_at'] === null && count($rows) < 500;
            if ($rows === [] && !$finish) {
                continue;
            }
            $items = array_map(static fn (array $r): array => ['id' => (int) $r['erp_item_id'], 'status' => $r['status']]
                + (in_array($r['status'], ['failed', 'skipped'], true) ? ['reason' => mb_substr((string) ($r['skip_reason'] ?? $r['error'] ?? ''), 0, 120)] : []), $rows);
            try {
                $res = $this->erp->call('POST', '/talk/billing-dispatches/' . (int) $c['erp_dispatch_id'] . '/results', ['items' => $items, 'finished' => $finish]);
            } catch (ErpError $e) {
                error_log('[talk] resultado dos boletos não foi ao ERP: ' . $e->getMessage());
                continue;
            }
            if ($res['status'] === 404) {
                // o ERP não reconhece mais o envio (fora do escopo do token): para de tentar
                $this->db->run('UPDATE talk_campaigns SET erp_finished_at = NOW() - INTERVAL 4 DAY WHERE id = ?', [$c['id']]);
                continue;
            }
            foreach ($rows as $r) {
                $this->db->run('UPDATE talk_campaign_recipients SET erp_reported = ? WHERE id = ?', [$r['status'], $r['id']]);
            }
            if ($finish) {
                $this->db->run('UPDATE talk_campaigns SET erp_finished_at = NOW() WHERE id = ?', [$c['id']]);
            }
            $reported += count($rows);
        }
        return $reported;
    }
}
