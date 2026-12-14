<?php

namespace GlpiPlugin\Datacenter360;

use Config;
use GlpiPlugin\Escalations\Api;

/**
 * Cobrança de chamados: chamado em aberto sem interação (acompanhamento, tarefa ou solução) há mais
 * de N dias entra na cobrança. A rotina de hora em hora gera o PDF sempre que um chamado passa do prazo.
 */
class Cobranca
{
    public const HISTORY = 'glpi_plugin_datacenter360_cobrancas';
    public const HOLDERS = 'glpi_plugin_datacenter360_cobranca_resp';

    public const PERIODS = [
        'all' => 'Todos os chamados em aberto',
        '7'   => 'Abertos nos últimos 7 dias',
        '15'  => 'Abertos nos últimos 15 dias',
        '30'  => 'Abertos nos últimos 30 dias',
        'old' => 'Mais antigos (abertos há mais de 30 dias)',
    ];

    public static function settings(): array
    {
        $v = Config::getConfigurationValues(Equipe::CTX, ['cob_days', 'cob_period', 'cob_auto']);
        $period = (string) ($v['cob_period'] ?? 'all');
        return [
            'days'   => max(1, min(365, (int) ($v['cob_days'] ?? 3) ?: 3)),
            'period' => isset(self::PERIODS[$period]) ? $period : 'all',
            'auto'   => (string) ($v['cob_auto'] ?? '1') !== '0',
        ];
    }

    public static function saveSettings(array $in): void
    {
        $period = (string) ($in['period'] ?? 'all');
        Config::setConfigurationValues(Equipe::CTX, [
            'cob_days'   => max(1, min(365, (int) ($in['days'] ?? 3) ?: 3)),
            'cob_period' => isset(self::PERIODS[$period]) ? $period : 'all',
            'cob_auto'   => empty($in['auto']) ? '0' : '1',
        ]);
    }

    /**
     * Chamados em aberto com a situação da cobrança calculada.
     * @return array{at:int,days:int,tickets:array<int,array>}
     */
    public static function tickets(bool $fresh = false): array
    {
        global $DB;
        $data = CobrancaFonte::load($fresh);
        $days = self::settings()['days'];
        $now = time();
        $seen = [];
        foreach ($DB->request(['FROM' => self::HOLDERS]) as $r) {
            $seen[(int) $r['tickets_id']] = $r;
        }
        foreach ($data['tickets'] as $id => &$t) {
            $last = null;
            foreach ($t['events'] as $e) {
                if ($last === null || $e['ts'] >= $last['ts']) {
                    $last = $e;
                }
            }
            $t['last'] = $last;
            $t['last_ts'] = $last['ts'] ?? $t['opened'];
            $t['idle_days'] = (int) floor(max(0, $now - $t['last_ts']) / 86400);
            $t['age_days'] = (int) floor(max(0, $now - $t['opened']) / 86400);
            $t['stale'] = $now - $t['last_ts'] > $days * 86400;
            $t['late'] = $t['due'] !== null && $t['due'] < $now;
            $t['area'] = implode(', ', $t['groups']) ?: (implode(', ', $t['techs']) ?: 'Sem responsável');
            $t['holder'] = implode(' · ', array_filter([implode(', ', $t['groups']), implode(', ', $t['techs'])])) ?: 'Sem responsável';
            $t['since'] = self::since((int) $id, $t, $seen[(int) $id] ?? null);
        }
        unset($t);
        uasort($data['tickets'], fn ($a, $b) => $b['idle_days'] <=> $a['idle_days'] ?: $a['opened'] <=> $b['opened']);
        return ['at' => $data['at'], 'days' => $days, 'tickets' => $data['tickets']];
    }

