<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= htmlspecialchars($csrf) ?>">
<title>Mensagens rápidas · Connect Talk</title>
<link rel="stylesheet" href="/assets/app.css?v=<?= TALK_ASSET_V ?>">
<?php require __DIR__ . '/partials/icons.php'; ?>
</head>
<body data-lab="<?= $isLab ? '1' : '0' ?>">
<div class="shell">
<?php $active = 'quick'; require __DIR__ . '/partials/sidebar.php'; ?>
<div class="page">
<?php require __DIR__ . '/partials/topbar.php'; ?>
<!-- tela própria (pedido do Djalma em 07/12/2026: a janela obrigava a ir com o mouse até o Fechar) -->
<header class="page-head">
  <div><h1>Mensagens rápidas</h1><p>No campo de resposta, digite <b>/</b> e o atalho para inserir. Campos trocados na hora:
    <code>{primeiro_nome}</code> <code>{nome}</code> <code>{protocolo}</code> <code>{setor}</code> <code>{atendente}</code>.</p></div>
  <button type="button" class="primary" id="quick-new" hidden>+ Nova mensagem</button>
</header>
<main class="mgmt">
  <form id="quick-form" class="quick-form mgmt-card" hidden>
    <h2 id="quick-form-title">Nova mensagem rápida</h2>
    <input type="hidden" id="quick-id">
    <div class="quick-row"><label>Atalho<input id="quick-shortcut" required maxlength="40" placeholder="bomdia"></label>
      <label>Setor<select id="quick-sector"></select></label></div>
    <label>Mensagem<textarea id="quick-body" rows="4" required maxlength="2000" placeholder="Bom dia, {primeiro_nome}! Em que posso ajudar?"></textarea></label>
    <menu><button type="button" id="quick-cancel">Cancelar</button><button class="primary">Salvar</button></menu>
  </form>
  <ul id="quick-list" class="quick-list mgmt-list"><li class="empty">Carregando…</li></ul>
</main>
</div>
</div>
<script src="/assets/quick.js?v=<?= TALK_ASSET_V ?>" type="module"></script>
</body>
</html>
