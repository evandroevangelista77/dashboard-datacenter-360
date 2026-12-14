<?php

use GlpiPlugin\Datacenter360\Access;
use GlpiPlugin\Datacenter360\Agora;
use GlpiPlugin\Datacenter360\Drawer;
use GlpiPlugin\Datacenter360\Equipe;
use GlpiPlugin\Datacenter360\Menu;
use GlpiPlugin\Datacenter360\Plantao;
use GlpiPlugin\Datacenter360\Ui;

Menu::guard();
$self = Menu::url('/front/plantao.php');
$canEdit = Access::canUpdate();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Menu::guard(true);
    $go = $self;
    try {
        switch ((string) ($_POST['action'] ?? '')) {
            case 'save':
                Plantao::save([
                    'id' => (int) ($_POST['id'] ?? 0), 'person' => $_POST['person'] ?? '', 'phone' => $_POST['phone'] ?? '', 'note' => $_POST['note'] ?? '',
                    'date_begin' => Ui::parseDate($_POST['date_begin'] ?? ''), 'date_end' => Ui::parseDate($_POST['date_end'] ?? ''),
                ]);
                Session::addMessageAfterRedirect('Plantão salvo.', false, INFO);
                break;
            case 'delete':
                Plantao::delete((int) ($_POST['id'] ?? 0));
                Session::addMessageAfterRedirect('Período de plantão removido.', false, INFO);
                break;
            case 'import_preview':
                $f = $_FILES['planilha'] ?? null;
                if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                    throw new RuntimeException('Escolha o arquivo da planilha (.xlsx) para enviar.');
                }
                if (strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION)) !== 'xlsx' || $f['size'] > 10 * 1024 * 1024) {
                    throw new RuntimeException('Envie um arquivo .xlsx de até 10 MB.');
                }
                $_SESSION['noc_plantao_import'] = ['name' => basename((string) $f['name']), 'periods' => Plantao::parseXlsx($f['tmp_name'])];
                $go = $self . '?importar=1';
                break;
            case 'import_apply':
                $imp = $_SESSION['noc_plantao_import'] ?? null;
                if (!$imp) {
                    throw new RuntimeException('A prévia expirou. Envie a planilha de novo.');
                }
                $res = Plantao::applyImport($imp['periods']);
                unset($_SESSION['noc_plantao_import']);
                Session::addMessageAfterRedirect($res['imported'] . ' período(s) da planilha importado(s) e ' . $res['projected'] . ' semana(s) projetada(s) pelo rodízio.', false, INFO);
                break;
            case 'import_cancel':
                unset($_SESSION['noc_plantao_import']);
                break;
            case 'project':
                $n = Plantao::project(date('Y-m-d', strtotime('+90 days')));
                Session::addMessageAfterRedirect($n . ' semana(s) projetada(s) pelo rodízio. Confira e ajuste o que for preciso.', false, INFO);
                break;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

Menu::header('Plantão', 'plantao');
$closeForm = function (): string {
    ob_start();
    Ui::closeForm();
    return (string) ob_get_clean();
};
$past = !empty($_GET['passado']);
$monday = date('Y-m-d', strtotime('monday this week'));
$from = $past ? date('Y-m-d', strtotime("$monday -12 weeks")) : $monday;
$to = $past ? date('Y-m-d', strtotime("$monday -1 day")) : date('Y-m-d', strtotime("$monday +12 weeks"));
$rows = Plantao::range($from, $to);
if ($past) {
    $rows = array_reverse($rows);
}
$now = Plantao::at();
$cur = $now['row'];

echo "<div class='noc-dash'>";
echo Ui::title('Plantão', 'Quem atende o NOC fora do expediente: dias úteis das ' . Equipe::setting('plantao_start') . ' às ' . Equipe::setting('plantao_end') . ' e fim de semana o dia todo. O rodízio é semanal (segunda a domingo).',
    ($past ? Ui::button('Voltar às próximas semanas', $self, 'ti-arrow-right', 'btn-outline-secondary') : Ui::button('Semanas anteriores', $self . '?passado=1', 'ti-history', 'btn-outline-secondary'))
    . Ui::button('Escala do NOC', Menu::url('/front/escala.php'), 'ti-calendar-time', 'btn-outline-secondary'));
echo Agora::strip();

$people = [];
foreach (Plantao::range(date('Y-m-d', strtotime('-90 days')), date('Y-m-d', strtotime('+90 days'))) as $r) {
    $people[$r['person']][] = $r;
}
$phoneLine = fn (array $r) => ($p = Plantao::phone($r)) !== '' ? $p : 'telefone não cadastrado';
$nextMon = date('Y-m-d', strtotime('monday next week'));
$nx = Plantao::forDay($nextMon);
$sourceColor = ['planilha' => '#8b5cf6', 'projecao' => '#f59e0b', 'manual' => '#22c55e'];

