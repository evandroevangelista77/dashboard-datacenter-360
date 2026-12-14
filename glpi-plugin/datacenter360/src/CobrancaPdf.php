<?php

namespace GlpiPlugin\Datacenter360;

use TCPDF;

/**
 * PDF executivo de cobrança (A4 paisagem). Por padrão cabe em uma página: conclusão, gráficos e os chamados a cobrar.
 * Com 'full' sai o detalhado (resumo por área, gráficos, quadro e a ficha de cada um); com 'single', só a ficha do chamado.
 */
class CobrancaPdf
{
    private const W = 297.0;
    private const H = 210.0;
    private const MX = 12.0;
    private const CW = 273.0;
    private const BOTTOM = 196.0;

    private const NAVY = [10, 27, 56];
    private const INK = [15, 31, 58];
    private const MUTED = [102, 119, 145];
    private const CARD = [245, 247, 250];
    private const LINE = [225, 230, 237];
    private const RED = [197, 48, 48];
    private const AMBER = [183, 121, 31];
    private const BLUE = [42, 111, 209];
    private const GREEN = [21, 147, 95];
    private const TRACK = [226, 232, 241];

    private TCPDF $p;
    private float $y = 0;

    private function __construct(private array $tickets, private array $meta)
    {
    }

    /**
     * @param array $tickets saída de Cobranca::filter()
     * @param array{days:int,period:string,who:string,at:int,new?:int[],all?:array,full?:bool,single?:bool} $meta all = fila em aberto para os gráficos
     */
    public static function build(array $tickets, array $meta): string
    {
        return (new self(array_values($tickets), $meta))->render();
    }

    private function render(): string
    {
        $p = $this->p = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $p->setPrintHeader(false);
        $p->setPrintFooter(false);
        $p->SetMargins(0, 0, 0);
        $p->SetAutoPageBreak(false, 0);
        $p->SetCreator('NOC 360');
        $p->SetAuthor('OAKMONT GROUP');
        $p->SetTitle('Cobrança de chamados - ' . date('d/m/Y'));
        if (!empty($this->meta['single']) && $this->tickets) {
            $this->details();
        } elseif (empty($this->meta['full'])) {
            $this->onePage();
        } else {
            $this->summary();
            if (!empty($this->meta['all'])) {
                $this->charts(array_values($this->meta['all']));
            }
            if ($this->tickets) {
                $this->table();
                $this->details();
            }
        }
        $total = $p->getNumPages();
        for ($i = 1; $i <= $total; $i++) {
            $p->setPage($i);
            $this->text(self::MX, 201, 200, 4, 'OAKMONT GROUP · Documento confidencial · Gerado em ' . date('d/m/Y H:i') . ' · ' . $this->meta['who'], 7.2, '', self::MUTED);
            $this->text(self::MX + self::CW - 45, 201, 45, 4, "Página $i de $total", 7.2, '', self::MUTED, 'R');
        }
        return (string) $p->Output('', 'S');
    }

    private function newPage(string $title): void
    {
        $p = $this->p;
        $p->AddPage();
        $p->SetFillColor(...self::NAVY);
        $p->Rect(0, 0, self::W, 24, 'F');
        $path = dirname(__DIR__) . '/public/img/oakmont-branco.png';
        $p->Image('@' . (string) file_get_contents($path), self::MX, 2.5, 29, 0, 'PNG');
        $this->text(self::MX + 38, 6, 170, 6, $title, 15, 'B', [255, 255, 255]);
        $this->text(self::MX + 38, 14, 200, 4, 'Sem interação há mais de ' . $this->meta['days'] . ' dia(s) · ' . (Cobranca::PERIODS[$this->meta['period']] ?? '') . ' · posição de ' . Cobranca::dt($this->meta['at']), 8.5, '', [201, 216, 238]);
        $this->text(self::MX + self::CW - 45, 6, 45, 4, 'NOC 360', 8, '', [159, 192, 232], 'R');
        $p->SetDrawColor(...self::LINE);
        $p->SetLineWidth(0.2);
        $p->Line(self::MX, 199, self::MX + self::CW, 199);
        $this->y = 30;
    }

