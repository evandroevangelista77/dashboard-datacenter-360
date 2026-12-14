<?php

use GlpiPlugin\Datacenter360\Access;
use GlpiPlugin\Datacenter360\Agora;
use GlpiPlugin\Datacenter360\Drawer;
use GlpiPlugin\Datacenter360\Equipe;
use GlpiPlugin\Datacenter360\Escala;
use GlpiPlugin\Datacenter360\Feriados;
use GlpiPlugin\Datacenter360\Ferias;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Ui;

Menu::guard();
$month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$self = Menu::url('/front/escala.php');
$canEdit = Access::canUpdate();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Menu::guard(true);
    $go = $self . '?month=' . $month . '&view=' . (in_array($_GET['view'] ?? '', ['semana', 'mes', 'calendario'], true) ? $_GET['view'] : 'semana');
    try {
        switch ((string) ($_POST['action'] ?? '')) {
            case 'day':
                $day = (string) ($_POST['day'] ?? '');
                Escala::set($day, 'D', (int) ($_POST['aid_D'] ?? 0), trim((string) ($_POST['note_D'] ?? '')));
                Escala::set($day, 'N', (int) ($_POST['aid_N'] ?? 0), trim((string) ($_POST['note_N'] ?? '')));
                Session::addMessageAfterRedirect('Escala de ' . Ui::date($day) . ' salva.', false, INFO);
                break;
            case 'hol_import':
                $n = Feriados::import(max(2020, min(2100, (int) ($_POST['year'] ?? date('Y')))), !empty($_POST['sp']));
                Session::addMessageAfterRedirect($n . ' feriado(s) importado(s).', false, INFO);
                break;
            case 'hol_add':
                Feriados::add((string) Ui::parseDate($_POST['day'] ?? ''), (string) ($_POST['name'] ?? ''), (string) ($_POST['kind'] ?? 'feriado'));
                Session::addMessageAfterRedirect('Feriado cadastrado.', false, INFO);
                break;
            case 'hol_del':
                Feriados::delete((int) ($_POST['id'] ?? 0));
                break;
            case 'generate':
                $from = Ui::parseDate($_POST['from'] ?? '') ?? throw new RuntimeException('Informe o início.');
                $to = Ui::parseDate($_POST['to'] ?? '') ?? throw new RuntimeException('Informe o fim.');
                if ($to < $from || strtotime($to) - strtotime($from) > 400 * 86400) {
                    throw new RuntimeException('Período inválido (máximo de 400 dias).');
                }
                $n = !empty($_POST['redo']) ? Escala::reset($from, $to) : Escala::generate($from, $to);
                Session::addMessageAfterRedirect($n . ' turno(s) gravado(s) pelo rodízio.', false, INFO);
                break;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

Menu::header('Escala do NOC', 'escala');
$view = in_array($_GET['view'] ?? '', ['semana', 'mes', 'calendario'], true) ? $_GET['view'] : 'semana';
$people = Equipe::all();
$first = $month . '-01';
$last = date('Y-m-t', strtotime($first));
$prev = date('Y-m', strtotime("$first -1 month"));
$next = date('Y-m', strtotime("$first +1 month"));
$months = ['', 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
$mnames = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
$rows = Escala::range($first, $last);
$leaves = Ferias::between($first, $last);
$hol = Feriados::range($first, $last);
$office = Escala::office($first, $last);
$opts = [0 => '— sem analista —'] + array_map(fn ($a) => $a['name'], $people);
$q = fn (array $x) => '?' . http_build_query(array_filter($x + ['month' => $month, 'view' => $view]));
$closeForm = function (): string {
    ob_start();
    Ui::closeForm();
    return (string) ob_get_clean();
};
$leaveOn = function (int $aid, string $day) use ($leaves): ?array {
    foreach ($leaves as $l) {
        if ((int) $l['analysts_id'] === $aid && $l['date_begin'] <= $day && $l['date_end'] >= $day) {
            return $l;
        }
    }
    return null;
};
$ini = fn (int $aid) => mb_strtoupper(mb_substr(Equipe::name($aid), 0, 1) . (mb_substr(trim(explode(' ', Equipe::name($aid), 2)[1] ?? ''), 0, 1)));
$avatar = fn (int $aid) => $aid ? "<span class='noc-pav' style='--c:" . Ui::e(Equipe::color(Equipe::get($aid) ?? ['id' => $aid, 'color' => ''])) . "'>" . Ui::e($ini($aid)) . '</span>' : "<span class='noc-pav none'>?</span>";

$nav = "<div class='btn-group'><a class='btn btn-outline-secondary' href='" . $q(['month' => $prev]) . "' title='Mês anterior'><i class='ti ti-chevron-left'></i></a>"
    . "<a class='btn btn-outline-secondary' href='" . $q(['month' => date('Y-m')]) . "'>Hoje</a><a class='btn btn-outline-secondary' href='" . $q(['month' => $next]) . "' title='Próximo mês'><i class='ti ti-chevron-right'></i></a></div>"
    . "<div class='btn-group'>"
    . "<a class='btn " . ($view === 'semana' ? 'btn-primary' : 'btn-outline-secondary') . "' href='" . $q(['view' => 'semana']) . "'><i class='ti ti-calendar-week me-1'></i>Semana</a>"
    . "<a class='btn " . ($view === 'mes' ? 'btn-primary' : 'btn-outline-secondary') . "' href='" . $q(['view' => 'mes']) . "'><i class='ti ti-table me-1'></i>Mês</a>"
    . "<a class='btn " . ($view === 'calendario' ? 'btn-primary' : 'btn-outline-secondary') . "' href='" . $q(['view' => 'calendario']) . "'><i class='ti ti-calendar-month me-1'></i>Calendário</a></div>"
    . (Access::canConfigure() ? Ui::button('Analistas e horários', Menu::url('/front/equipe.php'), 'ti-users-group', 'btn-outline-primary') : '');
echo "<div class='noc-dash'>";
echo Ui::title('Escala do NOC · ' . $months[(int) substr($month, 5, 2)] . ' de ' . substr($month, 0, 4),
    'Quem está de serviço em cada turno de 12 horas. Clique num dia para ver os detalhes' . ($canEdit ? ' e trocar o analista.' : '.'), $nav);
echo Agora::strip();

// ---- indicadores
$stats = Escala::stats($month);
$gaps = Escala::gaps(14);
$kp = '';
foreach ($people as $a) {
    $d = $stats[(int) $a['id']]['D'] ?? [];
    $n = $stats[(int) $a['id']]['N'] ?? [];
    $items = [];
    if (Equipe::isOffice($a)) {
        $mine = array_keys(array_filter($office, fn ($ids) => in_array((int) $a['id'], $ids, true)));
        foreach ($mine as $day) {
            $items[$day . 'C'] = [Escala::dowName($day) . ' ' . Ui::date($day), 'Comercial 8x5 · ' . Equipe::hours($a, 'C'), '', $self . '?month=' . $month . '#abrir=d-' . $day, '#14b8a6'];
        }
        ksort($items);
        Drawer::add('p-' . $a['id'], $a['name'], 'ti-user', Equipe::color($a), Drawer::list(array_values($items), ($a['role'] ?: 'Analista') . ' · 8x5 (' . implode(', ', array_map(fn ($n) => Equipe::WEEKDAYS[$n], Equipe::workDays($a))) . ') · ' . count($mine) . ' dia(s) em ' . $months[(int) substr($month, 5, 2)] . '.', '', '', 'Sem dias de trabalho neste mês.'));
        $kp .= Ui::kpi($a['name'], (string) count($mine), '8x5 · ' . implode(' ', array_map(fn ($n) => mb_substr(Equipe::WEEKDAYS[$n], 0, 1), Equipe::workDays($a))) . ' · ' . Equipe::hours($a, 'C'), Equipe::color($a), 'p-' . $a['id']);
        continue;
    }
    foreach ($stats[(int) $a['id']] ?? [] as $s => $ds) {
        foreach ($ds as $day) {
            $items[$day . $s] = [Escala::dowName($day) . ' ' . Ui::date($day), Escala::SHIFTS[$s][0] . ' · ' . Equipe::hours($a, $s), '', $self . '?month=' . $month . '#abrir=d-' . $day, Escala::SHIFTS[$s][2]];
        }
    }
    ksort($items);
    Drawer::add('p-' . $a['id'], $a['name'], 'ti-user', Equipe::color($a), Drawer::list(array_values($items),
        ($a['role'] ?: 'Analista') . ' · ' . count($d) . ' turno(s) de dia e ' . count($n) . ' de noite em ' . $months[(int) substr($month, 5, 2)] . ' (' . ((count($d) + count($n)) * 12) . ' h).', '', '', 'Sem turnos neste mês.'));
    $kp .= Ui::kpi($a['name'], (string) (count($d) + count($n)), count($d) . ' dia · ' . count($n) . ' noite' . (Ferias::onLeave((int) $a['id'], date('Y-m-d')) ? ' · de férias hoje' : ''), Equipe::color($a), 'p-' . $a['id']);
}
$gi = array_map(fn ($g) => [Ui::date($g[0]) . ' · ' . Escala::SHIFTS[$g[1]][0], $g[2] ?: 'Nenhum analista escalado', '', $self . '?month=' . substr($g[0], 0, 7) . '#abrir=d-' . $g[0], '#ef4444'], $gaps);
Drawer::add('gaps', 'Turnos sem analista', 'ti-alert-triangle', '#ef4444', Drawer::list($gi, 'Próximos 14 dias.', '', '', 'Todos os turnos têm analista.'));
$kp .= Ui::kpi('Turnos sem analista', (string) count($gaps), 'próximos 14 dias', $gaps ? '#ef4444' : '#22c55e', 'gaps');
echo "<div class='noc-kpis'>$kp</div>";

// ---- legenda e feriados do mês
echo "<div class='noc-legend'><span><span class='noc-sw D'></span> turno do dia " . Ui::e(Equipe::setting('shift_day')) . '–' . Ui::e(Equipe::setting('shift_night'))
    . "</span><span><span class='noc-sw N'></span> turno da noite " . Ui::e(Equipe::setting('shift_night')) . '–' . Ui::e(Equipe::setting('shift_day'))
    . "</span><span><span class='noc-sw C'></span> horário comercial 8x5</span><span><span class='noc-sw F'></span> férias aprovadas ou pedidas</span><span><span class='noc-sw H'></span> feriado</span><span><span class='noc-sw P'></span> ponto facultativo</span></div>";
if ($hol) {
    echo "<div class='noc-hols'>";
    foreach ($hol as $day => $h) {
        echo "<span class='noc-hol-chip' style='--c:" . Feriados::KINDS[$h['kind']][1] . "'><i class='ti ti-flag-3'></i><b>" . date('d/m', strtotime($day)) . '</b> ' . Ui::e($h['name']) . '</span>';
    }
    echo '</div>';
}

// ---- gavetas dos dias (valem para as duas visões)
for ($d = new DateTimeImmutable($first); $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
    $day = $d->format('Y-m-d');
    $cell = $rows[$day] ?? [];
    $body = Drawer::lead(Escala::dowName($day, false) . ', ' . Ui::date($day) . '.');
    if (isset($hol[$day])) {
        $body .= Drawer::item($hol[$day]['name'], Feriados::KINDS[$hol[$day]['kind']][0], '', '', Feriados::KINDS[$hol[$day]['kind']][1]);
    }
    foreach (['D', 'N'] as $s) {
        $r = $cell[$s] ?? null;
        $aid = (int) ($r['analysts_id'] ?? 0);
        $body .= Drawer::item(Escala::SHIFTS[$s][0] . ': ' . ($aid ? Equipe::name($aid) : 'sem analista'), trim(($aid ? Equipe::hours(Equipe::get($aid), $s) : '') . ' ' . ($r['note'] ?? '')), $r && $r['manual'] ? Ui::badge('à mão', '#64748b') : '', '', Escala::SHIFTS[$s][2]);
    }
    if (!empty($office[$day])) {
        $body .= Drawer::section('Horário comercial (8x5)') . Drawer::list(array_map(fn ($id) => [Equipe::name($id), Equipe::hours(Equipe::get($id), 'C'), '', '', '#14b8a6'], $office[$day]));
    }
    $off = array_values(array_filter($leaves, fn ($l) => $l['date_begin'] <= $day && $l['date_end'] >= $day));
    if ($off) {
        $body .= Drawer::section('Férias neste dia') . Drawer::list(array_map(fn ($l) => [Equipe::name((int) $l['analysts_id']), Ui::period($l['date_begin'], $l['date_end']) . ' · ' . Ferias::STATUSES[(int) $l['status']][0],
            '', Menu::url('/front/ferias.php?id=' . $l['id']), Ferias::STATUSES[(int) $l['status']][1]], $off));
    }
    if ($canEdit) {
        $body .= Drawer::section('Trocar analista') . "<form method='post' action='" . Ui::e($self) . $q([]) . "'><input type='hidden' name='action' value='day'><input type='hidden' name='day' value='$day'><div class='row g-2'>";
        foreach (['D', 'N'] as $s) {
            $r = $cell[$s] ?? null;
            $body .= Ui::field(Escala::SHIFTS[$s][0], Ui::select('aid_' . $s, $opts, (int) ($r['analysts_id'] ?? 0)), 'col-12 col-md-6')
                . Ui::field('Observação (' . mb_strtolower(Escala::SHIFTS[$s][0]) . ')', Ui::input('note_' . $s, $r['note'] ?? '', 'text', "maxlength='120' placeholder='ex.: troca com o colega'"), 'col-12 col-md-6');
        }
        $body .= "</div><div class='noc-dr-actions'><button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar o dia</button></div>" . $closeForm();
    }
    Drawer::add('d-' . $day, Escala::dowName($day, false) . ' ' . Ui::date($day), 'ti-calendar-time', '#3b82f6', $body);
}

if ($view === 'semana' || $view === 'mes') {
    require __DIR__ . '/_view_' . $view . '.php';
} elseif ($view === 'calendario') {
    echo "<div class='noc-cal'>";
    foreach (['SEG', 'TER', 'QUA', 'QUI', 'SEX', 'SÁB', 'DOM'] as $h) {
        echo "<div class='noc-cal-h'>$h</div>";
    }
    $start = (new DateTimeImmutable($first))->modify('monday this week');
    if ($start->format('Y-m-d') > $first) {
        $start = $start->modify('-7 days');
    }
    for ($d = $start; $d->format('Y-m-d') <= $last || (int) $d->format('N') !== 1; $d = $d->modify('+1 day')) {
        $day = $d->format('Y-m-d');
        $in = substr($day, 0, 7) === $month;
        $cell = $rows[$day] ?? [];
        $off = [];
        foreach ($leaves as $l) {
            if ($l['date_begin'] <= $day && $l['date_end'] >= $day) {
                $off[] = Equipe::first(Equipe::name((int) $l['analysts_id'])) . ((int) $l['status'] === Ferias::PENDING ? '?' : '');
            }
        }
        $h = $hol[$day] ?? null;
        $html = '';
        foreach (['D', 'N'] as $s) {
            $r = $cell[$s] ?? null;
            $aid = (int) ($r['analysts_id'] ?? 0);
            $gap = $r && !$aid;
            $html .= "<div class='noc-day-s $s" . ($gap ? ' gap' : '') . "' title='" . Ui::e($r['note'] ?? '') . "'><i class='ti " . Escala::SHIFTS[$s][1] . "'></i>"
                . ($aid ? $avatar($aid) . '<span class="nm">' . Ui::e(Equipe::first(Equipe::name($aid))) . '</span><span class="hr">' . Ui::e(Equipe::hours(Equipe::get($aid), $s)) . '</span>' : '<span class="nm">' . ($r ? 'Sem cobertura' : '—') . '</span>')
                . ($r && $r['manual'] ? "<i class='ti ti-pencil mark' title='Ajustado à mão'></i>" : '') . '</div>';
        }
        echo "<button type='button' class='noc-day" . ($in ? '' : ' out') . ($day === date('Y-m-d') ? ' today' : '') . ($h ? ' hol ' . ($h['kind'] === 'facultativo' ? 'fac' : '') : '') . ((int) $d->format('N') >= 6 ? ' we' : '') . "' data-drawer='d-$day'>"
            . "<div class='noc-day-top'><span class='n'>" . $d->format('d') . "</span><span class='w'>" . Escala::dowName($day) . '/' . $mnames[(int) $d->format('n')] . '</span>'
            . ($h ? "<span class='hf' title='" . Ui::e($h['name']) . "'><i class='ti ti-flag-3'></i>" . Ui::e($h['name']) . '</span>' : '') . '</div>' . $html
            . (!empty($office[$day]) ? "<div class='noc-day-c'><i class='ti ti-briefcase'></i> " . Ui::e(implode(', ', array_map(fn ($id) => Equipe::first(Equipe::name($id)), $office[$day]))) . '</div>' : '')
            . ($off ? "<div class='noc-day-f'><i class='ti ti-beach'></i> " . Ui::e(implode(', ', $off)) . '</div>' : '') . '</button>';
    }
    echo '</div>';
}

// ---- gerar a escala pelo rodízio e feriados (coordenação)
if ($canEdit) {
    echo "<div class='row g-3 mt-2'><div class='col-lg-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'><i class='ti ti-refresh me-2'></i>Gerar escala pelo rodízio</h3></div><div class='card-body'>"
        . "<p class='text-secondary small'>As duplas A e B se alternam dia a dia (dupla A em " . Ui::e(Ui::date(Equipe::setting('pair_anchor'))) . '): A = '
        . Ui::e(Equipe::short((int) Equipe::setting('pair_a_day'))) . ' (dia) e ' . Ui::e(Equipe::short((int) Equipe::setting('pair_a_night'))) . ' (noite); B = '
        . Ui::e(Equipe::short((int) Equipe::setting('pair_b_day'))) . ' (dia) e ' . Ui::e(Equipe::short((int) Equipe::setting('pair_b_night'))) . ' (noite). Quem está de férias aprovadas é substituído por '
        . Ui::e(Equipe::short((int) Equipe::setting('cover_id'))) . ". Mude as duplas em <a href='" . Ui::e(Menu::url('/front/equipe.php')) . "'>Analistas e horários</a>.</p>"
        . "<form method='post' action='" . Ui::e($self) . $q([]) . "'><input type='hidden' name='action' value='generate'><div class='noc-filters'>"
        . Ui::filter('De', Ui::input('from', $first, 'date')) . Ui::filter('Até', Ui::input('to', $last, 'date'))
        . "<div class='form-check mb-2'><label class='form-check-label'><input class='form-check-input' type='checkbox' name='redo' value='1'> Refazer também os turnos já preenchidos (menos os ajustados à mão)</label></div>"
        . "<button class='btn btn-primary' type='submit'><i class='ti ti-refresh me-1'></i>Gerar</button></div>" . $closeForm() . '</div></div></div>';

    $year = (int) substr($month, 0, 4);
    $holAll = Feriados::range("$year-01-01", "$year-12-31");
    echo "<div class='col-lg-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'><i class='ti ti-flag-3 me-2'></i>Feriados de $year</h3></div><div class='card-body'>"
        . "<form method='post' action='" . Ui::e($self) . $q([]) . "' class='noc-filters mb-3'><input type='hidden' name='action' value='hol_import'>"
        . Ui::filter('Importar o ano', Ui::select('year', [$year - 1 => $year - 1, $year => $year, $year + 1 => $year + 1], $year, "style='width:auto'"))
        . "<div class='form-check mb-2'><label class='form-check-label'><input class='form-check-input' type='checkbox' name='sp' value='1' checked> incluir São Paulo (25/01 e 09/07)</label></div>"
        . "<button class='btn btn-outline-primary' type='submit'><i class='ti ti-download me-1'></i>Importar feriados</button>" . $closeForm()
        . "<form method='post' action='" . Ui::e($self) . $q([]) . "' class='noc-filters mb-3'><input type='hidden' name='action' value='hol_add'>"
        . Ui::filter('Data', Ui::input('day', '', 'date', 'required')) . Ui::filter('Nome', Ui::input('name', '', 'text', "required maxlength='100'"))
        . Ui::filter('Tipo', Ui::select('kind', array_map(fn ($k) => $k[0], Feriados::KINDS), 'feriado'))
        . "<button class='btn btn-outline-primary' type='submit'><i class='ti ti-plus me-1'></i>Adicionar</button>" . $closeForm();
    echo "<div class='noc-hol-list'>";
    foreach ($holAll as $day => $h) {
        echo "<form method='post' action='" . Ui::e($self) . $q([]) . "' class='noc-hol-row' style='--c:" . Feriados::KINDS[$h['kind']][1] . "'><input type='hidden' name='action' value='hol_del'><input type='hidden' name='id' value='" . (int) $h['id'] . "'>"
            . '<b>' . date('d/m', strtotime($day)) . '</b><span>' . Ui::e($h['name']) . '</span><em>' . Ui::e(Feriados::KINDS[$h['kind']][0]) . "</em><button class='btn btn-sm btn-ghost-danger' type='submit' title='Remover' data-confirm='Remover este feriado?'><i class='ti ti-trash'></i></button>" . $closeForm();
    }
    echo ($holAll ? '' : "<div class='text-secondary small'>Nenhum feriado cadastrado neste ano. Use “Importar feriados”.</div>") . '</div></div></div></div></div>';
}
echo '</div>';
Menu::footer();
