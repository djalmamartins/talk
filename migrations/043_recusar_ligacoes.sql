-- Ligações no WhatsApp (1.22.0, pedido do Djalma em 13/12/2026): o número de QR Code recusa ligação de voz e chamada de
-- vídeo e responde com um aviso. call_reply = texto do aviso deste número (vazio = texto padrão do Talk).
ALTER TABLE talk_channels ADD COLUMN call_reply TEXT NULL;
