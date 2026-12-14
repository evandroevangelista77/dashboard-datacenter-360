<?php

namespace GlpiPlugin\Datacenter360;

use CommonDBTM;
use CronTask;

/** Rotina diária: completa a escala e o rodízio do plantão e avisa o Escalations de turnos sem analista. */
class Cron extends CommonDBTM
{
    public static function cronInfo($name)
    {
        if ($name === 'datacenter360cobranca') {
            return ['description' => 'NOC 360: cobrança dos chamados sem interação (gera o PDF)'];
        }
        return ['description' => 'NOC 360: completa a escala e o plantão à frente e avisa turnos sem analista'];
    }

    public static function cronDatacenter360cobranca(CronTask $task): int
    {
        $n = Cobranca::autoRun();
        $task->addVolume($n);
        return 1;
    }

    public static function cronDatacenter360escala(CronTask $task): int
    {
        $n = Escala::extend();
        $days = max(7, (int) Equipe::setting('auto_extend_days'));
        $n += Plantao::project(date('Y-m-d', strtotime("+$days days")));
        Escalate::syncGaps();
        $task->addVolume($n);
        return 1;
    }
}
