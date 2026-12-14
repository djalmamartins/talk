# Teste de carga do Talk

Pedido do Djalma (13/12/2026): "3 pessoas atendendo e 5000 mensagens, em 1 hora, de umas 1000 pessoas. O Pi aguenta?"

## Resposta curta

**Aguenta com muita folga**, desde que esta versão (com a correção abaixo) esteja instalada. No teste de 1 hora,
nenhuma das 5000 mensagens se perdeu e não houve nenhum erro. Cada mensagem apareceu na tela dos atendentes em menos de 1 s,
e as telas responderam em uns 35 ms (95% dos casos). Banco, site e worker usaram em média **menos de 10% de um núcleo**
do computador de teste.

O teste achou um problema de verdade, que aparece em rajadas: **a partir de umas 15 mensagens por segundo de
contatos novos**, duas entradas no banco travavam uma à outra (deadlock). Uma delas virava erro 500 no webhook e
**a mensagem se perdia**. Isso pode acontecer na vida real quando o WhatsApp reconecta e despeja de uma vez as
mensagens acumuladas. A correção vai junto: a entrada da mensagem tenta de novo sozinha (até 6 vezes). Depois dela,
os degraus de 15 e 30 mensagens por segundo passaram sem nenhum erro.

## Como foi o teste (nuvem, 13/12/2026)

- Instalação separada (`deploy/carga`), com a mesma imagem e as mesmas configurações da produção (MariaDB 11.4 com
  256 MB, Apache, worker separado, Jack desligada, fila do Geral, avaliação ligada). Antes de começar, o banco recebeu
  50 mil mensagens antigas (`HISTORICO=50000`), para não testar num banco vazio.
- **"Fingindo ser o Pi 4"** (`deploy/carga/simular-pi4.yml`): banco, site e worker dividem **um único núcleo** do
  computador da nuvem, com 768 MB de memória para o banco e 768 MB para o site. O gerador de carga fica em outros núcleos.
  A conta é aproximada: um núcleo de PC atual faz mais ou menos o trabalho dos 4 núcleos ARM do Pi 4.
- O "WhatsApp" manda os webhooks da Evolution (`messages.upsert`) no horário marcado, sem esperar a resposta anterior,
  e os clientes usam números de teste (DDD 00, que nunca saem do Talk).
- Cada atendente faz o que a tela Atendimentos faz (`app.js`). O tempo real (`/events`) fica aberto. A cada evento,
  a tela recarrega a lista Meus, a fila e a conversa aberta. O sino pergunta a cada 15 s. O atendente pega o mais
  antigo da fila, abre, responde duas vezes (20 s para escrever cada resposta) e encerra.

## Resultados

| Cenário | Mensagens | Webhook (95%) | Aparecer na tela (95%) | Telas (95%) | Erros | Veredito |
|---|---|---|---|---|---|---|
| **Pedido: 1 hora** (1,4/s, 1000 contatos) | 5000 de 5000 | 27 ms | 0,95 s | 35 ms | 0 | aguenta com folga |
| Pico: 1000 em 2 min (8/s) | 1000 de 1000 | 24 ms | 0,95 s | 36 ms | 0 | aguenta com folga |
| Degrau 15/s **antes** da correção | 1797 de 1800 | 30 ms | 0,95 s | 42 ms | 3 perdidas | não aguenta |
| Degrau 30/s **antes** da correção | 3544 de 3600 | 42 ms | 0,95 s | 51 ms | 56 perdidas | não aguenta |
| Degrau 60/s **antes** da correção | 6859 de 7200 | 49 ms | 0,94 s | 74 ms | 341 perdidas | não aguenta |
| Degrau 15/s **com** a correção | 1800 de 1800 | 30 ms | 0,95 s | 42 ms | 0 | aguenta com folga |
| Degrau 30/s **com** a correção | 3600 de 3600 | 38 ms | 0,94 s | 47 ms | 0 | aguenta com folga |
| Degrau 60/s **com** a correção | 7195 de 7200 | 62 ms | 13,7 s | 60 ms | 5 perdidas | limite |

A 60 mensagens por segundo (43 vezes o pedido) aparecem os dois limites desta versão. Primeiro, ainda se perdem
algumas mensagens (5 de 7200), mesmo tentando 6 vezes. Segundo, o tempo real atrasa uns 12 s. Ele lê no máximo 100
eventos por segundo, e cada mensagem de contato novo gera 2 eventos. O PR #39 corrige esse atraso: com o lote cheio,
o tempo real lê de novo sem esperar. Para acabar de vez com o travamento, a entrada da mensagem teria de rodar em
READ COMMITTED, travando a linha do contato. Fica anotado, porque 60 por segundo está muito longe do uso real.

