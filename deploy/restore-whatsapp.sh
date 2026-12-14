#!/usr/bin/env bash
# Restaura uma cópia do motor do WhatsApp feita pelo backup-whatsapp.sh (1.18.5). Rode na pasta deploy/:
#   ./restore-whatsapp.sh backups/whatsapp-20261215-0200
# Para o motor, APAGA as sessões atuais e põe as da cópia no lugar (pede confirmação), e sobe o motor de novo.
# Use num Pi novo, depois do restore.sh do Talk: os números voltam sem ler o QR Code (se a sessão não tiver vencido).
set -euo pipefail
dir=${1:?"Uso: ./restore-whatsapp.sh backups/whatsapp-AAAAMMDD-HHMM"}
[[ -f "$dir/evolution.sql.gz" && -f "$dir/instancias.tar.gz" ]] || { echo "Cópia incompleta em $dir" >&2; exit 1; }
(cd "$dir" && sha256sum -c SHA256SUMS) || { echo "Arquivos da cópia corrompidos" >&2; exit 1; }
if [[ "${YES:-}" != "1" ]]; then
  read -r -p "Isto substitui as sessões do WhatsApp pelas de $dir. Continuar? [s/N] " a
  [[ "$a" =~ ^[sS]$ ]] || { echo "Nada foi alterado."; exit 0; }
fi
abs=$(cd "$dir" && pwd)
docker compose stop whatsapp
docker compose up -d whatsapp-db
docker compose run --rm --no-deps -v "$abs:/restore:ro" --entrypoint sh backup-whatsapp -c '
  set -eu
  gunzip -c /restore/evolution.sql.gz | PGPASSWORD="$DB_PASSWORD" psql -q -h whatsapp-db -U evolution -d evolution >/dev/null
  echo "banco do motor restaurado"'
docker compose run --rm --no-deps -v "$abs:/restore:ro" --entrypoint sh --user root whatsapp -c \
  'find /evolution/instances -mindepth 1 -delete && tar -C /evolution/instances -xzf /restore/instancias.tar.gz && echo "instâncias restauradas"'
docker compose up -d whatsapp
echo "Pronto. Confira em Conexão WhatsApp se os números aparecem conectados; se não, leia o QR Code de novo."
