<?php
// Visão semanal da escala (incluída por escala.php)
use GlpiPlugin\Datacenter360\{Equipe, Escala, Feriados, Ferias, Ui};
$ref = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['week'] ?? '')) ? $_GET['week'] : (substr(date('Y-m-d'), 0, 7) === $month ? date('Y-m-d') : $first);
$mon = (new DateTimeImmutable($ref))->modify('monday this week');
$sun = $mon->modify('+6 days');
$wr = Escala::range($mon->format('Y-m-d'), $sun->format('Y-m-d'));
$wh = Feriados::range($mon->format('Y-m-d'), $sun->format('Y-m-d'));
$wo = Escala::office($mon->format('Y-m-d'), $sun->format('Y-m-d'));
$hasOffice = (bool) array_filter(Equipe::all(), fn ($a) => Equipe::isOffice($a));
$wl = Ferias::between($mon->format('Y-m-d'), $sun->format('Y-m-d'));
$wq = fn (string $d) => '?' . http_build_query(['month' => substr($d, 0, 7), 'view' => 'semana', 'week' => $d]);
echo "<div class='pa-bar'><a class='btn btn-outline-secondary' href='" . $wq($mon->modify('-7 days')->format('Y-m-d')) . "'><i class='ti ti-chevron-left'></i></a>"
    . "<b>" . $mon->format('d/m') . ' a ' . $sun->format('d/m/Y') . "</b><a class='btn btn-outline-secondary' href='" . $wq($mon->modify('+7 days')->format('Y-m-d')) . "'><i class='ti ti-chevron-right'></i></a>"
    . "<a class='btn btn-outline-secondary' href='" . $wq(date('Y-m-d')) . "'>Esta semana</a></div>";
echo "<div class='pa'><div class='pa-corner'></div>";
for ($i = 0; $i < 7; $i++) {
    $d = $mon->modify("+$i days");
    $day = $d->format('Y-m-d');
    $h = $wh[$day] ?? null;
    echo "<button type='button' class='pa-head" . ($day === date('Y-m-d') ? ' today' : '') . ($i >= 5 ? ' we' : '') . ($h ? ' hol' : '') . "' data-drawer='d-$day'><span class='w'>" . Escala::dowName($day, false) . "</span><span class='n'>" . $d->format('d') . "</span>"
        . ($h ? "<span class='hf'><i class='ti ti-flag-3'></i> " . Ui::e($h['name']) . '</span>' : '') . '</button>';
}
foreach (['D', 'N'] as $s) {
    echo "<div class='pa-lane $s'><i class='ti " . Escala::SHIFTS[$s][1] . "'></i><b>" . Escala::SHIFTS[$s][0] . '</b><small>' . Ui::e($s === 'D' ? Equipe::setting('shift_day') . '–' . Equipe::setting('shift_night') : Equipe::setting('shift_night') . '–' . Equipe::setting('shift_day')) . '</small></div>';
    for ($i = 0; $i < 7; $i++) {
        $day = $mon->modify("+$i days")->format('Y-m-d');
        $r = $wr[$day][$s] ?? null;
        $aid = (int) ($r['analysts_id'] ?? 0);
        $a = $aid ? Equipe::get($aid) : null;
        if ($a) {
            $ini = mb_strtoupper(mb_substr($a['name'], 0, 1) . mb_substr(trim(explode(' ', $a['name'], 2)[1] ?? ''), 0, 1));
            echo "<button type='button' class='pa-cell $s" . ($i >= 5 ? ' we' : '') . "' data-drawer='d-$day' style='--c:" . Ui::e(Equipe::color($a)) . "'><span class='pa-av'>" . Ui::e($ini) . "</span><span class='pa-t'><b>" . Ui::e(Equipe::first($a['name']) . ' ' . (explode(' ', $a['name'])[1] ?? '')) . '</b><small>' . Ui::e(($a['role'] ?: 'Analista') . ' · ' . Equipe::hours($a, $s)) . '</small></span></button>';
        } else {
            echo "<button type='button' class='pa-cell gap' data-drawer='d-$day'>" . ($r ? '<i class="ti ti-alert-triangle"></i> Sem cobertura' : '—') . '</button>';
        }
    }
}
if ($hasOffice) {
    echo "<div class='pa-lane C'><i class='ti ti-briefcase'></i><b>Comercial</b><small>8x5</small></div>";
    for ($i = 0; $i < 7; $i++) {
        $day = $mon->modify("+$i days")->format('Y-m-d');
        echo "<div class='pa-off'>";
        foreach ($wo[$day] ?? [] as $id) {
            $a = Equipe::get($id);
            echo "<button type='button' class='pa-mini' data-drawer='d-$day' style='--c:" . Ui::e(Equipe::color($a)) . "'><b>" . Ui::e(Equipe::first($a['name'])) . '</b><small>' . Ui::e(Equipe::hours($a, 'C')) . '</small></button>';
        }
        echo '</div>';
    }
}
echo "<div class='pa-lane F'><i class='ti ti-beach'></i><b>Férias</b></div>";
for ($i = 0; $i < 7; $i++) {
    $day = $mon->modify("+$i days")->format('Y-m-d');
    $off = array_filter($wl, fn ($l) => $l['date_begin'] <= $day && $l['date_end'] >= $day);
    echo "<div class='pa-off'>" . implode('', array_map(fn ($l) => "<span class='pa-pill" . ((int) $l['status'] === Ferias::PENDING ? ' pend' : '') . "'>" . Ui::e(Equipe::first(Equipe::name((int) $l['analysts_id']))) . '</span>', $off)) . '</div>';
}
echo '</div>';