    private function summary(): void
    {
        $p = $this->p;
        $this->newPage('Cobrança de chamados do NOC');
        $t = $this->tickets;
        $kpis = [
            ['CHAMADOS NA COBRANÇA', (string) count($t), self::INK],
            ['MAIOR TEMPO SEM INTERAÇÃO', ($t ? max(array_column($t, 'idle_days')) : 0) . ' d', self::RED],
            ['COM SLA VENCIDO', (string) count(array_filter($t, fn ($x) => $x['late'])), self::RED],
            ['PENDENTES', (string) count(array_filter($t, fn ($x) => $x['status_id'] === 4)), self::AMBER],
            ['NOVOS NESTA COBRANÇA', isset($this->meta['new']) ? (string) count($this->meta['new']) : '—', self::INK],
        ];
        $w = (self::CW - 4 * 4) / 5;
        foreach ($kpis as $i => [$label, $value, $color]) {
            $x = self::MX + $i * ($w + 4);
            $p->RoundedRect($x, $this->y, $w, 24, 2, '1111', 'DF', ['width' => 0.25, 'color' => self::LINE], self::CARD);
            $p->SetFillColor(...$color);
            $p->Rect($x, $this->y + 3, 1.2, 18, 'F');
            $this->text($x + 4, $this->y + 3, $w - 6, 4, $label, 7.5, '', self::MUTED);
            $this->text($x + 4, $this->y + 9.5, $w - 6, 10, $value, 22, 'B', $color);
        }
        $this->y += 32;

        $areas = [];
        foreach ($t as $x) {
            $a = &$areas[$x['area']];
            $a ??= ['n' => 0, 'idle' => 0, 'late' => 0, 'clients' => [], 'ids' => []];
            $a['n']++;
            $a['idle'] = max($a['idle'], $x['idle_days']);
            $a['late'] += $x['late'] ? 1 : 0;
            $a['clients'][$x['client']] = true;
            $a['ids'][] = $x['id'];
            unset($a);
        }
        uasort($areas, fn ($a, $b) => $b['n'] <=> $a['n'] ?: $b['idle'] <=> $a['idle']);
        $this->text(self::MX, $this->y, 200, 5, 'Quem precisa responder', 12, 'B', self::INK);
        $this->y += 8;
        if (!$areas) {
            $this->text(self::MX, $this->y, 200, 5, 'Nenhum chamado passou do prazo sem interação.', 10, '', self::MUTED);
            return;
        }
        $rows = [];
        foreach ($areas as $name => $a) {
            $rows[] = [(string) $name, (string) $a['n'], $a['idle'] . ' d', (string) $a['late'], implode(', ', array_keys($a['clients'])), implode(', ', $a['ids'])];
        }
        $this->grid([['Área ou responsável', 72], ['Qtd.', 14], ['Mais parado', 24], ['SLA vencido', 22], ['Cliente(s)', 48], ['Chamados', 93]], $rows, 'Cobrança de chamados do NOC');
    }

    /* ------------------------------------------------------------------ gráficos (desenhados no próprio PDF) */

    // paleta executiva: azul-marinho em tons para quantidade; vermelho só para o que exige ação
    private const C_OK = [46, 92, 150];
    private const C_MID = [112, 146, 194];
    private const C_SOFT = [178, 198, 226];
    private const C_ALERT = [190, 52, 52];
    private const C_GRID = [234, 238, 244];

