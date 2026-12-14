<?php

namespace GlpiPlugin\Datacenter360;

use CommonGLPI;
use Html;
use Profile;
use Session;

/**
 * Aba "DataCenter 360" em Administração → Perfis: define quem vê o menu.
 */
class ProfileTab extends CommonGLPI
{
    /** Direitos mostrados na matriz do perfil (bits: 1 ver, 2 coordenar, 1024 aprovar férias). */
    public static function getRights(): array
    {
        return Access::rights();
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile && $item->getField('interface') === 'central') {
            return self::createTabEntry('NOC 360', 0, null, Menu::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!$item instanceof Profile) {
            return false;
        }

        $canedit = Session::haveRightsOr('profile', [CREATE, UPDATE, PURGE]);
        $id = (int) $item->getID();

        echo "<div class='spaced'>";
        if ($canedit) {
            echo "<form method='post' action='" . htmlspecialchars(Profile::getFormURL(), ENT_QUOTES) . "'>";
        }
        $item->displayRightsChoiceMatrix(
            [[
                'itemtype' => Menu::class,
                'label'    => 'NOC 360 (painel, escala, plantão e férias)',
                'field'    => Menu::RIGHT,
                'rights'   => self::getRights(),
            ]],
            ['canedit' => $canedit, 'default_class' => 'tab_bg_2', 'title' => 'NOC 360']
        );
        if ($canedit) {
            echo "<div class='center mt-2'>";
            echo "<input type='hidden' name='id' value='$id'>";
            echo "<button type='submit' name='update' value='1' class='btn btn-primary'>" . _x('button', 'Save') . "</button>";
            echo "</div>";
            Html::closeForm();
        }
        echo "<p class='text-secondary small mt-3'><b>Ver</b> abre o menu NOC e deixa o analista pedir as próprias férias (se o usuário dele estiver ligado em Equipe e horários). <b>Coordenar</b> edita escala, plantão e equipe e lança férias de qualquer analista. <b>Aprovar férias</b> decide os pedidos.</p>";
        echo "</div>";
        return true;
    }
}
