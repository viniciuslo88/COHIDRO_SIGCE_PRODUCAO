<?php
require_once __DIR__ . '/conn.php';       // $conn do SIGCE
require_once __DIR__ . '/sso_guard.php';  // valida cookie

if (session_status() === PHP_SESSION_NONE) session_start();
if (!empty($_SESSION['user_id']) || !empty($_SESSION['cpf'])) return;

$u = sso_require_login('sigce');
$cpf = preg_replace('/\D+/', '', (string)($u['cpf'] ?? ''));

$sql = "SELECT id, nome, diretoria, funcao, status, celular, cpf, email, access_level
        FROM usuarios_cohidro_sigce
        WHERE REPLACE(REPLACE(REPLACE(cpf,'.',''),'-',''),' ','') = ?
        LIMIT 1";
$stmt = $conn->prepare($sql);
$stmt->bind_param('s', $cpf);
$stmt->execute();
$res = $stmt->get_result();
$row = $res ? $res->fetch_assoc() : null;

if (!$row) {
  header('Location: https://gerenciamentocohidro.com.br/?err=usuario_sigce_nao_encontrado');
  exit;
}

$_SESSION['user_id']      = (int)$row['id'];
$_SESSION['cpf']          = preg_replace('/\D+/', '', (string)$row['cpf']);
$_SESSION['nome']         = (string)$row['nome'];
$_SESSION['email']        = (string)($row['email'] ?? '');
$_SESSION['diretoria']    = (string)($row['diretoria'] ?? '');
$_SESSION['access_level'] = (int)($row['access_level'] ?? 0);
$_SESSION['nivel']        = (int)($row['access_level'] ?? 0);
