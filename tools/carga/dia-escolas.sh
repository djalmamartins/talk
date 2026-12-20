#!/usr/bin/env bash
# Teste "Connect + 20 escolas, 50 mil interações por dia" (pedido do Djalma, 20/12/2026). Usa o tools/carga/rodar.sh.
#
# O que simula: 21 números de WhatsApp (Connect + 20 escolas), cada escola com o seu setor e a sua equipe (diretora e
# secretaria) e a Connect com 3 atendentes: 43 pessoas com o Talk aberto, 21 delas também com a tela Grupos aberta.
# 200 grupos (turmas e condomínios). 60% das mensagens caem nos grupos, em rajadas (recado e respostas dos pais);
# o resto são atendimentos de 4000 pessoas (1/3 Connect, 2/3 escolas). Antes de começar, o banco recebe um mês de
# movimento (300 mil mensagens de atendimento e 900 mil de grupos), para não testar num banco vazio.
#
# Por padrão espreme o DIA INTEIRO (50 mil mensagens, 7h às 20h com os picos de um dia letivo) em 1 HORA: 13 vezes mais
# rápido que a vida real. Se aguentar isso, aguenta o dia de verdade com sobra.
#   bash tools/carga/dia-escolas.sh                     o dia em 1 hora (~1h30 com o preparo)
#   MINUTOS=780 bash tools/carga/dia-escolas.sh         o dia no ritmo real (13 horas)
#   RAPIDO=1 bash tools/carga/dia-escolas.sh            teste de 3 min só para ver se tudo funciona
# No Raspberry Pi: fora do horário de atendimento (a produção continua ligada e não é tocada). Num PC ou na nuvem,
# SIMULAR_PI4=1 limita o Talk a um núcleo, como no teste de 13/12.
set -euo pipefail
cd "$(dirname "$0")/../.."
if [ "${RAPIDO:-0}" = "1" ]; then
  export MENSAGENS=${MENSAGENS:-1500} MINUTOS=${MINUTOS:-3} HISTORICO=${HISTORICO:-0} HISTORICO_GRUPOS=${HISTORICO_GRUPOS:-0}
fi
export MENSAGENS=${MENSAGENS:-50000} CONTATOS=${CONTATOS:-4000} MINUTOS=${MINUTOS:-60} ATENDENTES=${ATENDENTES:-43}
export ESCOLAS=${ESCOLAS:-20} EQUIPE=${EQUIPE:-2} GRUPOS=${GRUPOS:-200} GRUPOS_PCT=${GRUPOS_PCT:-60} OBSERVADORES=${OBSERVADORES:-21}
export PERFIL=${PERFIL:-escola} HISTORICO=${HISTORICO:-300000} HISTORICO_GRUPOS=${HISTORICO_GRUPOS:-900000}
exec bash tools/carga/rodar.sh
