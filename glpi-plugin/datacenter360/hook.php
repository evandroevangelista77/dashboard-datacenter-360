<?php

use GlpiPlugin\Datacenter360\Access;
use GlpiPlugin\Datacenter360\Cobranca;
use GlpiPlugin\Datacenter360\Cron;
use GlpiPlugin\Datacenter360\Equipe;
use GlpiPlugin\Datacenter360\Escalate;
use GlpiPlugin\Datacenter360\Escala;
use GlpiPlugin\Datacenter360\Feriados;
use GlpiPlugin\Datacenter360\Ferias;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Plantao;

/**
 * Cria o direito "plugin_datacenter360" e libera leitura para os perfis da
 * interface padrão (técnicos e administradores). Perfis self-service não veem.
 */
function plugin_datacenter360_install(): bool
{
    global $DB;

    // primeira instalação: o direito nasce em todos os perfis e os da interface padrão (técnicos, administradores) recebem só Ler
    if (!countElementsInTable(ProfileRight::getTable(), ['name' => Menu::RIGHT])) {
        ProfileRight::addProfileRights([Menu::RIGHT]);
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Profile::getTable(), 'WHERE' => ['interface' => 'central']]) as $row) {
            $DB->update(ProfileRight::getTable(), ['rights' => READ], ['profiles_id' => $row['id'], 'name' => Menu::RIGHT]);
        }
    }
    // perfil criado depois: falta a linha do direito (addProfileRights só mexe quando ela não existe em nenhum perfil)
    foreach ($DB->request(['SELECT' => ['id', 'interface'], 'FROM' => Profile::getTable()]) as $row) {
        if (!countElementsInTable(ProfileRight::getTable(), ['profiles_id' => $row['id'], 'name' => Menu::RIGHT])) {
            $DB->insert(ProfileRight::getTable(), ['profiles_id' => $row['id'], 'name' => Menu::RIGHT, 'rights' => $row['interface'] === 'central' ? READ : 0]);
        }
    }

    plugin_datacenter360_tables();
    plugin_datacenter360_rights();
    Equipe::seed();
    foreach ([(int) date('Y'), (int) date('Y') + 1] as $y) {
        if (!countElementsInTable(Feriados::TABLE, [['day' => ['>=', "$y-01-01"]], ['day' => ['<=', "$y-12-31"]]])) {
            Feriados::import($y);
        }
    }
    Plantao::seed();
    if (!$DB->request(['FROM' => 'glpi_crontasks', 'WHERE' => ['itemtype' => Cron::class, 'name' => 'datacenter360escala']])->count()) {
        CronTask::register(Cron::class, 'datacenter360escala', DAY_TIMESTAMP, ['state' => CronTask::STATE_WAITING, 'mode' => CronTask::MODE_EXTERNAL, 'comment' => 'Completa a escala e o plantão à frente']);
    }
    if (!$DB->request(['FROM' => 'glpi_crontasks', 'WHERE' => ['itemtype' => Cron::class, 'name' => 'datacenter360cobranca']])->count()) {
        CronTask::register(Cron::class, 'datacenter360cobranca', HOUR_TIMESTAMP, ['state' => CronTask::STATE_WAITING, 'mode' => CronTask::MODE_EXTERNAL, 'comment' => 'Gera o PDF de cobrança dos chamados sem interação']);
    }
    Escalate::ensureRule();
    if (Equipe::setting('pair_a_day') !== '') {
        if (!countElementsInTable(Escala::TABLE)) {
            // primeira instalação: monta a escala desde o dia de âncora do rodízio (junho/2026)
            Escala::generate(Equipe::setting('pair_anchor'), date('Y-m-d', strtotime('+' . (int) Equipe::setting('auto_extend_days') . ' days')));
        }
        Escala::extend();
        $until = date('Y-m-d', strtotime('+90 days'));
        Plantao::project($until);
    }

    // perfil da sessão atual passa a enxergar o menu sem precisar relogar
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        $_SESSION['glpiactiveprofile'][Menu::RIGHT] = (int) ($DB->request([
            'SELECT' => ['rights'],
            'FROM'   => ProfileRight::getTable(),
            'WHERE'  => ['profiles_id' => $_SESSION['glpiactiveprofile']['id'], 'name' => Menu::RIGHT],
        ])->current()['rights'] ?? 0);
    }
    unset($_SESSION['glpimenu']);

    return true;
}

function plugin_datacenter360_uninstall(): bool
{
    CronTask::unregister('datacenter360');
    ProfileRight::deleteProfileRights([Menu::RIGHT]);
    unset($_SESSION['glpimenu']);
    return true;
}


