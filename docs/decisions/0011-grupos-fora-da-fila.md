# 0011 — Grupos do WhatsApp fora da fila: tela Grupos para acompanhar, responder e criar enquete

- Status: Aceito
- Data: 11/12/2026
- Origem: Djalma, 11/12/2026: "o pessoal no grupo começa a conversar, aí ele vai abrir um atendimento aqui para a gente
  ou não? [...] A ideia era que ele não abrisse um atendimento [...] no menu tivesse um menu grupos e a gente conseguisse
  abrir e ver só o que está acontecendo dentro do grupo ali, e aí se alguém marcar a gente responde para ele, mas sem
  abrir chamada, sem entrar na fila." Depois: "eu preciso criar enquetes dentro dos grupos. Isso só dentro de grupos."

## Contexto

Até a 1.10.4 o `EvolutionGateway` descartava toda mensagem de grupo (`@g.us`): não abria atendimento, mas também não
aparecia em lugar nenhum, e ninguém via quando um morador marcava a Connect no grupo do condomínio.

## Decisão

1. **Grupo nunca vira atendimento.** O parser da Evolution devolve `GroupMessage` (não `InboundMessage`) e o
   `WebhookHandler` manda para o `GroupService`, que não toca em `talk_conversations`, `talk_contacts`, `talk_outbox`,
   protocolo TLK, SAC, menu de setores, horário ou avaliação. A API oficial ignora mensagem com `group_id`.
2. **Tabelas próprias** (migração 036): `talk_groups`, `talk_group_messages`, `talk_group_polls`.
3. **Menu Grupos** (`/grupos`, toda a equipe com acesso ao Talk): lista dos grupos com novas e marcações, conversa do
   grupo, responder (citando a mensagem, se quiser) e "Já vi" para dar a marcação por vista sem responder.
4. **Marcação da Connect** = menção ao número do canal (com e sem o 9), menção ao LID que o Talk aprende quando a Connect
   escreve no grupo pelo celular, ou resposta a uma mensagem da Connect. Fica em verde (#12804A) até alguém responder
   pelo Talk ou pelo celular, entra no sino e na bolinha do menu.
5. **Enquete só em grupo** (`POST /message/sendPoll` da Evolution): pergunta, 2 a 12 opções, uma ou várias escolhas.
6. Envio na hora (sem a `talk_outbox`): quem responde vê o erro na tela se o número estiver fora.
7. **Votos da enquete como prova no ERP** (escolha do Djalma em 11/12/2026: "Registro de prova no ERP"). O grupo é ligado
   a um condomínio do ERP; a enquete pode ser ligada a uma assembleia não encerrada (e a um item da pauta). Os votos
   (`pollUpdateMessage`, decifrado pela Evolution 2.3.7+) ficam em `talk_group_poll_votes` (migração 037), só para
   enquetes criadas pelo Talk e só com opções da enquete. O worker registra a enquete (`POST /talk/polls`) e manda os
   votos (`POST /talk/polls/{id}/votes`), idempotente pelo id do Talk. No ERP é prova anexada à assembleia (ADR 0825 do
   ERP), **não** voto oficial: a apuração da assembleia não muda. Escopo do token: `polls.write`.

## Pendente

- Enquete enviada antes da Evolution 2.3.7 não tem os votos lidos (a Evolution não guardava a enquete criada).
- Quem vota por um número com LID sem telefone vai ao ERP sem unidade; o ERP liga pelo telefone quando há.
- Mídia de grupo (foto, áudio, arquivo) aparece só como "📷 Foto"/"🎤 Áudio"; ver no celular da Connect.
- Nome do grupo vem da Evolution (`/group/findGroupInfos`) na primeira vez que a lista abre.
- O app do celular ainda não tem a tela Grupos.