    /** Panorama de toda a fila em aberto, com a conclusão escrita no topo. */
    private function charts(array $all): void
    {
        $this->newPage('Panorama executivo da fila');
        $total = count($all);
        $stale = count(array_filter($all, fn ($t) => $t['stale']));
        $late = count(array_filter($all, fn ($t) => $t['late']));
        $noSla = count(array_filter($all, fn ($t) => !$t['due']));
        $oldest = max(array_column($all, 'age_days'));
        $avg = (int) round(array_sum(array_column($all, 'age_days')) / $total);

        $this->headline($all, 29);

        $w = (self::CW - 2 * 4) / 3;
        $y = 48.0;

        // 1) interação em dia (rosca)
        $this->panel(self::MX, $y, $w, 66, 'Interação em dia', 'Fila em aberto pela regra da cobrança');
        $cx = self::MX + 27;
        $cy = $y + 39;
        $this->donut($cx, $cy, 20, [[$total - $stale, self::C_OK], [$stale, self::C_ALERT]]);
        $this->text($cx - 15, $cy - 6, 30, 8, round(($total - $stale) / $total * 100) . '%', 19, 'B', self::INK, 'C');
        $this->text($cx - 15, $cy + 2.6, 30, 4, 'em dia', 7.5, '', self::MUTED, 'C');
        foreach ([['Em dia', $total - $stale, self::C_OK], ['Parados', $stale, self::C_ALERT]] as $i => [$label, $n, $color]) {
            $ly = $y + 27 + $i * 15;
            $p->SetFillColor(...$color);
            $p->Rect(self::MX + 54, $ly + 1, 1.4, 10, 'F');
            $this->text(self::MX + 58, $ly, $w - 60, 4, $label, 8, '', self::MUTED);
            $this->text(self::MX + 58, $ly + 4.6, $w - 60, 7, (string) $n, 15, 'B', self::INK);
        }

        // 2) tempo sem interação
        $bars = [];
        foreach (['até 1 d' => [0, 1], '2 a 3 d' => [2, 3], '4 a 7 d' => [4, 7], '8 a 15 d' => [8, 15], '16 d +' => [16, PHP_INT_MAX]] as $label => [$min, $max]) {
            // vermelho = parte que já passou do prazo (a mesma regra dos "parados")
            $in = array_filter($all, fn ($t) => $t['idle_days'] >= $min && $t['idle_days'] <= $max);
            $over = count(array_filter($in, fn ($t) => $t['stale']));
            $bars[] = [$label, [[count($in) - $over, self::C_OK], [$over, self::C_ALERT]]];
        }
        $this->columns(self::MX + $w + 4, $y, $w, 66, 'Tempo sem interação', 'Em vermelho, o que passou do prazo', $bars, $total);

        // 3) idade
        $bars = [];
        foreach (['até 7 d' => [0, 7, self::C_SOFT], '8 a 15 d' => [8, 15, self::C_MID], '16 a 30 d' => [16, 30, self::C_OK], '31 a 90 d' => [31, 90, [27, 58, 105]], '91 d +' => [91, PHP_INT_MAX, self::NAVY]] as $label => [$min, $max, $color]) {
            $bars[] = [$label, [[count(array_filter($all, fn ($t) => $t['age_days'] >= $min && $t['age_days'] <= $max)), $color]]];
        }
        $this->columns(self::MX + 2 * ($w + 4), $y, $w, 66, 'Idade da fila', 'Há quanto tempo os chamados estão abertos', $bars, $total);

        // 4) por área e 5) por cliente
        $half = (self::CW - 4) / 2;
        $this->stacked(self::MX, 118, $half, 58, 'Quem está com a fila', $all, 'area');
        $this->stacked(self::MX + $half + 4, 118, $half, 58, 'Volume por cliente', $all, 'client');

        // 6) prazo de solução e 7) status (barras de 100%)
        $this->share(self::MX, 180, $half, 'Prazo de solução (SLA)', [['No prazo', $total - $late - $noSla, self::C_OK], ['Vencido', $late, self::C_ALERT], ['Sem SLA', $noSla, self::C_SOFT]]);
        $status = array_count_values(array_column($all, 'status'));
        arsort($status);
        $colors = [self::NAVY, self::C_OK, self::C_MID, self::C_SOFT];
        $parts = [];
        foreach (array_keys($status) as $i => $name) {
            $parts[] = [(string) $name, $status[$name], $colors[min($i, 3)]];
        }
        $this->share(self::MX + $half + 4, 180, $half, 'Situação no GLPI', $parts);
    }

    /** Conclusão: o que o leitor precisa saber antes de olhar os gráficos. */
    private function headline(array $all, float $y): void
    {
        $total = count($all);
        $stale = count(array_filter($all, fn ($t) => $t['stale']));
        $late = count(array_filter($all, fn ($t) => $t['late']));
        $oldest = max(array_column($all, 'age_days'));
        $avg = (int) round(array_sum(array_column($all, 'age_days')) / $total);
        $p = $this->p;
        $p->RoundedRect(self::MX, $y, self::CW, 15, 2, '1111', 'F', [], self::CARD);
        $p->SetFillColor(...($stale ? self::C_ALERT : self::GREEN));
        $p->Rect(self::MX, $y, 1.8, 15, 'F');
        $byClient = array_count_values(array_column($all, 'client'));
        arsort($byClient);
        $top = (string) array_key_first($byClient);
        $head = $stale
            ? "$stale de $total chamados em aberto " . ($stale === 1 ? 'está parado' : 'estão parados') . ' além do prazo de ' . $this->meta['days'] . ' dia(s) sem interação.'
            : "Os $total chamados em aberto tiveram interação dentro do prazo de " . $this->meta['days'] . ' dia(s).';
        $this->text(self::MX + 6, $y + 2.2, self::CW - 10, 5, $head, 11.5, 'B', self::INK);
        $this->text(self::MX + 6, $y + 8.4, self::CW - 10, 4, "$late com prazo de solução vencido · idade média de $avg dia(s), o mais antigo com $oldest · maior volume: $top ({$byClient[$top]} de $total).", 8.5, '', self::MUTED);
    }

    /* ------------------------------------------------------------------ versão de uma página */

