<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Gateway\GatewayFactory;
use ConnectTalk\Http\HttpClient;
use ConnectTalk\Support\Db;

/**
 * Foto do perfil do WhatsApp de contatos e grupos (1.13.0). O worker pergunta à Evolution (poucos por vez), baixa a
 * imagem e guarda uma cópia em storage/media/fotos/ (c<id>.jpg para contato, g<id>.jpg para grupo). A tela mostra a
 * cópia por /media/foto/{contato|grupo}/{id}, com login; sem foto (ou escondida pela privacidade), fica a letra.
 * Cada um é conferido de novo a cada $refreshHours; se a Evolution falhar, tenta de novo em uma hora.
 */
final class ProfilePhotos
{
    public const MAX_BYTES = 1024 * 1024;
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    private const KINDS = ['contato' => ['talk_contacts', 'c'], 'grupo' => ['talk_groups', 'g'], 'membro' => ['talk_member_photos', 'm']];

    public function __construct(private Db $db, private GatewayFactory $gateways, private HttpClient $http, private string $root, private int $refreshHours = 24)
    {
        $this->refreshHours = max(2, $this->refreshHours);
    }

    /** Uma rodada do worker: até $limit grupos e $limit contatos, primeiro os nunca conferidos. @return int quantos conferiu */
    public function run(int $limit = 5): int
    {
        $done = 0;
        $groups = $this->db->all(
            "SELECT g.id, g.jid, g.channel_id FROM talk_groups g JOIN talk_channels ch ON ch.id = g.channel_id AND ch.status = 'active'
              WHERE g.photo_checked_at IS NULL OR g.photo_checked_at < NOW() - INTERVAL {$this->refreshHours} HOUR
              ORDER BY g.photo_checked_at IS NOT NULL, g.last_message_at DESC LIMIT " . (int) $limit
        );
        foreach ($groups as $g) {
            $this->refresh('grupo', (int) $g['id'], (string) $g['jid'], (int) $g['channel_id']);
            $done++;
        }
        // contato: qualquer número de QR Code acha a foto (a API oficial não entrega); só quem já conversou
        $channel = $this->db->one("SELECT id FROM talk_channels WHERE status = 'active' AND kind IN ('qrcode','lab') ORDER BY is_default DESC, id LIMIT 1");
        if ($channel) {
            $contacts = $this->db->all(
                "SELECT ct.id, ct.phone FROM talk_contacts ct
                  WHERE (ct.photo_checked_at IS NULL OR ct.photo_checked_at < NOW() - INTERVAL {$this->refreshHours} HOUR)
                    AND EXISTS (SELECT 1 FROM talk_conversations c WHERE c.contact_id = ct.id)
                  ORDER BY ct.photo_checked_at IS NOT NULL, ct.updated_at DESC LIMIT " . (int) $limit
            );
            foreach ($contacts as $c) {
                $this->refresh('contato', (int) $c['id'], (string) $c['phone'], (int) $channel['id']);
                $done++;
            }
        }
        // quem escreveu nos grupos nos últimos 30 dias (1.18.2): entra na lista e é conferido como os contatos
        $this->db->run(
            "INSERT IGNORE INTO talk_member_photos (jid, channel_id)
             SELECT m.sender_jid, MAX(g.channel_id) FROM talk_group_messages m JOIN talk_groups g ON g.id = m.group_id
              WHERE m.direction = 'in' AND m.sender_jid IS NOT NULL AND m.sender_jid <> '' AND m.created_at > NOW() - INTERVAL 30 DAY
                AND NOT EXISTS (SELECT 1 FROM talk_member_photos p WHERE p.jid = m.sender_jid)
              GROUP BY m.sender_jid LIMIT 200"
        );
        // e o próprio número da Connect (QR Code): é a foto dos balões que a Connect manda no grupo, como no WhatsApp
        $this->db->run(
            "INSERT IGNORE INTO talk_member_photos (jid, channel_id)
             SELECT CONCAT(phone, '@s.whatsapp.net'), id FROM talk_channels WHERE kind = 'qrcode' AND status = 'active' AND phone <> ''"
        );
        $members = $this->db->all(
            "SELECT p.id, p.jid, p.channel_id FROM talk_member_photos p JOIN talk_channels ch ON ch.id = p.channel_id AND ch.status = 'active'
              WHERE p.photo_checked_at IS NULL OR p.photo_checked_at < NOW() - INTERVAL {$this->refreshHours} HOUR
              ORDER BY p.photo_checked_at IS NOT NULL, p.id DESC LIMIT " . (int) $limit
        );
        foreach ($members as $m) {
            $this->refresh('membro', (int) $m['id'], (string) $m['jid'], (int) $m['channel_id']);
            $done++;
        }
        return $done;
    }

