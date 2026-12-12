-- Convite para entrar no grupo (1.13.x, pedido do Djalma em 12/12/2026): em vez de adicionar a pessoa direto, a Connect
-- (administradora do grupo) manda no privado o link de convite e a pessoa decide se entra. Fica o registro de quem
-- convidou quem, quando, e se saiu pelo WhatsApp.
CREATE TABLE IF NOT EXISTS talk_group_invites (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  group_id INT UNSIGNED NOT NULL,
  phone VARCHAR(20) NOT NULL,
  name VARCHAR(120) NULL,
  contact_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NOT NULL,
  status ENUM('sent','failed') NOT NULL,
  provider_message_id VARCHAR(128) NULL,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_invite_group (group_id, id),
  KEY idx_invite_phone (group_id, phone),
  CONSTRAINT fk_invite_group FOREIGN KEY (group_id) REFERENCES talk_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
