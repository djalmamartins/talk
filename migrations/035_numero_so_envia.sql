-- Número que só envia (uso "Envios em massa" da API oficial, pedido do Djalma em 11/12/2026): quem escreve nele recebe
-- um aviso e a conversa segue no número da central (QR Code). auto_reply = texto do aviso (vazio = texto padrão).
ALTER TABLE talk_channels ADD COLUMN auto_reply TEXT NULL;
-- Mensagem que chegou ou saiu por outro número que não o da conversa (o aviso e a mensagem recebida no número dos boletos).
ALTER TABLE talk_messages ADD COLUMN via_channel_id INT UNSIGNED NULL;
-- Mensagem rápida para o atendente chamar pela central quem escreveu no número dos boletos (/central).
INSERT IGNORE INTO talk_quick_messages (shortcut, body) VALUES ('central',
'Oi, {primeiro_nome}, tudo bem? Vi que você chamou no nosso número de boletos. Estamos aqui para te atender: este é o número da central de atendimento da Connect, e é por aqui que fazemos todo o nosso atendimento. Como posso ajudar?');
