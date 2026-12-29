# Changelog

## [1.27.0] — 2026-12-29 — segurança do kit do ERP
Pedido (29/12/2026): replicar no Talk a segurança criada no Connect ERP (kit de segurança, versão 1.0, ERP 1.12.108).
Login, senha, 2FA e permissões continuam no ERP; aqui entra só o que é do Talk. Comparação completa em
docs/seguranca.md.
### Segurança
- **IP real atrás do túnel**: o Talk usava o primeiro IP do X-Forwarded-For, que o próprio navegador escreve (a
  Cloudflare só põe o IP real no fim). Quem trocava o cabeçalho a cada pedido driblava o limite de login por IP. Agora vale
  o primeiro IP, lido da direita, que não é de proxy confiável (`TRUSTED_PROXIES`; vazio = rede interna do Docker).
- **Trava contra robôs** antes de qualquer rota: ferramentas de ataque (sqlmap, nikto…) e robôs de IA = 403; sondagem
  (wp-login.php, .env, .git, .php solto…) = 404 e 10 sondagens na hora bloqueiam o IP até a hora fechar; excesso de
  pedidos em 5 min (logado 1.500 por pessoa/aparelho; sem login: API 600, formulário 120, página 900, teto 3.000 por IP).
  Webhook da Evolution/Meta, /health e o tempo real (/events) ficam fora; o app do celular conta por aparelho.
  `BOT_GUARD=off` só para teste de carga (o deploy/carga já vem assim). No laboratório, sem contadores.
- **Prova de pessoa na tela de entrada**: campo armadilha escondido e tempo mínimo de 1,5 s desde que a tela abriu.
- **Limite de tentativas** igual ao do ERP (6 por conta e 30 por IP em 15 min), com e-mail e IP só em HMAC (nada em
  texto em talk_login_attempts) e trava da conta durante a conferência (pedidos simultâneos não passam juntos).
- **Senha própria do Talk** (só `TALK_LOGIN=senha` e laboratório): regra do ERP, de 10 a 30 caracteres com maiúscula,
  minúscula, número e símbolo, sem nome, e-mail, Connect/Talk, ano, sequência nem senha vazada (Have I Been Pwned por
  k-anonimato, fora do ar = passa). Vale para senha nova; a antiga continua entrando. Conta que não existe também
  confere um hash (tempo igual) e a mensagem é única: "Credenciais inválidas. Confira os dados e tente novamente."
- Cabeçalhos: `X-Robots-Tag: noindex` em tudo, robots.txt fechado e `Permissions-Policy` (só a própria tela usa o
  microfone; câmera e localização desligadas).
- Teste que varre o código e falha o build com eval/unserialize, shell, SQL com $_GET/$_POST, filtro que vira
  entidade na entrada, proc_open fora do MediaStore e $_FILES fora do index.php.
### Testes
- Novos: tests/Unit/SecurityKitTest.php (senha, IP, robôs, limites, varredura) e mais casos em TeamServiceTest.
  Passeio no servidor PHP de verdade: envio em 0 s e armadilha recusados, login normal entra, sqlmap/GPTBot 403,
  .env 404, 10 sondagens com X-Forwarded-For falso bloqueiam o IP real, webhook e /health seguem, 7ª senha errada 429.
- Sem migração.
## [1.26.0] — 2026-12-20 — recolher os dados do contato
Djalma (15/12/2026): "poderia ter a opção abrir e fechar dados do usuário, desliza para direita e fica uma mini barra".
### Adicionado
- Atendimentos no PC (3 colunas: tela a partir de 1367 px, ou a partir de 1195 px com o menu recolhido): botão de seta no
  canto do painel **Dados do contato**. Ele desliza para a direita e vira uma mini barra com "Dados do contato" na vertical;
  a conversa ganha a largura. Clicar na barra (ou na seta) abre de novo. "Dados do contato" no menu ⋯ também reabre.
- A escolha fica guardada no navegador (`talk.side`), então vale para as próximas conversas e ao recarregar.
- Tablet (dados embaixo) e celular (gaveta) continuam iguais: o botão não aparece. Sem animação para quem pede menos
  movimento no sistema. Só CSS e JS, sem migração.
## [1.25.0] — 2026-12-20 — tiques de entregue e lido, como no WhatsApp (app 1.3.1)
Djalma (14/12/2026): "mais este ajuste: confirmação de recebimento e leitura".
### Alterado
- Atendimentos (web e app): o balão enviado mostra os tiques do WhatsApp em vez do texto "✓✓ lido": relógio
  enviando, ✓ cinza enviada, ✓✓ cinza entregue no celular do cliente, ✓✓ azul lida, e "não enviada" em vermelho.
  Passar o mouse mostra o nome (Enviada, Entregue, Lida). Muda sozinho na tela quando o WhatsApp confirma.
- Grupos: relógio enquanto envia e ✓ cinza quando foi. O WhatsApp não repassa ao Talk quem recebeu/leu num grupo
  (a Evolution guarda só para ela), então lá não há ✓✓.
### Corrigido
- A confirmação "entregue" que chega depois da "lida" não volta mais o tique de azul para cinza na tela (o banco já
  não regredia; agora o servidor também não avisa a tela e a tela ignora a ordem trocada).
### Testes
- 357 testes ok em MariaDB (novo: "entregue" atrasado não gera aviso). No laboratório, com a tela aberta, as
  confirmações mudaram o tique sem recarregar. Prints em app-talk/tiques-1.25.0/. App: `npm test` (11 ok).
## [1.24.1] — 2026-12-15 — menu lateral preso à tela
### Corrigido
- No PC, o menu lateral ocupava só a altura da primeira tela: em páginas compridas (Painel, Equipe, Envio em massa)
  ele subia junto com a rolagem e a coluna ficava em branco embaixo. Agora o menu fica fixo na altura da janela e a
  lista rola por dentro só quando não cabe. Celular (gaveta) e tablet recolhido seguem iguais.
- Em janelas baixas (até 900 px de altura) os itens ficam um pouco mais juntos, para "Administração" aparecer sem
  precisar rolar o menu num notebook comum.
### Testes
- Só CSS. Conferido no Chromium com página longa rolada: 1920×870 e 1366×768 (aberto), 1920×870 (recolhido) e
  800×800 (gaveta do celular sem mudança).

## [1.24.0] — 2026-12-14 — app do celular igual à web (app 1.3.0)
Revisão geral de 13/12/2026, item 10. Só o app (`mobile/`); o servidor não muda.
### Adicionado
- Aba **Grupos**: a lista dos grupos do WhatsApp com busca e "Me marcaram", e o grupo com o nome de quem escreveu (cor
  por pessoa), "@telefone" com o nome do membro, fotos, áudios, documentos, localização, figurinha, reações e enquete
  (votos por opção). Responde com texto (toque e segure para citar), arquivo ou áudio de voz; "Marcar como vistas"
  quando marcam a Connect. Atualiza sozinho pelo tempo real (`group.message`).
- **2ª via do boleto** na conversa: lista os boletos em aberto do morador (do ERP) e um toque em Enviar manda ao
  cliente, com o PDF quando o banco libera; mostra o motivo quando o contato não está no cadastro.
- Localização em cartão com "Abrir no mapa" e figurinha sem balão, como na web (1.20.1).
### Alterado
- Cores verdes da web (1.10.1): destaque `#12804A`, balão enviado e fundo da conversa em verde clarinho. O ícone
  continua grafite.
- O áudio gravado no app vai como mensagem de voz (`voice=1`, Ogg/Opus), como na web; antes ia como arquivo de áudio.
- *Negrito* do WhatsApp nas mensagens (a assinatura `*Nome:*` aparece em negrito, sem os asteriscos).
### Testes
- `npm test` (11 ok, com localização, figurinha, negrito e menção); `npx expo export --platform android` compila.
  Telas conferidas no navegador (react-native-web) contra o Talk do laboratório. Falta testar num celular de verdade.

## [1.23.2] — 2026-12-14 — Atendimentos no tablet: conversa maior, dados do contato embaixo
Djalma (13/12/2026): "no tablet, em vez de ser 3 colunas no atendimento, poderia aumentar o tamanho da onde faz as conversas e passar para baixo a parte da onde fica o usuário".
### Alterado
- Tablet deitado e telas médias (menu aberto até 1366 px, recolhido até 1194 px): Atendimentos passa de 3 para 2 colunas, fila e
  conversa ocupando a altura toda; os dados do contato (Informações, Protocolos, Notas) descem para baixo, lado a lado em 3 colunas.
  Rola dentro da área de atendimento; ao abrir outra conversa volta para o topo.
- Tablet em pé (601 a 900 px): a conversa ocupa a largura toda e os dados do contato vêm logo abaixo (antes abriam numa gaveta por cima).
- "Dados do contato" (clicar no nome ou no menu ⋯) rola até o painel embaixo e pisca, como já fazia na tela larga.
- PC (3 colunas) e celular (gaveta por cima) continuam iguais. Só CSS e JS, sem migração.

## [1.23.1] — 2026-12-14 — teste de carga e mensagem perdida em rajada

- **Teste de carga** (`tools/carga/rodar.sh`, `bin/teste-carga.php`, `deploy/carga/`): sobe uma instalação separada
  e simula o WhatsApp mandando mensagens e 3 atendentes com a tela aberta. Mede o tempo do webhook, o tempo para a
  mensagem aparecer na tela, o tempo das telas, os erros e o uso de CPU e memória. Resultado e como rodar no Pi em
  `docs/teste-de-carga.md`. O pedido (5000 mensagens de 1000 contatos em 1 hora, com 3 atendentes) passou sem nenhum erro.
- **Correção:** com 15 ou mais mensagens por segundo de contatos novos, duas entradas travavam uma à outra no banco
  (deadlock) e a mensagem se perdia com erro 500. Agora a entrada tenta de novo, até 6 vezes (`Db::transactionRetrying`).

## [1.23.0] — 2026-12-13 — recusar ligações com aviso
Pedido do Djalma em 13/12/2026: "quando alguém ligar, falar que não recebe chamada de vídeo nem ligação".
### Adicionado
- Número de QR Code recusa na hora ligação de voz e chamada de vídeo e responde com um aviso. Quem faz é a própria
  Evolution (`rejectCall` + `msgCall` em `settings/set`), então funciona mesmo se o Talk demorar a receber o webhook.
  O Talk manda essas configurações ao conectar o número, ao salvar o aviso e sempre que o worker sobe (junto com o
  webhook, que agora ouve também o evento `CALL`). As outras opções da instância (grupos etc.) continuam como estão.
- Texto padrão: "Olá! Este número não recebe ligações nem chamadas de vídeo. Mas pode falar com a gente por mensagem
  aqui mesmo, que vamos te atender. 😊". Cada número pode ter o seu em Conexão WhatsApp → ⚙ → "Aviso para quem ligar
  neste número" (em branco = padrão). A lista dos números mostra o aviso em uso.
- Na conversa aparece o balão "📞 Ligação de voz recusada" (ou "🎥 Chamada de vídeo recusada") e a cópia do aviso que
  saiu. Sem conversa aberta, a ligação abre uma na fila, como uma mensagem; ligar de novo numa conversa aberta não
  conta como resposta ao menu nem muda o setor.
- Migração `043_recusar_ligacoes.sql` (coluna `talk_channels.call_reply`).
### Observação
- Ligação de quem o WhatsApp só identifica pelo LID (sem telefone) é recusada pela Evolution, mas não entra na conversa.
- Número da API oficial (Meta) não recebe ligação: nada muda nele.

## [1.21.2] — 2026-12-13 — um só esc() para todas as telas
Revisão geral de 13/12/2026, item 9 (parte 1).
### Alterado
- A função que escapa texto para o HTML estava copiada em 15 arquivos de tela; agora fica só em `assets/esc.js` e todos
  importam dela. Nada muda na tela. Conferido no Chromium: todas as telas do menu, busca, @menção, localização, sem
  erro e sem violação de CSP.
- O roteador do PR #4 (index.php em `src/Http/Routes/`) não entrou: o index.php mudou muito desde 30/11 e o porte
  fica num PR próprio.

## [1.21.1] — 2026-12-13 — guia de atualização do Pi e roteiro novo
Revisão geral de 13/12/2026, item 11. Só documentação.
### Adicionado
- `docs/atualizar-pi.md`: backup antes, `git checkout main` e `git pull`, `instalar-pi.sh`, conferir (/health, versão,
  números conectados, mensagem de teste) e como voltar se der errado; tabela das chaves novas do `.env`.
### Alterado
- `ROADMAP.md`: a v1.0 está feita; seção nova "Depois da 1.0" com os itens da revisão e a situação de cada um.
- `docs/raspberry-pi.md` aponta para o guia de atualização.

## [1.21.0] — 2026-12-13 — @menção nos grupos
Revisão geral de 13/12/2026, item 8 (extras do WhatsApp).
### Adicionado
- Em Grupos, digitar "@" no campo abre a lista de membros (busca por nome, sem acento, ou número; setas, Enter ou
  Tab escolhem, Esc fecha). No envio, "@Nome" vira "@telefone" e vai no campo `mentioned` da Evolution: no WhatsApp a
  pessoa é marcada e recebe o aviso, como quando alguém marca pelo celular. Só vale quem aparece no texto.
- "@telefone" nas mensagens do grupo (nossas e dos membros) aparece com o nome do membro, em verde.
### Observação
- Membro que o WhatsApp só identifica pelo LID (sem telefone) não aparece na lista para marcar.

## [1.20.1] — 2026-12-13 — localização e figurinha como no WhatsApp
Revisão geral de 13/12/2026, item 8 (extras do WhatsApp).
### Alterado
- Localização recebida (fixa ou em tempo real, QR Code e API oficial) vira um cartão com o pino, o nome e o endereço
  do lugar e "Abrir no mapa" (Google Maps), em Atendimentos e em Grupos. Antes aparecia só "lat,lng". Na lista:
  "📍 Localização".
- Figurinha aparece sem balão, no tamanho do celular (150 px), com a hora embaixo. Na lista: "💟 Figurinha".
  A figurinha é a imagem webp sem legenda (o WhatsApp manda as fotos em JPEG); não precisa de migração.

