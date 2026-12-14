<?php

namespace GlpiPlugin\Datacenter360;

use CommonGLPI;
use Session;

/**
 * Seção "NOC 360" do menu lateral: painel, topologia, escala, plantão e férias da equipe.
 */
class Menu extends CommonGLPI
{
    /** Nome do direito. Não se declara $rightname aqui: no GLPI 11 a propriedade é sem tipo e no 12 é `string`, e as duas versões recusam a outra. */
    public const RIGHT = 'plugin_datacenter360';

    /** Chave da seção no menu lateral (também usada no cabeçalho das páginas). */
    public const SECTOR = 'dashboard';

    /** Endereço do dashboard publicado no Apache (alias /datacenter360). */
    public const DASHBOARD_URL = '/datacenter360/';

    public static function getTypeName($nb = 0)
    {
        return 'NOC 360';
    }

    public static function getMenuName()
    {
        return 'NOC 360';
    }

    public static function getIcon()
    {
        return 'ti ti-dashboard'; // ícone da seção "Dashboard"
    }

    public static function getMenuContent()
    {
        if (!Access::canView()) {
            return false;
        }

        $front = '/plugins/datacenter360/front';

        // O menu lateral tem um só item: as telas do plugin ficam em abas no topo de cada página (Menu::tabs)
        return [
            'title'            => 'NOC 360',
            'is_multi_entries' => true,
            'datacenter360'    => ['title' => 'Painel', 'page' => "$front/painel.php", 'icon' => 'ti ti-building-broadcast-tower'],
        ];
    }

    /** Abas do plugin (as que o usuário pode abrir). @return array<string,array{0:string,1:string,2:string}> */
    public static function tabList(): array
    {
        $tabs = [
            'painel'   => ['Painel', self::url('/front/painel.php'), 'ti-building-broadcast-tower'],
            'topologia' => ['Topologia da rede', self::url('/front/topologia.php'), 'ti-topology-star-3'],
            'cobranca' => ['Cobrança de chamados', self::url('/front/cobranca.php'), 'ti-bell-ringing'],
            'escala'   => ['Escala do NOC', self::url('/front/escala.php'), 'ti-calendar-time'],
            'plantao'  => ['Plantão', self::url('/front/plantao.php'), 'ti-phone-call'],
            'ferias'   => ['Férias da equipe', self::url('/front/ferias.php'), 'ti-beach'],
        ];
        if (Access::canConfigure()) {
            $tabs['equipe'] = ['Configurações', self::url('/front/equipe.php'), 'ti-settings'];
        }
        return $tabs;
    }

    /** Barra do plugin no topo (padrão OAK; ver AppBar). */
    public static function tabs(string $active): string
    {
        $items = [];
        foreach (self::tabList() as $key => [$label, $url, $icon]) {
            $items[$key] = ['title' => $label, 'url' => $url, 'icon' => $icon];
        }
        return AppBar::render($items, $active, ['key' => 'datacenter360', 'name' => 'NOC 360', 'icon' => 'ti ti-building-broadcast-tower', 'color' => '#0a959b']);
    }

    public static function url(string $path): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/datacenter360' . $path;
    }

    public static function css(): string
    {
        $file = dirname(__DIR__) . '/public/css/noc360-ui.css';
        return "<link rel='stylesheet' href='" . htmlspecialchars(self::url('/css/noc360-ui.css') . '?m=' . PLUGIN_DATACENTER360_VERSION . '-' . (is_file($file) ? filemtime($file) : 0), ENT_QUOTES) . "'>";
    }

    /** Cabeçalho das telas novas (escala, plantão, férias, equipe). */
    public static function header(string $title, string $item): void
    {
        \Html::header($title, '', self::SECTOR, 'datacenter360');
        echo self::css();
        echo \Html::script(self::url('/js/drawer.js'), ['version' => PLUGIN_DATACENTER360_VERSION . '-' . @filemtime(dirname(__DIR__) . '/public/js/drawer.js')], false);
        echo \Html::script(self::url('/js/noc360-ui.js'), ['version' => PLUGIN_DATACENTER360_VERSION . '-' . @filemtime(dirname(__DIR__) . '/public/js/noc360-ui.js')], false);
        echo self::tabs($item);
    }

    public static function footer(): void
    {
        echo Drawer::flush();
        \Html::footer();
    }

    /** Acesso à tela; $edit exige o direito de coordenar. */
    public static function guard(bool $edit = false): void
    {
        \Session::checkLoginUser();
        if (!Access::canView() || ($edit && !Access::canUpdate())) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
    }

    /**
     * Mostra o dashboard embutido na área de conteúdo do GLPI.
     *
     * @param string $page página do dashboard (index.html ou topologia.html)
     */
    public static function showFrame(string $page): void
    {
        echo self::css();
        echo self::tabs($page === 'topologia.html' ? 'topologia' : 'painel');
        echo Agora::strip();
        $src = htmlspecialchars(self::DASHBOARD_URL . $page . '?v=' . time(), ENT_QUOTES);
        echo <<<HTML
            <div class="d-flex align-items-center justify-content-between mb-2">
                <div class="text-secondary small">
                    <i class="ti ti-building-broadcast-tower me-1"></i>
                    Painel NOC integrando Zabbix e GLPI
                </div>
                <a class="btn btn-sm btn-outline-secondary" href="$src" target="_blank" rel="noopener">
                    <i class="ti ti-external-link me-1"></i>Abrir em tela cheia
                </a>
            </div>
            <iframe src="$src" title="NOC 360"
                    style="width:100%; height:calc(100vh - 190px); min-height:640px; border:0; border-radius:10px; background:#070b14;"
                    allow="fullscreen" allowfullscreen></iframe>
            HTML;
    }
}
