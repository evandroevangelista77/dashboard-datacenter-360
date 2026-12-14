<?php

namespace GlpiPlugin\Datacenter360;

use Config;

/**
 * Analistas do NOC (a mesma lista do quadro de horas e dos MTTD/MTTR do painel) e os ajustes da escala.
 * Na instalação a lista nasce do config do painel ("trackingtime" → "users"); depois é editada em Equipe e horários.
 */
class Equipe
{
    public const TABLE = 'glpi_plugin_datacenter360_analysts';
    public const CTX   = 'plugin:datacenter360';

    /** Tipos de escala: 12x36 entra no rodízio de turnos; 8x5 trabalha nos dias da semana marcados, em horário comercial. */
    public const SCHEDS = ['12x36' => '12x36 · rodízio', '8x5' => '8x5 · comercial'];
    public const WEEKDAYS = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'];

    public const COLORS = ['#f59e0b', '#3b82f6', '#22c55e', '#a855f7', '#ef4444', '#14b8a6', '#ec4899', '#64748b'];

    public const DEFAULTS = [
        'shift_day'        => '07:00',      // turno do dia: 07:00 às 19:00
        'shift_night'      => '19:00',      // turno da noite: 19:00 às 07:00
        'pair_a_day'       => '',           // dupla A: analista do dia / da noite
        'pair_a_night'     => '',
        'pair_b_day'       => '',
        'pair_b_night'     => '',
        'pair_anchor'      => '2026-06-01', // dia em que a dupla A trabalha (alterna a cada dia)
        'cover_id'         => '',           // analista de cobertura (entra no lugar de quem está de férias)
        'min_staff'        => '3',          // mínimo de analistas disponíveis; abaixo disso o pedido de férias é avisado
        'plantao_start'    => '18:00',      // plantão de dia útil: 18:00 às 09:00; fim de semana: 24 h
        'plantao_end'      => '09:00',
        'office_start'     => '08:00',      // horário padrão da escala 8x5
        'office_end'       => '17:00',
        'auto_extend_days' => '60',         // a rotina diária completa a escala até esta quantidade de dias à frente
    ];

    public static function setting(string $key): string
    {
        $v = Config::getConfigurationValues(self::CTX, [$key])[$key] ?? null;
        return ($v === null || $v === '') ? (string) (self::DEFAULTS[$key] ?? '') : (string) $v;
    }

    public static function saveSettings(array $in): void
    {
        $vals = [];
        foreach (array_keys(self::DEFAULTS) as $k) {
            if (array_key_exists($k, $in)) {
                $vals[$k] = trim((string) $in[$k]);
            }
        }
        if ($vals) {
            Config::setConfigurationValues(self::CTX, $vals);
        }
    }

