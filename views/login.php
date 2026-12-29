<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Connect Talk — Entrar</title>
<link rel="stylesheet" href="/assets/app.css?v=<?= TALK_ASSET_V ?>">
<?php require __DIR__ . '/partials/icons.php'; ?>
</head>
<body class="login-page">
<form class="login-card" method="post" action="/login">
  <img src="/assets/logo.svg" alt="Connect Condomínios" class="login-logo">
  <h1 class="login-title"><img src="/assets/icons/talk.svg" alt="" class="login-mark" width="44" height="44">Connect Talk</h1>
  <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif ?>
  <?php if (!empty($erpLogin)): ?>
  <p class="hint">Use o mesmo e-mail (ou CPF) e senha do Connect ERP. Só entra quem tem a permissão de atendimento por WhatsApp.</p>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
  <div class="hp-field" aria-hidden="true"><label>Site<input name="site_url" tabindex="-1" autocomplete="off" value=""></label></div>
  <label>E-mail ou CPF<input name="email" autocomplete="username" required value="<?= htmlspecialchars((string) ($email ?? '')) ?>"<?= empty($askOtp) ? ' autofocus' : '' ?>></label>
  <label>Senha<input type="password" name="password" autocomplete="current-password" required></label>
  <?php if (!empty($askOtp)): ?>
  <label>Código do aplicativo autenticador<input name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus></label>
  <?php endif ?>
  <button type="submit" class="primary">Entrar</button>
  <p class="login-or">ou</p>
  <a class="button login-erp" href="<?= htmlspecialchars($erpLogin) ?>" rel="noreferrer">Entrar pelo Connect ERP</a>
  <?php else: ?>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
  <div class="hp-field" aria-hidden="true"><label>Site<input name="site_url" tabindex="-1" autocomplete="off" value=""></label></div>
  <label>E-mail<input type="email" name="email" required autofocus></label>
  <label>Senha<input type="password" name="password" required></label>
  <button type="submit">Entrar</button>
  <?php endif ?>
  <?php if ($isLab && empty($erpLogin)): ?>
  <p class="hint">Laboratório: supervisor@connect.lab, financeiro@connect.lab, administrativo@connect.lab,
    manutencao@connect.lab, gerente.manutencao@connect.lab · senha <b>connect123</b></p>
  <?php endif ?>
</form>
</body>
</html>
