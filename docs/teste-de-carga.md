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

## Connect + 20 escolas: 50 mil interações por dia (20/12/2026)

Pergunta do Djalma: "o Raspberry aguenta a Connect (1.200 pessoas) e a Cartilha (20 escolas de uns 150 alunos, com
diretora e secretaria), entre escolas, turmas e grupos, umas 50 mil interações por dia?"

### Resposta curta

**O Talk (site + banco) aguenta, com esta versão (1.24.2).** O dia inteiro, 50 mil mensagens, espremido em 1 hora
(13 vezes mais rápido que a vida real, picos de 20 mensagens por segundo) passou com as telas respondendo em 0,2 s e
a mensagem aparecendo na tela em menos de 1 s (95% dos casos). No ritmo real (pico de ~1,5 mensagem por segundo), e
até 12 por segundo, não houve nenhum erro.

O que pode NÃO caber no Pi não é o Talk: é o **motor do WhatsApp com 21 números** (Evolution + Postgres), a
**memória** (Pi de 4 GB fica apertado) e o **disco**, por causa das fotos e áudios dos grupos (veja abaixo).

O teste achou e corrige dois problemas que só aparecem com muita gente e muitos grupos:

1. **Limite de conexões do banco.** Cada pessoa com o Talk aberto segura uma conexão de tempo real; com 43 pessoas
   (e 21 delas também com a tela Grupos aberta) o MariaDB passava do limite padrão de 151 conexões e as telas davam
   erro ou travavam até 30 s. Agora o banco aceita 300 (`--max-connections`, `DB_MAX_CONNECTIONS` no `.env`).
2. **Rajada no mesmo grupo travava o banco (deadlock).** A professora manda um recado, 20 pais respondem em seguida e
   vários atendentes estão com o grupo aberto: duas entradas no mesmo grupo travavam uma à outra e **a mensagem do
   grupo se perdia** (erro 500 no webhook). Agora a entrada da mensagem de grupo trava o grupo antes de gravar (uma
   depois da outra) e tenta de novo se travar, e abrir o grupo só zera "novas" quando há novas. Antes da correção,
   280 mensagens de grupo deram erro nos primeiros minutos do dia espremido; depois, nenhuma.

### Como foi

`bash tools/carga/dia-escolas.sh` (nuvem, `SIMULAR_PI4=1`: banco, site e worker num núcleo só, como no teste de 13/12):

- **21 números** de WhatsApp: Connect + 20 escolas. Cada escola com o seu setor e a sua equipe (diretora e
  secretaria), que só vê a fila dela; a Connect com 3 atendentes. **43 pessoas** com Atendimentos aberto, 21 delas
  também com a tela **Grupos** aberta (uma aba a mais).
- **200 grupos** (turmas e condomínios). **60% das mensagens nos grupos**, em rajadas (recado + 3 a 25 respostas
  seguidas no mesmo grupo); o resto em atendimentos de 4.000 pessoas (1/3 Connect, 2/3 escolas).
- Banco com **um mês de histórico** antes de começar: 300 mil mensagens de atendimento e 900 mil de grupo.
- **Dia letivo**: das 7h às 20h, com picos na entrada (10% do dia), no almoço (11%) e na saída (9%).

### Resultados (com as correções, exceto onde diz "antes")

| Cenário | Mensagens | Pico | Webhook (95%) | Na tela (95%) | Telas (95%) | Perdidas | Veredito |
|---|---|---|---|---|---|---|---|
| Hora de pico real, 15 min (antes) | 1375 | 1,5/s | 111 ms | 0,96 s | 149 ms | 0 | aguenta (erros só na partida) |
| Degrau 3/s, 4 min (antes) | 720 | 3/s | 122 ms | 0,92 s | 150 ms | 0 | aguenta com folga |
| Degrau 6/s, 4 min (antes) | 1440 | 6/s | 105 ms | 0,93 s | 123 ms | 0 | aguenta com folga |
| Degrau 12/s, 4 min (antes) | 2880 | 12/s | 173 ms | 0,94 s | 196 ms | 0 | aguenta com folga |
| Dia inteiro em 1 hora (antes) | parado aos 9 min | 18/s | — | — | — | 280 com erro (grupo) | não aguenta |
| **Dia inteiro em 1 hora** | **50.000** | **20/s** | **254 ms** | **0,94 s** | **217 ms** | **3** | **aguenta** |

As 3 perdidas do dia espremido foram mensagens de atendimento no pico de 20 por segundo (13 vezes o real), o mesmo
travamento de contatos novos que o teste de 13/12 já tinha achado a partir de 60 por segundo. No ritmo real não
acontece. Na partida (as 64 telas abrindo ao mesmo tempo, com o banco ainda frio) o webhook chega a demorar alguns
segundos no primeiro minuto, sem perder nada.

