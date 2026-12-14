<?php

use GlpiPlugin\Datacenter360\Access;
use GlpiPlugin\Datacenter360\Agora;
use GlpiPlugin\Datacenter360\Drawer;
use GlpiPlugin\Datacenter360\Equipe;
use GlpiPlugin\Datacenter360\Ferias;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Ui;

Menu::guard();
$self = Menu::url('/front/ferias.php');
$me = Access::myAnalyst();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $go = $self;
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'request') {
            $id = Ferias::create([
                'analysts_id' => (int) ($_POST['analysts_id'] ?? 0),
                'date_begin'  => Ui::parseDate($_POST['date_begin'] ?? ''),
                'date_end'    => Ui::parseDate($_POST['date_end'] ?? ''),
                'comment'     => $_POST['comment'] ?? '',
            ]);
            Session::addMessageAfterRedirect('Pedido de férias registrado. Agora ele aguarda a aprovação da coordenação.', false, INFO);
            $go = $self . '?id=' . $id;
        } elseif (in_array($action, ['approve', 'reject', 'cancel'], true)) {
            $id = (int) ($_POST['id'] ?? 0);
            Session::addMessageAfterRedirect(Ferias::transition($id, $action, (string) ($_POST['comment'] ?? '')), false, INFO);
            $go = $self . '?id=' . $id;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
        if (!empty($_POST['id'])) {
            $go = $self . '?id=' . (int) $_POST['id'];
        }
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

Menu::header('Férias da equipe', 'ferias');
$year = (int) ($_GET['year'] ?? date('Y'));
$fSt = (string) ($_GET['st'] ?? '');
$fWho = (int) ($_GET['who'] ?? 0);
$people = Equipe::all();
$canEdit = Access::canUpdate();
$canApprove = Access::canApprove();
$closeForm = function (): string {
    ob_start();
    Ui::closeForm();
    return (string) ob_get_clean();
};

echo "<div class='noc-dash'>";
echo Ui::title('Férias da equipe', 'Peça e acompanhe as férias do NOC. Ao aprovar, a escala do período é refeita com o analista de cobertura e a equipe vê tudo no calendário.',
    Ui::button('Escala do NOC', Menu::url('/front/escala.php'), 'ti-calendar-time', 'btn-outline-secondary'));
echo Agora::strip();

// ---- pedido aberto (detalhe e decisão)
$openId = (int) ($_GET['id'] ?? 0);
if ($openId && ($f = Ferias::get($openId))) {
    $st = Ferias::STATUSES[(int) $f['status']];
    $chk = Ferias::check((int) $f['analysts_id'], $f['date_begin'], $f['date_end'], $openId);
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-beach me-2'></i>Pedido #$openId · " . Ui::e(Equipe::name((int) $f['analysts_id'])) . '</h3><div class="card-actions">'
        . Ui::badge($st[0], $st[1], $st[2]) . "</div></div><div class='card-body'><div class='row g-3'>"
        . Ui::field('Período', '<div class="fw-bold">' . Ui::e(Ui::period($f['date_begin'], $f['date_end'])) . ' · ' . (int) $f['days'] . ' dias</div>', 'col-md-4')
        . Ui::field('Pedido por', '<div>' . Ui::e(Ui::userName((int) $f['users_id_request'])) . ' em ' . Ui::e(Ui::date($f['date_creation'])) . '</div>', 'col-md-4')
        . Ui::field('Observação', '<div>' . Ui::e($f['comment'] ?: '—') . '</div>', 'col-md-4');
    if ((int) $f['status'] !== Ferias::PENDING && $f['decided_at']) {
        echo Ui::field('Decisão', '<div>' . Ui::e(Ui::userName((int) $f['users_id_decider'])) . ' em ' . Ui::e(Ui::date($f['decided_at'])) . ($f['decision_comment'] ? ' · “' . Ui::e($f['decision_comment']) . '”' : '') . '</div>', 'col-12');
    }
    echo '</div>';
    if ((int) $f['status'] === Ferias::PENDING || (int) $f['status'] === Ferias::APPROVED) {
        $w = [];
        if ($chk['names']) {
            $w[] = '<b>Colegas de férias no mesmo período:</b> ' . Ui::e(implode(', ', $chk['names'])) . '.';
        }
        if ($chk['low']) {
            $w[] = '<b>Equipe abaixo do mínimo de ' . (int) Equipe::setting('min_staff') . ' analistas em:</b> ' . Ui::e(implode(', ', array_slice($chk['low'], 0, 12))) . (count($chk['low']) > 12 ? '…' : '') . '.';
        }
        if ($chk['affected']) {
            $w[] = $chk['affected'] . ' turno(s) da escala deste analista ' . ((int) $f['status'] === Ferias::APPROVED ? 'foram cobertos' : 'serão cobertos pelo analista de cobertura') . '.';
        }
        foreach ($w as $x) {
            echo "<div class='alert alert-warning mt-3 mb-0'><div><i class='ti ti-alert-triangle me-1'></i>$x</div></div>";
        }
    }
    $mineOnly = $me && (int) $me['id'] === (int) $f['analysts_id'] && !$canEdit;
    if ((int) $f['status'] === Ferias::PENDING && $canApprove && !$mineOnly) {
        echo "<form method='post' action='" . Ui::e($self) . "' class='mt-3'><input type='hidden' name='id' value='$openId'><textarea class='form-control mb-2' rows='2' name='comment' placeholder='Comentário (obrigatório para reprovar)'></textarea>"
            . "<div class='d-flex gap-2'><button class='btn btn-success' name='action' value='approve'><i class='ti ti-check me-1'></i>Aprovar</button>"
            . "<button class='btn btn-outline-danger' name='action' value='reject'><i class='ti ti-x me-1'></i>Reprovar</button></div>" . $closeForm();
    } elseif ((int) $f['status'] === Ferias::PENDING) {
        echo "<div class='text-secondary small mt-3'><i class='ti ti-hourglass me-1'></i>Aguardando a aprovação da coordenação do NOC.</div>";
    }
    if (in_array((int) $f['status'], [Ferias::PENDING, Ferias::APPROVED], true) && (Access::canUpdate() || ($me && (int) $me['id'] === (int) $f['analysts_id']))) {
        echo "<form method='post' action='" . Ui::e($self) . "' class='mt-3'><input type='hidden' name='id' value='$openId'><button class='btn btn-sm btn-ghost-secondary' name='action' value='cancel' data-confirm='Cancelar este pedido de férias?'>"
            . "<i class='ti ti-ban me-1'></i>Cancelar pedido</button>" . $closeForm();
    }
    echo '</div></div>';
}

// ---- indicadores
$all = Ferias::between("$year-01-01", "$year-12-31", null);
$today = date('Y-m-d');
$by = fn (array $rows, callable $f) => array_values(array_filter($rows, $f));
$pend = $by($all, fn ($r) => (int) $r['status'] === Ferias::PENDING);
$appr = $by($all, fn ($r) => (int) $r['status'] === Ferias::APPROVED);
[$onNow, $soon] = Ferias::now(30);
$item = fn ($r) => [Equipe::name((int) $r['analysts_id']), Ui::period($r['date_begin'], $r['date_end']) . ' · ' . $r['days'] . ' dias', Ui::badge(Ferias::STATUSES[(int) $r['status']][0], Ferias::STATUSES[(int) $r['status']][1]),
    $self . '?id=' . $r['id'], Ferias::STATUSES[(int) $r['status']][1]];
Drawer::add('k-pend', 'Aguardando aprovação', 'ti-hourglass', '#f59e0b', Drawer::list(array_map($item, $pend), 'Pedidos que a coordenação ainda não decidiu.', '', '', 'Nenhum pedido pendente.'));
Drawer::add('k-appr', "Férias aprovadas em $year", 'ti-circle-check', '#22c55e', Drawer::list(array_map($item, $appr), 'Todas as férias aprovadas do ano.', '', '', 'Nenhuma ainda.'));
Drawer::add('k-now', 'De férias hoje', 'ti-beach', '#14b8a6', Drawer::list(array_map($item, $onNow), 'Analistas fora hoje.', '', '', 'Ninguém de férias hoje.'));
Drawer::add('k-soon', 'Saem nos próximos 30 dias', 'ti-plane-departure', '#3b82f6', Drawer::list(array_map($item, $soon), 'Férias aprovadas que começam em breve.', '', '', 'Ninguém sai nos próximos 30 dias.'));
echo "<div class='noc-kpis'>" . Ui::kpi('Aguardando aprovação', (string) count($pend), 'pedidos sem decisão', '#f59e0b', 'k-pend')
    . Ui::kpi("Aprovadas em $year", (string) count($appr), array_sum(array_column($appr, 'days')) . ' dias no total', '#22c55e', 'k-appr')
    . Ui::kpi('De férias hoje', (string) count($onNow), $onNow ? implode(', ', array_map(fn ($r) => Equipe::first(Equipe::name((int) $r['analysts_id'])), $onNow)) : 'equipe completa', '#14b8a6', 'k-now')
    . Ui::kpi('Saem em 30 dias', (string) count($soon), 'férias já aprovadas', '#3b82f6', 'k-soon') . '</div>';

// ---- pedir férias
$mine = $canEdit ? $people : ($me ? [(int) $me['id'] => $me] : []);
if ($mine) {
    $sel = $canEdit ? Ui::select('analysts_id', array_map(fn ($a) => $a['name'], $mine), $me['id'] ?? '', 'required') : Ui::select('analysts_id', array_map(fn ($a) => $a['name'], $mine), (int) $me['id']);
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-plus me-2'></i>Pedir férias</h3></div><div class='card-body'><form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='request'><div class='row g-3'>"
        . Ui::field('Analista', $sel, 'col-md-3') . Ui::field('Início', Ui::input('date_begin', '', 'date', "required data-fim='fe'"), 'col-md-2') . Ui::field('Fim', Ui::input('date_end', '', 'date', "required id='fe'"), 'col-md-2')
        . Ui::field('Observação', Ui::input('comment', '', 'text', "maxlength='200' placeholder='opcional'"), 'col-md-3')
        . "<div class='col-md-2 d-flex align-items-end'><button class='btn btn-primary w-100' type='submit'><i class='ti ti-send me-1'></i>Enviar pedido</button></div></div>" . $closeForm() . '</div></div>';
} elseif (!$canEdit) {
    echo "<div class='alert alert-info'><div>Seu usuário não está ligado a um analista do NOC. Peça à coordenação para ligar em <b>Equipe e horários</b> ou para lançar suas férias.</div></div>";
}

// ---- linha do tempo do ano
$yearOpts = [];
for ($y = (int) date('Y') - 1; $y <= (int) date('Y') + 2; $y++) {
    $yearOpts[$y] = $y;
}
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-calendar-stats me-2'></i>Calendário do ano</h3><div class='card-actions'><form method='get' class='d-flex gap-2'>"
    . Ui::select('year', $yearOpts, $year, "style='width:auto'") . "<button class='btn btn-sm btn-outline-secondary'>Ver</button></form></div></div><div class='card-body'>";
$days = (int) date('z', strtotime("$year-12-31")) + 1;
$mn = ['JAN', 'FEV', 'MAR', 'ABR', 'MAI', 'JUN', 'JUL', 'AGO', 'SET', 'OUT', 'NOV', 'DEZ'];
echo "<div class='noc-year'><div></div><div class='noc-year-months'>" . implode('', array_map(fn ($m) => "<span>$m</span>", $mn)) . '</div>';
foreach ($people as $a) {
    echo "<div class='noc-year-name'>" . Ui::avatar($a['name']) . ' ' . Ui::e(Equipe::first($a['name'])) . "</div><div class='noc-year-row'>";
    if (substr($today, 0, 4) === (string) $year) {
        echo "<span class='noc-year-today' style='left:" . round(((int) date('z') + .5) / $days * 100, 2) . "%' title='Hoje'></span>";
    }
    foreach ($all as $r) {
        if ((int) $r['analysts_id'] !== (int) $a['id'] || !in_array((int) $r['status'], [Ferias::PENDING, Ferias::APPROVED], true)) {
            continue;
        }
        $b = max($r['date_begin'], "$year-01-01");
        $e = min($r['date_end'], "$year-12-31");
        $l = (int) date('z', strtotime($b)) / $days * 100;
        $w = (((int) date('z', strtotime($e)) - (int) date('z', strtotime($b)) + 1) / $days) * 100;
        echo "<a class='noc-bar-f" . ((int) $r['status'] === Ferias::PENDING ? ' pend' : '') . "' style='left:" . round($l, 2) . '%;width:' . round($w, 2) . "%;--c:" . Equipe::color($a) . "' href='" . Ui::e($self . '?id=' . $r['id']) . "' title='"
            . Ui::e(Ui::period($r['date_begin'], $r['date_end']) . ' · ' . Ferias::STATUSES[(int) $r['status']][0]) . "'>" . (int) $r['days'] . 'd</a>';
    }
    echo '</div>';
}
echo "</div><div class='noc-legend'><span><i class='ti ti-square-filled' style='color:#22c55e'></i> aprovadas</span><span><i class='ti ti-square-filled' style='color:#f59e0b'></i> listradas = aguardando aprovação</span></div></div></div>";

// ---- lista (Tabela principal), por situação
$filtered = array_values(array_filter($all, fn ($r) => ($fSt === '' || (int) $r['status'] === (int) $fSt) && (!$fWho || (int) $r['analysts_id'] === $fWho)));
echo "<form method='get' class='card card-body mb-3'><input type='hidden' name='year' value='$year'><div class='noc-filters'>"
    . Ui::filter('Situação', Ui::select('st', array_map(fn ($s) => $s[0], Ferias::STATUSES), $fSt, '', 'Todas'))
    . Ui::filter('Analista', Ui::select('who', array_map(fn ($a) => $a['name'], $people), $fWho, '', 'Todos'))
    . "<button class='btn btn-primary' type='submit'><i class='ti ti-search me-1'></i>Filtrar</button></div></form>";
$groups = [];
foreach (Ferias::STATUSES as $code => [$label, $color]) {
    $rows = [];
    foreach ($filtered as $r) {
        if ((int) $r['status'] !== $code) {
            continue;
        }
        $a = $people[(int) $r['analysts_id']] ?? Equipe::get((int) $r['analysts_id']) ?? ['name' => '—'];
        $late = $code === Ferias::PENDING && $r['date_begin'] < date('Y-m-d', strtotime('+7 days'));
        $total = max(1, strtotime($r['date_end']) - strtotime($r['date_begin']));
        $pct = $today < $r['date_begin'] ? 0 : ($today > $r['date_end'] ? 100 : (strtotime($today) - strtotime($r['date_begin'])) / $total * 100);
        Drawer::add('f-' . $r['id'], Equipe::name((int) $r['analysts_id']), 'ti-beach', $color,
            Drawer::lead(Ui::period($r['date_begin'], $r['date_end']) . ' · ' . $r['days'] . ' dias · ' . $label) . ($r['comment'] ? Drawer::item('Observação', $r['comment']) : '')
            . "<div class='noc-dr-actions'>" . Ui::button('Abrir pedido', $self . '?id=' . $r['id'], 'ti-external-link') . '</div>');
        $rows[] = ['name' => $a['name'], 'sub' => Ui::period($r['date_begin'], $r['date_end']), 'url' => $self . '?id=' . $r['id'], 'late' => $late, 'drawer' => 'f-' . $r['id'], 'cells' => [
            [Ui::avatar($a['name']), ''], [Ui::stCell($label, $color), 'noc-cell-st'], [Ui::timeline($pct), 'noc-cell-tl'],
            [Ui::date($r['date_begin']), 'noc-cell-dl' . ($late ? ' late' : '')], [(int) $r['days'] . ' dias', 'noc-cell-val'],
        ]];
    }
    if ($rows) {
        $groups[] = ['title' => $label, 'color' => $color, 'rows' => $rows];
    }
}
echo Ui::mainTable([['Analista', '64px'], ['Situação', '170px'], ['Andamento', '190px'], ['Início', '110px'], ['Dias', '90px']], $groups, 'Nenhum pedido de férias neste filtro.');
echo '</div>';
Menu::footer();
