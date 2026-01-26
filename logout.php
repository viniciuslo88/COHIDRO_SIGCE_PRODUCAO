<?php
// /logout.php (SIGCE)

if (session_status() === PHP_SESSION_NONE) session_start();

// limpa sessão local
$_SESSION = [];

// apaga cookie de sessão PHP local
if (ini_get('session.use_cookies')) {
  $params = session_get_cookie_params();
  setcookie(
    session_name(),
    '',
    time() - 42000,
    $params['path'] ?? '/',
    $params['domain'] ?? '',
    (bool)($params['secure'] ?? false),
    (bool)($params['httponly'] ?? true)
  );
}

// se você usa algum cookie próprio no SIGCE, apague aqui também (ajuste nomes se existirem)
if (isset($_COOKIE['user_session'])) {
  setcookie('user_session', '', time() - 3600, '/', '', true, true);
}

session_destroy();

// volta para a Central (mantém o cookie SSO)
header('Location: https://gerenciamentocohidro.com.br/');
exit;