"Aparecer na tela" fica perto de 1 s porque o tempo real olha o banco uma vez por segundo (`SseStream`). Não é demora.

Uso do aparelho no teste de 1 hora (100% = um núcleo do computador de teste):

| Parte | CPU média | CPU no pior momento | Memória (pior) |
|---|---|---|---|
| Banco (MariaDB) | 7% | 13% | 164 MB |
| Site (Apache + PHP) | 2% | 17% | 60 MB |
| Worker | 0% | 5% | 10 MB |

Mesmo multiplicando por 5 (o Pi é mais lento por núcleo), o Talk usaria em média menos de meio núcleo dos 4 do Pi.

No fim da hora havia ~950 conversas na fila. É o esperado: 3 pessoas não atendem 1000 clientes em 1 hora (no teste,
foram 177 atendimentos). Mesmo assim, as telas continuaram rápidas, porque as listas mostram no máximo 50 (Atendimentos)
ou 200 (Fila) conversas. Com 400 na fila, a tela Fila baixava uns 120 KB a cada atualização. Pela internet do escritório
isso é aceitável, mas é o ponto que mais cresce quando a fila enche.

## O que o teste NÃO mede (onde o Pi de verdade pode apertar)

1. **O motor do WhatsApp (Evolution + Postgres)** não estava no teste. No Pi, ele recebe as mesmas 5000 mensagens
   e guarda cada uma (`DATABASE_SAVE_DATA_NEW_MESSAGE=true`). É Node.js e costuma pesar mais que o Talk. Por isso
   vale rodar o teste no Pi de verdade (abaixo) e olhar o `docker stats` do `whatsapp` num dia de movimento.
2. **O ERP:** com números de teste, o Talk não consulta o ERP. Na vida real, cada contato novo faz uma consulta ao ERP
   **dentro** da entrada da mensagem. Se o ERP estiver lento, o webhook fica lento junto (o PR #39 limita isso a 3 s).
3. **Fotos, áudios e documentos:** o teste só usa texto. O worker baixa as mídias, e o áudio é convertido com o
   ffmpeg (cópia M4A para o iPhone), o que pesa no Pi. Uma rajada de áudios merece um teste próprio.
4. **Cartão SD:** se o banco do Pi estiver num cartão SD, cada gravação espera o cartão. Com SSD não há problema.

## Rodar no Raspberry Pi (fora do horário de atendimento)

A produção continua ligada e não é tocada: o teste sobe outra instalação (`talk-carga`), com outro banco e sem
WhatsApp, e apaga tudo no fim.

```bash
cd ~/talk && git checkout main && git pull
PICO=1 bash tools/carga/rodar.sh          # 1 hora + pico de 2 min (~1h10)
```

Variações (variáveis antes do comando):

| Variável | Padrão | O que faz |
|---|---|---|
| `MENSAGENS` `CONTATOS` `MINUTOS` | 5000, 1000, 60 | o teste principal |
| `ATENDENTES` `PENSAR` | 3, 20 | quantos atendentes e quantos segundos cada resposta leva |
| `PICO=1` | desligado | depois, 1000 mensagens em 2 min |
| `ESCADA=1` | desligado | depois, degraus de 15, 30 e 60 mensagens por segundo (2 min cada) |
| `HISTORICO=50000` | 0 | mensagens antigas no banco antes de começar |
| `SIMULAR_PI4=1` | desligado | só num PC ou na nuvem: limita a 1 núcleo (NÃO use no Pi) |
| `MANTER=1` | desligado | não apaga a instalação de teste (tela em http://127.0.0.1:8099) |

Teste rápido de 2 minutos, para ver se tudo funciona: `MENSAGENS=200 CONTATOS=50 MINUTOS=2 bash tools/carga/rodar.sh`.

O resultado fica em `deploy/carga/resultados/AAAAMMDD-HHMM/`: `resumo.txt` (o que importa), `recursos.csv` (CPU,
memória, temperatura e limitação do Pi a cada 5 s) e os JSON com todos os números. No Pi, o resumo também mostra a
temperatura máxima e avisa se o Pi se limitou por calor ou por fonte fraca (`vcgencmd get_throttled`).

Por partes, dentro da instalação de teste: `php bin/teste-carga.php preparar|rodar|conferir` (veja o topo do arquivo).
O `preparar` e o `conferir` recusam rodar fora dela (`TALK_CARGA=1`).
