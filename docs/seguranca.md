# Segurança do Talk e o kit de segurança do ERP

Referência: "Kit de segurança para CMS", versão 1.0 (ERP 1.12.108, 29/12/2026). Este documento diz, item por item,
onde cada regra do kit fica para o Talk: **no Talk** (feito aqui), **no ERP** (o Talk depende dele e não duplica),
**não se aplica**, ou **decisão do Djalma** (campos da seção 0 do kit, que ninguém deve inventar).

Desde a decisão de 01/12/2026, o ERP é a fonte da verdade de pessoas, usuários e permissões. Em produção o Talk roda
com `TALK_LOGIN=erp`: quem confere senha, 2FA, limite de tentativas, bloqueio da equipe e a permissão
`talk.access` é o ERP. A senha própria do Talk só existe no laboratório e em `TALK_LOGIN=senha`.

## O que o Talk faz (1.27.0)

| Kit | Regra | No Talk |
|---|---|---|
| 5 | Regra de senha (10 a 30, classes, sem nome/e-mail/ano/sequência, sem vazada) | `PasswordPolicy`, só para a senha própria do Talk. Palavras do sistema: Connect, Talk, condominio, whatsapp (nome do produto já existente). Have I Been Pwned por k-anonimato, 3 s, fora do ar = passa; `PASSWORD_PWNED_CHECK=off` desliga |
| 6 | Mensagem única e tempo igual | Senha do Talk: "Credenciais inválidas. Confira os dados e tente novamente." e hash de mentira para conta que não existe; senha acima de 40 caracteres nem é conferida. Pelo ERP: a mensagem é a do ERP |
| 7a | 6 por conta e 30 por IP em 15 min, HMAC, trava da conta | `LoginGuard` (talk_login_attempts guarda só HMAC com a TALK_KEY; `GET_LOCK` por conta, nunca por IP). Vale para a tela de entrada, o app e o código do login pelo ERP. O ERP também limita do lado dele |
| 7a | IP do cliente atrás do proxy | `ClientIp`: o primeiro IP, lido da direita, que não é de proxy confiável (`TRUSTED_PROXIES`, vazio = rede interna do Docker). Antes valia o primeiro do cabeçalho, que o navegador forja |
| 9 | Cookie HttpOnly, Secure, SameSite=Lax, modo estrito, id novo no login | Já existia (index.php e deploy/php.ini) |
| 15 | Tokens do app com hash, validade e revogação | Já existia (`AppTokens`: sha256, 30 dias renovados no uso, cai quando o ERP tira o acesso) |
| 15 | Webhook com segredo e corpo não confiável | Já existia: Evolution com `X-Talk-Secret` comparado em tempo constante, Meta com assinatura |
| 16 | SQL preparado, escape de saída, CSRF, CSP, cabeçalhos | Já existia (CSP sem script inline desde 1.18.7, CSV sem fórmula). Novo: `X-Robots-Tag: noindex` em tudo, robots.txt fechado, `Permissions-Policy` (só o microfone, para gravar áudio) |
| 16 | Teste que varre o código | `tests/Unit/SecurityKitTest::test_varredura_do_codigo` |
| 17 | Tipo real do arquivo, tamanho, nome gerado | Já existia (`MediaStore`: finfo, lista fechada, 16 MB, sem SVG) |
| 18 | Trava contra robôs | `BotGuard`, antes de qualquer rota (ver abaixo) |
| 18 | Prova de pessoa nos formulários abertos | Tela de entrada: campo armadilha `site_url` e 1,5 s mínimo desde que a tela abriu (envio sem a hora marcada também é recusado) |
| 21 | `.env` fora da web | O Apache serve só `public/`; o `.env` fica fora |

### Trava contra robôs

- Ferramentas de ataque e robôs de IA (os que treinam e os que buscam para uma pessoa): 403 em tudo, porque o Talk
  não tem site público.
- Sondagem (`wp-login.php`, `.env`, `.git`, `phpmyadmin`, qualquer `.php` que não seja o `index.php`…): 404 e 1 ponto
  (scanner: 5). 10 pontos na mesma hora bloqueiam o IP até a hora fechar.
- Excesso de pedidos em 5 minutos: logado 1.500 por pessoa (web) ou por aparelho (app); sem login API 600,
  formulário 120, página 900 e teto de 3.000 por IP.
