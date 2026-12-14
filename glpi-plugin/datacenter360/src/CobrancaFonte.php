<?php

namespace GlpiPlugin\Datacenter360;

use RuntimeException;

/**
 * Lê os chamados em aberto (só leitura) no mesmo escopo do painel: banco do próprio GLPI ou,
 * quando o config do painel manda (glpi_mode = rest), a API REST do GLPI de origem.
 * O resultado detalhado de cada chamado fica em cache enquanto a data de atualização dele não muda.
 */
class CobrancaFonte
{
    private const STATUS = [1 => 'Novo', 2 => 'Em atendimento', 3 => 'Planejado', 4 => 'Pendente', 5 => 'Solucionado', 6 => 'Fechado'];
    private const PRIORITY = [1 => 'Muito baixa', 2 => 'Baixa', 3 => 'Média', 4 => 'Alta', 5 => 'Muito alta', 6 => 'Crítica'];

    private static ?array $cfg = null;
    private array $names = [];
    private array $rest = [];
    private string $session = '';

    /** Mesmo config.php do painel, com os ajustes salvos por cima. */
    public static function config(): array
    {
        if (self::$cfg === null) {
            $cfg = is_readable('/etc/datacenter360/config.php') ? (static fn () => require '/etc/datacenter360/config.php')() : [];
            $ovr = is_readable('/var/lib/datacenter360/config.json') ? json_decode((string) file_get_contents('/var/lib/datacenter360/config.json'), true) : null;
            foreach (['glpi_front', 'glpi_entity_prefix'] as $k) {
                if (!empty($ovr[$k])) {
                    $cfg[$k] = $ovr[$k];
                }
            }
            self::$cfg = (array) $cfg;
        }
        return self::$cfg;
    }

    private static function cacheFile(): string
    {
        return GLPI_TMP_DIR . '/noc360_cobranca.json';
    }

