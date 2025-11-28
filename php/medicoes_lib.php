<?php
// medicoes_lib.php — usa exatamente:
// emop_medicoes(id, contrato_id, data_medicao, valor_rs, acumulado_rs, percentual, obs, created_at)

if (!function_exists('coh_norm_decimal')) {
  function coh_norm_decimal($v) {
    if ($v === null || $v === '') return null;
    $v = preg_replace('/\./', '', (string)$v);
    $v = str_replace(',', '.', $v);
    return is_numeric($v) ? (string)$v : null;
  }
}

function coh_ensure_medicoes_schema(mysqli $conn) {
  $sqlCreate = "CREATE TABLE IF NOT EXISTS `emop_medicoes` (
      `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `contrato_id` INT NOT NULL,
      `data_medicao` DATE DEFAULT NULL,
      `valor_rs` DECIMAL(15,2) DEFAULT NULL,
      `acumulado_rs` DECIMAL(15,2) DEFAULT NULL,
      `percentual` DECIMAL(15,4) DEFAULT NULL,
      `obs` TEXT NULL,
      `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY (`contrato_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
  $conn->query($sqlCreate);
  // garante AUTO_INCREMENT conforme seu padrão atual
  @$conn->query("ALTER TABLE `emop_medicoes` MODIFY `id` INT UNSIGNED NOT NULL AUTO_INCREMENT");
}

/** Aceita dd/mm/aaaa ou aaaa-mm-dd; retorna 'aaaa-mm-dd' ou null */
function coh_parse_date_nullable($s) {
  $s = trim((string)($s ?? ''));
  if ($s === '') return null;
  // ISO
  if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $s)) return $s;
  // BR
  if (preg_match('~^(\d{2})/(\d{2})/(\d{4})$~', $s, $m)) return "{$m[3]}-{$m[2]}-{$m[1]}";
  return null;
}

/**
 * Lê as medições do contrato ordenadas cronologicamente
 * e adiciona o campo derivado "liquidado_anterior" (acumulado da linha anterior).
 *
 * @return array<int, array{
 *   id:int, contrato_id:int, data_medicao:?string,
 *   valor_rs:?float, acumulado_rs:?float, percentual:?float,
 *   obs:?string, created_at:?string,
 *   liquidado_anterior:?float
 * }>
 */
function coh_fetch_medicoes_with_prev(mysqli $conn, int $contrato_id): array {
  coh_ensure_medicoes_schema($conn);
  $contrato_id = (int)$contrato_id;

  $sql = "SELECT id, contrato_id, data_medicao, valor_rs, acumulado_rs, percentual, obs, created_at
          FROM emop_medicoes
          WHERE contrato_id = {$contrato_id}
          ORDER BY data_medicao ASC, id ASC";

  $rows = [];
  if ($rs = $conn->query($sql)) {
    while ($r = $rs->fetch_assoc()) { $rows[] = $r; }
    $rs->free();
  }

  $prev_acum = null;
  foreach ($rows as $i => $r) {
    $rows[$i]['valor_rs']      = ($r['valor_rs']      !== null ? (float)$r['valor_rs']      : null);
    $rows[$i]['acumulado_rs']  = ($r['acumulado_rs']  !== null ? (float)$r['acumulado_rs']  : null);
    $rows[$i]['percentual']    = ($r['percentual']    !== null ? (float)$r['percentual']    : null);
    $rows[$i]['liquidado_anterior'] = $prev_acum !== null ? (float)$prev_acum : null;

    if ($r['acumulado_rs'] !== null) {
      $prev_acum = (float)$r['acumulado_rs'];
    }
  }
  return $rows;
}

/**
 * Insere um lote de medições; ignora silenciosamente itens SEM data (para não quebrar fluxo de rascunho).
 * Aceita chaves: data_medicao|data, valor_rs|valor, acumulado_rs|acumulado, percentual|perc, obs
 */
function coh_insert_medicoes_from_array(mysqli $conn, int $contrato_id, array $rows) {
  coh_ensure_medicoes_schema($conn);

  $sql = "INSERT INTO `emop_medicoes`
          (`contrato_id`, `data_medicao`, `valor_rs`, `acumulado_rs`, `percentual`, `obs`, `created_at`)
          VALUES (?,?,?,?,?,?, NOW())";
  $st = $conn->prepare($sql);
  if (!$st) {
    throw new Exception('Falha ao preparar medição: ' . ($conn->error ?: 'erro desconhecido'));
  }

  foreach ($rows as $r) {
    // Normaliza data (pula se vazia)
    $data = coh_parse_date_nullable($r['data_medicao'] ?? $r['data'] ?? null);
    if ($data === null) {
      // Ignora este item do lote (evita lançar erro por data vazia vinda do rascunho)
      continue;
    }

    $valor      = coh_norm_decimal($r['valor_rs']     ?? $r['valor']     ?? null);
    $acumulado  = coh_norm_decimal($r['acumulado_rs'] ?? $r['acumulado'] ?? null);
    $percentual = coh_norm_decimal($r['percentual']   ?? $r['perc']      ?? null);
    $obs        = isset($r['obs']) ? (string)$r['obs'] : (isset($r['observacao']) ? (string)$r['observacao'] : null);

    // bind: i s s s s s
    if (!$st->bind_param("isssss", $contrato_id, $data, $valor, $acumulado, $percentual, $obs)) {
      $err = $conn->error ?: $st->error;
      throw new Exception('Falha ao bind da medição: ' . $err);
    }
    if (!$st->execute()) {
      $err = $conn->error ?: $st->error;
      throw new Exception('Falha ao inserir medição: ' . $err);
    }
  }
  $st->close();
}

function coh_delete_medicao(mysqli $conn, int $contrato_id, int $medicao_id) {
  coh_ensure_medicoes_schema($conn);
  $sql = "DELETE FROM `emop_medicoes` WHERE `id`=? AND `contrato_id`=?";
  if ($st = $conn->prepare($sql)) {
    $st->bind_param("ii", $medicao_id, $contrato_id);
    if (!$st->execute()) throw new Exception('Falha ao excluir medição: '.$st->error);
    $st->close();
  } else {
    throw new Exception('Falha ao preparar exclusão de medição: ' . ($conn->error ?: 'erro desconhecido'));
  }
}
