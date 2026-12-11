-- Mídia recebida pelo QR Code (Evolution): a mensagem que chegou no webhook (URL e chave de decifrar do WhatsApp) fica
-- guardada até o worker baixar o arquivo, porque a Evolution não guarda mensagens e não acha a mídia só pelo id.
-- Apagada assim que o arquivo é baixado ou desiste (ver OutboxWorker::fetchMedia).
ALTER TABLE talk_messages ADD COLUMN media_source MEDIUMTEXT NULL AFTER media_size;
