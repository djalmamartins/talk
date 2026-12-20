#!/usr/bin/env bash
# Teste de carga do Talk: "3 atendentes e 5000 mensagens em 1 hora, de 1000 pessoas" (Djalma, 13/12/2026).
# Sobe uma instalação SEPARADA (deploy/carga, projeto talk-carga), roda o teste, mede CPU/memória e desliga tudo.
# A produção continua ligada e não é tocada (outro banco, outros volumes, sem WhatsApp, sem ERP).
#
# No Raspberry Pi, fora do horário de atendimento:
#   cd ~/talk && git pull && bash tools/carga/rodar.sh
# Opções (variáveis de ambiente):
#   MENSAGENS=5000 CONTATOS=1000 MINUTOS=60 ATENDENTES=3 PENSAR=20   o teste normal
#   PICO=1          depois do normal, um pico: 1000 mensagens em 2 min (8 por segundo) para ver a margem
#   ESCADA=1        depois, degraus de 2 min cada vez mais fortes (15, 30 e 60 mensagens por segundo) até achar o limite
#                   (ESCADA_TAXAS="3 6 12" e DEGRAU_MIN=3 mudam as taxas e a duração de cada degrau)
#   HISTORICO=50000 mensagens antigas no banco antes de começar (o Pi de verdade já tem meses de conversa)
#   SIMULAR_PI4=1   num PC ou na nuvem: limita banco+site+worker a 1 núcleo (deploy/carga/simular-pi4.yml)
#   MANTER=1        não apaga a instalação de teste no fim (para olhar a tela em http://127.0.0.1:8099)
# Cenário escolas (Connect + escolas com grupos; o atalho é tools/carga/dia-escolas.sh):
#   ESCOLAS=20 EQUIPE=2   escolas, cada uma com o seu número, o seu setor e a sua equipe (diretora + secretaria)
#   GRUPOS=200 GRUPOS_PCT=60   grupos de turma/condomínio e quanto das mensagens cai neles
#   HISTORICO_GRUPOS=900000    mensagens antigas nos grupos antes de começar
#   PERFIL=escola   o movimento de um dia letivo (7h às 20h, com picos) espremido em MINUTOS (padrão: ritmo constante)
#   OBSERVADORES=21 quantas pessoas deixam a tela Grupos aberta
# Resultado: pasta deploy/carga/resultados/AAAAMMDD-HHMM (resumo.txt, recursos.csv e os JSON do teste).
set -euo pipefail
cd "$(dirname "$0")/../.."
ROOT=$PWD
MENSAGENS=${MENSAGENS:-5000}; CONTATOS=${CONTATOS:-1000}; MINUTOS=${MINUTOS:-60}; ATENDENTES=${ATENDENTES:-3}; PENSAR=${PENSAR:-20}
HISTORICO=${HISTORICO:-0}
ESCOLAS=${ESCOLAS:-0}; EQUIPE=${EQUIPE:-2}; GRUPOS=${GRUPOS:-0}; GRUPOS_PCT=${GRUPOS_PCT:-0}; HISTORICO_GRUPOS=${HISTORICO_GRUPOS:-0}
PERFIL=${PERFIL:-plano}; OBSERVADORES=${OBSERVADORES:-0}
EXTRA=(--grupos-pct="$GRUPOS_PCT" --observadores="$OBSERVADORES")
OUT="$ROOT/deploy/carga/resultados/$(date +%Y%m%d-%H%M)"
mkdir -p "$OUT"
FILES=(-f deploy/carga/docker-compose.yml)
[ "${SIMULAR_PI4:-0}" = "1" ] && FILES+=(-f deploy/carga/simular-pi4.yml)
export CARGA_TALK_KEY=${CARGA_TALK_KEY:-$(openssl rand -base64 32)}
dc() { docker compose "${FILES[@]}" "$@"; }

echo "== Teste de carga do Talk: $MENSAGENS mensagens de $CONTATOS contatos em $MINUTOS min, $ATENDENTES atendentes"
echo "   resultado em $OUT"
echo "== Montando a imagem de teste com o código desta pasta (a da produção não muda)"
docker build -q -f deploy/Dockerfile --build-arg TALK_FFMPEG="${TALK_FFMPEG:-1}" -t connect-talk-php:carga . >/dev/null

dc down -v --remove-orphans >/dev/null 2>&1 || true   # começa sempre do zero (só a instalação de teste)
limpar() {
  [ -n "${STATS_PID:-}" ] && kill "$STATS_PID" 2>/dev/null || true
  if [ "${MANTER:-0}" != "1" ]; then dc --profile carga down -v --remove-orphans >/dev/null 2>&1 || true; fi
}
trap limpar EXIT

