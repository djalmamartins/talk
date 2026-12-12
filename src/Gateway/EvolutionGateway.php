<?php
declare(strict_types=1);

namespace ConnectTalk\Gateway;

use ConnectTalk\Domain\GroupMessage;
use ConnectTalk\Domain\GroupPollVote;
use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Domain\SendResult;
use ConnectTalk\Domain\StatusUpdate;
use ConnectTalk\Http\HttpClient;

/**
 * Canal por QR Code via Evolution API (v2), que roda em um container ao lado.
 * config: base_url, instance, api_key, webhook_secret
 */
final class EvolutionGateway implements WhatsAppGateway, GroupMessenger, ProfilePictures
{
    /** @param ?\Closure $sleep pausa entre as tentativas de pegar o QR (nos testes, nenhuma) */
    public function __construct(private array $config, private HttpClient $http, private int $qrWaitSeconds = 10, private ?\Closure $sleep = null)
    {
    }

    private function url(string $action): string
    {
        return rtrim((string) $this->config['base_url'], '/') . "/message/{$action}/" . rawurlencode((string) $this->config['instance']);
    }

    public function sendText(string $toPhone, string $text): SendResult
    {
        $r = $this->http->postJson($this->url('sendText'), ['number' => $toPhone, 'text' => $text], ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        $id = $data['key']['id'] ?? null;
        if ($r['status'] >= 300 || !$id) {
            throw new GatewayException('Evolution: ' . ($data['response']['message'][0] ?? $data['message'] ?? "HTTP {$r['status']}"));
        }
        return new SendResult((string) $id);
    }

    public function sendMedia(string $toPhone, string $type, string $filePath, string $mime, string $fileName, ?string $caption): SendResult
    {
        $b64 = base64_encode((string) file_get_contents($filePath));
        $r = $type === 'audio'
            ? $this->http->postJson($this->url('sendWhatsAppAudio'), ['number' => $toPhone, 'audio' => $b64], ['apikey' => (string) $this->config['api_key']])
            : $this->http->postJson($this->url('sendMedia'), array_filter([
                'number' => $toPhone, 'mediatype' => $type, 'mimetype' => $mime, 'media' => $b64,
                'fileName' => $fileName, 'caption' => $caption,
            ], fn ($v) => $v !== null && $v !== ''), ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        $id = $data['key']['id'] ?? null;
        if ($r['status'] >= 300 || !$id) {
            throw new GatewayException('Evolution: ' . ($data['response']['message'][0] ?? $data['message'] ?? "HTTP {$r['status']}"));
        }
        return new SendResult((string) $id);
    }

    /**
     * A Evolution só acha a mensagem pelo id se guardar as mensagens no banco dela (DATABASE_SAVE_DATA_NEW_MESSAGE),
     * o que a nossa instalação não faz. Por isso mandamos a mensagem inteira que chegou no webhook ($source: key +
     * message, com a URL e a chave de decifrar): ela baixa e decifra direto do WhatsApp. Só o id fica de reserva.
     */
    public function downloadMedia(string $ref, ?array $source = null): array
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/chat/getBase64FromMediaMessage/' . rawurlencode((string) $this->config['instance']);
        $message = !empty($source['message']) && is_array($source['message']) ? $source + ['key' => ['id' => $ref]] : ['key' => ['id' => $ref]];
        $r = $this->http->postJson($url, ['message' => $message, 'convertToMp4' => false], ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        $bytes = isset($data['base64']) ? base64_decode((string) $data['base64'], true) : false;
        if ($r['status'] >= 300 || $bytes === false || $bytes === '') {
            throw new GatewayException("Evolution: mídia indisponível (HTTP {$r['status']})");
        }
        return ['bytes' => $bytes, 'mime' => $data['mimetype'] ?? null];
    }

    private function instanceUrl(string $path): string
    {
        return rtrim((string) $this->config['base_url'], '/') . "/$path/" . rawurlencode((string) $this->config['instance']);
    }

    public function connect(?string $webhookUrl = null, ?string $secret = null): array
    {
        $key = ['apikey' => (string) $this->config['api_key']];
        $warn = null;
        $createdQr = null;
        // número novo: a instância ainda não existe na Evolution; cria (a chave global permite)
        $probe = $this->http->request('GET', $this->instanceUrl('instance/connectionState'), null, $key);
        if ($probe['status'] === 404) {
            $c = $this->http->postJson(rtrim((string) $this->config['base_url'], '/') . '/instance/create', array_filter([
                'instanceName' => (string) $this->config['instance'],
                'integration' => 'WHATSAPP-BAILEYS',
                'qrcode' => true,
                'number' => $this->config['phone'] ?? null,
            ], fn ($v) => $v !== null), $key);
            $data = json_decode($c['body'], true) ?: [];
            if ($c['status'] >= 300) {
                throw new GatewayException('Evolution: não criou a instância (' . ($data['response']['message'][0] ?? $data['message'] ?? "HTTP {$c['status']}") . ')');
            }
            $createdQr = $data['qrcode']['base64'] ?? null;
        }
        if ($webhookUrl !== null) {
            // Evolution v2: webhook da instância com o segredo no cabeçalho (conferido em verifyWebhook)
            $w = $this->http->postJson($this->instanceUrl('webhook/set'), ['webhook' => [
                'enabled' => true, 'url' => $webhookUrl, 'byEvents' => false, 'base64' => false,
                'headers' => ['X-Talk-Secret' => (string) ($secret ?? $this->config['webhook_secret'] ?? '')],
                'events' => ['MESSAGES_UPSERT', 'MESSAGES_UPDATE', 'CONNECTION_UPDATE'],
            ]], $key);
            if ($w['status'] >= 300) {
                $warn = "webhook não configurado (HTTP {$w['status']}); configure na Evolution";
            }
        }
        if ($createdQr !== null) {
            return ['state' => 'connecting', 'qr' => $this->dataUrl($createdQr), 'detail' => $warn];
        }
        $state = $this->connectionState();
        if ($state['state'] === 'connected') {
            return $state + ['detail' => $warn];
        }
        // a Evolution gera o QR alguns segundos depois de abrir a sessão com o WhatsApp:
        // enquanto responde {"count":0}, espera e pergunta de novo (como o Atendechat, que aguarda o evento do QR)
        for ($try = 0; ; $try++) {
            $r = $this->http->request('GET', $this->instanceUrl('instance/connect'), null, $key);
            $data = json_decode($r['body'], true) ?: [];
            if ($r['status'] >= 300) {
                throw new GatewayException('Evolution: ' . ($data['response']['message'][0] ?? $data['message'] ?? "HTTP {$r['status']}"));
            }
            $qr = $data['base64'] ?? null;
            if ($qr || ($data['instance']['state'] ?? null) === 'open' || $try >= $this->qrWaitSeconds) {
                break;
            }
            ($this->sleep ?? static fn () => sleep(1))();
        }
        if (!$qr && ($data['instance']['state'] ?? null) === 'open') {
            return ['state' => 'connected', 'qr' => null, 'detail' => $warn];
        }
        if (!$qr) {
            throw new GatewayException('o WhatsApp não mandou o QR Code a tempo. Confira se o servidor tem internet e clique em "Gerar novo QR Code".');
        }
        return ['state' => 'connecting', 'qr' => $this->dataUrl($qr), 'detail' => $warn];
    }

    private function dataUrl(string $b64): string
    {
        return str_starts_with($b64, 'data:image/') ? $b64 : 'data:image/png;base64,' . $b64;
    }

    public function connectionState(): array
    {
        $r = $this->http->request('GET', $this->instanceUrl('instance/connectionState'), null, ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        if ($r['status'] >= 300) {
            return ['state' => 'disconnected', 'detail' => $data['response']['message'][0] ?? "HTTP {$r['status']}"];
        }
        $s = strtolower((string) ($data['instance']['state'] ?? $data['state'] ?? ''));
        return ['state' => match ($s) { 'open' => 'connected', 'connecting' => 'connecting', default => 'disconnected' }];
    }

    public function logout(): void
    {
        $this->http->request('DELETE', $this->instanceUrl('instance/logout'), null, ['apikey' => (string) $this->config['api_key']]);
    }

    public function sendTyping(string $toPhone, int $seconds, ?string $replyToProviderId = null): void
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/chat/sendPresence/' . rawurlencode((string) $this->config['instance']);
        $this->http->postJson($url, ['number' => $toPhone, 'presence' => 'composing', 'delay' => $seconds * 1000], ['apikey' => (string) $this->config['api_key']]);
    }

    public function sendTemplate(string $toPhone, string $template, string $language, array $params, string $fallbackText, array $extra = []): SendResult
    {
        // QR Code não tem modelos: envia o texto já montado
        return $this->sendText($toPhone, $fallbackText);
    }

    /** A Evolution não assina o corpo: usamos um segredo na URL/cabeçalho do webhook. */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $given = (string) ($headers['x-talk-secret'] ?? '');
        return $given !== '' && hash_equals((string) $this->config['webhook_secret'], $given);
    }

    public function parseWebhook(string $rawBody): array
    {
        $data = json_decode($rawBody, true) ?: [];
        $event = strtolower(str_replace('_', '.', (string) ($data['event'] ?? '')));
        $items = $data['data'] ?? [];
        if (isset($items['key']) || isset($items['keyId'])) {
            $items = [$items];
        }
        $out = [];
        foreach ($items as $d) {
            if ($event === 'messages.upsert') {
                $key = $d['key'] ?? [];
                $jid = (string) ($key['remoteJid'] ?? '');
                if (str_ends_with($jid, '@g.us')) {
                    // grupo: vai para a tela Grupos, nunca para a fila (1.12.0); as nossas também, para mostrar o que
                    // a Connect respondeu pelo celular
                    if (!empty($key['id'])) {
                        $out[] = self::groupMessage($jid, $key, $d);
                    }
                    continue;
                }
                if (($key['fromMe'] ?? false) || $jid === 'status@broadcast') {
                    continue; // ignora enviadas por nós e status
                }
                // WhatsApp novo: o remetente pode vir como "LID" (um código interno, não o telefone).
                // O telefone de verdade vem ao lado, em remoteJidAlt (Evolution 2.3) ou senderPn (versões anteriores).
                if (str_ends_with($jid, '@lid')) {
                    foreach (['remoteJidAlt', 'senderPn', 'participantAlt', 'participantPn'] as $alt) {
                        if (!empty($key[$alt]) && str_contains((string) $key[$alt], '@s.whatsapp.net')) {
                            $jid = (string) $key[$alt];
                            break;
                        }
                    }
                }
                $raw = is_array($d['message'] ?? null) ? $d['message'] : [];
                $msg = self::unwrap($raw);
                [$type, $body, $mime] = match (true) {
                    isset($msg['conversation']) => ['text', $msg['conversation'], null],
                    isset($msg['extendedTextMessage']) => ['text', $msg['extendedTextMessage']['text'] ?? null, null],
                    isset($msg['imageMessage']) => ['image', $msg['imageMessage']['caption'] ?? null, $msg['imageMessage']['mimetype'] ?? null],
                    isset($msg['audioMessage']) => ['audio', null, $msg['audioMessage']['mimetype'] ?? null],
                    isset($msg['stickerMessage']) => ['image', null, $msg['stickerMessage']['mimetype'] ?? 'image/webp'],
                    isset($msg['ptvMessage']) => ['video', null, $msg['ptvMessage']['mimetype'] ?? null],
                    isset($msg['videoMessage']) => ['video', $msg['videoMessage']['caption'] ?? null, $msg['videoMessage']['mimetype'] ?? null],
                    isset($msg['documentMessage']) => ['document', $msg['documentMessage']['fileName'] ?? null, $msg['documentMessage']['mimetype'] ?? null],
                    isset($msg['contactMessage']) => ['contact', self::contactText([$msg['contactMessage']]), null],
                    isset($msg['contactsArrayMessage']) => ['contact', self::contactText($msg['contactsArrayMessage']['contacts'] ?? []), null],
                    isset($msg['locationMessage']) => ['location', ($msg['locationMessage']['degreesLatitude'] ?? '') . ',' . ($msg['locationMessage']['degreesLongitude'] ?? ''), null],
                    default => ['other', null, null],
                };
                $hasMedia = in_array($type, ['image', 'audio', 'video', 'document'], true);
                $out[] = new InboundMessage(
                    providerMessageId: (string) $key['id'],
                    fromPhone: explode('@', $jid)[0],
                    type: $type,
                    body: $body,
                    contactName: $d['pushName'] ?? null,
                    mediaRef: $hasMedia ? (string) $key['id'] : null,
                    mediaMime: $mime,
                    mediaSource: $hasMedia ? ['key' => $key, 'message' => self::slim($raw)] : null,
                );
            } elseif ($event === 'messages.update') {
                $id = $d['keyId'] ?? $d['key']['id'] ?? null;
                $ack = match (strtoupper((string) ($d['status'] ?? ''))) {
                    'SERVER_ACK' => 'sent', 'DELIVERY_ACK' => 'delivered', 'READ', 'PLAYED' => 'read', 'ERROR' => 'failed', default => null,
                };
                if ($id && $ack) {
                    $out[] = new StatusUpdate((string) $id, $ack);
                }
            }
        }
        return $out;
    }

    /** Mensagem de grupo: quem escreveu, o texto, quem foi marcado e a qual mensagem respondeu. */
    private static function groupMessage(string $groupJid, array $key, array $d): GroupMessage|GroupPollVote
    {
        // remetente: participant (pode ser LID) e, ao lado, o telefone de verdade quando a Evolution manda
        $sender = (string) ($key['participant'] ?? $d['participant'] ?? '');
        foreach (['participantAlt', 'participantPn', 'senderPn'] as $alt) {
            if (!empty($key[$alt]) && str_contains((string) $key[$alt], '@s.whatsapp.net')) {
                $sender = (string) $key[$alt];
                break;
            }
        }
        $raw = is_array($d['message'] ?? null) ? $d['message'] : [];
        $msg = self::unwrap($raw);
        if (is_array($msg['pollUpdateMessage'] ?? null)) {
            // voto na enquete: a Evolution 2.3.7+ já manda as opções pelo nome (sem decifrar, vem vazio ou em bytes)
            $upd = $msg['pollUpdateMessage'];
            $names = array_values(array_filter((array) ($upd['vote']['selectedOptions'] ?? []), static fn ($o) => is_string($o) && $o !== ''));
            return new GroupPollVote(
                groupJid: $groupJid,
                providerMessageId: (string) $key['id'],
                pollProviderId: (string) ($upd['pollCreationMessageKey']['id'] ?? ''),
                voterJid: $sender !== '' ? $sender : (string) ($key['participant'] ?? ''),
                voterName: isset($d['pushName']) && $d['pushName'] !== '' ? (string) $d['pushName'] : null,
                options: $names,
                fromMe: (bool) ($key['fromMe'] ?? false),
            );
        }
        $poll = $msg['pollCreationMessageV3'] ?? $msg['pollCreationMessageV2'] ?? $msg['pollCreationMessage'] ?? null;
        [$type, $body] = match (true) {
            isset($msg['conversation']) => ['text', $msg['conversation']],
            isset($msg['extendedTextMessage']) => ['text', $msg['extendedTextMessage']['text'] ?? null],
            isset($msg['imageMessage']) => ['image', $msg['imageMessage']['caption'] ?? null],
            isset($msg['stickerMessage']) => ['image', null],
            isset($msg['audioMessage']) => ['audio', null],
            isset($msg['videoMessage']) || isset($msg['ptvMessage']) => ['video', $msg['videoMessage']['caption'] ?? null],
            isset($msg['documentMessage']) => ['document', $msg['documentMessage']['fileName'] ?? null],
            isset($msg['contactMessage']) => ['contact', self::contactText([$msg['contactMessage']])],
            isset($msg['contactsArrayMessage']) => ['contact', self::contactText($msg['contactsArrayMessage']['contacts'] ?? [])],
            isset($msg['locationMessage']) => ['location', ($msg['locationMessage']['degreesLatitude'] ?? '') . ',' . ($msg['locationMessage']['degreesLongitude'] ?? '')],
            is_array($poll) => ['poll', self::pollText($poll)],
            default => ['other', null],
        };
        // contextInfo: dentro do tipo da mensagem (extendedTextMessage, imageMessage...) ou ao lado, na Evolution v2
        $ctx = is_array($d['contextInfo'] ?? null) ? $d['contextInfo'] : [];
        foreach ($msg as $part) {
            if (is_array($part) && is_array($part['contextInfo'] ?? null)) {
                $ctx = $part['contextInfo'] + $ctx;
                break;
            }
        }
        $mentioned = array_values(array_filter(array_map('strval', (array) ($ctx['mentionedJid'] ?? []))));
        return new GroupMessage(
            groupJid: $groupJid,
            providerMessageId: (string) $key['id'],
            fromMe: (bool) ($key['fromMe'] ?? false),
            senderJid: $sender !== '' ? $sender : null,
            senderName: isset($d['pushName']) && $d['pushName'] !== '' ? (string) $d['pushName'] : null,
            type: $type,
            body: $body !== null ? (string) $body : null,
            mentioned: $mentioned,
            quotedId: !empty($ctx['stanzaId']) ? (string) $ctx['stanzaId'] : null,
            quotedParticipant: !empty($ctx['participant']) ? (string) $ctx['participant'] : null,
        );
    }

    /** Enquete vira texto: a pergunta e as opções, uma por linha. */
    private static function pollText(array $poll): string
    {
        $opts = array_map(static fn ($o) => '◯ ' . (is_array($o) ? ($o['optionName'] ?? '') : (string) $o), (array) ($poll['options'] ?? []));
        return trim('📊 ' . ($poll['name'] ?? 'Enquete') . "\n" . implode("\n", $opts));
    }

    public function sendGroupText(string $groupJid, string $text, ?array $quoted = null): SendResult
    {
        $payload = ['number' => $groupJid, 'text' => $text];
        if ($quoted !== null && ($quoted['id'] ?? '') !== '') {
            $payload['quoted'] = ['key' => array_filter(['id' => $quoted['id'], 'remoteJid' => $groupJid, 'fromMe' => false,
                'participant' => $quoted['participant'] ?? null]), 'message' => ['conversation' => (string) ($quoted['text'] ?? '')]];
        }
        return $this->sent($this->http->postJson($this->url('sendText'), $payload, ['apikey' => (string) $this->config['api_key']]));
    }

    public function sendGroupPoll(string $groupJid, string $question, array $options, bool $multiple): SendResult
    {
        return $this->sent($this->http->postJson($this->url('sendPoll'), [
            'number' => $groupJid, 'name' => $question, 'selectableCount' => $multiple ? count($options) : 1, 'values' => array_values($options),
        ], ['apikey' => (string) $this->config['api_key']]));
    }

    /** GET /group/findGroupInfos: subject, desc, size, creation, announce (e participants, que aqui não usamos). */
    public function groupInfo(string $groupJid): ?array
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/group/findGroupInfos/' . rawurlencode((string) $this->config['instance'])
            . '?groupJid=' . rawurlencode($groupJid);
        $r = $this->http->request('GET', $url, null, ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        $data = isset($data[0]) && is_array($data[0]) ? $data[0] : $data;
        if ($r['status'] >= 300 || !isset($data['id'])) {
            return null;
        }
        $desc = trim((string) ($data['desc'] ?? ''));
        return ['subject' => trim((string) ($data['subject'] ?? '')) ?: null, 'description' => $desc !== '' ? $desc : null,
            'size' => (int) ($data['size'] ?? count((array) ($data['participants'] ?? []))),
            'created_at' => !empty($data['creation']) ? (int) $data['creation'] : null, 'announce' => (bool) ($data['announce'] ?? false)];
    }

    public function groupSubject(string $groupJid): ?string
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/group/findGroupInfos/' . rawurlencode((string) $this->config['instance'])
            . '?groupJid=' . rawurlencode($groupJid);
        $r = $this->http->request('GET', $url, null, ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        $name = trim((string) ($data['subject'] ?? $data[0]['subject'] ?? ''));
        return $r['status'] < 300 && $name !== '' ? $name : null;
    }

    public function groupParticipants(string $groupJid): array
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/group/participants/' . rawurlencode((string) $this->config['instance'])
            . '?groupJid=' . rawurlencode($groupJid);
        $r = $this->http->request('GET', $url, null, ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        if ($r['status'] >= 300 || !is_array($data['participants'] ?? null)) {
            throw new GatewayException('Evolution: ' . ($data['response']['message'][0] ?? $data['message'] ?? "HTTP {$r['status']}"));
        }
        $out = [];
        foreach ($data['participants'] as $p) {
            $id = (string) ($p['id'] ?? '');
            if ($id === '') {
                continue;
            }
            // id pode ser o LID ou o telefone; phoneNumber/jid e lid vêm ao lado conforme a versão do Baileys
            $pn = null;
            foreach ([$id, $p['phoneNumber'] ?? null, $p['jid'] ?? null] as $c) {
                if (is_string($c) && str_ends_with($c, '@s.whatsapp.net')) {
                    $pn = explode('@', $c)[0];
                    break;
                }
            }
            $lid = null;
            foreach ([$id, $p['lid'] ?? null] as $c) {
                if (is_string($c) && str_ends_with($c, '@lid')) {
                    $lid = explode('@', $c)[0];
                    break;
                }
            }
            $name = trim((string) ($p['name'] ?? $p['notify'] ?? $p['verifiedName'] ?? ''));
            $out[] = ['jid' => $id, 'phone' => $pn, 'lid' => $lid, 'name' => $name !== '' ? $name : null,
                'admin' => in_array($p['admin'] ?? null, ['admin', 'superadmin'], true)];
        }
        return $out;
    }

    /** GET /group/inviteCode: { inviteUrl, inviteCode }. Sem ser admin, o WhatsApp recusa (not-authorized). */
    public function groupInviteLink(string $groupJid): string
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/group/inviteCode/' . rawurlencode((string) $this->config['instance'])
            . '?groupJid=' . rawurlencode($groupJid);
        $r = $this->http->request('GET', $url, null, ['apikey' => (string) $this->config['api_key']]);
        $data = json_decode($r['body'], true) ?: [];
        $link = (string) ($data['inviteUrl'] ?? '');
        if ($link === '' && !empty($data['inviteCode'])) {
            $link = 'https://chat.whatsapp.com/' . $data['inviteCode'];
        }
        if ($r['status'] >= 300 || !str_starts_with($link, 'https://chat.whatsapp.com/')) {
            $msg = $data['response']['message'] ?? $data['message'] ?? "HTTP {$r['status']}";
            throw new GatewayException('Evolution: ' . (is_array($msg) ? (string) ($msg[0] ?? '') : (string) $msg));
        }
        return $link;
    }

