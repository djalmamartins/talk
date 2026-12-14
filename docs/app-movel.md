# App do Connect Talk para iPhone e Android

App dos atendentes da Connect, em React Native (Expo), na pasta [`mobile/`](../mobile). Decisão na
[ADR 0007](decisions/0007-app-movel-react-native.md). Layout aprovado pelo Djalma em 27/11/2026 (padrão da lista de
mensagens do iPhone, com as cores e o símbolo da Connect).

## O que o app faz (app 1.3.0, Talk 1.24.0)

| Aba / tela | O que mostra | Rota do Talk |
|---|---|---|
| Entrar | Endereço do Talk (uma vez) e "Entrar pelo Connect ERP"; no laboratório, e-mail e senha | `GET /api/app/config`, `/app/entrar`, `POST /api/app/token` ou `POST /api/app/login` |
| Fila | Quem espera, filtro por setor, tempo de espera (fica laranja depois de `QUEUE_WARN_MINUTES`), botão Atender | `GET /api/queue`, `POST /api/conversations/{id}/accept` |
| Meus | Minhas conversas: Todos, Não lidas, Aguardando, Encerrados; botão de lápis para Contatos e nova conversa | `GET /api/conversations?tab=mine` (e `closed`) |
| Contatos | Busca por nome, telefone, condomínio ou unidade; ficha com o que veio do ERP, conversas anteriores e notas; "Mandar mensagem" e "Nova conversa com um número" | `GET /api/contacts`, `GET /api/contacts/{id}`, `POST /api/conversations/start` |
| Conversa | Mensagens (com o *negrito* do WhatsApp), foto inline (toque abre em tela cheia), localização em cartão com "Abrir no mapa", figurinha sem balão, áudio com tocador, documento e vídeo que abrem no visualizador do celular, nota interna, resposta com `/` para respostas rápidas, anexo (foto ou documento), gravar áudio (microfone), Atender, Transferir (setor, pessoa, motivo), Aguardando cliente, 2ª via do boleto (lista do ERP e Enviar), Encerrar, Reabrir | `GET /api/conversations/{id}`, `/media/{id}` (no iPhone, áudio do WhatsApp com `?como=m4a`) e as ações `reply`, `notes`, `attach`, `transfer`, `status`, `charges`, `close`, `read` |
| Grupos | Os grupos do WhatsApp, fora da fila: busca, filtro "Me marcaram", o grupo com nome de quem escreveu, "@telefone" com o nome, fotos, áudios, documentos, localização, figurinha, reações e enquete (só os votos; quem votou fica na web); responder (toque e segure para citar), anexo e áudio de voz; "Marcar como vistas" quando marcam a Connect | `GET /api/groups`, `GET /api/groups/{id}/messages`, `POST …/reply`, `…/attach`, `…/handled`, `/media/grupo/{id}` |
| Avisos | O mesmo sino da web (fila, transferências, não lidas, agendamentos, avaliações) | `GET /api/notifications` |
| Você | Nome, papel, setores, endereço do Talk, versão e Sair | `GET /api/me`, `POST /api/app/logout` |

Com o app aberto, as listas se atualizam sozinhas pelo tempo real (`/events`, o mesmo SSE da web). Com o app fechado,
quem avisa é a notificação:

- **Novo na fila · Setor**: conversa nova que a pessoa pode pegar (setor dela, fila Geral; gerente e supervisor também);
- **Nova mensagem**: o cliente escreveu numa conversa que é da pessoa;
- **Transferido para você** ou **Transferido para a fila · Setor**.

Tocar na notificação abre a conversa. Quem fez a ação não é avisado.

**Tablet (iPad e Android):** de 768 pontos de largura para cima, a tela se divide: abas e lista à esquerda (340 a 420 de
largura), conversa aberta à direita, como o Mail do iPad. O tablet gira (em pé ou deitado); o celular fica sempre em pé.
iPad em tela dividida com outro app, estreito, volta ao jeito do celular. O iPad mini em pé (744) usa o jeito do celular.

