<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= htmlspecialchars($csrf) ?>">
<title>Etiquetas · Connect Talk</title>
<link rel="stylesheet" href="/assets/app.css?v=<?= TALK_ASSET_V ?>">
<?php require __DIR__ . '/partials/icons.php'; ?>
</head>
<body data-lab="<?= $isLab ? '1' : '0' ?>">
<div class="shell">
<?php $active = 'tags'; require __DIR__ . '/partials/sidebar.php'; ?>
<div class="page">
<?php require __DIR__ . '/partials/topbar.php'; ?>
<!-- tela própria (pedido do Djalma em 07/12/2026), no lugar da janela -->
<header class="page-head">
  <div><h1>Etiquetas</h1><p>Marque os contatos para achar e organizar depois (ex.: Síndico, Inadimplente, Obra). A etiqueta fica no contato e aparece em todas as conversas dele.</p></div>
</header>
<main class="mgmt mgmt-cols">
  <form id="tag-form" class="quick-form mgmt-card">
    <h2 id="tag-form-title">Nova etiqueta</h2>
    <input type="hidden" id="tag-id">
    <label>Nome<input id="tag-name" required maxlength="40" placeholder="Síndico"></label>
    <div><span class="lbl">Cor</span><div id="tag-colors" class="tag-colors"></div></div>
    <menu><button type="button" id="tag-cancel" hidden>Cancelar</button><button class="primary" id="tag-save">Criar etiqueta</button></menu>
  </form>
  <ul id="tags-list" class="quick-list tags-list mgmt-list"><li class="empty">Carregando…</li></ul>
</main>
</div>
</div>
<script src="/assets/tags.js?v=<?= TALK_ASSET_V ?>" type="module"></script>
</body>
</html>