- **Diferença do kit, de propósito:** o teto por IP só conta pedidos sem login. O escritório inteiro sai pelo mesmo
  IP público, e o kit contaria os atendentes juntos.
- Ficam fora: `/health`, `/webhook/{canal}` (Evolution e Meta), `/.well-known` e o tempo real `/events`. O Talk chama
  a API do ERP, e o ERP não chama o Talk, então a trava não toca o ERP.
- Contadores em arquivo (`BOT_GUARD_DIR`, padrão `/tmp/talk-bot-guard` no container), com o IP só em sha256.
  Laboratório sem contadores. `BOT_GUARD=off` só no teste de carga (`deploy/carga` já vem assim).

## O que fica no ERP (o Talk não duplica)

| Kit | Regra | Situação |
|---|---|---|
| 3, 4 | Papéis, Administrador global por lista, domínio da equipe por data | ERP (`talk.access`, `AccessGuard`). O Talk revalida o acesso no ERP a cada 10 min |
| 7b | Bloqueio da conta da equipe após 5 senhas erradas | ERP, dentro do `Auth::attempt`, que o login com senha do Talk também usa |
| 8 | 2FA | ERP. O login com senha na tela do Talk pede o código quando a conta tem 2FA (428) |
| 10 | "Lembrar de mim" | Só na tela de entrada do ERP (botão "Entrar pelo Connect ERP") |
| 14 | Recuperação de senha | ERP |
| 20 | Auditoria de acesso | ERP grava o login; o Talk grava a própria auditoria (talk_audit_log) |

### Achado para o ERP (não mudei nada lá)

O formulário de e-mail e senha da tela do Talk usa `POST /api/v1/talk/staff/password-login` do ERP. Nesse caminho o
ERP confere senha, 2FA, limite e bloqueio, mas **não** manda o e-mail "Novo acesso à sua conta" nem aplica o "Fui eu"
(seção 11): esses dois só existem no login web do ERP. Quando `DEVICE_APPROVAL_FROM` for ligado no ERP, quem entra
pelo formulário do Talk passa sem a confirmação. Caminhos possíveis (decisão do Djalma):

1. Deixar no Talk só o botão "Entrar pelo Connect ERP", que passa pelo login web do ERP com tudo (mais simples).
2. O ERP ganhar o aviso e o "Fui eu" nesse endpoint, com o Talk mandando um identificador do aparelho (cookie
   próprio do Talk), porque para o ERP o aparelho é sempre o Pi.

## Não se aplica ao Talk

- **E-mails (seção 19)**: o Talk não manda e-mail. Avisos ao cliente saem pelo WhatsApp, com as regras do envio em massa
  (ADR 0010) e o número "só envios".
- **Aprovação por duas pessoas (13)**: não há dado bancário no Talk. O mais perto são os tokens da Meta/Evolution em
  Conexão WhatsApp (só supervisor, cifrados com a TALK_KEY). Entra em `{ACOES_DUAS_PESSOAS}` só se o Djalma quiser.
- **Acesso de emergência por terminal (21)**: o Talk não tem senha de administrador em produção; o acesso vem do ERP.

## Decisão do Djalma (campos da seção 0)

Nada disso foi inventado; fica desligado até ele decidir.

- `{ACOES_CRITICAS}` no Talk ("Confirme que é você", seção 12). Candidatas: conectar/desconectar/apagar número em
  Conexão WhatsApp, trocar token da Meta, exportar o CSV do Painel, iniciar envio em massa. Precisa de um endpoint no
  ERP que reconfirme senha + código sem abrir um login novo.
- `{ACOES_DUAS_PESSOAS}`: ver acima.
- Cloudflare Turnstile no formulário (opcional no kit): precisa das chaves `TURNSTILE_SITE_KEY`/`TURNSTILE_SECRET_KEY`
  e de liberar `challenges.cloudflare.com` na CSP. Não feito.

## Lacunas conhecidas

- Fotos recebidas e enviadas guardam os metadados (EXIF/GPS). Tirar exige reprocessar a imagem e aplicar a rotação
  do EXIF antes, senão foto de celular fica deitada. Não feito.
- Antivírus nos arquivos (17b): desligado também no ERP.
- A trava de robôs conta por processo do Apache com trava de arquivo; com vários servidores atrás de um balanceador
  cada um contaria só o seu (não é o caso do Pi).
