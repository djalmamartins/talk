<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= htmlspecialchars($csrf) ?>">
<title>Grupos · Connect Talk</title>
<link rel="stylesheet" href="/assets/app.css?v=<?= TALK_ASSET_V ?>">
<link rel="stylesheet" href="/assets/chat-bg.css?v=<?= TALK_ASSET_V ?>">
<?php require __DIR__ . '/partials/icons.php'; ?>
</head>
<body data-lab="<?= $isLab ? '1' : '0' ?>">
<div class="shell">
<?php $active = 'groups'; require __DIR__ . '/partials/sidebar.php'; ?>
<div class="page">
<?php require __DIR__ . '/partials/topbar.php'; ?>
<header class="page-head">
  <div><h1>Grupos</h1><p>Conversas dos grupos do WhatsApp em que a Connect está. Aqui não abre atendimento, chamado nem entra na fila: é só acompanhar e responder quando marcarem a Connect.</p></div>
</header>
<main class="groups" id="groups">
  <section class="card gp-list">
    <header class="gp-filters">
      <input id="gp-q" type="search" placeholder="Buscar grupo" aria-label="Buscar grupo">
      <label class="gp-only"><input type="checkbox" id="gp-marks"> Só com marcação</label>
    </header>
    <ul id="gp-items" class="gp-items" aria-label="Grupos"><li class="meta">Carregando…</li></ul>
  </section>
  <section class="card gp-chat" id="gp-chat" aria-live="polite">
    <div class="gp-empty"><p class="meta">Escolha um grupo para ver a conversa.</p></div>
  </section>
</main>
</div>
</div>
<dialog id="poll-dialog">
  <form method="dialog" class="gp-poll">
    <h3>Nova enquete no grupo</h3>
    <p class="meta">A enquete aparece no WhatsApp do grupo e cada pessoa vota no celular.</p>
    <label>Pergunta<input id="poll-q" maxlength="255" required placeholder="Ex.: Qual o melhor dia para a limpeza da caixa d’água?"></label>
    <div id="poll-opts"></div>
    <button type="button" class="link" id="poll-add">+ Adicionar opção</button>
    <label class="gp-only"><input type="checkbox" id="poll-multi"> Permitir escolher mais de uma opção</label>
    <fieldset class="gp-erp" id="poll-erp" hidden>
      <label class="gp-only"><input type="checkbox" id="poll-erp-on"> Guardar os votos no ERP, ligados à assembleia</label>
      <div id="poll-erp-box" hidden>
        <p class="meta">Os votos ficam no ERP como prova (quem votou, telefone, unidade e hora). Não entram na apuração oficial da assembleia.</p>
        <p class="meta" id="poll-erp-msg" hidden></p>
        <label>Assembleia<select id="poll-assembly"></select></label>
        <label>Item da pauta (opcional)<select id="poll-item"><option value="">Sem item: a assembleia toda</option></select></label>
      </div>
    </fieldset>
    <p class="form-error" id="poll-error" role="alert" hidden></p>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Enviar enquete</button></menu>
  </form>
</dialog>
<dialog id="condo-dialog">
  <form method="dialog">
    <h3>Condomínio do grupo</h3>
    <p class="meta">Escolha o condomínio deste grupo no ERP. Assim a enquete pode ser ligada a uma assembleia dele.</p>
    <label>Condomínio<select id="condo-select"><option value="">Nenhum</option></select></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Salvar</button></menu>
  </form>
</dialog>
<dialog id="invite-dialog" class="inv-dialog" aria-labelledby="inv-title">
  <form method="dialog" class="gp-invite" id="inv-form">
    <h3 id="inv-title">Enviar convite para o grupo</h3>
    <p class="meta">A pessoa recebe no WhatsApp dela o link do grupo <b id="inv-group"></b> e entra só se quiser. É mais educado do que adicionar direto.</p>
    <p class="inv-block" id="inv-block" role="alert" hidden></p>
    <div id="inv-body">
      <section class="inv-sug" id="inv-sug" hidden aria-live="polite"></section>
      <label>Para quem<input id="inv-q" type="search" autocomplete="off" placeholder="Nome, condomínio ou telefone do contato" aria-controls="inv-results"></label>
      <ul class="inv-results" id="inv-results" role="listbox" aria-label="Contatos encontrados" hidden></ul>
      <p class="meta inv-chosen" id="inv-chosen" hidden></p>
      <label>Mensagem<textarea id="inv-text" rows="4" maxlength="1000"></textarea></label>
      <p class="meta">O link do grupo vai no fim da mensagem, sozinho. Sai pelo mesmo número da Connect que está no grupo.</p>
    </div>
    <p class="form-error" id="inv-error" role="alert" hidden></p>
    <details class="inv-history" id="inv-history" hidden><summary>Últimos convites deste grupo</summary><ul id="inv-list"></ul></details>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button type="button" class="primary" id="inv-send">Enviar convite</button></menu>
  </form>
</dialog>
<dialog id="info-dialog" class="gi-dialog" aria-label="Dados do grupo"><form method="dialog"></form></dialog>
<dialog id="media-dialog" class="pr-dialog" aria-label="Mídia, links e docs"><form method="dialog"></form></dialog>
<dialog id="poll-result" class="pr-dialog" aria-label="Resultado da enquete">
  <form method="dialog"></form>
</dialog>
<script src="/assets/groups.js?v=<?= TALK_ASSET_V ?>" type="module"></script>
</body>
</html>