    private function onePage(): void
    {
        $this->newPage('Cobrança de chamados do NOC');
        $all = array_values($this->meta['all'] ?? $this->tickets);
        $y = 28.0;
        if ($all) {
            $this->headline($all, $y);
            $y += 18;
            $total = count($all);
            $stale = count(array_filter($all, fn ($t) => $t['stale']));
            $p = $this->p;

            // rosca: interação em dia
            $w1 = 70.0;
            $this->panel(self::MX, $y, $w1, 48, 'Interação em dia');
            $cx = self::MX + 23;
            $cy = $y + 28;
            $this->donut($cx, $cy, 16, [[$total - $stale, self::C_OK], [$stale, self::C_ALERT]]);
            $this->text($cx - 14, $cy - 4.6, 28, 7, round(($total - $stale) / $total * 100) . '%', 16, 'B', self::INK, 'C');
            $this->text($cx - 14, $cy + 2.4, 28, 4, 'em dia', 7, '', self::MUTED, 'C');
            foreach ([['Em dia', $total - $stale, self::C_OK], ['Parados', $stale, self::C_ALERT]] as $i => [$label, $n, $color]) {
                $ly = $y + 17 + $i * 13;
                $p->SetFillColor(...$color);
                $p->Rect(self::MX + 46, $ly + 0.6, 1.2, 9, 'F');
                $this->text(self::MX + 49, $ly, 20, 3.6, $label, 7.5, '', self::MUTED);
                $this->text(self::MX + 49, $ly + 3.8, 20, 6, (string) $n, 13, 'B', self::INK);
            }

            $bars = [];
            foreach (['até 1 d' => [0, 1], '2 a 3 d' => [2, 3], '4 a 7 d' => [4, 7], '8 a 15 d' => [8, 15], '16 d +' => [16, PHP_INT_MAX]] as $label => [$min, $max]) {
                $in = array_filter($all, fn ($t) => $t['idle_days'] >= $min && $t['idle_days'] <= $max);
                $over = count(array_filter($in, fn ($t) => $t['stale']));
                $bars[] = [$label, [[count($in) - $over, self::C_OK], [$over, self::C_ALERT]]];
            }
            $this->columns(self::MX + $w1 + 4, $y, 82, 48, 'Tempo sem interação', 'Em vermelho, o que passou do prazo', $bars, $total);
            $x3 = self::MX + $w1 + 4 + 82 + 4;
            $this->stacked($x3, $y, self::MX + self::CW - $x3, 48, 'Quem está com a fila', $all, 'area', 5);
            $y += 52;
        }
        $this->chargeList($y);
    }

    /** Os chamados a cobrar, do mais parado para o menos, com o último registro; o que não couber vai para o detalhado. */
    private function chargeList(float $y): void
    {
        $p = $this->p;
        $n = count($this->tickets);
        $this->text(self::MX, $y, 180, 5, 'Chamados para cobrar (' . $n . ')', 11, 'B', self::INK);
        $y += 6.5;
        if (!$n) {
            $this->text(self::MX, $y, 200, 5, 'Nenhum chamado passou do prazo sem interação.', 9.5, '', self::MUTED);
            return;
        }
        $cols = [['Chamado', 15], ['Cliente e título', 67], ['Com quem está', 48], ['Status', 24], ['Aberto', 17], ['Parado', 12], ['Último registro', 90]];
        $p->SetFillColor(...self::NAVY);
        $p->Rect(self::MX, $y, self::CW, 6, 'F');
        $x = self::MX;
        foreach ($cols as [$label, $w]) {
            $this->text($x + 1.5, $y + 1.2, $w - 3, 3.6, $label, 7.5, 'B', [255, 255, 255]);
            $x += $w;
        }
        $y += 6;
        $room = self::BOTTOM - $y;
        // poucas linhas: até 3 linhas de texto por chamado; muitas: uma só
        $per = $n * 11.6 <= $room ? 3 : ($n * 8.2 <= $room ? 2 : 1);
        $h = $per * 3.5 + 1.2 + ($per > 1 ? 0 : 0.4);
        $fit = (int) floor($room / $h);
        $show = $n > $fit ? (int) floor(($room - 5) / $h) : $n;
        foreach (array_slice($this->tickets, 0, $show) as $i => $t) {
            if ($i % 2) {
                $p->SetFillColor(...self::CARD);
                $p->Rect(self::MX, $y, self::CW, $h, 'F');
            }
            $p->SetFillColor(...($t['stale'] ? self::C_ALERT : self::C_OK));
            $p->Rect(self::MX, $y + 0.3, 0.9, $h - 0.6, 'F');
            $e = $t['last'];
            $last = $e ? date('d/m H:i', $e['ts']) . ' · ' . $e['author'] . ': ' . trim(str_replace(["\n", '[imagem]'], [' ', '(imagem)'], $e['text'])) : 'Nenhuma interação desde a abertura.';
            $cells = [(string) $t['id'], $t['client'] . ' · ' . $t['title'], $t['holder'], $t['status'], date('d/m/y', $t['opened']), $t['idle_days'] . ' d', $last];
            $x = self::MX;
            foreach ($cells as $k => $value) {
                $w = $cols[$k][1];
                $lines = $this->lines($value, $w - 3, 7.6);
                if (count($lines) > $per) {
                    $lines = array_slice($lines, 0, $per);
                    $lines[$per - 1] = mb_substr($lines[$per - 1], 0, -3) . '...';
                }
                foreach ($lines as $j => $line) {
                    $this->text($x + 1.5, $y + 0.8 + $j * 3.5, $w - 3, 3.5, $line, 7.6, $k === 0 || $k === 5 ? 'B' : '', $k === 5 && $t['stale'] ? self::C_ALERT : self::INK);
                }
                if ($k === 0 && $t['url'] ?? '') {
                    $p->Link($x, $y, $w, $h, $t['url']);
                }
                $x += $w;
            }
            $y += $h;
        }
        if ($show < $n) {
            $this->text(self::MX, $y + 1, self::CW, 4, 'Mais ' . ($n - $show) . ' chamado(s) não couberam nesta página: veja o PDF detalhado na tela Cobrança de chamados.', 7.8, 'B', self::C_ALERT);
        }
    }

