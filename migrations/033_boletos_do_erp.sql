-- Boletos do mês agendados no Connect ERP e enviados pelo número da API oficial (ADR 0010 do Talk, ADR 0800 do ERP).
-- Modelo: cabeçalho (DOCUMENT = PDF) e botão de link com parte variável, lidos da Meta no "Buscar modelos".
ALTER TABLE talk_templates ADD COLUMN header_format VARCHAR(20) NULL AFTER body;
ALTER TABLE talk_templates ADD COLUMN url_button TINYINT(1) NOT NULL DEFAULT 0 AFTER header_format;
-- Envio: manual (tela) ou boletos (vindo do ERP, um por agendamento); motivo da pausa automática (qualidade do número).
ALTER TABLE talk_campaigns ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT 'manual' AFTER name;
ALTER TABLE talk_campaigns ADD COLUMN erp_dispatch_id INT UNSIGNED NULL;
ALTER TABLE talk_campaigns ADD COLUMN erp_finished_at DATETIME NULL;
ALTER TABLE talk_campaigns ADD COLUMN pause_reason VARCHAR(160) NULL;
ALTER TABLE talk_campaigns ADD UNIQUE KEY uq_campaign_erp_dispatch (erp_dispatch_id);
-- Destinatário: o boleto do ERP (um dono de duas unidades recebe os dois boletos), o link e o que já foi contado ao ERP.
ALTER TABLE talk_campaign_recipients ADD COLUMN erp_item_id INT UNSIGNED NULL;
ALTER TABLE talk_campaign_recipients ADD COLUMN extra TEXT NULL;
ALTER TABLE talk_campaign_recipients ADD COLUMN erp_reported VARCHAR(12) NULL;
ALTER TABLE talk_campaign_recipients ADD COLUMN retry_at DATETIME NULL;
ALTER TABLE talk_campaign_recipients ADD UNIQUE KEY uq_campaign_phone_item (campaign_id, phone, erp_item_id);
ALTER TABLE talk_campaign_recipients DROP INDEX uq_campaign_phone;