**Abertura:** a tela nativa mostra o logo da Connect (240 de largura sobre `#ECEEED`, `expo-splash-screen`); a
animação (`src/components/IntroAnimation.js`) começa do mesmo quadro, troca para as letras de "talk" pulando e desenha o
balão. Cerca de 3 s; um toque pula; respeita "Reduzir movimento".

**Nova conversa:** manda a primeira mensagem na hora, pelo número de atendimento (QR Code), assinada com o nome de quem
mandou, e a conversa já fica com essa pessoa (fica registrada em Agendamentos como enviada). Só nos setores da pessoa
(supervisor: todos). Se o cliente já tem conversa aberta, nada é enviado: o app abre essa conversa, ou avisa com quem ela
está se a pessoa não a vê.

**Gravar áudio:** o botão do microfone aparece com o campo vazio. Grava em M4A (AAC, mono, 64 kbps), até 10 minutos; o
Talk converte para Ogg/Opus e manda ao WhatsApp como mensagem de voz (`voice=1`, igual à web; antes da 1.3.0 o app mandava
como arquivo de áudio). Funciona no atendimento e nos grupos. O microfone só é pedido na primeira gravação.

Ainda não está no app (fica na web): agendamentos, envio em massa, painel, equipe, conexões do WhatsApp, configurações,
abrir chamado no SAC, criar enquete, convite e dados do grupo, menu da mensagem (reagir, apagar, editar, encaminhar),
busca na conversa, fixar e favoritas.

**Áudio no iPhone:** o iPhone não toca o formato do áudio do WhatsApp (Ogg/Opus). O app pede ao Talk uma cópia em M4A,
que o servidor faz uma vez com o `ffmpeg` e guarda ao lado do original. A imagem de produção já instala o `ffmpeg`; fora
dela, instale (`sudo apt install ffmpeg`) ou aponte `FFMPEG=` para o programa. Sem ele, o app mostra "Não consegui tocar
aqui" e oferece abrir o áudio em outro app. No Android o áudio original toca direto.

## Segurança e LGPD

- Arquivos abertos no app (fotos, áudios, documentos) ficam no cache do app e são apagados ao Sair.
- O app não guarda senha. No celular fica só o token do aparelho (`tka_…`), no cofre do sistema (Keychain no iPhone,
  Keystore no Android, via `expo-secure-store`). No servidor fica só o hash.
- O token vence depois de `APP_TOKEN_DAYS` (30) dias sem uso e cai ao Sair, ao desativar a pessoa no Talk, ao trocar a
  senha (modo senha) ou quando o ERP diz que ela perdeu a permissão do Talk.
- O login pelo ERP passa pelo navegador do sistema, com o 2FA do ERP. O código de volta vale 2 minutos, uma vez só, e
  precisa vir com o mesmo `state` que o app gerou. Códigos errados contam no limite de tentativas (10 por IP em 15 min).
- Notificação: `PUSH_PREVIEW=nome` (padrão) mostra só o nome do cliente. `texto` mostra o começo da mensagem e manda esse
  texto para o Expo, a Apple e o Google; só ligue com o de acordo do responsável pela LGPD. `nada` esconde até o nome.

## Servidor do Talk (o que muda)

- Migração `030_app_movel.sql`: tabelas `talk_app_tokens` e `talk_app_login_codes`. Roda sozinha com `bin/migrate.php`.
- O worker (`bin/talk-worker`) manda as notificações a cada 3 s (`PUSH=on`). No laboratório, cada pedido também manda.
- `.env`: `APP_TOKEN_DAYS`, `PUSH`, `PUSH_PREVIEW`, `EXPO_ACCESS_TOKEN` (opcional) e `APP_SCHEME` (padrão `connecttalk`).
- `public/.htaccess` passa o cabeçalho `Authorization` ao PHP.
- O celular precisa alcançar o Talk por HTTPS fora do escritório (Cloudflare Tunnel, [raspberry-pi.md](raspberry-pi.md)),
  e o endereço digitado no app tem de ser o mesmo `TALK_URL` do `.env` do ERP (é para lá que o ERP devolve o login).