    private function panel(float $x, float $y, float $w, float $h, string $title, string $sub = ''): void
    {
        $this->p->RoundedRect($x, $y, $w, $h, 2, '1111', 'DF', ['width' => 0.25, 'color' => self::LINE], [255, 255, 255]);
        $this->text($x + 4, $y + 2.8, $w - 8, 5, $title, 10, 'B', self::INK);
        if ($sub !== '') {
            $this->text($x + 4, $y + 8, $w - 8, 4, $sub, 7.2, '', self::MUTED);
        }
    }

    /** Barra com os cantos arredondados só na ponta ($corners na ordem do TCPDF: sup. dir., inf. dir., inf. esq., sup. esq.). */
    private function bar(float $x, float $y, float $w, float $h, array $color, string $corners = '0000'): void
    {
        $r = min(1.2, $w / 2, $h / 2);
        if ($corners === '0000' || $r < 0.3) {
            $this->p->SetFillColor(...$color);
            $this->p->Rect($x, $y, $w, $h, 'F');
            return;
        }
        $this->p->RoundedRect($x, $y, $w, $h, $r, $corners, 'F', [], $color);
    }

    /** @param array<array{0:int,1:array}> $parts [quantidade, cor] */
    private function donut(float $cx, float $cy, float $r, array $parts): void
    {
        $p = $this->p;
        $sum = array_sum(array_column($parts, 0));
        $parts = array_values(array_filter($parts, fn ($x) => $x[0] > 0));
        if (count($parts) < 2) { // uma cor só (ou nada): círculo inteiro
            $p->SetFillColor(...($parts[0][1] ?? self::TRACK));
            $p->Circle($cx, $cy, $r, 0, 360, 'F', [], $parts[0][1] ?? self::TRACK);
        } else {
            $a = 0.0;
            foreach ($parts as [$n, $color]) {
                $b = $a + $n / $sum * 360;
                $p->SetFillColor(...$color);
                $p->PieSector($cx, $cy, $r, $a, $b, 'F', true, 90);
                $a = $b;
            }
        }
        $p->SetFillColor(255, 255, 255);
        $p->Circle($cx, $cy, $r * 0.72, 0, 360, 'F', [], [255, 255, 255]);
    }

    /** @param array<array{0:string,1:array}> $bars [rótulo, [[quantidade, cor], ...] empilhadas de baixo para cima] */
    private function columns(float $x, float $y, float $w, float $h, string $title, string $sub, array $bars, int $total): void
    {
        $this->panel($x, $y, $w, $h, $title, $sub);
        $sum = fn (array $parts) => array_sum(array_column($parts, 0));
        $max = max(1, ...array_map(fn ($b) => $sum($b[1]), $bars));
        $slot = ($w - 8) / count($bars);
        $base = $y + $h - 9;
        $room = $h - 31;
        foreach ($bars as $i => [$label, $parts]) {
            $bx = $x + 4 + $i * $slot + $slot * 0.2;
            $bw = $slot * 0.6;
            $n = $sum($parts);
            $top = $base;
            $filled = array_values(array_filter($parts, fn ($q) => $q[0] > 0));
            foreach ($filled as $k => [$q, $color]) {
                $bh = max(1.4, $q / $max * $room);
                $top -= $bh;
                $this->bar($bx, $top, $bw, $bh, $color, $k === count($filled) - 1 ? '1001' : '0000');
            }
            $this->text($bx - 4, $top - ($n ? 8.4 : 5), $bw + 8, 4, (string) $n, 9.5, 'B', $n ? self::INK : self::MUTED, 'C');
            if ($n) {
                $this->text($bx - 4, $top - 4.4, $bw + 8, 3.4, round($n / $total * 100) . '%', 6.5, '', self::MUTED, 'C');
            }
            $this->text($bx - 4, $base + 1.8, $bw + 8, 4, $label, 7.2, '', self::MUTED, 'C');
        }
        $this->p->SetDrawColor(...self::LINE);
        $this->p->SetLineWidth(0.3);
        $this->p->Line($x + 4, $base, $x + $w - 4, $base);
    }