    /**
     * Desde quando o chamado está com o responsável atual: histórico do GLPI quando existe; senão o NOC 360
     * passa a anotar (e diz que antes disso não sabe).
     */
    private static function since(int $id, array $t, ?array $row): array
    {
        global $DB;
        $key = md5($t['holder']);
        if (!$row) {
            $row = ['holder' => $key, 'since' => date('Y-m-d H:i:s'), 'exact' => 0];
            $DB->updateOrInsert(self::HOLDERS, $row, ['tickets_id' => $id]);
        } elseif ($row['holder'] !== $key) {
            $row = ['holder' => $key, 'since' => date('Y-m-d H:i:s'), 'exact' => 1];
            $DB->update(self::HOLDERS, $row, ['tickets_id' => $id]);
        }
        if ($t['assigned_at']) {
            return ['ts' => $t['assigned_at'], 'text' => 'desde ' . self::dt($t['assigned_at'])];
        }
        $ts = strtotime($row['since']);
        return ['ts' => $ts, 'text' => (int) $row['exact'] ? 'desde ' . self::dt($ts) . ' (mudança vista pelo NOC 360)' : 'já estava em ' . self::dt($ts) . ' (o GLPI não informou o início)'];
    }

    public static function dt(?int $ts): string
    {
        return $ts ? date('d/m/Y H:i', $ts) : '—';
    }

    public static function inPeriod(array $t, string $period): bool
    {
        if ($period === 'all') {
            return true;
        }
        $age = time() - $t['opened'];
        return $period === 'old' ? $age > 30 * 86400 : $age <= (int) $period * 86400;
    }

    /** @param array{period?:string,only?:string,client?:string,area?:string,ticket?:int} $f */
    public static function filter(array $tickets, array $f): array
    {
        if (!empty($f['ticket'])) {
            return array_filter($tickets, fn ($t) => $t['id'] === (int) $f['ticket']);
        }
        return array_filter($tickets, fn ($t) => self::inPeriod($t, $f['period'] ?? 'all')
            && (($f['only'] ?? 'stale') !== 'stale' || $t['stale'])
            && (($f['client'] ?? '') === '' || $t['client'] === $f['client'])
            && (($f['area'] ?? '') === '' || $t['area'] === $f['area']));
    }

    public static function dir(): string
    {
        $dir = GLPI_PLUGIN_DOC_DIR . '/datacenter360';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        return $dir;
    }

    /**
     * Gera o PDF automático quando algum chamado passou do prazo e ainda não tinha saído em cobrança
     * (uma nova interação zera a contagem; se passar do prazo de novo, entra de novo).
     * @return int chamados novos na cobrança gerada (0 = nada a fazer)
     */
    public static function autoRun(bool $fresh = true): int
    {
        global $DB;
        $data = self::tickets($fresh);
        self::syncEscalations($data['tickets']);
        $set = self::settings();
        if (!$set['auto']) {
            return 0;
        }
        $list = self::filter($data['tickets'], ['period' => $set['period'], 'only' => 'stale']);
        $charged = [];
        foreach ($DB->request(['SELECT' => ['tickets'], 'FROM' => self::HISTORY, 'ORDER' => 'id DESC', 'LIMIT' => 500]) as $r) {
            foreach ((array) json_decode((string) $r['tickets'], true) as $key) {
                $charged[$key] = true;
            }
        }
        $new = [];
        foreach ($list as $t) {
            if (!isset($charged[$t['id'] . ':' . $t['last_ts']])) {
                $new[] = $t['id'];
            }
        }
        if (!$new) {
            return 0;
        }
        $pdf = CobrancaPdf::build($list, ['days' => $data['days'], 'period' => $set['period'], 'who' => 'Geração automática', 'new' => $new, 'at' => $data['at'],
            'all' => self::filter($data['tickets'], ['period' => $set['period'], 'only' => 'all'])]);
        $file = 'cobranca-' . date('Ymd-His') . '.pdf';
        file_put_contents(self::dir() . '/' . $file, $pdf);
        $DB->insert(self::HISTORY, [
            'date_creation' => date('Y-m-d H:i:s'), 'days' => $data['days'], 'period' => $set['period'], 'total' => count($list), 'new_count' => count($new),
            'filename' => $file, 'tickets' => json_encode(array_values(array_map(fn ($t) => $t['id'] . ':' . $t['last_ts'], $list))),
        ]);
        self::notifyAnalysts((int) $DB->insertId(), array_values($list), count($new), $data['days']);
        return count($new);
    }

