<?php
// partials/form_emop_contratos_medicoes.php
// Mostra medições salvas (emop_medicoes) + solicitações pendentes + modal com rascunho

if (!function_exists('e')) { function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); } }
function brl($n){ return 'R$ '.number_format((float)$n, 2, ',', '.'); }
function pct($n){ return number_format((float)$n, 2, ',', '.').'%' ; }

$nivel = intval($_SESSION['nivel'] ?? ($_SESSION['role'] ?? 1));
$isSalvarDireto = ($nivel === 2 || $nivel === 5);

// ===== ids/valores base vindos do include pai =====
$__cid = (int)($id ?? ($row['id'] ?? 0));

/*
 * Valor do contrato para cálculo de % liquidado:
 * preferimos Valor_Total_Do_Contrato_Novo (já com aditivos/reajustes);
 * se estiver vazio, caímos em Valor_Do_Contrato.
 */
$__valor_total_contrato = (float)($row['Valor_Total_Do_Contrato_Novo'] ?? 0);
if ($__valor_total_contrato <= 0) {
  $__valor_total_contrato = (float)($row['Valor_Do_Contrato'] ?? 0);
}

/*
 * Liquidado anterior “global” exibido no topo (saldo contratual).
 * Aqui ele é usado apenas no modal; a tabela de medições é recalculada linha a linha.
 */
$__liquidado_anterior = (float)(
  $row['Valor_Liquidado_Acumulado']
  ?? $row['Medicao_Anterior_Acumulada_RS']
  ?? 0
);

// ===== Campos hidden globais de rascunho (mantidos) =====
if (!defined('COH_DRAFT_INPUTS')) { define('COH_DRAFT_INPUTS', true);
  echo '<input type="hidden" name="novas_medicoes_json"   id="novas_medicoes_json"   value="">' . PHP_EOL;
  echo '<input type="hidden" name="novos_aditivos_json"   id="novos_aditivos_json"   value="">' . PHP_EOL;
  echo '<input type="hidden" name="novos_reajustes_json"  id="novos_reajustes_json"  value="">' . PHP_EOL;
}

// ===== Script básico de rascunho (mantido) =====
if (!defined('COH_DRAFT_JS')) { define('COH_DRAFT_JS', true); echo <<<HTML
<script>
window.COH = window.COH || {};
COH.draft = COH.draft || { medicoes: [], aditivos: [], reajustes: [] };

function cohSetHiddenDraft(){
  var m=document.getElementById('novas_medicoes_json'),
      a=document.getElementById('novos_aditivos_json'),
      r=document.getElementById('novos_reajustes_json');
  if(m)m.value=JSON.stringify(COH.draft.medicoes);
  if(a)a.value=JSON.stringify(COH.draft.aditivos);
  if(r)r.value=JSON.stringify(COH.draft.reajustes);
}

function cohRenderDraft(listId, arr){
  var ul=document.getElementById(listId); if(!ul) return;
  ul.innerHTML='';
  arr.forEach(function(item, idx){
    var li=document.createElement('li');
    li.className='d-flex align-items-start justify-content-between border rounded px-2 py-1 mb-1';
    li.innerHTML='<div><strong>'+(item._label||'Item')+'</strong><div class="small text-secondary">'+(item._desc||'')+'</div></div>'
      +'<button type="button" class="btn btn-sm btn-outline-danger ms-2" data-remove="'+idx+'">Excluir</button>';
    li.querySelector('button[data-remove]').addEventListener('click', function(ev){
      ev.preventDefault(); ev.stopPropagation();
      arr.splice(idx,1); cohSetHiddenDraft(); cohRenderDraft(listId, arr);
    });
    ul.appendChild(li);
  });
}

window.cohAddMedicao=function(p){
  var l='Medição de '+(p.data_medicao||'');
  var d='Valor: '+(p.valor_rs||'')+' · Percentual: '+(p.percentual||'');
  COH.draft.medicoes.push(Object.assign({_label:l,_desc:d}, p));
  cohSetHiddenDraft(); cohRenderDraft('draft-list-medicoes', COH.draft.medicoes);
};

document.addEventListener('submit', function(ev){
  var f=ev.target; if(!f||!f.tagName||f.tagName.toLowerCase()!=='form') return;
  cohSetHiddenDraft();
}, true);
</script>
HTML;
}

// ===== BUSCA: Medições salvas em emop_medicoes =====
require_once __DIR__ . '/../php/medicoes_lib.php';
$__medicoes_salvas = [];
if ($__cid > 0) {
  $__medicoes_salvas = coh_fetch_medicoes_with_prev($conn, $__cid); // já ordenadas
}