// ---- prévia da planilha enviada (só aparece depois do envio)
$imp = $canEdit ? ($_SESSION['noc_plantao_import'] ?? null) : null;
if ($imp && !empty($_GET['importar'])) {
    $pv = Plantao::previewImport($imp['periods']);
    echo "<div class='card mb-3 border-primary'><div class='card-header'><h3 class='card-title'><i class='ti ti-file-spreadsheet me-2'></i>Prévia da planilha · " . Ui::e($imp['name']) . "</h3></div><div class='card-body'>"
        . "<div class='row g-3 mb-3'>"
        . "<div class='col-md-3'><div class='text-secondary small'>Período lido</div><b>" . Ui::e(Ui::date($pv['min']) . ' a ' . Ui::date($pv['max'])) . "</b></div>"
        . "<div class='col-md-3'><div class='text-secondary small'>Períodos de plantão</div><b>" . (int) $pv['periods'] . "</b></div>"
        . "<div class='col-md-3'><div class='text-secondary small'>Serão substituídos</div><b>" . (int) $pv['drop'] . "</b> <span class='text-secondary small'>(planilha e rodízio projetado)</span></div>"
        . "<div class='col-md-3'><div class='text-secondary small'>Mantidos (lançados à mão)</div><b>" . (int) $pv['keep'] . '</b></div></div>'
        . "<div class='noc-pv'>";
    $tail = array_slice($imp['periods'], -14);
    echo implode('', array_map(fn ($r) => "<div class='noc-pv-row'><b>" . Ui::e(date('d/m/Y', strtotime($r['begin'])) . ' a ' . date('d/m/Y', strtotime($r['end']))) . '</b><span>' . Ui::avatar($r['person']) . ' ' . Ui::e($r['person']) . '</span></div>', $tail));
    echo "</div><p class='text-secondary small mt-2'>Mostrando os últimos " . count($tail) . " períodos da planilha. Depois da última data o rodízio semanal continua sozinho (ordem: " . Ui::e(implode(' → ', array_unique(array_column($imp['periods'], 'person')))) . ").</p>"
        . "<div class='d-flex gap-2'><form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='import_apply'><button class='btn btn-primary' type='submit'><i class='ti ti-check me-1'></i>Confirmar e atualizar o plantão</button>" . $closeForm()
        . "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='import_cancel'><button class='btn btn-outline-secondary' type='submit'>Cancelar</button>" . $closeForm() . '</div></div></div>';
}

// ---- próxima troca: até quando vai o plantonista atual e quem assume
$chg = Plantao::nextChange();
$chgHtml = '';
if ($chg) {
    $t0 = strtotime($chg['begin']);
    $t1 = strtotime($chg['ends']);
    $pct = $t1 > $t0 ? max(0, min(100, (time() - $t0) / ($t1 - $t0) * 100)) : 100;
    $left = max(0, $t1 - time());
    $leftTxt = $left >= 86400 ? floor($left / 86400) . ' d ' . floor(($left % 86400) / 3600) . ' h' : floor($left / 3600) . ' h ' . floor(($left % 3600) / 60) . ' min';
    $dn = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
    $fmt = fn (string $x) => $dn[(int) date('w', strtotime($x))] . ' ' . date('d/m', strtotime($x)) . ' às ' . date('H:i', strtotime($x));
    $chgHtml = "<div class='pl-change'><div class='pl-change-top'><span><i class='ti ti-arrows-exchange'></i> <b>Próxima troca:</b> " . Ui::e($fmt($chg['ends'])) . "</span><span class='text-secondary'>faltam " . Ui::e($leftTxt) . '</span></div>'
        . Ui::bar($pct, '#8b5cf6')
        . "<div class='small text-secondary mt-1'>" . ($chg['next'] ? 'Depois assume <b>' . Ui::e($chg['next']['person']) . '</b> (' . Ui::e($fmt($chg['starts'])) . ').' : 'Ainda sem plantonista lançado para depois desta troca.') . '</div></div>';
}

// ---- destaque: quem está de plantão agora e a próxima semana
$curP = $cur ? Plantao::phone($cur) : '';
echo "<div class='pl-hero'><div class='pl-hero-main " . ($now['active'] ? 'on' : '') . "'>"
    . "<div class='pl-hero-k'><i class='ti ti-phone-call'></i> " . ($now['active'] ? 'De plantão agora' : 'Fora do plantão agora') . '</div>';
