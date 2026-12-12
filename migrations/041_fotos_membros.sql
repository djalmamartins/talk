-- Foto do perfil de quem escreve nos grupos (1.18.2). Membros de grupo não viram contato (ADR 0011: grupo não abre
-- atendimento), então a foto fica numa tabela própria, pelo JID de quem mandou (telefone@s.whatsapp.net ou @lid).
CREATE TABLE IF NOT EXISTS talk_member_photos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  jid VARCHAR(80) NOT NULL,
  channel_id INT UNSIGNED NOT NULL,
  photo_path VARCHAR(120) NULL,
  photo_at DATETIME NULL,
  photo_checked_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_member_photo_jid (jid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
