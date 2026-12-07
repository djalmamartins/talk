<?php $active ??= 'inbox'; $startTab ??= 'mine'; ?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= htmlspecialchars($csrf) ?>">
<title>Connect Talk</title>
<link rel="stylesheet" href="/assets/app.css?v=<?= TALK_ASSET_V ?>">
<?php require __DIR__ . '/partials/icons.php'; ?>
</head>
<body data-lab="<?= $isLab ? '1' : '0' ?>" data-tab="<?= htmlspecialchars($startTab) ?>">
<div class="shell">
<?php require __DIR__ . '/partials/sidebar.php'; ?>
<div class="page">
<?php require __DIR__ . '/partials/topbar.php'; ?>
<h1 class="sr-only"><?= $active === 'queue' ? 'Fila de atendimento' : 'Atendimentos' ?></h1>
<main class="layout layout-focus">
  <aside class="list">
    <div class="list-head"><h2><?= $active === 'queue' ? 'Fila' : 'Atendimentos' ?></h2><span class="wa-state" id="wa-state" hidden></span></div>
    <nav class="tabs seg" id="tabs" aria-label="Listas">
      <button data-tab="pending"<?= $startTab === 'pending' ? ' class="active"' : '' ?> title="Na fila, esperando alguém atender">Esperando <b id="tab-pending-n"></b></button>
      <button data-tab="mine"<?= $startTab === 'mine' ? ' class="active"' : '' ?>>Meus <b id="tab-mine-n"></b></button>
      <button data-tab="open" title="Conversas em atendimento com a equipe">Equipe</button>
      <button data-tab="closed" title="Atendimentos encerrados">Encerrados</button>
    </nav>
    <div class="filters">
      <div class="filter-row"><select id="sector-filter"><option value="">Todos os setores</option></select>
      <select id="tag-filter"><option value="">Todas as etiquetas</option></select></div>
      <p class="search-on" id="search-on" hidden></p>
    </div>
    <ul id="conversations" class="items"></ul>
  </aside>

  <section class="chat" id="chat">
    <div class="empty">Selecione uma conversa</div>
  </section>

  <aside class="side" id="side">
    <div id="contact-panel"></div>
  </aside>
</main>
</div>
</div>

<dialog id="transfer-dialog">
  <form method="dialog" id="transfer-form" class="xfer">
    <header><h3><svg viewBox="0 0 24 24"><path d="M4 8h13l-3-3M20 16H7l3 3"/></svg>Trocar atendente</h3>
      <p>Transfira este atendimento para outro setor ou atendente. O cliente será avisado da transferência.</p></header>
    <fieldset>
      <legend>Para onde deseja transferir?</legend>
      <div class="xfer-row"><label class="radio"><input type="radio" name="xfer-mode" value="sector" checked> Transferir para um setor</label>
        <select id="transfer-sector"></select></div>
      <div class="xfer-row"><label class="radio"><input type="radio" name="xfer-mode" value="user"> Transferir para um atendente</label>
        <select id="transfer-user" disabled><option value="">Selecione um atendente</option></select></div>
    </fieldset>
    <label class="xfer-note"><b>Relate o motivo da transferência</b>
      <span>Descreva o motivo e as informações importantes para o próximo atendente.</span>
      <textarea id="transfer-note" rows="4" maxlength="500" placeholder="Ex.: morador relata vazamento no teto da garagem, bloco A"></textarea>
      <small id="transfer-count">0/500</small></label>
    <label class="check"><input type="checkbox" id="transfer-history" checked> Manter histórico visível para o próximo atendente
      <span>O novo atendente poderá ver todo o histórico da conversa.</span></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Transferir atendimento</button></menu>
  </form>
</dialog>
<dialog id="quick-dialog">
  <div class="quick">
    <header><h3>Mensagens rápidas</h3>
      <p>No campo de resposta, digite <b>/</b> e o atalho para inserir. Campos trocados na hora:
        <code>{primeiro_nome}</code> <code>{nome}</code> <code>{protocolo}</code> <code>{setor}</code> <code>{atendente}</code>.</p></header>
    <ul id="quick-list" class="quick-list"></ul>
    <form id="quick-form" class="quick-form" hidden>
      <input type="hidden" id="quick-id">
      <div class="quick-row"><label>Atalho<input id="quick-shortcut" required maxlength="40" placeholder="bomdia"></label>
        <label>Setor<select id="quick-sector"></select></label></div>
      <label>Mensagem<textarea id="quick-body" rows="4" required maxlength="2000" placeholder="Bom dia, {primeiro_nome}! Em que posso ajudar?"></textarea></label>
      <menu><button type="button" id="quick-cancel">Cancelar</button><button class="primary">Salvar</button></menu>
    </form>
    <menu id="quick-actions"><button type="button" id="quick-new" class="primary">Nova mensagem</button><button type="button" id="quick-close">Fechar</button></menu>
  </div>