if ($cur && $now['active']) {
    echo "<div class='pl-hero-who'>" . Ui::avatar($cur['person']) . "<div><div class='pl-name'>" . Ui::e($cur['person']) . "</div><div class='pl-phone'>"
        . ($curP !== '' ? "<i class='ti ti-phone'></i> " . Ui::e($curP) : "<span class='text-secondary'>telefone não cadastrado</span>") . '</div></div></div>'
        . "<div class='pl-hero-sub'>" . Ui::e($now['label']) . ' · este turno até ' . Ui::e(date('d/m H:i', strtotime($now['until']))) . '</div>' . $chgHtml;
} else {
    echo "<div class='pl-name text-secondary'>" . Ui::e($now['label']) . '</div>'
        . "<div class='pl-hero-sub'>" . ($cur ? 'Próximo plantão: ' . Ui::e($cur['person']) . ' · ' : '') . 'a partir de ' . Ui::e(date('d/m H:i', strtotime($now['until']))) . '</div>' . $chgHtml;
}
echo '</div>'
    . "<div class='pl-hero-next'><div class='pl-hero-k'><i class='ti ti-calendar-event'></i> Semana que vem</div>"
    . ($nx ? "<div class='pl-hero-who sm'>" . Ui::avatar($nx['person']) . "<div><div class='pl-name'>" . Ui::e($nx['person']) . "</div><div class='small text-secondary'>" . Ui::e(Ui::period($nx['date_begin'], $nx['date_end'])) . '</div></div></div>' : "<div class='text-secondary'>Sem plantonista lançado.</div>")
    . '</div>'
    . "<div class='pl-hero-rules'><div class='pl-hero-k'><i class='ti ti-clock'></i> Horários</div><div class='small'><b>Dia útil:</b> " . Ui::e(Equipe::setting('plantao_start') . ' às ' . Equipe::setting('plantao_end')) . "</div><div class='small'><b>Fim de semana e feriado:</b> 24 h</div><div class='small text-secondary'>Rodízio semanal (seg a dom)</div></div></div>";

// ---- semanas (cartões)
echo "<div class='noc-legend'><span><span class='noc-sw' style='background:#8b5cf6'></span> da planilha</span><span><span class='noc-sw' style='background:#f59e0b'></span> rodízio projetado (confirme)</span><span><span class='noc-sw' style='background:#22c55e'></span> lançado à mão</span></div>";
echo "<div class='pl-grid'>";
foreach ($rows as $r) {
    $isNow = $cur && (int) $cur['id'] === (int) $r['id'];
    $phone = Plantao::phone($r);
    $col = $sourceColor[$r['source']] ?? '#8b5cf6';
    $body = Drawer::lead(Ui::period($r['date_begin'], $r['date_end']) . ' · ' . (Plantao::SOURCES[$r['source']] ?? '')) . Drawer::item($r['person'], $phone !== '' ? 'Telefone: ' . $phone : 'Telefone não cadastrado', '', '', '#8b5cf6')
        . ($r['note'] ? Drawer::item('Observação', $r['note']) : '');
    if ($canEdit) {
        $body .= Drawer::section('Editar período') . "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='save'><input type='hidden' name='id' value='" . (int) $r['id'] . "'><div class='row g-2'>"
            . Ui::field('Plantonista', Ui::input('person', $r['person'], 'text', 'required'), 'col-md-6') . Ui::field('Telefone', Ui::input('phone', $r['phone']), 'col-md-6')
            . Ui::field('Início', Ui::input('date_begin', $r['date_begin'], 'date', 'required'), 'col-md-6') . Ui::field('Fim', Ui::input('date_end', $r['date_end'], 'date', 'required'), 'col-md-6')
            . Ui::field('Observação', Ui::input('note', $r['note']), 'col-12') . "</div><div class='noc-dr-actions'><button class='btn btn-primary' type='submit'><i class='ti ti-device-floppy me-1'></i>Salvar</button>" . $closeForm()
            . "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='delete'><input type='hidden' name='id' value='" . (int) $r['id'] . "'><button class='btn btn-outline-danger' type='submit' data-confirm='Remover este período de plantão?'><i class='ti ti-trash me-1'></i>Remover</button>" . $closeForm() . '</div>';
    }
    Drawer::add('pl-' . $r['id'], $r['person'], 'ti-phone-call', '#8b5cf6', $body);
    $b = strtotime($r['date_begin']);
    $e = strtotime($r['date_end']);
    echo "<button type='button' class='pl-card" . ($isNow ? ' now' : '') . "' style='--c:$col' data-drawer='pl-" . (int) $r['id'] . "'>"
        . "<div class='pl-card-h'><span class='pl-wk'>" . Ui::e(date('d/m', $b) . ' – ' . date('d/m', $e)) . "</span>" . ($isNow ? "<span class='pl-now'>agora</span>" : '') . '</div>'
        . "<div class='pl-card-p'>" . Ui::avatar($r['person']) . "<div><b>" . Ui::e($r['person']) . '</b><div class="small">'
        . ($phone !== '' ? "<i class='ti ti-phone me-1'></i>" . Ui::e($phone) : "<span class='text-secondary'>sem telefone</span>") . '</div></div></div>'
        . "<div class='pl-card-f'><span style='color:$col'><i class='ti ti-point-filled'></i>" . Ui::e(Plantao::SOURCES[$r['source']] ?? $r['source']) . '</span><span class="text-secondary">' . (int) round(($e - $b) / 86400 + 1) . ' dias</span></div></button>';
}
echo '</div>';
if (!$rows) {
    echo "<div class='card card-body text-center text-secondary'>Nenhum período de plantão neste intervalo.</div>";
}

