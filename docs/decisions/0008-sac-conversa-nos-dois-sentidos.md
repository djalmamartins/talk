# 0008 — Conversa do chamado nos dois sentidos com o SAC do ERP

- Situação: Aceito (29/11/2026, pedido do Djalma: "fazer toda a movimentação pelo ERP")
- Relacionadas: ADR 0005 (Talk no Pi, ERP só pela API), ADR 0006 (produção, login pelo ERP), ADR 0634 e 0690 do ERP

## Contexto
Desde a 1.4.0 o atendente abre o chamado no SAC pelo botão **Abrir chamado**, e o chamado continua no SAC depois que a
conversa é encerrada no Talk. O ERP já tinha o feed das respostas (`GET /talk/tickets?after=`) e a entrada das mensagens do
cliente (`POST /talk/tickets/{id}/messages`), mas o Talk não usava nenhum dos dois: a resposta da equipe do SAC não chegava
ao cliente e a resposta do cliente não chegava ao SAC.

## Decisão
1. O worker (`SacSync`, a cada `SAC_SYNC_SECONDS`) lê o feed e manda cada resposta pública da equipe ao cliente pelo
   WhatsApp, assinada com o primeiro nome e o número do chamado. Fica na conversa aberta da pessoa naquele número (que
   passa a acompanhar o chamado) ou, sem conversa aberta, na conversa do chamado, que continua encerrada.
2. O que o cliente escreve **depois** de aberto o chamado entra no chamado como resposta de quem pediu, até 48 h depois de
   chegar. Arquivo vai como indicação (o arquivo fica no Talk). O que o atendente responde ao cliente no Talk entra como
   nota interna (`from: staff`, ADR 0727 do ERP), sem a assinatura, sem mudar a situação.
3. Se o cliente responde numa conversa nova até 48 h depois de uma resposta do SAC, a conversa nova herda o chamado.
   Encerrar essa conversa não encerra o chamado.
4. O cadastro do contato no ERP é conferido de novo a cada 12 h; sem resposta do ERP, fica o que já se sabia.
5. O painel da conversa mostra a situação do chamado agora no SAC.
6. Na primeira volta (Talk novo ou recém-ligado) só se marca o cursor: nada antigo é reenviado ao cliente.

## Consequências
- Nenhuma tabela nova; migração 031 acrescenta colunas. `SAC_SYNC=off` desliga.
- ERP fora do ar: tenta de novo na próxima volta, na mesma ordem.
