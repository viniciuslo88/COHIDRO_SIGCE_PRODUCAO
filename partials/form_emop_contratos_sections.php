<?php
// partials/form_emop_contratos_sections.php

// ==========================================================
// AJAX (editar/excluir itens das listas suspensas) — SOMENTE role 5
// Chame via POST para este próprio arquivo:
//   coh_dd_ajax=1
//   action=rename|delete
//   field=Diretoria|Status|Estado|Municipio|Bairro|Regiao|Gestor_Obra|Setor_EMOP|Empresa
//   old=...
//   new=... (apenas rename)
//   csrf=... (se existir em sessão)
// ==========================================================
if (session_status() === PHP_SESSION_NONE) { session_start(); }

if (!empty($_POST['coh_dd_ajax'])) {
  header('Content-Type: application/json; charset=UTF-8');
  header('X-Content-Type-Options: nosniff');

  try {
    // tenta garantir autenticação se este arquivo for acessado diretamente
    $authFile = __DIR__ . '/../php/require_auth.php';
    if (is_file($authFile)) { require_once $authFile; }

    if ((int)($_SESSION['role'] ?? 0) !== 5) {
      http_response_code(403);
      echo json_encode(['ok'=>false,'error'=>'Sem permissão (apenas nível 5).']);
      exit;
    }

    // CSRF opcional (não quebra se você não usa token ainda)
    if (!empty($_SESSION['csrf_token'])) {
      $csrf = (string)($_POST['csrf'] ?? '');
      if (!hash_equals((string)$_SESSION['csrf_token'], $csrf)) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>'CSRF inválido.']);
        exit;
      }
    }

    // precisa do $conn (mysqli)
    $connFile = __DIR__ . '/../php/conn.php';
    if (!isset($conn) || !($conn instanceof mysqli)) {
      if (is_file($connFile)) { require_once $connFile; }
    }
    if (!isset($conn) || !($conn instanceof mysqli)) {
      http_response_code(500);
      echo json_encode(['ok'=>false,'error'=>'Conexão com banco indisponível.']);
      exit;
    }

    $action = strtoupper(trim((string)($_POST['action'] ?? '')));
    $field  = trim((string)($_POST['field'] ?? ''));
    $old    = trim((string)($_POST['old'] ?? ''));
    $new    = trim((string)($_POST['new'] ?? ''));

    $allowed = ['Diretoria','Status','Estado','Municipio','Bairro','Regiao','Gestor_Obra','Setor_EMOP','Empresa'];
    if (!in_array($field, $allowed, true)) {
      http_response_code(400);
      echo json_encode(['ok'=>false,'error'=>'Campo inválido.']);
      exit;
    }

    if ($old === '' || mb_strlen($old,'UTF-8') > 255) {
      http_response_code(400);
      echo json_encode(['ok'=>false,'error'=>'Valor antigo inválido.']);
      exit;
    }
    if ($action === 'RENAME') {
      if ($new === '' || mb_strlen($new,'UTF-8') > 255) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>'Novo valor inválido.']);
        exit;
      }
      if ($new === $old) {
        echo json_encode(['ok'=>true,'affected'=>0,'message'=>'Sem alterações.']);
        exit;
      }

      // atualiza em massa (tabela base das listas)
      $sql = "UPDATE `emop_contratos` SET `$field`=? WHERE `$field`=?";
      $st = $conn->prepare($sql);
      if (!$st) throw new Exception('Falha prepare rename.');
      $st->bind_param('ss', $new, $old);
      $st->execute();
      $aff = (int)$st->affected_rows;
      $st->close();

      echo json_encode(['ok'=>true,'affected'=>$aff,'old'=>$old,'new'=>$new,'field'=>$field]);
      exit;
    }

    if ($action === 'DELETE') {
      // “exclusão segura”: apenas limpa (NULL) onde igual ao valor
      $sql = "UPDATE `emop_contratos` SET `$field`=NULL WHERE `$field`=?";
      $st = $conn->prepare($sql);
      if (!$st) throw new Exception('Falha prepare delete.');
      $st->bind_param('s', $old);
      $st->execute();
      $aff = (int)$st->affected_rows;
      $st->close();

      echo json_encode(['ok'=>true,'affected'=>$aff,'old'=>$old,'field'=>$field]);
      exit;
    }

    http_response_code(400);
    echo json_encode(['ok'=>false,'error'=>'Ação inválida.']);
    exit;

  } catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>'Erro interno.', 'detail'=>$e->getMessage()]);
    exit;
  }
}

// ==========================================================
// (Fluxo normal do partial)
// ==========================================================
$id     = $id     ?? null;
$row    = (isset($row) && is_array($row)) ? $row : [];
$is_new = isset($is_new) ? (bool)$is_new : (empty($id));

