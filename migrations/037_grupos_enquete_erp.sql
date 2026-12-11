-- Enquete do grupo ligada à assembleia do ERP (1.12.0; ADR 0825 do ERP): o grupo ganha o condomínio, a enquete
-- ganha a assembleia e o item da pauta, e cada voto que chega do WhatsApp fica aqui e vai ao ERP como prova.
ALTER TABLE talk_groups ADD COLUMN erp_condominium_id INT UNSIGNED NULL AFTER name;
ALTER TABLE talk_groups ADD COLUMN erp_condominium_name VARCHAR(150) NULL AFTER erp_condominium_id;
ALTER TABLE talk_group_polls ADD COLUMN erp_assembly_id INT UNSIGNED NULL AFTER multiple;
ALTER TABLE talk_group_polls ADD COLUMN erp_assembly_title VARCHAR(160) NULL AFTER erp_assembly_id;
ALTER TABLE talk_group_polls ADD COLUMN erp_item_id INT UNSIGNED NULL AFTER erp_assembly_title;
ALTER TABLE talk_group_polls ADD COLUMN erp_item_title VARCHAR(160) NULL AFTER erp_item_id;
ALTER TABLE talk_group_polls ADD COLUMN erp_condominium_id INT UNSIGNED NULL AFTER erp_item_title;
ALTER TABLE talk_group_polls ADD COLUMN erp_status ENUM('none','pending','synced','failed') NOT NULL DEFAULT 'none' AFTER erp_condominium_id;
ALTER TABLE talk_group_polls ADD COLUMN erp_error VARCHAR(255) NULL AFTER erp_status;
ALTER TABLE talk_group_polls ADD COLUMN erp_tries TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER erp_error;

CREATE TABLE IF NOT EXISTS talk_group_poll_votes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  poll_id INT UNSIGNED NOT NULL,
  provider_message_id VARCHAR(128) NOT NULL,
  voter_jid VARCHAR(80) NOT NULL,
  voter_phone VARCHAR(20) NULL,
  voter_name VARCHAR(120) NULL,
  options TEXT NOT NULL,
  voted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  erp_synced_at DATETIME NULL,
  UNIQUE KEY uq_poll_vote (poll_id, provider_message_id),
  KEY idx_poll_vote_sync (erp_synced_at, poll_id),
  CONSTRAINT fk_vote_poll FOREIGN KEY (poll_id) REFERENCES talk_group_polls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