- O worker precisa sair para `https://exp.host` (serviço de push do Expo).

## Rodar no laboratório

Precisa de Node 22 e de um celular (ou simulador). O login pelo ERP volta ao app pelo endereço `connecttalk://`, então
use um **build de desenvolvimento** (o Expo Go não abre esse endereço).

```bash
cd mobile
npm install
npx eas-cli@latest login            # conta do Expo (gratuita)
npx eas-cli@latest init             # grava o projectId no app.json (precisa para as notificações)
npx eas-cli@latest build --profile development --platform android   # ou ios (precisa da conta Apple)
npx expo start --dev-client         # depois de instalar o build no celular
```

No app, em "Endereço do Talk", use o endereço que o celular alcança (no Mac, o IP da máquina na rede, por exemplo
`http://192.168.0.10:8080`, ou o túnel). Com `TALK_LOGIN=senha` o app pede e-mail e senha do Talk.

Testes rápidos sem celular: `npm test` (funções de data e texto) e `npx expo export --platform android` (o app compila).

## Publicar nas lojas

1. Contas: Apple Developer (US$ 99/ano) e Google Play Console (US$ 25 uma vez), no nome da Connect.
2. Ícone: o balão "talk" grafite sobre o floral cinza da Connect, escolhido pelo Djalma em 01/12/2026 (o mesmo
   `public/assets/icons/talk.svg` da web). Os PNGs de `mobile/assets/` saem desse SVG: ícone 1024, Android adaptativo
   (fundo floral, frente com o balão, monocromático), abertura (`splash`) sobre `#ECEEED` e notificação em branco.
   O ícone continua grafite; as cores do app seguem a web desde a 1.3.0: destaque verde `#12804A`, balão enviado
   `#E2F3E9` e fundo da conversa `#E3EFE7` (`src/lib/theme.js`). O floral do fundo é `src/components/Floral.js`.
3. `npx eas-cli@latest build --profile production --platform all` e `npx eas-cli@latest submit`.
4. Para a Apple: conta de teste para a revisão (um usuário do ERP só com acesso ao Talk e dados fictícios), política de
   privacidade publicada e a explicação de que o app é de uso interno da Connect. Se a Apple pedir, dá para distribuir só
   para a equipe (Apple Business Manager / app personalizado) em vez da App Store aberta.
5. Testes antes: build `preview` (APK direto no Android) e TestFlight no iPhone.

## Arquivos

```
mobile/
  app.json, eas.json         nome, ícone, connecttalk://, identificador br.com.connect.talk, builds
  src/app/                   telas (Expo Router): login, (tabs)/index (Fila), meus, avisos, voce, conversa/[id], contatos/
  src/lib/selection.js       abrir conversa: tela cheia no celular, painel da direita no tablet
  src/lib/split.js           quando dividir a tela (768) e a largura da lista
  src/lib/api.js             chamadas ao Talk com o token
  src/lib/auth.js            entrar (ERP ou senha) e sair
  src/lib/push.js            permissão e registro da notificação
  src/lib/media.js           baixar e abrir anexos com o token; cache apagado ao Sair
  src/lib/realtime.js        /events (SSE) com o app aberto
  src/components/            peças das listas, conversa (ConversationView.js), anexos, gravador de áudio,
                             nova conversa (NewMessageSheet.js) e o símbolo da Connect
src/Service/AppTokens.php    token por aparelho e código de login
src/Service/PushNotifier.php notificações pelo Expo
src/Media/MediaStore.php     cópia M4A dos áudios para o iPhone (m4a())
```