/** Tabelas da escala, férias e plantão (só cria o que falta). */
function plugin_datacenter360_tables(): void
{
    global $DB;
    $charset = DBConnection::getDefaultCharset();
    $coll = DBConnection::getDefaultCollation();
    $sign = DBConnection::getDefaultPrimaryKeySignOption();
    $defs = [
        Equipe::TABLE => "CREATE TABLE `%s` (
            `id` int $sign NOT NULL AUTO_INCREMENT, `name` varchar(150) NOT NULL, `users_id` int $sign NOT NULL DEFAULT 0, `tt_id` int NOT NULL DEFAULT 0,
            `email` varchar(150) NOT NULL DEFAULT '', `phone` varchar(40) NOT NULL DEFAULT '', `color` varchar(7) NOT NULL DEFAULT '',
            `is_active` tinyint NOT NULL DEFAULT 1, `sort` int NOT NULL DEFAULT 0, `date_creation` timestamp NULL DEFAULT NULL, `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `users_id` (`users_id`)",
        Escala::TABLE => "CREATE TABLE `%s` (
            `id` int $sign NOT NULL AUTO_INCREMENT, `day` date NOT NULL, `shift` char(1) NOT NULL, `analysts_id` int $sign NOT NULL DEFAULT 0,
            `note` varchar(200) NOT NULL DEFAULT '', `manual` tinyint NOT NULL DEFAULT 0, `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `day_shift` (`day`,`shift`), KEY `analysts_id` (`analysts_id`)",
        Ferias::TABLE => "CREATE TABLE `%s` (
            `id` int $sign NOT NULL AUTO_INCREMENT, `analysts_id` int $sign NOT NULL, `date_begin` date NOT NULL, `date_end` date NOT NULL, `days` int NOT NULL DEFAULT 0,
            `status` tinyint NOT NULL DEFAULT 2, `comment` varchar(255) NOT NULL DEFAULT '', `users_id_request` int $sign NOT NULL DEFAULT 0, `users_id_decider` int $sign NOT NULL DEFAULT 0,
            `decided_at` timestamp NULL DEFAULT NULL, `decision_comment` varchar(255) NOT NULL DEFAULT '', `is_demo` tinyint NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL, `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `analysts_id` (`analysts_id`), KEY `period` (`date_begin`,`date_end`), KEY `status` (`status`)",
        Plantao::TABLE => "CREATE TABLE `%s` (
            `id` int $sign NOT NULL AUTO_INCREMENT, `person` varchar(150) NOT NULL, `phone` varchar(40) NOT NULL DEFAULT '', `users_id` int $sign NOT NULL DEFAULT 0,
            `date_begin` date NOT NULL, `date_end` date NOT NULL, `note` varchar(255) NOT NULL DEFAULT '', `source` varchar(12) NOT NULL DEFAULT 'manual',
            `is_demo` tinyint NOT NULL DEFAULT 0, `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `period` (`date_begin`,`date_end`)",
    ];
    $defs[Feriados::TABLE] = "CREATE TABLE `%s` (
            `id` int $sign NOT NULL AUTO_INCREMENT, `day` date NOT NULL, `name` varchar(150) NOT NULL, `kind` varchar(12) NOT NULL DEFAULT 'feriado',
            `source` varchar(12) NOT NULL DEFAULT 'manual', `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `day` (`day`)";
    $defs[Cobranca::HISTORY] = "CREATE TABLE `%s` (
            `id` int $sign NOT NULL AUTO_INCREMENT, `date_creation` timestamp NULL DEFAULT NULL, `days` int NOT NULL DEFAULT 3, `period` varchar(8) NOT NULL DEFAULT 'all',
            `total` int NOT NULL DEFAULT 0, `new_count` int NOT NULL DEFAULT 0, `filename` varchar(120) NOT NULL DEFAULT '', `tickets` mediumtext,
            PRIMARY KEY (`id`), KEY `date_creation` (`date_creation`)";
    $defs[Cobranca::HOLDERS] = "CREATE TABLE `%s` (
            `tickets_id` int $sign NOT NULL, `holder` char(32) NOT NULL DEFAULT '', `since` timestamp NULL DEFAULT NULL, `exact` tinyint NOT NULL DEFAULT 0, `escalated` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`tickets_id`)";
    foreach ($defs as $table => $sql) {
        if (!$DB->tableExists($table)) {
            $DB->doQuery(sprintf($sql, $table) . ") ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$coll ROW_FORMAT=DYNAMIC");
        }
    }
    // cobertura de férias: quem cobre e em que período (dentro das férias)
    foreach (['cover_id' => 'int unsigned NOT NULL DEFAULT 0', 'cover_begin' => 'date DEFAULT NULL', 'cover_end' => 'date DEFAULT NULL'] as $col => $def) {
        if (!$DB->fieldExists(Ferias::TABLE, $col)) {
            $DB->doQuery('ALTER TABLE `' . Ferias::TABLE . "` ADD COLUMN `$col` $def");
        }
    }
    // colunas acrescentadas depois da 1.4.4 inicial: função e horário próprio de cada analista
    foreach (['role' => "varchar(80) NOT NULL DEFAULT ''", 'h_start' => "varchar(5) NOT NULL DEFAULT ''", 'h_end' => "varchar(5) NOT NULL DEFAULT ''", 'sched' => "varchar(8) NOT NULL DEFAULT '12x36'", 'work_days' => "varchar(20) NOT NULL DEFAULT '1,2,3,4,5'"] as $col => $def) {
        if (!$DB->fieldExists(Equipe::TABLE, $col)) {
            $DB->doQuery('ALTER TABLE `' . Equipe::TABLE . "` ADD COLUMN `$col` $def");
        }
    }
}

/**
 * Bits novos do direito (uma vez por versão): quem configura o GLPI (direito "config" com atualização) recebe tudo
 * (ver, coordenar, aprovar férias); os demais perfis centrais ficam só com Ler, como antes.
 */
function plugin_datacenter360_rights(): void
{
    global $DB;
    $done = Config::getConfigurationValues(Equipe::CTX, ['rights_v'])['rights_v'] ?? '';
    if (version_compare((string) $done ?: '0', '1.4.4', '>=')) {
        return;
    }
    $all = READ | UPDATE | Access::APPROVE;
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Profile::getTable(), 'WHERE' => ['interface' => 'central']]) as $p) {
        $cfg = $DB->request(['FROM' => ProfileRight::getTable(), 'WHERE' => ['profiles_id' => $p['id'], 'name' => 'config']])->current();
        if ($cfg && ((int) $cfg['rights'] & UPDATE)) {
            $DB->update(ProfileRight::getTable(), ['rights' => $all], ['profiles_id' => $p['id'], 'name' => Menu::RIGHT]);
        }
    }
    Config::setConfigurationValues(Equipe::CTX, ['rights_v' => '1.4.4']);
}
