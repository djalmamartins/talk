-- Grupos do WhatsApp (1.11.0): mensagens de grupo nunca abrem atendimento, chamado nem entram na fila.
-- Ficam só aqui, para a tela Grupos (acompanhar, responder e ver quando marcam a Connect), e as enquetes criadas nela.
CREATE TABLE IF NOT EXISTS talk_groups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel_id INT UNSIGNED NOT NULL,
  jid VARCHAR(80) NOT NULL,
  name VARCHAR(150) NULL,
  name_checked_at DATETIME NULL,
  last_message_at DATETIME NULL,
  last_preview VARCHAR(160) NULL,
  unread INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_group_jid (channel_id, jid),
  KEY idx_group_last (last_message_at),
  CONSTRAINT fk_group_channel FOREIGN KEY (channel_id) REFERENCES talk_channels (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS talk_group_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  group_id INT UNSIGNED NOT NULL,
  direction ENUM('in','out') NOT NULL,
  provider_message_id VARCHAR(128) NULL,
  sender_jid VARCHAR(80) NULL,
  sender_name VARCHAR(120) NULL,
  user_id INT UNSIGNED NULL,
  type VARCHAR(20) NOT NULL DEFAULT 'text',
  body TEXT NULL,
  mentions_us TINYINT(1) NOT NULL DEFAULT 0,
  handled_at DATETIME NULL,
  handled_by INT UNSIGNED NULL,
  reply_to_id INT UNSIGNED NULL,
  status ENUM('received','sending','sent','failed') NOT NULL DEFAULT 'received',
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_group_provider (group_id, provider_message_id),
  KEY idx_group_msgs (group_id, id),
  KEY idx_group_mentions (mentions_us, handled_at),
  CONSTRAINT fk_gmsg_group FOREIGN KEY (group_id) REFERENCES talk_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS talk_group_polls (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  group_id INT UNSIGNED NOT NULL,
  message_id INT UNSIGNED NOT NULL,
  question VARCHAR(255) NOT NULL,
  options TEXT NOT NULL,
  multiple TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_poll_group (group_id),
  CONSTRAINT fk_poll_group FOREIGN KEY (group_id) REFERENCES talk_groups (id) ON DELETE CASCADE,
  CONSTRAINT fk_poll_msg FOREIGN KEY (message_id) REFERENCES talk_group_messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
