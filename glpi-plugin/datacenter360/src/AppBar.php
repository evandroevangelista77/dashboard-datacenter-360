<?php

namespace GlpiPlugin\Datacenter360;

/**
 * Barra do plugin no topo das telas (padrão OAK, o acabamento do NOC 360 em produção): cartão com a marca do plugin,
 * as telas em abas com ícone, destaque na aba ativa e "Mais" para o que não cabe. O menu lateral do GLPI fica com uma entrada só.
 * Este arquivo é o mesmo em todos os plugins (só muda o namespace); o CSS e o JS também (public/css/oak-appbar.css e public/js/oak-appbar.js).
 */
class AppBar
{
    /**
     * @param array<string,array{title:string,page?:string,url?:string,icon?:string}> $items telas liberadas ao usuário (chave => dados)
     * @param array{key:string,name:string,icon?:string,color?:string} $brand plugin (chave da pasta, nome visível, ícone Tabler, cor)
     * @param string $right HTML opcional à direita (busca, botão principal)
     * @param string $sub HTML opcional abaixo das abas (segunda linha, por exemplo as telas do grupo)
     */
    public static function render(array $items, string $active, array $brand, string $right = '', string $sub = ''): string
    {
        $items = array_filter($items, fn ($it) => is_array($it) && ($it['page'] ?? $it['url'] ?? '') !== '');
        if (!$items) {
            return '';
        }
        global $CFG_GLPI;
        $root = (string) ($CFG_GLPI['root_doc'] ?? '');
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $href = function (array $it) use ($root): string {
            $u = (string) ($it['url'] ?? ($root . ($it['page'] ?? '')));
            return $u;
        };
        if ($active === '') { // sem a chave da aba, acha pelo endereço da página
            $cur = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
            foreach ($items as $key => $it) {
                if ((string) strtok($href($it), '?') === $cur) {
                    $active = (string) $key;
                    break;
                }
            }
        }
        $key = preg_replace('/[^a-z0-9_]/i', '', (string) $brand['key']);
        $ver = function (string $rel) use ($key): string {
            $f = dirname(__DIR__) . '/public/' . $rel;
            return is_file($f) ? (string) filemtime($f) : '0';
        };
        $assets = "<link rel='stylesheet' href='" . $e($root . "/plugins/$key/css/oak-appbar.css?v=" . $ver('css/oak-appbar.css')) . "'>"
            . "<script defer src='" . $e($root . "/plugins/$key/js/oak-appbar.js?v=" . $ver('js/oak-appbar.js')) . "'></script>";
        $color = preg_match('/^#[0-9a-f]{3,8}$/i', (string) ($brand['color'] ?? '')) ? $brand['color'] : '#0a959b';
        $icon = static fn (?string $c): string => $c ? "<i class='" . htmlspecialchars(str_starts_with($c, 'ti ') ? $c : 'ti ' . $c, ENT_QUOTES) . "' aria-hidden='true'></i>" : '';
        $first = $href(reset($items));
        $li = '';
        foreach ($items as $k => $it) {
            $on = (string) $k === $active;
            $li .= "<li data-item><a class='oak-bar-item' href='" . $e($href($it)) . "'" . ($on ? " aria-current='page'" : '') . '>'
                . $icon($it['icon'] ?? '') . '<span>' . $e($it['title']) . '</span></a></li>';
        }
        return $assets . "<div class='oak-bar' style='--oak-bar-c:" . $e($color) . "' data-oak-tabs>"
            . "<div class='oak-bar-top'><a class='oak-bar-brand' href='" . $e($first) . "' title='" . $e($brand['name']) . "'>"
            . "<span class='oak-bar-mark'>" . $icon($brand['icon'] ?? 'ti-layout-dashboard') . "</span>"
            . "<span class='oak-bar-name'><small>Oakmont</small><b>" . $e($brand['name']) . '</b></span></a>'
            . "<nav class='oak-bar-nav' aria-label='" . $e($brand['name']) . "'><ul class='oak-bar-items'>$li</ul>"
            . "<div class='oak-bar-more' hidden><button type='button' class='oak-bar-item' aria-haspopup='true' aria-expanded='false'><i class='ti ti-dots' aria-hidden='true'></i><span>Mais</span><i class='ti ti-chevron-down oak-bar-chev' aria-hidden='true'></i></button>"
            . "<div class='oak-bar-pop' hidden></div></div></nav>"
            . ($right !== '' ? "<div class='oak-bar-right'>$right</div>" : '') . '</div>'
            . ($sub !== '' ? "<div class='oak-bar-sub'>$sub</div>" : '') . '</div>';
    }
}