echo "== Subindo a instalação de teste (talk-carga)"
dc up -d db app worker
for i in $(seq 1 60); do
  curl -fs "http://127.0.0.1:${CARGA_PORT:-8099}/health" >/dev/null 2>&1 && break
  sleep 2
done
dc exec -T app php bin/teste-carga.php preparar --historico="$HISTORICO" --escolas="$ESCOLAS" --equipe="$EQUIPE" \
  --grupos="$GRUPOS" --historico-grupos="$HISTORICO_GRUPOS"

# CPU e memória de cada parte a cada 5 s (+ temperatura e limitação do Pi, se houver vcgencmd)
(
  echo "hora,container,cpu_pct,mem_mb,temp_c,limitado"
  while true; do
    temp=""; thr=""
    if command -v vcgencmd >/dev/null 2>&1; then
      temp=$(vcgencmd measure_temp 2>/dev/null | tr -dc '0-9.'); thr=$(vcgencmd get_throttled 2>/dev/null | cut -d= -f2)
    fi
    docker stats --no-stream --format '{{.Name}},{{.CPUPerc}},{{.MemUsage}}' 2>/dev/null | while IFS=, read -r name cpu mem; do
      m=$(echo "$mem" | awk '{v=$1; u=v; gsub(/[0-9.]/,"",u); gsub(/[^0-9.]/,"",v); if(u=="GiB")v*=1024; else if(u=="KiB")v/=1024; else if(u=="B")v/=1048576; printf "%.0f", v}')
      echo "$(date +%H:%M:%S),$name,${cpu%\%},$m,$temp,$thr"
    done
    sleep 5
  done
) > "$OUT/recursos.csv" &
STATS_PID=$!

echo "== Teste normal (dura $MINUTOS min; o progresso aparece a cada 10 s)"
dc --profile carga run --rm -T carga rodar --mensagens="$MENSAGENS" --contatos="$CONTATOS" --minutos="$MINUTOS" \
  --atendentes="$ATENDENTES" --pensar="$PENSAR" --perfil="$PERFIL" "${EXTRA[@]}" --nome=normal | tee "$OUT/resumo.txt"
if [ "${PICO:-0}" = "1" ]; then
  echo "== Pico: 1000 mensagens em 2 min"
  dc --profile carga run --rm -T carga rodar --mensagens=1000 --contatos=300 --minutos=2 \
    --atendentes="$ATENDENTES" --pensar="$PENSAR" "${EXTRA[@]}" --nome=pico | tee -a "$OUT/resumo.txt"
fi
if [ "${ESCADA:-0}" = "1" ]; then
  DEGRAU_MIN=${DEGRAU_MIN:-2}
  for taxa in ${ESCADA_TAXAS:-15 30 60}; do
    echo "== Degrau: $taxa mensagens por segundo durante $DEGRAU_MIN min"
    dc --profile carga run --rm -T carga rodar --mensagens=$((taxa * 60 * DEGRAU_MIN)) --contatos=$((taxa * 40)) --minutos="$DEGRAU_MIN" \
      --atendentes="$ATENDENTES" --pensar="$PENSAR" "${EXTRA[@]}" --nome="degrau$taxa" | tee -a "$OUT/resumo.txt"
  done
fi
kill "$STATS_PID" 2>/dev/null || true; STATS_PID=""
dc exec -T app php bin/teste-carga.php conferir | tee -a "$OUT/resumo.txt" || true
docker cp "$(dc ps -q app)":/carga/. "$OUT/" >/dev/null 2>&1 || true
rm -f "$OUT/config.json"   # tem as senhas de teste

# pico de CPU e memória de cada parte
{
  echo
  echo "Uso do aparelho durante o teste (pior momento e média):"
  awk -F, 'NR>1 && $2 ~ /talk-carga/ { n[$2]++; c[$2]+=$3; m[$2]+=$4; if($3>cm[$2])cm[$2]=$3; if($4>mm[$2])mm[$2]=$4; if($5>t)t=$5; if($6!="" && $6!="0x0")thr=$6 }
    END { for (k in n) printf "  %-28s CPU média %5.0f%% (pior %4.0f%%)   memória média %5.0f MB (pior %5.0f MB)\n", k, c[k]/n[k], cm[k], m[k]/n[k], mm[k];
          if (t) printf "  temperatura máxima: %s °C\n", t; if (thr) printf "  ATENÇÃO: o Pi se limitou (throttled=%s): fonte fraca ou calor\n", thr }' "$OUT/recursos.csv"
  echo "  (100% = um núcleo inteiro; o Pi 4 tem 4 núcleos = 400%)"
} | tee -a "$OUT/resumo.txt"
echo "== Pronto. Resumo em $OUT/resumo.txt"
