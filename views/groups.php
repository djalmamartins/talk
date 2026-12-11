<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= htmlspecialchars($csrf) ?>">
<title>Grupos · Connect Talk</title>
<link rel="stylesheet" href="/assets/app.css?v=<?= TALK_ASSET_V ?>">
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
    <p class="form-error" id="poll-error" role="alert" hidden></p>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Enviar enquete</button></menu>
  </form>
</dialog>
<script src="/assets/groups.js?v=<?= TALK_ASSET_V ?>" type="module"></script>
</body>
</html>
