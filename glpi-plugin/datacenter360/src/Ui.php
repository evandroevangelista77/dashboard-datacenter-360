<?php

namespace GlpiPlugin\Datacenter360;

/** Pequenas peças de tela compartilhadas pelas páginas do plugin. */
class Ui
{
    public static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES);
    }

    public static function badge(string $label, string $color, string $icon = ''): string
    {
        return "<span class='badge noc-badge' style='--c:$color'>" . ($icon ? "<i class='ti $icon me-1'></i>" : '') . self::e($label) . '</span>';
    }

    public static function button(string $label, string $url, string $icon = 'ti-plus', string $cls = 'btn-primary'): string
    {
        return "<a class='btn $cls' href='" . self::e($url) . "'><i class='ti $icon me-1'></i>" . self::e($label) . '</a>';
    }

    public static function title(string $title, string $subtitle = '', string $actions = '', string $crumb = 'NOC 360'): string
    {
        return "<div class='noc-title'><div><div class='noc-crumb'>" . self::e($crumb) . '</div><h2>' . self::e($title) . '</h2>'
            . ($subtitle !== '' ? "<div class='text-secondary small noc-subtitle'>" . self::e($subtitle) . '</div>' : '')
            . '</div>' . ($actions ? "<div class='d-flex flex-wrap gap-2 align-items-center'>$actions</div>" : '') . '</div>';
    }

    public static function date(?string $d): string
    {
        return $d && $d !== '0000-00-00' ? date('d/m/Y', strtotime($d)) : '—';
    }

    /** Vigência legível: "01/01/2026 a 31/12/2026", "desde 01/01/2026", "até 31/12/2026" ou "—". */
    public static function period(?string $begin, ?string $end): string
    {
        $b = $begin && $begin !== '0000-00-00';
        $e = $end && $end !== '0000-00-00';
        return $b && $e ? self::date($begin) . ' a ' . self::date($end) : ($b ? 'desde ' . self::date($begin) : ($e ? 'até ' . self::date($end) : '—'));
    }

    /** Um campo de filtro (rótulo pequeno acima do controle), no padrão do Marketing. */
    public static function filter(string $label, string $control, string $style = ''): string
    {
        return "<div" . ($style !== '' ? " style='$style'" : '') . "><label class='lbl'>" . self::e($label) . "</label>$control</div>";
    }

    /** Paginação (50 por página) no rodapé do cartão. $params = filtros atuais da URL. */
    public static function pager(int $total, int $page, int $perPage, array $params): string
    {
        $pages = max(1, (int) ceil($total / $perPage));
        if ($pages <= 1) {
            return '';
        }
        $qs = http_build_query(array_filter($params, fn ($v) => $v !== '' && $v !== null && $v !== 0));
        $html = "<div class='card-footer d-flex gap-2 flex-wrap'>";
        for ($i = 1; $i <= $pages; $i++) {
            $html .= "<a class='btn btn-sm " . ($i === $page ? 'btn-primary' : 'btn-outline-secondary') . "' href='?page=$i" . ($qs ? '&' . self::e($qs) : '') . "'>$i</a>";
        }
        return $html . '</div>';
    }

    // ------------------------------------------------------------------ Tabela principal (padrão das listas)

    /** Avatar redondo com as iniciais (cor pelo nome); sem nome mostra um círculo tracejado. */
    public static function avatar(string $name, string $title = ''): string
    {
        $name = trim($name);
        if ($name === '' || $name === '—') {
            return "<span class='noc-av none' title='Sem responsável'>?</span>";
        }
        $parts = preg_split('/\s+/', $name);
        $ini = mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : mb_substr($parts[0], 1, 1)));
        return "<span class='noc-av' style='--h:" . (crc32($name) % 360) . "' title='" . self::e($title !== '' ? $title : $name) . "'>" . self::e($ini) . '</span>';
    }

    /** Célula de status: preenche a célula inteira com a cor. */
    public static function stCell(string $label, string $color): string
    {
        return "<div class='noc-st' style='--c:$color'>" . self::e($label) . '</div>';
    }

    /** Barra de progresso fina (0 a 100). */
    public static function timeline(float $pct): string
    {
        return "<div class='noc-tl'><span style='width:" . round(max(0, min(100, $pct)), 1) . "%'></span></div>";
    }

    /** Cinco estrelas (1 a 5). */
    public static function stars(int $n, string $title = ''): string
    {
        $n = max(0, min(5, $n));
        return "<span class='noc-cell-pr' title='" . self::e($title) . "'>" . str_repeat("<span class='on'>★</span>", $n) . str_repeat('<span>★</span>', 5 - $n) . '</span>';
    }

    /**
     * Tabela principal (estilo monday), o padrão de lista dos plugins: grupos recolhíveis, linha com borda colorida,
     * avatar, célula de status colorida, linha do tempo, prazo e estrelas.
     *
     * @param array  $cols   colunas depois do nome: [[rótulo, largura css], ...]
     * @param array  $groups [['title' =>, 'color' =>, 'rows' => [['name' => html, 'sub' => texto, 'url' =>, 'cells' => [[html, classe], ...], 'late' => bool, 'drawer' => chave]]]]
     */
    public static function mainTable(array $cols, array $groups, string $empty = 'Nada a mostrar.'): string
    {
        $tpl = 'minmax(230px, 1fr) ' . implode(' ', array_column($cols, 1));
        $html = "<div class='noc-table-main' style='--noc-cols:$tpl'>";
        if (!$groups) {
            return $html . "<div class='card card-body text-center text-secondary'>" . self::e($empty) . '</div></div>';
        }
        foreach ($groups as $g) {
            $html .= "<section class='noc-grp' style='--g:" . self::e($g['color']) . "'><div class='noc-grp-head'><button type='button' class='noc-grp-title' data-toggle aria-expanded='true'><i class='ti ti-chevron-down'></i><span>"
                . self::e($g['title']) . '</span><em>' . count($g['rows']) . "</em></button><div class='noc-col-names'>";
            foreach ($cols as [$label]) {
                $html .= '<span>' . self::e($label) . '</span>';
            }
            $html .= "</div></div><div class='noc-grp-body'>";
            foreach ($g['rows'] as $r) {
                $html .= "<div class='noc-row" . (!empty($r['late']) ? ' late' : '') . "'" . (!empty($r['drawer']) ? " tabindex='0' role='button' data-drawer='" . self::e($r['drawer']) . "'" : '') . ">"
                    . "<div class='noc-cell-name'><a href='" . self::e($r['url']) . "'>" . self::e($r['name']) . '</a>' . (!empty($r['sub']) ? '<small>' . self::e($r['sub']) . '</small>' : '') . '</div>';
                foreach ($r['cells'] as [$cell, $cls]) {
                    $html .= "<div class='$cls'>$cell</div>";
                }
                $html .= '</div>';
            }
            $html .= '</div></section>';
        }
        return $html . '</div>';
    }

    /** Grupos por mês do prazo (Meses anteriores, Este mês, Próximo mês, meses seguintes, Sem prazo), como no Marketing. */
    public static function monthGroup(?string $date): array
    {
        static $months = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $palette = ['#14b8a6', '#f97316', '#ec4899', '#84cc16', '#0ea5e9', '#eab308'];
        $this_ = date('Y-m');
        $next = date('Y-m', strtotime('first day of next month'));
        if (!$date || $date === '0000-00-00') {
            return ['zz', 'Sem prazo', '#94a3b8'];
        }
        $m = substr($date, 0, 7);
        if ($m < $this_) {
            return ['0', 'Meses anteriores', '#ef4444'];
        }
        if ($m === $this_) {
            return ['1-' . $m, 'Este mês', '#3b82f6'];
        }
        if ($m === $next) {
            return ['1-' . $m, 'Próximo mês', '#a855f7'];
        }
        return ['1-' . $m, ucfirst($months[(int) substr($m, 5, 2)]) . ' de ' . substr($m, 0, 4), $palette[((int) substr($m, 5, 2)) % count($palette)]];
    }

    /** Aceita dd/mm/aaaa ou aaaa-mm-dd; devolve aaaa-mm-dd ou null. */
    public static function parseDate($v): ?string
    {
        $v = trim((string) $v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "$m[1]-$m[2]-$m[3]";
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        return null;
    }

    public static function select(string $name, array $options, $value = '', string $attrs = '', string $blank = ''): string
    {
        $html = "<select class='form-select' name='" . self::e($name) . "' $attrs>";
        if ($blank !== '') {
            $html .= "<option value=''>" . self::e($blank) . '</option>';
        }
        foreach ($options as $k => $label) {
            $html .= "<option value='" . self::e($k) . "'" . ((string) $k === (string) $value ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }
        return $html . '</select>';
    }

    public static function input(string $name, $value = '', string $type = 'text', string $attrs = ''): string
    {
        return "<input class='form-control' type='$type' name='" . self::e($name) . "' value='" . self::e($value) . "' $attrs>";
    }

    public static function field(string $label, string $control, string $cols = 'col-md-4'): string
    {
        return "<div class='$cols'><label class='form-label'>" . self::e($label) . "</label>$control</div>";
    }

    /** Usuários ativos (id => nome), para os seletores de CSM, comercial e responsável. */
    public static function users(): array
    {
        static $cache = null;
        if ($cache === null) {
            global $DB;
            $cache = [];
            foreach ($DB->request(['SELECT' => ['id', 'name', 'realname', 'firstname'], 'FROM' => 'glpi_users', 'WHERE' => ['is_active' => 1, 'is_deleted' => 0], 'ORDER' => ['realname', 'firstname', 'name'], 'LIMIT' => 1000]) as $u) {
                $full = trim(($u['firstname'] ?? '') . ' ' . ($u['realname'] ?? ''));
                $cache[(int) $u['id']] = $full !== '' ? $full : $u['name'];
            }
        }
        return $cache;
    }

    public static function userName(int $id): string
    {
        return $id ? (self::users()[$id] ?? ('#' . $id)) : '—';
    }

    /** Barra de progresso fina. */
    public static function bar(float $pct, string $color = '#3b82f6'): string
    {
        $pct = max(0, min(100, $pct));
        return "<div class='noc-bar'><div style='width:" . round($pct, 1) . "%;background:$color'></div></div>";
    }

    /** Cartão de indicador; com $drawer vira botão que abre a gaveta lateral (template dr-<chave>). */
    public static function kpi(string $label, string $value, string $hint = '', string $color = '', string $drawer = ''): string
    {
        $tag = $drawer !== '' ? 'button' : 'div';
        return "<$tag" . ($drawer !== '' ? " type='button' data-drawer='" . self::e($drawer) . "'" : '') . " class='noc-kpi" . ($drawer !== '' ? ' noc-click' : '') . "'" . ($color ? " style='--c:$color'" : '')
            . "><div class='noc-kpi-l'>" . self::e($label) . "</div><div class='noc-kpi-v'>$value</div>"
            . ($hint !== '' ? "<div class='noc-kpi-h'>" . self::e($hint) . '</div>' : '') . "</$tag>";
    }

    /** Aviso colorido no topo da tela (resultado de uma ação). */
    public static function flash(string $msg, string $type = 'success'): string
    {
        return "<div class='alert alert-$type'><div>" . self::e($msg) . '</div></div>';
    }

    /** Fecha o formulário com o token CSRF do GLPI. */
    public static function closeForm(): void
    {
        \Html::closeForm();
    }
}