if (!function_exists('e')) {
  function e($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
}

// token CSRF opcional (só se você quiser usar no AJAX)
if (empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$__csrf_token = (string)$_SESSION['csrf_token'];

// só nível 5 vê botões editar/excluir
$__can_dd_manage = ((int)($_SESSION['role'] ?? 0) === 5);

/* ================== HELPERS DE NORMALIZAÇÃO/INBOX ================== */

if (!function_exists('coh_norm')) {
  function coh_norm(string $s): string {
    $s = trim($s);
    if ($s === '') return '';
    $s = preg_replace('/[^\p{L}\p{N}]+/u', '_', $s);
    if (function_exists('iconv')) {
      $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
      if ($t !== false) $s = $t;
    }
    $s = strtolower($s);
    $s = preg_replace('/_+/', '_', $s);
    return trim($s, '_');
  }
}

$__FORM_CANON = [
  'Processo_SEI','Secretaria','Diretoria','No_do_Contrato','Valor_Do_Contrato',
  'Assinatura_Do_Contrato_Data','Status','Tipo','Fonte_De_Recursos',
  'Procedimento_Licitatorio','Processo_SEI_Licitacao',
  'Estado','Municipio','Bairro','Regiao','Gestor_Obra','Objeto_Da_Obra',
  'Setor_EMOP','Responsavel_Fiscal','Fiscal_2','Empresa',
  'Data_Inicio','Prazo_Obra_Ou_Projeto','Data_Fim_Prevista',
  'Medicao_Anterior_Acumulada_RS','Valor_Liquidado_Na_Medicao_RS',
  'Valor_Liquidado_Acumulado','Percentual_Executado',
];

$__NORM_MAP = (function () use ($__FORM_CANON) {
  $m = [];
  foreach ($__FORM_CANON as $name) $m[coh_norm($name)] = $name;

  $aliases = [
    'processo_sei_licitacao'         => 'Processo_SEI_Licitacao',
    'processo_sei_da_licitacao'      => 'Processo_SEI_Licitacao',
    'procedimento_licitatorio'       => 'Procedimento_Licitatorio',
    'objeto_da_obra'                 => 'Objeto_Da_Obra',
    'percentual_executado'           => 'Percentual_Executado',
    'valor_do_contrato'              => 'Valor_Do_Contrato',
    'valor_liquidado_na_medicao_rs'  => 'Valor_Liquidado_Na_Medicao_RS',
    'medicao_anterior_acumulada_rs'  => 'Medicao_Anterior_Acumulada_RS',
    'no_do_contrato'                 => 'No_do_Contrato',
    'numero_do_contrato'             => 'No_do_Contrato',
    'data_fim_prevista'              => 'Data_Fim_Prevista',
    'prazo_da_obra_ou_projeto'       => 'Prazo_Obra_Ou_Projeto',
    'prazo_obra_ou_projeto'          => 'Prazo_Obra_Ou_Projeto',
    'setor_emop'                     => 'Setor_EMOP',
    'fiscal_responsavel'             => 'Responsavel_Fiscal',
  ];
  foreach ($aliases as $norm => $canon) $m[$norm] = $canon;
  return $m;
})();

if (!function_exists('coh_resolve_canon')) {
  function coh_resolve_canon(string $keyOrLabel) {
    global $__NORM_MAP;
    $n = coh_norm($keyOrLabel);
    if ($n === '') return null;
    if (isset($__NORM_MAP[$n])) return $__NORM_MAP[$n];
    $strip = preg_replace('/_(data|valor|rs|porcento|percentual)$/', '', $n);
    return ($strip && isset($__NORM_MAP[$strip])) ? $__NORM_MAP[$strip] : null;
  }
}

if (!function_exists('coh_col_exists')) {
  function coh_col_exists(mysqli $c, string $t, string $col): bool {
    $t   = $c->real_escape_string($t);
    $col = $c->real_escape_string($col);
    if (!$rs = $c->query("SHOW COLUMNS FROM `{$t}` LIKE '{$col}'")) return false;
    $ok = $rs->num_rows > 0;
    $rs->free();
    return $ok;
  }
}

if (!function_exists('coh_where_mesmo_fiscal')) {
  function coh_where_mesmo_fiscal(mysqli $conn): string {
    $parts     = [];
    $user_id   = (int)($_SESSION['user_id'] ?? 0);
    $user_cpf  = trim((string)($_SESSION['cpf'] ?? ''));
    $user_name = trim((string)($_SESSION['nome'] ?? $_SESSION['name'] ?? ''));

    if (coh_col_exists($conn,'coordenador_inbox','fiscal_id') && $user_id > 0)        $parts[] = "a.fiscal_id={$user_id}";
    if (coh_col_exists($conn,'coordenador_inbox','requested_by_id') && $user_id > 0) $parts[] = "a.requested_by_id={$user_id}";
    if ($user_cpf !== '' && coh_col_exists($conn,'coordenador_inbox','requested_by_cpf')) {
      $parts[] = "a.requested_by_cpf='" . $conn->real_escape_string($user_cpf) . "'";
    }
    if ($user_name !== '' && coh_col_exists($conn,'coordenador_inbox','requested_by')) {
      $nm = $conn->real_escape_string($user_name);
      $parts[] = "a.requested_by='{$nm}'";
      $parts[] = "a.requested_by LIKE '%{$nm}%'";
    }
    return $parts ? '(' . implode(' OR ', $parts) . ')' : '1=1';
  }
}

if (!function_exists('coh_inbox_last_payload_for_contract')) {
  function coh_inbox_last_payload_for_contract(mysqli $conn, int $contrato_id): array {
    if ($contrato_id <= 0) return ['payload'=>[],'aditivos'=>[],'reajustes'=>[],'medicoes'=>[]];

    $whereFiscal = coh_where_mesmo_fiscal($conn);

    $dismiss = [];
    if (coh_col_exists($conn,'coordenador_inbox','dismissed_by_cpf')) {
      $cpf = $conn->real_escape_string((string)($_SESSION['cpf'] ?? ''));
      if ($cpf !== '') $dismiss[] = "COALESCE(a.dismissed_by_cpf,'') <> '{$cpf}'";
    }
    if (coh_col_exists($conn,'coordenador_inbox','dismissed_by_id')) {
      $uid = (int)($_SESSION['user_id'] ?? 0);
      if ($uid > 0) $dismiss[] = "(a.dismissed_by_id IS NULL OR a.dismissed_by_id <> {$uid})";
    }
    if (coh_col_exists($conn,'coordenador_inbox','dismissed_by')) {
      $cpf = $conn->real_escape_string((string)($_SESSION['cpf'] ?? ''));
      if ($cpf !== '') $dismiss[] = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.dismissed_by, '$.cpf')),'') <> '{$cpf}'";
    }
    $dismissSql = $dismiss ? (' AND ' . implode(' AND ', $dismiss)) : '';

    $sql = "
      SELECT a.payload_json
      FROM coordenador_inbox a
      WHERE a.contrato_id = {$contrato_id}
        AND UPPER(a.status) IN ('REJEITADO','REVISAO_SOLICITADA')
        AND {$whereFiscal}
        {$dismissSql}
      ORDER BY a.processed_at DESC, a.id DESC
      LIMIT 1
    ";

    $pl = [];
    if ($rs = $conn->query($sql)) {
      $r = $rs->fetch_assoc();
      $rs->free();
      if ($r && !empty($r['payload_json'])) {
        $tmp = json_decode($r['payload_json'], true);
        if (is_array($tmp)) $pl = $tmp;
      }
    }

    $medicoes = $aditivos = $reajustes = [];

    if (!empty($pl['novas_medicoes']) && is_array($pl['novas_medicoes'])) {
      foreach ($pl['novas_medicoes'] as $m) {
        if (!is_array($m)) continue;
        $medicoes[] = [
          'data'       => $m['data'] ?? ($m['data_medicao'] ?? ''),
          'valor_rs'   => $m['valor_rs'] ?? ($m['valor'] ?? ''),
          'acumulado'  => $m['acumulado_rs'] ?? '',
          'percentual' => $m['percentual'] ?? '',
          'obs'        => $m['obs'] ?? ($m['observacao'] ?? ''),
        ];
      }
    }

    if (!empty($pl['novos_aditivos']) && is_array($pl['novos_aditivos'])) {
      foreach ($pl['novos_aditivos'] as $a) {
        if (!is_array($a)) continue;
        $aditivos[] = [
          'numero'           => $a['numero_aditivo'] ?? '',
          'data'             => $a['data'] ?? '',
          'tipo'             => $a['tipo'] ?? '',
          'valor_total'      => $a['valor_aditivo_total'] ?? '',
          'valor_total_apos' => $a['valor_total_apos_aditivo'] ?? '',
          'obs'              => $a['observacao'] ?? '',
        ];
      }
    }

    if (!empty($pl['novos_reajustes']) && is_array($pl['novos_reajustes'])) {
      foreach ($pl['novos_reajustes'] as $rj) {
        if (!is_array($rj)) continue;
        $reajustes[] = [
          'indice'     => $rj['indice'] ?? '',
          'percentual' => $rj['percentual'] ?? '',
          'data_base'  => $rj['data_base'] ?? '',
          'valor_apos' => $rj['valor_total_apos_reajuste'] ?? '',
          'obs'        => $rj['observacao'] ?? '',
        ];
      }
    }

    return ['payload'=>$pl,'medicoes'=>$medicoes,'aditivos'=>$aditivos,'reajustes'=>$reajustes];
  }
}

