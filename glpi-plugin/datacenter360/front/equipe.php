<?php

use GlpiPlugin\Datacenter360\Cobranca;
use GlpiPlugin\Datacenter360\Equipe;
use GlpiPlugin\Datacenter360\Escala;
use GlpiPlugin\Datacenter360\Ferias;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Ui;

global $DB;
Menu::guard();
if (!\GlpiPlugin\Datacenter360\Access::canConfigure()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$self = Menu::url('/front/equipe.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $go = $self;
    try {
        switch ((string) ($_POST['action'] ?? '')) {
            case 'analyst':
                Equipe::save($_POST);
                Session::addMessageAfterRedirect('Analista salvo.', false, INFO);
                break;
            case 'cover':
                Ferias::setCover((int) ($_POST['id'] ?? 0), (int) ($_POST['cover_id'] ?? 0), (string) Ui::parseDate($_POST['cover_begin'] ?? ''), (string) Ui::parseDate($_POST['cover_end'] ?? ''));
                Session::addMessageAfterRedirect('Cobertura das férias salva e a escala do período foi refeita.', false, INFO);
                break;
            case 'cobranca':
                Cobranca::saveSettings($_POST);
                Session::addMessageAfterRedirect('Configuração da cobrança salva.', false, INFO);
                $go .= '#cobranca';
                break;
            case 'settings':
                Equipe::saveSettings($_POST);
                Escala::generate(date('Y-m-d'), date('Y-m-d', strtotime('+' . max(7, (int) Equipe::setting('auto_extend_days')) . ' days')));
                Session::addMessageAfterRedirect('Ajustes salvos. Os turnos que ainda não existiam foram gerados com o rodízio.', false, INFO);
                break;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

Menu::header('Configurações', 'equipe');
$closeForm = function (): string {
    ob_start();
    Ui::closeForm();
    return (string) ob_get_clean();
};
$people = Equipe::all(false);
$active = array_map(fn ($a) => $a['name'], array_filter(Equipe::all(), fn ($a) => !Equipe::isOffice($a)));
$users = [0 => '— não ligado —'] + Ui::users();

echo "<div class='noc-dash'>";
echo Ui::title('Configurações', 'Equipe e horários (analistas, rodízio da escala, turnos e plantão) e a cobrança de chamados.',
    Ui::button('Conexão do painel (Zabbix)', Menu::url('/front/config.form.php'), 'ti-plug-connected', 'btn-outline-secondary')
    . Ui::button('Escala do NOC', Menu::url('/front/escala.php'), 'ti-calendar-time', 'btn-outline-secondary'));
$unlinked = array_filter(Equipe::all(), fn ($a) => !(int) $a['users_id']);
if ($unlinked) {
    echo "<div class='noc-todo'><b>Falta ligar ao usuário do GLPI:</b> " . Ui::e(implode(', ', array_map(fn ($a) => Equipe::first($a['name']), $unlinked)))
        . '. Sem a ligação o analista não consegue pedir as próprias férias nem aparece como técnico nos chamados.</div>';
}

echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-users-group me-2'></i>Analistas e horários</h3></div><div class='card-body'>"
    . "<p class='text-secondary small'><b>12x36</b> entra no rodízio dos turnos de 12 h (duplas A/B, abaixo). <b>8x5</b> trabalha só nos dias marcados, em horário comercial (padrão " . Ui::e(Equipe::setting('office_start')) . '–' . Ui::e(Equipe::setting('office_end')) . "), e não entra no rodízio. Horário em branco no 12x36 usa o padrão do turno (" . Ui::e(Equipe::setting('shift_day')) . '–' . Ui::e(Equipe::setting('shift_night')) . ' de dia e ' . Ui::e(Equipe::setting('shift_night')) . '–' . Ui::e(Equipe::setting('shift_day')) . ' de noite).</p>';
$fields = fn (array $a, bool $new) => Ui::field($new ? 'Novo analista' : 'Analista', Ui::input('name', $a['name'] ?? '', 'text', 'required'), 'col-md-3')
    . Ui::field('Função', Ui::input('role', $a['role'] ?? '', 'text', "maxlength='60' placeholder='Analista N1'"), 'col-md-2')
    . Ui::field('Usuário do GLPI', Ui::select('users_id', $users, (int) ($a['users_id'] ?? 0)), 'col-md-3')
    . Ui::field('Entrada', Ui::input('h_start', $a['h_start'] ?? '', 'time'), 'col-md-2')
    . Ui::field('Saída', Ui::input('h_end', $a['h_end'] ?? '', 'time'), 'col-md-2')
    . Ui::field('Tipo de escala', Ui::select('sched', Equipe::SCHEDS, $a['sched'] ?? '12x36', "data-sched"), 'col-md-3')
    . "<div class='col-md-4'><label class='form-label'>Dias da semana (só 8x5)</label><div class='noc-wd" . (Equipe::isOffice($a ?: null) ? '' : ' off') . "'>" . implode('', array_map(
        fn ($n, $l) => "<label><input type='checkbox' name='work_days[]' value='$n'" . (in_array($n, Equipe::workDays($a ?: null), true) ? ' checked' : '') . "><span>$l</span></label>", array_keys(Equipe::WEEKDAYS), Equipe::WEEKDAYS)) . '</div></div>'
    . Ui::field('E-mail', Ui::input('email', $a['email'] ?? ''), 'col-md-3') . Ui::field('Telefone', Ui::input('phone', $a['phone'] ?? ''), 'col-md-2');
$colorInput = fn (array $a) => "<input type='color' title='Cor' class='form-control form-control-color' name='color' value='" . Ui::e(Equipe::color($a ?: ['id' => count($people) + 1, 'color' => ''])) . "'>";
foreach ($people as $a) {
    echo "<form method='post' action='" . Ui::e($self) . "' class='row g-2 align-items-end pb-3 mb-3 border-bottom'><input type='hidden' name='action' value='analyst'><input type='hidden' name='id' value='" . (int) $a['id'] . "'>"
        . $fields($a, false)
        . "<div class='col-12 d-flex gap-3 align-items-center'>" . $colorInput($a) . "<label class='form-check mb-0'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . ($a['is_active'] ? ' checked' : '') . "> <span class='form-check-label'>Ativo</span></label>"
        . "<button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button></div>" . $closeForm();
}
echo "<h4 class='mt-2'><i class='ti ti-user-plus me-1'></i>Cadastrar novo analista</h4><form method='post' action='" . Ui::e($self) . "' class='row g-2 align-items-end'><input type='hidden' name='action' value='analyst'>"
    . $fields([], true)
    . "<div class='col-12 d-flex gap-3 align-items-center'>" . $colorInput([]) . "<div><button class='btn btn-outline-primary w-100' type='submit'><i class='ti ti-plus me-1'></i>Cadastrar</button></div></div>" . $closeForm() . '</div></div>';


// ---- cobertura de férias: quem cobre cada período de férias, com início e fim
$rot = array_filter($people, fn ($a) => $a['is_active'] && !Equipe::isOffice($a));
$leaves = iterator_to_array($DB->request(['FROM' => Ferias::TABLE, 'WHERE' => ['status' => [Ferias::PENDING, Ferias::APPROVED], ['date_end' => ['>=', date('Y-m-d')]]], 'ORDER' => 'date_begin']), false);
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-arrows-exchange me-2'></i>Cobertura de férias</h3></div><div class='card-body'>"
    . "<p class='text-secondary small'>Para cada férias, escolha <b>quem cobre</b> e <b>de que dia a que dia</b> (por padrão, as férias inteiras). A cobertura entra na escala assim que as férias são <b>aprovadas</b>; quem não tiver cobertura combinada é substituído pelo analista de cobertura padrão (" . Ui::e(Equipe::short((int) Equipe::setting('cover_id'))) . '), definido em Rodízio da escala e horários.</p>';
if (!$leaves) {
    echo "<div class='text-secondary'>Nenhuma férias programada. Os pedidos feitos em <a href='" . Ui::e(Menu::url('/front/ferias.php')) . "'>Férias da equipe</a> aparecem aqui.</div>";
}
foreach ($leaves as $l) {
    $who = (int) $l['analysts_id'];
    $opts = [0 => '— padrão (' . Equipe::short((int) Equipe::setting('cover_id')) . ') —'] + array_map(fn ($a) => $a['name'], array_filter($rot, fn ($a) => (int) $a['id'] !== $who));
    $st = Ferias::STATUSES[(int) $l['status']];
    echo "<form method='post' action='" . Ui::e($self) . "' class='row g-2 align-items-end pb-3 mb-3 border-bottom'><input type='hidden' name='action' value='cover'><input type='hidden' name='id' value='" . (int) $l['id'] . "'>"
        . "<div class='col-md-3'><label class='form-label'>Férias de</label><div><b>" . Ui::e(Equipe::name($who)) . '</b><br><small class="text-secondary">' . Ui::e(Ui::period($l['date_begin'], $l['date_end'])) . ' · ' . Ui::badge($st[0], $st[1]) . '</small></div></div>'
        . Ui::field('Quem cobre', Ui::select('cover_id', $opts, (int) $l['cover_id']), 'col-md-3')
        . Ui::field('Cobre de', Ui::input('cover_begin', $l['cover_begin'] ?: $l['date_begin'], 'date', "min='" . Ui::e($l['date_begin']) . "' max='" . Ui::e($l['date_end']) . "'"), 'col-md-2')
        . Ui::field('até', Ui::input('cover_end', $l['cover_end'] ?: $l['date_end'], 'date', "min='" . Ui::e($l['date_begin']) . "' max='" . Ui::e($l['date_end']) . "'"), 'col-md-2')
        . "<div class='col-md-2'><button class='btn btn-primary w-100' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button></div>" . $closeForm();
}
echo '</div></div>';

$v = fn ($k) => Equipe::setting($k);
$cover = [0 => '— sem cobertura —'] + $active;
$pick = fn ($k) => Ui::select($k, [0 => '—'] + $active, (int) $v($k));
echo "<div class='card'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2'></i>Rodízio da escala e horários</h3></div><div class='card-body'><form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='settings'><div class='row g-3'>"
    . Ui::field('Dupla A · turno do dia', $pick('pair_a_day'), 'col-md-3') . Ui::field('Dupla A · turno da noite', $pick('pair_a_night'), 'col-md-3')
    . Ui::field('Dupla B · turno do dia', $pick('pair_b_day'), 'col-md-3') . Ui::field('Dupla B · turno da noite', $pick('pair_b_night'), 'col-md-3')
    . Ui::field('Dia em que trabalha a dupla A', Ui::input('pair_anchor', $v('pair_anchor'), 'date'), 'col-md-3') . Ui::field('Analista de cobertura (férias)', Ui::select('cover_id', $cover, (int) $v('cover_id')), 'col-md-3')
    . Ui::field('Mínimo de analistas disponíveis', Ui::input('min_staff', $v('min_staff'), 'number', "min='1' max='10'"), 'col-md-3')
    . Ui::field('Completar a escala à frente (dias)', Ui::input('auto_extend_days', $v('auto_extend_days'), 'number', "min='7' max='365'"), 'col-md-3')
    . Ui::field('Turno do dia começa às', Ui::input('shift_day', $v('shift_day'), 'time'), 'col-md-3') . Ui::field('Turno da noite começa às', Ui::input('shift_night', $v('shift_night'), 'time'), 'col-md-3')
    . Ui::field('Plantão (dia útil) começa às', Ui::input('plantao_start', $v('plantao_start'), 'time'), 'col-md-3') . Ui::field('Plantão termina às (manhã seguinte)', Ui::input('plantao_end', $v('plantao_end'), 'time'), 'col-md-3')
    . "</div><div class='mt-3'><button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button></div>" . $closeForm()
    . "<p class='text-secondary small mt-3 mb-0'>As duas duplas se alternam dia a dia. Mudar as duplas vale só para turnos ainda não gerados; para refazer um período use “Gerar escala” na tela da escala.</p></div></div>";
$cob = Cobranca::settings();
echo "<div class='card mt-3' id='cobranca'><div class='card-header'><h3 class='card-title'><i class='ti ti-bell-ringing me-2'></i>Cobrança de chamados</h3></div><div class='card-body'>"
    . "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='cobranca'><div class='row g-3'>"
    . Ui::field('Cobrar após quantos dias sem interação', Ui::input('days', $cob['days'], 'number', "min='1' max='365' required"), 'col-md-3')
    . Ui::field('Período de abertura padrão (tela e PDF automático)', Ui::select('period', Cobranca::PERIODS, $cob['period']), 'col-md-5')
    . "<div class='col-md-4 d-flex align-items-end'><label class='form-check form-switch mb-2'><input class='form-check-input' type='checkbox' name='auto' value='1'" . ($cob['auto'] ? ' checked' : '') . "><span class='form-check-label'>Gerar o PDF automaticamente (de hora em hora)</span></label></div>"
    . "</div><div class='mt-3'><button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button></div>" . $closeForm() . '</div></div>';
echo '</div>';
Menu::footer();
