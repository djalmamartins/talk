# Boletos do mês pelo WhatsApp (ADR 0010)

O ERP agenda (Cobrança › Envio pelo WhatsApp) e o Talk envia pelo número da **API oficial**. Este guia é o que a Connect
precisa fazer uma vez antes do primeiro envio.

## 1. Modelo na Meta

No WhatsApp Manager, crie o modelo:

- **Nome:** `boleto_mensal` · **Categoria:** Utilidade · **Idioma:** Português (BR)
- **Cabeçalho:** Documento (o Talk manda o PDF de cada boleto)
- **Corpo:**

  ```
  Olá, {{1}}! Segue o boleto do condomínio {{2}}, unidade {{3}}, referente a {{4}}.
  Valor: R$ {{5}}
  Vencimento: {{6}}
  Se preferir, abra pelo botão abaixo. Dúvidas? É só responder esta mensagem.
  ```

  Exemplos para a Meta: Maria · Residencial Jardins · A - 101 · 12/2026 · 650,00 · 10/12/2026
- **Rodapé:** Connect Condomínios
- **Botão:** Visitar site, texto "Ver boleto", URL dinâmica `https://erp.connectcondominios.com.br/boleto/{{1}}`
  (exemplo: `https://erp.connectcondominios.com.br/boleto/123.45.6.1798000000.abc`). Use o endereço público do ERP.

Depois da aprovação, no Talk: **Envio em massa › Modelos › Sincronizar** (o modelo aparece como aprovado, com
cabeçalho de documento e botão de link).

## 1b. Número que envia

Em **Conexão WhatsApp**, o número com o selo **Envia os boletos** é o que manda os boletos. Para trocar, use ⋯ ›
**Enviar os boletos por este número** (só aparece em número da API oficial, ativo, com uso "Envios em massa" ou
"Atendimento e envios"; QR Code não envia em massa). Sem escolha, ou se o escolhido for desativado, vale o primeiro
número oficial de envio em massa. O modelo `boleto_mensal` precisa estar aprovado na conta da Meta desse número.

## 1c. Número que só envia

Com uso **Só envios (não atende)**, o número dos boletos não atende: quem escreve nele recebe um aviso (uma vez por dia
por pessoa, texto editável em Conexão WhatsApp) e a conversa entra na fila pelo número da central. O atendente chama a
pessoa pela central com a mensagem rápida `/central`. Desde 01/10/2026 a Meta cobra cada resposta dentro das 24 h
depois das 1.000 grátis do mês por número (Brasil: cerca de US$ 0,0068 cada); o aviso uma vez por dia fica dentro disso.

## 2. Token do ERP

Em Configurações › Integrações do ERP, dê ao token do Talk o escopo **Enviar os boletos do mês (billing.dispatch)**.

## 3. `.env` do Talk

```
BOLETOS_ERP=on
BOLETOS_MODELO=boleto_mensal
BOLETOS_SETOR=Financeiro
BOLETOS_POR_MINUTO=40
BULK_DAILY_LIMIT=250
```

Reinicie o worker (`docker compose restart worker`).

## 4. Primeiro envio

1. No ERP, marque **Recebe boleto pelo WhatsApp** no cadastro de quem autorizou (responsável financeiro ou proprietário).
2. Em Cobrança › Envio pelo WhatsApp, confira a prévia e agende.
3. Na hora marcada, o envio aparece no Talk em **Envio em massa** com o selo "Boletos do ERP". Pausar e cancelar ficam
   ali. O resultado volta ao ERP.

## Limites da Meta

O número novo começa com 250 pessoas por 24 h; a Meta sobe para 2.000, 10.000, 100.000 e sem limite conforme o uso e a
qualidade. O Talk usa 95% do limite e continua no dia seguinte quando passa. Qualidade baixa (vermelha) pausa os envios
do número até alguém retomar. Fonte: https://developers.facebook.com/docs/whatsapp/messaging-limits
