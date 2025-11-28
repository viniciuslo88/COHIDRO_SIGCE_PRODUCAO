<?php
if (!function_exists('e')) {
  function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
}

$nivel = intval($_SESSION['nivel'] ?? ($_SESSION['role'] ?? 1));
$isSalvarDireto = ($nivel === 2 || $nivel === 5);

// Valor do contrato vindo da emop_contratos (coluna Valor_Do_Contrato)
$valor_base_contrato = 0.0;
if (isset($row) && is_array($row) && isset($row['Valor_Do_Contrato']) && $row['Valor_Do_Contrato'] !== '') {
  $raw = trim((string)$row['Valor_Do_Contrato']);

  if ($raw !== '') {
    if (strpos($raw, ',') !== false) {
      // Formato brasileiro: 12.345,67
      $raw = str_replace('.', '', $raw);   // remove milhares
      $raw = str_replace(',', '.', $raw);  // vírgula -> ponto
    } else {
      // Formato "padrão" MySQL: 12345.67 ou inteiro
      $raw = str_replace(',', '.', $raw);  // só garante
    }
    $valor_base_contrato = (float)$raw;
  }
}

// Campos hidden compartilhados (medição, aditivo, reajuste)
if (!defined('COH_DRAFT_INPUTS')) {
  define('COH_DRAFT_INPUTS', true);
  echo '<input type="hidden" name="novas_medicoes_json"   id="novas_medicoes_json"   value="">' . PHP_EOL;
  echo '<input type="hidden" name="novos_aditivos_json"   id="novos_aditivos_json"   value="">' . PHP_EOL;
  echo '<input type="hidden" name="novos_reajustes_json"  id="novos_reajustes_json"  value="">' . PHP_EOL;
}

// Script de rascunho global (medições + aditivos + reajustes)
// OBS: se outro partial já tiver definido, este bloco não roda de novo.
if (!defined('COH_DRAFT_JS')) {
  define('COH_DRAFT_JS', true);
  ?>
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
      li.innerHTML =
        '<div><strong>'+(item._label||'Item')+'</strong>'+
        '<div class="small text-secondary">'+(item._desc||'')+'</div></div>'+
        '<button type="button" class="btn btn-sm btn-outline-danger ms-2" data-remove="'+idx+'">Excluir</button>';
      li.querySelector('button[data-remove]').addEventListener('click', function(ev){
        ev.preventDefault(); ev.stopPropagation();
        arr.splice(idx,1); cohSetHiddenDraft(); cohRenderDraft(listId, arr);
      });
      ul.appendChild(li);
    });
  }

  // Medição
  window.cohAddMedicao = function(p){
    var l='Medição de '+(p.data_medicao||''),
        d='Valor: '+(p.valor_rs||'')+' · Percentual: '+(p.percentual||'');
    COH.draft.medicoes.push(Object.assign({_label:l,_desc:d}, p));
    cohSetHiddenDraft();
    cohRenderDraft('draft-list-medicoes', COH.draft.medicoes);
  };

  // Aditivo
  window.cohAddAditivo = function(p){
    var l='Aditivo '+(p.numero_aditivo||'')+' '+((p.tipo&&('('+p.tipo+')'))||''),
        d='Data: '+(p.data||'')+' · Valor: '+(p.valor_aditivo_total||'');
    COH.draft.aditivos.push(Object.assign({_label:l,_desc:d}, p));
    cohSetHiddenDraft();
    cohRenderDraft('draft-list-aditivos', COH.draft.aditivos);
  };

  // Reajuste
  window.cohAddReajuste = function(p){
    var l='Reajuste '+(p.indice||''),
        d='Percentual: '+(p.percentual||'')+' · Data-base: '+(p.data_base||'');
    COH.draft.reajustes.push(Object.assign({_label:l,_desc:d}, p));
    cohSetHiddenDraft();
    cohRenderDraft('draft-list-reajustes', COH.draft.reajustes);
  };

  document.addEventListener('submit', function(ev){
    var f=ev.target; if(!f||!f.tagName||f.tagName.toLowerCase()!=='form') return;
    cohSetHiddenDraft();
  }, true);
  </script>
  <?php
}

// =========================
// BUSCA ADITIVOS SALVOS NO BANCO (emop_aditivos)
// =========================
require_once __DIR__ . '/../php/aditivos_lib.php';

$__cid = (int)($id ?? ($row['id'] ?? 0));
$__aditivos_salvos = [];

if ($__cid > 0) {
  coh_ensure_aditivos_schema($conn);
  $sqlAd = "SELECT id, contrato_id, valor_aditivo_total, novo_prazo, valor_total_apos_aditivo, created_at
            FROM emop_aditivos
            WHERE contrato_id = ?
            ORDER BY created_at ASC, id ASC";
  if ($st = $conn->prepare($sqlAd)) {
    $st->bind_param('i', $__cid);
    $st->execute();
    $rs = $st->get_result();
    $prev_acum = 0.0;
    while ($r = $rs->fetch_assoc()) {
      $valor      = ($r['valor_aditivo_total']      !== null ? (float)$r['valor_aditivo_total']      : 0.0);
      $acum_total = ($r['valor_total_apos_aditivo'] !== null ? (float)$r['valor_total_apos_aditivo'] : $prev_acum + $valor);
      $__aditivos_salvos[] = [
        'created_at'               => $r['created_at'],
        'novo_prazo'               => $r['novo_prazo'],
        'valor_aditivo_total'      => $valor,
        'valor_total_apos_aditivo' => $acum_total,
        'aditivo_anterior'         => $prev_acum,
      ];
      $prev_acum = $acum_total;
    }
    $st->close();
  }
}

