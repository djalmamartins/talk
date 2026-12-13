#!/usr/bin/env bash
# Cópia de segurança do Connect Talk: banco (mariadb-dump) + arquivos das conversas.
# Roda no serviço "backup" do docker-compose:
#   bash backup.sh          faz uma cópia agora
#   bash backup.sh --loop   uma por dia, na hora BACKUP_HOUR, apagando as mais velhas que BACKUP_KEEP_DAYS
# Gera /backups/talk-AAAAMMDD-HHMM/{banco.sql.gz, arquivos.tar.gz, SHA256SUMS}
set -euo pipefail

once() {
  local dir tmp
  dir="/backups/talk-$(date +%Y%m%d-%H%M)"
  tmp="$dir.parcial"
  mkdir -p "$tmp"
  MYSQL_PWD="$DB_ROOT_PASSWORD" mariadb-dump -h "$DB_HOST" -uroot --single-transaction --routines --triggers \
    --default-character-set=utf8mb4 "$DB_DATABASE" | gzip -6 >"$tmp/banco.sql.gz"
  tar -C /storage -czf "$tmp/arquivos.tar.gz" .
  (cd "$tmp" && sha256sum banco.sql.gz arquivos.tar.gz >SHA256SUMS)
  # só vira cópia válida quando terminou inteira
  mv "$tmp" "$dir"
  echo "[backup] $(date '+%d/%m/%Y %H:%M') ok: $dir ($(du -sh "$dir" | cut -f1))"
  find /backups -maxdepth 1 -type d -name 'talk-*' -mtime +"${BACKUP_KEEP_DAYS:-14}" -print -exec rm -rf {} + | sed 's/^/[backup] apagada: /'
  find /backups -maxdepth 1 -type d -name 'talk-*.parcial' -mmin +180 -exec rm -rf {} +
  copy "$dir"
}

# 1.18.5: segunda cópia em outro disco (BACKUP_COPY_DIR, montado em /copia), para não perder tudo se o SSD do Pi morrer.
# Sem BACKUP_COPY_DIR, /copia é a própria pasta /backups e nada é copiado.
copy() {
  local src=$1 name
  [[ -d /copia && ! /copia -ef /backups ]] || return 0
  name=$(basename "$src")
  if ! { rm -rf "/copia/$name.parcial" && cp -a "$src" "/copia/$name.parcial" && mv "/copia/$name.parcial" "/copia/$name"; }; then
    echo "[backup] ERRO: não consegui copiar $name para o segundo disco (BACKUP_COPY_DIR). Ele está ligado?" >&2
    return 0
  fi
  echo "[backup] copiada para o segundo disco: $name"
  find /copia -maxdepth 1 -type d -name 'talk-*' -mtime +"${BACKUP_KEEP_DAYS:-14}" -exec rm -rf {} +
}

if [[ "${1:-}" != "--loop" ]]; then
  once
  exit 0
fi

echo "[backup] agendado: todo dia às ${BACKUP_HOUR:-2}h, guardando ${BACKUP_KEEP_DAYS:-14} dias"
last=""
while true; do
  today=$(date +%Y%m%d)
  if [[ "$(date +%-H)" == "${BACKUP_HOUR:-2}" && "$last" != "$today" ]]; then
    once || echo "[backup] ERRO: a cópia de $(date '+%d/%m/%Y') falhou" >&2
    last=$today
  fi
  sleep 60
done