Uso do "Pi" no dia espremido (100% = o núcleo que faz o papel do Pi 4 inteiro):

| Parte | CPU média | CPU no pior momento | Memória (pior) |
|---|---|---|---|
| Banco (MariaDB) | 58% | 86% | 504 MB |
| Site (Apache + PHP) | 24% | 50% | 372 MB |
| Worker | 0% | 5% | 11 MB |

O peso não vem de uma consulta lenta: vem das **telas abertas**. Cada mensagem faz as telas de quem pode vê-la
recarregar, e cada tela aberta pergunta ao banco uma vez por segundo se há novidade. São umas 80 consultas por
segundo só de 64 telas paradas. Por isso a hora de pico real (1,5/s) já usa metade do núcleo e 12/s usa só um pouco
mais. Hoje a tela Grupos de todo mundo recebe a mensagem de todos os grupos; no Talk 2.0 (uma conta por empresa), cada
escola só recebe a dela, e isso cai muito.

Banco: 1,5 milhão de mensagens ocupam ~330 MB. 50 mil por dia são ~11 MB por dia, ~4 GB por ano, sem contar arquivos.

### O que este teste NÃO mede e pode não caber no Pi

1. **O motor do WhatsApp com 21 números.** Cada número é uma conexão permanente com o WhatsApp dentro da Evolution
   (Node.js), com as chaves e o cache dele em memória, mais o Postgres gravando cada mensagem. Não dá para medir na
   nuvem sem 21 celulares. Para estimar, olhe no Pi hoje (1 ou 2 números) `docker stats --no-stream` e veja a memória do
   `whatsapp` e do `whatsapp-db`; multiplique a parte do `whatsapp` pelo número de celulares.
2. **Memória.** Só o Talk usou ~0,9 GB no pior momento. Com a Evolution de 21 números, o Postgres, o Caddy e o sistema,
   um Pi 4 de **4 GB fica no limite**; de **8 GB** é o mínimo para tentar.
3. **Fotos, áudios e vídeos dos grupos.** O teste é só texto. O worker baixa toda mídia dos grupos para o disco do Pi.
   Se 1 em cada 10 mensagens de grupo for foto ou áudio (~150 KB), são ~450 MB por dia, ~160 GB por ano: precisa de
   SSD e de uma regra para apagar mídia antiga. O áudio também passa pelo ffmpeg, que pesa no Pi.
4. **ERP e a Cartilha.** Com números de teste, o Talk não consulta o ERP. Hoje o Talk só sabe falar com um sistema
   (o ERP da Connect); as escolas dependem do Talk 2.0.

### Rodar no Pi

Fora do horário de atendimento (a produção continua ligada e não é tocada):

```bash
cd ~/talk && git checkout main && git pull
RAPIDO=1 bash tools/carga/dia-escolas.sh     # 3 min, só para ver se funciona
bash tools/carga/dia-escolas.sh              # o dia inteiro espremido em 1 hora (~1h20 com o preparo)
```

No Pi o resumo mostra também a temperatura e se ele se limitou (calor ou fonte). Não use `SIMULAR_PI4=1` no Pi.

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
| `ESCOLAS` `EQUIPE` | 0, 2 | escolas, cada uma com número, setor e equipe próprios |
| `GRUPOS` `GRUPOS_PCT` `OBSERVADORES` | 0, 0, 0 | grupos, % das mensagens nos grupos e pessoas com a tela Grupos aberta |
| `HISTORICO_GRUPOS` | 0 | mensagens antigas nos grupos antes de começar |
| `PERFIL=escola` | constante | o movimento de um dia letivo (7h às 20h, com picos) espremido em `MINUTOS` |
| `ESCADA_TAXAS` `DEGRAU_MIN` | "15 30 60", 2 | taxas e duração dos degraus do `ESCADA=1` |

Teste rápido de 2 minutos, para ver se tudo funciona: `MENSAGENS=200 CONTATOS=50 MINUTOS=2 bash tools/carga/rodar.sh`.

O resultado fica em `deploy/carga/resultados/AAAAMMDD-HHMM/`: `resumo.txt` (o que importa), `recursos.csv` (CPU,
memória, temperatura e limitação do Pi a cada 5 s) e os JSON com todos os números. No Pi, o resumo também mostra a
temperatura máxima e avisa se o Pi se limitou por calor ou por fonte fraca (`vcgencmd get_throttled`).

Por partes, dentro da instalação de teste: `php bin/teste-carga.php preparar|rodar|conferir` (veja o topo do arquivo).
O `preparar` e o `conferir` recusam rodar fora dela (`TALK_CARGA=1`).
