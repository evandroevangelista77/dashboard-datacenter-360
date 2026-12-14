<?php

use GlpiPlugin\Datacenter360\Equipe;
use GlpiPlugin\Datacenter360\Escala;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Plantao;
use GlpiPlugin\Datacenter360\Ui;

/**
 * Passagem de turno: carrega os alertas do Zabbix e os chamados abertos do painel (api.php?action=alertas),
 * traz o checklist padrão de NOC e gera o arquivo (HTML para guardar ou imprimir/PDF).
 */
Menu::guard();

$esc = Escala::at();
$out = $esc['analysts_id'] ? Equipe::name($esc['analysts_id']) : '';
$nx = Escala::at(new DateTimeImmutable($esc['until']));
$in = $nx['analysts_id'] ? Equipe::name($nx['analysts_id']) : '';
$shiftName = Escala::SHIFTS[$esc['shift']][0];
$pl = Plantao::at();
$plantonista = ($pl['active'] && $pl['row']) ? $pl['row']['person'] : '';

$check = [
    'Monitoramento' => [
        'Zabbix acessível e coletando (sem host "indisponível" novo)',
        'Alertas Desastre e Alta revisados, reconhecidos (ACK) ou escalados',
        'Problemas repetitivos ou ruído anotados para o próximo turno',
        'Temperatura e umidade do datacenter dentro do limite',
    ],
    'Infraestrutura' => [
        'Links, WAN e VPN operando',
        'Backup da noite concluído sem erro',
        'Energia, nobreak e ar-condicionado sem alarme',
        'Servidores e storages críticos sem alerta de disco, CPU ou memória',
        'Teste do ramal realizado (chamada interna e externa completando)',
        'Teste do 0800 realizado (atende e completa a ligação)',
    ],
    'Chamados' => [
        'Chamados abertos revisados (fila e responsáveis definidos)',
        'SLA vencido ou prestes a vencer tratado ou repassado',
        'Chamados pendentes de terceiros ou cliente anotados',
        'Registros dos atendimentos atualizados no GLPI',
    ],
    'Mudanças e comunicação' => [
        'Janelas de mudança e manutenções programadas informadas',
        'Incidentes em andamento comunicados à gestão e aos clientes',
        'Plantonista e contatos de escalonamento confirmados',
        'Pendências e observações repassadas ao analista que assume',
    ],
];

