# Connect Talk em produção (PC, VPS ou Raspberry Pi)

> **Raspberry Pi do escritório (o caminho escolhido, ADR 0005):** siga [raspberry-pi.md](raspberry-pi.md). O
> `deploy/instalar-pi.sh` faz os passos abaixo sozinho. Este guia fica para PC ou VPS e para a referência dos serviços.

Tudo roda em Docker, num aparelho ligado o tempo todo. São estes serviços (`deploy/docker-compose.yml`):

| Serviço | O que faz |
|---|---|
| `tunnel` | HTTPS pela Cloudflare sem abrir porta (`COMPOSE_PROFILES=tunnel`, padrão) |
| `caddy` | ou HTTPS próprio (Let's Encrypt) com as portas 80/443 abertas (`COMPOSE_PROFILES=caddy`) |
| `app` | o site (PHP 8.2 + Apache). Ao subir, aplica as migrations sozinho |
| `worker` | envia as mensagens, faz a triagem da Jack, agendamentos e envio em massa |
| `db` | MariaDB 11.4 (dados no volume `db`) |
| `whatsapp` | motor do WhatsApp por QR Code (Evolution API, que usa o Baileys como o Atendechat); só na rede interna |
| `whatsapp-db` | banco das sessões dos números de QR Code (Postgres) |
| `backup` | cópia diária do banco e dos arquivos em `BACKUP_DIR` (padrão `deploy/backups/`) |

O projeto do docker-compose se chama `talk-php`. Isso evita misturar com o Talk antigo em Node,
que se chama `connect-talk`.

## Antes de começar
1. **Domínio:** crie no DNS o registro `talk.connect.com.br` apontando para o IP público do escritório.
2. **Roteador:** encaminhe as portas **80** e **443** para o PC. A Meta só entrega mensagens em HTTPS,
   e o certificado é emitido pela porta 80.
   - Com as portas abertas, use `COMPOSE_PROFILES=caddy` no `.env`.
   - Sem IP fixo ou sem como abrir porta, use o túnel: `COMPOSE_PROFILES=tunnel` e `CLOUDFLARE_TUNNEL_TOKEN`
     (passo 3 de [raspberry-pi.md](raspberry-pi.md)). Aí este passo do roteador não é preciso.
3. **No PC:** instale o Docker (Docker Desktop no Windows/Mac ou Docker Engine no Linux).

## Instalação (uma vez)
```bash
git clone https://github.com/djalmamartins/talk
cd talk/deploy
cp .env.example .env
```
Preencha o `.env`:
- `DB_PASSWORD` e `DB_ROOT_PASSWORD`: gere com `openssl rand -base64 24`.
- `TALK_KEY`: gere com `openssl rand -base64 32`. **Guarde uma cópia fora do PC** (gerenciador de
  senhas). É ela que abre os tokens do WhatsApp guardados no banco; sem ela, um backup restaurado
  não reconecta os números.
- `TALK_DOMAIN` e `APP_URL`: o endereço do Talk, sem e com `https://`.
- `ERP_API_URL` e `ERP_API_TOKEN`: endereço da API do ERP (termina em `/api/v1`) e o token `ctk_`
  (passo 5 de [raspberry-pi.md](raspberry-pi.md)). Vazio, o Talk funciona sozinho. Confira com
  `docker compose exec app php bin/erp-check.php`.
- `EVOLUTION_API_KEY`: gere com `openssl rand -hex 24`. É a chave interna entre o Talk e o motor do
  WhatsApp; o endereço já vem pronto. Depois, para conectar um número, a tela pede só o nome e o
  número e mostra o QR Code, como no Atendechat.

Depois:
```bash
docker compose up -d --build
docker compose run --rm app php bin/setup.php --email=djalma@connect.com.br --name="Djalma"
```
O `setup` cria os setores da Jack (Financeiro, Administrativo, Manutenção) e o primeiro supervisor.
Ele mostra a **senha inicial uma vez só**. Entre em `https://talk.connect.com.br` e troque a senha
em "Trocar senha".

Em seguida, na tela:
- **Equipe e setores:** cadastre os atendentes.
- **Conexão WhatsApp:** em "Conectar novo número", escolha QR Code, informe o nome e o número e
  leia o QR Code com o celular. O número oficial (Meta) pede os dados do Meta for Developers. Use o
  número real só quando for a hora.
- **Horário de atendimento:** ligue quando estiver tudo certo.

## Conferir se está tudo de pé
```bash
docker compose ps                      # todos "Up", app e worker "(healthy)"
curl https://talk.connect.com.br/health
# {"ok":true,"db":"ok","worker":{"ok":true,"seconds_since":3}}
docker compose logs -f worker          # o que o worker está fazendo
```
- `worker.ok: false` quer dizer que o worker não dá sinal há mais de 90 s.
- O Docker reinicia o worker sozinho se ele parar.
- O worker também se reinicia a cada hora, de propósito: assim não acumula memória nem conexão velha.

## Atualizar para uma versão nova
```bash
cd talk && git pull
cd deploy && docker compose up -d --build
```
As migrations rodam sozinhas ao subir o `app`. Antes de atualizar, faça um backup (abaixo).

## Backup
- **Automático:** todo dia às `BACKUP_HOUR` (padrão 2h), em `deploy/backups/talk-AAAAMMDD-HHMM/`.
  - Cada pasta tem `banco.sql.gz` (o banco inteiro), `arquivos.tar.gz` (fotos, áudios e PDFs das
    conversas) e `SHA256SUMS` (para conferir se o arquivo não corrompeu).
  - Guarda `BACKUP_KEEP_DAYS` dias (padrão 14).
- **Motor do WhatsApp (1.18.5):** na mesma hora, o serviço `backup-whatsapp` guarda em
  `backups/whatsapp-AAAAMMDD-HHMM/` o banco da Evolution (`evolution.sql.gz`) e a pasta das instâncias
  (`instancias.tar.gz`): são as sessões dos números de QR Code. Com elas, um aparelho novo volta a receber
  mensagens sem ler o QR Code de novo (se a sessão não tiver vencido no celular).
- **Segundo disco (1.18.5):** com `BACKUP_COPY_DIR` no `.env` (ex.: `/media/backup/talk`, um pendrive ou HD
  externo), cada cópia vai também para lá, e as velhas são apagadas do mesmo jeito. Se o disco não estiver
  ligado, o log do serviço avisa com "ERRO: não consegui copiar".
- **Na hora:** `docker compose exec backup bash /scripts/backup.sh` e
  `docker compose exec backup-whatsapp sh /scripts/backup-whatsapp.sh`.
- **Uma vez por semana, leve uma cópia para fora do escritório** (Google Drive, outro computador).
  Backup que fica só no mesmo lugar não protege contra roubo, incêndio ou raio.
- O `.env` **não** entra no backup, porque tem as senhas e a `TALK_KEY`. Guarde-o à parte.

## Restaurar um backup
```bash
cd talk/deploy
docker compose stop app worker
./restore.sh backups/talk-20261115-0200
docker compose start app worker
```
- O script confere os arquivos, pede confirmação e **substitui** o banco e os arquivos atuais
  pelos da cópia.
- Testado em 14/11/2026: as tabelas, os registros e os arquivos voltaram como estavam no momento
  da cópia.

Sessões do WhatsApp (num aparelho novo, depois do `restore.sh`):
```bash
./restore-whatsapp.sh backups/whatsapp-20261215-0200
```
- Para o motor, troca as sessões pelas da cópia e sobe o motor de novo. Confira em "Conexão WhatsApp";
  se algum número aparecer desconectado, leia o QR Code de novo.

## Segurança
- Só as portas 80 e 443 ficam abertas, e apenas pelo Caddy. O banco não tem porta exposta.
- Cookies de sessão `Secure`, `HttpOnly` e `SameSite=Lax`.
- O IP do cliente vem do Caddy (`TRUST_PROXY=1`), o que mantém valendo o limite de tentativas de login.
- Senhas com `password_hash`; tokens do WhatsApp cifrados com a `TALK_KEY` (libsodium).
- Nada de `.env` ou `deploy/backups` no Git (`.gitignore`).