// ---- equilíbrio do rodízio
$bal = Plantao::balance();
if ($bal) {
    $mx = max($bal);
    echo "<div class='card mt-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-scale me-2'></i>Equilíbrio do rodízio · últimos 12 meses</h3></div><div class='card-body'>";
    foreach ($bal as $nm => $dd) {
        echo "<div class='pl-bal'><span>" . Ui::avatar($nm) . ' ' . Ui::e($nm) . "</span><div>" . Ui::bar($dd / $mx * 100, '#8b5cf6') . "</div><b>" . $dd . ' dias</b></div>';
    }
    echo '</div></div>';
}

if ($canEdit) {
    // ---- atualizar pela planilha
    echo "<div class='card mt-4'><div class='card-header'><h3 class='card-title'><i class='ti ti-upload me-2'></i>Atualizar o plantão pela planilha</h3></div><div class='card-body'>"
        . "<p class='text-secondary small'>Envie a planilha <b>“Plantão Suporte Clientes”</b> (.xlsx) atualizada. O sistema lê as abas, mostra uma <b>prévia</b> e só atualiza depois da sua confirmação. Os períodos da planilha e do rodízio projetado a partir da primeira data lida são substituídos; o que foi lançado à mão e os telefones já cadastrados são mantidos.</p>"
        . "<form method='post' action='" . Ui::e($self) . "' enctype='multipart/form-data' class='noc-filters'><input type='hidden' name='action' value='import_preview'>"
        . Ui::filter('Arquivo (.xlsx)', "<input class='form-control' type='file' name='planilha' accept='.xlsx' required>")
        . "<button class='btn btn-primary' type='submit'><i class='ti ti-file-search me-1'></i>Enviar e ver a prévia</button>" . $closeForm() . '</div></div>';

    echo "<div class='card mt-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-plus me-2'></i>Lançar período de plantão</h3></div><div class='card-body'><form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='save'><div class='row g-3'>"
        . Ui::field('Plantonista', Ui::input('person', '', 'text', "required list='noc-plantonistas'"), 'col-md-3') . '<datalist id="noc-plantonistas">' . implode('', array_map(fn ($n) => '<option value="' . Ui::e($n) . '">', array_keys($people))) . '</datalist>'
        . Ui::field('Telefone', Ui::input('phone'), 'col-md-2') . Ui::field('Início', Ui::input('date_begin', '', 'date', "required data-fim='pf'"), 'col-md-2') . Ui::field('Fim', Ui::input('date_end', '', 'date', "required id='pf'"), 'col-md-2')
        . "<div class='col-md-3 d-flex align-items-end'><button class='btn btn-primary w-100' type='submit'><i class='ti ti-device-floppy me-1'></i>Lançar</button></div></div>" . $closeForm() . '</div></div>';
    echo "<div class='card mt-3'><div class='card-body d-flex justify-content-between align-items-center flex-wrap gap-2'><div class='text-secondary small'>O rodízio semanal ("
        . Ui::e(implode(' → ', Plantao::order())) . ") continua sozinho todos os dias até " . (int) Equipe::setting('auto_extend_days') . " dias à frente.</div>"
        . "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='project'><button class='btn btn-outline-primary' type='submit'><i class='ti ti-refresh me-1'></i>Projetar agora (90 dias)</button>" . $closeForm() . '</div></div>';
}
echo '</div>';
Menu::footer();