Menu::header('Passagem de turno', 'painel');
$api = Menu::DASHBOARD_URL . 'api.php?action=alertas&nocache=1';
?>
<div class="noc-dash noc-pass" id="noc-pass" data-user="<?= Ui::e((string) (function_exists('getUserName') ? getUserName((int) Session::getLoginUserID()) : '')) ?>" data-logo="<?= base64_encode((string) @file_get_contents(dirname(__DIR__) . '/public/img/oak-tree.png')) ?>" data-api="<?= Ui::e($api) ?>" data-amb="<?= Ui::e(Menu::DASHBOARD_URL . 'api.php?action=ambiente&hours=12&nocache=1') ?>">
  <?= Ui::title('Passagem de turno', 'Alertas e chamados em aberto do painel, checklist e observações para quem assume.', '<button type="button" class="btn btn-outline-secondary" id="pass-reload"><i class="ti ti-refresh me-1"></i>Recarregar do painel</button> <button type="button" class="btn btn-outline-secondary" id="pass-print"><i class="ti ti-printer me-1"></i>Imprimir / PDF</button> <button type="button" class="btn btn-primary" id="pass-save"><i class="ti ti-download me-1"></i>Gerar arquivo</button>') ?>

  <div class="card mb-3"><div class="card-body"><div class="row g-3">
    <?= Ui::field('Turno que encerra', Ui::input('p_shift', 'Turno ' . mb_strtolower($shiftName) . ' · ' . date('d/m/Y H:i'), 'text', 'class="form-control" id="p_shift"'), 'col-md-4') ?>
    <?= Ui::field('Analista que entrega', Ui::input('p_out', $out, 'text', 'class="form-control" id="p_out"'), 'col-md-4') ?>
    <?= Ui::field('Analista que assume', Ui::input('p_in', $in, 'text', 'class="form-control" id="p_in"'), 'col-md-4') ?>
    <?= Ui::field('Plantonista', Ui::input('p_pl', $plantonista, 'text', 'class="form-control" id="p_pl"'), 'col-md-4') ?>
  </div></div></div>

  <div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-temperature me-1"></i>Temperatura do datacenter · últimas 12 horas <span class="text-secondary small ms-2" id="amb-sub"></span></h3></div>
    <div class="card-body"><div id="amb-chart" class="text-secondary">Carregando…</div><div class="d-flex flex-wrap gap-4 mt-2 small" id="amb-stats"></div></div></div>

  <div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-ticket me-1"></i>Chamados abertos <span class="badge bg-secondary-lt" id="n-tickets">…</span></h3></div>
    <div class="table-responsive"><table class="table table-vcenter card-table" id="t-tickets"><thead><tr><th>#</th><th>Chamado</th><th>Cliente</th><th>Status</th><th>Aberto em</th><th>Prazo (SLA)</th></tr></thead><tbody><tr><td colspan="6" class="text-secondary">Carregando…</td></tr></tbody></table></div></div>

  <div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-alert-triangle me-1"></i>Alertas do Zabbix em aberto <span class="badge bg-secondary-lt" id="n-alerts">…</span></h3></div>
    <div class="card-body border-bottom py-2"><div class="d-flex flex-wrap align-items-center gap-3 mb-2" id="sev-box"><span class="form-label small mb-0">Severidades na passagem:</span>
      <?php foreach ([5 => ['Desastre', '#dc2626'], 4 => ['Alta', '#ea580c'], 3 => ['Média', '#d97706'], 2 => ['Atenção', '#ca8a04'], 1 => ['Informação', '#2563eb']] as $n => [$lbl, $col]) : ?>
        <label class="form-check form-check-inline m-0"><input type="checkbox" class="form-check-input sev-chk" value="<?= $n ?>" checked><span class="form-check-label" style="color:<?= $col ?>;font-weight:600"><?= Ui::e($lbl) ?> <small class="text-secondary" data-sevn="<?= $n ?>"></small></span></label>
      <?php endforeach; ?></div>
      <div class="row g-2 align-items-end">
      <div class="col-md-5"><label class="form-label small mb-1">Expurgar clientes / grupos / hosts (parte do nome)</label>
        <div class="input-group"><input type="text" class="form-control" id="ex-term" placeholder="Ex.: Hospital Yes, AGU, CTLWF"><button type="button" class="btn btn-outline-secondary" id="ex-add"><i class="ti ti-filter-off me-1"></i>Ocultar</button></div></div>
      <div class="col-md-7"><div class="d-flex flex-wrap gap-1 align-items-center" id="ex-chips"></div><div class="text-secondary small" id="ex-info"></div></div>
    </div></div>
    <div class="table-responsive"><table class="table table-vcenter card-table" id="t-alerts"><thead><tr><th>Severidade</th><th>Cliente / grupo</th><th>Host</th><th>Problema</th><th>Desde</th><th>Situação</th></tr></thead><tbody><tr><td colspan="6" class="text-secondary">Carregando…</td></tr></tbody></table></div></div>

  <div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-checklist me-1"></i>Checklist de passagem</h3></div>
    <div class="card-body"><div class="row g-3">
    <?php foreach ($check as $group => $items) : ?>
      <div class="col-md-6"><div class="fw-bold mb-1"><?= Ui::e($group) ?></div>
      <?php foreach ($items as $i => $t) : ?>
        <label class="form-check d-block"><input type="checkbox" class="form-check-input pass-chk"><span class="form-check-label"><?= Ui::e($t) ?></span></label>
      <?php endforeach; ?></div>
    <?php endforeach; ?>
    </div></div></div>

  <div class="card mb-3"><div class="card-header"><h3 class="card-title"><i class="ti ti-notes me-1"></i>Observações e pendências para o próximo turno</h3></div>
    <div class="card-body"><textarea class="form-control" id="p_obs" rows="5" placeholder="Incidentes em andamento, combinados com clientes, manutenções, o que ficou por fazer…"></textarea>
      <div class="mt-3"><label class="form-label small mb-1"><i class="ti ti-paperclip me-1"></i>Anexos (prints, planilhas, PDFs…) <span class="text-secondary">· até 5 MB cada, 15 MB no total</span></label>
        <div class="d-flex flex-wrap gap-2 align-items-center"><input type="file" class="form-control" id="p_files" multiple style="max-width:420px"><span class="text-secondary small" id="p_files_info"></span></div>
        <div class="d-flex flex-wrap gap-2 mt-2" id="p_files_list"></div>
        <div class="text-secondary small mt-1">Os anexos ficam só neste arquivo gerado; não são enviados ao servidor. Imagens aparecem no corpo da passagem e os demais arquivos vão embutidos para baixar.</div></div></div></div>
</div>
<script src="<?= Ui::e(Menu::url('/js/passagem.js')) ?>?v=<?= time() ?>"></script>
<?php
Menu::footer();
