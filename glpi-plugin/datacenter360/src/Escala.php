<?php

namespace GlpiPlugin\Datacenter360;

use DateTimeImmutable;

/**
 * Escala 12 h do NOC: a cada dia um analista no turno do DIA (☀) e outro na NOITE (☾).
 * A escala nasce do rodízio das duas duplas (A e B se alternam dia a dia); quem está de férias aprovadas é
 * substituído pelo analista de cobertura. Células editadas à mão ("manual") nunca são sobrescritas pelo rodízio.
 */
class Escala
{
    public const TABLE = 'glpi_plugin_datacenter360_escala';
    public const SHIFTS = ['D' => ['Dia', 'ti-sun', '#f59e0b'], 'N' => ['Noite', 'ti-moon', '#1e3a8a']];

    /** @return array<string,array<string,array>> dia => turno => linha */
    public static function range(string $from, string $to): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => [['day' => ['>=', $from]], ['day' => ['<=', $to]]]]) as $r) {
            $out[$r['day']][$r['shift']] = $r;
        }
        return $out;
    }

    /** Analista previsto pelo rodízio (sem férias) para o dia e o turno. */
    public static function planned(string $day, string $shift): int
    {
        $anchor = new DateTimeImmutable(Equipe::setting('pair_anchor'));
        $d = new DateTimeImmutable($day);
        $idx = (int) $anchor->diff($d)->format('%r%a');
        $pair = (($idx % 2) + 2) % 2 === 0 ? 'a' : 'b';
        return (int) Equipe::setting('pair_' . $pair . '_' . ($shift === 'D' ? 'day' : 'night'));
    }

    /**
     * Preenche (ou refaz) a escala no período.
     * @param bool $overwrite refaz também as células já existentes que não foram editadas à mão
     * @return int células gravadas
     */
    public static function generate(string $from, string $to, bool $overwrite = false): int
    {
        global $DB;
        if (!Equipe::setting('pair_a_day') || !Equipe::setting('pair_b_day')) {
            return 0;
        }
        $exist = self::range($from, $to);
        $cover = (int) Equipe::setting('cover_id');
        $n = 0;
        for ($d = new DateTimeImmutable($from), $end = new DateTimeImmutable($to); $d <= $end; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $used = [];
            foreach (['D', 'N'] as $shift) {
                $cur = $exist[$day][$shift] ?? null;
                if ($cur && (!$overwrite || $cur['manual'])) {
                    $used[(int) $cur['analysts_id']] = true;
                    continue;
                }
                $aid = self::planned($day, $shift);
                $note = '';
                if ($aid && Ferias::onLeave($aid, $day)) {
                    $lost = Equipe::first(Equipe::name($aid));
                    $other = self::planned($day, $shift === 'D' ? 'N' : 'D');
                    $sub = 0;
                    foreach (array_filter([Ferias::coverFor($aid, $day), $cover]) as $cand) { // primeiro quem foi combinado para estas férias, depois o padrão
                        if (!Ferias::onLeave($cand, $day) && empty($used[$cand]) && $cand !== $other) {
                            $sub = $cand;
                            break;
                        }
                    }
                    $note = $sub ? "Cobertura: $lost de férias" : "Sem cobertura: $lost de férias";
                    $aid = $sub;
                }
                $used[$aid] = true;
                $row = ['day' => $day, 'shift' => $shift, 'analysts_id' => $aid, 'note' => $note, 'manual' => 0, 'date_mod' => date('Y-m-d H:i:s')];
                if ($cur) {
                    $DB->update(self::TABLE, $row, ['id' => $cur['id']]);
                } else {
                    $DB->insert(self::TABLE, $row);
                }
                $n++;
            }
        }
        return $n;
    }

    /** Edição à mão de uma célula (troca de turno, cobertura). */
    public static function set(string $day, string $shift, int $aid, string $note = ''): void
    {
        global $DB;
        if (!isset(self::SHIFTS[$shift]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            throw new \RuntimeException('Dia ou turno inválido.');
        }
        $other = self::range($day, $day)[$day][$shift === 'D' ? 'N' : 'D'] ?? null;
        if ($aid && $other && (int) $other['analysts_id'] === $aid) {
            throw new \RuntimeException(Equipe::first(Equipe::name($aid)) . ' já está no outro turno deste dia.');
        }
        if ($aid && Ferias::onLeave($aid, $day)) {
            throw new \RuntimeException(Equipe::first(Equipe::name($aid)) . ' está de férias aprovadas neste dia.');
        }
        $cur = self::range($day, $day)[$day][$shift] ?? null;
        $row = ['day' => $day, 'shift' => $shift, 'analysts_id' => $aid, 'note' => $note, 'manual' => 1, 'date_mod' => date('Y-m-d H:i:s')];
        if ($cur) {
            $DB->update(self::TABLE, $row, ['id' => $cur['id']]);
        } else {
            $DB->insert(self::TABLE, $row);
        }
    }

    /** Volta as células do período ao rodízio (descarta as edições à mão). */
    public static function reset(string $from, string $to): int
    {
        global $DB;
        $DB->update(self::TABLE, ['manual' => 0], [['day' => ['>=', $from]], ['day' => ['<=', $to]]]);
        return self::generate($from, $to, true);
    }

    /** Depois de férias aprovadas ou canceladas: refaz só o que não foi editado à mão. */
    public static function refresh(string $from, string $to): void
    {
        self::generate($from, $to, true);
    }

    /**
     * Quem está de serviço em $at.
     * @return array{shift:string,day:string,analysts_id:int,note:string,until:string}
     */
    public static function at(?DateTimeImmutable $at = null): array
    {
        $at ??= new DateTimeImmutable('now');
        $t = $at->format('H:i');
        $start = Equipe::setting('shift_day');
        $night = Equipe::setting('shift_night');
        if ($t >= $night) {
            $day = $at->format('Y-m-d');
            $shift = 'N';
            $until = $at->modify('+1 day')->format('Y-m-d') . ' ' . $start;
        } elseif ($t < $start) {
            $day = $at->modify('-1 day')->format('Y-m-d');
            $shift = 'N';
            $until = $at->format('Y-m-d') . ' ' . $start;
        } else {
            $day = $at->format('Y-m-d');
            $shift = 'D';
            $until = $day . ' ' . $night;
        }
        $row = self::range($day, $day)[$day][$shift] ?? null;
        return ['shift' => $shift, 'day' => $day, 'analysts_id' => (int) ($row['analysts_id'] ?? 0), 'note' => (string) ($row['note'] ?? ''), 'until' => $until];
    }

    /**
     * Analistas 8x5 (horário comercial) que trabalham em cada dia do período: só nos dias da semana marcados,
     * sem feriado e sem férias aprovadas. @return array<string,int[]> dia => ids
     */
    public static function office(string $from, string $to): array
    {
        $staff = array_filter(Equipe::all(), fn ($a) => Equipe::isOffice($a));
        $out = [];
        if (!$staff) {
            return $out;
        }
        $hol = Feriados::range($from, $to);
        $leaves = Ferias::between($from, $to, [Ferias::APPROVED]);
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            if (isset($hol[$day])) {
                continue;
            }
            foreach ($staff as $a) {
                if (!in_array((int) $d->format('N'), Equipe::workDays($a), true)) {
                    continue;
                }
                foreach ($leaves as $l) {
                    if ((int) $l['analysts_id'] === (int) $a['id'] && $l['date_begin'] <= $day && $l['date_end'] >= $day) {
                        continue 2;
                    }
                }
                $out[$day][] = (int) $a['id'];
            }
        }
        return $out;
    }

    /** Dias e noites de cada analista no mês (para os cartões). */
    public static function stats(string $month): array
    {
        $from = $month . '-01';
        $to = date('Y-m-t', strtotime($from));
        $out = [];
        foreach (self::range($from, $to) as $day => $shifts) {
            foreach ($shifts as $s => $r) {
                if ($r['analysts_id']) {
                    $out[(int) $r['analysts_id']][$s][] = $day;
                }
            }
        }
        return $out;
    }

    /** Dias sem analista (do hoje em diante, até $days à frente). */
    public static function gaps(int $days = 14): array
    {
        $from = date('Y-m-d');
        $to = date('Y-m-d', strtotime("+$days days"));
        $gaps = [];
        foreach (self::range($from, $to) as $day => $shifts) {
            foreach (['D', 'N'] as $s) {
                if (isset($shifts[$s]) && !(int) $shifts[$s]['analysts_id']) {
                    $gaps[] = [$day, $s, (string) $shifts[$s]['note']];
                }
            }
        }
        return $gaps;
    }

    /** Completa a escala (rodízio) até N dias à frente. */
    public static function extend(): int
    {
        $days = max(7, (int) Equipe::setting('auto_extend_days'));
        return self::generate(date('Y-m-d'), date('Y-m-d', strtotime("+$days days")));
    }

    public static function dowName(string $day, bool $short = true): string
    {
        $n = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
        $l = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
        $i = (int) date('w', strtotime($day));
        return $short ? $n[$i] : $l[$i];
    }
}