    /** Foto do perfil (pessoa ou grupo): POST /chat/fetchProfilePictureUrl; sem foto ou escondida, null. */
    public function profilePictureUrl(string $jidOrPhone): ?string
    {
        $url = rtrim((string) $this->config['base_url'], '/') . '/chat/fetchProfilePictureUrl/' . rawurlencode((string) $this->config['instance']);
        $r = $this->http->postJson($url, ['number' => $jidOrPhone], ['apikey' => (string) $this->config['api_key']]);
        if ($r['status'] >= 300) {
            throw new GatewayException("Evolution: foto do perfil HTTP {$r['status']}");
        }
        $pic = (json_decode($r['body'], true) ?: [])['profilePictureUrl'] ?? null;
        return is_string($pic) && str_starts_with($pic, 'https://') ? $pic : null;
    }

    private function sent(array $r): SendResult
    {
        $data = json_decode($r['body'], true) ?: [];
        $id = $data['key']['id'] ?? null;
        if ($r['status'] >= 300 || !$id) {
            throw new GatewayException('Evolution: ' . ($data['response']['message'][0] ?? $data['message'] ?? "HTTP {$r['status']}"));
        }
        return new SendResult((string) $id);
    }

    /** Mensagem temporária, de ver uma vez ou documento com legenda chegam embrulhados: tira o embrulho. */
    private static function unwrap(array $msg): array
    {
        for ($i = 0; $i < 3; $i++) {
            foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'documentWithCaptionMessage', 'editedMessage'] as $w) {
                if (isset($msg[$w]['message']) && is_array($msg[$w]['message'])) {
                    $msg = $msg[$w]['message'];
                    continue 2;
                }
            }
            break;
        }
        return $msg;
    }

    /** Guarda só o que serve para baixar: sem a miniatura nem o base64 que o webhook pode trazer. */
    private static function slim(array $msg): array
    {
        unset($msg['base64']);
        array_walk_recursive($msg, static function (&$v, $k): void {
            if ($k === 'jpegThumbnail' || $k === 'thumbnail') {
                $v = null;
            }
        });
        return $msg;
    }

    /** Contato compartilhado (vCard) vira texto: "👤 Nome: (31) 99999-8888", um por linha. */
    private static function contactText(array $contacts): string
    {
        $lines = [];
        foreach (array_slice($contacts, 0, 10) as $c) {
            $vcard = (string) ($c['vcard'] ?? '');
            $name = trim((string) ($c['displayName'] ?? ''));
            if ($name === '' && preg_match('/^FN[^:]*:(.+)$/mi', $vcard, $m)) {
                $name = trim($m[1]);
            }
            preg_match_all('/^(?:item\d+\.)?TEL[^:\r\n]*:([^\r\n]+)$/mi', $vcard, $tels);
            $phones = array_map('trim', $tels[1]);
            $lines[] = '👤 ' . ($name !== '' ? $name : 'Contato') . ($phones ? ': ' . implode(', ', array_unique($phones)) : '');
        }
        return $lines ? implode("\n", $lines) : '👤 Contato';
    }
}
