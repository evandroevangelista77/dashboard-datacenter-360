<?php

namespace GlpiPlugin\Datacenter360;

use DateTimeImmutable;

/** Faixa "agora" (escala, plantão, férias) mostrada no topo do painel NOC 360 e das telas de escala, plantão e férias. */
class Agora
{
    /** Pílula com avatar, rótulo e nome. */
    private static function chip(string $icon, string $label, string $value, string $color, string $title = '', string $url = ''): string
    {
        $tag = $url !== '' ? 'a' : 'div';
        return "<$tag class='noc-now-chip' style='--c:$color'" . ($url !== '' ? " href='" . Ui::e($url) . "'" : '') . ($title !== '' ? " title='" . Ui::e($title) . "'" : '')
            . "><i class='ti $icon'></i><div><div class='l'>" . Ui::e($label) . "</div><div class='v'>$value</div></div></$tag>";
    }

    public static function strip(): string
    {
        try {
            if (!Access::canView()) {
                return '';
            }
            $esc = Escala::at();
            $aid = $esc['analysts_id'];
            $sh = Escala::SHIFTS[$esc['shift']];
            $until = date('H:i', strtotime($esc['until']));
            $who = $aid ? Ui::e(Equipe::name($aid)) : "<span class='text-danger'>sem analista escalado</span>";
            $chips = self::chip($sh[1], 'No NOC agora · turno ' . mb_strtolower($sh[0]) . ' até ' . $until, $who, $sh[2], $esc['note'], Menu::url('/front/escala.php'));

            $pl = Plantao::at();
            $chips .= self::chip('ti-phone-call', 'Plantão agora', $pl['active']
                ? ($pl['row'] ? Ui::e($pl['row']['person']) . (($ph = Plantao::phone($pl['row'])) ? " <small class='text-secondary'>" . Ui::e($ph) . '</small>' : '') : "<span class='text-danger'>sem plantonista</span>")
                : "<span class='text-secondary'>" . Ui::e($pl['label']) . '</span>', '#8b5cf6', $pl['label'], Menu::url('/front/plantao.php'));
            $next = Plantao::forDay(date('Y-m-d', strtotime('monday next week')));
            if ($next) {
                $chips .= self::chip('ti-calendar-event', 'Plantão a partir de ' . date('d/m', strtotime($next['date_begin'])), Ui::e($next['person']), '#a78bfa', '', Menu::url('/front/plantao.php'));
            }

            [$on, $soon] = Ferias::now(30);
            $names = array_map(fn ($r) => Equipe::first(Equipe::name((int) $r['analysts_id'])), $on);
            $chips .= self::chip('ti-beach', 'De férias hoje', $names ? Ui::e(implode(', ', $names)) : "<span class='text-secondary'>ninguém</span>", '#22c55e', '', Menu::url('/front/ferias.php'));
            $chips .= self::chip('ti-bell-ringing', 'Cobrança de chamados', 'Ver parados', '#ef4444', 'Chamados sem interação, com quem estão e o PDF para cobrar', Menu::url('/front/cobranca.php'));
            $chips .= self::chip('ti-clipboard-check', 'Passagem de turno', 'Gerar passagem', '#0ea5e9', 'Carrega os alertas e chamados do painel e o checklist', Menu::url('/front/passagem.php'));
            return "<div class='noc-now'>$chips</div>";
        } catch (\Throwable $e) {
            return '';   // a faixa nunca derruba o painel
        }
    }
}