// ===== BUSCA: Solicitações pendentes (payload novas_medicoes) =====
$__pend_medicoes = [];
if ($__cid > 0) {
  $sqlPend = "SELECT payload_json FROM coordenador_inbox
              WHERE contrato_id=? AND status='PENDENTE'
              ORDER BY id DESC LIMIT 5";
  if ($st=$conn->prepare($sqlPend)) {
    $st->bind_param('i',$__cid); $st->execute();
    $rs=$st->get_result();
    while($r=$rs->fetch_assoc()){
      $pl = json_decode((string)$r['payload_json'], true);
      if (is_array($pl) && !empty($pl['novas_medicoes']) && is_array($pl['novas_medicoes'])) {
        foreach ($pl['novas_medicoes'] as $m) {
          $__pend_medicoes[] = [
            'data_medicao'  => $m['data_medicao'] ?? $m['data'] ?? '',
            'valor_rs'      => $m['valor_rs'] ?? $m['valor'] ?? '',
            'acumulado_rs'  => $m['acumulado_rs'] ?? $m['acumulado'] ?? '',
            'percentual'    => $m['percentual'] ?? $m['perc'] ?? '',
            'obs'           => $m['obs'] ?? $m['observacao'] ?? '',
          ];
        }
      }
    }
    $st->close();
  }
}
?>
<style>
  .coh-med-table thead th { white-space: nowrap; }
  .coh-badge-pendente { font-size:.75rem; }
</style>

<!-- LISTA DE RASCUNHOS LOCAIS (cliente) -->
<ul id="draft-list-medicoes" class="list-unstyled mb-3"></ul>

<!-- Botão + Modal -->
<button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalMedicao">+ Adicionar Medição</button>

<div class="mt-3"></div>

<!-- TABELA: Medições salvas no banco -->
<?php if (!empty($__medicoes_salvas)): ?>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle coh-med-table">
      <thead class="table-light">
        <tr>
          <th>Data</th>
          <th>Liquidado anterior</th>
          <th>Valor da medição (R$)</th>
          <th>Liquidado acumulado</th>
          <th>% Liquidado</th>
          <th class="text-muted">Origem</th>
        </tr>
      </thead>
      <tbody>
        <?php
          // Cálculo sequencial baseado no valor da medição,
          // usando o valor TOTAL do contrato (com aditivos/reajustes) como denominador
          $running_acumulado = 0.0;
        ?>
        <?php foreach ($__medicoes_salvas as $m): ?>
          <?php
            $valor_med = (float)($m['valor_rs'] ?? 0);
            $liq_ant   = $running_acumulado;
            $running_acumulado += $valor_med;
            $acumulado = $running_acumulado;

            $percentual_linha = null;
            if ($__valor_total_contrato > 0) {
              $percentual_linha = ($acumulado / $__valor_total_contrato) * 100.0;
            }

            $data_fmt = '';
            if (!empty($m['data_medicao'])) {
              $ts = strtotime($m['data_medicao']);
              $data_fmt = $ts ? date('d/m/Y', $ts) : $m['data_medicao'];
            }
          ?>
          <tr title="<?= e(trim(($m['obs'] ?? '') !== '' ? 'Obs: '.$m['obs'] : '')) ?>">
            <td><?= $data_fmt !== '' ? e($data_fmt) : '—' ?></td>
            <td><?= brl($liq_ant) ?></td>
            <td><?= brl($valor_med) ?></td>
            <td><?= brl($acumulado) ?></td>
            <td><?= ($percentual_linha !== null) ? pct($percentual_linha) : '—' ?></td>
            <td><span class="badge text-bg-success">Banco</span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php else: ?>
  <div class="text-muted small">Nenhuma medição salva no banco ainda.</div>
<?php endif; ?>

<!-- TABELA: Solicitações pendentes (ainda não aprovadas) -->
<?php if (!empty($__pend_medicoes)): ?>
  <div class="mt-3"></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle coh-med-table">
      <thead class="table-warning">
        <tr>
          <th colspan="6">
            Solicitações pendentes de aprovação
            <span class="badge text-bg-warning coh-badge-pendente">PENDENTE</span>
          </th>
        </tr>
        <tr>
          <th>Data</th>
          <th>Liquidado anterior</th>
          <th>Valor da medição (R$)</th>
          <th>Liquidado acumulado</th>
          <th>% Liquidado</th>
          <th class="text-muted">Origem</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($__pend_medicoes as $m): ?>
          <?php
            $fmtNum = function($v){
              if ($v === '' || $v === null) return null;
              $tmp = preg_replace('/[^\d,\.]/','',(string)$v);
              $tmp = str_replace('.','',$tmp);
              $tmp = str_replace(',','.',$tmp);
              return is_numeric($tmp) ? (float)$tmp : null;
            };
            $val = $fmtNum($m['valor_rs'] ?? null);
            $acu = $fmtNum($m['acumulado_rs'] ?? null);
            $per = $fmtNum($m['percentual'] ?? null);
            if ($per === null && $__valor_total_contrato > 0 && $acu !== null) {
              $per = ($acu / $__valor_total_contrato) * 100.0;
            }
          ?>
          <tr title="<?= e(trim(($m['obs'] ?? '') !== '' ? 'Obs: '.$m['obs'] : '')) ?>">
            <td><?= e(($m['data_medicao'] ?? '') ?: ($m['data'] ?? '')) ?></td>
            <td>—</td>
            <td><?= $val !== null ? brl($val) : '—' ?></td>
            <td><?= $acu !== null ? brl($acu) : '—' ?></td>
            <td><?= $per !== null ? pct($per) : '—' ?></td>
            <td><span class="badge text-bg-warning">Solicitado</span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<!-- ===== MODAL ===== -->