## [1.20.0] — 2026-12-13 — fixar conversa e mensagem favorita
Revisão geral de 13/12/2026, item 8 (extras do WhatsApp).
### Adicionado
- Fixar conversa (menu ⋯ do topo): até 3 por atendente, no topo da lista com o alfinete. Cada um fixa as suas; quem
  perde a conversa (transferência) perde a fixada.
- Mensagem favorita (menu da mensagem → Favoritar): estrela no balão e a lista "Mensagens favoritas" no painel do
  contato; um clique leva até a mensagem. Também é de cada atendente. Nada disso vai para o cliente.
- Migração 042 (`talk_conversation_pins`, `talk_message_stars`). API: `POST /api/conversations/{id}/pin`,
  `GET /api/conversations/{id}/starred`, `POST /api/messages/{id}/star`.

## [1.19.0] — 2026-12-13 — busca na conversa e mensagens antigas
Revisão geral de 13/12/2026, item 8 (extras do WhatsApp): começa pela busca.
### Adicionado
- Lupa no topo da conversa em Atendimentos (no celular, no menu ⋯; atalho Ctrl+Shift+F), como a dos grupos: mostra as
  mensagens com o termo, com quem falou e a hora, e um clique leva até a mensagem, com destaque. Se ela for mais antiga
  do que as da tela, o Talk vai buscando para trás. Segue as regras de quem vê a conversa (transferida sem manter
  histórico, o novo atendente não acha o que veio antes). API: `GET /api/conversations/{id}/find?q=`.
- Mensagens mais antigas ao rolar para cima: antes a conversa mostrava só as últimas 50.
  API: `GET /api/conversations/{id}/messages?before=`.
### Corrigido
- Quem estava lendo mensagens mais antigas era jogado para o fim da conversa a cada mensagem nova ou atualização em
  tempo real; agora a tela fica parada (só desce sozinha quem já está no fim). A busca aberta continua aberta.

## [1.18.7] — 2026-12-13 — CSP e HSTS
Revisão geral de 13/12/2026, item 5: segunda barreira no navegador.
### Segurança
- Todas as telas mandam `Content-Security-Policy`: só roda JavaScript dos arquivos do próprio Talk, nada de script
  inline, objeto, `<base>` ou formulário para fora; a tela não abre dentro de outro site. Se um dia um texto vindo do
  WhatsApp escapar do `esc()`, o navegador não executa. Estilo inline segue liberado (cores das etiquetas) e imagens
  https (foto do perfil vinda do ERP).
- O script que recolhe o menu antes de desenhar a tela saiu do HTML para `assets/sidebar-boot.js`.
- Em produção com HTTPS (Caddy ou túnel da Cloudflare), `Strict-Transport-Security` de 1 ano.
- Conferido no Chromium em todas as telas do menu, com anexo, áudio e menu da conversa: nenhuma violação.

## [1.18.6] — 2026-12-13 — mensagem aparece na hora, como no WhatsApp
Revisão geral de 13/12/2026, item 7.
### Alterado
- Ao enviar, o balão aparece na hora com o reloginho (já assinado com o nome) e vira ✓ quando o WhatsApp confirma.
  Se o envio falhar, o balão some e o texto volta para o campo.
- Confirmações do WhatsApp (✓, ✓✓, lido) trocam só o sinal no balão, sem recarregar a conversa nem a lista. No envio
  em massa chegam centenas delas, e cada uma recarregava tudo na tela de cada atendente (peso no Pi).

## [1.18.5] — 2026-12-13 — backup do WhatsApp e segunda cópia em outro disco
Revisão geral de 13/12/2026, item 4: o backup ficava só no disco do Pi e não guardava as sessões do WhatsApp.
### Adicionado
- Serviço `backup-whatsapp` (`deploy/backup-whatsapp.sh`): todo dia, na hora do backup, guarda o banco da Evolution e a
  pasta das instâncias em `backups/whatsapp-AAAAMMDD-HHMM/`. Restaurar com `deploy/restore-whatsapp.sh`: um Pi novo
  volta a receber mensagens sem ler o QR Code de novo.
- `BACKUP_COPY_DIR`: segundo disco (pendrive ou HD externo). Cada cópia, do Talk e do WhatsApp, vai também para lá; se o
  disco não estiver ligado, o log avisa e o backup principal segue.
- Guias `docs/producao.md` e `docs/raspberry-pi.md` atualizados.

## [1.18.4] — 2026-12-13 — tempo real sem travar e Talk firme com o ERP fora do ar
Revisão geral de 13/12/2026 (Djalma: "vamos melhorar tudo"), itens 1, 2, 3 e 6.
### Corrigido
- Tempo real: com 100 ou mais eventos seguidos que o atendente não vê (envio em massa, outro setor movimentado), a tela
  dele parava de atualizar até recarregar. O stream agora anda até o fim de cada lote (`SseStream::batch`), avisa o
  navegador até onde leu (linha só com `id:`) e, com lote cheio, lê de novo sem esperar.
- ERP fora do ar deixava o Talk lento: cada clique e cada reconexão do tempo real esperavam o ERP de novo (até 10 s).
  Agora, se o ERP não responde, a pessoa segue dentro e o Talk só pergunta de novo depois de 2 minutos; e toda conexão
  (ERP, motor do WhatsApp, Meta) desiste em 3 s se o outro lado não atender (`CURLOPT_CONNECTTIMEOUT`).
### Adicionado
- O worker apaga, de hora em hora, os eventos do tempo real com mais de `EVENTS_KEEP_DAYS` dias (padrão 7). Antes a
  tabela `talk_events` crescia para sempre no SSD do Pi. Sem migração.
- Testes automáticos no GitHub (`.github/workflows/testes.yml`) em cada PR e na main: PHPUnit em MariaDB 11.4 e PHP 8.2,
  sintaxe do PHP e das telas (JS) e os testes do app do celular.

