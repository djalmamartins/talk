# 0009 — 2ª via do boleto com PDF, sempre à vista na conversa

- Status: Aceito
- Data: 04/12/2026
- Origem: Djalma, 04/12/2026: "um botão para quando a pessoa estiver sendo atendida, clicar, enviar a segunda via do
  boleto e ele buscar no ERP a segunda via do boleto para poder enviar".
- Relacionadas: ADR 0005 (ERP só pela API), ADR 0757 do ERP (PDF da 2ª via), ADR 0386 do ERP (2ª via para o Talk).

## Contexto

O botão "2ª via" já existia desde a 1.0.0, mas só aparecia quando o contato estava ligado a um morador do ERP e mandava
só o texto (linha digitável e Pix). Quem atende não achava o botão e o morador costuma pedir o PDF.

## Decisão

- O botão **Enviar 2ª via do boleto** aparece em toda conversa em atendimento (aberta ou na fila) para quem pode agir.
  Sem cadastro no ERP, a janela diz que o contato não foi identificado.
- O ERP continua decidindo o que pode sair (proprietário ou responsável financeiro, telefone do cadastro, até 3 boletos).
  Com mais de um, o atendente escolhe qual.
- Ao enviar, o Talk busca a lista de novo, manda o texto e, se `pdf_available` e o atendente não desmarcou, baixa o PDF
  do ERP e manda como documento logo depois. O navegador só escolhe o boleto; nunca envia o texto nem o arquivo.
- Falha do PDF não desfaz o texto: o atendente vê um aviso. Resposta do ERP que não começa com `%PDF` é recusada.

## Consequências

- `ChargeDirectory::chargePdf()` e `ErpApi::download()`; `SecondCopy::send()` passa a devolver
  `{message_id, pdf_message_id, warning}`. Testes em `SecondCopyTest` e `ErpApiTest`.
- O app de celular ainda não tem o botão (fica para uma próxima versão do app).

## Atualização 11/12/2026 (Talk 1.10.5): botão só para quem pode receber boleto
Pedido do Djalma: "quando a pessoa não tiver cadastro no ERP, não aparece enviar a segunda via de boleto. Só se ela
tiver cadastrado para receber boleto que aparece." Substitui o "sempre à vista" acima: o botão **Enviar 2ª via do
boleto** só entra na conversa quando o contato está identificado no ERP e o ERP devolve ao menos um boleto que pode
sair para ele (`GET /api/conversations/{id}/charges` com `available` e lista não vazia). A resposta fica guardada no
navegador por 2 minutos por conversa. Sem cadastro, sem vínculo de cobrança, sem boleto em aberto ou com o ERP fora do
ar, o botão não aparece. A trava do servidor (`SecondCopy::send()` recusa contato sem cadastro) continua.
