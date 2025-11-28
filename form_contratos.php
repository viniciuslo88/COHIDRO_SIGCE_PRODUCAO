<?php
// form_contratos.php — EMOP • Contratos

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// ===== Sessão / Auth =====
require_once __DIR__ . '/php/require_auth.php';
require_once __DIR__ . '/php/session_guard.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['cpf']) && empty($_SESSION['user_id'])) {
  header('Location: /login_senha.php'); exit;
}

// ===== DB / Roles / Guards =====
date_default_timezone_set('America/Sao_Paulo');
require_once __DIR__ . '/php/conn.php';
require_once __DIR__ . '/php/diretoria_guard.php';
require_once __DIR__ . '/php/roles.php';
require_once __DIR__ . '/php/flash.php';

// ===== Libs específicas =====
require_once __DIR__ . '/php/medicoes_lib.php';
require_once __DIR__ . '/php/aditivos_lib.php';
require_once __DIR__ . '/php/reajustes_lib.php';

function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// ===== Usuário / nível / diretoria =====
function fetch_user_row(mysqli $conn): array {
  $uid  = (int)($_SESSION['user_id'] ?? 0);
  $cpf  = trim((string)($_SESSION['cpf'] ?? ''));
  $mail = trim((string)($_SESSION['email'] ?? ''));
  foreach ([
    ['id=?','i',$uid],
    ['cpf=?','s',$cpf],
    ['email=?','s',$mail],
  ] as $q) {
    if (!$q[2]) continue;
    if ($st=$conn->prepare("SELECT id,nome,diretoria,access_level,email,cpf FROM usuarios_cohidro_sigce WHERE {$q[0]} LIMIT 1")) {
      $st->bind_param($q[1], $q[2]); $st->execute();
      $rs=$st->get_result(); $row=$rs?($rs->fetch_assoc()?:[]):[];
      $st->close(); if ($row) return $row;
    }
  }
  return [];
}
$_USER      = fetch_user_row($conn);
$user_level = (int)($_USER['access_level'] ?? ($_SESSION['role'] ?? 0));
$user_dir   = trim((string)($_USER['diretoria'] ?? ($_SESSION['diretoria'] ?? '')));
$user_name  = trim((string)($_USER['nome'] ?? ($_SESSION['nome'] ?? '')));
if ($user_dir === 'DIRIM') $user_dir = 'DIRM';
if ($user_level > 0) $_SESSION['role'] = $user_level;
if ($user_dir   !== '') $_SESSION['diretoria'] = $user_dir;

// ===== Escopo de SELECT por diretoria =====
function build_scope_for_select_simple(mysqli $conn, string $alias, int $access_level): string {
  if (in_array($access_level, [4,5], true)) return '1=1';
  $scopeDir = trim((string)diretoria_guard_where($conn, $alias));
  if ($scopeDir === '') return '1=0';
  return preg_replace('/^\s*AND\s+/i', '', $scopeDir) ?: '1=0';
}

// ===== Estado =====
$HIDE_FORM   = $HIDE_FORM ?? false;
$contrato_id = (int)($_GET['id'] ?? $_POST['contrato_id'] ?? 0);
$is_new      = isset($_GET['new']);
$can_edit_immediately = in_array($user_level, [2,5], true) || (function_exists('can_edit_immediately') ? (bool)can_edit_immediately() : false);

// ===== Util: decodifica arrays JSON do form =====
$decode_json_array = function($v){
  if (is_string($v)) { $d = json_decode($v, true); return is_array($d) ? $d : []; }
  return is_array($v) ? $v : [];
};
$get_array_from_post = function(array $keys) use ($decode_json_array) {
  foreach ($keys as $k) {
    if (isset($_POST[$k]) && $_POST[$k] !== '') {
      return $decode_json_array($_POST[$k]);
    }
  }
  return [];
};

