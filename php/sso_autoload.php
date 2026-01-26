<?php
// Executa antes de qualquer página do SIGCE (via auto_prepend_file)
// Objetivo: criar sessão local pelo cookie SSO sem quebrar páginas de login locais.

$current = basename($_SERVER['PHP_SELF'] ?? '');

// Não injeta SSO nas páginas de login/cadastro/reset/logout locais
if (in_array($current, [
  'login.php',
  'login_senha.php',
  'primeiro_acesso.php',
  'solicitar_reset.php',
  'logout.php', // <<< ADICIONE ISTO
], true)) {
  return;
}

$bootstrap = __DIR__ . '/sso_bootstrap.php';
if (is_file($bootstrap)) {
  require_once $bootstrap;
}