## [1.18.3] — 2026-12-13 — rabinho no balão
Djalma (12/12/2026): "tem como colocar o rabinho no balão".
### Alterado
- Balões com uma ponta ("rabinho") discreta e curva embaixo, só no último balão de cada sequência (Djalma: "coloca na parte de baixo
  mais sutil"): à esquerda nos recebidos e à direita nos enviados, em Atendimentos e em Grupos. Só CSS: em Atendimentos a sequência é o mesmo lado seguido; nos grupos vale a marca `.cont`
  (mesmo lado e mesma pessoa). Funciona também nas mensagens que chegam ao vivo.

## [1.18.2] — 2026-12-12 — foto de quem escreve no grupo
Djalma (12/12/2026): "no grupo não está aparecendo a foto" (print: membros sem foto, áudio da Connect com "DM").
### Adicionado
- Foto do perfil de quem escreve no grupo, como no WhatsApp; o nome só aparece no primeiro balão da sequência. Membro de grupo não vira contato: a foto fica em `talk_member_photos` (migração 041),
  pelo JID de quem mandou, e o worker confere quem escreveu nos últimos 30 dias (5 a cada 10 s, de novo a cada 24 h).
- Os balões que a Connect manda no grupo (áudio) usam a foto do próprio número da Connect.
- Grupo mais parecido com o WhatsApp (print do Djalma): foto embaixo, ao lado do último balão de cada pessoa; nome
  colorido por pessoa; hora na mesma linha do texto curto; botões Encaminhar e Reagir ao passar o mouse; aviso
  "Mensagens não lidas: N" ao abrir o grupo.

## [1.18.1] — 2026-12-12 — foto do contato que não aparecia
Djalma (12/12/2026): "ainda tá faltando mostrar as fotos que o contato coloca no WhatsApp dele".
### Corrigido
- A foto do contato é pedida à Evolution pelo JID inteiro (`5531...@s.whatsapp.net`). Só com o número, a Evolution
  tira o 9º dígito dos celulares de DDD 31 em diante e pergunta por outra conta, que volta sem foto. Se não vier,
  tenta também a forma com/sem o 9.
### Adicionado
- `bin/fotos.php`: resumo de quantos contatos e grupos têm foto, teste de um número (`php bin/fotos.php 5531...`) e
  `--de-novo` para conferir todos outra vez.

## [1.18.0] — 2026-12-12 — topo da conversa em uma linha, com menu ⋯
Pedido do Djalma em 12/12/2026: o topo da conversa em Atendimentos estava poluído ("talvez os três pontinhos com
transferir, encerrar, fazendo um menuzinho... com segunda via de boleto").
### Alterado
- **Topo da conversa como no WhatsApp**: foto + nome e um subtítulo curto (telefone · setor · atendente). Clicar no nome
  abre os Dados do contato.
- **Protocolo e chamado do SAC** viram etiquetas pequenas (clique no TLK copia; no SAC abre o chamado no ERP). Somem
  quando a coluna fica estreita; seguem em Dados do contato e em "Copiar protocolo".
- **Status em pílula colorida** (verde em atendimento, amarelo na fila, laranja aguardando); clicar abre a lista de status.
- À direita só ficam **Encerrar** (ou **Aceitar** na fila), o ícone **Transferir** e o **menu ⋯** com Nota interna,
  Agendar mensagem, Enviar 2ª via do boleto (mesma regra: só com cadastro e boleto que pode sair), Abrir/Ver chamado no
  SAC, Copiar protocolo e Dados do contato.
- Coluna estreita (tablet com o painel, celular): Encerrar e Transferir entram no menu ⋯ e a pílula mostra só a cor.
- **Celular**: botão voltar para a lista e "Dados do contato" abre por cima da conversa (com Fechar).

## [1.17.1] — 2026-12-12 — rostinho no centro do campo
Pedido do Djalma em 12/12/2026: "fora de alinhamento" (rostinho acima do centro do campo de mensagem).
### Corrigido
- Com uma linha, o campo tem altura fixa e o rostinho fica no centro (o Safari somava uns pixels ao calcular a
  altura). Com várias linhas (Shift+Enter), o campo cresce e o rostinho desce junto, como no WhatsApp.

## [1.17.0] — 2026-12-12 — cadastros novos do ERP sugeridos no convite do grupo
Escolha do Djalma em 12/12/2026: "Sugerir e a equipe confirma". (A 1.16.0 é o topo da conversa, PR #33.)
### Adicionado
- No "Enviar convite" do grupo, a lista **Cadastrados no ERP nos últimos 30 dias** do condomínio do grupo, só com quem
  ainda não está no grupo nem recebeu convite. Botão **Convidar** em cada um, com o mesmo recado do convite manual.
- Quem já está no grupo ou já foi convidado aparece recolhido embaixo.
- Precisa do ERP 1.12.8 (`GET /talk/condominiums/{id}/new-residents`, escopo `people.read`). Sem o ERP ou sem condomínio
  ligado ao grupo, o modal explica o que falta.

## [1.15.2] — 2026-12-12 — emojis abrem do lado do rostinho
Pedido do Djalma em 12/12/2026: "quando clica no rostinho, ela está abrindo do lado oposto".
### Corrigido
- O quadro de emojis abre à direita, em cima do rostinho (que fica dentro do campo), no Atendimento e nos Grupos,
  sem passar da borda da tela.

## [1.15.1] — 2026-12-12 — balão de áudio alinhado
Pedido do Djalma em 12/12/2026 ("ficou desalinhado", print do áudio enviado no grupo).
### Corrigido
- Balão de áudio sem a sobra de espaço (quebras do texto pre-wrap), onda ocupando a largura e a hora na mesma linha
  da duração, como no WhatsApp.
- Nome de quem mandou no grupo não fica mais cortado nem embaixo da setinha do menu.
- Os três pontinhos e a lupa do topo do grupo ficam no centro da bolinha (o botão tinha padding do tema).

## [1.15.1] — 2026-12-12 — ícones de traço nos grupos
Pedido do Djalma em 12/12/2026: "coloca a lupa só em ícone".
### Alterado
- Lupa, menu ⋯ e os itens do menu e de "Dados do grupo" passam a usar ícones de traço iguais aos do resto do Talk,
  no lugar dos emojis coloridos.

## [1.15.0] — 2026-12-12 — menu da mensagem, barra de envio e áudio iguais ao WhatsApp
Pedidos do Djalma em 12/12/2026: menu da mensagem, barra de envio e áudio "igual o WhatsApp faz", no atendimento e nos
grupos; "áudio no grupo não funciona". (Era o resto do PR #26; só a foto do perfil tinha entrado na 1.14.0.)
### Adicionado
- **Menu da mensagem** (setinha no balão ou botão direito), no atendimento e nos grupos: reações 👍❤️😂😮😢🙏 e +,
  Responder (cita a mensagem no WhatsApp), Responder em particular (grupos), Encaminhar (até 5 conversas ou grupos),
  Copiar, Editar (sua mensagem, até 15 min) e Apagar para todos (sua mensagem, até 48 h; supervisor também). Reações,
  edições e apagadas feitas no celular chegam pelo webhook (migração 040; o worker regrava os eventos do webhook ao subir).
- **Barra de envio igual ao WhatsApp**: + com Arquivo, Fotos e vídeos, Enquete (só grupos) e Contato; emoji dentro do
  campo; microfone verde que vira enviar quando há texto. Enter envia, Shift+Enter quebra a linha.
- **Gravação de áudio** com onda ao vivo, tempo, lixeira, pausa/ouvir e enviar; **balão de áudio** com foto, play,
  onda e duração.
- **Grupos**: enviar áudio, arquivo, foto e contato; a mídia recebida no grupo é baixada pelo worker e toca na tela.
### Fora
- Evento (convite de calendário): a Evolution 2.3.7 não tem como enviar.

## [1.14.0] — 2026-12-12 — grupos como no WhatsApp e convite para entrar no grupo
Pedido do Djalma em 12/12/2026: "um botão enviar convite para entrar no grupo... seleciona o número... vai ser mais
educado" e "aparecer a imagem do grupo com o nome do prédio" como no WhatsApp. Inclui a 1.12.1 (#27) e a 1.13.0 (#26).
### Adicionado
- **Enviar convite** (menu ⋯, Dados do grupo e "Convidar por link"): escolhe um contato (com condomínio e unidade do ERP)
  ou digita o número; a pessoa recebe no privado um recado educado (editável) e o link `chat.whatsapp.com` do grupo, e
  entra se quiser. Só com a Connect administradora do grupo (senão o modal explica). Não manda para quem já está no
  grupo nem repete em 10 minutos. Histórico dos últimos convites no modal (migração 039, `talk_group_invites`).
- **Cabeçalho do grupo** como no WhatsApp: foto, nome e a lista de membros embaixo; 🔍 Pesquisar e menu ⋯.
- **Dados do grupo**: foto, nome, nº de membros, condomínio, descrição, botões Convidar/Pesquisar/Enquete, Mídia/links/docs
  e membros com "Admin do grupo" e o cadastro do ERP de cada um. O nome do grupo se atualiza pelo WhatsApp.
- **Pesquisar** mensagens do grupo (destaca o trecho e leva até a mensagem) e **Mídia, links e docs** (abas).
- API: `GET/POST /api/groups/{id}/invite`, `GET /api/groups/{id}/details|media|search`.

## [1.13.0] — 2026-12-12 — foto do perfil do WhatsApp
Pedido do Djalma em 12/12/2026: "mostrar a foto cadastrada do WhatsApp das pessoas, dos grupos também", no lugar da letra.
### Adicionado
- **Foto do perfil** de contatos e grupos na lista de Atendimentos, no topo da conversa, no painel do contato, na Fila,
  em Contatos e em Grupos. O worker pergunta à Evolution (`/chat/fetchProfilePictureUrl`), baixa a imagem e guarda uma
  cópia em `storage/media/fotos/` (migração 038). A tela pega a foto por `/media/foto/{contato|grupo}/{id}`, só com login.
  Sem foto, foto escondida pela privacidade da pessoa ou número da API oficial (a Meta não entrega a foto): fica a letra.
- Confere de novo a cada 24 h (`PROFILE_PHOTO_HOURS`); a foto nova aparece sozinha, a mesma foto não é baixada de novo.
  Evolution fora do ar: mantém a foto que já tem e tenta de novo em uma hora. `PROFILE_PHOTOS=off` desliga.
## [1.12.2] — 2026-12-12 — fundo de condomínio nas conversas
Pedido do Djalma em 12/12/2026: fundo das conversas com "imagens de prédio, coisas referentes a condomínio", verde
clarinho com os risquinhos um pouco mais escuros.
### Adicionado
- **Fundo da conversa** em Atendimentos e Grupos: desenho próprio em traço fino (prédios, casas, chave, portaria,
  piscina, elevador, interfone, caixa de correio, árvores, encomenda, câmera, banco, carro) sobre verde clarinho,
  SVG repetível de 320 px (`assets/bg/condominio.svg`, `assets/chat-bg.css`). Prints em `docs/prints/fundo-condominio/`.
### Alterado
- Balões com contorno leve e balão enviado um tom mais verde, para não se perderem no fundo.

## [1.12.1] — 2026-12-12 — enquete como no WhatsApp e quem votou / quem não votou
Pedido do Djalma em 12/12/2026: "dentro do talk a gente precisava ver como que está a votação, quem votou, quem não votou"
e deixar a enquete como no WhatsApp. Decisão (cartão): a enquete continua no grupo e todos veem os votos (ADR 0011, item 8).
### Adicionado
- **Enquete no jeito do WhatsApp** na conversa do grupo: "Selecione uma opção", cada opção com as iniciais de quem
  votou (até 3), a contagem e a barra verde proporcional ao total de votantes; embaixo, **Mostrar votos**.
- **Resultado da enquete** (modal interno): quantos votaram, quantos não votaram e quantos há no grupo; placar com
  percentual; aba **Votaram** separada por opção (nome, telefone, hora e "mudou o voto"); aba **Não votaram** com os
  membros do grupo que ainda não votaram (lista da Evolution, `GET /group/participants`; a Connect não conta).
  Atualiza sozinho quando chega voto novo. Sem resposta do WhatsApp, o resto aparece e a aba explica o motivo.
- API `GET /api/group-polls/{id}`.
### Corrigido
- "6 pessoas votouaram" no rodapé da enquete.

## [1.12.0] — 2026-12-11 — Grupos fora da fila, com resposta e enquete
Pedido do Djalma em 11/12/2026: mensagem de grupo "sem abrir chamada, sem entrar na fila"; menu Grupos para acompanhar e
responder quando marcarem a Connect; enquete só dentro de grupos. Decisão na ADR 0011.
### Adicionado
- **Menu Grupos** (`/grupos`, toda a equipe): grupos do WhatsApp (QR Code) com as mensagens novas, a conversa de cada
  grupo, responder no grupo (citando a mensagem, se quiser) e **Já vi** para dar a marcação por vista. Nada disso abre
  atendimento, chamado, protocolo ou entra na fila (migração 036: `talk_groups`, `talk_group_messages`, `talk_group_polls`).
- **Marcação da Connect em destaque verde**: quando alguém marca o número (ou responde a uma mensagem da Connect), a
  mensagem fica com o selo "Marcou a Connect", o grupo ganha "@ n" na lista, o menu ganha a bolinha e o sino avisa, até
  alguém responder pelo Talk ou pelo celular.
- **Enquete no grupo** (botão 📊 Enquete): pergunta, 2 a 12 opções, uma ou várias escolhas; sai pela Evolution
  (`sendPoll`). A conversa do grupo mostra o placar (último voto de cada pessoa).
- **Enquete ligada à votação do ERP** (pedido de 11/12; escolha do Djalma: "Registro de prova no ERP"): o grupo ganha o
  condomínio do ERP (botão do condomínio no topo do grupo) e, ao criar a enquete, **Ligar à votação no ERP** escolhe a
  assembleia não encerrada e, se quiser, o item da pauta. O worker manda a enquete e cada voto (quem, telefone, opções,
  hora) ao ERP, que guarda como prova na assembleia, sem entrar na apuração oficial. ERP fora do ar: tenta de novo a cada
  30 s; depois de 5 falhas a enquete mostra "falhou" com o motivo. Migração 037 (`talk_group_poll_votes` e os campos do
  ERP). Precisa do ERP 1.12.0 e do escopo **polls.write** no token do Talk (ERP › Configurações › Integrações).
- **Evolution 2.3.7** no Pi e no lab, com `DATABASE_SAVE_DATA_NEW_MESSAGE=true`: é a versão que decifra o voto da
  enquete (guarda a enquete criada para isso). Enquete enviada antes da troca não tem os votos lidos.
### Mudado
- Mensagem de grupo deixava de ser descartada em silêncio: agora vai só para a tela Grupos. A API oficial ignora grupo.
- O que a Connect escreve no grupo pelo celular também aparece na conversa do grupo.

## [1.11.0] — 2026-12-11 — gravar e enviar áudio de voz
Pedido do Djalma em 11/12/2026: "agora eu preciso enviar audio". Vem depois da 1.10.4.
### Adicionado
- **Microfone no campo de resposta** da conversa (ao lado do clipe e dos emojis): toque para gravar; a barra mostra o
  tempo, **Parar** (para ouvir antes) e **Descartar**. **Enviar** (ou Enter) manda o áudio; Esc descarta. Funciona no
  computador, no tablet e no navegador do celular (Chrome, Edge, Firefox e Safari). Para em 10 minutos.
- O cliente recebe como **áudio de voz** do WhatsApp (a mensagem com microfone, não um arquivo): o Talk converte a
  gravação do navegador (WebM no Chrome, MP4 no Safari) para Ogg/Opus com o ffmpeg que já vem na imagem do Pi, e a
  Evolution envia como PTT. Pela API oficial vai o mesmo Ogg/Opus. Sem ffmpeg, vai o original e a Evolution converte.
- Avisos em janela do Talk quando o navegador não libera o microfone (permissão negada, sem microfone ou endereço sem
  https).
### Limite
- O navegador só libera o microfone com o Talk em **https** (produção já é https). O app do celular (Expo) ainda não
  grava áudio; isso fica para uma versão do app.

## [1.10.5] — 2026-12-11 — 2ª via só para quem pode receber boleto
Pedido do Djalma em 11/12/2026: quem não tem cadastro no Connect ERP não deve ver "Enviar 2ª via do boleto"; o botão
só aparece para quem está cadastrado para receber boleto.
### Alterado
- **Botão "Enviar 2ª via do boleto"** na conversa só aparece quando o contato está identificado no ERP **e** o ERP
  devolve ao menos um boleto que pode sair para ele (proprietário ou responsável financeiro, com o telefone do
  cadastro). Sem cadastro, sem vínculo de cobrança ou sem boleto em aberto, o botão some. A consulta ao ERP é feita ao
  abrir a conversa e fica guardada por 2 minutos por conversa. O servidor continua recusando o envio para contato sem
  cadastro, como antes.

## [1.10.4] — 2026-12-11 — número dos boletos só envia
Pedidos do Djalma em 08/12 ("qual número envia os boletos") e 11/12/2026 (bloquear o número do financeiro para não
responder por ele, com um aviso e a conversa seguindo pela central de atendimento, sem custo alto da Meta).
### Adicionado
- **Número que só envia** (uso "Só envios (não atende)" da API oficial, migração 035): quem escreve nele recebe um
  aviso, no máximo uma vez a cada 24 h por pessoa, e a conversa entra na fila pelo número da central (o padrão; senão o
  primeiro que atende, QR Code primeiro). A resposta a um envio em massa continua indo ao setor do envio. Ninguém
  responde pelo número que só envia. O texto do aviso é editável em Conexão WhatsApp (`{central}` vira o número da
  central). Motivo: desde 01/10/2026 a Meta cobra a resposta depois das 1.000 grátis do mês por número.
- Mensagem rápida **/central** para o atendente chamar pela central quem escreveu no número dos boletos.
- Mídia recebida no número dos boletos é baixada pelo número em que chegou (`talk_messages.via_channel_id`).
- **Conexão WhatsApp › ⋯ › Enviar os boletos por este número** (só supervisor, só número ativo da API oficial de envio
  em massa). O número escolhido ganha o selo "Envia os boletos" (`talk_settings.boletos_channel`, sem migração). Sem
  escolha ou com o escolhido desativado, vale o primeiro número oficial de envio em massa, como na 1.10.0.

## [1.10.3] — 2026-12-11 — áudio, foto, figurinha, GIF, arquivo e contato chegam no Talk

Pedido do Djalma em 11/12/2026: "Não recebe nem áudio, nem imagem, nem figurinha, nem GIF, só recebe texto."
Vem depois da 1.10.2 (PR #21).

### Corrigido
- **Mídia recebida pelo QR Code não baixava.** O Talk pedia o arquivo à Evolution só pelo id da mensagem, e a
  Evolution só acha a mensagem pelo id quando guarda as mensagens no banco dela (`DATABASE_SAVE_DATA_NEW_MESSAGE`), o que
  a nossa instalação não faz. Toda mídia virava "Arquivo indisponível no WhatsApp". Agora o webhook guarda a mensagem
  que chegou (URL e chave de decifrar, sem a miniatura) na coluna nova `talk_messages.media_source` e o worker manda essa
  mensagem inteira para a Evolution, que baixa e decifra direto do WhatsApp. A coluna é apagada depois do download.
- **Figurinha** (webp, também animada) chega como imagem; **GIF** chega como vídeo; **mensagem temporária**, de ver uma
  vez e documento com legenda são desembrulhadas. Vale para o QR Code e, no caso da figurinha, para a API oficial.
- **Contato compartilhado (vCard)** aparece na conversa como "👤 Nome: telefone" (QR Code e API oficial).
- **Áudio no Safari (Mac e iPad):** o player tenta o original (Ogg/Opus) e cai na cópia em M4A (ffmpeg) quando o
  navegador não toca Ogg. O `/media/{id}` responde faixas de bytes (206), que o Safari exige para tocar áudio e vídeo.

### Limite
- Mídia recebida antes desta versão continua "indisponível": a mensagem original não foi guardada.
## [1.10.2] — 2026-12-11 — apita quando o cliente responde

Pedido do Djalma no teste com a equipe: com o atendimento aberto e já com o atendente, a mensagem nova do cliente chegava calada.

### Corrigido
- O som não tocava quando a página tinha acabado de abrir (cada item do menu recarrega a página e o navegador só libera o áudio depois de um clique). Agora aparece no topo o botão **Ativar som** enquanto o navegador não deixa tocar; qualquer clique na página já libera e o botão some.
- O som saía pelo Web Audio, que alguns navegadores (Safari) pausam com a aba em segundo plano. Agora o aviso é um `<audio>` liberado no primeiro clique, com o Web Audio de reserva.
- Fora de Atendimentos (Fila, Agendamentos, Painel...), mensagem nova numa conversa que já tinha mensagem não lida não apitava, porque o sino comparava o número de conversas e não o de mensagens. Agora compara as mensagens (e confere a cada 15 s, era 20).
- Com a aba escondida, abrir a conversa não marca mais como lida na hora: a bolinha e o título da aba ficam até a pessoa voltar.

### Novo
- Som mais claro: "plim-plim" (duas vezes lá–mi), mais alto que o toque antigo.
- **Bolinha em Atendimentos** no menu lateral com a quantidade de mensagens novas nas suas conversas (antes repetia o número da fila, que continua em Fila de atendimento). Com o menu recolhido, a bolinha fica no ícone.
- **Avisos na área de trabalho** (menu do usuário ou botão Ativar som): com o Talk em segundo plano, o sistema mostra "Nova mensagem de Fulano" com o começo do texto; clicar abre a conversa. Só funciona em HTTPS (produção).
- Título da aba com a contagem, "(3) Connect Talk", enquanto a pessoa está em outra aba.
- Lembrete a cada minuto também para mensagem sua não lida com o Talk em segundo plano (antes só para fila).
- Só apita mensagem de conversa sua ou ainda na fila: o supervisor não ouve o plim a cada mensagem das conversas dos outros.

## [1.10.1] — 2026-12-11 — verde da Connect de volta

### Alterado
- Cor de destaque do Talk na web volta ao verde da Connect (#12804A): botões, aba e item ativos, etiquetas, selos, bolha da mensagem enviada, hover das listas e o cabeçalho de Canais. O menu lateral continua cinza claro (pedido do Djalma em 07/12) e a tela de entrar continua em grafite com o floral. Desfaz só a troca de cores da web feita em 01/12 ("Cores em grafite"); o app do celular não mudou.

## [1.10.0] — 2026-12-08 — boletos do mês agendados no ERP
Pedido do Djalma em 07/12/2026: o envio em massa conversa com o ERP, que agenda o envio dos boletos do mês; o Talk manda
cada boleto em PDF num padrão, o mais rápido que a Meta deixa, sem arriscar o número (ADR 0010). Junto com a ERP 1.10.1 (pedido do Djalma em 08/12: "isso pode ser feito pelo talk").
### Precisa do ERP
- connect-erp 1.10.0 (ADR 0805), escopo `billing.dispatch` no token, modelo `boleto_mensal` aprovado na Meta
  (`docs/boletos-whatsapp.md`) e `BOLETOS_ERP=on`.
### Adicionado
- **Boletos do ERP:** o worker pega os envios agendados no ERP na hora marcada, cria o envio em massa (selo "Boletos do
  ERP"), manda o modelo com o PDF no cabeçalho e o botão "Ver boleto", e devolve ao ERP o que foi enviado, entregue,
  lido ou falhou.
- **Limite e qualidade do número:** todo envio em massa respeita o limite de pessoas por 24 h que a Meta dá ao número
  (95%, continua sozinho quando a janela anda) e pausa, com o motivo na tela, quando a qualidade fica baixa ou a Meta
  acusa spam. Ritmo da Meta (130429) tenta de novo em 2 minutos em vez de virar falha.
- "Buscar modelos" guarda o tipo do cabeçalho e o botão de link do modelo.

## [1.9.0] — 2026-12-07 — versão de produção (Raspberry Pi do escritório)
Pedido do Djalma em 07/12/2026: "Qual a versão vamos mandar para produção, pode preparar." Esta é a versão que vai para o
Pi. Junta, sobre a 1.7.1 da main, a 1.7.2 (PR #12), a 1.8.0 (PR #13, só o lado do servidor e da web conta para a
produção; o app do celular segue sem loja) e a 1.8.1 (PR #14). Notas e roteiro de instalação: `docs/lancamento-1.9.0.md`.
### Precisa do ERP
- connect-erp 1.9.63 (ADRs 0757, 0759, 0760 e 0761), com a migration `20261201_1900_talk_staff_sessions`.
- Token `ctk_` com os escopos `staff.login`, `tickets.write`, `people.read`, `residents.read`, `charges.read`,
  `condominiums.read` e `people.write`.
### Adicionado
- **Versão do sistema à vista:** "Connect Talk 1.9.0" no rodapé do menu lateral (pedido do Djalma em 07/12) e no
  `/health` (`version`), para conferir depois de atualizar.
- `bin/erp-check.php` avisa (sem parar) quando faltam `charges.read`, `condominiums.read` ou `people.write`.
### Mudado
- **Nenhum pop-up do navegador** (pedido do Djalma em 07/12): avisos, erros, confirmações (excluir, desativar,
  enviar) e perguntas (nome do contato, nota interna) abrem no modal do próprio Talk (`public/assets/dialog.js`), que
  cresce com o texto e não rola de lado. Um `alert` esquecido em qualquer tela também cai no modal.
- **Menu lateral de volta ao cinza claro** de antes (pedido do Djalma em 07/12): o menu escuro da 1.7.2 saiu; ficam o
  alternador "Ambientes Connect", o símbolo da Connect com o menu recolhido e a versão no rodapé.
### Corrigido (laboratório, PR #15)
- **WhatsApp do laboratório não para mais quando o Docker reinicia.** O motor (`talk-whatsapp`) apontava
  `talk.connect.lab` para o IP interno do `dev-apache`, que muda a cada reinício. Agora `tools/local/whatsapp-lab.sh`
  aponta para `host-gateway` (o próprio Mac, endereço fixo) e confere antes se funciona; só volta ao IP, avisando, se não
  funcionar. Rodar o script uma vez troca o container existente (as sessões continuam). `whatsapp-check.sh` mostra qual
  dos dois está em uso. Produção (Raspberry Pi) não tinha o problema: lá o motor chama `http://app` pelo nome do serviço.

## [1.8.1] — 2026-12-04 — 2ª via do boleto com PDF
Pedido do Djalma em 04/12/2026: botão para, durante o atendimento, buscar no ERP a 2ª via do boleto e enviar (ADR 0009).
### Adicionado
- **Enviar 2ª via do boleto** sempre à vista no topo da conversa em atendimento (antes só aparecia com o contato ligado
  ao ERP e se chamava "2ª via"). Sem cadastro no ERP, a janela explica o que falta.
- **PDF do boleto no WhatsApp:** depois do texto (linha digitável e Pix), vai o PDF `boleto-AAAA-MM.pdf`, baixado na hora
  do ERP (`GET /talk/charges/{id}/pdf`, ADR 0757 do ERP). Quando o banco não fornece o PDF (sandbox do lab), o ERP manda
  a carta de cobrança com a ficha do boleto. O atendente pode desmarcar. ERP fora do ar: vai só o texto, com aviso.
- **Link para baixar o boleto sem login** na mensagem (`download_url` do ERP, 7 dias), no lugar do link do app do
  morador, que pedia para entrar.
- Mais de um boleto em aberto: a janela avisa e o atendente escolhe qual enviar (até 3, do mais antigo).
### Corrigido
- **"Enviar ao cliente" dava erro** (`SecondCopy::send(): Argument #1 ($u) must be of type StaffMember, int given`): a rota
  passava a conversa no lugar do atendente. O erro já existia na 1.7.1; teste novo garante a ordem.
- **Janela da 2ª via com barra de rolagem de lado** e botão cortado: agora cresce até 600 px e, sem espaço, o botão desce
  para baixo do boleto.
### Depende de
- connect-erp com a ADR 0757. Com o ERP antigo, a lista não traz `pdf_available` e vai só o texto, como antes.

## [1.8.0] — 2026-12-01 — app no tablet, contatos, nova conversa e áudio gravado
Pedidos do Djalma em 01/12/2026: "pode desenvolver" e "para tablet também". App 1.2.0.
### Adicionado
- **App no tablet (iPad e Android):** de 768 de largura para cima, lista à esquerda e conversa à direita; o tablet gira,
  o celular fica em pé. Fila, Meus, Avisos e notificações abrem a conversa no painel; a linha aberta fica destacada.
- **Contatos no app:** busca por nome, telefone, condomínio ou unidade, ficha com o que veio do ERP, conversas anteriores
  e notas.
- **Nova conversa** pelo app (`POST /api/conversations/start`): manda a primeira mensagem na hora, pelo número de QR
  Code, assinada, e a conversa já fica com quem mandou. Só nos setores da pessoa; cliente com conversa aberta não ganha
  outra (o app abre a que existe ou avisa com quem está). Reaproveita o agendamento, então fica registrada em
  Agendamentos. Se o envio falha, o agendamento fica como falhou (o worker não tenta de novo).
- **Gravar áudio no app:** microfone no campo vazio, gravação em M4A com tempo na tela, Enviar ou Descartar; vai ao
  cliente como mensagem de voz. O app passa a pedir o microfone (só na primeira gravação).
- **Ícone do app escolhido pelo Djalma** (01/12): o balão "talk" grafite sobre o floral cinza, o mesmo da web, no iPhone,
  iPad e Android (ícone adaptativo e monocromático), na abertura do app, na notificação e na tela de entrar. O Talk web
  mostra o ícone ao lado de "Connect Talk" na tela de entrar.
- **Abertura animada do app** (pedido de 01/12): o logo da Connect (a tela nativa de abertura já é ele, do mesmo
  tamanho), depois as letras t, a, l, k pulando uma a uma e o contorno do balão sendo desenhado; cerca de 3 s, um toque
  pula, e com "Reduzir movimento" ligado só aparece e some. Igual no iPhone, no iPad e no Android. Quando o logo sai,
  entra no fundo o floral do ícone.
### Alterado
- **Cores em grafite** (pedido de 01/12: "o floral no fundo igual do ícone... de grafite"): o verde da Connect deu lugar
  ao grafite do ícone no app e no Talk web (botões, destaques, mensagem enviada, barra do navegador). O dourado e as
  cores de setor e etiqueta continuam. A tela de entrar do app e a do Talk web têm o floral no fundo; no tablet, o
  espaço sem conversa aberta mostra o ícone.

## [1.7.2] — 2026-12-01 — troca de ambiente, cadastro no ERP, motivo do SAC e foto no lab
Decisão do Djalma em 01/12/2026: o Talk depende do ERP; o ERP manda e o Talk guarda cópia (grava primeiro no ERP).
### Adicionado
- **Entrar direto na tela do Talk com o e-mail (ou CPF) e a senha do ERP:** o ERP confere a senha, o 2FA (o Talk pede
  o código quando a pessoa usa autenticador), o limite de tentativas e a permissão do Talk (ADR 0761 do ERP). A senha
  só é repassada ao ERP; nada fica gravado. O botão "Entrar pelo Connect ERP" continua.
- **Cadastrar no ERP** no painel do contato não identificado: o atendente escolhe condomínio, unidade (vindos do ERP) e
  vínculo, e o ERP cadastra a pessoa em nome dele, com as permissões e regras da tela Proprietários e inquilinos (ADR
  0760 do ERP). Só depois o contato fica ligado. O token do Talk precisa dos escopos `people.write` e `condominiums.read`.
- **Alternador de ambientes igual ao do ERP:** botão "Talk / Connect Talk" no topo do menu e, ao abrir, o painel
  "Ambientes Connect" logo abaixo, com o ícone real de cada sistema (os mesmos do ERP), nome, descrição e "Atual" no Talk.
- **Menu lateral escuro, igual ao do ERP**, e com o menu recolhido aparece o símbolo da Connect no topo.
### Corrigido
- **Troca de ambiente sem pedir o login do ERP de novo:** o alternador passa por `/ambiente/{chave}` do Talk, que pede ao
  ERP o código de uso único (ADR 0759 do ERP, com a chave do login) e leva o navegador já logado ao ambiente. Sem a
  chave (ERP antigo) ou com recusa, cai no link direto de antes.
- **Abrir chamado mostra o motivo:** quando o ERP recusa (dados do morador, token, escopo) ou não é alcançado, o atendente vê a
  razão em vez de só "o SAC do ERP não respondeu".
- **Foto do ERP no lab:** o link da foto passa a usar o `ERP_WEB_URL` (o ERP o montava com o endereço de produção quando o
  Talk o chamava por `host.docker.internal`).

## [1.7.1] — 2026-11-30 — login pelo ERP completo
Pedidos do Djalma em 29 e 30/11/2026: desenvolvedor entra com acesso a tudo, alternador com todos os ambientes e foto do ERP.
### Adicionado
- **Desenvolvedor e administrador global do ERP entram como supervisor** (ADR 0739 do ERP), sem precisar de setor.
- **Alternador de ambientes do ERP:** o menu "Connect Talk" mostra todos os ambientes que a pessoa abre no ERP (cada um pela
  sua permissão; quem não tem o Studio não o vê) e leva a `/ambiente/{chave}` do ERP.
- **Foto do perfil vem do ERP** no login e na lista da equipe (barra lateral, topo e Equipe). Migração 032.
### Corrigido
- `TALK_KEY` com o token do ERP (`ctk_`) explica o erro e como voltar a chave, em vez do erro fatal.

## [1.7.0] — 2026-11-29 — SAC do ERP nos dois sentidos
Pedido do Djalma em 29/11/2026: "fazer toda a movimentação pelo ERP" (ADR 0008).
### Adicionado
- **Resposta do SAC chega ao cliente no WhatsApp:** o que a equipe responde no chamado (não as notas internas) vai ao
  cliente assinado "*Carla · SAC SAC…:*", com o link do chamado quando há anexo, e aparece na conversa marcado 🎫 SAC.
- **Resposta do cliente chega ao SAC:** o que ele escreve depois de aberto o chamado entra no chamado (o ERP volta o
  chamado para atendimento e avisa a equipe). Se ele responde numa conversa nova até 48 h depois, ela continua o chamado.
- **Resposta do atendente no chamado:** o que o atendente responde ao cliente no Talk, depois de aberto o chamado, entra
  no chamado como nota interna ("Ana Souza respondeu ao cliente no WhatsApp"), sem mudar a situação (ADR 0738 do ERP).
- **Situação do chamado no painel da conversa** ("No SAC: Aguardando você · última resposta …"), lida na hora do ERP.
- **Ícone grafite** (0.22.1 da `main`, aprovado em 28/11) no lugar do balão verde da 1.4.1: favicon, ícones do app instalado e SVG.
- `SAC_SYNC` / `SAC_SYNC_SECONDS` no `.env` (padrão on / 15 s). Migração 031.
### Alterado
- **Dados do cliente atualizados do ERP:** quem já foi identificado é conferido de novo a cada 12 h (mudou de unidade, de
  nome); com o ERP fora do ar fica o que já se sabia.

## [1.6.1] — 2026-11-28 — áudio e documentos no app
Continuação do app (pedido do Djalma em 28/11/2026: "vamos seguir o desenvolvimento").
### Adicionado
- **Áudio toca dentro da conversa no app:** botão de play, barra de progresso (tocar na barra pula para o ponto) e
  tempo. O tocador só é criado quando a pessoa aperta o play. Toca mesmo com o iPhone no silencioso.
- **Cópia M4A para o iPhone:** o iPhone não toca o áudio do WhatsApp (Ogg/Opus). O app pede `/media/{id}?como=m4a` e o
  Talk converte uma vez com o `ffmpeg` e guarda a cópia ao lado do original (`<arquivo>.ogg.m4a`). A imagem de produção
  passa a instalar o `ffmpeg` (`--build-arg TALK_FFMPEG=0` para não instalar; `FFMPEG=` vazio desliga). Sem ffmpeg, o
  app avisa e oferece abrir o áudio em outro app. O Android toca o original.
- **Documento, vídeo e foto abrem no visualizador do celular** (Quick Look no iPhone, app padrão no Android); sem
  visualizador, aparece o "Abrir com…". O cartão mostra nome, tipo e tamanho. Arquivo que ainda está chegando ou que
  falhou no WhatsApp aparece como "chegando…" ou "indisponível".
- Os arquivos baixados ficam no cache do app e são apagados ao Sair (LGPD).
- App 1.1.0. O app não pede microfone: o tocador foi configurado sem gravação e sem tocar em segundo plano.

## [1.6.0] — 2026-11-27 — app para iPhone e Android
Pedido do Djalma em 27/11/2026 (ADR 0007, docs/app-movel.md). Layout aprovado no padrão da lista de mensagens do iPhone.
### Adicionado
- **App do Talk em React Native (Expo)** na pasta `mobile/`: Entrar (pelo Connect ERP, ou senha no laboratório), Fila com
  filtro por setor e botão Atender, Meus atendimentos (Todos, Não lidas, Aguardando, Encerrados), Conversa (mensagens,
  foto, nota interna, respostas rápidas com `/`, anexo, Transferir, Aguardando cliente, Encerrar, Reabrir), Avisos e Você.
  Barra de abas flutuante, cores e símbolo da Connect; ícone provisório até o Djalma escolher.
- **Token por aparelho** (`Authorization: Bearer tka_…`, migração 030): só o hash no banco, vence em 30 dias sem uso,
  cai ao Sair, ao desativar a pessoa ou quando o ERP tira o acesso. Login pelo ERP no celular com código de uso único
  (`/app/entrar` → ERP → `connecttalk://entrar`). Rotas novas: `GET /api/app/config`, `POST /api/app/token`,
  `POST /api/app/login`, `POST /api/app/push`, `POST /api/app/logout`.
- **Notificações no celular** pelo serviço de push do Expo, enviadas pelo worker: novo na fila, mensagem do cliente na
  sua conversa e transferência. `PUSH_PREVIEW=nome` (padrão) mostra só o nome do cliente.
- `public/.htaccess` passa o cabeçalho `Authorization` ao PHP.

## [1.5.0] — 2026-11-26 — tudo vindo do ERP e sem a Jack
Pedidos do Djalma em 26/11/2026 (ADR 0006, revisão).
### Alterado
- **Sem a Jack em cena:** toda conversa nova cai na **fila Geral**, que todos veem, e cada um pega a sua; depois dá para
  transferir para o setor certo (`TALK_ENTRY=geral`). Sem menu, sem mensagem automática e **sem distribuição
  automática** (`AUTO_ASSIGN=off`). "Serviço da Jack" sai do menu, a Jack sai da Equipe e o selo "Jack" sai dos setores.
  O menu de setores da 1.4.0 continua disponível com `TALK_ENTRY=menu`.
- **Equipe vinda do Connect ERP:** com o login pelo ERP, a lista de atendentes é quem tem no ERP a permissão
  "Atendimento por WhatsApp". O botão "Atualizar do ERP" (e a abertura da tela) traz quem é novo, atualiza nome e e-mail
  e desativa quem perdeu o acesso, devolvendo os atendimentos dele para a fila. Aqui só se escolhem papel e setores.
- **Painel de informações da conversa** com espaço em volta, sem a borda verde-escura no protocolo atual e sem barra de
  rolagem para o lado; texto comprido quebra a linha.
- **Abas do topo** (Atendentes, Setores, Registro de alterações e as das outras telas) em verde clarinho, sem borda.
- **Protocolo do Talk `TLK` + AAAAMMDD + sequência** em cada conversa, sem e-mail. Só o botão Abrir chamado cria o
  `SAC…` no ERP, e os dois números ficam ligados e aparecem um no outro; números antigos continuam achados na busca
  (eee9ab0, da conversa de chamados).


## [1.4.1] — 2026-11-22 — acertos visuais pedidos pelo Djalma
### Alterado
- **Visão geral da fila:** os ícones ficam centralizados no quadrado colorido (antes ficavam no canto de cima à
  esquerda por causa de uma regra do `.kpi span`) e cada indicador fica centralizado na sua coluna.
- **Menu lateral igual ao do Connect ERP**, nas cores do Talk: logo com botão de recolher (a escolha fica guardada no
  navegador), alternador de sistemas, grupos Atendimento / Acompanhamento / Administração e a pessoa no rodapé.
  Recolhido mostra só os ícones e o símbolo do Talk (some o texto "Connect Talk"); no tablet (901 a 1100 px) já abre
  recolhido; no celular (até 900 px) vira gaveta aberta pelo botão ☰ do topo.
- **Sino de notificações como no Studio do ERP:** clicar num aviso abre um pop-up com Abrir, Ver depois e Dispensar.
  Abrir e Dispensar tiram o aviso do sino, e ele só volta quando há novidade (alguém novo na fila, outra mensagem,
  outro agendamento com falha). "Limpar todas" dispensa tudo de uma vez. A API `/api/notifications` passa a mandar
  `key` e `sig` em cada item. A escolha fica guardada no navegador.
- **Ícone novo do Connect Talk:** o logo do WhatsApp (arquivo enviado pelo Djalma) com o símbolo da Connect em branco
  no lugar do telefone (favicon, ícones do app, alternador de sistemas e menu recolhido). Os rascunhos anteriores
  ficaram em `docs/icone/`.
- **Som de aviso sempre ligado, sem o botão "Clique aqui para ativar o som":** o áudio é liberado em silêncio no
  primeiro clique ou tecla na página (o navegador só deixa tocar depois disso). Continua dando para desligar no menu
  do usuário.
- Item ativo do menu sem a faixa verde mais escura na lateral.

## [1.4.0] — 2026-11-22 — primeira versão de produção
Pedido do Djalma em 22/11/2026: versão de produção sem a Jack, com entrada só para os funcionários do ERP (ADR 0006).
### Adicionado
- **Login só pelo Connect ERP** (`TALK_LOGIN=erp`): botão "Entrar pelo Connect ERP", mesmo e-mail, senha e 2FA do ERP, e só
  para quem tem no ERP a permissão "Atendimento por WhatsApp (Connect Talk)", por papel ou liberada no cadastro do usuário
  (ADR 0643 do ERP). O Talk confere a cada 10 minutos se o acesso continua. Senha do Talk, "Trocar senha" e a senha em
  Equipe deixam de existir nesse modo.
- **Menu de setores no WhatsApp** no lugar da Jack (`TALK_MENU=on`): "responda com o número do setor", aceita número,
  emoji ou nome, repete uma vez e, sem escolha, vai para o setor padrão.
- `bin/erp-check.php` avisa quando o token não tem o escopo `staff.login`.
### Alterado
- **Jack desligada** por padrão (`JACK_MODE=off`); volta numa versão seguinte.
- O instalador pede o e-mail do supervisor "o mesmo do Connect ERP".

### Protocolo único com o SAC (22/11/2026)
### Alterado
- **Cada conversa tem número próprio: TLK + AAAAMMDD + sequência do dia** (ex.: `TLK202611260001`; 5 dígitos depois
  de 9999). O **SAC…** é só do chamado, que o ERP cria quando o atendente clica em Abrir chamado (ADR 0637 do ERP); os
  dois números ficam ligados e aparecem juntos na tela ("Protocolo TLK… · chamado SAC… no SAC"), e o chamado leva o TLK
  no texto. Modelo aprovado pelo Djalma em 26/11/2026. As migrações 028 e 029 convertem os números antigos
  (`26112200403`, `SAC26112200403` e o `SAC2026…` da manhã de 26/11 viram `TLK2026…`) e guardam o antigo em
  `legacy_protocol`; a busca e a consulta pelo WhatsApp acham a conversa pelo TLK, pelo SAC do chamado, pelos antigos
  e pelo número digitado com espaços ou sem o prefixo.
- **Chamado só pelo botão Abrir chamado** (`SAC_AUTO_TICKET=off`, padrão): conversa comum fica só no Talk. O diálogo pede
  título, descrição e **para qual setor** vai o chamado. O chamado aberto assim continua no SAC depois que a conversa
  é encerrada no Talk.
- A tela mostra "Protocolo N" e, quando há chamado, "chamado no SAC" com o link de acompanhar.
### Corrigido
- O título digitado no Abrir chamado não chegava ao SAC (a conversa já tinha a coluna `subject` vazia e ela valia).

## [1.3.0] — 2026-11-22
Pedidos do Djalma em 22/11/2026, durante os testes da 1.1.0.
### Adicionado
- **Aviso de avaliação** para quem atendeu, no sino e num aviso na tela, assim que o cliente responde a nota:
  5 estrelas é "Parabéns!", 4 é "Muito bom!", 3 ou menos é "Vamos dar uma olhada?" com convite para rever a conversa.
  Mostra o comentário do cliente, fica no sino por 12 h e o aviso na tela aparece uma vez por avaliação.
- Lembrete com som **a cada minuto enquanto houver alguém esperando na fila**.
- Aviso "Clique aqui para ativar o som dos avisos" quando o navegador ainda não deixou tocar.
### Alterado
- **A Fila de atendimento é a página inicial** e o primeiro item do menu. Atendimentos fica em `/atendimentos`;
  links antigos (`/?c=ID`, `/?aba=`, `/?abrir=`) continuam abrindo Atendimentos.
- O som toca na hora quando alguém entra na fila, uma conversa é transferida ou distribuída para a pessoa, ou
  um cliente dela responde, em qualquer tela (antes a tela da Fila só conferia a cada 20 s, com 25 s de folga).

## [1.2.0] — 2026-11-22
Pedido do Djalma em 22/11/2026: uma aba no menu para acompanhar o serviço da Jack.
### Adicionado
- **Serviço da Jack** (`/servico`, menu lateral, para supervisor e gerentes): o que a Jack está fazendo agora, o que
  ela não fez ou deu problema, as respostas que mandou ao cliente (com a situação da entrega), a **ideia** (o que
  ela entendeu e por quais palavras) e o **procedimento** (assumiu no Geral, encaminhou, abriu o chamado no SAC,
  entregou para alguém, respondeu a situação do chamado). Filtros Hoje/7/30 dias, abas Tudo, Fazendo agora,
  Não fez ou deu problema e Respostas enviadas, busca por protocolo, chamado ou contato, e o **passo a passo** de
  cada conversa em linha do tempo. Atualiza sozinha a cada 15 s.
- Problemas que a tela aponta: mensagem da Jack que falhou ou está presa na fila de envio, chamado que não abriu no
  SAC (só com o ERP ligado), conversa parada com a Jack além do tempo (worker parado), assunto que ela não
  reconheceu (foi para o setor padrão) e setor que a equipe corrigiu depois.
- API `GET /api/jack/service` e `GET /api/jack/service/{id}` (mesma regra de acesso). Gerente vê só o que passou
  pelos setores dele.
- **Lista de atendimentos**: cada linha é um atendimento da Jack; clicar abre uma janela com a ideia, o
  procedimento, o que ela não fez e o passo a passo (pedido do Djalma às 11h07 de 22/11).
- **Sugestões para a Jack melhorar**: na janela do atendimento, quem acompanha diz o que ela devia ter
  entendido, respondido ou feito, e qual seria o setor certo. Aba **Sugestões** com Novas, Aplicadas e
  Descartadas; só o supervisor marca. Tabela `talk_jack_feedback` (migração 024). API
  `POST /api/jack/service/{id}/feedback`, `GET /api/jack/feedback` e `POST /api/jack/feedback/{id}/status`.
- `docs/jack/IA.md`: plano para a Jack passar a usar IA (o que decidir, o que providenciar e a ordem).
- **Jack com IA, etapa A** (decisão do Djalma, registrada na ADR 0004): a IA só vai entender o assunto; as
  respostas continuam sendo os textos aprovados.
- **Placar regras x IA** (IA1): `php bin/jack-cenarios.php [--ia]` usa as mesmas frases fixas da 0.27.0
  (`tests/Fixtures/jack/triagem.csv` e as 40 de conferência) mais as sugestões com setor certo da tela Serviço
  da Jack. A comparação que vale é nas 40 de conferência: regras 60% exato e 77,5% no setor certo.
- **IA local da Jack** (escolha do Djalma: Gemma 3 1B na própria máquina, primeiro no Mac): adaptador
  `src/Jack/AiClassifier.php` (formato OpenAI, Ollama ou llama-server), JSON fechado, dados pessoais mascarados,
  timeout e volta para as regras. `JACK_AI=off|shadow|on` (padrão off). Em sombra, a tela Serviço da Jack mostra
  o que a IA diria em cada atendimento e o placar do período. Migração 025 (`source`, `model`, `ai_ms` em
  `talk_jack_decisions`); os acertos do Painel contam só as decisões reais.
- `tools/local/jack-ia-lab.sh` (Mac: Ollama + Gemma 3 1B, placar e modo de teste), `bin/jack-cenarios.php --ia`
  e serviço `jack-ia` (perfil `ia`) no compose do Pi, com o modelo em `deploy/ia/modelo.gguf`.
- **Carga de teste da Jack** (`bin/jack-carga.php enviar | reteste | placar`, só no lab): 500 mensagens fictícias
  de 60 clientes fictícios, triagem, conferência do setor e reteste do que ela errou com outro cliente. Tabela
  `talk_jack_carga` (migração 026); marca "teste" na tela Serviço da Jack. Números de teste têm DDD 00 e
  **nunca saem**: o WhatsApp de verdade recusa (`TestNumberGuard`) e o ERP não abre chamado nem consulta o
  cadastro deles. Primeira rodada no laboratório da nuvem: 93% no setor certo, nenhum erro grave.
- `bin/simular.php`: uma mensagem de cliente no número simulado, pelo Terminal.
- O acompanhamento é só leitura: usa o que a Jack já grava (`talk_jack_decisions` e as mensagens e notas
  assinadas por ela).

## [1.1.0] — 2026-11-22
Pedidos do Djalma em 22/11/2026: fila mais completa, distribuição automática e o chamado do SAC contado ao cliente.
### Adicionado
- **Distribuição automática** (`AUTO_ASSIGN=on`, padrão): quando só uma pessoa está online para o setor (atendente
  do setor ou supervisor), a conversa vai direto para ela, aparece no sino e fica uma nota interna. Quem mandou a
  conversa para a fila de propósito não a recebe de volta. Quem entra depois pega a fila parada.
- **Fila de atendimento**: mostra quem é a pessoa no ERP (vínculo, condomínio e unidade), o setor de destino, o
  assunto, a espera e **com quem está** (atendente, Jack ou ninguém), com o último movimento ("Jack encaminhou para
  Manutenção", "Distribuída para Ana"). Nova visão **Em atendimento**, com o tempo desde o aceite.
- **A Jack conta o chamado** (`JACK_TICKET_NOTICE=on`, padrão): ao encaminhar, cumprimenta pela hora, diz o número
  do chamado do SAC, a equipe, quem já está com a conversa e o link de acompanhamento, com três variações de texto.
- **Consulta pelo número**: o cliente manda o número do chamado (ou o protocolo do Talk) no WhatsApp e a Jack
  responde a situação, a última resposta da equipe e o link. Só mostra chamados do mesmo contato; a consulta não
  entra na fila de ninguém.
- O chamado no SAC leva contato, condomínio e unidade, setor, início e a conversa até ali (últimas 40 mensagens).
- `talk_conversations.helpdesk_url` (migração 023) e o link "acompanhar" no painel do contato.
### Alterado
- "Help Desk" virou **SAC** nas telas e mensagens. O erro de "SAC não ligado" explica o que configurar.
- Aba **Meus**: mostra também as conversas na fila que a pessoa pode atender.
### Corrigido
- Conversa encaminhada para um setor não aparecia para o supervisor em Meus nem em Em atendimento.
- `bin/seed-lab.php` num laboratório novo: a migração 021 criava a Jack com o id 1, o mesmo do supervisor.

## [1.0.0] — 2026-11-18
Fecha o primeiro roteiro (S1 a S8 e U1 a U6). O Talk fica separado do ERP, instalado num Raspberry Pi no escritório,
e busca os dados do ERP pela API (ADR 0005).
### Adicionado
- **Instalação no Raspberry Pi** (`deploy/instalar-pi.sh` e `docs/raspberry-pi.md`):
  - confere o aparelho e instala o Docker;
  - gera as chaves uma vez;
  - pergunta o domínio, o token do túnel e a ligação com o ERP;
  - sobe tudo, cria o primeiro supervisor e confere o ERP.
  Rodar de novo não troca nada.
- **Cloudflare Tunnel** (`COMPOSE_PROFILES=tunnel`, padrão): HTTPS sem abrir porta no roteador, sem IP fixo e com
  CGNAT. O Caddy (Let's Encrypt) continua como opção (`COMPOSE_PROFILES=caddy`).
- **2ª via do boleto** na conversa:
  - o botão "2ª via" mostra os boletos em aberto do morador no ERP (`GET /talk/charges`, ADR 0386 do ERP);
  - o atendente escolhe um, e ele vai ao cliente com a referência, o vencimento, o valor, a linha digitável, o Pix
    copia e cola e o link do app do morador;
  - o ERP decide o que pode sair: só proprietário ou responsável financeiro com o telefone do cadastro, até 3 boletos.
- `php bin/erp-check.php`: confere o endereço e o token do ERP sem gravar nada nem mostrar dado de ninguém.
### Alterado
- Pensado para o Pi:
  - todas as imagens têm versão ARM 64 bits;
  - o banco usa 256 MB de buffer (`DB_BUFFER_POOL`);
  - os logs do Docker ficam limitados a 30 MB por serviço;
  - o backup vai para uma pasta configurável (`BACKUP_DIR`, de preferência um disco externo).
- O `deploy/.env.example` vem sem domínio preenchido (o instalador pergunta).
### Corrigido
- Planilha do Painel: nenhuma célula vira fórmula no Excel (nome de contato como `=HYPERLINK(...)` ganha um
  apóstrofo). O mesmo achado veio da revisão de segurança do ERP.
## [0.28.0] — 2026-11-22
### Alterado
- **Jack reconhece mais assuntos.** Pesos e termos novos no classificador, sobretudo no Administrativo
  (cadastro, síndico, regimento, convenção, mudança, ata, reserva, documentos, certidão, proposta) e
  alguns do Financeiro e da Manutenção. Nas 105 frases de ajuste: de 70,5% para 99,0%. Nas 40 frases
  de conferência (escritas depois, não usadas no ajuste): 60% de acerto exato e 77,5% no setor certo.
  Nenhum erro grave nas duas.
- Pergunta sobre o síndico agora vai em silêncio para o Administrativo (antes a Jack respondia "fora do
  meu escopo" e transferia para o mesmo setor).

## [0.27.0] — 2026-11-22
### Adicionado
- **Frases fixas para medir a triagem da Jack** (JV1.2). `tests/Fixtures/jack/triagem.csv` tem 105
  frases fictícias no jeito do WhatsApp, cada uma com o setor certo. `php tools/jack-cenarios.php` mostra
  o acerto por setor e lista os erros; o teste `JackScenariosTest` trava se aparecer erro grave ou se o
  acerto cair. Primeira medição: 70,5% de acerto exato, 87,6% das conversas no setor certo, nenhum erro
  grave; o Administrativo é o mais fraco (7 de 25).

## [0.26.0] — 2026-11-16
### Alterado
- **Saiu a aba "Fila" de Atendimentos** (pedido do Djalma). Com o setor Geral ela ficou repetida: a
  tela abre em "Meus", e quem espera atendimento aparece em **Fila de atendimento** e no sino. O
  contador no menu lateral passa a vir do sino. Links antigos `/?aba=pending` levam para `/fila`.

### Adicionado
- **Aviso de transferência no sino.** Quando alguém transfere uma conversa para você ou para a fila
  de um setor seu, aparece "Conversa transferida para você/para o setor" com o nome do cliente, o
  protocolo e quem transferiu, e toca o alerta. O aviso some quando alguém do setor aceita, ou quando
  quem recebeu abre a conversa. Migration `022_transfer_alert.sql`.

### Corrigido
- **`bin/migrate.php` parava com "Duplicate column"** quando uma migration mudou de nome depois de já
  ter rodado (as da Jack viraram 020–022 ao juntar com o principal). Coluna ou índice que já existe
  agora é pulado com o aviso "já existe, mantido".

## [0.25.0] — 2026-11-16
### Adicionado
- **Jack cadastrada como atendente** (JV1.8). "Jaqueline (Jack)" aparece em Equipe e setores, no setor
  Geral, como atendente automática "sempre ligada". As mensagens dela saem com o nome dela na
  conversa. Ela não faz login, não recebe transferência, não aparece entre os atendentes online e não
  é editada nem desativada pela tela (liga e desliga com `JACK_MODE`). Migration
  `021_jack_atendente.sql`.

## [0.24.0] — 2026-11-16
### Adicionado
- **Setor Geral.** Toda mensagem nova cai na fila do Geral, à vista de quem atende o Geral e do
  supervisor. Depois de 1 minuto (`JACK_GENERAL_SECONDS`), com a pessoa sem escrever, a Jack lê tudo e
  distribui calada para Financeiro, Administrativo ou Manutenção. Se alguém aceitar ou transferir no
  Geral antes, a Jack não mexe mais na conversa e o chamado abre nesse momento. A espera conta desde a
  chegada. Número dedicado a um setor não passa pelo Geral. A migration `020_jack_geral.sql` cria o
  setor em quem já tem setores; o `bin/setup.php` cria na primeira instalação.

### Planejado
- Jack cadastrada como atendente (JV1.8) e boleto pelo WhatsApp com conversa e aviso do aplicativo
  (JV1.9), no `ROADMAP.md` e na ADR 0004.

## [0.23.0] — 2026-11-16
### Adicionado
- **Acertos da Jack no Painel** (Jack V1, etapa JV1.1). Supervisor e gerentes veem a taxa de acerto
  da Jack no período, por setor sugerido, as palavras que mais levaram a erro e os 20 últimos erros
  (protocolo, para onde ela mandou e onde a conversa ficou), com link para a conversa. O gerente vê
  só o que passou pelos setores dele. O texto do cliente não aparece no painel.

### Documentação
- `docs/jack/MANIFESTO.md`: manifesto e especificação da Jack (V1 e Completa), confrontado com o
  código da 0.21.0, com a tabela do que está feito, planejado e faltando. Plano da Jack V1 em etapas
  no `ROADMAP.md`.

## [0.22.0] — 2026-11-16
### Adicionado
- **Status do atendimento na conversa**: seletor no topo com Na fila, Em atendimento, Aguardando
  cliente, Aguardando retorno interno e Encerrado. "Na fila" devolve para a fila do setor, sem
  atendente; "Encerrado" abre a tela de encerrar de sempre. Num atendimento encerrado, o seletor
  oferece "Reabrir", bloqueado se o contato já tem outro atendimento aberto.
- "Aguardando cliente" sai sozinho quando o cliente responde; "Aguardando retorno interno" fica até
  o atendente mudar. Os dois aparecem como etiqueta laranja na lista de conversas.
- Cada mudança fica no histórico como nota interna (🔁 "Status alterado para…").
- Migração 019: coluna `stage` em `talk_conversations` (só acrescenta).
### Observação
- O status não é enviado ao Help Desk do ERP; reabrir no Talk não reabre o chamado de lá (a API do
  ERP ainda não tem essa ação).

## [0.21.2] — 2026-11-16
### Corrigido
- O aviso do sino ("A mais antiga espera há…") também deixa de contar o tempo com o setor fechado
  e os feriados, como o Painel e a Fila (faltou na 0.21.0).

## [0.21.1] — 2026-11-16
### Alterado
- **Protocolo SAC + AAMMDD + 5 dígitos** (ex.: `SAC26111600004`). A migração 018 passa os
  protocolos já emitidos para esse formato (os de 0.20 e os antigos `AAAAMMDD-NNNNN`); o número
  antigo fica guardado em `legacy_protocol` e continua achando a conversa na busca. Não apaga nada.
- **Protocolos da pessoa em uma linha por item**: número, data e situação; o atual com fundo verde e
  uma barra à esquerda (sem o "este"). O assunto aparece ao passar o mouse.
### Corrigido
- Busca por número de protocolo (novo, antigo ou chamado CH…) acha a conversa pelo número, uma
  linha por conversa. Antes dependia de o número aparecer no texto de alguma mensagem.
- O navegador não fica mais com o CSS/JS da versão anterior depois de atualizar: os arquivos de
  tela levam a versão no endereço.

## [0.21.0] — 2026-11-16
### Alterado
- **Tempo de espera só conta com o setor atendendo.** Fora do horário do setor e nos feriados a
  espera não corre: vale no Painel (espera média e planilha), na Fila de atendimento e nos alertas
  de espera. Na Fila, quem chegou com o setor fechado mostra "⏸ fora do horário" e o relógio fica
  parado até o setor abrir. Com o controle de horário desligado, nada muda.
- **Jack ainda mais rápida:** sem assunto claro espera 5 s (era 15 s); só um "bom dia", 30 s (era
  2 min) e vai para o Administrativo. Assunto claro continua indo na hora.

## [0.20.1] — 2026-11-16
### Corrigido
- **Mensagem demorava a aparecer na fila.** A Jack esperava 60 s sem mensagem nova antes de
  encaminhar. Agora, quando o assunto já está claro ("estamos sem água no bloco B"), a conversa
  entra na fila do setor na hora. Sem assunto claro, a espera caiu para 15 s; só um "bom dia",
  para 2 min (era 10). Padrões em `JACK_WAIT_SECONDS` e `JACK_MAX_WAIT_SECONDS`.
- No laboratório, a tela aberta faz a triagem e os envios a cada ~2 s (antes dependia da próxima
  ação na tela, até ~25 s).

## [0.20.0] — 2026-11-16
### Alterado
- **Protocolo no formato SAC**: `SAC` + data + sequência do dia, sem hífen (ex.: `SAC202611160003`).
  É o número interno do Talk, para acompanhar e passar para outra pessoa; vai junto
  (`talk_protocol`) quando o chamado é aberto no Help Desk do ERP, para saber de onde veio.
  Os protocolos antigos (`AAAAMMDD-NNNNN`) continuam valendo e aparecem na busca.
- **Protocolos da pessoa na lateral**: os atendimentos do contato, do protocolo mais novo para o
  mais antigo, 5 por página, com o atual marcado ("este") e o total. Quem não vê outro setor
  enxerga só os seus, com o aviso "+N em outros setores".

## [0.19.0] — 2026-11-15
### Adicionado
- **Som de alerta** quando chega mensagem de cliente ou conversa nova na fila: um "plim" curto,
  gerado pelo navegador (sem arquivo), com o sino balançando. Toca em qualquer tela: na de
  atendimentos na hora, nas outras quando a fila ou as respostas aumentam. No máximo um a cada
  3 s. Liga/desliga no menu do usuário ("Som de alerta"), guardado no navegador. O navegador só
  libera som depois do primeiro clique na página.
- **Botão "Abrir chamado"** na conversa (quando ainda não há chamado): assunto e descrição já vêm
  preenchidos com o que o cliente escreveu; abre no Help Desk do ERP na área do setor, com nome,
  telefone, condomínio e unidade do cadastro do ERP, e deixa uma nota interna com o número.
  Sem o Help Desk ligado (`ERP_API_URL`), explica o que falta.
### Alterado
- O contador do sino deixa de ser uma bolinha vermelha por cima do ícone: o sino vira um botão
  com o número ao lado, em tom suave.
- Os botões do topo da conversa quebram de linha inteiros, sem partir o texto.
### Corrigido
- A abertura automática do chamado passa a mandar condomínio e unidade do cadastro do ERP
  (antes ia só o nome e o telefone).

## [0.18.1] — 2026-11-15
### Adicionado
- `tools/local/whatsapp-check.sh`: confere, só lendo, por que o WhatsApp por QR Code não recebe
  ou não envia no laboratório: containers, migrações, `.env`, se o motor alcança o Talk (endereço
  do dev-apache, que muda quando o Docker reinicia), números conectados, webhook de cada número,
  últimos envios com o erro e erros do Talk no Apache. Não mostra chaves.

## [0.18.0] — 2026-11-15
Correções do primeiro teste real com WhatsApp por QR Code.
### Corrigido
- **Número do cliente chegava errado.** O WhatsApp passou a mandar um código interno (LID,
  terminado em `@lid`) no lugar do telefone; o Talk agora usa o telefone de verdade que vem junto
  (`remoteJidAlt`/`senderPn`).
- **A Jack falava com o cliente ao encaminhar.** Como combinado (ADR 0004), ela lê, entende e
  coloca a conversa na fila do setor certo **sem mandar mensagem**. Só um "bom dia" sozinho não
  gera resposta: ela espera o assunto. Fora do horário, o aviso configurado continua indo.
- **"Falta de água" ia para o Administrativo.** A Jack reconhece falta de água/luz/energia,
  cano, torneira, descarga, ralo e pressão da água como Manutenção.
- **`*` e `_` aparecendo nas mensagens.** A conversa mostra a formatação do WhatsApp como o
  celular mostra (*negrito*, _itálico_, ~riscado~, ```monoespaçado```); a lista de conversas
  mostra o texto limpo.
### Adicionado
- **Número do chamado do Help Desk.** Quando o ERP devolve o número do chamado (ex.:
  `CH2611153FA2`), ele fica guardado na conversa (`helpdesk_protocol`, migração 017) e é o que o
  cliente vê no aviso de fora do horário e no encerramento, no topo da conversa e na busca. Sem o
  Help Desk ligado continua valendo o protocolo do Talk.
- **Emojis no campo de resposta**: botão ao lado do clipe, com os mais usados, rostos, gestos,
  condomínio e atendimento; dá para escolher vários seguidos e Esc fecha.
- **Ícone do Connect Talk** na aba do navegador, nos favoritos e na tela inicial do celular
  (favicon, PNGs, apple-touch-icon e manifest).

## [0.17.2] — 2026-11-15
### Corrigido
- **Número de QR Code antigo tentava um endereço que não existe** ("Could not resolve host:
  evolution.lab"). Com o motor do WhatsApp configurado no servidor, todos os números de QR Code
  passam a usar ele, mesmo os cadastrados antes com endereço próprio. Os dados de teste do
  laboratório também deixam de trazer esse endereço.

## [0.17.1] — 2026-11-15
### Adicionado
- **QR Code funcionando como no Atendechat**, sem nenhum dado técnico na tela: o motor do WhatsApp
  (Evolution API, que usa o Baileys, a mesma biblioteca do Atendechat) passa a vir junto com o Talk.
  - Produção: serviços `whatsapp` e `whatsapp-db` no `docker-compose`; basta a `EVOLUTION_API_KEY` no `.env`.
  - Laboratório: `tools/local/whatsapp-lab.sh` sobe os dois containers ao lado do dev-apache, gera
    a chave e completa o `.env`. Não apaga nada; rodar de novo só confere.
  - O motor avisa o Talk das mensagens pela rede interna (`EVOLUTION_WEBHOOK_URL`).
- A janela do QR Code abre na hora, com "Gerando o QR Code…", espera o WhatsApp mandar o código
  (até ~10 s) e troca a imagem sozinha a cada ~20 s, como no WhatsApp Web.

## [0.17.0] — 2026-11-15
### Adicionado
- **Topo em todas as telas**, no padrão do Connect ERP:
  - busca de conversas (nome, telefone, protocolo ou mensagem) no alto, com atalho Ctrl K; de
    qualquer tela, a busca abre os resultados em Atendimentos, com "Limpar busca";
  - sino de notificações: conversas esperando na fila dos seus setores, clientes seus que
    responderam, agendamentos que falharam (7 dias) e, para o supervisor, números de WhatsApp
    desconectados. Cada aviso leva à tela certa e some quando o motivo some;
  - menu do usuário à direita: nome, e-mail, papel, "Online", Trocar senha e Sair.
- **Seletor de sistemas** no lugar do antigo bloco de perfil do menu: "Connect Talk" abre um
  pop-up com Connect ERP e Connect Talk (endereço do ERP em `ERP_WEB_URL`).
- **Etiquetas com cor livre:** além das 8 cores sugeridas, seletor de cor e campo com o código
  (#RRGGBB), com prévia da etiqueta.
### Alterado
- Abas de Atendimentos em formato segmentado, sem quebrar "Em atendimento" em duas linhas.
- Abas por setor da Fila com a cor do setor e o número em destaque, em vez de "Financeiro (0)".
- Texto das etiquetas um pouco mais escuro que a cor, para ler bem mesmo em cores claras.
### Removido
- Simulador de cliente da tela de Atendimentos (o painel da direita agora só mostra o cliente).
  O endereço `/lab/simulate` continua no laboratório para os testes automáticos.

## [0.16.2] — 2026-11-15
### Alterado
- **Cadastro de número por QR Code só com nome e número.** A tela não pede mais endereço da
  Evolution, nome da instância nem chave da API:
  - o servidor da Evolution é configurado uma vez no `.env` (`EVOLUTION_URL` e `EVOLUTION_API_KEY`);
  - o Talk cria na Evolution a instância `talk-<número>` e já mostra o QR Code ao salvar;
  - o número aceita formato livre, como `(31) 99999-0000`, e não pode repetir;
  - o setor do número aparece ao configurar depois; o uso do QR Code é sempre atendimento.
  - Números já cadastrados com endereço e chave próprios continuam funcionando.
- **Laboratório:** sem Evolution configurada, o QR Code é simulado e aparece o botão "Simular leitura".

## [0.16.1] — 2026-11-15
### Corrigido
- **Sessão expirada aparecia como erro 500.** O Apache não conhece o código 419 e trocava por 500,
  então a tela não mostrava "recarregue a página". Agora responde 403 com essa mensagem.
- **Prévia da mensagem fora do horário com o controle desligado.** A variável `{volta}` mostrava a
  hora atual; agora mostra a próxima abertura do horário configurado (ex.: "segunda-feira às 8h").

## [0.16.0] — 2026-11-14
### Adicionado
- **Pacote de produção** em `deploy/` (guia: `docs/producao.md`):
  - `Dockerfile`: PHP 8.2 + Apache, opcache, sem pacotes extras do sistema.
  - `docker-compose.yml` com cinco serviços:
    - `caddy`: HTTPS automático, sem compressão nem buffer no tempo real;
    - `app`: aplica as migrations sozinho ao subir;
    - `worker`;
    - `db`: MariaDB 11.4, sem porta exposta;
    - `backup`.
  - O projeto se chama `talk-php`, para não misturar com o Talk antigo em Node.
- **Worker como serviço:**
  - dá sinal de vida a cada 15 s;
  - `php bin/talk-worker --check` serve de verificação de saúde do Docker;
  - encerra de forma limpa com SIGTERM;
  - se reinicia sozinho a cada hora (`WORKER_MAX_MINUTES`) ou depois de 20 erros seguidos;
  - na primeira subida, espera as tabelas.
- **`/health`** (sem login): banco respondendo e há quantos segundos o worker deu sinal.
- **Backup diário:**
  - banco com `mariadb-dump --single-transaction` e arquivos das conversas, com `SHA256SUMS`;
  - só vira cópia quando termina inteira;
  - apaga as mais velhas que `BACKUP_KEEP_DAYS`.
- **`deploy/restore.sh`:** confere a cópia, pede confirmação e restaura banco e arquivos.
- **`bin/setup.php`:** primeira instalação. Cria os setores da Jack e o primeiro supervisor com
  senha gerada (mostrada uma vez).
- **`TRUST_PROXY=1`:** atrás do Caddy, o site reconhece o HTTPS (cookie `Secure`) e o IP real do
  cliente (limite de tentativas de login).

### Testado
- Subida do zero com o docker-compose (todos os serviços saudáveis).
- `setup`, login por HTTPS com cookie `Secure`.
- Tempo real "Online" passando pelo Caddy.
- IP forjado em `X-Forwarded-For` ignorado.
- Worker reiniciado pelo Docker depois de parar.
- Backup e restauração: dados e arquivos voltaram como no momento da cópia.

## [0.15.0] — 2026-11-14
### Adicionado
- Tela **Horário de atendimento** (`/configuracoes`, só supervisor):
  - **Agora:** cada setor aberto ou fechado, e quando volta.
  - **Horário geral:** até 3 faixas por dia (ex.: 8h às 12h e 13h às 18h), botão para copiar a
    segunda para os dias úteis.
  - **Setores:** segue o horário geral, horário próprio ou atende 24 horas (ex.: plantão da
    Manutenção).
  - **Feriados:** cadastro avulso e "incluir feriados nacionais" do ano (fixos, Carnaval, Sexta-feira
    Santa e Corpus Christi calculados pela Páscoa). No feriado só os setores de 24 h atendem.
  - **Mensagem fora do horário** com variáveis `{nome}`, `{protocolo}`, `{setor}`, `{horario}` e
    `{volta}` e prévia de como o cliente recebe.
- Fora do horário, quando a Jack encaminha, o cliente recebe essa mensagem no lugar do "já vamos te
  atender" (ex.: "A equipe responde segunda-feira às 8h"). Vai uma vez por atendimento; a conversa
  fica na fila do setor normalmente. Vale também para número fixo de setor e resposta a envio em
  massa.
- Fica **desligado** até o supervisor ligar; alterações e feriados vão para o registro de auditoria.
- Migration `016_hours.sql`.

### Mudou
- ROADMAP: S8 dividido em S8a (horário, feito) e S8b (produção).

## [0.14.0] — 2026-11-14
### Adicionado
- **Avaliação pós-atendimento:** ao encerrar um atendimento que teve atendente, o cliente recebe
  "Como você avalia o atendimento de *Ana*? Responda com um número de 1 (ruim) a 5 (ótimo)".
  Aceita "5", "4 - foi rápido", "4/5", estrelas (⭐⭐⭐⭐) e palavras (ótimo, bom, ruim...). A resposta
  fica na própria conversa encerrada (marcada "⭐ Avaliação") e o cliente recebe um obrigado. Vale
  por 24 h; uma mensagem que não é nota ("2 via do boleto") abre atendimento novo como sempre.
  Desliga com `TALK_RATING=off`.
- Tela **Painel** (`/painel`, no menu de todos): período (hoje, 7 dias, 30 dias, este mês ou datas
  livres), filtro por setor e atendente; atendimentos, % encerrados, espera média (da fila até
  aceitar), atendimento médio (de aceitar até encerrar) e nota dos clientes; gráficos por dia e por
  hora do dia; tabelas por setor e por atendente; distribuição das notas e últimos comentários.
  Supervisor vê tudo; gerente, os setores que gerencia; atendente, só os próprios atendimentos.
- **Exportar planilha:** CSV (abre direto no Excel) com um atendimento por linha: protocolo,
  datas, contato, setor, atendente, espera, duração, nota e comentário.
- Migration `015_ratings.sql`.

## [0.13.0] — 2026-11-14
### Adicionado
- Tela **Envio em massa** (`/envios`, para supervisor e gerentes de setor), com duas abas:
  - **Envios:** cada envio com situação (rascunho, agendado, enviando, pausado, concluído,
    cancelado), barra de progresso e números de pessoas, na fila, enviadas, entregues, lidas,
    responderam, falhas e fora; clicar num número abre a lista de destinatários filtrada.
  - **Modelos da Meta:** modelos aprovados por número oficial, com botão para sincronizar com a
    Meta (supervisor) ou cadastrar à mão.
- Novo envio: número oficial, setor que recebe as respostas, modelo, de onde vem cada variável
  (primeiro nome, nome, telefone, coluna da lista ou texto fixo), público (contatos com uma
  etiqueta ou lista colada do Excel), quando (agora ou dia e hora) e ritmo por minuto. Prévia ao
  vivo com quantos recebem, quem fica de fora e por quê (telefone inválido, repetido, bloqueado,
  pediu para sair, variável vazia) e como a mensagem chega para os três primeiros.
- O worker envia no ritmo escolhido; pausar, retomar e cancelar a qualquer momento; falha da Meta
  fica registrada no destinatário; confirmações de entrega e leitura atualizam os números.
- Resposta de quem recebeu o envio (até 3 dias) vai direto para o setor da campanha, com nota
  interna mostrando a mensagem enviada. "SAIR", "PARAR", "STOP"... tiram o contato dos próximos
  envios em massa (LGPD).
- Migration `014_campaigns.sql`.

## [0.12.0] — 2026-11-14
### Adicionado
- Tela **Agendamentos** (`/agendamentos`, no menu de todos): mensagens marcadas para um dia e
  hora, agrupadas por dia (Hoje, Amanhã, …), com abas Próximos, Enviados, Cancelados e Com falha.
- Novo agendamento: busca o contato (nome, telefone, condomínio) ou aceita um número novo com DDD;
  setor; dia e hora com atalhos (daqui a 1 hora, amanhã às 9h/14h, segunda às 9h); assinar com o
  nome de quem agendou.
- Botão **Agendar** dentro da conversa: já vem com o contato e o setor; fica uma nota interna na
  conversa dizendo o que foi agendado.
- Na hora marcada o worker manda: se o contato tem conversa aberta naquele número, a mensagem
  entra nela; senão abre uma conversa nova (protocolo e chamado) com quem agendou, ou na fila do
  setor se a pessoa estiver desativada.
- Regras: só pelos números de QR Code (a API oficial só aceita modelos aprovados fora da janela de
  24 h; isso fica no envio em massa); contato bloqueado não recebe (o agendamento é cancelado);
  número desativado marca falha. Cada um vê os agendamentos dos seus setores; editar e cancelar:
  quem agendou, o gerente do setor ou o supervisor.
- Migration `013_schedules.sql`.

### Mudou
- ROADMAP: S6 dividido em S6a (agendamentos, feito) e S6b (envio em massa pela API oficial).

## [0.11.0] — 2026-11-14
### Adicionado
- Tela **Equipe e setores** (`/equipe`, só supervisor), com três abas:
  - **Atendentes:** cadastro com nome, e-mail de login, senha inicial, papel (atendente, gerente ou
    supervisor), setores e, opcionalmente, o usuário correspondente no ERP. Busca, filtro por setor
    e por situação; quem está disponível, atendendo ou offline; atendimentos em andamento e
    encerrados hoje.
  - **Setores:** criar, renomear, cor e descrição; pessoas, fila, atendimentos e números de cada
    setor. Os três setores da Jack podem ser renomeados (ela continua reconhecendo) mas não
    desativados. Setor com atendimento aberto não desativa; ao desativar, números dedicados a ele
    voltam para a Jack.
  - **Registro de alterações:** quem cadastrou, alterou, desativou ou reativou o quê (sem senhas).
- **Desativar atendente:** a pessoa não entra mais, a sessão aberta cai na hora e os atendimentos
  dela voltam para a fila do setor, com nota interna. Sempre fica pelo menos um supervisor ativo e
  ninguém desativa ou rebaixa a si mesmo.
- **Trocar senha** (menu lateral, para todos): confirma a senha atual; as sessões em outros
  aparelhos caem. Senha: 8 a 72 caracteres, com letras e números. Redefinir pelo supervisor também
  derruba as sessões da pessoa.
- **Limite de tentativas de login:** 5 erros no mesmo e-mail ou 20 no mesmo IP em 15 minutos
  bloqueiam novas tentativas até a janela passar.
- Migration `012_team.sql` (`jack_key`, cor e descrição nos setores; `talk_login_attempts`;
  `talk_audit_log`).

## [0.10.0] — 2026-11-14
### Adicionado
- Tela **Conexão WhatsApp** (`/conexoes`, só supervisor; o item só aparece no menu dele):
  - vários números, cada um com tipo (QR Code pela Evolution API ou API oficial da Meta), uso
    (atendimento, envios em massa ou os dois), telefone e **setor do número**;
  - situação de cada número (conectado, aguardando leitura, desconectado, desativado), com a hora da
    última conferência e o erro, se houver; atendentes do setor do número;
  - **QR Code na tela**: ao conectar um número de QR Code, o Talk configura o webhook na Evolution
    (com o segredo no cabeçalho), mostra o QR Code e confere a cada 3 s até conectar;
  - API oficial: "Verificar" consulta o número na Meta (telefone e qualidade) e a tela mostra o
    endereço do webhook e o token de verificação para colar no Meta for Developers;
  - número **padrão**, ativar/desativar (mensagens novas de um número desativado são ignoradas),
    desconectar o celular, excluir (só número sem histórico).
- Número com setor: quem escreve nele vai direto para a fila desse setor, sem a Jack escolher.
  Número sem setor continua com a triagem da Jack.
- Evento `connection.update` da Evolution atualiza a situação do número.
- Tokens e chaves continuam cifrados; a tela só recebe os 4 últimos caracteres e senha em branco ao
  editar mantém a atual.
- Laboratório: QR Code de mentira com "Simular leitura"; números de exemplo (nenhum real); o
  simulador aceita o número de destino (`channel_id`).
- Migration `011_channels.sql`.

### Pendente
- Testar com uma Evolution e um número da Meta de verdade (aguarda aprovação para usar número real).

## [0.9.0] — 2026-11-14
### Adicionado
- Tela **Contatos** (`/contatos`): lista com busca por nome, telefone (com ou sem máscara),
  condomínio ou unidade; filtros por etiqueta e por situação (identificados no ERP, não
  identificados, bloqueados); 25 por página; número de atendimentos e último contato.
- Detalhe do contato: dados do ERP, etiquetas, atendimentos (só os que o usuário pode ver, com link
  para abrir a conversa) e notas. Editar o nome.
- **Bloquear contato** (supervisor e gerentes, com motivo): as mensagens da pessoa deixam de entrar
  (ficam só contadas) e os atendimentos abertos são encerrados sem aviso a ela. Desbloquear volta ao
  normal.
- Escopo (LGPD): supervisor vê todos os contatos; os demais, só quem já falou com os seus setores.
- Migration `010_contact_block.sql`.

## [0.8.0] — 2026-11-14
### Adicionado
- Tela **Fila de atendimento** (`/fila`, no menu lateral), no padrão da tela de referência:
  - em espera, tempo médio de espera (de quem está na fila agora), atendimentos de hoje e taxa de
    resolução (encerradas das conversas de hoje);
  - tabela por ordem de chegada com posição, contato, etiquetas, setor, protocolo e assunto, tempo de
    espera correndo ao vivo (amarelo a partir de 15 min, vermelho a partir de 30; `QUEUE_WARN_MINUTES`
    e `QUEUE_LATE_MINUTES`), prioridade e "Atender" (aceita e abre a conversa);
  - abas por setor, busca, ordenação por mais antigo, prioridade ou mais recente; menu ⋮ para mudar a
    prioridade (alta, normal, baixa);
  - distribuição da fila por setor (rosca), atendentes online, atendendo ou offline, e maior, médio e
    menor tempo de espera.
- Cada setor só vê a própria fila e os próprios números; o supervisor vê tudo.
- Presença: o atendente com a tela aberta aparece online (conexão de tempo real do último minuto).
- A espera conta a partir da entrada no setor: transferir para outro setor recomeça a contagem.
- Migration `009_queue.sql` (`queued_at`, `accepted_at`, `priority`, `last_seen_at`).
- Links `/?c=ID` abrem a conversa direto (usado pela fila e pelo chamado no ERP).

## [0.7.0] — 2026-11-14
### Adicionado
- Etiquetas (ex.: Síndico, Inadimplente, 2ª via, Obra), com cor. Ficam no **contato**: seguem a pessoa
  em todas as conversas, aparecem na lista e têm filtro próprio. Supervisor e gerentes cadastram (menu
  "Etiquetas"); quem vê a conversa aplica ou tira pelo "+" do painel. Até 10 por contato.
- Painel do contato no padrão da tela de referência: iniciais, vínculo no ERP, telefone, condomínio,
  unidade, e-mail, protocolo, etiquetas, **últimos chamados** da pessoa (só os que o setor pode ver,
  clicáveis; avisa quantos há em outros setores) e **notas do contato** (valem para todas as conversas;
  só o autor, o supervisor ou um gerente apagam).
- API: `GET/POST /api/tags`, `POST /api/tags/{id}` e `/{id}/delete`, `GET /api/conversations/{id}/panel`,
  `POST /api/conversations/{id}/tags`, `POST /api/conversations/{id}/contactnotes` e
  `/contact-notes/{nota}/delete`; `tag` no filtro de `/api/conversations`.
- Migration `008_tags_contact_notes.sql`; seed do laboratório com etiquetas e uma moradora fictícia
  "identificada no ERP".

## [0.6.0] — 2026-11-14
### Adicionado
- Arquivos nas conversas. O atendente envia imagem, áudio, vídeo, PDF, Word, Excel ou texto pelo clipe,
  colando um print no campo ou arrastando para a conversa (até 16 MB; a legenda sai assinada; áudio
  vai sem legenda). O que o cliente manda é baixado pelo worker (Evolution `getBase64FromMediaMessage`;
  API oficial pelo id da mídia), com 3 tentativas antes de ficar "indisponível".
- Na conversa: foto em miniatura, player de áudio e vídeo, cartão do documento com nome e tamanho.
  Na lista, a última mensagem aparece como "📷 Foto", "🎤 Áudio" etc.
- `/media/{id}`: o arquivo só abre para quem vê a conversa (mesma regra de setor e de histórico
  oculto). Fica fora da pasta pública (`TALK_STORAGE`, padrão `./storage`); o tipo é conferido pelo
  conteúdo, não pelo nome. Migration `007_media.sql`.
- Simulador do laboratório: o cliente também manda arquivo (clipe).

### Corrigido
- Atualização em tempo real apagava o que o atendente estava digitando; agora o rascunho fica.
- Paginação das mensagens ignorava o "histórico oculto" da transferência sem manter histórico.
- Triagem da Jaqueline passa a ler também a legenda de foto e vídeo (ex.: foto "água vazando").

### Atenção na instalação
- O PHP precisa aceitar envio de 17 MB (`public/.htaccess` e `public/.user.ini` já trazem isso).
- Incluir a pasta `storage/` no backup.

## [0.5.1] — 2026-11-14
### Adicionado
- Mensagens rápidas: no campo de resposta, `/` abre a lista (filtra pelo atalho e pelo texto; setas,
  Enter/Tab inserem, Esc fecha). Campos trocados na hora: `{primeiro_nome}`, `{nome}`, `{protocolo}`,
  `{setor}`, `{atendente}`. Cadastro no menu lateral: supervisor cria gerais e de qualquer setor;
  gerente cria só do seu setor; atendente só usa as gerais e as do seu setor.
  API `GET/POST /api/quick-messages`, `POST /api/quick-messages/{id}` e `/{id}/delete`.
  Migration `006_quick_messages.sql`; exemplos no seed do laboratório.

## [0.5.0] — 2026-11-14
### Adicionado
- `ROADMAP.md` até a v1.0 (sistema completo primeiro, Jack depois) e `docs/porte-atendechat.md`.
- Trocar atendente no padrão da tela de referência: para um setor ou direto para um atendente do
  setor, motivo de até 500 caracteres com contador e opção "manter histórico visível" (sem ela, o
  novo atendente vê a conversa a partir da transferência; gerente e supervisor veem tudo).
  Migration `005_transfer_history.sql`.

## [0.4.1] — 2026-11-14
### Alterado
- Mensagens assinadas como *Jack:* (pedido do Djalma); na apresentação ela continua dizendo que se chama Jaqueline.

### Adicionado
- "Digitando…" antes de cada mensagem da Jaqueline (`JACK_TYPING_SECONDS`, padrão 20 s + 1 s a cada
  8 letras, até 90 s): o worker mostra a digitação (Evolution `sendPresence`; API oficial
  `typing_indicator`) e só depois envia. Migration `004_typing.sql`.
- Simulador do laboratório mostra "digitando…" e só exibe ao cliente o que já foi enviado.

## [0.4.0] — 2026-11-14
### Alterado
- Sem menu de números: a Jaqueline espera a pessoa terminar de escrever, entende o assunto, abre o
  chamado no setor certo e avisa com o protocolo. Só "oi" → ela pergunta como pode ajudar. Assunto
  não reconhecido → Administrativo. Triagem roda no `bin/talk-worker` (a cada 5 s).
- Novas variáveis: `JACK_WAIT_SECONDS` (60) e `JACK_MAX_WAIT_SECONDS` (600); `JACK_MODE` = auto | off.

## [0.3.2] — 2026-11-14
### Corrigido
- Compatível com MySQL 8 (o banco do XAMPP do Mac): `last_value` é palavra reservada no MySQL 8 e
  derrubava a criação das tabelas. Testes passam em MariaDB 11.4 e MySQL 8.0.
- `bin/migrate.php` roda comando por comando, mostra o erro e recria tabelas que faltam mesmo se a
  migration já constar como aplicada.

## [0.3.1] — 2026-11-14
### Adicionado
- Jaqueline se apresenta quando perguntam se é robô/IA e passa adiante o que está fora do escopo
  (textos aprovados em `Texts`).
### Alterado
- Novo layout no padrão da tela de referência da Fila: menu lateral cinza, logo dourada da
  Connect Condomínios (provisória, em SVG), cabeçalho da página e painéis em cartões; login escuro.
- Sugestão da Jack aparece como uma linha discreta, sem foto nem selo "automático".

## [0.3.0] — 2026-11-14
### Adicionado
- Jack, fase J1 (ADR 0004): classificador por regras (Financeiro, boleto, Administrativo, cotação,
  Manutenção), modo `JACK_MODE` off/shadow/auto (padrão shadow), nota interna com a sugestão e
  avatar, registro em `talk_jack_decisions` e acertos em `GET /api/jack/stats` (supervisor e gerentes).
- Telas de referência em `docs/referencias/` e plano em `docs/telas.md`; paleta verde e dourado.
### Corrigido
- Quem transfere para outro setor não vê mais o aviso "Sem acesso a esta conversa".

## [0.2.0] — 2026-11-14
### Adicionado
- Aplicação web: login, caixa de entrada (Fila, Meus, Em atendimento, Encerrados), conversa,
  aceitar/responder/transferir com nota/encerrar, busca, tempo real por SSE.
- Simulador de cliente e canal "lab" para testar sem WhatsApp.
- Instalação do laboratório `talk.connect.lab` no XAMPP compartilhado (`tools/local/install-lab.sh`).
- Integração com o ERP por API REST (`ErpApi`, `HttpContactDirectory`, `HttpHelpdesk`) e
  especificação da API para a equipe do ERP (`docs/api-erp.md`).
- Usuários próprios do Talk (`talk_users`).
- ADR 0004 (proposta): Jack, primeiro atendimento automático por regras, com lembrete de espera.
### Alterado
- Contrato da API do ERP alinhado ao repositório `connect-erp`: rotas `/api/v1/talk/*`,
  campos em inglês, resposta `{"data"}`, áreas do Help Desk, idempotência por `talk_protocol`
  e nova rota de boletos em aberto.
- ADR 0003: Talk em hospedagem separada do ERP. Falha do ERP não para o atendimento.

## [0.1.0] — 2026-11-14
### Adicionado
- Fase 1 do núcleo: migrations MariaDB, canais QR Code (Evolution) e oficial (Cloud API),
  protocolo por conversa, menu e roteamento por setor, identificação pelo telefone,
  permissões por setor/gerente/supervisor, transferência com nota, busca, SSE, worker de envio.
- 30 testes automatizados (unitários + integração com MariaDB 11.4).
