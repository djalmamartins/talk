#!/bin/sh
# Cópia de segurança do motor do WhatsApp (1.18.5): banco da Evolution (sessões dos números de QR Code) e a pasta
# das instâncias. Com ela, um Pi novo volta a receber mensagens sem ler o QR Code de novo.
# Roda no serviço "backup-whatsapp" do docker-compose (imagem postgres, por isso sh e não bash):
#   sh backup-whatsapp.sh          faz uma cópia agora
#   sh backup-whatsapp.sh --loop   uma por dia, na hora BACKUP_HOUR, apagando as mais velhas que BACKUP_KEEP_DAYS
# Gera /backups/whatsapp-AAAAMMDD-HHMM/{evolution.sql.gz, instancias.tar.gz, SHA256SUMS}
# Restaurar: deploy/restore-whatsapp.sh
set -eu

copy() {
  src=$1
  name=$(basename "$src")
  [ -d /copia ] && ! [ /copia -ef /backups ] || return 0
  if rm -rf "/copia/$name.parcial" && cp -a "$src" "/copia/$name.parcial" && mv "/copia/$name.parcial" "/copia/$name"; then
    echo "[backup-whatsapp] copiada para o segundo disco: $name"
    find /copia -maxdepth 1 -type d -name 'whatsapp-*' -mtime +"${BACKUP_KEEP_DAYS:-14}" -exec rm -rf {} +
  else
    echo "[backup-whatsapp] ERRO: não consegui copiar $name para o segundo disco (BACKUP_COPY_DIR). Ele está ligado?" >&2
  fi
}

once() {
  dir="/backups/whatsapp-$(date +%Y%m%d-%H%M)"
  tmp="$dir.parcial"
  mkdir -p "$tmp"
  PGPASSWORD="$DB_PASSWORD" pg_dump -h whatsapp-db -U evolution -d evolution --clean --if-exists --no-owner | gzip -6 >"$tmp/evolution.sql.gz"
  tar -C /instancias -czf "$tmp/instancias.tar.gz" .
  (cd "$tmp" && sha256sum evolution.sql.gz instancias.tar.gz >SHA256SUMS)
  mv "$tmp" "$dir"
  echo "[backup-whatsapp] $(date '+%d/%m/%Y %H:%M') ok: $dir ($(du -sh "$dir" | cut -f1))"
  find /backups -maxdepth 1 -type d -name 'whatsapp-*' -mtime +"${BACKUP_KEEP_DAYS:-14}" -exec rm -rf {} +
  find /backups -maxdepth 1 -type d -name 'whatsapp-*.parcial' -mmin +180 -exec rm -rf {} +
  copy "$dir"
}

if [ "${1:-}" != "--loop" ]; then
  once
  exit 0
fi

echo "[backup-whatsapp] agendado: todo dia às ${BACKUP_HOUR:-2}h, guardando ${BACKUP_KEEP_DAYS:-14} dias"
last=""
while true; do
  today=$(date +%Y%m%d)
  if [ "$(date +%-H)" = "${BACKUP_HOUR:-2}" ] && [ "$last" != "$today" ]; then
    once || echo "[backup-whatsapp] ERRO: a cópia de $(date '+%d/%m/%Y') falhou" >&2
    last=$today
  fi
  sleep 60
done