    /** @return array<int,array> id => linha */
    public static function all(bool $onlyActive = true): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $onlyActive ? ['is_active' => 1] : [], 'ORDER' => ['sort', 'name']]) as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    public static function get(int $id): ?array
    {
        return self::all(false)[$id] ?? null;
    }

    public static function byUser(int $uid): ?array
    {
        foreach (self::all() as $a) {
            if ((int) $a['users_id'] === $uid) {
                return $a;
            }
        }
        return null;
    }

    public static function name(int $id): string
    {
        return $id ? (self::get($id)['name'] ?? '#' . $id) : '—';
    }

    /** Horário do analista no turno ("07:00–19:00"): o dele, se cadastrado, ou o padrão do turno. */
    public static function isOffice(?array $a): bool
    {
        return ($a['sched'] ?? '12x36') === '8x5';
    }

    /** Dias da semana (1=seg … 7=dom) em que o analista 8x5 trabalha. */
    public static function workDays(?array $a): array
    {
        $d = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($a['work_days'] ?? '1,2,3,4,5'))), fn ($n) => $n >= 1 && $n <= 7)));
        sort($d);
        return $d;
    }

    public static function hours(?array $a, string $shift): string
    {
        $s = $a['h_start'] ?? '';
        $e = $a['h_end'] ?? '';
        if ($s === '' || $e === '') {
            if ($shift === 'C' || self::isOffice($a)) {
                return self::setting('office_start') . '–' . self::setting('office_end');
            }
            [$s, $e] = $shift === 'D' ? [self::setting('shift_day'), self::setting('shift_night')] : [self::setting('shift_night'), self::setting('shift_day')];
        }
        return $s . '–' . $e;
    }

    public static function first(string $name): string
    {
        return explode(' ', trim($name))[0];
    }

    /** Nome curto para as células (primeiro nome, em maiúsculas). */
    public static function short(int $id): string
    {
        return $id ? mb_strtoupper(self::first(self::name($id))) : '—';
    }

    public static function color(array $a): string
    {
        return $a['color'] ?: self::COLORS[((int) $a['id']) % count(self::COLORS)];
    }

    public static function save(array $in): int
    {
        global $DB;
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('Informe o nome do analista.');
        }
        $id = (int) ($in['id'] ?? 0);
        $row = [
            'name'      => $name,
            'users_id'  => (int) ($in['users_id'] ?? 0),
            'email'     => trim((string) ($in['email'] ?? '')),
            'phone'     => trim((string) ($in['phone'] ?? '')),
            'role'      => trim((string) ($in['role'] ?? '')),
            'h_start'   => preg_match('/^\d{2}:\d{2}$/', (string) ($in['h_start'] ?? '')) ? $in['h_start'] : '',
            'h_end'     => preg_match('/^\d{2}:\d{2}$/', (string) ($in['h_end'] ?? '')) ? $in['h_end'] : '',
            'sched'     => ($in['sched'] ?? '12x36') === '8x5' ? '8x5' : '12x36',
            'work_days' => implode(',', array_values(array_unique(array_filter(array_map('intval', (array) ($in['work_days'] ?? [])), fn ($n) => $n >= 1 && $n <= 7)))) ?: '1,2,3,4,5',
            'color'     => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($in['color'] ?? '')) ? $in['color'] : '',
            'is_active' => $id ? (int) !empty($in['is_active']) : 1,
            'date_mod'  => date('Y-m-d H:i:s'),
        ];
        if ($id) {
            $DB->update(self::TABLE, $row, ['id' => $id]);
            return $id;
        }
        $row['sort'] = count(self::all(false)) + 1;
        $row['date_creation'] = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, $row);
        return (int) $DB->insertId();
    }

    /** Procura o usuário do GLPI pelo nome (primeiro e último nome do analista dentro do nome completo). */
    public static function matchUser(string $name): int
    {
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($name))), fn ($w) => mb_strlen($w) > 2));
        if (!$words) {
            return 0;
        }
        $first = $words[0];
        $last = end($words);
        foreach (Ui::users() as $id => $full) {
            $f = mb_strtolower($full);
            if (str_contains($f, $first) && str_contains($f, $last)) {
                return (int) $id;
            }
        }
        return 0;
    }

    /** Instalação: lista os analistas a partir do config do painel (chave trackingtime) e liga cada um ao usuário do GLPI (não mexe se já existem). */
    public static function seed(): void
    {
        global $DB;
        if (countElementsInTable(self::TABLE) > 0) {
            return;
        }
        $cfg = is_readable('/etc/datacenter360/config.php') ? (static fn () => require '/etc/datacenter360/config.php')() : [];
        $users = (array) (($cfg['trackingtime'] ?? [])['users'] ?? []);
        $i = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($users as $tt => $name) {
            $DB->insert(self::TABLE, ['name' => $name, 'tt_id' => (int) $tt, 'users_id' => self::matchUser((string) $name), 'color' => self::COLORS[$i % count(self::COLORS)],
                'is_active' => 1, 'sort' => ++$i, 'date_creation' => $now, 'date_mod' => $now]);
        }
        // duplas e cobertura são escolhidas em Configurações
    }
}
