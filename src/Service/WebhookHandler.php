<?php
declare(strict_types=1);

namespace ConnectTalk\Service;

use ConnectTalk\Domain\GroupMessage;
use ConnectTalk\Domain\GroupPollVote;
use ConnectTalk\Domain\InboundMessage;
use ConnectTalk\Domain\IncomingCall;
use ConnectTalk\Domain\MessageEvent;
use ConnectTalk\Domain\StatusUpdate;
use ConnectTalk\Gateway\GatewayFactory;

/**
 * Entrada dos webhooks dos dois tipos de canal.
 * Rota sugerida no ERP: POST /talk/webhook/{channelId}
 */
final class WebhookHandler
{
    public function __construct(private GatewayFactory $gateways, private ConversationService $conversations, private ?GroupService $groups = null, private ?MessageMenu $menu = null)
    {
    }

    /** @return array{status:int, processed:int} */
    public function handle(int $channelId, string $rawBody, array $headers): array
    {
        $gw = $this->gateways->forChannel($channelId);
        if (!$gw->verifyWebhook($rawBody, $headers)) {
            return ['status' => 401, 'processed' => 0];
        }
        $ch = $this->gateways->channelStatus($channelId);
        // Evolution avisa quando o celular conecta/desconecta: atualiza a tela Conexão WhatsApp
        $data = json_decode($rawBody, true);
        if (is_array($data) && strtolower(str_replace('_', '.', (string) ($data['event'] ?? ''))) === 'connection.update') {
            $s = strtolower((string) ($data['data']['state'] ?? ''));
            $this->gateways->markState($channelId, match ($s) { 'open' => 'connected', 'connecting' => 'connecting', default => 'disconnected' });
            return ['status' => 200, 'processed' => 1];
        }
        if ($ch === 'disabled') {
            return ['status' => 200, 'processed' => 0]; // conexão desativada: ignora (200 para o provedor não reenviar)
        }
        $n = 0;
        foreach ($gw->parseWebhook($rawBody) as $item) {
            if ($item instanceof GroupMessage) {
                // grupo: nunca abre atendimento, chamado nem entra na fila (1.12.0); só a tela Grupos
                $this->groups?->receive($channelId, $item);
                $n++;
            } elseif ($item instanceof GroupPollVote) {
                $this->groups?->receiveVote($channelId, $item);
                $n++;
            } elseif ($item instanceof InboundMessage) {
                $this->conversations->handleInbound($channelId, $item);
                $n++;
            } elseif ($item instanceof IncomingCall) {
                // ligação: a Evolution já recusou e avisou; registra na conversa (1.22.0)
                $this->conversations->handleCall($channelId, $item);
                $n++;
            } elseif ($item instanceof MessageEvent) {
                // reação, mensagem apagada ou editada (1.13.0)
                $this->menu?->applyEvent($channelId, $item);
                $n++;
            } elseif ($item instanceof StatusUpdate) {
                $this->conversations->handleStatus($item);
                $n++;
            }
        }
        return ['status' => 200, 'processed' => $n];
    }
}