    /**
     * Quem cobra: o analista do turno atual; se ele não estiver ligado a um usuário do GLPI, todos os analistas ligados.
     * @return int[] ids de usuário do GLPI (vazio = ninguém ligado)
     */
    public static function recipients(): array
    {
        $onShift = (int) (Equipe::get((int) (Escala::at()['analysts_id'] ?? 0))['users_id'] ?? 0);
        if ($onShift) {
            return [$onShift];
        }
        return array_values(array_unique(array_filter(array_map(fn ($a) => (int) $a['users_id'], Equipe::all()))));
    }

    /** Pop-up do Escalations (se ativo) avisando que há PDF novo para cobrar. Um por PDF e por pessoa. */
    public static function notifyAnalysts(int $historyId, array $list, int $new, int $days): int
    {
        if (!Escalate::on()) {
            return 0;
        }
        try {
            $ids = implode(', ', array_column($list, 'id'));
            return Api::notify(['plugin' => 'datacenter360', 'type' => 'cobranca_gerada', 'key' => (string) $historyId, 'users' => self::recipients(), 'label' => 'Cobrança de chamados',
                'title' => 'PDF de cobrança gerado: cobre as áreas (' . count($list) . ' chamado(s) parado(s))', 'tone' => 'warning',
                'summary' => "$new chamado(s) passaram de $days dia(s) sem interação. Chamados: $ids.",
                'url' => '/plugins/datacenter360/front/cobranca.php?hist=' . $historyId]);
        } catch (\Throwable $e) {
            trigger_error('NOC 360/Escalations: ' . $e->getMessage(), E_USER_WARNING);
            return 0;
        }
    }

    public static function history(int $limit = 20): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::HISTORY, 'ORDER' => 'id DESC', 'LIMIT' => $limit]), false);
    }

    /** Escalations (se ativo): abre para o chamado parado e encerra quando volta a ter interação ou fecha. */
    private static function syncEscalations(array $tickets): void
    {
        global $DB;
        if (!Escalate::on()) {
            return;
        }
        try {
            Escalate::ensureRule(); // o Escalations pode ter sido instalado depois do NOC 360
            $users = self::recipients();
            // reserva do nível de gestão quando ninguém acionado tem gestor cadastrado: os demais analistas
            $backup = array_values(array_diff(array_filter(array_map(fn ($a) => (int) $a['users_id'], Equipe::all())), $users));
            foreach ($DB->request(['FROM' => self::HOLDERS]) as $r) {
                $id = (int) $r['tickets_id'];
                $t = $tickets[$id] ?? null;
                if ($t && $t['stale']) {
                    Api::escalate(['plugin' => 'datacenter360', 'type' => 'chamado_sem_interacao', 'key' => (string) $id, 'label' => 'Chamado do NOC sem interação',
                        'severity' => max(1, min(5, $t['priority_id'])), 'title' => "Chamado $id sem interação há {$t['idle_days']} dia(s)",
                        'summary' => $t['title'] . ' · ' . $t['holder'], 'users' => $users, 'fallback' => $backup, 'url' => '/plugins/datacenter360/front/cobranca.php?only=all&ticket=' . $id]);
                    $DB->update(self::HOLDERS, ['escalated' => 1], ['tickets_id' => $id]);
                } elseif ((int) $r['escalated']) {
                    Api::resolve('datacenter360', 'chamado_sem_interacao', (string) $id, $t ? 'Chamado teve interação' : 'Chamado encerrado');
                    $DB->update(self::HOLDERS, ['escalated' => 0], ['tickets_id' => $id]);
                }
            }
        } catch (\Throwable $e) {
            trigger_error('NOC 360/Escalations: ' . $e->getMessage(), E_USER_WARNING);
        }
    }
}