// ===== Garantia mínima do schema do inbox (leve e focada) =====
function ensure_coordenador_inbox_schema(mysqli $conn): void {
  $conn->query("CREATE TABLE IF NOT EXISTS coordenador_inbox(
    id INT NOT NULL AUTO_INCREMENT,
    contrato_id INT NOT NULL,
    diretoria VARCHAR(100),
    fiscal_id INT,
    payload_json LONGTEXT,
    status VARCHAR(20) DEFAULT 'PENDENTE',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    processed_by INT NULL,
    processed_at DATETIME NULL,
    reason TEXT NULL,
    PRIMARY KEY (id),
    KEY (contrato_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  $q = $conn->query("SHOW COLUMNS FROM coordenador_inbox LIKE 'id'");
  if ($q && ($col = $q->fetch_assoc())) {
    $extra = strtoupper((string)$col['Extra']);
    if (strpos($extra, 'AUTO_INCREMENT') === false) {
      $conn->query("ALTER TABLE coordenador_inbox MODIFY id INT NOT NULL AUTO_INCREMENT");
    }
  }
}

// =====================================================
// POST — salvar direto (2/5) e workflow (1)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';

  // Snapshot do contrato + colunas
  $rowNow = [];
  if ($contrato_id > 0 && ($st=$conn->prepare("SELECT * FROM emop_contratos WHERE id=? LIMIT 1"))) {
    $st->bind_param("i",$contrato_id); $st->execute();
    $rs=$st->get_result(); $rowNow = ($rs && $rs->num_rows) ? $rs->fetch_assoc() : []; $st->close();
  }
  $cols=[]; if ($rs=$conn->query("SHOW COLUMNS FROM emop_contratos")){ while($r=$rs->fetch_assoc()) $cols[]=$r['Field']; $rs->free(); }

  // ===== Salvar direto (2/5) =====
  if ($can_edit_immediately && in_array($action, ['salvar','salvar_direto'], true)) {

    try {
      // ============================================
      // UPDATE emop_contratos com os campos do form
      // ============================================
      if ($contrato_id > 0 && !empty($cols)) {
        $sets   = [];
        $params = [];
        $types  = '';

        // Colunas numéricas/decimais (para normalizar 1.234,56 -> 1234.56)
        $numericPrefixes = ['Valor_', 'Percentual_'];

        // Colunas que NÃO devem ser atualizadas via POST (calculadas)
        $skipCols = [
          'id',
          'Percentual_Executado',
          'Valor_Liquidado_Na_Medicao_RS',
          'Valor_Liquidado_Acumulado',
          'Medicao_Anterior_Acumulada_RS'
        ];

        foreach ($cols as $c) {
          // nunca atualiza a PK nem colunas calculadas
          if (in_array($c, $skipCols, true)) continue;

          // Só atualiza se veio no POST
          if (!array_key_exists($c, $_POST)) continue;

          $v = $_POST[$c];

          if (is_array($v)) {
            // Evita problemas se algum campo vier como array
            $v = json_encode($v, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
          } else {
            $v = trim((string)$v);
          }

          // Detecta se é um campo "tipo data"
          $isDateLike =
            (stripos($c, '_Data') !== false) ||       // ..._Data...
            (stripos($c, 'Data_') === 0) ||           // Data_...
            preg_match('~_Data$~i', $c) ||            // ..._Data (fim)
            in_array($c, [
              'Data',
              'Data_Inicio',
              'Data_Fim',
              'Data_Inicial',
              'Data_Final'
            ], true);

          if ($isDateLike) {
            // Campo de data: vazio -> NULL; dd/mm/aaaa -> aaaa-mm-dd
            if ($v === '') {
              $v = null; // grava NULL no banco
            } elseif (preg_match('~^(\d{2})/(\d{2})/(\d{4})$~', $v, $mData)) {
              $v = "{$mData[3]}-{$mData[2]}-{$mData[1]}";
            }
          }

          // Normaliza decimais para colunas que começam com Valor_ ou Percentual_
          foreach ($numericPrefixes as $prefix) {
            if (stripos($c, $prefix) === 0) {

              // Vazio em campo numérico -> NULL
              if ($v === '') {
                $v = null;
              } else {
                // Remove "R$", espaços e qualquer coisa que não seja dígito, . , ou -
                $vClean = preg_replace('/[^\d.,\-]/', '', $v); // "R$ 293.095.725,75" -> "293.095.725,75"

                if ($vClean === '') {
                  $v = null;
                } else {
                  // Trata padrão brasileiro:
                  //  - se tiver . e , -> assume "1.234.567,89"
                  //  - se só tiver , -> assume "123,45"
                  if (strpos($vClean, ',') !== false && strpos($vClean, '.') !== false) {
                    // Ex: 293.095.725,75 -> 293095725.75
                    $vClean = str_replace('.', '', $vClean);
                    $vClean = str_replace(',', '.', $vClean);
                  } elseif (strpos($vClean, ',') !== false && strpos($vClean, '.') === false) {
                    // Ex: 123,45 -> 123.45
                    $vClean = str_replace(',', '.', $vClean);
                  }

                  // Se existir helper global, usa ele em cima do valor já limpo
                  if (function_exists('coh_norm_decimal')) {
                    $nv = coh_norm_decimal($vClean);
                    if ($nv !== null && $nv !== '') {
                      $v = $nv;
                    } else {
                      $v = $vClean;
                    }
                  } else {
                    $v = $vClean;
                  }
                }
              }

              break; // já tratou como numérico, não precisa checar outros prefixos
            }
          }

          $sets[]   = "`{$c}` = ?";
          $params[] = $v;
          $types   .= 's';
        }

        if ($sets) {
          $sqlU = "UPDATE emop_contratos SET " . implode(', ', $sets) . " WHERE id = ? LIMIT 1";
          if ($stU = $conn->prepare($sqlU)) {
            $types   .= 'i';
            $params[] = $contrato_id;

            // bind_param dinâmico
            $stU->bind_param($types, ...$params);
            $stU->execute();

            if ($stU->errno) {
              $err = $stU->error;
              $stU->close();
              throw new RuntimeException("Erro ao atualizar contrato: " . $err);
            }
            $stU->close();
          } else {
            throw new RuntimeException("Falha ao preparar UPDATE: " . $conn->error);
          }
        }
      }

      // ============================================
      // A partir daqui é o SEU código original
      // (medições, aditivos, reajustes, etc.)
      // ============================================

      // Lotes vindos dos hidden JSONs (aceita *_json e sem sufixo)
      $m_raw = $get_array_from_post(['novas_medicoes_json','novas_medicoes']);
      $a     = $get_array_from_post(['novos_aditivos_json','novos_aditivos']);
      $r     = $get_array_from_post(['novos_reajustes_json','novos_reajustes']);

      // >>> FILTRO: só deixa medições com data preenchida (evita erro)
      $m = [];
      if (is_array($m_raw)) {
        foreach ($m_raw as $it) {
          $d = trim((string)($it['data_medicao'] ?? $it['data'] ?? ''));
          if ($d !== '') $m[] = $it;
        }
      }

      if ($m) coh_insert_medicoes_from_array($conn,$contrato_id,$m);
      if ($a) coh_insert_aditivos_from_array($conn,$contrato_id,$a);
      if ($r) coh_insert_reajustes_from_array($conn,$contrato_id,$r);
      
      if (!empty($_POST['delete_medicao_id']))  coh_delete_medicao($conn,$contrato_id,(int)$_POST['delete_medicao_id']);
      if (!empty($_POST['delete_aditivo_id']))  coh_delete_aditivo($conn,$contrato_id,(int)$_POST['delete_aditivo_id']);
      if (!empty($_POST['delete_reajuste_id'])) coh_delete_reajuste($conn,$contrato_id,(int)$_POST['delete_reajuste_id']);

      // ====== Medição UNITÁRIA (do modal) ======
      $hasUnitMed =
        isset($_POST['data_medicao']) ||
        isset($_POST['valor_rs']) ||
        isset($_POST['acumulado_rs']) ||
        isset($_POST['percentual']) ||
        isset($_POST['observacao']);

      if ($hasUnitMed) {
        $data_medicao = trim((string)($_POST['data_medicao'] ?? ''));
        if ($data_medicao && preg_match('~^(\d{2})/(\d{2})/(\d{4})$~', $data_medicao, $m2)) {
          $data_medicao = "{$m2[3]}-{$m2[2]}-{$m2[1]}";
        }
        $valor_rs     = coh_norm_decimal((string)($_POST['valor_rs'] ?? ''));
        $acumulado_rs = coh_norm_decimal((string)($_POST['acumulado_rs'] ?? ''));
        $percentual   = coh_norm_decimal((string)($_POST['percentual'] ?? ''));
        $observacao   = (string)($_POST['observacao'] ?? '');

        // Calcula acumulado/% se vazio
        if ($acumulado_rs === null || $percentual === null) {
          $ult = coh_fetch_medicoes_with_prev($conn, $contrato_id);
          $last_acum = 0.0;
          if (!empty($ult)) {
            $last = end($ult);
            if ($last['acumulado_rs'] !== null) $last_acum = (float)$last['acumulado_rs'];
            else { $s=0.0; foreach($ult as $mm) $s += (float)($mm['valor_rs'] ?? 0); $last_acum = $s; }
          } else {
            $sqlV = "SELECT COALESCE(Valor_Liquidado_Acumulado, Medicao_Anterior_Acumulada_RS, 0) AS base_acum FROM emop_contratos WHERE id=?";
            if ($st2=$conn->prepare($sqlV)) { $st2->bind_param('i',$contrato_id); $st2->execute(); $r2=$st2->get_result()->fetch_assoc(); if ($r2) $last_acum=(float)$r2['base_acum']; $st2->close(); }
          }
          $vMed = (float)($valor_rs ?? 0);
          $novo_acum = $last_acum + $vMed;
          if ($acumulado_rs === null) $acumulado_rs = number_format($novo_acum, 2, '.', '');

          $sqlVTC = "SELECT COALESCE(Valor_Total_Do_Contrato_Novo, Valor_Do_Contrato, 0) AS vtc FROM emop_contratos WHERE id=?";
          $vtc = 0.0;
          if ($st2=$conn->prepare($sqlVTC)) { $st2->bind_param('i',$contrato_id); $st2->execute(); $r2=$st2->get_result()->fetch_assoc(); if ($r2) $vtc=(float)$r2['vtc']; $st2->close(); }
          if ($percentual === null) $percentual = ($vtc > 0) ? number_format(($novo_acum / $vtc) * 100.0, 4, '.', '') : null;
        }

        // Insere
        coh_insert_medicoes_from_array($conn, $contrato_id, [[
          'data_medicao'  => $data_medicao,
          'valor_rs'      => $valor_rs,
          'acumulado_rs'  => $acumulado_rs,
          'percentual'    => $percentual,
          'obs'           => $observacao,
        ]]);

        // Atualiza resumo no contrato
        $vlr_med = (float)($valor_rs ?? 0);
        $acum    = (float)($acumulado_rs ?? 0);
        $sqlVTC = "SELECT COALESCE(Valor_Total_Do_Contrato_Novo, Valor_Do_Contrato, 0) AS vtc FROM emop_contratos WHERE id=?";
        $vtc = 0.0;
        if ($st2=$conn->prepare($sqlVTC)) { $st2->bind_param('i',$contrato_id); $st2->execute(); $r2=$st2->get_result()->fetch_assoc(); if ($r2) $vtc=(float)$r2['vtc']; $st2->close(); }
        $perc_exec = $vtc > 0 ? ($acum / $vtc) * 100.0 : 0.0;

        $sqlU2 = "UPDATE emop_contratos
                  SET Valor_Liquidado_Na_Medicao_RS = ?,
                      Valor_Liquidado_Acumulado     = ?,
                      Percentual_Executado          = ?
                  WHERE id = ?";
        if ($st2 = $conn->prepare($sqlU2)) {
          $v1 = number_format($vlr_med, 2, '.', '');
          $v2 = number_format($acum,    2, '.', '');
          $p  = number_format($perc_exec, 2, '.', '');
          $st2->bind_param('sssi', $v1, $v2, $p, $contrato_id);
          $st2->execute(); $st2->close();
        }
      }

      // ====== Aditivo UNITÁRIO (do modal) ======
      $hasUnitAdit =
        isset($_POST['numero_aditivo']) ||
        isset($_POST['data']) ||
        isset($_POST['tipo']) ||
        isset($_POST['valor_aditivo_total']) ||
        isset($_POST['valor_total_apos_aditivo']) ||
        isset($_POST['observacao']);

      if ($hasUnitAdit) {
        $numero_aditivo           = trim((string)($_POST['numero_aditivo'] ?? ''));
        $data                     = trim((string)($_POST['data'] ?? ''));
        if ($data && preg_match('~^(\d{2})/(\d{2})/(\d{4})$~', $data, $mAd)) $data = "{$mAd[3]}-{$mAd[2]}-{$mAd[1]}";
        $tipo                     = trim((string)($_POST['tipo'] ?? ''));
        $valor_aditivo_total      = coh_norm_decimal((string)($_POST['valor_aditivo_total'] ?? ''));
        $valor_total_apos_aditivo = coh_norm_decimal((string)($_POST['valor_total_apos_aditivo'] ?? ''));
        $observacao               = (string)($_POST['observacao'] ?? '');

        coh_insert_aditivos_from_array($conn, $contrato_id, [[
          'numero_aditivo'           => $numero_aditivo,
          'data'                     => $data,
          'tipo'                     => $tipo,
          'valor_aditivo_total'      => $valor_aditivo_total,
          'valor_total_apos_aditivo' => $valor_total_apos_aditivo,
          'observacao'               => $observacao,
        ]]);
      }

      // ====== Reajuste UNITÁRIO (do modal) ======
      $hasUnitReaj =
        isset($_POST['indice']) ||
        isset($_POST['percentual_reajuste']) ||
        isset($_POST['percentual']) ||
        isset($_POST['data_base']) ||
        isset($_POST['valor_total_apos_reajuste']) ||
        isset($_POST['observacao']);

      if ($hasUnitReaj) {
        $indice                    = trim((string)($_POST['indice'] ?? ''));
        $percentual_in             = (string)($_POST['percentual_reajuste'] ?? ($_POST['percentual'] ?? ''));
        $percentual                = coh_norm_decimal($percentual_in);
        $data_base                 = trim((string)($_POST['data_base'] ?? ''));
        if ($data_base && preg_match('~^(\d{2})/(\d{2})/(\d{4})$~', $data_base, $mRea)) $data_base = "{$mRea[3]}-{$mRea[2]}-{$mRea[1]}";
        $valor_total_apos_reajuste = coh_norm_decimal((string)($_POST['valor_total_apos_reajuste'] ?? ''));
        $observacao                = (string)($_POST['observacao'] ?? '');

        coh_insert_reajustes_from_array($conn, $contrato_id, [[
          'indice'                    => $indice,
          'percentual'                => $percentual,
          'data_base'                 => $data_base,
          'valor_total_apos_reajuste' => $valor_total_apos_reajuste,
          'observacao'                => $observacao,
        ]]);
      }

      flash_set('success','Alterações salvas com sucesso.');

    } catch (Throwable $e) {
      flash_set('danger','Erro ao salvar: '.$e->getMessage());
    }
  }

  // ===== Workflow Fiscal (1): cria item na inbox =====
  if (!$can_edit_immediately && $action === 'solicitar_aprovacao') {
    // Diff de campos
    $campos=[];
    foreach($cols as $c){
      if (!array_key_exists($c, $_POST)) continue;
      $new = is_array($_POST[$c]) ? json_encode($_POST[$c], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : (string)$_POST[$c];
      $old = isset($rowNow[$c]) ? (string)$rowNow[$c] : null;
      if (trim((string)$new) !== trim((string)$old)) $campos[$c] = $new;
    }

    // Lê rascunhos aceitando *_json e sem sufixo
    $m = $get_array_from_post(['novas_medicoes_json','novas_medicoes']);
    $a = $get_array_from_post(['novos_aditivos_json','novos_aditivos']);
    $r = $get_array_from_post(['novos_reajustes_json','novos_reajustes']);

    // Monta payload somente com o que existe
    $payload = ['contrato_id'=>$contrato_id,'campos'=>$campos];
    if ($m) $payload['novas_medicoes']  = $m;
    if ($a) $payload['novos_aditivos']  = $a;
    if ($r) $payload['novos_reajustes'] = $r;

    if (empty($campos) && empty($m) && empty($a) && empty($r)) {
      flash_set('warning','Nenhuma alteração detectada para solicitar aprovação.');
    } else {
      ensure_coordenador_inbox_schema($conn);

      $dir = (string)($rowNow['Diretoria'] ?? $_POST['Diretoria'] ?? $user_dir);
      if ($dir === 'DIRIM') $dir = 'DIRM';
      $fiscal_id = (int)($_SESSION['user_id'] ?? 0);
      $json = json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

      if ($st=$conn->prepare("INSERT INTO coordenador_inbox(contrato_id,diretoria,fiscal_id,payload_json,status) VALUES (?,?,?,?, 'PENDENTE')")) {
        $st->bind_param("isis", $contrato_id, $dir, $fiscal_id, $json);
        if ($st->execute()) {
          $st->close();

          // Disponibiliza payload para a página de sucesso listar
          $APROV_PAYLOAD = $payload;
          $_SESSION['APROV_PAYLOAD'] = $payload;

          $HIDE_FORM = true;
          require_once __DIR__ . '/php/solicitacao_aprov_sucesso.php';
          exit;
        }
        $err = $st->error; $st->close();
        error_log("[SIGCE] Falha ao registrar solicitacao (contrato {$contrato_id}) :: {$err}");
        flash_set('danger','Falha ao registrar solicitação: '.$err);
      } else {
        error_log("[SIGCE] Falha ao PREPARAR INSERT no coordenador_inbox: ".$conn->error);
        flash_set('danger','Falha ao preparar solicitação no banco: '.$conn->error);
      }
    }
  }
}

// ===== SELECT do contrato (com escopo) =====
$row = [];
$id  = $contrato_id = (int)$contrato_id;
if ($contrato_id > 0) {
  $alias = 'c';
  $whereScope = build_scope_for_select_simple($conn, $alias, $user_level);
  if ($st = $conn->prepare("SELECT {$alias}.* FROM emop_contratos {$alias} WHERE {$alias}.id=? AND ({$whereScope}) LIMIT 1")) {
    $st->bind_param('i', $contrato_id); $st->execute();
    $rs = $st->get_result(); $row = ($rs && $rs->num_rows) ? $rs->fetch_assoc() : []; $st->close();
  }
}

// ===== Layout =====
require_once __DIR__ . '/partials/header.php';
require_once __DIR__ . '/partials/topbar.php';
require_once __DIR__ . '/partials/sidebar.php';

echo '<main class="container my-4">';

if ($contrato_id > 0 && empty($row)) {
  echo '<div class="alert alert-warning">Contrato não encontrado ou você não tem permissão para visualizá-lo.</div>';
}

if (!$HIDE_FORM && ($contrato_id || $is_new)) {
  require_once __DIR__ . '/partials/form_emop_contratos.php';
} else {
  require_once __DIR__ . '/partials/form_contratos_busca.php';
}

echo '</main>';

require_once __DIR__ . '/partials/modal_coord_inbox.php';
require_once __DIR__ . '/partials/footer.php';

// ===== JS mínimo: define action, garante contrato_id e injeta rascunhos no POST =====
?>
<script>
document.addEventListener('DOMContentLoaded', function(){
  var form = document.querySelector('form[data-form="emop-contrato"]')
          || document.getElementById('form-emop-contrato')
          || document.getElementById('coh-form')
          || document.querySelector('main form');

  var btnSolicitar = document.getElementById('btnSolicitarAprovacao')
        || document.querySelector('[data-action="solicitar-aprovacao"]')
        || document.querySelector('.btn-solicitar-aprovacao');

  var btnSalvar = document.getElementById('btnSalvarContrato')
        || document.querySelector('[data-action="salvar"]')
        || document.querySelector('.btn-salvar-contrato');

  if (!form) return;

  var hidden = form.querySelector('input[name="action"]');
  if (!hidden) { hidden = document.createElement('input'); hidden.type='hidden'; hidden.name='action'; form.appendChild(hidden); }

  function ensureCid(){
    if (!form.querySelector('input[name="contrato_id"]')) {
      var idInput = document.createElement('input');
      idInput.type = 'hidden';
      idInput.name = 'contrato_id';
      idInput.value = String(<?php echo (int)$contrato_id; ?>);
      form.appendChild(idInput);
    }
  }

  // >>> garante que os três JSONs de rascunho existam dentro do <form> e preenchidos
  function ensureDraftInputsAndFill(){
    try {
      var med = form.querySelector('input[name="novas_medicoes_json"]');
      var adi = form.querySelector('input[name="novos_aditivos_json"]');
      var rea = form.querySelector('input[name="novos_reajustes_json"]');

      function mk(name){ var el=document.createElement('input'); el.type='hidden'; el.name=name; return el; }
      if (!med) { med = mk('novas_medicoes_json'); form.appendChild(med); }
      if (!adi) { adi = mk('novos_aditivos_json'); form.appendChild(adi); }
      if (!rea) { rea = mk('novos_reajustes_json'); form.appendChild(rea); }

      var D = (window.COH && COH.draft) ? COH.draft : {medicoes:[],aditivos:[],reajustes:[]};
      med.value = JSON.stringify(D.medicoes || []);
      adi.value = JSON.stringify(D.aditivos || []);
      rea.value = JSON.stringify(D.reajustes || []);
    } catch(e) { /* silencioso */ }
  }

  if (btnSolicitar) {
    btnSolicitar.addEventListener('click', function(e){
      e.preventDefault();
      hidden.value = 'solicitar_aprovacao';
      ensureCid();
      ensureDraftInputsAndFill();
      form.submit();
    });
  }
  <?php if ($can_edit_immediately): ?>
  if (btnSalvar) {
    btnSalvar.addEventListener('click', function(e){
      e.preventDefault();
      hidden.value = 'salvar';
      ensureCid();
      ensureDraftInputsAndFill();
      form.submit();
    });
  }
  <?php endif; ?>

  // Fallback ENTER
  form.addEventListener('submit', function(){
    ensureDraftInputsAndFill();
  }, true);
});
</script>

<!-- HOTFIX rascunho -->
<script>
(function () {
  if (!window.COH || !COH.draft) return;

  let lockUntil = 0;
  function canRun() {
    const now = Date.now();
    if (now < lockUntil) return false;
    lockUntil = now + 800;
    return true;
  }
  function trim(s){ return (s ?? '').toString().trim(); }
  function sameObj(a,b){ try { return JSON.stringify(a) === JSON.stringify(b); } catch(e){ return false; } }
  function pushUnique(arr, obj){
    const last = arr[arr.length - 1];
    if (!last || !sameObj(last, obj)) arr.push(obj);
  }
  function renderMed(){ if (window.cohRenderDraft) window.cohRenderDraft('draft-list-medicoes',  COH.draft.medicoes,  'empty-medicoes'); }
  function renderAdi(){ if (window.cohRenderDraft) window.cohRenderDraft('draft-list-aditivos',  COH.draft.aditivos,  'empty-aditivos'); }
  function renderRea(){ if (window.cohRenderDraft) window.cohRenderDraft('draft-list-reajustes', COH.draft.reajustes, 'empty-reajustes'); }
  function syncHidden(){ if (window.cohSetHiddenDraft) window.cohSetHiddenDraft(); }

  window.cohAddMedicao = function(p){
    if (!canRun()) return;
    const payload = {
      data_medicao : trim(p?.data_medicao),
      valor_rs     : trim(p?.valor_rs),
      acumulado_rs : trim(p?.acumulado_rs),
      percentual   : trim(p?.percentual),
      observacao   : trim(p?.observacao),
    };
    const todosVazios = !payload.data_medicao && !payload.valor_rs && !payload.acumulado_rs && !payload.percentual && !payload.observacao;
    if (todosVazios) return;
    const obj = Object.assign({
      _label: `Medição de ${payload.data_medicao || ''}`,
      _desc:  `Valor: ${payload.valor_rs || ''} · Percentual: ${payload.percentual || ''}`
    }, payload);
    pushUnique(COH.draft.medicoes, obj);
    syncHidden(); renderMed();
  };

  window.cohAddAditivo = function(p){
    if (!canRun()) return;
    const payload = {
      numero_aditivo           : trim(p?.numero_aditivo),
      data                     : trim(p?.data),
      tipo                     : trim(p?.tipo),
      valor_aditivo_total      : trim(p?.valor_aditivo_total),
      valor_total_apos_aditivo : trim(p?.valor_total_apos_aditivo),
      observacao               : trim(p?.observacao),
    };
    const todosVazios = !payload.numero_aditivo && !payload.data && !payload.tipo && !payload.valor_aditivo_total && !payload.valor_total_apos_aditivo && !payload.observacao;
    if (todosVazios) return;
    const obj = Object.assign({
      _label: `Aditivo ${payload.numero_aditivo || ''} ${payload.tipo ? `(${payload.tipo})` : ''}`,
      _desc:  `Data: ${payload.data || ''} · Valor: ${payload_aditivo_total || ''}`
    }, payload);
    pushUnique(COH.draft.aditivos, obj);
    syncHidden(); renderAdi();
  };

  window.cohAddReajuste = function(p){
    if (!canRun()) return;
    const payload = {
      indice                    : trim(p?.indice),
      percentual                : trim(p?.percentual),
      data_base                 : trim(p?.data_base),
      valor_total_apos_reajuste : trim(p?.valor_total_apos_reajuste),
      observacao                : trim(p?.observacao),
    };
    const todosVazios = !payload.indice && !payload.percentual && !payload.data_base && !payload.valor_total_apos_reajuste && !payload.observacao;
    if (todosVazios) return;
    const obj = Object.assign({
      _label: `Reajuste ${payload.indice || ''}`,
      _desc:  `Percentual: ${payload.percentual || ''} · Data-base: ${payload.data_base || ''}`
    }, payload);
    pushUnique(COH.draft.reajustes, obj);
    syncHidden(); renderRea();
  };
})();
</script>
