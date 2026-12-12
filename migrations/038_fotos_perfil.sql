-- Foto do perfil do WhatsApp (1.13.0): contatos e grupos mostram a foto no lugar da letra. O worker pergunta à
-- Evolution, baixa a imagem e guarda uma cópia local (storage/media/fotos/), que o Talk serve com login. photo_at muda
-- quando a foto muda (o navegador pega a nova); photo_checked_at diz quando perguntamos pela última vez.
ALTER TABLE talk_contacts ADD COLUMN photo_path VARCHAR(60) NULL;
ALTER TABLE talk_contacts ADD COLUMN photo_at DATETIME NULL;
ALTER TABLE talk_contacts ADD COLUMN photo_checked_at DATETIME NULL;
ALTER TABLE talk_groups ADD COLUMN photo_path VARCHAR(60) NULL;
ALTER TABLE talk_groups ADD COLUMN photo_at DATETIME NULL;
ALTER TABLE talk_groups ADD COLUMN photo_checked_at DATETIME NULL;
