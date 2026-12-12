-- Menu da mensagem igual ao do WhatsApp (1.13.0): reagir, responder citando, encaminhar, apagar e editar, no
-- atendimento e nos grupos; e arquivo/áudio enviados nos grupos. Apagar e editar guardam o original (auditoria).
ALTER TABLE talk_messages ADD COLUMN reply_to_id BIGINT UNSIGNED NULL;
ALTER TABLE talk_messages ADD COLUMN reaction_in VARCHAR(16) NULL;
ALTER TABLE talk_messages ADD COLUMN reaction_out VARCHAR(16) NULL;
ALTER TABLE talk_messages ADD COLUMN forwarded TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE talk_messages ADD COLUMN deleted_at DATETIME NULL;
ALTER TABLE talk_messages ADD COLUMN deleted_by INT UNSIGNED NULL;
ALTER TABLE talk_messages ADD COLUMN edited_at DATETIME NULL;
ALTER TABLE talk_messages ADD COLUMN original_body MEDIUMTEXT NULL;

ALTER TABLE talk_group_messages ADD COLUMN reactions VARCHAR(2000) NULL;
ALTER TABLE talk_group_messages ADD COLUMN reaction_out VARCHAR(16) NULL;
ALTER TABLE talk_group_messages ADD COLUMN forwarded TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE talk_group_messages ADD COLUMN deleted_at DATETIME NULL;
ALTER TABLE talk_group_messages ADD COLUMN deleted_by INT UNSIGNED NULL;
ALTER TABLE talk_group_messages ADD COLUMN edited_at DATETIME NULL;
ALTER TABLE talk_group_messages ADD COLUMN original_body TEXT NULL;
ALTER TABLE talk_group_messages ADD COLUMN media_path VARCHAR(255) NULL;
ALTER TABLE talk_group_messages ADD COLUMN media_mime VARCHAR(100) NULL;
ALTER TABLE talk_group_messages ADD COLUMN media_name VARCHAR(255) NULL;
ALTER TABLE talk_group_messages ADD COLUMN media_size INT UNSIGNED NULL;
ALTER TABLE talk_group_messages ADD COLUMN media_source MEDIUMTEXT NULL;
