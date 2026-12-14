<?php
// Visão mensal em quadro (incluída por escala.php)
use GlpiPlugin\Datacenter360\{Equipe, Escala, Ui};
$nd = (int) date('t', strtotime($first));
$hoursOf = function (array $a): int { [$x, $y] = array_map(fn ($t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2), explode('–', Equipe::hours($a, 'C'))); return max(0, intdiv($y - $x, 60) - 1); };
$weeks = [];
for ($i = 1; $i <= $nd; $i++) {
    $weeks[date('W', strtotime(sprintf('%s-%02d', $month, $i)))][] = $i;
}
echo "<div class='pb-wrap'><table class='pb'><thead><tr><th class='who' rowspan='2'>Analista</th>";
foreach ($weeks as $w => $days) {
    echo "<th colspan='" . count($days) . "' class='wk'>Semana " . (int) $w . '</th>';
}
echo "<th rowspan='2' class='tt'>Horas</th></tr><tr>";
for ($i = 1; $i <= $nd; $i++) {
    $day = sprintf('%s-%02d', $month, $i);
    $dw = (int) date('N', strtotime($day));
    $h = $hol[$day] ?? null;
    echo "<th class='dd" . ($dw >= 6 ? ' we' : '') . ($h ? ' hol' : '') . ($day === date('Y-m-d') ? ' today' : '') . "' data-drawer='d-$day' title='" . Ui::e($h['name'] ?? '') . "'><small>" . mb_substr(Escala::dowName($day), 0, 1) . "</small>$i</th>";
}
echo '</tr></thead><tbody>';
foreach ($people as $a) {
    $aid = (int) $a['id'];
    $cnt = 0;
    $ofd = 0;
    echo "<tr><th class='who'><span class='dot' style='background:" . Ui::e(Equipe::color($a)) . "'></span><b>" . Ui::e(Equipe::first($a['name'])) . '</b><small>' . Ui::e(($a['role'] ?: 'Analista') . (Equipe::isOffice($a) ? ' · 8x5' : '')) . '</small></th>';
    for ($i = 1; $i <= $nd; $i++) {
        $day = sprintf('%s-%02d', $month, $i);
        $dw = (int) date('N', strtotime($day));
        $c = '';
        $t = '';
        foreach (['D', 'N'] as $s) {
            if ((int) ($rows[$day][$s]['analysts_id'] ?? 0) === $aid) {
                $c = $s;
                $t = $s;
                $cnt++;
            }
        }
        if (!$c && Equipe::isOffice($a) && in_array($aid, $office[$day] ?? [], true)) {
            $c = 'C';
            $t = 'C';
            $cnt += 0;
            $ofd = ($ofd ?? 0) + 1;
        }
        if (!$c && ($l = $leaveOn($aid, $day))) {
            $c = 'F';
            $t = 'F';
        }
        echo "<td class='" . ($dw >= 6 ? 'we ' : '') . (isset($hol[$day]) ? 'hol ' : '') . "' data-drawer='d-$day'>" . ($c ? "<span class='bl $c'>$t</span>" : '') . '</td>';
    }
    echo "<td class='tt'><b>" . ($cnt * 12 + $ofd * (Equipe::isOffice($a) ? $hoursOf($a) : 0)) . "</b> h</td></tr>";
}
foreach (['D' => 'Dia', 'N' => 'Noite'] as $s => $lbl) {
    echo "<tr class='sum'><th class='who'>$lbl</th>";
    for ($i = 1; $i <= $nd; $i++) {
        $day = sprintf('%s-%02d', $month, $i);
        $aid = (int) ($rows[$day][$s]['analysts_id'] ?? 0);
        echo "<td data-drawer='d-$day'>" . ($aid ? Ui::e(mb_strtoupper(mb_substr(Equipe::name($aid), 0, 2))) : (isset($rows[$day]) ? '<i class="ti ti-alert-triangle text-danger"></i>' : '')) . '</td>';
    }
    echo '<td></td></tr>';
}
echo '</tbody></table></div>';
