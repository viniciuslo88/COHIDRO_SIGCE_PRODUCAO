<?php
// /php/sso_lib.php
require_once __DIR__ . '/sso_config.php';

function sso_b64url_encode(string $data): string {
  return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function sso_b64url_decode(string $data): string {
  $pad = strlen($data) % 4;
  if ($pad) $data .= str_repeat('=', 4 - $pad);
  $out = base64_decode(strtr($data, '-_', '+/'));
  return $out === false ? '' : $out;
}

function sso_jwt_sign(array $payload): string {
  $header = ['alg' => 'HS256', 'typ' => 'JWT'];
  $h = sso_b64url_encode(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  $p = sso_b64url_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  $sig = hash_hmac('sha256', "$h.$p", SSO_SECRET, true);
  $s = sso_b64url_encode($sig);
  return "$h.$p.$s";
}

function sso_jwt_verify(string $jwt): ?array {
  $parts = explode('.', $jwt);
  if (count($parts) !== 3) return null;
  [$h, $p, $s] = $parts;

  $sig  = sso_b64url_decode($s);
  $calc = hash_hmac('sha256', "$h.$p", SSO_SECRET, true);
  if (!hash_equals($calc, $sig)) return null;

  $payload = json_decode(sso_b64url_decode($p), true);
  if (!is_array($payload)) return null;

  $now = time();
  if (isset($payload['exp']) && $now > (int)$payload['exp']) return null;
  if (isset($payload['nbf']) && $now < (int)$payload['nbf']) return null;
  if (($payload['iss'] ?? '') !== SSO_ISSUER) return null;

  return $payload;
}

function sso_is_https(): bool {
  if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
  if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') return true;
  return false;
}

function sso_set_cookie(string $jwt): void {
  setcookie(SSO_COOKIE_NAME, $jwt, [
    'expires'  => time() + SSO_TTL_SECONDS,
    'path'     => '/',
    'domain'   => SSO_COOKIE_DOMAIN,
    'secure'   => sso_is_https(),
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
}

function sso_clear_cookie(): void {
  setcookie(SSO_COOKIE_NAME, '', [
    'expires'  => time() - 3600,
    'path'     => '/',
    'domain'   => SSO_COOKIE_DOMAIN,
    'secure'   => sso_is_https(),
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
}

/* ========= Helpers (protegidos para não conflitar com seus sistemas) ========= */

if (!function_exists('only_digits')) {
  function only_digits(string $s): string {
    $out = preg_replace('/\D+/', '', $s);
    return $out === null ? '' : $out;
  }
}

if (!function_exists('format_cpf')) {
  function format_cpf(string $cpfDigits): string {
    $d = only_digits($cpfDigits);
    if (strlen($d) !== 11) return $cpfDigits;
    return substr($d,0,3).'.'.substr($d,3,3).'.'.substr($d,6,3).'-'.substr($d,9,2);
  }
}

if (!function_exists('e')) {
  function e($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
  }
}
