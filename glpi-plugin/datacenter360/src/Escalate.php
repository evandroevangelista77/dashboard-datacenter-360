<?php

namespace GlpiPlugin\Datacenter360;

use Config;
use GlpiPlugin\Escalations\Api;
use GlpiPlugin\Escalations\Policy;

/**
 * Exposição ao plugin Escalations (só se ativo; nunca quebra o NOC 360):
 *  - ferias_pendentes: pedido de férias sem decisão perto do início (aviso antes de vencer o prazo);
 *  - escala_sem_cobertura: turno da escala sem analista (férias sem cobertura) nas próximas 48 h.
 *  - chamado_sem_interacao: chamado em aberto sem interação além do prazo da cobrança (ver Cobranca).
 * Quem recebe e em quais níveis é decidido pelo administrador em Escalations → Hierarquias → Regras.
 */
class Escalate
{
    public static bool $mute = false;
    public const TYPES = ['ferias_pendentes', 'escala_sem_cobertura', 'chamado_sem_interacao'];

    public static function on(): bool
    {
        return !self::$mute && class_exists(Api::class) && Api::available();
    }

    /**
     * Cria, uma única vez, a hierarquia e a regra da cobrança no Escalations: N1 é quem o NOC 360 indicar (analista do
     * turno), N2 é o gestor de quem foi acionado. Se já houver regra para o tipo, ou se o administrador apagar a criada,
     * nada é recriado: a partir daí quem manda é a tela do Escalations.
     */
    public static function ensureRule(): bool
    {
        if (!self::on()) {
            return false;
        }
        try {
            if ((Config::getConfigurationValues(Equipe::CTX, ['cob_rule'])['cob_rule'] ?? '') !== '') {
                return false;
            }
            $where = ['plugin_key' => 'datacenter360', 'type_key' => 'chamado_sem_interacao'];
            if (!countElementsInTable(Policy::RULES, $where)) {
                Api::registerType('datacenter360', 'chamado_sem_interacao', 'Chamado do NOC sem interação', 3, 'Chamado em aberto além do prazo da cobrança sem acompanhamento, tarefa ou solução.');
                $pid = Policy::save(['name' => 'NOC 360: cobrança de chamados', 'area' => 'NOC', 'is_active' => 1, 'ack_slo_min' => 240, 'resolve_slo_min' => 1440, 'repeat_min' => 240, 'max_repeats' => 1,
                    'description' => 'Criada pelo NOC 360. N1: analista do turno cobra a área. N2: gestor de quem foi acionado.']);
                Policy::saveLevel($pid, ['name' => 'Analista do NOC', 'wait_min' => 240, 'channels' => ['popup', 'email'], 'from_source' => 1]);
                Policy::saveLevel($pid, ['name' => 'Gestão do NOC', 'wait_min' => 480, 'channels' => ['popup', 'email'], 'supervisor' => 1]);
                Policy::saveRule($pid, ['name' => 'NOC 360: chamado sem interação', 'source' => 'plugin', 'plugin_type' => 'datacenter360|chamado_sem_interacao', 'severity_min' => 1, 'is_active' => 1]);
            }
            Config::setConfigurationValues(Equipe::CTX, ['cob_rule' => date('Y-m-d H:i:s')]);
            return true;
        } catch (\Throwable $e) {
            trigger_error('NOC 360/Escalations: ' . $e->getMessage(), E_USER_WARNING);
            return false;
        }
    }

    public static function syncFerias(int $id): void
    {
        if (!self::on()) {
            return;
        }
        try {
            $f = Ferias::get($id);
            if (!$f) {
                return;
            }
            $key = (string) $id;
            if ((int) $f['status'] === Ferias::PENDING) {
                $start = $f['date_creation'];
                $due = date('Y-m-d H:i:s', min(strtotime($f['date_creation'] . ' +5 days'), max(time() + 3600, strtotime($f['date_begin'] . ' -2 days'))));
                Api::track(['plugin' => 'datacenter360', 'type' => 'ferias_pendentes', 'key' => $key, 'label' => 'Férias do NOC aguardando aprovação', 'severity' => 2,
                    'title' => 'Férias de ' . Equipe::name((int) $f['analysts_id']) . ' sem decisão', 'summary' => Ui::period($f['date_begin'], $f['date_end']) . ' · ' . $f['days'] . ' dias',
                    'start_at' => $start, 'due_at' => $due, 'warn_pct' => 70, 'url' => '/plugins/datacenter360/front/ferias.php?id=' . $id]);
            } else {
                Api::resolve('datacenter360', 'ferias_pendentes', $key, 'Pedido decidido');
            }
        } catch (\Throwable $e) {
            trigger_error('NOC 360/Escalations: ' . $e->getMessage(), E_USER_WARNING);
        }
    }

    /** Rotina diária: turnos sem analista nas próximas 48 h abrem alerta; preenchidos, resolvem. */
    public static function syncGaps(): void
    {
        if (!self::on()) {
            return;
        }
        try {
            $open = [];
            foreach (Escala::gaps(2) as [$day, $s, $note]) {
                $key = $day . '-' . $s;
                $open[] = $key;
                Api::escalate(['plugin' => 'datacenter360', 'type' => 'escala_sem_cobertura', 'key' => $key, 'label' => 'Turno do NOC sem analista', 'severity' => 4,
                    'title' => 'Escala do NOC sem analista: ' . Ui::date($day) . ' (' . Escala::SHIFTS[$s][0] . ')', 'summary' => $note ?: 'Nenhum analista escalado.',
                    'url' => '/plugins/datacenter360/front/escala.php?month=' . substr($day, 0, 7)]);
            }
            global $DB;
            foreach ($DB->request(['SELECT' => ['day', 'shift'], 'FROM' => Escala::TABLE, 'WHERE' => [['day' => ['>=', date('Y-m-d', strtotime('-1 day'))]], ['day' => ['<=', date('Y-m-d', strtotime('+3 days'))]], 'analysts_id' => ['>', 0]]]) as $r) {
                Api::resolve('datacenter360', 'escala_sem_cobertura', $r['day'] . '-' . $r['shift'], 'Turno coberto');
            }
        } catch (\Throwable $e) {
            trigger_error('NOC 360/Escalations: ' . $e->getMessage(), E_USER_WARNING);
        }
    }
}