    /** Barras horizontais por $key: parados (vermelho) + em dia; quem tem parado vem primeiro, depois o maior volume. */
    private function stacked(float $x, float $y, float $w, float $h, string $title, array $all, string $key, int $max_rows = 7): void
    {
        $this->panel($x, $y, $w, $h, $title);
        foreach ([['Parados', self::C_ALERT], ['Em dia', self::C_OK]] as $i => [$label, $color]) {
            $lx = $x + $w - 38 + $i * 19;
            $this->p->SetFillColor(...$color);
            $this->p->Rect($lx, $y + 4, 2.4, 2.4, 'F');
            $this->text($lx + 3.2, $y + 3.2, 15, 4, $label, 7.2, '', self::MUTED);
        }
        $g = [];
        foreach ($all as $t) {
            $g[$t[$key]] ??= [0, 0];
            $g[$t[$key]][$t['stale'] ? 0 : 1]++;
        }
        uasort($g, fn ($a, $b) => $b[0] <=> $a[0] ?: array_sum($b) <=> array_sum($a));
        if (count($g) > $max_rows) {
            $rest = array_slice($g, $max_rows - 1, null, true);
            $g = array_slice($g, 0, $max_rows - 1, true) + ['Demais (' . count($rest) . ')' => [array_sum(array_column($rest, 0)), array_sum(array_column($rest, 1))]];
        }
        $max = max(1, ...array_values(array_map('array_sum', $g)));
        $labelW = 46.0;
        $room = $w - $labelW - 30;
        $ry = $y + 11.5;
        foreach ($g as $name => [$over, $ok]) {
            $lines = $this->lines((string) $name, $labelW, 7.8);
            $this->text($x + 4, $ry + 0.6, $labelW, 4, $lines[0] . (count($lines) > 1 ? '...' : ''), 7.8, '', self::INK);
            $bx = $x + 4 + $labelW + 3;
            $this->bar($bx, $ry + 0.9, $room, 3.8, self::C_GRID, '1100');
            $segments = array_values(array_filter([[$over, self::C_ALERT], [$ok, self::C_OK]], fn ($q) => $q[0] > 0));
            foreach ($segments as $k => [$n, $color]) {
                $bw = $n / $max * $room;
                $this->bar($bx, $ry + 0.9, $bw, 3.8, $color, $k === count($segments) - 1 ? '1100' : '0000');
                $bx += $bw;
            }
            $this->text($x + $w - 18, $ry + 0.6, 6, 4, (string) ($over + $ok), 8.5, 'B', self::INK, 'R');
            $this->text($x + $w - 11.5, $ry + 0.8, 9, 3.8, round(($over + $ok) / count($all) * 100) . '%', 6.8, '', self::MUTED, 'R');
            $ry += 6.4;
        }
    }

    /** Uma barra de 100% com legenda. @param array<array{0:string,1:int,2:array}> $parts */
    private function share(float $x, float $y, float $w, string $title, array $parts): void
    {
        $this->panel($x, $y, $w, 17, $title);
        $parts = array_values(array_filter($parts, fn ($q) => $q[1] > 0));
        $sum = max(1, array_sum(array_column($parts, 1)));
        $bx = $x + 4;
        foreach ($parts as $i => [, $n, $color]) {
            $bw = $n / $sum * ($w - 8);
            // arredonda só as pontas de fora da barra
            $corners = count($parts) === 1 ? '1111' : ($i === 0 ? '0011' : ($i === count($parts) - 1 ? '1100' : '0000'));
            $this->bar($bx, $y + 9.5, $bw, 4.2, $color, $corners);
            if ($bw > 7) {
                $this->text($bx, $y + 9.7, $bw, 3.8, round($n / $sum * 100) . '%', 7, 'B', $color === self::C_SOFT ? self::INK : [255, 255, 255], 'C');
            }
            $bx += $bw;
        }
        $this->p->SetFont('helvetica', '', 7.2);
        $lx = $x + $w - 4;
        foreach (array_reverse($parts) as [$label, $n, $color]) {
            $t = self::clean("$label ($n)");
            $lx -= $this->p->GetStringWidth($t) * 1.08 + 7;
            $this->p->SetFillColor(...$color);
            $this->p->Rect($lx, $y + 4, 2.4, 2.4, 'F');
            $this->text($lx + 3.2, $y + 3.2, $this->p->GetStringWidth($t) * 1.08 + 3, 4, $t, 7.2, '', self::MUTED);
        }
    }

