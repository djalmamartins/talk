# 0010 — Boletos do mês agendados no ERP, enviados pelo número da API oficial

- Status: Aceito
- Data: 07/12/2026
- Origem: Djalma, 07/12/2026: "Esse envio em massa precisa conversar com o ERP, porque o ERP precisa cadastrar agendamento
  para o envio dos boletos, e aí os boletos têm que ir em PDF já num padrão. [...] O Talk tem que gerenciar esses envios
  para poder conseguir enviar da forma mais rápida possível, sem que ele bloqueie." Proposta aprovada no cartão
  ("Aprovar e começar").
- Relacionadas: ADR 0003 e 0005 (ERP só pela API), ADR 0009 (2ª via com PDF), decisão de 14/11/2026 (WhatsApp híbrido:
  QR Code no atendimento, API oficial no envio em massa); ERP: ADR 0805 (agendamento e opt-in), 0757 (link /boleto/{token}).

## Contexto

O Talk já tinha o envio em massa só pela API oficial (modelo aprovado, ritmo por minuto, SAIR/PARAR, situação pelo
webhook), mas a lista vinha de etiqueta ou planilha colada. Os boletos são do ERP (fonte da verdade, decisão de
01/12/2026), e o ERP agora agenda o envio por condomínio e mês (tela Cobrança › Envio pelo WhatsApp).

Sobre "não ser bloqueado": o WhatsApp restringe o número por denúncias e bloqueios dos destinatários, não por "volume
escondido". O caminho seguro é o que a Meta oferece: número da API oficial, modelo de **utilidade** aprovado, só para
quem autorizou, dentro do limite que a Meta dá ao número. **Nada aqui foi desenhado para burlar a detecção.** O número
do QR Code (atendimento) não faz envio em massa.

## Decisão

1. **Puxar do ERP** (`BoletosDoErp`, worker a cada `BOLETOS_SYNC_SECONDS`, `BOLETOS_ERP=on`, escopo `billing.dispatch`):
   `POST /talk/billing-dispatches/claim` devolve os envios na hora; cada agendamento novo vira um envio em massa
   `kind = boletos` (uma vez só, `erp_dispatch_id` único), no primeiro número oficial de envio em massa, com o modelo
   `BOLETOS_MODELO` aprovado e respostas no setor `BOLETOS_SETOR` (Financeiro). Um destinatário por boleto: o dono de
   duas unidades recebe os dois.
2. **Padrão da mensagem** (modelo `boleto_mensal`, categoria UTILITY, pt_BR; texto em `docs/boletos-whatsapp.md`):
   cabeçalho DOCUMENT com o PDF do boleto (`boleto-AAAA-MM-unidade.pdf`), corpo com {{1}} primeiro nome, {{2}}
   condomínio, {{3}} unidade, {{4}} mês, {{5}} valor e {{6}} vencimento, e botão "Ver boleto" com URL dinâmica
   `https://<ERP>/boleto/{{1}}` (o `link_token` assinado do ERP). "Buscar modelos" agora guarda o tipo do cabeçalho e se
   há botão de link.
3. **PDF na hora de enviar**: `GET /talk/billing-dispatches/{id}/items/{item}/pdf`; sobe na Meta e manda pelo id. 404
   (pago ou fora da lista) = "não enviado"; ERP fora do ar = tenta de novo em 5 minutos.
4. **Ritmo e limite** (`BulkLimits`, vale para todo envio em massa): lê da Meta, a cada 10 minutos, a qualidade e o
   limite de pessoas por 24 h do número (`TIER_250`, `TIER_2K`, …; sem resposta, `BULK_DAILY_LIMIT`). Usa 95% do
   limite, contando quem recebeu nas últimas 24 h em todos os envios do número; passou, espera a janela andar e continua
   sozinho. Qualidade RED pausa os envios do número com o motivo. Erros da Meta: 130429/131056 (ritmo) = tenta de novo
   em 2 minutos; 131048 (spam), 131031 (conta bloqueada) e 368 = pausa com o motivo. Ritmo por minuto:
   `BOLETOS_POR_MINUTO` (40, abaixo do limite de pedidos do token do ERP).
5. **Resultado ao ERP**: `POST /talk/billing-dispatches/{id}/results` com o que mudou (enviado, entregue, lido, falhou,
   não enviado e o motivo) e `finished` quando o envio termina ou é cancelado; status atrasado da Meta ainda vai por 3
   dias.
6. Pausar, retomar e cancelar ficam na tela **Envio em massa**, que mostra o selo "Boletos do ERP" e o motivo da pausa.

## Consequências

- Antes do primeiro envio: número da API oficial verificado, modelo `boleto_mensal` aprovado na Meta, "Buscar modelos"
  no Talk, escopo `billing.dispatch` no token e `BOLETOS_ERP=on`.
- A Meta cobra por mensagem de utilidade (por conta da Connect).
- Riscos: a Meta pode mudar o nome do campo de limite (o Talk cai no `BULK_DAILY_LIMIT`); o PDF passa pela Meta e fica
  30 dias lá (como a 2ª via).

## Testes

`tests/Integration/BoletosDoErpTest.php`: regras puras, desligado não chama o ERP, importa uma vez com as variáveis,
quem pediu SAIR fica de fora, sem modelo aprovado não importa, PDF no cabeçalho e link no botão, boleto pago não sai,
resultado e fim ao ERP, limite de 24 h, qualidade baixa pausa, ritmo da Meta tenta depois e spam pausa.

## Atualização 08/12/2026 (Talk 1.10.2)

O supervisor escolhe o número que envia os boletos em Conexão WhatsApp (⋯ › Enviar os boletos por este número),
guardado em `talk_settings.boletos_channel`. Só vale número ativo da API oficial com uso de envio em massa; se o
escolhido deixar de valer, volta a regra anterior (primeiro número oficial de envio em massa). Decisão do mesmo dia:
o ERP continua só agendando e o Talk continua buscando (sem API nova no Talk para o ERP chamar).

## Atualização 11/12/2026 (Talk 1.10.2): número que só envia

Pedido do Djalma: a Connect trabalha com dois números, o SAC (central de atendimento, QR Code) e o financeiro (API
oficial, boletos). O financeiro não atende: com uso "Só envios (não atende)", a mensagem que chega nele vai para uma
conversa no número da central, a pessoa recebe um aviso pelo próprio número dos boletos no máximo uma vez a cada 24 h
(`ConversationService::SEND_ONLY_HOURS`), e responder por ele é recusado. Desde 01/10/2026 a Meta cobra as mensagens de
serviço depois das 1.000 grátis por mês por número; o aviso limitado e o atendimento pela central (QR Code, sem cobrança
da Meta) mantêm o custo baixo. O atendente chama pela central com a mensagem rápida `/central`.