if (!function_exists('coh_revision_fields_for_contract')) {
  function coh_revision_fields_for_contract(mysqli $conn = null, int $contrato_id = 0): array {
    if (!$conn || $contrato_id <= 0) return [];
    $last = coh_inbox_last_payload_for_contract($conn, $contrato_id);
    $p    = $last['payload'] ?? [];
    $set  = [];

    if (isset($p['campos']) && is_array($p['campos'])) {
      if (array_values($p['campos']) !== $p['campos']) {
        foreach ($p['campos'] as $k => $_) {
          $canon = coh_resolve_canon((string)$k);
          if ($canon) $set[$canon] = true;
        }
      } else {
        foreach ($p['campos'] as $item) {
          if (!is_array($item)) continue;
          $canon = null;
          if (isset($item['campo'])) $canon = coh_resolve_canon((string)$item['campo']);
          if (!$canon && isset($item['label'])) $canon = coh_resolve_canon((string)$item['label']);
          if ($canon) $set[$canon] = true;
        }
      }
    }

    foreach (['changes','alteracoes','differences'] as $k) {
      if (empty($p[$k]) || !is_array($p[$k])) continue;
      foreach ($p[$k] as $it) {
        if (!is_array($it)) continue;
        $canon = null;
        if (isset($it['campo'])) $canon = coh_resolve_canon((string)$it['campo']);
        if (!$canon && isset($it['label'])) $canon = coh_resolve_canon((string)$it['label']);
        if ($canon) $set[$canon] = true;
      }
    }

    return $set;
  }
}

$__revSet = [];
$__cid    = (int)($id ?? ($row['id'] ?? 0));
if (isset($conn) && $conn instanceof mysqli) $__revSet = coh_revision_fields_for_contract($conn, $__cid);

if (!function_exists('coh_has_rev')) {
  function coh_has_rev(string $name) { global $__revSet; return isset($__revSet[$name]); }
}
if (!function_exists('coh_badge_rev')) {
  function coh_badge_rev(string $name) { return coh_has_rev($name) ? ' <span class="badge text-bg-warning">revisar</span>' : ''; }
}

/* ================== FISCAIS: OPTIONS COM SELECTED (Passo 2C) ================== */
if (!function_exists('coh_fiscais_options')) {
  function coh_fiscais_options(array $fiscaisList, string $selectedName = ''): string {
    $selectedName = trim((string)$selectedName);

    $toLower = function($s){
      $s = (string)$s;
      return function_exists('mb_strtolower') ? mb_strtolower($s,'UTF-8') : strtolower($s);
    };

    $selLower = $toLower($selectedName);

    $html = '';
    foreach ($fiscaisList as $it) {
      $fid = (int)($it['id'] ?? 0);
      $fn  = trim((string)($it['nome'] ?? ''));
      if ($fid <= 0 || $fn === '') continue;

      $fnLower = $toLower($fn);

      $selAttr = ($selectedName !== '' && $fnLower === $selLower) ? ' selected' : '';
      $html .= '<option value="'.e($fn).'" data-id="'.$fid.'"'.$selAttr.'>'.e($fn).'</option>';
    }
    return $html;
  }
}

/* ================== DROPDOWNS DINÂMICOS (DISTINCT + NOVO) ================== */
if (!function_exists('coh_distinct_values')) {
  function coh_distinct_values(mysqli $conn, string $col, string $table = 'emop_contratos'): array {
    static $allowedCols = ['Diretoria','Status','Estado','Municipio','Bairro','Regiao','Gestor_Obra','Setor_EMOP','Empresa'];
    if (!in_array($col, $allowedCols, true)) return [];

    $table = 'emop_contratos'; // ajuste aqui se sua tabela tiver outro nome
    $colEsc = str_replace('`','', $col);

    $sql = "
      SELECT DISTINCT TRIM(`$colEsc`) AS v
      FROM `$table`
      WHERE `$colEsc` IS NOT NULL AND TRIM(`$colEsc`) <> ''
      ORDER BY v ASC
    ";

    $out = [];
    if ($rs = $conn->query($sql)) {
      while ($r = $rs->fetch_assoc()) {
        $v = trim((string)($r['v'] ?? ''));
        if ($v !== '') $out[] = $v;
      }
      $rs->free();
    }
    return $out;
  }
}

if (!function_exists('coh_merge_unique')) {
  function coh_merge_unique(array $base, array $more): array {
    $all = array_merge($base, $more);
    $all = array_values(array_filter(array_map('trim', $all), fn($x)=>$x!==''));
    $all = array_values(array_unique($all));
    sort($all, SORT_NATURAL | SORT_FLAG_CASE);
    return $all;
  }
}

if (!function_exists('coh_options_simple')) {
  function coh_options_simple(array $vals, string $selected = ''): string {
    $selected = trim((string)$selected);

    $toLower = function($s){
      $s = (string)$s;
      return function_exists('mb_strtolower') ? mb_strtolower($s,'UTF-8') : strtolower($s);
    };
    $selLower = $toLower($selected);

    $html = '';
    foreach ($vals as $v) {
      $v = trim((string)$v);
      if ($v === '') continue;
      $sel = ($selected !== '' && $toLower($v) === $selLower) ? ' selected' : '';
      $html .= '<option value="'.e($v).'"'.$sel.'>'.e($v).'</option>';
    }
    return $html;
  }
}

$dd_diretoria = ['DIRAF','DIRAF - DEPAD','DIRAF - RH','DIRM','DIROB','DIRPP','PRES','PRES - COMPLI','PRES - COPA','PRES - PAC','PRES - TI'];
$dd_status    = ['EM VIGOR','SUSPENSO','ENCERRADO','RESCINDIDO','EM LICITAÇÃO','EM ESTUDOS'];

$dd_estado = $dd_municipio = $dd_bairro = $dd_regiao = $dd_gestor_obra = $dd_setor_emop = $dd_empresa = [];

if (isset($conn) && $conn instanceof mysqli) {
  $dd_diretoria   = coh_merge_unique($dd_diretoria, coh_distinct_values($conn,'Diretoria'));
  $dd_status      = coh_merge_unique($dd_status,    coh_distinct_values($conn,'Status'));
  $dd_estado      = coh_distinct_values($conn,'Estado');
  $dd_municipio   = coh_distinct_values($conn,'Municipio');
  $dd_bairro      = coh_distinct_values($conn,'Bairro');
  $dd_regiao      = coh_distinct_values($conn,'Regiao');
  $dd_gestor_obra = coh_distinct_values($conn,'Gestor_Obra');
  $dd_setor_emop  = coh_distinct_values($conn,'Setor_EMOP');
  $dd_empresa     = coh_distinct_values($conn,'Empresa');
}

/* ================== Datas em ISO (para Flatpickr/POST) ================== */
$assinaturaIso = '';
if (!empty($row['Assinatura_Do_Contrato_Data'])) {
  $assinaturaIso = substr((string)$row['Assinatura_Do_Contrato_Data'], 0, 10);
}
$dataInicioIso = '';
if (!empty($row['Data_Inicio'])) {
  $dataInicioIso = substr((string)$row['Data_Inicio'], 0, 10);
}
$dataFimPrevIso = '';
if (!empty($row['Data_Fim_Prevista'])) {
  $dataFimPrevIso = substr((string)$row['Data_Fim_Prevista'], 0, 10);
}
?>

<div style="display:none">
  <input type="hidden" name="novas_medicoes_json"  id="novas_medicoes_json" value="[]">
  <input type="hidden" name="novos_aditivos_json"  id="novos_aditivos_json" value="[]">
  <input type="hidden" name="novos_reajustes_json" id="novos_reajustes_json" value="[]">
</div>