    private function table(): void
    {
        $this->newPage('Quadro dos chamados');
        $rows = [];
        foreach ($this->tickets as $t) {
            $new = in_array($t['id'], $this->meta['new'] ?? [], true) ? ' (novo)' : '';
            $rows[] = [$t['id'] . $new, $t['title'], $t['client'], $t['holder'], $t['status'], Cobranca::dt($t['opened']), Cobranca::dt($t['last_ts']), $t['idle_days'] . ' d'];
        }
        $this->grid([['Chamado', 22], ['Título', 75], ['Cliente', 24], ['Com quem está', 55], ['Status', 24], ['Aberto em', 27], ['Última interação', 29], ['Parado', 17]], $rows, 'Quadro dos chamados');
    }

    /** Tabela com quebra de linha nas células e cabeçalho repetido a cada página. */
    private function grid(array $cols, array $rows, string $title): void
    {
        $head = function () use ($cols) {
            $this->p->SetFillColor(...self::NAVY);
            $this->p->Rect(self::MX, $this->y, self::CW, 7, 'F');
            $x = self::MX;
            foreach ($cols as [$label, $w]) {
                $this->text($x + 1.5, $this->y + 1.5, $w - 3, 4, $label, 8, 'B', [255, 255, 255]);
                $x += $w;
            }
            $this->y += 7;
        };
        $head();
        foreach ($rows as $i => $r) {
            $cells = [];
            foreach ($r as $k => $v) {
                $cells[$k] = array_slice($this->lines($v, $cols[$k][1] - 3, 8), 0, 4);
            }
            $h = max(array_map('count', $cells)) * 3.9 + 3;
            if ($this->y + $h > self::BOTTOM) {
                $this->newPage($title);
                $head();
            }
            if ($i % 2) {
                $this->p->SetFillColor(...self::CARD);
                $this->p->Rect(self::MX, $this->y, self::CW, $h, 'F');
            }
            $x = self::MX;
            foreach ($cells as $k => $lines) {
                foreach ($lines as $n => $line) {
                    $this->text($x + 1.5, $this->y + 1.5 + $n * 3.9, $cols[$k][1] - 3, 3.9, $line, 8, '', self::INK);
                }
                $x += $cols[$k][1];
            }
            $this->y += $h;
        }
    }