</dialog>
<dialog id="tags-dialog">
  <div class="quick">
    <header><h3>Etiquetas</h3><p>Marque os contatos para achar e organizar depois (ex.: Síndico, Inadimplente, Obra). A etiqueta fica no contato e aparece em todas as conversas dele.</p></header>
    <ul id="tags-list" class="quick-list tags-list"></ul>
    <form id="tag-form" class="quick-form">
      <input type="hidden" id="tag-id">
      <div class="quick-row"><label>Nome<input id="tag-name" required maxlength="40" placeholder="Síndico"></label>
        <div><span class="lbl">Cor</span><div id="tag-colors" class="tag-colors"></div></div></div>
      <menu><button type="button" id="tags-close">Fechar</button><button class="primary" id="tag-save">Criar etiqueta</button></menu>
    </form>
  </div>
</dialog>
<dialog id="ticket-dialog">
  <form method="dialog" id="ticket-form">
    <h3>Abrir chamado no SAC</h3>
    <p class="meta">O chamado nasce no SAC do Connect ERP com número próprio (SAC…), ligado a esta conversa (<b id="ticket-proto"></b>), e leva o nome, o telefone, o condomínio e a conversa até agora. Ele continua aberto lá mesmo depois que você encerrar a conversa aqui.</p>
    <label>Para qual setor<select id="ticket-sector" required></select></label>
    <label>Título<input id="ticket-subject" maxlength="200" required></label>
    <label>Descrição do que está acontecendo<textarea id="ticket-desc" rows="5" minlength="10" maxlength="5000" required></textarea></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Abrir chamado</button></menu>
  </form>
</dialog>
<dialog id="reg-dialog">
  <form method="dialog" id="reg-form">
    <h3>Cadastrar no Connect ERP</h3>
    <p class="meta">Para quem se identificou e ainda não está no ERP. O cadastro é feito no ERP em seu nome, com as mesmas regras da tela Proprietários e inquilinos, e o telefone <b id="reg-phone"></b> entra como WhatsApp.</p>
    <label>Condomínio<select id="reg-condo" required></select></label>
    <label>Unidade<select id="reg-unit" required><option value="">Escolha o condomínio</option></select></label>
    <label>Vínculo<select id="reg-rel" required><option value="owner">Proprietário</option><option value="tenant">Inquilino</option><option value="resident">Morador</option></select></label>
    <label>Nome completo<input id="reg-name" maxlength="160" minlength="3" required></label>
    <label>CPF ou CNPJ (opcional)<input id="reg-doc" maxlength="20" inputmode="numeric"></label>
    <label>E-mail (opcional)<input id="reg-email" type="email" maxlength="160"></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Cadastrar no ERP</button></menu>
  </form>
</dialog>
<dialog id="charges-dialog">
  <form method="dialog">
    <h3>Enviar 2ª via do boleto</h3>
    <p class="meta">Boletos em aberto deste morador no Connect ERP (só do proprietário ou responsável financeiro, com o telefone do cadastro). O escolhido vai para o cliente com a linha digitável, o Pix e o PDF do boleto.</p>
    <p class="meta" id="charges-pick" hidden><b>Há mais de um boleto em aberto:</b> escolha qual enviar.</p>
    <ul id="charges-list" class="charges-list"></ul>
    <label class="check"><input type="checkbox" id="charges-pdf" checked> Mandar também o PDF do boleto (quando o banco fornece)</label>
    <menu><button value="cancel">Fechar</button></menu>
  </form>
</dialog>
<dialog id="close-dialog">
  <form method="dialog">
    <h3>Encerrar atendimento</h3>
    <label>Resolução (fica no chamado)<textarea id="close-resolution" rows="3"></textarea></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Encerrar</button></menu>
  </form>
</dialog>
<script src="/assets/app.js?v=<?= TALK_ASSET_V ?>" type="module"></script>
</body>
</html>
