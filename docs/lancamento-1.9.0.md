# Talk 1.9.0 — versão de produção

Preparada em 07/12/2026 a pedido do Djalma ("Qual a versão vamos mandar para produção, pode preparar"). É a versão que
vai para o Raspberry Pi do escritório. Nada foi instalado no Pi nem ligado a número real de WhatsApp: isso é feito pelo
Djalma, seguindo o roteiro abaixo, depois de mesclar os dois PRs.

## O que entra

| Parte | Origem | O que muda para o atendente |
|---|---|---|
| 1.7.1 (já na main) | PRs #10 e #11 | Login pelo ERP, SAC nos dois sentidos, supervisor e foto vindos do ERP |
| 1.7.2 | PR #12 | Entrar na tela do Talk com o e-mail e a senha do ERP (com 2FA); alternador "Ambientes Connect" igual ao do ERP, sem pedir login de novo; menu lateral escuro; **Cadastrar no ERP** o contato que se identificou; abrir chamado mostra o motivo quando o ERP recusa |
| 1.8.0 | PR #13 | Servidor e web: tela de entrar com o ícone "talk" grafite, nova conversa iniciada pelo atendente (`POST /api/conversations/start`). O app do celular (1.2.0) vem junto no repositório, mas **não faz parte do lançamento**: falta teste em aparelho real e as contas das lojas |
| 1.8.1 | PR #14 | **Enviar 2ª via do boleto** sempre à vista, com o PDF do boleto no WhatsApp |
| 1.9.0 | este PR | `erp-check` avisa os escopos que faltam; estas notas |

Fica de fora: o PR #4 (arquitetura, roteador) e a Jack (volta numa versão seguinte, ADR 0006).

## Precisa do ERP 1.9.61

O PR do connect-erp junta o #879 (ADRs 0759, 0760 e 0761) e o #890 (ADR 0757) sobre a main de 07/12. Sem ele, o Talk
funciona, mas a troca de ambiente cai no link direto, o login com senha e o Cadastrar no ERP respondem erro e a 2ª via
vai sem o PDF. **Publique o ERP antes do Talk.**

## Testes desta versão (07/12/2026, na nuvem)

- Talk: PHPUnit completo em MariaDB 10.11 e em MySQL 8.0.46 (o MySQL do Mac do Djalma). Resultado no PR.
- ERP: `php tests/legacy/run.php` em MariaDB. Resultado no PR.
- Não testado: o Pi de verdade (ARM), o WhatsApp real, o ERP de produção e o app em celular.

## Roteiro de produção (marque cada item)

### No ERP de produção
- [ ] Backup do banco do ERP.
- [ ] Publicar o ERP 1.9.61 e rodar `composer db:migrate` (aplica `20261201_1900_talk_staff_sessions` e o registro das versões).
- [ ] No `.env` do ERP: `TALK_URL=https://talk.connectcondominios.com.br` (o endereço que o Talk vai usar).
- [ ] Usuário "Connect Talk (integração)" com acesso aos condomínios atendidos e permissão de atender chamados.
- [ ] Em **Configurações › Integrações**, criar o token `ctk_` desse usuário com os escopos: `condominiums.read`,
      `people.read`, `residents.read`, `charges.read`, `tickets.write`, `staff.login` e `people.write`.
      Opcional: limitar ao IP do escritório. O token aparece uma vez; ele vai direto para o `.env` do Pi.
- [ ] Em **Studio › Usuários**, dar "Atendimento por WhatsApp (Connect Talk)" (`talk.access`) a cada funcionário que vai
      atender. Só eles entram no Talk. Supervisor = gerente do setor ou Desenvolvedor/Administrador global.

### No Raspberry Pi (`docs/raspberry-pi.md`)
- [ ] Pi 4/5 com 4 GB ou mais, SSD no USB 3, cabo de rede e nobreak.
- [ ] Túnel da Cloudflare `connect-talk` com o subdomínio `talk` apontando para `app:80` (passo 3 do guia).
- [ ] `git clone --depth 1 https://github.com/djalmamartins/talk ~/talk` (depois de mesclar na main) e
      `bash ~/talk/deploy/instalar-pi.sh`. Responder: endereço do Talk, token do túnel, `ERP_API_URL`
      (`https://erp.connectcondominios.com.br/api/v1`) e o token `ctk_`.
- [ ] Guardar o `TALK_KEY` do `deploy/.env` num gerenciador de senhas.
- [ ] `cd ~/talk/deploy && sudo docker compose exec app php bin/erp-check.php`: tudo OK, sem "Aviso".
- [ ] Apontar `BACKUP_DIR` para o pendrive ou HD externo.

### Primeiro dia
- [ ] Entrar com o usuário do supervisor (e-mail e senha do ERP) e conferir o alternador de ambientes.
- [ ] **Conexões › Novo número › QR Code** com o celular do número de atendimento. Este passo usa o número real: só com o
      OK do Djalma.
- [ ] Mandar uma mensagem de um celular de teste: cai na fila Geral, abrir chamado, responder pelo SAC e ver a resposta
      chegar no WhatsApp; enviar a 2ª via de um boleto de teste.
- [ ] Apagar o túnel antigo `connect-whatsapp`, se existir.

## Voltar atrás

- Talk: `cd ~/talk && git checkout <commit anterior> && bash deploy/instalar-pi.sh`. As migrations do Talk 1.9.0 são as
  mesmas da main (até a 032); não há migration nova para desfazer.
- ERP: com backup feito, `composer db:rollback -- --confirm-production` desfaz o último lote de migrations (se o 1.9.61
  subiu num lote só: o registro das versões e as sessões do Talk, `talk_staff_sessions`). Os cadastros feitos pelo Talk
  são pessoas normais do ERP e ficam.

## Riscos conhecidos

- O Pi nunca rodou esta versão: a primeira montagem em ARM pode revelar dependência que só existe em x86 (o ffmpeg e a
  Evolution já foram usados no Pi na 1.0.0).
- O domínio tem duas grafias na história do projeto (`talk.connect.com.br` e `talk.connectcondominios.com.br`). O guia e o
  instalador usam `talk.connectcondominios.com.br`; confirme antes de criar o túnel.
- Os dados das conversas ficam no Pi: pedido de titular (LGPD) também precisa ser atendido aqui.