<div class="card mb-4 sec--ficha" id="sec-ficha">
  <div class="sec-title"><span class="dot"></span><?= $is_new ? 'Cadastro de Contrato (novo)' : 'Dados Gerais' ?></div>
  <div class="card-body">
    <div class="row g-4">
      <div class="col-md-3">
        <label class="form-label coh-label">ID</label>
        <input class="form-control" value="<?= e($is_new ? 'novo' : $id) ?>" readonly>
      </div>

      <div class="col-md-3 <?= coh_has_rev('Processo_SEI')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Processo (SEI)<?= coh_badge_rev('Processo_SEI') ?></label>
        <input class="form-control" name="Processo_SEI" value="<?= e($row['Processo_SEI'] ?? '') ?>">
      </div>

      <div class="col-md-6 <?= coh_has_rev('Secretaria')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Órgão Demandante<?= coh_badge_rev('Secretaria') ?></label>
        <input class="form-control" name="Secretaria" value="<?= e($row['Secretaria'] ?? '') ?>">
      </div>

      <!-- DIRETORIA (SELECT + NOVO + EDIT/DEL role 5) -->
      <div class="col-md-3 <?= coh_has_rev('Diretoria')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Diretoria<?= coh_badge_rev('Diretoria') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Diretoria" data-dd="Diretoria">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_diretoria, (string)($row['Diretoria'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Diretoria">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Diretoria">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Diretoria">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Diretoria" placeholder="Digite a nova Diretoria…">
      </div>

      <div class="col-md-3 <?= coh_has_rev('No_do_Contrato')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Nº do Contrato<?= coh_badge_rev('No_do_Contrato') ?></label>
        <input class="form-control" name="No_do_Contrato" value="<?= e($row['No_do_Contrato'] ?? '') ?>">
      </div>

      <div class="col-md-3 <?= coh_has_rev('Valor_Do_Contrato')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Valor do Contrato (R$)<?= coh_badge_rev('Valor_Do_Contrato') ?></label>
        <input type="text" inputmode="decimal" class="form-control" name="Valor_Do_Contrato" value="<?= br_money($row['Valor_Do_Contrato'] ?? '') ?>">
      </div>

      <div class="col-md-3 <?= coh_has_rev('Assinatura_Do_Contrato_Data')?'coh-rev':'' ?>">
        <label class="form-label coh-label">
          Data Assinatura do Contrato<?= coh_badge_rev('Assinatura_Do_Contrato_Data') ?>
        </label>

        <input
          type="text"
          class="form-control date-br"
          name="Assinatura_Do_Contrato_Data"
          placeholder="dd/mm/aaaa"
          inputmode="numeric"
          autocomplete="off"
          value="<?= e($assinaturaIso) ?>"
        >
      </div>

      <!-- STATUS (SELECT + NOVO + EDIT/DEL role 5) -->
      <div class="col-md-3 <?= coh_has_rev('Status')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Status<?= coh_badge_rev('Status') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Status" data-dd="Status">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_status, (string)($row['Status'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Status">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Status">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Status">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Status" placeholder="Digite o novo Status…">
      </div>

      <div class="col-md-3 <?= coh_has_rev('Tipo')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Tipo<?= coh_badge_rev('Tipo') ?></label>
        <input class="form-control" name="Tipo" value="<?= e($row['Tipo'] ?? '') ?>">
      </div>

      <div class="col-md-6 <?= coh_has_rev('Fonte_De_Recursos')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Fonte de Recursos<?= coh_badge_rev('Fonte_De_Recursos') ?></label>
        <input class="form-control" name="Fonte_De_Recursos" value="<?= e($row['Fonte_De_Recursos'] ?? '') ?>">
      </div>
    </div>
  </div>
</div>

<div class="card mb-4 sec--licit" id="sec-licit">
  <div class="sec-title"><span class="dot"></span> Procedimento Licitatório</div>
  <div class="card-body">
    <div class="row g-4">
      <div class="col-md-12 <?= coh_has_rev('Procedimento_Licitatorio')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Procedimento Licitatório<?= coh_badge_rev('Procedimento_Licitatorio') ?></label>
        <input class="form-control" name="Procedimento_Licitatorio" value="<?= e($row['Procedimento_Licitatorio'] ?? '') ?>">
      </div>
    </div>
  </div>
</div>

<div class="card mb-4 sec--dados" id="sec-dados">
  <div class="sec-title"><span class="dot"></span> Dados da Obra</div>
  <div class="card-body">
    <div class="row g-4">
      <!-- ESTADO -->
      <div class="col-md-3 <?= coh_has_rev('Estado')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Estado<?= coh_badge_rev('Estado') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Estado" data-dd="Estado">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_estado, (string)($row['Estado'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Estado">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Estado">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Estado">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Estado" placeholder="Digite o novo Estado…">
      </div>

      <!-- MUNICIPIO -->
      <div class="col-md-3 <?= coh_has_rev('Municipio')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Município<?= coh_badge_rev('Municipio') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Municipio" data-dd="Municipio">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_municipio, (string)($row['Municipio'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Municipio">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Municipio">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Municipio">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Municipio" placeholder="Digite o novo Município…">
      </div>

      <!-- BAIRRO -->
      <div class="col-md-3 <?= coh_has_rev('Bairro')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Bairro<?= coh_badge_rev('Bairro') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Bairro" data-dd="Bairro">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_bairro, (string)($row['Bairro'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Bairro">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Bairro">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Bairro">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Bairro" placeholder="Digite o novo Bairro…">
      </div>

      <!-- MESORREGIAO (Regiao) -->
      <div class="col-md-3 <?= coh_has_rev('Regiao')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Mesorregião<?= coh_badge_rev('Regiao') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Regiao" data-dd="Regiao">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_regiao, (string)($row['Regiao'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Regiao">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Regiao">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Regiao">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Regiao" placeholder="Digite a nova Mesorregião…">
      </div>

      <!-- GESTOR DA OBRA -->
      <div class="col-md-6 <?= coh_has_rev('Gestor_Obra')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Gestor da Obra<?= coh_badge_rev('Gestor_Obra') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Gestor_Obra" data-dd="Gestor_Obra">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_gestor_obra, (string)($row['Gestor_Obra'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Gestor_Obra">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Gestor_Obra">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Gestor_Obra">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Gestor_Obra" placeholder="Digite o novo Gestor…">
      </div>

      <div class="col-md-6 <?= coh_has_rev('Objeto_Da_Obra')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Objeto da Obra<?= coh_badge_rev('Objeto_Da_Obra') ?></label>
        <textarea class="form-control" name="Objeto_Da_Obra" rows="2"><?= e($row['Objeto_Da_Obra'] ?? '') ?></textarea>
      </div>

      <?php
        $fiscRepo = __DIR__ . '/../php/fiscais_repo.php';

        $fiscaisList = [];
        if (is_file($fiscRepo)) {
          require_once $fiscRepo;
          if (function_exists('coh_fetch_fiscais') && isset($conn) && $conn instanceof mysqli) {
            $fiscaisList = coh_fetch_fiscais($conn);
          }
        } else {
          echo '<div class="col-12"><div class="alert alert-warning mb-0">Não foi possível carregar <code>php/fiscais_repo.php</code>.</div></div>';
        }

        $extras = [];
        if (!empty($row['Fiscais_Extras'])) {
          $tmp = json_decode((string)$row['Fiscais_Extras'], true);
          if (is_array($tmp)) $extras = array_values(array_filter(array_map('trim', $tmp)));
        }
      ?>

      <!-- LINHA: Fiscal 1 | Fiscal 2 | Adicionais -->
      <div class="col-md-4 <?= coh_has_rev('Responsavel_Fiscal')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Fiscal 1<?= coh_badge_rev('Responsavel_Fiscal') ?></label>
        <div class="input-group">
          <select class="form-select coh-fiscal-select" name="Responsavel_Fiscal" data-role="fiscal">
            <option value="">— selecione —</option>
            <?= coh_fiscais_options($fiscaisList, (string)($row['Responsavel_Fiscal'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-fiscal-new-btn" type="button" title="Cadastrar novo fiscal">+</button>
          <button class="btn btn-outline-secondary coh-fiscal-edit-btn" type="button" title="Editar nome do fiscal">
            <i class="bi bi-pencil"></i>
          </button>
        </div>
        <input class="form-control mt-2 d-none coh-fiscal-new-input" type="text" placeholder="Digite o nome do novo fiscal…">
      </div>

      <div class="col-md-4 <?= coh_has_rev('Fiscal_2')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Fiscal 2<?= coh_badge_rev('Fiscal_2') ?></label>
        <div class="input-group">
          <select class="form-select coh-fiscal-select" name="Fiscal_2" data-role="fiscal">
            <option value="">— selecione —</option>
            <?= coh_fiscais_options($fiscaisList, (string)($row['Fiscal_2'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-fiscal-new-btn" type="button" title="Cadastrar novo fiscal">+</button>
          <button class="btn btn-outline-secondary coh-fiscal-edit-btn" type="button" title="Editar nome do fiscal">
            <i class="bi bi-pencil"></i>
          </button>
        </div>
        <input class="form-control mt-2 d-none coh-fiscal-new-input" type="text" placeholder="Digite o nome do novo fiscal…">
      </div>

      <div class="col-md-4">
        <label class="form-label coh-label">Fiscais adicionais (se necessário)</label>

        <div id="coh-fiscais-extra-wrap" class="vstack gap-2">
          <?php foreach ($extras as $exNome): ?>
            <div class="coh-fiscal-extra-row d-flex gap-2 align-items-start">
              <div class="flex-grow-1">
                <select class="form-select coh-fiscal-select" name="Fiscais_Extras[]" data-role="fiscal">
                  <option value="">— selecione —</option>
                  <?= coh_fiscais_options($fiscaisList, (string)$exNome) ?>
                  <option value="__novo__">+ Cadastrar novo…</option>
                </select>
                <input class="form-control mt-2 d-none coh-fiscal-new-input" type="text" placeholder="Digite o nome do novo fiscal…">
              </div>

              <div class="btn-group" role="group" aria-label="Ações do fiscal">
                <button type="button" class="btn btn-outline-secondary coh-fiscal-edit-btn" title="Editar nome do fiscal">
                  <i class="bi bi-pencil"></i>
                </button>
                <button type="button" class="btn btn-outline-danger coh-fiscal-remove" title="Remover fiscal">
                  <i class="bi bi-trash"></i>
                </button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>

        <button type="button" class="btn btn-outline-primary mt-2" id="coh-add-fiscal-extra">
          + Adicionar mais um fiscal
        </button>
        <div class="form-text">
          Você pode adicionar quantos fiscais precisar. Os extras serão salvos no contrato.
        </div>
      </div>

      <!-- SETOR EMOP (SELECT + NOVO + EDIT/DEL role 5) -->
      <div class="col-md-4 <?= coh_has_rev('Setor_EMOP')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Setor EMOP<?= coh_badge_rev('Setor_EMOP') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Setor_EMOP" data-dd="Setor_EMOP">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_setor_emop, (string)($row['Setor_EMOP'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Setor_EMOP">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Setor_EMOP">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Setor_EMOP">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Setor_EMOP" placeholder="Digite o novo Setor EMOP…">
      </div>

      <!-- EMPRESA (SELECT + NOVO + EDIT/DEL role 5) -->
      <div class="col-md-6 <?= coh_has_rev('Empresa')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Empresa<?= coh_badge_rev('Empresa') ?></label>
        <div class="input-group">
          <select class="form-select coh-dd-select" name="Empresa" data-dd="Empresa">
            <option value="">— selecione —</option>
            <?= coh_options_simple($dd_empresa, (string)($row['Empresa'] ?? '')) ?>
            <option value="__novo__">+ Cadastrar novo…</option>
          </select>

          <button class="btn btn-outline-secondary coh-dd-new-btn" type="button" title="Cadastrar novo" data-target="Empresa">+</button>

          <?php if ($__can_dd_manage): ?>
            <button class="btn btn-outline-secondary coh-dd-edit-btn" type="button" title="Editar item selecionado" data-target="Empresa">
              <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-outline-danger coh-dd-del-btn" type="button" title="Excluir item selecionado" data-target="Empresa">
              <i class="bi bi-trash"></i>
            </button>
          <?php endif; ?>
        </div>
        <input class="form-control mt-2 d-none coh-dd-new-input" type="text" data-target="Empresa" placeholder="Digite a nova Empresa…">
      </div>

    </div>
  </div>
</div>

<div class="card mb-4 sec--prazo" id="sec-prazo">
  <div class="sec-title"><span class="dot"></span> Prazo da Obra</div>
  <div class="card-body">
    <div class="row g-4">
      <div class="col-md-3 <?= coh_has_rev('Data_Inicio')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Data de Início<?= coh_badge_rev('Data_Inicio') ?></label>
        <input id="emop_data_inicio" class="form-control date-br" name="Data_Inicio" value="<?= e($dataInicioIso) ?>">
      </div>

      <div class="col-md-3 <?= coh_has_rev('Prazo_Obra_Ou_Projeto')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Prazo (dias)<?= coh_badge_rev('Prazo_Obra_Ou_Projeto') ?></label>
        <input id="emop_prazo_dias" type="number" class="form-control" name="Prazo_Obra_Ou_Projeto" value="<?= e($row['Prazo_Obra_Ou_Projeto'] ?? '') ?>">
      </div>

      <div class="col-md-3 <?= coh_has_rev('Data_Fim_Prevista')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Término Previsto<?= coh_badge_rev('Data_Fim_Prevista') ?></label>
        <input id="emop_data_fim_prev" class="form-control date-br" name="Data_Fim_Prevista" value="<?= e($dataFimPrevIso) ?>" readonly>
      </div>
    </div>
  </div>
</div>

<div class="card mb-4 sec--adit" id="sec-adit">
  <div class="sec-title"><span class="dot"></span> Aditivos</div>
  <div class="card-body">
    <?php
      if (isset($conn) && $conn instanceof mysqli) {
        $__cid  = (int)($id ?? ($row['id'] ?? 0));
        $__pend = coh_inbox_last_payload_for_contract($conn, $__cid);
        if (!empty($__pend['aditivos'])) {
    ?>
      <div class="alert alert-warning border-warning-subtle bg-warning-subtle mb-3">
        <div class="d-flex align-items-center mb-2" style="gap:.5rem;">
          <i class="bi bi-clipboard2-pulse"></i>
          <strong>Seus aditivos pendentes para revisão</strong>
          <span class="badge text-bg-warning ms-1">em revisão</span>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr><th>Nº</th><th>Data</th><th>Tipo</th><th>Valor do Aditivo</th><th>Valor Total Após</th><th>Obs</th></tr>
            </thead>
            <tbody>
              <?php foreach($__pend['aditivos'] as $a): ?>
                <tr>
                  <td><?= e((string)($a['numero'] ?? '')) ?></td>
                  <td><?= e((string)($a['data'] ?? '')) ?></td>
                  <td><?= e((string)($a['tipo'] ?? '')) ?></td>
                  <td><?= e((string)($a['valor_total'] ?? '')) ?></td>
                  <td><?= e((string)($a['valor_total_apos'] ?? '')) ?></td>
                  <td><?= e((string)($a['obs'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php
        }
      }

      $path_adit = __DIR__ . '/form_emop_contratos_aditivos.php';
      if (file_exists($path_adit)) require $path_adit;
      else echo '<div class="text-muted">Partial de Aditivos não encontrado.</div>';
    ?>
    <div class="mt-2 small text-secondary" data-coh-preview="adit"></div>
  </div>
</div>

<div class="card mb-4 sec--reaj" id="sec-reaj">
  <div class="sec-title"><span class="dot"></span> Reajustamento</div>
  <div class="card-body">
    <?php
      if (isset($conn) && $conn instanceof mysqli) {
        $__cid  = (int)($id ?? ($row['id'] ?? 0));
        $__pend = isset($__pend) ? $__pend : coh_inbox_last_payload_for_contract($conn, $__cid);
        if (!empty($__pend['reajustes'])) {
    ?>
      <div class="alert alert-warning border-warning-subtle bg-warning-subtle mb-3">
        <div class="d-flex align-items-center mb-2" style="gap:.5rem;">
          <i class="bi bi-clipboard2-pulse"></i>
          <strong>Seus reajustes pendentes para revisão</strong>
          <span class="badge text-bg-warning ms-1">em revisão</span>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead>
              <tr><th>Índice</th><th>%</th><th>Data-base</th><th>Valor Total Após Reajuste</th><th>Obs</th></tr>
            </thead>
            <tbody>
              <?php foreach($__pend['reajustes'] as $rj): ?>
                <tr>
                  <td><?= e((string)($rj['indice'] ?? '')) ?></td>
                  <td><?= e((string)($rj['percentual'] ?? '')) ?></td>
                  <td><?= e((string)($rj['data_base'] ?? '')) ?></td>
                  <td><?= e((string)($rj['valor_apos'] ?? '')) ?></td>
                  <td><?= e((string)($rj['obs'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php
        }
      }

      $path_reaj = __DIR__ . '/form_emop_contratos_reajustes.php';
      if (file_exists($path_reaj)) require $path_reaj;
      else echo '<div class="text-muted">Partial de Reajustes não encontrado.</div>';
    ?>
    <div class="mt-2 small text-secondary" data-coh-preview="reaj"></div>
  </div>
</div>

<?php
if (!function_exists('coh_parse_brl_num')) {
  function coh_parse_brl_num($v): float {
    if ($v === null) return 0.0;
    $v = trim((string)$v);
    if ($v === '') return 0.0;
    $v = str_replace(['R$',' '], '', $v);
    if (preg_match('/,\d{1,2}$/', $v)) {
      $v = str_replace('.', '', $v);
      $v = str_replace(',', '.', $v);
    }
    return is_numeric($v) ? (float)$v : 0.0;
  }
}

$__valorAtualizadoContratoNum = 0.0;
$__valorAtualizadoContrato    = '';
$__saldoAtualizadoContratoNum = 0.0;
$__saldoAtualizadoContrato    = '';
$__percAnt = $__percMed = $__percAcum = '';

$contratoId = (int)($row['id'] ?? $id ?? 0);

if (!empty($row) && $contratoId > 0 && isset($conn) && $conn instanceof mysqli) {
  $v_inicial  = coh_parse_brl_num($row['Valor_Do_Contrato']         ?? 0);
  $v_liq_acum = coh_parse_brl_num($row['Valor_Liquidado_Acumulado'] ?? 0);

  $valorAposAditivo = 0.0; $dataAditivo = null;
  if ($stA = $conn->prepare("SELECT valor_total_apos_aditivo, created_at FROM emop_aditivos WHERE contrato_id=? ORDER BY created_at DESC,id DESC LIMIT 1")) {
    $stA->bind_param('i', $contratoId);
    $stA->execute();
    if ($resA = $stA->get_result()) if ($ra = $resA->fetch_assoc()) { $valorAposAditivo = (float)($ra['valor_total_apos_aditivo'] ?? 0); $dataAditivo = $ra['created_at']; }
    $stA->close();
  }

  $valorAposReajuste = 0.0; $dataReajuste = null;
  if ($stR = $conn->prepare("SELECT valor_total_apos_reajuste, created_at FROM emop_reajustamento WHERE contrato_id=? ORDER BY created_at DESC,id DESC LIMIT 1")) {
    $stR->bind_param('i', $contratoId);
    $stR->execute();
    if ($resR = $stR->get_result()) if ($rr = $resR->fetch_assoc()) { $valorAposReajuste = (float)($rr['valor_total_apos_reajuste'] ?? 0); $dataReajuste = $rr['created_at']; }
    $stR->close();
  }

  $__valorAtualizadoContratoNum = $v_inicial;
  $ultimaData = '0000-00-00 00:00:00';

  if ($valorAposAditivo > 0 && $dataAditivo) { $__valorAtualizadoContratoNum = $valorAposAditivo; $ultimaData = $dataAditivo; }
  if ($valorAposReajuste > 0 && $dataReajuste && $dataReajuste > $ultimaData) $__valorAtualizadoContratoNum = $valorAposReajuste;

  if ($__valorAtualizadoContratoNum > 0) {
    $__valorAtualizadoContrato = function_exists('br_money')
      ? br_money($__valorAtualizadoContratoNum)
      : number_format($__valorAtualizadoContratoNum, 2, ',', '.');

    $__saldoAtualizadoContratoNum = $__valorAtualizadoContratoNum - $v_liq_acum;

    $__saldoAtualizadoContrato = function_exists('br_money')
      ? br_money($__saldoAtualizadoContratoNum)
      : number_format($__saldoAtualizadoContratoNum, 2, ',', '.');

    $v_ant  = coh_parse_brl_num($row['Medicao_Anterior_Acumulada_RS'] ?? 0);
    $v_med  = coh_parse_brl_num($row['Valor_Liquidado_Na_Medicao_RS'] ?? 0);
    $v_acum = coh_parse_brl_num($row['Valor_Liquidado_Acumulado']     ?? 0);

    if ($v_ant  > 0) $__percAnt  = number_format(($v_ant  / $__valorAtualizadoContratoNum)*100, 2, ',', '.') . '% do contrato';
    if ($v_med  > 0) $__percMed  = number_format(($v_med  / $__valorAtualizadoContratoNum)*100, 2, ',', '.') . '% do contrato';
    if ($v_acum > 0) $__percAcum = number_format(($v_acum / $__valorAtualizadoContratoNum)*100, 2, ',', '.') . '% do contrato';
  }
}
?>

<div class="card mb-4 sec--saldo" id="sec-saldo">
  <div class="sec-title"><span class="dot"></span> Saldo Contratual</div>
  <div class="card-body">
    <div class="row g-4">
      <div class="col-md-3 <?= coh_has_rev('Medicao_Anterior_Acumulada_RS')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Liq. Acum. Anterior (R$)<?= coh_badge_rev('Medicao_Anterior_Acumulada_RS') ?></label>
        <input class="form-control brl" name="Medicao_Anterior_Acumulada_RS" value="<?= br_money($row['Medicao_Anterior_Acumulada_RS'] ?? '') ?>">
        <div class="form-text text-muted coh-saldo-perc" data-coh-perc="anterior"><?= e($__percAnt) ?></div>
      </div>

      <div class="col-md-3 <?= coh_has_rev('Valor_Liquidado_Na_Medicao_RS')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Valor Liquidado na Medição (R$)<?= coh_badge_rev('Valor_Liquidado_Na_Medicao_RS') ?></label>
        <input class="form-control brl" name="Valor_Liquidado_Na_Medicao_RS" value="<?= br_money($row['Valor_Liquidado_Na_Medicao_RS'] ?? '') ?>">
        <div class="form-text text-muted coh-saldo-perc" data-coh-perc="medicao"><?= e($__percMed) ?></div>
      </div>

      <div class="col-md-3 <?= coh_has_rev('Valor_Liquidado_Acumulado')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Liquidado Acumulado (R$)<?= coh_badge_rev('Valor_Liquidado_Acumulado') ?></label>
        <input class="form-control brl" name="Valor_Liquidado_Acumulado" value="<?= br_money($row['Valor_Liquidado_Acumulado'] ?? '') ?>">
        <div class="form-text text-muted coh-saldo-perc" data-coh-perc="acumulado"><?= e($__percAcum) ?></div>
      </div>

      <div class="col-md-3 <?= coh_has_rev('Percentual_Executado')?'coh-rev':'' ?>">
        <label class="form-label coh-label">Percentual Executado (%)<?= coh_badge_rev('Percentual_Executado') ?></label>
        <input class="form-control" name="Percentual_Executado" value="<?= e($row['Percentual_Executado'] ?? '') ?>" readonly>
      </div>
    </div>

    <div class="row mt-4 g-4 justify-content-center">
      <div class="col-md-6 col-lg-5">
        <div class="p-3 coh-saldo-atualizado text-center">
          <label class="form-label coh-label mb-1 w-100 text-center">Valor Total Atualizado do Contrato (R$)</label>
          <input class="form-control brl text-center" name="Valor_Total_Atualizado_Contrato" value="<?= e($__valorAtualizadoContrato) ?>" readonly>
          <div class="small text-muted mt-1">Calculado a partir do valor inicial do contrato, aditivos e reajustes.</div>
        </div>
      </div>

      <div class="col-md-6 col-lg-5">
        <div class="p-3 coh-saldo-atualizado text-center">
          <label class="form-label coh-label mb-1 w-100 text-center">Saldo Atualizado do Contrato (R$)</label>
          <input class="form-control brl text-center" name="Saldo_Atualizado_Contrato" value="<?= e($__saldoAtualizadoContrato) ?>" readonly>
          <div class="small text-muted mt-1">Valor total atualizado do contrato menos o Liquidado Acumulado.</div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="card mb-4 sec--med" id="sec-med">
  <div class="sec-title"><span class="dot"></span> Medições</div>
  <div class="card-body">
    <?php
      if (isset($conn) && $conn instanceof mysqli) {
        $__cid  = (int)($id ?? ($row['id'] ?? 0));
        $__pend = isset($__pend) ? $__pend : coh_inbox_last_payload_for_contract($conn, $__cid);
        if (!empty($__pend['medicoes'])) {
    ?>
      <div class="alert alert-warning border-warning-subtle bg-warning-subtle mb-3">
        <div class="d-flex align-items-center mb-2" style="gap:.5rem;">
          <i class="bi bi-clipboard2-pulse"></i>
          <strong>Suas medições pendentes para revisão</strong>
          <span class="badge text-bg-warning ms-1">em revisão</span>
        </div>
        <div class="table-responsive">
          <table class="table table-sm mb-0">
            <thead><tr><th>Data</th><th>Valor (R$)</th><th>Acumulado (R$)</th><th>%</th><th>Obs</th></tr></thead>
            <tbody>
              <?php foreach($__pend['medicoes'] as $m): ?>
                <tr>
                  <td><?= e((string)($m['data'] ?? '')) ?></td>
                  <td><?= e((string)($m['valor_rs'] ?? '')) ?></td>
                  <td><?= e((string)($m['acumulado'] ?? '')) ?></td>
                  <td><?= e((string)($m['percentual'] ?? '')) ?></td>
                  <td><?= e((string)($m['obs'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php
        }
      }
      include __DIR__ . '/form_emop_contratos_medicoes.php';
    ?>
    <div class="mt-2 small text-secondary" data-coh-preview="med"></div>
  </div>
</div>

<script>
  // Se este partial for inserido/recarregado dinamicamente, garante re-init dos datepickers.
  (function () {
    if (window.cohInitContratosDatas) window.cohInitContratosDatas(document);
    if (window.cohWirePrazoCalc) window.cohWirePrazoCalc(document);
    if (window.cohWireDropdownNovos) window.cohWireDropdownNovos(document);
    if (window.cohWireDropdownManage) window.cohWireDropdownManage(document);
  })();

  (function () {
    function parseDateSmart(v) {
      v = String(v || "").trim();
      if (!v) return null;

      // dd/mm/aaaa
      if (v.includes("/")) {
        const p = v.split("/");
        if (p.length >= 3) {
          const d = parseInt(p[0], 10);
          const m = parseInt(p[1], 10);
          const y = parseInt(p[2], 10);
          if (y > 0 && m >= 1 && m <= 12 && d >= 1 && d <= 31) return new Date(y, m - 1, d);
        }
      }

      // yyyy-mm-dd
      if (/^\d{4}-\d{2}-\d{2}/.test(v)) {
        const p = v.split("-");
        const y = parseInt(p[0], 10);
        const m = parseInt(p[1], 10);
        const d = parseInt(p[2], 10);
        if (y > 0 && m >= 1 && m <= 12 && d >= 1 && d <= 31) return new Date(y, m - 1, d);
      }

      return null;
    }

    function fmtISO(dt) {
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, "0");
      const d = String(dt.getDate()).padStart(2, "0");
      return `${y}-${m}-${d}`;
    }

    function setDateToInput(input, dt) {
      const iso = fmtISO(dt);
      if (input && input._flatpickr) input._flatpickr.setDate(iso, true, "Y-m-d");
      else if (input) input.value = iso;
    }

    function wirePrazoCalc(root) {
      root = root || document;

      const inicio = root.querySelector("#emop_data_inicio") || root.querySelector('[name="Data_Inicio"]');
      const prazo  = root.querySelector("#emop_prazo_dias")  || root.querySelector('[name="Prazo_Obra_Ou_Projeto"]');
      const fim    = root.querySelector("#emop_data_fim_prev") || root.querySelector('[name="Data_Fim_Prevista"]');

      if (!inicio || !prazo || !fim) return;

      function recalc() {
        const di = parseDateSmart(inicio.value);
        const pz = parseInt(String(prazo.value || "").trim(), 10);

        if (!di || !Number.isFinite(pz) || pz <= 0) return;

        const df = new Date(di.getTime());
        df.setDate(df.getDate() + pz); // Data de Início + Prazo (dias)
        setDateToInput(fim, df);
      }

      // evita bind duplicado em reload de partial/modal
      if (fim.dataset.cohPrazoWired === "1") { recalc(); return; }
      fim.dataset.cohPrazoWired = "1";

      inicio.addEventListener("change", recalc);
      inicio.addEventListener("input", recalc);
      prazo.addEventListener("input", recalc);
      prazo.addEventListener("change", recalc);

      recalc(); // calcula na carga
    }

    // roda agora e também quando você reinicializa os datepickers
    wirePrazoCalc(document);
    window.cohWirePrazoCalc = wirePrazoCalc;
  })();
</script>

<script>
/* ===== Dropdowns dinâmicos: select + cadastrar novo (campos dd) ===== */
(function () {
  function wireDropdownNovos(root) {
    root = root || document;

    root.querySelectorAll(".coh-dd-select").forEach((sel) => {
      if (sel.dataset.cohDdWired === "1") return;
      sel.dataset.cohDdWired = "1";

      const key = sel.getAttribute("data-dd");
      const input = root.querySelector('.coh-dd-new-input[data-target="' + key + '"]');
      const btn   = root.querySelector('.coh-dd-new-btn[data-target="' + key + '"]');

      function toggle(forceShow) {
        const show = !!forceShow || sel.value === "__novo__";
        if (!input) return;
        input.classList.toggle("d-none", !show);
        if (show) setTimeout(() => input.focus(), 0);
      }

      sel.addEventListener("change", () => toggle(false));
      if (btn) btn.addEventListener("click", () => { sel.value = "__novo__"; toggle(true); });

      toggle(false);

      const form = sel.closest("form");
      if (form && form.dataset.cohDdSubmitWired !== "1") {
        form.dataset.cohDdSubmitWired = "1";

        form.addEventListener("submit", () => {
          root.querySelectorAll(".coh-dd-select").forEach((s) => {
            const k = s.getAttribute("data-dd");
            if (s.value !== "__novo__") return;

            const inp = root.querySelector('.coh-dd-new-input[data-target="' + k + '"]');
            const val = String((inp && inp.value) || "").trim();

            if (!val) { s.value = ""; return; }

            let opt = Array.from(s.options).find(o => o.value === val);
            if (!opt) {
              opt = new Option(val, val, true, true);
              const idxNovo = Array.from(s.options).findIndex(o => o.value === "__novo__");
              if (idxNovo >= 0) s.add(opt, s.options[idxNovo]);
              else s.add(opt);
            }
            s.value = val;
          });
        });
      }
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", () => wireDropdownNovos(document));
  } else {
    wireDropdownNovos(document);
  }
  window.cohWireDropdownNovos = wireDropdownNovos;
})();
</script>

<script>
/* ===== Editar/Excluir itens (somente role 5) ===== */
(function () {
  const CAN_MANAGE = <?= $GLOBALS['__can_dd_manage'] ? 'true' : 'false' ?>;
  const CSRF = <?= json_encode($__csrf_token, JSON_UNESCAPED_UNICODE) ?>;

  async function postAjax(payload) {
    const fd = new FormData();
    Object.entries(payload).forEach(([k,v]) => fd.append(k, String(v ?? '')));
    const res = await fetch(window.location.pathname.replace(/\/[^\/]*$/, '') + '/form_emop_contratos_sections.php', {
      method: 'POST',
      credentials: 'same-origin',
      body: fd,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    });
    let json = null;
    try { json = await res.json(); } catch(e){}
    if (!res.ok || !json || !json.ok) {
      const msg = (json && (json.error || json.detail)) ? (json.error || json.detail) : ('Falha HTTP ' + res.status);
      throw new Error(msg);
    }
    return json;
  }

  function normalizeKey(k){ return String(k||'').trim(); }

  function getSelectedValueForKey(root, key) {
    const sel = root.querySelector('.coh-dd-select[data-dd="' + key + '"]');
    if (!sel) return '';
    const v = String(sel.value || '').trim();
    if (!v || v === '__novo__') return '';
    return v;
  }

  function replaceOptionEverywhere(root, key, oldVal, newVal) {
    root.querySelectorAll('.coh-dd-select[data-dd="' + key + '"]').forEach((sel) => {
      Array.from(sel.options).forEach((o) => {
        if (String(o.value) === oldVal) {
          o.value = newVal;
          o.textContent = newVal;
        }
      });
      if (sel.value === oldVal) sel.value = newVal;
    });
  }

  function removeOptionEverywhere(root, key, oldVal) {
    root.querySelectorAll('.coh-dd-select[data-dd="' + key + '"]').forEach((sel) => {
      Array.from(sel.options).forEach((o) => {
        if (String(o.value) === oldVal) o.remove();
      });
      if (sel.value === oldVal) sel.value = '';
    });
  }

  function wireDropdownManage(root) {
    root = root || document;
    if (!CAN_MANAGE) return;

    // EDIT
    root.querySelectorAll('.coh-dd-edit-btn').forEach((btn) => {
      if (btn.dataset.cohDdEditWired === '1') return;
      btn.dataset.cohDdEditWired = '1';

      btn.addEventListener('click', async () => {
        const key = normalizeKey(btn.getAttribute('data-target'));
        const oldVal = getSelectedValueForKey(root, key);
        if (!oldVal) { alert('Selecione um item válido para editar.'); return; }

        const newVal = String(prompt('Editar "' + oldVal + '" para:', oldVal) || '').trim();
        if (!newVal || newVal === oldVal) return;

        if (!confirm('Confirmar alteração?\n\n' + oldVal + '  →  ' + newVal)) return;

        try {
          const resp = await postAjax({
            coh_dd_ajax: 1,
            action: 'rename',
            field: key,
            old: oldVal,
            new: newVal,
            csrf: CSRF
          });

          replaceOptionEverywhere(root, key, oldVal, newVal);
          alert('Atualizado com sucesso!\nRegistros afetados: ' + (resp.affected ?? 0));
        } catch (e) {
          alert('Erro ao editar: ' + e.message);
        }
      });
    });

    // DELETE
    root.querySelectorAll('.coh-dd-del-btn').forEach((btn) => {
      if (btn.dataset.cohDdDelWired === '1') return;
      btn.dataset.cohDdDelWired = '1';

      btn.addEventListener('click', async () => {
        const key = normalizeKey(btn.getAttribute('data-target'));
        const oldVal = getSelectedValueForKey(root, key);
        if (!oldVal) { alert('Selecione um item válido para excluir.'); return; }

        if (!confirm('Excluir "' + oldVal + '"?\n\nIsso fará uma exclusão segura (limpará esse valor em todos os contratos).')) return;

        try {
          const resp = await postAjax({
            coh_dd_ajax: 1,
            action: 'delete',
            field: key,
            old: oldVal,
            csrf: CSRF
          });

          removeOptionEverywhere(root, key, oldVal);
          alert('Excluído com sucesso!\nRegistros afetados: ' + (resp.affected ?? 0));
        } catch (e) {
          alert('Erro ao excluir: ' + e.message);
        }
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => wireDropdownManage(document));
  } else {
    wireDropdownManage(document);
  }
  window.cohWireDropdownManage = wireDropdownManage;
})();
</script>
