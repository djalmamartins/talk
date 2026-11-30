-- Conversa do chamado nos dois sentidos com o SAC do ERP (ADR 0634 do ERP, ADR 0008 do Talk, 29/11/2026).
-- sac_message_id: a resposta da equipe no SAC que o Talk mandou ao cliente (não manda duas vezes).
-- sac_forwarded_at: a mensagem do cliente que já entrou no chamado.
-- helpdesk_from_message_id: a última mensagem quando o chamado foi aberto (o que veio antes já foi no texto do chamado).
-- erp_checked_at: última vez que o Talk conferiu o cadastro do contato no ERP.
ALTER TABLE talk_messages ADD COLUMN sac_message_id BIGINT UNSIGNED NULL;
ALTER TABLE talk_messages ADD UNIQUE KEY uq_msg_sac (sac_message_id);
ALTER TABLE talk_messages ADD COLUMN sac_forwarded_at DATETIME NULL;
ALTER TABLE talk_conversations ADD COLUMN helpdesk_from_message_id BIGINT UNSIGNED NULL;
ALTER TABLE talk_contacts ADD COLUMN erp_checked_at DATETIME NULL;