    /** @return array{at:int,tickets:array<int,array>} chamados em aberto, com cache de 5 minutos */
    public static function load(bool $fresh = false): array
    {
        $file = self::cacheFile();
        $old = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!$fresh && $old && time() - (int) $old['at'] < 300) {
            return $old;
        }
        $self = new self();
        $tickets = (self::config()['glpi_mode'] ?? 'db') === 'rest' ? $self->fromRest($old['tickets'] ?? []) : $self->fromDb();
        $out = ['at' => time(), 'tickets' => $tickets];
        @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        @chmod($file, 0600);
        return $out;
    }

    public static function plain(?string $html): string
    {
        $t = html_entity_decode((string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace(['#<(br|/p|/div|/li|/tr|/h\d)\b[^>]*>#i', '#<li\b[^>]*>#i', '#<img\b[^>]*>#i'], ["\n", '• ', ' [imagem] '], $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace(['/[ \t\x{00A0}]+/u', '/\s*\n\s*(\n\s*)+/', '/\n /'], [' ', "\n", "\n"], $t);
        return mb_strimwidth(trim((string) $t), 0, 4000, '…');
    }

    private static function ts(?string $date): ?int
    {
        if (!$date) {
            return null;
        }
        $tz = new \DateTimeZone(self::config()['timezone'] ?? date_default_timezone_get());
        return (new \DateTimeImmutable($date, $tz))->getTimestamp();
    }

    /** Cliente a partir do caminho da entidade (mesmas regras do painel). */
    private static function clientOf(string $path): string
    {
        $cfg = self::config();
        $up = static fn (array $a) => array_map('mb_strtoupper', $a);
        $p = explode(' > ', $path);
        $roots = $up($cfg['client_root_markers'] ?? []);
        foreach ($p as $i => $x) {
            $level = mb_strtoupper(trim($x));
            if (isset($p[$i + 1]) && ($roots ? in_array($level, $roots, true) : str_starts_with($level, 'CLIENTES'))) {
                return $p[$i + 1];
            }
        }
        foreach ($p as $i => $x) {
            if ($i > 0 && in_array(mb_strtoupper(trim($x)), $up($cfg['client_child_markers'] ?? []), true)) {
                return $p[$i - 1];
            }
        }
        $i = count($p) - 1;
        while ($i > 0 && preg_match('/^[\d.\s\-–]+$/u', $p[$i])) {
            $i--;
        }
        return $p[$i];
    }

    private function url(int $id): string
    {
        global $CFG_GLPI;
        $base = self::config()['glpi_front'] ?? '' ?: ($CFG_GLPI['url_base'] ?? '');
        return rtrim((string) $base, '/') . '/front/ticket.form.php?id=' . $id;
    }

    private function ticket(array $t): array
    {
        $st = (int) $t['status'];
        $entity = html_entity_decode((string) $t['entity']);
        return [
            'id' => (int) $t['id'], 'title' => html_entity_decode((string) $t['name']), 'description' => self::plain($t['content']),
            'status_id' => $st, 'status' => self::STATUS[$st] ?? (string) $st, 'priority_id' => (int) $t['priority'], 'priority' => self::PRIORITY[(int) $t['priority']] ?? '—',
            'type' => (int) $t['type'] === 2 ? 'Requisição' : 'Incidente', 'entity' => $entity, 'client' => self::clientOf($entity),
            'category' => html_entity_decode((string) $t['category']), 'opened' => self::ts($t['date']), 'updated' => self::ts($t['date_mod']) ?? self::ts($t['date']),
            'updated_by' => (string) $t['updated_by'], 'waiting_since' => $st === 4 ? self::ts($t['begin_waiting_date']) : null, 'due' => self::ts($t['time_to_resolve']),
            'techs' => $t['techs'], 'groups' => $t['groups'], 'requesters' => $t['requesters'], 'observers' => $t['observers'],
            'assigned_at' => $t['assigned_at'] ?? null, 'events' => $t['events'], 'url' => $this->url((int) $t['id']),
        ];
    }

    private static function event(string $kind, ?string $date, string $author, mixed $private, ?string $content): array
    {
        return ['kind' => $kind, 'ts' => self::ts($date), 'author' => $author, 'private' => !empty($private), 'text' => self::plain($content)];
    }

    /** Data em que o responsável atual foi atribuído, pelo histórico do GLPI (null se o histórico não disser). */
    private static function assignedAt(array $logs, array $holderIds): ?int
    {
        $at = null;
        foreach ($logs as $l) {
            if (in_array($l['itemtype_link'] ?? '', ['User', 'Group'], true) && preg_match('/\((\d+)\)\s*$/', (string) ($l['new_value'] ?? ''), $m)
                && in_array($l['itemtype_link'] . ':' . $m[1], $holderIds, true)) {
                $at = max($at ?? 0, self::ts($l['date_mod']));
            }
        }
        return $at;
    }

    // ------------------------------------------------------------------ banco do GLPI

    private function fromDb(): array
    {
        global $DB;
        $cfg = self::config();
        $prefix = (string) ($cfg['glpi_entity_prefix'] ?? '');
        $where = ['glpi_tickets.is_deleted' => 0, 'glpi_tickets.status' => ['<', 5]];
        if ($prefix !== '') {
            $where[] = ['OR' => ['glpi_entities.completename' => $prefix, ['glpi_entities.completename' => ['LIKE', addcslashes($prefix, '%_\\') . ' > %']]]];
        }
        $rows = $DB->request([
            'SELECT' => ['glpi_tickets.*', 'glpi_entities.completename AS entity', 'glpi_itilcategories.completename AS category'],
            'FROM' => 'glpi_tickets',
            'LEFT JOIN' => [
                'glpi_entities' => ['ON' => ['glpi_entities' => 'id', 'glpi_tickets' => 'entities_id']],
                'glpi_itilcategories' => ['ON' => ['glpi_itilcategories' => 'id', 'glpi_tickets' => 'itilcategories_id']],
            ],
            'WHERE' => $where, 'ORDER' => 'glpi_tickets.id DESC', 'LIMIT' => 2000,
        ]);
        $out = [];
        foreach ($rows as $t) {
            $id = (int) $t['id'];
            $people = [1 => [], 2 => [], 3 => []];
            $holders = [];
            foreach ($DB->request(['FROM' => 'glpi_tickets_users', 'WHERE' => ['tickets_id' => $id]]) as $u) {
                $people[(int) $u['type']][] = $this->dbName((int) $u['users_id']) ?: (string) $u['alternative_email'];
                if ((int) $u['type'] === 2) {
                    $holders[] = 'User:' . (int) $u['users_id'];
                }
            }
            $groups = [];
            foreach ($DB->request(['FROM' => 'glpi_groups_tickets', 'WHERE' => ['tickets_id' => $id, 'type' => 2]]) as $g) {
                $row = $DB->request(['SELECT' => ['completename'], 'FROM' => 'glpi_groups', 'WHERE' => ['id' => $g['groups_id']]])->current();
                $groups[] = $row['completename'] ?? ('#' . $g['groups_id']);
                $holders[] = 'Group:' . (int) $g['groups_id'];
            }
            $events = [];
            foreach ($DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id]]) as $x) {
                $events[] = self::event('Acompanhamento', $x['date'], $this->dbName((int) $x['users_id']), $x['is_private'], $x['content']);
            }
            foreach ($DB->request(['FROM' => 'glpi_tickettasks', 'WHERE' => ['tickets_id' => $id]]) as $x) {
                $events[] = self::event('Tarefa', $x['date'], $this->dbName((int) $x['users_id']), $x['is_private'], $x['content']);
            }
            foreach ($DB->request(['FROM' => 'glpi_itilsolutions', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id]]) as $x) {
                $events[] = self::event('Solução', $x['date_creation'], $this->dbName((int) $x['users_id']), 0, $x['content']);
            }
            usort($events, fn ($a, $b) => $a['ts'] <=> $b['ts']);
            $logs = iterator_to_array($DB->request(['FROM' => 'glpi_logs', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id, 'itemtype_link' => ['User', 'Group']]]), false);
            $out[$id] = $this->ticket($t + ['updated_by' => $this->dbName((int) $t['users_id_lastupdater']), 'techs' => $people[2], 'groups' => $groups,
                'requesters' => $people[1], 'observers' => $people[3], 'events' => $events, 'assigned_at' => self::assignedAt($logs, $holders)]);
        }
        return $out;
    }

    private function dbName(int $uid): string
    {
        global $DB;
        if ($uid <= 0) {
            return '';
        }
        if (!isset($this->names[$uid])) {
            $u = $DB->request(['SELECT' => ['name', 'firstname', 'realname'], 'FROM' => 'glpi_users', 'WHERE' => ['id' => $uid]])->current();
            $full = trim(($u['firstname'] ?? '') . ' ' . ($u['realname'] ?? ''));
            $this->names[$uid] = $full !== '' ? $full : (string) ($u['name'] ?? "#$uid");
        }
        return $this->names[$uid];
    }

    // ------------------------------------------------------------------ API REST (só GET)

    private function curl(string $path, array $query, array $headers): \CurlHandle
    {
        $ch = curl_init(rtrim($this->rest['url'], '/') . $path . ($query ? '?' . http_build_query($query) : ''));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => array_merge($headers, ['App-Token: ' . $this->rest['app_token'], 'Content-Type: application/json'])]);
        return $ch;
    }

    /** Várias leituras ao mesmo tempo. Chave => corpo decodificado, ou null quando a API recusou. */
    private function multi(array $calls): array
    {
        $out = [];
        foreach (array_chunk($calls, 8, true) as $chunk) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($chunk as $key => [$path, $query]) {
                $hs[$key] = $this->curl($path, $query, ['Session-Token: ' . $this->session]);
                curl_multi_add_handle($mh, $hs[$key]);
            }
            do {
                $st = curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($running && $st === CURLM_OK);
            foreach ($hs as $key => $ch) {
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $body = json_decode((string) curl_multi_getcontent($ch), true);
                $out[$key] = $code >= 200 && $code < 300 && is_array($body) ? $body : null;
                curl_multi_remove_handle($mh, $ch);
            }
            curl_multi_close($mh);
        }
        return $out;
    }

    private function fromRest(array $old): array
    {
        $cfg = self::config();
        $this->rest = $cfg['glpi_rest'] ?? [];
        $ch = $this->curl('/initSession', [], ['Authorization: user_token ' . ($this->rest['user_token'] ?? '')]);
        $raw = curl_exec($ch);
        $this->session = (string) (json_decode((string) $raw, true)['session_token'] ?? '');
        if ($this->session === '') {
            throw new RuntimeException('GLPI de origem não respondeu ao login da API' . ($raw === false ? ': ' . curl_error($ch) : ''));
        }

        $prefix = (string) ($cfg['glpi_entity_prefix'] ?? '');
        $criteria = [['field' => 12, 'searchtype' => 'equals', 'value' => 'notold']];
        if ($prefix !== '') {
            $ents = $this->multi(['e' => ['/getMyEntities', ['is_recursive' => 'true']]])['e']['myentities'] ?? [];
            $eid = null;
            foreach ($ents as $e) {
                if (html_entity_decode((string) $e['name']) === $prefix) {
                    $eid = (int) $e['id'];
                }
            }
            $criteria[] = ['link' => 'AND', 'field' => 80] + ($eid !== null ? ['searchtype' => 'under', 'value' => $eid] : ['searchtype' => 'contains', 'value' => $prefix]);
        }
        $list = $this->multi(['s' => ['/search/Ticket', ['criteria' => $criteria, 'forcedisplay' => [2, 19, 80, 7, 8], 'sort' => 2, 'order' => 'DESC', 'range' => '0-999']]])['s'];
        if ($list === null) {
            throw new RuntimeException('GLPI de origem recusou a busca de chamados.');
        }

        $out = [];
        foreach ($list['data'] ?? [] as $row) {
            $id = (int) $row[2];
            $mod = self::ts($row[19] ?? null);
            if (isset($old[$id]) && $old[$id]['updated'] === $mod) {
                $out[$id] = $old[$id];
                continue;
            }
            $r = $this->multi([
                't' => ["/Ticket/$id", []], 'u' => ["/Ticket/$id/Ticket_User", ['range' => '0-99']], 'g' => ["/Ticket/$id/Group_Ticket", ['range' => '0-49']],
                'f' => ["/Ticket/$id/ITILFollowup", ['range' => '0-299']], 'k' => ["/Ticket/$id/TicketTask", ['range' => '0-199']],
                's' => ["/Ticket/$id/ITILSolution", ['range' => '0-49']], 'l' => ["/Ticket/$id/Log", ['range' => '0-999']],
            ]);
            if (!$r['t'] || $r['f'] === null) {
                // sem os detalhes o "sem interação" sairia errado: melhor falhar do que cobrar quem já respondeu
                throw new RuntimeException("Não foi possível ler os detalhes do chamado $id no GLPI de origem.");
            }
            $t = $r['t'];
            $groups = array_values(array_filter((array) ($r['g'] ?? []), fn ($g) => is_array($g) && (int) ($g['type'] ?? 0) === 2));
            $users = array_values(array_filter((array) ($r['u'] ?? []), 'is_array'));
            $ids = array_merge(array_column($users, 'users_id'), [$t['users_id_lastupdater'] ?? 0],
                array_column((array) ($r['f'] ?? []), 'users_id'), array_column((array) ($r['k'] ?? []), 'users_id'), array_column((array) ($r['s'] ?? []), 'users_id'));
            $this->restNames('User', $ids);
            $this->restNames('Group', array_column($groups, 'groups_id'));

            $people = [1 => [], 2 => [], 3 => []];
            $holders = [];
            foreach ($users as $u) {
                $people[(int) $u['type']][] = $this->name('User', (int) $u['users_id']) ?: (string) ($u['alternative_email'] ?? '');
                if ((int) $u['type'] === 2) {
                    $holders[] = 'User:' . (int) $u['users_id'];
                }
            }
            $groupNames = [];
            foreach ($groups as $g) {
                $groupNames[] = $this->name('Group', (int) $g['groups_id']);
                $holders[] = 'Group:' . (int) $g['groups_id'];
            }
            $events = [];
            foreach (['f' => 'Acompanhamento', 'k' => 'Tarefa', 's' => 'Solução'] as $k => $kind) {
                foreach ((array) ($r[$k] ?? []) as $x) {
                    if (is_array($x)) {
                        $events[] = self::event($kind, $x['date'] ?? ($x['date_creation'] ?? null), $this->name('User', (int) ($x['users_id'] ?? 0)), $x['is_private'] ?? 0, $x['content'] ?? '');
                    }
                }
            }
            usort($events, fn ($a, $b) => $a['ts'] <=> $b['ts']);
            $out[$id] = $this->ticket([
                'id' => $id, 'name' => $t['name'], 'content' => $t['content'], 'status' => $t['status'], 'priority' => $t['priority'], 'type' => $t['type'],
                'entity' => $row[80] ?? '', 'category' => $row[7] ?? '', 'date' => $t['date'], 'date_mod' => $t['date_mod'], 'begin_waiting_date' => $t['begin_waiting_date'] ?? null,
                'time_to_resolve' => $t['time_to_resolve'] ?? null, 'updated_by' => $this->name('User', (int) ($t['users_id_lastupdater'] ?? 0)),
                'techs' => $people[2], 'groups' => $groupNames, 'requesters' => $people[1], 'observers' => $people[3], 'events' => $events,
                'assigned_at' => $r['l'] === null ? null : self::assignedAt($r['l'], $holders),
            ]);
        }
        $this->multi(['k' => ['/killSession', []]]);
        return $out;
    }

    private function restNames(string $type, array $ids): void
    {
        $calls = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id > 0 && !isset($this->names["$type:$id"])) {
                $calls[$id] = ["/$type/$id", []];
            }
        }
        foreach ($this->multi($calls) as $id => $x) {
            $full = $type === 'Group' ? (string) ($x['completename'] ?? '') : trim(($x['firstname'] ?? '') . ' ' . ($x['realname'] ?? ''));
            $this->names["$type:$id"] = $full !== '' ? $full : (string) ($x['name'] ?? "#$id");
        }
    }

    private function name(string $type, int $id): string
    {
        return $this->names["$type:$id"] ?? '';
    }
}