    private function details(): void
    {
        $title = 'Detalhe dos chamados';
        $this->newPage($title);
        foreach ($this->tickets as $t) {
            if ($this->y > 130) {
                $this->newPage($title);
            }
            $p = $this->p;
            $p->SetFillColor(...($t['stale'] ? self::RED : self::NAVY));
            $p->Rect(self::MX, $this->y, 1.6, 8, 'F');
            foreach (array_slice($this->lines('Chamado ' . $t['id'] . ' · ' . $t['title'], self::CW - 5, 12), 0, 2) as $n => $line) {
                $this->text(self::MX + 4, $this->y + 1.2 + $n * 5.4, self::CW - 5, 5.4, $line, 12, 'B', self::INK);
                $this->y += $n ? 5.4 : 0;
            }
            $this->y += 10;
            $fields = [
                ['Cliente', $t['client']], ['Com quem está', $t['holder']], ['Desde quando', $t['since']['text']],
                ['Status', $t['status'] . ($t['waiting_since'] ? ' desde ' . Cobranca::dt($t['waiting_since']) : '')], ['Prioridade / tipo', $t['priority'] . ' / ' . $t['type']],
                ['Aberto em', Cobranca::dt($t['opened']) . ' (' . $t['age_days'] . ' dia(s))'],
                ['Última interação', Cobranca::dt($t['last_ts']) . ' · há ' . $t['idle_days'] . ' dia(s)' . ($t['last'] ? ' · ' . $t['last']['author'] : ' · nenhuma desde a abertura')],
                ['Última atualização', Cobranca::dt($t['updated']) . ($t['updated_by'] !== '' ? ' · ' . $t['updated_by'] : '')],
                ['Prazo de solução (SLA)', $t['due'] ? Cobranca::dt($t['due']) . ($t['late'] ? ' · VENCIDO' : '') : 'Sem SLA'],
                ['Solicitante', implode(', ', $t['requesters']) ?: '—'], ['Observadores', implode(', ', $t['observers']) ?: '—'], ['Categoria', $t['category'] ?: '—'],
            ];
            foreach (array_chunk($fields, 3) as $row) {
                $blocks = array_map(fn ($f) => array_slice($this->lines($f[1], self::CW / 3 - 4, 8.5), 0, 3), $row);
                $h = 4.2 + max(array_map('count', $blocks)) * 4 + 1.5;
                $this->room($h, $title);
                foreach ($row as $i => [$label]) {
                    $x = self::MX + $i * self::CW / 3;
                    $this->text($x, $this->y, self::CW / 3 - 4, 3.6, mb_strtoupper($label), 7, '', self::MUTED);
                    foreach ($blocks[$i] as $n => $line) {
                        $this->text($x, $this->y + 4 + $n * 4, self::CW / 3 - 4, 4, $line, 8.5, '', self::INK);
                    }
                }
                $this->y += $h;
            }
            $this->block('DESCRIÇÃO', $t['description'] ?: '—', 14, $title);
            $events = array_slice(array_reverse($t['events']), 0, 3);
            if (!$events) {
                $this->block('INTERAÇÕES', 'Nenhum acompanhamento, tarefa ou solução desde a abertura.', 3, $title);
            }
            foreach ($events as $e) {
                $this->block(mb_strtoupper($e['kind']) . ' · ' . Cobranca::dt($e['ts']) . ' · ' . $e['author'] . ($e['private'] ? ' · privado' : ''), $e['text'] ?: '—', 6, $title);
            }
            $this->room(6, $title);
            $p->SetDrawColor(...self::LINE);
            $p->Line(self::MX, $this->y + 2, self::MX + self::CW, $this->y + 2);
            $this->y += 7;
        }
    }

    private function room(float $h, string $title): void
    {
        if ($this->y + $h > self::BOTTOM) {
            $this->newPage($title);
        }
    }

    private function block(string $label, string $body, int $max, string $title): void
    {
        $lines = $this->lines($body, self::CW - 4, 8.5);
        if (count($lines) > $max) {
            $lines = array_slice($lines, 0, $max);
            $lines[$max - 1] .= ' (...)';
        }
        $this->room(5 + min(3, count($lines)) * 4, $title);
        $this->text(self::MX, $this->y, self::CW, 3.6, $label, 7, 'B', self::MUTED);
        $this->y += 4.2;
        foreach ($lines as $line) {
            $this->room(4, $title);
            $this->text(self::MX, $this->y, self::CW, 4, $line, 8.5, '', self::INK);
            $this->y += 4;
        }
        $this->y += 2;
    }

    /** Quebra o texto em linhas que cabem em $w mm. */
    private function lines(string $text, float $w, float $size): array
    {
        $this->p->SetFont('helvetica', '', $size);
        $w = $w * 0.92 - 1; // folga: perto do limite a célula requebra sozinha e sobrepõe a linha de baixo
        $out = [];
        foreach (explode("\n", self::clean($text)) as $par) {
            $line = '';
            foreach (preg_split('/ +/', trim($par)) as $word) {
                while ($this->p->GetStringWidth($word) > $w && mb_strlen($word) > 8) {
                    $cut = max(8, (int) (mb_strlen($word) * $w / $this->p->GetStringWidth($word)) - 1);
                    if ($line !== '') {
                        $out[] = $line;
                        $line = '';
                    }
                    $out[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $try = $line === '' ? $word : "$line $word";
                if ($line !== '' && $this->p->GetStringWidth($try) > $w) {
                    $out[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $out[] = $line;
        }
        return $out;
    }

    private function text(float $x, float $y, float $w, float $h, string $t, float $size, string $style, array $color, string $align = 'L'): void
    {
        $this->p->SetFont('helvetica', $style, $size);
        $this->p->SetTextColor(...$color);
        $this->p->SetXY($x, $y);
        $this->p->Cell($w, $h, self::clean($t), 0, 0, $align, false, '', 0, false, 'T', 'M');
    }

    /** A fonte padrão só desenha o alfabeto latino: troca ou tira o resto (emojis, setas). */
    private static function clean(string $t): string
    {
        $t = strtr($t, ['≤' => '<=', '≥' => '>=', '→' => '->', '“' => '"', '”' => '"', '‘' => "'", '’' => "'", '–' => '-', '—' => '-', '…' => '...', '•' => '·', "\r" => '', "\t" => ' ']);
        return (string) preg_replace('/[^\x{000A}\x{0020}-\x{00FF}]/u', '', $t);
    }
}