    /** Pergunta a foto de um contato ou grupo e guarda a cópia (ou apaga, se a pessoa tirou a foto). */
    public function refresh(string $kind, int $id, string $jidOrPhone, int $channelId): void
    {
        [$table, $prefix] = self::KINDS[$kind];
        try {
            $gw = $this->gateways->photosFor($channelId);
            $url = null;
            foreach ($kind === 'contato' ? self::jids($jidOrPhone) : [$jidOrPhone] as $jid) {
                if (($url = $gw?->profilePictureUrl($jid)) !== null) {
                    break;
                }
            }
            $bytes = null;
            if ($url !== null) {
                $r = $this->http->request('GET', $url);
                if ($r['status'] >= 300) {
                    throw new \RuntimeException("download HTTP {$r['status']}");
                }
                $bytes = $r['body'];
            }
        } catch (\Throwable $e) {
            error_log("[talk] foto do perfil ($kind $id): " . $e->getMessage());
            // falha passageira (motor fora do ar, link vencido): tenta de novo em uma hora, sem apagar a foto que já tem
            $this->db->run("UPDATE $table SET photo_checked_at = NOW() - INTERVAL " . ($this->refreshHours - 1) . ' HOUR WHERE id = ?', [$id]);
            return;
        }
        $row = $this->db->one("SELECT photo_path FROM $table WHERE id = ?", [$id]);
        $old = $row['photo_path'] ?? null;
        $mime = $bytes !== null && $bytes !== '' && strlen($bytes) <= self::MAX_BYTES ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : null;
        if (!isset(self::TYPES[(string) $mime])) {
            if ($bytes !== null) {
                error_log("[talk] foto do perfil ($kind $id): arquivo recusado (" . ($mime ?: 'grande demais ou vazio') . ')');
            }
            if ($old !== null) {
                @unlink($this->root . '/' . $old);
            }
            $this->db->run("UPDATE $table SET photo_path = NULL, photo_at = NULL, photo_checked_at = NOW() WHERE id = ?", [$id]);
            return;
        }
        $rel = 'media/fotos/' . $prefix . $id . '.' . self::TYPES[$mime];
        $abs = $this->root . '/' . $rel;
        if ($old === $rel && is_file($abs) && hash_file('sha256', $abs) === hash('sha256', $bytes)) {
            $this->db->run("UPDATE $table SET photo_checked_at = NOW() WHERE id = ?", [$id]); // mesma foto: o navegador segue com a dele
            return;
        }
        if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0775, true) && !is_dir(dirname($abs))) {
            error_log('[talk] foto do perfil: não consegui criar ' . dirname($abs));
            return;
        }
        $tmp = $abs . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $bytes);
        rename($tmp, $abs);
        if ($old !== null && $old !== $rel) {
            @unlink($this->root . '/' . $old);
        }
        $this->db->run("UPDATE $table SET photo_path = ?, photo_at = NOW(), photo_checked_at = NOW() WHERE id = ?", [$rel, $id]);
    }

    /**
     * Como perguntar a foto de um contato. Vai o JID inteiro (numero@s.whatsapp.net): só com o número, a Evolution
     * "arruma" o celular brasileiro (tira ou põe o 9º dígito conforme o DDD) e pergunta por outra conta, que volta
     * sem foto. Celular com 9 também tenta sem o 9, como muitos aparecem no WhatsApp. LID (@lid) vai como está.
     * @return list<string>
     */
    public static function jids(string $phone): array
    {
        if (str_contains($phone, '@')) {
            return [$phone];
        }
        $d = preg_replace('/\D/', '', $phone) ?? '';
        $out = [$d . '@s.whatsapp.net'];
        if (preg_match('/^55(\d{2})9(\d{8})$/', $d, $m)) {
            $out[] = '55' . $m[1] . $m[2] . '@s.whatsapp.net';
        } elseif (preg_match('/^55(\d{2})([6-9]\d{7})$/', $d, $m)) {
            $out[] = '55' . $m[1] . '9' . $m[2] . '@s.whatsapp.net';
        }
        return $out;
    }

    /** Arquivo da foto para servir. @return array{0:string, 1:string} [caminho absoluto, mime] */
    public function file(string $kind, int $id): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new DomainError('Foto não encontrada.', 404);
        }
        [$table, $prefix] = self::KINDS[$kind];
        $rel = (string) ($this->db->one("SELECT photo_path FROM $table WHERE id = ?", [$id])['photo_path'] ?? '');
        if (!preg_match('#^media/fotos/' . $prefix . $id . '\.(jpg|png|webp)$#', $rel, $m) || !is_file($abs = $this->root . '/' . $rel)) {
            throw new DomainError('Foto não encontrada.', 404);
        }
        return [$abs, (string) array_search($m[1], self::TYPES, true)];
    }
}