// helpers visuais
if (!function_exists('coh_brl')) {
  function coh_brl($n){ return 'R$ '.number_format((float)$n, 2, ',', '.'); }
}
?>

<ul id="draft-list-aditivos" class="list-unstyled mb-3"></ul>

<button type="button" class="btn btn-outline-primary mb-3" data-bs-toggle="modal" data-bs-target="#modalAditivo">
  + Adicionar Aditivo
</button>

<!-- TABELA: Aditivos salvos no banco -->
<?php if (!empty($__aditivos_salvos)): ?>
  <div class="table-responsive mb-2">
    <table class="table table-sm table-hover align-middle">
      <thead class="table-light">
        <tr>
          <th>Data</th>
          <th>Aditivo anterior (R$)</th>
          <th>Valor do aditivo (R$)</th>
          <th>Aditivo acumulado (R$)</th>
          <th>Novo prazo (dias)</th>
          <th class="text-muted">Origem</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($__aditivos_salvos as $a): ?>
          <tr>
            <td><?= $a['created_at'] ? e(date('d/m/Y', strtotime($a['created_at']))) : '—' ?></td>
            <td><?= coh_brl($a['aditivo_anterior'] ?? 0) ?></td>
            <td><?= coh_brl($a['valor_aditivo_total'] ?? 0) ?></td>
            <td><?= coh_brl($a['valor_total_apos_aditivo'] ?? 0) ?></td>
            <td><?= $a['novo_prazo'] !== null ? e($a['novo_prazo']) : '—' ?></td>
            <td><span class="badge text-bg-success">Banco</span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php else: ?>
  <div class="text-muted small mb-2">Nenhum aditivo salvo no banco ainda.</div>
<?php endif; ?>

<!-- guarda o valor base do contrato para o JS -->
<input type="hidden" id="valor_base_contrato" value="<?= e($valor_base_contrato) ?>">

<!-- MODAL ADITIVO (mantido com rascunho) -->
<div class="modal fade" id="modalAditivo" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
    <div class="modal-header">
      <h5 class="modal-title">Novo Aditivo</h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>

    <form method="post">
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label">Número do Aditivo</label>
            <input type="text" name="numero_aditivo" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">Data</label>
            <input type="date" name="data" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">Tipo</label>
            <select name="tipo" class="form-select">
              <option value="">Selecione...</option>
              <option value="prazo">Prazo</option>
              <option value="valor">Valor</option>
              <option value="objeto">Objeto</option>
              <option value="outros">Outros</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">Valor do Aditivo (R$)</label>
            <input type="text" name="valor_aditivo_total" class="form-control" placeholder="0,00">
          </div>
          <div class="col-md-6">
            <label class="form-label">Valor Total após Aditivo (R$)</label>
            <input type="text" name="valor_total_apos_aditivo" class="form-control" placeholder="0,00">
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
            var root=document.getElementById('modalAditivo');
            var numero_aditivo=root.querySelector('input[name=numero_aditivo]')?.value||'';
            var data=root.querySelector('input[name=data]')?.value||'';
            var tipo=root.querySelector('select[name=tipo]')?.value||'';
            var valor_aditivo_total=root.querySelector('input[name=valor_aditivo_total]')?.value||'';
            var valor_total_apos_aditivo=root.querySelector('input[name=valor_total_apos_aditivo]')?.value||'';
            var observacao=root.querySelector('textarea[name=observacao]')?.value||'';
            if(window.cohAddAditivo) window.cohAddAditivo({
              numero_aditivo, data, tipo,
              valor_aditivo_total, valor_total_apos_aditivo,
              observacao
            });
            var m=bootstrap.Modal.getInstance(root); if(m)m.hide();
          })();">Salvar</button>
        <?php endif; ?>
      </div>
    </form>
  </div></div>
</div>

<script>
// cálculo automático do "Valor Total após Aditivo (R$)"
document.addEventListener('DOMContentLoaded', function(){
  var modal = document.getElementById('modalAditivo');
  if (!modal) return;

  var baseInput = document.getElementById('valor_base_contrato');

  // parse só para o que o usuário digita (BRL)
  function parseBRL(str){
    if (!str) return 0;
    str = String(str).trim();
    // remove pontos de milhar e troca vírgula por ponto
    str = str.replace(/\./g, '').replace(',', '.');
    var n = parseFloat(str);
    return isNaN(n) ? 0 : n;
  }

  function formatBRL(n){
    try {
      return n.toLocaleString('pt-BR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    } catch(e){
      return (Math.round(n*100)/100).toString().replace('.', ',');
    }
  }

  // aqui NÃO usamos parseBRL pra não "explodir" 12345.67 -> 1234567
  var valorBaseContrato = 0;
  if (baseInput && baseInput.value !== '') {
    valorBaseContrato = parseFloat(String(baseInput.value).replace(',', '.')) || 0;
  }

  var inpValor = modal.querySelector('input[name=valor_aditivo_total]');
  var inpTotal = modal.querySelector('input[name=valor_total_apos_aditivo]');
  if (!inpValor || !inpTotal) return;

  function atualizarTotal(){
    var vAd   = parseBRL(inpValor.value); // só o aditivo digitado passa por parseBRL
    var total = valorBaseContrato + vAd;
    inpTotal.value = formatBRL(total);
  }

  // quando abrir o modal, já preenche com o valor do contrato
  modal.addEventListener('shown.bs.modal', function(){
    inpTotal.value = formatBRL(valorBaseContrato);
    atualizarTotal();
  });

  // sempre que mexer no valor do aditivo, recalcula
  ['input','keyup','change','blur'].forEach(function(evt){
    inpValor.addEventListener(evt, atualizarTotal);
  });
});
</script>
