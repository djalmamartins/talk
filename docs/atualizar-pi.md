# Atualizar o Talk no Raspberry Pi

Roteiro para cada versão nova (a partir da 1.18.4). Leva uns 5 minutos; o atendimento fica fora do ar só durante o
passo 4 (1 a 3 minutos). Faça fora do horário de pico.

## 1. Antes de começar
- Confira no CHANGELOG da versão se ela **precisa de uma versão do ERP**. Se precisar, atualize o ERP primeiro.
- Veja se a versão tem **migração** (linha "Migração" no CHANGELOG). As migrações rodam sozinhas quando o site sobe, mas
  com migração o backup do passo 2 é obrigatório.

## 2. Backup agora
```bash
cd ~/talk/deploy
sudo docker compose exec backup bash /scripts/backup.sh
sudo docker compose exec backup-whatsapp sh /scripts/backup-whatsapp.sh   # a partir da 1.18.5
```
Anote o nome da pasta que aparece (`backups/talk-AAAAMMDD-HHMM`). É ela que volta tudo se der errado.

## 3. Baixar a versão
```bash
cd ~/talk
git status            # precisa estar limpo; se mostrar arquivo mudado, pare e peça ajuda
git checkout main     # o Pi já ficou uma vez num ramo de PR: sempre volte para a main
git pull
cat src/Support/Version.php | grep NUMBER   # confere o número da versão
```

## 4. Montar e subir
```bash
bash deploy/instalar-pi.sh
```
Rodar de novo não troca chaves nem apaga dados: ele monta a imagem nova, sobe tudo e confere a ligação com o ERP.

## 5. Conferir
- `https://talk.connectcondominios.com.br/health` responde `"ok":true` e `"worker":{"ok":true}`.
- O rodapé do menu mostra a versão nova (ex.: "Connect Talk 1.21.0").
- Em **Conexão WhatsApp**, os números aparecem conectados. Mande uma mensagem de teste para o número da central e veja
  ela chegar na Fila.
- Logs sem erro: `cd ~/talk/deploy && sudo docker compose logs --tail 50 app worker`.

## Se der errado (voltar)
1. Volte o código para a versão anterior: `cd ~/talk && git log --oneline -5` e `git checkout <commit-anterior>`.
2. Se a versão tinha migração, restaure o backup do passo 2 (`docs/producao.md`, seção "Restaurar"):
   `cd deploy && sudo docker compose stop app worker && ./restore.sh backups/talk-AAAAMMDD-HHMM`.
3. `bash deploy/instalar-pi.sh` de novo. Depois avise no projeto o que apareceu na tela ou no log.
4. Quando a correção sair, volte para a main (`git checkout main && git pull`) e repita este roteiro.

## Novidades de configuração (opcionais)
| Versão | Chave no `deploy/.env` | Para quê |
|---|---|---|
| 1.18.4 | `EVENTS_KEEP_DAYS=7` | dias que os eventos do tempo real ficam guardados |
| 1.18.5 | `BACKUP_COPY_DIR=/media/backup/talk` | segunda cópia do backup no pendrive ou HD externo |
