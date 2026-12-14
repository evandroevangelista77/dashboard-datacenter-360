<?php

namespace GlpiPlugin\Datacenter360;

use DateTimeImmutable;

/**
 * Plantão (sobreaviso) fora do expediente: quem atende o NOC em dia útil das 18h às 09h e 24 h no fim de semana.
 * O rodízio é semanal (segunda a domingo). Os períodos vêm da planilha "Plantão Suporte Clientes" (source = planilha),
 * são completados pelo rodízio (projecao) e podem ser editados (manual).
 */
class Plantao
{
    public const TABLE = 'glpi_plugin_datacenter360_plantao';
    public const SOURCES = ['planilha' => 'Planilha', 'projecao' => 'Rodízio projetado', 'manual' => 'Lançado à mão'];

    public static function range(string $from, string $to): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => [['date_begin' => ['<=', $to]], ['date_end' => ['>=', $from]]], 'ORDER' => 'date_begin']), false);
    }

    public static function get(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    /** Linha de quem cobre o dia (a mais recente que o contém). */
    public static function forDay(string $day): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::TABLE, 'WHERE' => [['date_begin' => ['<=', $day]], ['date_end' => ['>=', $day]]], 'ORDER' => 'date_begin DESC', 'LIMIT' => 1])->current() ?: null;
    }

    /**
     * Quem está de plantão em $at. Dia útil: de 18:00 até 09:00 do dia seguinte; fim de semana: o dia todo.
     * Entre 09:00 e 18:00 de dia útil não há plantão (expediente).
     * @return array{active:bool,row:?array,label:string,until:string}
     */
    public static function at(?DateTimeImmutable $at = null): array
    {
        $at ??= new DateTimeImmutable('now');
        $t = $at->format('H:i');
        $s = Equipe::setting('plantao_start');
        $e = Equipe::setting('plantao_end');
        $dow = (int) $at->format('N'); // 1 = segunda ... 7 = domingo
        $weekend = $dow >= 6 || Feriados::isHoliday($at->format('Y-m-d'));
        if ($t < $e) {
            $day = $at->modify('-1 day')->format('Y-m-d');           // madrugada: ainda é o plantão de ontem
            $until = $at->format('Y-m-d') . ' ' . $e;
        } elseif ($weekend) {
            $day = $at->format('Y-m-d');
            $until = $at->modify('+1 day')->format('Y-m-d') . ' ' . ($dow === 7 ? $e : '00:00');
        } elseif ($t >= $s) {
            $day = $at->format('Y-m-d');
            $until = $at->modify('+1 day')->format('Y-m-d') . ' ' . $e;
        } else {
            $next = $at->format('Y-m-d') . ' ' . $s;
            return ['active' => false, 'row' => self::forDay($at->format('Y-m-d')), 'label' => 'Expediente (o plantão começa às ' . $s . ')', 'until' => $next];
        }
        return ['active' => true, 'row' => self::forDay($day), 'label' => $weekend && $t >= $e ? 'Plantão de fim de semana' : 'Plantão noturno', 'until' => $until];
    }

    /**
     * Próxima troca de plantonista: quando termina o plantão de quem está no período atual e quando o seguinte assume.
     * @return array{row:?array,next:?array,ends:string,starts:string,begin:string}|null
     */
    public static function nextChange(?DateTimeImmutable $at = null): ?array
    {
        $at ??= new DateTimeImmutable('now');
        $cur = self::at($at)['row'] ?? self::forDay($at->format('Y-m-d'));
        if (!$cur) {
            return null;
        }
        $ends = self::at(new DateTimeImmutable($cur['date_end'] . ' 23:59'))['until'];
        $nextDay = (new DateTimeImmutable($cur['date_end']))->modify('+1 day')->format('Y-m-d');
        $next = self::forDay($nextDay);
        $weekend = (int) (new DateTimeImmutable($nextDay))->format('N') >= 6 || Feriados::isHoliday($nextDay);
        return ['row' => $cur, 'next' => $next, 'ends' => $ends, 'starts' => $nextDay . ' ' . ($weekend ? '00:00' : Equipe::setting('plantao_start')),
            'begin' => $cur['date_begin'] . ' 00:00'];
    }

    public static function save(array $in): int
    {
        global $DB;
        $b = (string) ($in['date_begin'] ?? '');
        $e = (string) ($in['date_end'] ?? '');
        $p = trim((string) ($in['person'] ?? ''));
        if ($p === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $b) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $e) || $e < $b) {
            throw new \RuntimeException('Informe o plantonista e um período válido (início e fim).');
        }
        $id = (int) ($in['id'] ?? 0);
        $row = ['person' => $p, 'phone' => trim((string) ($in['phone'] ?? '')), 'users_id' => (int) ($in['users_id'] ?? 0), 'date_begin' => $b, 'date_end' => $e,
            'note' => trim((string) ($in['note'] ?? '')), 'source' => 'manual', 'date_mod' => date('Y-m-d H:i:s')];
        if ($id) {
            $DB->update(self::TABLE, $row, ['id' => $id]);
        } else {
            $row['is_demo'] = (int) ($in['is_demo'] ?? 0);
            $DB->insert(self::TABLE, $row);
            $id = (int) $DB->insertId();
        }
        self::sync($id);
        return $id;
    }

    public static function delete(int $id): void
    {
        global $DB;
        $DB->delete(self::TABLE, ['id' => $id]);
    }

    /** Telefone mais recente conhecido da pessoa (para as linhas novas do rodízio). */
    public static function phoneOf(string $person): string
    {
        global $DB;
        $r = $DB->request(['SELECT' => ['phone'], 'FROM' => self::TABLE, 'WHERE' => ['person' => $person, ['phone' => ['<>', '']]], 'ORDER' => 'date_begin DESC', 'LIMIT' => 1])->current();
        return (string) ($r['phone'] ?? '');
    }

    /** Pessoas do rodízio, na ordem em que se revezam (pela última vez que entraram). */
    public static function order(): array
    {
        global $DB;
        $seen = [];
        foreach ($DB->request(['SELECT' => ['person', 'date_begin'], 'FROM' => self::TABLE, 'WHERE' => ['source' => ['planilha', 'manual']], 'ORDER' => 'date_begin DESC', 'LIMIT' => 40]) as $r) {
            if (!in_array($r['person'], $seen, true)) {
                $seen[] = $r['person'];
            }
            if (count($seen) >= 3) {
                break;
            }
        }
        return array_reverse($seen); // do que está há mais tempo sem entrar até o mais recente
    }

    /** Continua o rodízio semanal (segunda a domingo) até $until. @return int semanas criadas */
    public static function project(string $until): int
    {
        global $DB;
        $last = $DB->request(['FROM' => self::TABLE, 'ORDER' => 'date_end DESC', 'LIMIT' => 1])->current();
        $order = self::order();
        if (!$last || count($order) < 2) {
            return 0;
        }
        $person = $last['person'];
        $idx = array_search($person, $order, true);
        $idx = $idx === false ? count($order) - 1 : $idx;
        $cursor = new DateTimeImmutable($last['date_end']);
        // completa a semana da última linha
        $sun = $cursor->modify('sunday this week');
        $n = 0;
        $now = date('Y-m-d H:i:s');
        if ($sun > $cursor && $last['source'] !== 'manual') {
            $DB->update(self::TABLE, ['date_end' => $sun->format('Y-m-d'), 'date_mod' => $now], ['id' => $last['id']]);
            $cursor = $sun;
        }
        while ($cursor->format('Y-m-d') < $until) {
            $start = $cursor->modify('+1 day');
            $idx = ($idx + 1) % count($order);
            $p = $order[$idx];
            $DB->insert(self::TABLE, ['person' => $p, 'phone' => self::phoneOf($p), 'users_id' => 0, 'date_begin' => $start->format('Y-m-d'), 'date_end' => $start->modify('+6 days')->format('Y-m-d'),
                'note' => 'Rodízio semanal projetado: confirme', 'source' => 'projecao', 'date_mod' => $now, 'is_demo' => 0]);
            $cursor = $start->modify('+6 days');
            $n++;
        }
        return $n;
    }

    /** Importa os períodos do JSON gerado a partir da planilha (só se a tabela ainda está vazia). */
    public static function seed(): int
    {
        global $DB;
        $file = dirname(__DIR__) . '/tools/plantao_planilha.json';
        if (countElementsInTable(self::TABLE) > 0 || !is_readable($file)) {
            return 0;
        }
        $rows = json_decode((string) file_get_contents($file), true) ?: [];
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $r) {
            $DB->insert(self::TABLE, ['person' => $r['person'], 'phone' => '', 'users_id' => 0, 'date_begin' => $r['begin'], 'date_end' => $r['end'], 'note' => 'Planilha Plantão Suporte Clientes',
                'source' => 'planilha', 'date_mod' => $now, 'is_demo' => 0]);
        }
        self::project(date('Y-m-d', strtotime('+90 days')));
        return count($rows);
    }


    // ---------------------------------------------------------------- importação da planilha (.xlsx)

    private static function colIndex(string $ref): int
    {
        $n = 0;
        foreach (str_split(preg_replace('/[^A-Z]/', '', strtoupper($ref))) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n;
    }

    /**
     * Lê a planilha "Plantão Suporte Clientes" (.xlsx): em cada aba procura a linha "PLANTONISTA", as datas do cabeçalho
     * (a partir da coluna F) e, nas linhas dos plantonistas, as células com horário (15:00 = 18h às 09h) ou 1 dia (24 h).
     * Sem biblioteca externa: só ZipArchive e SimpleXML.
     * @return array<int,array{person:string,begin:string,end:string}> períodos (dias seguidos do mesmo plantonista viram um só)
     */
    public static function parseXlsx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Não consegui abrir o arquivo. Envie a planilha em .xlsx.');
        }
        $shared = [];
        if (($x = $zip->getFromName('xl/sharedStrings.xml')) !== false && ($sx = simplexml_load_string($x))) {
            foreach ($sx->si as $si) {
                $t = '';
                foreach ($si->xpath('.//*[local-name()="t"]') as $tt) {
                    $t .= (string) $tt;
                }
                $shared[] = $t;
            }
        }
        $days = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) || !($sx = simplexml_load_string((string) $zip->getFromIndex($i)))) {
                continue;
            }
            $grid = [];
            foreach ($sx->sheetData->row as $row) {
                foreach ($row->c as $c) {
                    $ref = (string) $c['r'];
                    $t = (string) $c['t'];
                    if ($t === 's') {
                        $v = $shared[(int) $c->v] ?? '';
                    } elseif ($t === 'inlineStr') {
                        $v = (string) $c->is->t;
                    } elseif ($t === 'str') {
                        $v = (string) $c->v;
                    } else {
                        $v = ((string) $c->v) === '' ? null : (float) $c->v;
                    }
                    if ($v !== null && $v !== '') {
                        $grid[(int) preg_replace('/\D/', '', $ref)][self::colIndex($ref)] = $v;
                    }
                }
            }
            $hdr = 0;
            for ($r = 1; $r < 40; $r++) {
                if (isset($grid[$r][1]) && is_string($grid[$r][1]) && mb_strtoupper(trim($grid[$r][1])) === 'PLANTONISTA') {
                    $hdr = $r;
                    break;
                }
            }
            if (!$hdr) {
                continue;
            }
            $dates = [];
            foreach ($grid[$hdr] as $col => $v) {
                if ($col >= 6 && is_float($v) && $v >= 45292 && $v < 60000) { // a partir de 01/01/2024
                    $dates[$col] = (new DateTimeImmutable('1899-12-30'))->modify('+' . (int) floor($v) . ' days')->format('Y-m-d');
                }
            }
            for ($r = $hdr + 2; $r < $hdr + 12; $r++) {
                $who = isset($grid[$r][1]) && is_string($grid[$r][1]) ? trim($grid[$r][1]) : '';
                if ($who === '') {
                    continue;
                }
                foreach ($dates as $col => $d) {
                    $v = $grid[$r][$col] ?? null;
                    if (is_float($v) && $v > 0 && $v <= 1) {
                        $days[$d] = mb_convert_case(mb_strtolower($who), MB_CASE_TITLE);
                    }
                }
            }
        }
        $zip->close();
        ksort($days);
        $out = [];
        foreach ($days as $d => $who) {
            $n = count($out);
            if ($n && $out[$n - 1]['person'] === $who && (new DateTimeImmutable($out[$n - 1]['end']))->modify('+1 day')->format('Y-m-d') === $d) {
                $out[$n - 1]['end'] = $d;
            } else {
                $out[] = ['person' => $who, 'begin' => $d, 'end' => $d];
            }
        }
        if (!$out) {
            throw new \RuntimeException('Não encontrei plantões nessa planilha. Confira se é a "Plantão Suporte Clientes" (com a linha PLANTONISTA e as datas no cabeçalho).');
        }
        return $out;
    }

    /** O que mudaria ao aplicar $periods: períodos novos, removidos (planilha/projeção a partir da primeira data) e preservados (lançados à mão). */
    public static function previewImport(array $periods): array
    {
        global $DB;
        $min = $periods[0]['begin'];
        $max = end($periods)['end'];
        $drop = 0;
        $keep = 0;
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['date_end' => ['>=', $min]]]) as $r) {
            $r['source'] === 'manual' ? $keep++ : $drop++;
        }
        return ['min' => $min, 'max' => $max, 'periods' => count($periods), 'drop' => $drop, 'keep' => $keep];
    }

    /**
     * Aplica a planilha: substitui os períodos da planilha e do rodízio projetado a partir da primeira data, mantém o que foi
     * lançado à mão e os telefones já conhecidos, e continua o rodízio dali em diante.
     * @return array{imported:int,projected:int}
     */
    public static function applyImport(array $periods): array
    {
        global $DB;
        $min = $periods[0]['begin'];
        $phones = [];
        foreach ($DB->request(['SELECT' => ['person', 'phone', 'users_id'], 'FROM' => self::TABLE, 'WHERE' => [['phone' => ['<>', '']]], 'ORDER' => 'date_begin']) as $r) {
            $phones[mb_strtolower($r['person'])] = $r['phone'];
        }
        $DB->delete(self::TABLE, ['source' => ['planilha', 'projecao'], ['date_end' => ['>=', $min]]]);
        $now = date('Y-m-d H:i:s');
        foreach ($periods as $p) {
            $DB->insert(self::TABLE, ['person' => $p['person'], 'phone' => $phones[mb_strtolower($p['person'])] ?? '', 'users_id' => Equipe::matchUser($p['person']), 'date_begin' => $p['begin'], 'date_end' => $p['end'],
                'note' => 'Planilha Plantão Suporte Clientes', 'source' => 'planilha', 'date_mod' => $now, 'is_demo' => 0]);
        }
        $projected = self::project(date('Y-m-d', strtotime('+' . max(90, (int) Equipe::setting('auto_extend_days')) . ' days')));
        return ['imported' => count($periods), 'projected' => $projected];
    }

    /** Semanas de plantão por pessoa nos últimos 12 meses (equilíbrio do rodízio). @return array<string,int> */
    public static function balance(): array
    {
        $out = [];
        $from = date('Y-m-d', strtotime('-365 days'));
        foreach (self::range($from, date('Y-m-d')) as $r) {
            $days = (int) ((strtotime(min($r['date_end'], date('Y-m-d'))) - strtotime(max($r['date_begin'], $from))) / 86400) + 1;
            $out[$r['person']] = ($out[$r['person']] ?? 0) + max(0, $days);
        }
        arsort($out);
        return $out;
    }

    /** Liga a pessoa ao usuário do GLPI quando o nome casa (telefone vem do cadastro do usuário). */
    private static function sync(int $id): void
    {
        global $DB;
        $r = self::get($id);
        if ($r && !$r['users_id']) {
            $uid = Equipe::matchUser($r['person']);
            if ($uid) {
                $DB->update(self::TABLE, ['users_id' => $uid], ['id' => $id]);
            }
        }
    }

    /** Telefone: o lançado ou o do cadastro do usuário ligado. */
    public static function phone(array $r): string
    {
        if ($r['phone'] !== '') {
            return $r['phone'];
        }
        if ($r['users_id']) {
            $u = new \User();
            if ($u->getFromDB((int) $r['users_id'])) {
                return (string) ($u->fields['mobile'] ?: $u->fields['phone']);
            }
        }
        return '';
    }
}
