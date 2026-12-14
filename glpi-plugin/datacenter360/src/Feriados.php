<?php

namespace GlpiPlugin\Datacenter360;

use DateTimeImmutable;

/**
 * Feriados e pontos facultativos mostrados em destaque na escala; feriado em dia útil conta como fim de semana no plantão (24 h).
 * "Importar" calcula os nacionais do ano (os móveis a partir da Páscoa) e, se marcado, os de São Paulo; nada depende de internet.
 */
class Feriados
{
    public const TABLE = 'glpi_plugin_datacenter360_feriados';
    public const KINDS = ['feriado' => ['Feriado', '#ef4444'], 'facultativo' => ['Ponto facultativo', '#f59e0b'], 'local' => ['Feriado local', '#a855f7']];

    /** Domingo de Páscoa (algoritmo de Meeus/Jones/Butcher). */
    public static function easter(int $y): DateTimeImmutable
    {
        $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $day));
    }

    /** @return array<int,array{0:string,1:string,2:string}> [data, nome, tipo] */
    public static function calc(int $y, bool $sp = true): array
    {
        $p = self::easter($y);
        $rel = fn (string $m) => $p->modify($m)->format('Y-m-d');
        $list = [
            ["$y-01-01", 'Confraternização Universal', 'feriado'], [$rel('-48 days'), 'Carnaval (segunda)', 'facultativo'], [$rel('-47 days'), 'Carnaval (terça)', 'facultativo'],
            [$rel('-2 days'), 'Sexta-feira Santa', 'feriado'], [$rel('+0 days'), 'Páscoa', 'facultativo'], ["$y-04-21", 'Tiradentes', 'feriado'], ["$y-05-01", 'Dia do Trabalho', 'feriado'],
            [$rel('+60 days'), 'Corpus Christi', 'facultativo'], ["$y-09-07", 'Independência do Brasil', 'feriado'], ["$y-10-12", 'Nossa Senhora Aparecida', 'feriado'],
            ["$y-11-02", 'Finados', 'feriado'], ["$y-11-15", 'Proclamação da República', 'feriado'], ["$y-11-20", 'Consciência Negra', 'feriado'], ["$y-12-25", 'Natal', 'feriado'],
        ];
        if ($sp) {
            $list[] = ["$y-01-25", 'Aniversário de São Paulo', 'local'];
            $list[] = ["$y-07-09", 'Revolução Constitucionalista (SP)', 'feriado'];
        }
        usort($list, fn ($a, $b) => strcmp($a[0], $b[0]));
        return $list;
    }

    /** Grava os feriados do ano que ainda não existem. @return int novos */
    public static function import(int $year, bool $sp = true): int
    {
        global $DB;
        $n = 0;
        foreach (self::calc($year, $sp) as [$day, $name, $kind]) {
            if (!countElementsInTable(self::TABLE, ['day' => $day, 'name' => $name])) {
                $DB->insert(self::TABLE, ['day' => $day, 'name' => $name, 'kind' => $kind, 'source' => 'importado', 'date_mod' => date('Y-m-d H:i:s')]);
                $n++;
            }
        }
        return $n;
    }

    public static function add(string $day, string $name, string $kind): void
    {
        global $DB;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || trim($name) === '' || !isset(self::KINDS[$kind])) {
            throw new \RuntimeException('Informe a data, o nome e o tipo do feriado.');
        }
        $DB->insert(self::TABLE, ['day' => $day, 'name' => trim($name), 'kind' => $kind, 'source' => 'manual', 'date_mod' => date('Y-m-d H:i:s')]);
    }

    public static function delete(int $id): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    /** @return array<string,array> dia => feriado (o de maior peso se houver mais de um no dia) */
    public static function range(string $from, string $to): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => [['day' => ['>=', $from]], ['day' => ['<=', $to]]], 'ORDER' => 'day']) as $r) {
            if (!isset($out[$r['day']]) || $r['kind'] === 'feriado') {
                $out[$r['day']] = $r;
            }
        }
        return $out;
    }

    /** Dia de folga geral (feriado de verdade; facultativo não conta). */
    public static function isHoliday(string $day): bool
    {
        return (bool) countElementsInTable(self::TABLE, ['day' => $day, 'kind' => ['feriado', 'local']]);
    }
}
