<?php
// /php/sso_guard.php
require_once __DIR__ . '/sso_lib.php';

function sso_current_user(): ?array {
  $token = (string)($_COOKIE[SSO_COOKIE_NAME] ?? '');
  if ($token === '') return null;
  return sso_jwt_verify($token);
}

function sso_require_login(?string $requiredSystem = null): array {
  $u = sso_current_user();
  if (!$u) {
    $scheme = sso_is_https() ? 'https://' : 'http://';
    $next = $scheme . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/');
    header('Location: https://gerenciamentocohidro.com.br/login.php?next=' . urlencode($next));
    exit;
  }

  if ($requiredSystem) {
    $systems = $u['systems'] ?? [];
    if (!is_array($systems) || !in_array($requiredSystem, $systems, true)) {
      header('Location: https://gerenciamentocohidro.com.br/?err=sem_acesso');
      exit;
    }
  }

  return $u;
}
