<?php

/** Cobrança de chamados: parados há mais de N dias, com quem estão e o PDF para cobrar as áreas. */

use GlpiPlugin\Datacenter360\Access;
use GlpiPlugin\Datacenter360\Cobranca;
use GlpiPlugin\Datacenter360\CobrancaPdf;
use GlpiPlugin\Datacenter360\Drawer;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Ui;

Menu::guard();
$self = Menu::url('/front/cobranca.php');

$set = Cobranca::settings();

// PDF já gerado pela rotina automática
if (isset($_GET['hist'])) {
    $row = $DB->request(['FROM' => Cobranca::HISTORY, 'WHERE' => ['id' => (int) $_GET['hist']]])->current();
    $file = $row ? Cobranca::dir() . '/' . basename($row['filename']) : '';
    if (!$row || !is_file($file)) {
        throw new \Glpi\Exception\Http\NotFoundHttpException();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename($file) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    return;
}

$period = (string) ($_GET['period'] ?? $set['period']);
$f = [
    'period' => isset(Cobranca::PERIODS[$period]) ? $period : $set['period'],
    'only'   => ($_GET['only'] ?? 'stale') === 'all' ? 'all' : 'stale',
    'client' => (string) ($_GET['client'] ?? ''),
    'area'   => (string) ($_GET['area'] ?? ''),
    'ticket' => (int) ($_GET['ticket'] ?? 0),
];

$error = '';
$data = ['at' => time(), 'days' => $set['days'], 'tickets' => []];
try {
    $data = Cobranca::tickets(isset($_GET['refresh']));
} catch (\Throwable $e) {
    $error = $e->getMessage();
    error_log('[NOC360] cobrança: ' . $error);
}
$list = Cobranca::filter($data['tickets'], $f);

if (isset($_GET['pdf']) && $error === '') {
    $who = getUserName(Session::getLoginUserID());
    $pdf = CobrancaPdf::build($list, ['days' => $data['days'], 'period' => $f['ticket'] ? 'all' : $f['period'], 'who' => 'Emitido por ' . $who, 'at' => $data['at'],
        'all' => $f['ticket'] ? [] : Cobranca::filter($data['tickets'], ['only' => 'all'] + $f), 'full' => !empty($_GET['full']), 'single' => $f['ticket'] > 0]);
    $name = 'cobranca-chamados-' . ($f['ticket'] ?: date('Ymd-Hi')) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    return;
}

$qs = fn (array $extra = []) => $self . '?' . http_build_query(array_filter(array_merge($f, $extra), fn ($v) => $v !== '' && $v !== 0));
$dt = fn (?int $ts) => Cobranca::dt($ts);

/** Ficha do chamado mostrada na gaveta. */
$ficha = function (array $t) use ($dt, $qs): string {
    $row = fn (string $k, string $v) => "<div class='d-flex justify-content-between gap-3 py-1 border-bottom'><span class='text-secondary small'>" . Ui::e($k) . "</span><span class='text-end'>" . Ui::e($v) . '</span></div>';
    $h = "<div class='d-flex gap-2 flex-wrap mb-3'><a class='btn btn-primary' href='" . Ui::e($t['url']) . "' target='_blank' rel='noopener'><i class='ti ti-external-link me-1'></i>Abrir no GLPI</a>"
        . "<a class='btn btn-outline-primary' href='" . Ui::e($qs(['ticket' => $t['id'], 'pdf' => 1])) . "'><i class='ti ti-file-type-pdf me-1'></i>PDF deste chamado</a></div>";
    $h .= "<div class='fw-bold mb-2'>" . Ui::e($t['title']) . '</div>';
    $h .= $row('Cliente', $t['client'])
        . $row('Com quem está', $t['holder'])
        . $row('Desde quando', $t['since']['text'])
        . $row('Status', $t['status'] . ($t['waiting_since'] ? ' desde ' . $dt($t['waiting_since']) : ''))
        . $row('Prioridade / tipo', $t['priority'] . ' / ' . $t['type'])
        . $row('Aberto em', $dt($t['opened']) . ' · há ' . $t['age_days'] . ' dia(s)')
        . $row('Última interação', $dt($t['last_ts']) . ' · há ' . $t['idle_days'] . ' dia(s)' . ($t['last'] ? ' · ' . $t['last']['author'] : ' · nenhuma desde a abertura'))
        . $row('Última atualização', $dt($t['updated']) . ($t['updated_by'] !== '' ? ' · ' . $t['updated_by'] : ''))
        . $row('Prazo de solução (SLA)', $t['due'] ? $dt($t['due']) . ($t['late'] ? ' · vencido' : '') : 'Sem SLA')
        . $row('Solicitante', implode(', ', $t['requesters']) ?: '—')
        . $row('Observadores', implode(', ', $t['observers']) ?: '—')
        . $row('Categoria', $t['category'] ?: '—')
        . $row('Entidade', $t['entity']);
    $h .= Drawer::section('Descrição') . "<div style='white-space:pre-line;overflow-wrap:anywhere'>" . Ui::e($t['description'] ?: '—') . '</div>';
    $h .= Drawer::section('Interações (' . count($t['events']) . ')');
    foreach (array_reverse($t['events']) as $e) {
        $h .= "<div class='noc-dr-item' style='--oc:#3b82f6'><div class='m'>" . Ui::e($e['kind'] . ' · ' . $dt($e['ts']) . ' · ' . $e['author'] . ($e['private'] ? ' · privado' : ''))
            . "</div><div style='white-space:pre-line;overflow-wrap:anywhere'>" . Ui::e($e['text']) . '</div></div>';
    }
    if (!$t['events']) {
        $h .= "<div class='text-secondary'>Nenhum acompanhamento, tarefa ou solução desde a abertura.</div>";
    }
    return $h;
};
foreach ($list as $t) {
    Drawer::add('t' . $t['id'], 'Chamado ' . $t['id'], 'ti-ticket', $t['stale'] ? '#ef4444' : '#3b82f6', $ficha($t));
}

// Indicadores: sempre sobre o filtro atual
$items = fn (array $set) => array_map(fn ($t) => [$t['id'] . ' · ' . $t['title'], $t['holder'] . ' · parado há ' . $t['idle_days'] . ' dia(s)', '', $t['url'], $t['stale'] ? '#ef4444' : '#3b82f6'], array_values($set));
$late = array_filter($list, fn ($t) => $t['late']);
$pend = array_filter($list, fn ($t) => $t['status_id'] === 4);
$none = array_filter($list, fn ($t) => !$t['events']);
Drawer::add('k-all', 'Chamados no filtro', 'ti-ticket', '#3b82f6', Drawer::list($items($list)));
Drawer::add('k-late', 'Com SLA vencido', 'ti-hourglass-empty', '#ef4444', Drawer::list($items($late)));
Drawer::add('k-pend', 'Pendentes', 'ti-player-pause', '#f59e0b', Drawer::list($items($pend)));
Drawer::add('k-none', 'Sem nenhuma interação', 'ti-message-off', '#a855f7', Drawer::list($items($none)));

Menu::header('Cobrança de chamados', 'cobranca');
echo "<div class='noc-dash'>";
echo Ui::title('Cobrança de chamados', 'Sem interação (acompanhamento, tarefa ou solução) há mais de ' . $data['days'] . ' dia(s) · posição de ' . $dt($data['at']),
    (Access::canConfigure() ? Ui::button('Configurar', Menu::url('/front/equipe.php') . '#cobranca', 'ti-settings', 'btn-outline-secondary') : '')
    . Ui::button('Atualizar', $qs(['refresh' => 1]), 'ti-refresh', 'btn-outline-secondary') . ($error === '' ? Ui::button('PDF detalhado', $qs(['pdf' => 1, 'full' => 1]), 'ti-files', 'btn-outline-secondary') . Ui::button('Gerar PDF de cobrança', $qs(['pdf' => 1]), 'ti-file-type-pdf') : ''));
if ($error !== '') {
    echo Ui::flash('Não foi possível ler os chamados: ' . $error, 'danger');
}
if (Access::canConfigure() && $set['auto'] && !Cobranca::recipients()) {
    echo "<div class='noc-todo'><b>Ninguém será avisado quando o PDF for gerado:</b> ligue os analistas aos usuários do GLPI em Configurações.</div>";
}

echo "<div class='noc-kpis'>"
    . Ui::kpi($f['only'] === 'stale' ? 'Parados para cobrar' : 'Em aberto', (string) count($list), Cobranca::PERIODS[$f['period']], '#ef4444', 'k-all')
    . Ui::kpi('Maior tempo parado', ($list ? max(array_column($list, 'idle_days')) : 0) . ' d', 'sem interação', '#f97316')
    . Ui::kpi('SLA vencido', (string) count($late), 'no filtro', '#ef4444', 'k-late')
    . Ui::kpi('Pendentes', (string) count($pend), 'aguardando retorno', '#f59e0b', 'k-pend')
    . Ui::kpi('Sem nenhuma interação', (string) count($none), 'desde a abertura', '#a855f7', 'k-none') . '</div>';

$clients = $areas = [];
foreach ($data['tickets'] as $t) {
    $clients[$t['client']] = $t['client'];
    $areas[$t['area']] = $t['area'];
}
ksort($clients);
ksort($areas);
echo "<form method='get' class='card card-body mb-3' action='" . Ui::e($self) . "'><div class='noc-filters'>"
    . Ui::filter('Abertura do chamado', Ui::select('period', Cobranca::PERIODS, $f['period']))
    . Ui::filter('Mostrar', Ui::select('only', ['stale' => 'Só os parados', 'all' => 'Todos em aberto'], $f['only']))
    . Ui::filter('Cliente', Ui::select('client', $clients, $f['client'], '', 'Todos'))
    . Ui::filter('Área ou responsável', Ui::select('area', $areas, $f['area'], '', 'Todos'))
    . "<div><button class='btn btn-primary'><i class='ti ti-search me-1'></i>Filtrar</button></div></div></form>";

$groups = [];
$palette = ['#ef4444', '#f97316', '#a855f7', '#0ea5e9', '#14b8a6', '#ec4899', '#84cc16', '#eab308'];
foreach ($list as $t) {
    $groups[$t['area']] ??= ['title' => $t['area'], 'color' => $palette[count($groups) % count($palette)], 'rows' => []];
    $color = [1 => '#3b82f6', 2 => '#14b8a6', 3 => '#8b5cf6', 4 => '#f59e0b'][$t['status_id']] ?? '#94a3b8';
    $groups[$t['area']]['rows'][] = [
        'name' => $t['id'] . ' · ' . $t['title'], 'sub' => $t['client'] . ' · ' . $t['category'], 'url' => $t['url'], 'drawer' => 't' . $t['id'], 'late' => $t['stale'],
        'cells' => [
            [Ui::avatar($t['techs'][0] ?? ($t['groups'][0] ?? '')), ''],
            [Ui::stCell($t['status'], $color), 'noc-cell-st'],
            [Ui::e($dt($t['opened'])), 'noc-cell-val'],
            [Ui::e($dt($t['last_ts'])), 'noc-cell-val'],
            [$t['idle_days'] . ' d', 'noc-cell-dl' . ($t['stale'] ? ' late' : '')],
            ["<button type='button' class='btn btn-sm btn-outline-primary' data-drawer='t" . $t['id'] . "'><i class='ti ti-list-details me-1'></i>Detalhes</button>", ''],
        ],
    ];
}
echo Ui::mainTable([['Com', '64px'], ['Status', '140px'], ['Aberto em', '140px'], ['Última interação', '140px'], ['Parado', '80px'], ['', '110px']], array_values($groups),
    $error !== '' ? 'Sem dados.' : 'Nenhum chamado neste filtro.');

$hist = Cobranca::history();
echo "<div class='card mt-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-history me-2'></i>PDFs gerados automaticamente</h3></div>";
if ($hist) {
    echo "<div class='table-responsive'><table class='table table-hover card-table'><thead><tr><th>Gerado em</th><th>Chamados</th><th>Novos</th><th>Prazo</th><th></th></tr></thead><tbody>";
    foreach ($hist as $h) {
        echo '<tr><td>' . Ui::e($dt(strtotime($h['date_creation']))) . '</td><td>' . (int) $h['total'] . '</td><td>' . (int) $h['new_count'] . '</td><td>' . (int) $h['days'] . " dia(s)</td><td class='text-end'><a class='btn btn-sm btn-outline-primary' target='_blank' href='"
            . Ui::e($self . '?hist=' . (int) $h['id']) . "'><i class='ti ti-file-type-pdf me-1'></i>Abrir</a></td></tr>";
    }
    echo '</tbody></table></div>';
} else {
    echo "<div class='card-body text-secondary'>Nenhum ainda. Um PDF é gerado sempre que um chamado passa do prazo sem interação.</div>";
}
echo '</div></div>';
Menu::footer();