<div class="modal fade" id="modalMedicao" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
    <div class="modal-header">
      <h5 class="modal-title">Nova Medição</h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>

    <form method="post">
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label">Data</label>
            <input type="date" name="data_medicao" class="form-control">
          </div>

          <!-- Liquidado anterior (view) -->
          <div class="col-md-4">
            <label class="form-label">Liquidado anterior (R$)</label>
            <input type="text" class="form-control" id="med_liq_ant_view" value="<?= brl($__liquidado_anterior) ?>" readonly>
          </div>

          <div class="col-md-4">
            <label class="form-label">Valor da medição (R$)</label>
            <input type="text" name="valor_rs" class="form-control" id="med_valor_rs" placeholder="0,00">
          </div>

          <div class="col-md-12">
            <label class="form-label">Liquidado acumulado (R$)</label>
            <input type="text" name="acumulado_rs" class="form-control" id="med_acumulado_rs" placeholder="0,00" readonly>
          </div>

          <div class="col-md-12">
            <label class="form-label">% Liquidado</label>
            <input type="text" name="percentual" class="form-control" id="med_percentual" placeholder="0,00" readonly>
          </div>

          <div class="col-12">
            <label class="form-label">Observação</label>
            <textarea name="observacao" class="form-control" rows="2"></textarea>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>

        <?php if ($isSalvarDireto): ?>
          <button type="submit" class="btn btn-primary" name="action" value="salvar">Salvar</button>
        <?php else: ?>
          <button type="button" class="btn btn-primary" onclick="(function(){
            var root=document.getElementById('modalMedicao');
            var data_medicao=root.querySelector('input[name=data_medicao]')?.value||'';
            var valor_rs=root.querySelector('input[name=valor_rs]')?.value||'';
            var acumulado_rs=root.querySelector('input[name=acumulado_rs]')?.value||'';
            var percentual=root.querySelector('input[name=percentual]')?.value||'';
            var observacao=root.querySelector('textarea[name=observacao]')?.value||'';
            if(window.cohAddMedicao) window.cohAddMedicao({data_medicao,valor_rs,acumulado_rs,percentual,observacao});
            var m=bootstrap.Modal.getInstance(root); if(m)m.hide();
          })();">Salvar</button>
        <?php endif; ?>
      </div>
    </form>
  </div></div>
</div>

<!-- Cálculo: acumulado/% ao digitar -->
<script>
(function(){
  const LIQ_ANT  = <?= json_encode((float)$__liquidado_anterior) ?>;
  const VLR_TOT  = <?= json_encode((float)$__valor_total_contrato) ?>;
  function brlToFloat(str){
    if(!str) return 0;
    str = (str+'').replace(/\./g,'').replace(',', '.');
    var n = parseFloat(str);
    return isNaN(n) ? 0 : n;
  }
  function fmtBRL(n){ return (n||0).toFixed(2).replace('.',',').replace(/\B(?=(\d{3})+(?!\d))/g,'.'); }
  function fmtPCT(n){ return (n||0).toFixed(2).replace('.',','); }

  function recalc(){
    var inpValor = document.getElementById('med_valor_rs');
    var inpAcum  = document.getElementById('med_acumulado_rs');
    var inpPct   = document.getElementById('med_percentual');
    if(!inpValor || !inpAcum || !inpPct) return;

    var v  = brlToFloat(inpValor.value);
    var ac = (LIQ_ANT || 0) + (v || 0);
    var pc = VLR_TOT > 0 ? (ac / VLR_TOT) * 100.0 : 0;

    inpAcum.value = fmtBRL(ac);
    inpPct.value  = fmtPCT(pc);
  }

  document.addEventListener('input',  function(ev){ if (ev.target && ev.target.id === 'med_valor_rs') recalc(); });
  document.addEventListener('change', function(ev){ if (ev.target && ev.target.id === 'med_valor_rs') recalc(); });
  recalc();
})();
</script>
