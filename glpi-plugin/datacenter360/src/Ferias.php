<?php

namespace GlpiPlugin\Datacenter360;

use DateTimeImmutable;
use Session;

/**
 * Férias do time do NOC (mesmo fluxo do RH: o analista pede, a coordenação aprova ou reprova e o calendário mostra a equipe).
 * Ao aprovar, a escala do período é refeita com o analista de cobertura.
 */
class Ferias
{
    public const TABLE = 'glpi_plugin_datacenter360_ferias';

    public const PENDING  = 2;
    public const APPROVED = 3;
    public const REJECTED = 4;
    public const CANCELED = 5;

    public const STATUSES = [
        self::PENDING  => ['Aguardando aprovação', '#f59e0b', 'ti-hourglass'],
        self::APPROVED => ['Aprovadas', '#22c55e', 'ti-circle-check'],
        self::REJECTED => ['Reprovadas', '#ef4444', 'ti-circle-x'],
        self::CANCELED => ['Canceladas', '#94a3b8', 'ti-ban'],
    ];

    public static function get(int $id): ?array
    {
        global $DB;
        return $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current() ?: null;
    }

    /** Pedidos que se tocam com o período (pendentes e aprovados, ou todos se $status = null). */
    public static function between(string $from, string $to, ?array $status = [self::PENDING, self::APPROVED]): array
    {
        global $DB;
        $w = [['date_begin' => ['<=', $to]], ['date_end' => ['>=', $from]]];
        if ($status) {
            $w['status'] = $status;
        }
        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => $w, 'ORDER' => 'date_begin']), false);
    }

    /** O analista está de férias aprovadas neste dia? */
    public static function onLeave(int $aid, string $day, bool $includePending = false): bool
    {
        foreach (self::between($day, $day, $includePending ? [self::PENDING, self::APPROVED] : [self::APPROVED]) as $r) {
            if ((int) $r['analysts_id'] === $aid) {
                return true;
            }
        }
        return false;
    }

    /** Cobertura combinada para este analista neste dia: id de quem cobre, ou 0 (vale então o analista padrão). */
    public static function coverFor(int $aid, string $day): int
    {
        foreach (self::between($day, $day, [self::APPROVED]) as $r) {
            if ((int) $r['analysts_id'] === $aid && (int) $r['cover_id'] > 0
                && $day >= ($r['cover_begin'] ?: $r['date_begin']) && $day <= ($r['cover_end'] ?: $r['date_end'])) {
                return (int) $r['cover_id'];
            }
        }
        return 0;
    }

    /** Define quem cobre as férias e em que período (por padrão, as férias inteiras) e refaz a escala do trecho. */
    public static function setCover(int $id, int $coverId, string $begin, string $end): void
    {
        global $DB;
        $f = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id]])->current();
        if (!$f) {
            throw new \RuntimeException('Férias não encontradas.');
        }
        if ($coverId === (int) $f['analysts_id']) {
            throw new \RuntimeException('Quem está de férias não pode cobrir a si mesmo.');
        }
        if ($coverId && (!Equipe::get($coverId) || Equipe::isOffice(Equipe::get($coverId)))) {
            throw new \RuntimeException('Escolha um analista do rodízio (12x36) para a cobertura.');
        }
        $begin = $begin ?: $f['date_begin'];
        $end = $end ?: $f['date_end'];
        if ($begin < $f['date_begin'] || $end > $f['date_end'] || $end < $begin) {
            throw new \RuntimeException('O período da cobertura precisa ficar dentro das férias (' . Ui::date($f['date_begin']) . ' a ' . Ui::date($f['date_end']) . ').');
        }
        $DB->update(self::TABLE, ['cover_id' => $coverId, 'cover_begin' => $coverId ? $begin : null, 'cover_end' => $coverId ? $end : null, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        Escala::refresh($f['date_begin'], $f['date_end']);
    }

    public static function days(string $begin, string $end): int
    {
        return (int) (new DateTimeImmutable($begin))->diff(new DateTimeImmutable($end))->format('%a') + 1;
    }

    /** Pode pedir/lançar para este analista? Coordenação, ou o próprio analista ligado ao seu usuário. */
    public static function canRequestFor(int $aid): bool
    {
        if (Access::canUpdate()) {
            return true;
        }
        $me = Access::myAnalyst();
        return $me !== null && (int) $me['id'] === $aid;
    }

    /**
     * Avisos antes de aprovar: colegas no mesmo período e dias com equipe abaixo do mínimo.
     * @return array{names:string[],low:string[],affected:int}
     */
    public static function check(int $aid, string $begin, string $end, int $ignoreId = 0): array
    {
        $names = [];
        $off = []; // dia => analistas fora
        foreach (self::between($begin, $end) as $r) {
            if ((int) $r['id'] === $ignoreId || (int) $r['analysts_id'] === $aid) {
                continue;
            }
            $names[(int) $r['analysts_id']] = Equipe::first(Equipe::name((int) $r['analysts_id']));
            for ($d = new DateTimeImmutable(max($begin, $r['date_begin'])), $e = new DateTimeImmutable(min($end, $r['date_end'])); $d <= $e; $d = $d->modify('+1 day')) {
                $off[$d->format('Y-m-d')][(int) $r['analysts_id']] = true;
            }
        }
        $total = count(Equipe::all());
        $min = (int) Equipe::setting('min_staff');
        $low = [];
        for ($d = new DateTimeImmutable($begin), $e = new DateTimeImmutable($end); $d <= $e; $d = $d->modify('+1 day')) {
            $avail = $total - count($off[$d->format('Y-m-d')] ?? []) - 1;
            if ($avail < $min) {
                $low[] = $d->format('d/m');
            }
        }
        $affected = 0;
        foreach (Escala::range($begin, $end) as $shifts) {
            foreach ($shifts as $r) {
                $affected += (int) $r['analysts_id'] === $aid ? 1 : 0;
            }
        }
        return ['names' => array_values($names), 'low' => $low, 'affected' => $affected];
    }

    public static function create(array $in): int
    {
        global $DB;
        $aid = (int) ($in['analysts_id'] ?? 0);
        $begin = (string) ($in['date_begin'] ?? '');
        $end = (string) ($in['date_end'] ?? '');
        if (!Equipe::get($aid)) {
            throw new \RuntimeException('Escolha o analista.');
        }
        if (!self::canRequestFor($aid)) {
            throw new \RuntimeException('Você só pode pedir as próprias férias.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $begin) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            throw new \RuntimeException('Informe o início e o fim das férias.');
        }
        if ($end < $begin) {
            throw new \RuntimeException('O fim não pode ser antes do início.');
        }
        foreach (self::between($begin, $end) as $r) {
            if ((int) $r['analysts_id'] === $aid) {
                throw new \RuntimeException('Já existe um pedido deste analista que cobre parte deste período (' . Ui::period($r['date_begin'], $r['date_end']) . ').');
            }
        }
        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, ['analysts_id' => $aid, 'date_begin' => $begin, 'date_end' => $end, 'days' => self::days($begin, $end), 'status' => self::PENDING,
            'comment' => trim((string) ($in['comment'] ?? '')), 'users_id_request' => (int) Session::getLoginUserID(), 'is_demo' => (int) ($in['is_demo'] ?? 0),
            'date_creation' => $now, 'date_mod' => $now]);
        $id = (int) $DB->insertId();
        Escalate::syncFerias($id);
        return $id;
    }

    /** approve | reject | cancel */
    public static function transition(int $id, string $action, string $comment = ''): string
    {
        global $DB;
        $f = self::get($id) ?? throw new \RuntimeException('Pedido não encontrado.');
        $st = (int) $f['status'];
        $me = (int) Session::getLoginUserID();
        $mine = ($mineA = Access::myAnalyst()) && (int) $mineA['id'] === (int) $f['analysts_id'];
        $now = date('Y-m-d H:i:s');
        if ($action === 'cancel') {
            if (!in_array($st, [self::PENDING, self::APPROVED], true) || !(Access::canUpdate() || $mine || (int) $f['users_id_request'] === $me)) {
                throw new \RuntimeException('Você não pode cancelar este pedido.');
            }
            $DB->update(self::TABLE, ['status' => self::CANCELED, 'date_mod' => $now], ['id' => $id]);
            if ($st === self::APPROVED) {
                Escala::refresh($f['date_begin'], $f['date_end']);
            }
            Escalate::syncFerias($id);
            return 'Pedido cancelado.';
        }
        if ($st !== self::PENDING) {
            throw new \RuntimeException('Este pedido já foi decidido.');
        }
        if (!Access::canApprove()) {
            throw new \RuntimeException('Você não tem o direito de aprovar férias.');
        }
        if ($mine && !Access::canUpdate()) {
            throw new \RuntimeException('Quem pede as férias não aprova o próprio pedido.');
        }
        if ($action === 'reject' && trim($comment) === '') {
            throw new \RuntimeException('Escreva o motivo para reprovar.');
        }
        $new = $action === 'approve' ? self::APPROVED : self::REJECTED;
        $DB->update(self::TABLE, ['status' => $new, 'users_id_decider' => $me, 'decided_at' => $now, 'decision_comment' => trim($comment), 'date_mod' => $now], ['id' => $id]);
        if ($new === self::APPROVED) {
            Escala::refresh($f['date_begin'], $f['date_end']);
        }
        Escalate::syncFerias($id);
        return $new === self::APPROVED ? 'Férias aprovadas. A escala do período foi refeita com a cobertura.' : 'Pedido reprovado.';
    }

    /** Analistas de férias hoje (aprovadas) e quem sai nos próximos $days dias. */
    public static function now(int $days = 30): array
    {
        $today = date('Y-m-d');
        $on = $soon = [];
        foreach (self::between($today, date('Y-m-d', strtotime("+$days days")), [self::APPROVED]) as $r) {
            if ($r['date_begin'] <= $today) {
                $on[] = $r;
            } else {
                $soon[] = $r;
            }
        }
        return [$on, $soon];
    }
}
