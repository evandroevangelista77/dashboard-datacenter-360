<?php

namespace GlpiPlugin\Datacenter360;

use Session;

/**
 * Direitos do NOC 360 (um só direito, "plugin_datacenter360", com bits):
 *   READ     = ver o painel, a escala, o plantão e as férias da equipe; o analista ligado a um usuário do GLPI pede as próprias férias;
 *   UPDATE   = coordenar: editar escala, plantão, equipe e lançar férias de qualquer analista;
 *   APPROVE  = aprovar ou reprovar pedidos de férias.
 */
class Access
{
    public const RIGHT   = 'plugin_datacenter360';
    public const APPROVE = 1024;

    public static function canView(): bool
    {
        if (!Session::haveRight(self::RIGHT, READ)) {
            return false;
        }
        // lista "quem vê" da tela de conexão do painel (quando preenchida); quem configura o GLPI sempre entra
        $only = Settings::viewerIds();
        return !$only || in_array((int) Session::getLoginUserID(), $only, true) || Session::haveRight('config', UPDATE);
    }

    /** Configurações do plugin: só o Super-Admin (quem pode alterar a configuração geral do GLPI). */
    public static function canConfigure(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight(self::RIGHT, UPDATE);
    }

    public static function canApprove(): bool
    {
        return Session::haveRight(self::RIGHT, self::APPROVE);
    }

    /** Direitos mostrados na aba de Perfis. */
    public static function rights(): array
    {
        return [
            READ          => 'Ver painel, escala, plantão e férias da equipe (e pedir as próprias férias)',
            UPDATE        => 'Coordenar: editar escala e plantão; lançar férias de qualquer analista',
            self::APPROVE => 'Aprovar ou reprovar pedidos de férias',
        ];
    }

    /** Quem não é coordenação só enxerga/edita o que é seu. */
    public static function myAnalyst(): ?array
    {
        $uid = (int) Session::getLoginUserID();
        return $uid ? (Equipe::byUser($uid)) : null;
    }
}
