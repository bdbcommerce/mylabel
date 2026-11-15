<?php

namespace App\Services\Products\Drawings;

use App\Enums\DrawingView;

/**
 * Draws the three roll images of a product as SVG strings (S11b spec §3–6): front view, side view and a shaded "3D"
 * roll, for label rolls, ribbons and receipt-paper rolls. Deterministic: the same DrawingInputs always give the same
 * bytes. The single renderer behind the saved files and the CRM's unsaved preview. Ported from the approved mockup.
 */
class RollDrawer
{
    private const STRIP_SCALE = ['ribbon' => 3.52, 'receipt' => 7.33];

    private const STRIP_MIN = 200;

    private const STRIP_MAX = 870;

    /** @var array<string, array{fill: string, edge: string, ring: string, shadow?: bool, checker?: bool}> */
    private const LINER = [
        'light_yellow' => ['fill' => '#F7E7A6', 'edge' => '#B49A3C', 'ring' => '#C9AE4E'],
        'white' => ['fill' => '#FFFFFF', 'edge' => '#8C887F', 'ring' => '#C9C5BC', 'shadow' => true],
        'blue' => ['fill' => '#8DB8E8', 'edge' => '#2F6AA6', 'ring' => '#3F79B5'],
        'transparent' => ['fill' => 'url(#chk)', 'edge' => '#8C887F', 'ring' => '#A9A59C', 'checker' => true],
    ];

    /** @var array<string, array{fill: string, edge: string, ring: string, shadow?: bool, metal?: list<string>}> */
    private const INK = [
        'black' => ['fill' => '#1E2023', 'edge' => '#000000', 'ring' => '#4A4E55'],
        'white' => ['fill' => '#FFFFFF', 'edge' => '#8C887F', 'ring' => '#C9C5BC', 'shadow' => true],
        'red' => ['fill' => '#C62828', 'edge' => '#7F1717', 'ring' => '#E06464'],
        'blue' => ['fill' => '#1F4E9E', 'edge' => '#112E61', 'ring' => '#5B82C4'],
        'gold' => ['fill' => '#C9A24A', 'edge' => '#7A5A14', 'ring' => '#9C7420', 'metal' => ['#9C7420', '#E9C96B', '#B38A2E']],
        'silver' => ['fill' => '#B7BCC1', 'edge' => '#5F656B', 'ring' => '#8F959B', 'metal' => ['#8F959B', '#E6E9EC', '#A2A8AE']],
    ];

    private const BACKCOAT = '#6E7279';

    /** @var array<string, array{fill: string, edge: string, ring: string}> */
    private const PAPER = [
        'thermal' => ['fill' => '#FFFFFF', 'edge' => '#8C887F', 'ring' => '#D6D2C9'],
        'offset' => ['fill' => '#FAF7EE', 'edge' => '#8C887F', 'ring' => '#D9D2BF'],
    ];

    private const CORE = ['fill' => '#C49A5C', 'edge' => '#7A5A2B', 'inside' => '#6B5434'];

    /**
     * Every view the inputs allow, as SVG documents keyed by view value (front, side, roll).
     *
     * @return array<string, string>
     */
    public function draw(DrawingInputs $inputs): array
    {
        $svgs = [];

        foreach ($inputs->views() as $view) {
            $svgs[$view->value] = $this->view($inputs, $view);
        }

        return $svgs;
    }

    public function view(DrawingInputs $inputs, DrawingView $view): string
    {
        $p = $inputs->params;

        return match ($inputs->type) {
            DrawingInputs::LABEL => $this->labelView($p, $view),
            DrawingInputs::RIBBON => $this->ribbonView($p, $view),
            default => $this->receiptView($p, $view),
        };
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function labelView(array $p, DrawingView $view): string
    {
        $liner = self::LINER[$p['liner_colour']] ?? self::LINER['light_yellow'];
        $geo = $p['label_geometry'];
        $roll = (float) $p['roll_width_mm'];
        $columns = (int) $p['columns'];
        $width = $this->labelWidth($roll, $columns, $geo);

        if ($view === DrawingView::Front) {
            return $this->labelFront($roll, $columns, (float) $p['height_mm'], $liner, $geo);
        }

        $checker = $liner['checker'] ?? false;
        $diameter = (float) $p['diameter_mm'];

        if ($view === DrawingView::Side) {
            return $this->side($diameter, (bool) $p['diameter_exact'], $p['core_mm'], $p['core_wall_mm'], $liner);
        }

        $bandFill = $checker ? '#D9D9D9' : $liner['fill'];
        $bands = [[0, $geo['side'], $bandFill], [$roll - $geo['side'], $roll, $bandFill]];

        for ($c = 1; $c < $columns; $c++) {
            $a = $geo['side'] + $c * $width + ($c - 1) * $geo['gap'];
            $bands[] = [$a, $a + $geo['gap'], $bandFill];
        }

        $pitch = (float) $p['height_mm'] + $geo['row_gap'];

        return $this->roll3d([
            'D' => $diameter, 'core' => $p['core_mm'], 'wall' => $p['core_wall_mm'], 'width' => $roll,
            'bodyFill' => '#FFFFFF', 'faceFill' => $checker ? '#EDEDED' : $liner['fill'], 'ring' => $liner['ring'], 'edge' => '#7D796F',
            'bands' => $bands, 'tail' => min(max(2.5 * $pitch, 0.35 * $diameter), 1.2 * $diameter), 'tailFill' => $checker ? '#EDEDED' : $liner['fill'],
            'labels' => ['N' => $columns, 'w' => $width, 'h' => (float) $p['height_mm']], 'geo' => $geo,
        ]);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function ribbonView(array $p, DrawingView $view): string
    {
        $ink = self::INK[$p['colour']] ?? self::INK['black'];
        $winding = (string) $p['winding'];

        if ($view === DrawingView::Front) {
            return $this->ribbonFront((float) $p['width_mm'], $ink, $winding, (string) $p['core_notch']);
        }

        $diameter = (float) $p['diameter_mm'];

        if ($view === DrawingView::Side) {
            return $this->side($diameter, (bool) $p['diameter_exact'], $p['core_mm'], $p['core_wall_mm'], $ink, [
                'ink' => $ink, 'winding' => $winding, 'notch' => (string) $p['core_notch'],
            ]);
        }

        return $this->roll3d([
            'D' => $diameter, 'core' => $p['core_mm'], 'wall' => $p['core_wall_mm'], 'width' => (float) $p['width_mm'],
            'bodyFill' => $winding === 'in' ? self::BACKCOAT : $ink['fill'], 'faceFill' => $ink['fill'], 'ring' => $ink['ring'], 'edge' => $ink['edge'],
            'tail' => 0.8 * $diameter, 'tailFill' => $ink['fill'], 'notch' => (string) $p['core_notch'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function receiptView(array $p, DrawingView $view): string
    {
        $paper = self::PAPER[$p['paper_type']] ?? self::PAPER['thermal'];

        if ($view === DrawingView::Front) {
            return $this->receiptFront((float) $p['paper_width_mm'], $paper);
        }

        $diameter = (float) $p['diameter_mm'];

        if ($view === DrawingView::Side) {
            return $this->side($diameter, (bool) $p['diameter_exact'], $p['core_mm'], $p['core_wall_mm'], $paper);
        }

        return $this->roll3d([
            'D' => $diameter, 'core' => $p['core_mm'], 'wall' => $p['core_wall_mm'], 'width' => (float) $p['paper_width_mm'],
            'bodyFill' => $paper['fill'], 'faceFill' => $paper['fill'], 'ring' => $paper['ring'], 'edge' => $paper['edge'],
            'tail' => 0.9 * $diameter, 'tailFill' => $paper['fill'],
        ]);
    }

    /**
     * @param  array{gap: float, side: float, row_gap: float}  $geo
     */
    private function labelWidth(float $roll, int $columns, array $geo): float
    {
        return round(($roll - 2 * $geo['side'] - ($columns - 1) * $geo['gap']) / $columns, 1);
    }

    /**
     * @param  array<string, mixed>  $liner
     * @param  array{gap: float, side: float, row_gap: float}  $geo
     */
    private function labelFront(float $roll, int $columns, float $height, array $liner, array $geo): string
    {
        $width = $this->labelWidth($roll, $columns, $geo);
        $rows = $height <= $roll / 2 ? 4 : 3;
        $dimsTop = $columns > 1 ? 238 : 138;
        $dimLeft = 150;
        $maxW = Svg::BOX - $dimLeft;
        $maxH = Svg::BOX - $dimsTop - 24;
        $pitch = $height + $geo['row_gap'];
        $scale = min($maxW / $roll, $maxH / ($rows * $pitch));
        $broken = false;

        if ($roll * $scale < 160) {
            $scale = 160 / $roll;
            $broken = true;
        }

        $stripW = $roll * $scale;
        $drawnH = max($height * $scale, 24);
        $gap = $geo['row_gap'] * $scale;

        if ($broken) {
            $drawnH = ($maxH - $rows * $gap) / $rows;
        }

        $stripH = $rows * ($drawnH + $gap);
        $x0 = (Svg::SIZE - ($dimLeft + $stripW)) / 2 + $dimLeft;
        $y0 = (Svg::SIZE - ($dimsTop + 24 + $stripH)) / 2 + $dimsTop + 12;
        $out = '';
        $path = Svg::stripPath($x0, $y0 - 12, $stripW, $stripH + 24, 12);

        if ($liner['shadow'] ?? false) {
            $out .= '<path d="'.$path.'" fill="'.Svg::SHADOW.'" transform="translate(8 8)"/>';
        }

        $out .= '<path d="'.$path.'" fill="'.$liner['fill'].'" stroke="'.$liner['edge'].'" stroke-width="2.5" stroke-linejoin="round"/>';

        if ($liner['checker'] ?? false) {
            $out .= '<path d="'.$path.'" fill="#FFFFFF" fill-opacity="0.18"/>';
        }

        $drawnW = $width * $scale;
        $radius = min(2 * $scale, $drawnW / 6, $drawnH / 6, 16);

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $columns; $c++) {
                $out .= '<rect x="'.Svg::n($x0 + ($geo['side'] + $c * ($width + $geo['gap'])) * $scale).'" y="'.Svg::n($y0 + $gap / 2 + $r * ($drawnH + $gap))
                    .'" width="'.Svg::n($drawnW).'" height="'.Svg::n($drawnH).'" rx="'.Svg::n($radius).'" fill="#FFFFFF" stroke="#8C887F" stroke-width="2.5"/>';
            }
        }

        if ($broken) {
            for ($r = 0; $r < $rows; $r++) {
                $bandY = $y0 + $gap / 2 + $r * ($drawnH + $gap) + $drawnH / 2 - 9;
                $top = Svg::zig($x0 - 6, $x0 + $stripW + 6, $bandY, 6, true);
                $bottom = array_reverse(Svg::zig($x0 - 6, $x0 + $stripW + 6, $bandY + 18, 6, false));
                $out .= '<path d="M'.implode('L', $top).'L'.implode('L', $bottom).'Z" fill="#FFFFFF" stroke="'.Svg::DIM.'" stroke-width="2"/>';
            }
        }

        $labelX = $x0 + $geo['side'] * $scale;
        $labelY = $y0 + $gap / 2;

        if ($columns > 1) {
            $out .= Svg::dimH($x0, $x0 + $stripW, $y0 - 14, $y0 - 170, Svg::caption($roll), 'up');
        }

        $out .= Svg::dimH($labelX, $labelX + $drawnW, $y0 - 14, $y0 - 70, Svg::caption($width), 'up');
        $out .= Svg::dimV($labelY, $labelY + $drawnH, $x0, $x0 - 70, Svg::caption($height));

        return Svg::document($out);
    }

    private function stripWidth(float $widthMm, string $type): float
    {
        return min(self::STRIP_MAX, max(self::STRIP_MIN, $widthMm * self::STRIP_SCALE[$type]));
    }

    /**
     * @param  list<string>  $stops
     */
    private function metalGradient(string $id, array $stops, float $x1, float $y1, float $x2, float $y2): string
    {
        return '<linearGradient id="'.$id.'" gradientUnits="userSpaceOnUse" x1="'.Svg::n($x1).'" y1="'.Svg::n($y1).'" x2="'.Svg::n($x2).'" y2="'.Svg::n($y2).'">'
            .'<stop offset="0" stop-color="'.$stops[0].'"/><stop offset="0.45" stop-color="'.$stops[1].'"/><stop offset="1" stop-color="'.$stops[2].'"/></linearGradient>';
    }

    /**
     * @param  array<string, mixed>  $ink
     */
    private function ribbonFront(float $widthMm, array $ink, string $winding, string $notch): string
    {
        $stripW = $this->stripWidth($widthMm, 'ribbon');
        $x0 = (Svg::SIZE - $stripW) / 2;
        $top = Svg::MARGIN + 138;
        $rollH = 170;
        $coreH = 64;
        $ext = 26;
        $metal = $ink['metal'] ?? null;
        $fill = $metal !== null ? 'url(#rg)' : $ink['fill'];
        $gradient = $metal !== null ? $this->metalGradient('rg', $metal, $x0, 0, $x0 + $stripW, 0) : '';
        $bodyFill = $winding === 'in' ? self::BACKCOAT : $fill;
        $cy = $top + $rollH / 2;
        $cx0 = $x0 - $ext;
        $cx1 = $x0 + $stripW + $ext;
        $out = '<rect x="'.Svg::n($cx0).'" y="'.Svg::n($cy - $coreH / 2).'" width="'.Svg::n($cx1 - $cx0).'" height="'.$coreH.'" rx="6" fill="'.self::CORE['fill'].'" stroke="'.self::CORE['edge'].'" stroke-width="2.5"/>';
        $slot = fn (float $xEnd, int $direction): string => '<rect x="'.Svg::n($direction < 0 ? $xEnd : $xEnd - 22).'" y="'.Svg::n($cy - 10).'" width="22" height="20" fill="#FFFFFF" stroke="'.self::CORE['edge'].'" stroke-width="2.5"/>';

        if ($notch === 'one' || $notch === 'both') {
            $out .= $slot($cx0, -1);
        }

        if ($notch === 'both') {
            $out .= $slot($cx1, 1);
        }

        $stripTop = $top + $rollH - 10;
        $stripH = Svg::SIZE - Svg::MARGIN - 12 - $stripTop;
        $stripPath = 'M'.Svg::n($x0).' '.Svg::n($stripTop).'L'.Svg::n($x0 + $stripW).' '.Svg::n($stripTop).'L'
            .implode('L', array_reverse(Svg::zig($x0, $x0 + $stripW, $stripTop + $stripH, 12, false))).'Z';
        $shadow = $ink['shadow'] ?? false;

        if ($shadow) {
            $out .= '<path d="'.$stripPath.'" fill="'.Svg::SHADOW.'" transform="translate(8 8)"/>';
        }

        $out .= '<path d="'.$stripPath.'" fill="'.$fill.'" stroke="'.$ink['edge'].'" stroke-width="2.5" stroke-linejoin="round"/>';

        if ($shadow && $winding !== 'in') {
            $out .= '<rect x="'.Svg::n($x0 + 8).'" y="'.Svg::n($top + 8).'" width="'.Svg::n($stripW).'" height="'.$rollH.'" rx="10" fill="'.Svg::SHADOW.'"/>';
        }

        $out .= '<rect x="'.Svg::n($x0).'" y="'.Svg::n($top).'" width="'.Svg::n($stripW).'" height="'.$rollH.'" rx="10" fill="'.$bodyFill.'" stroke="'.($winding === 'in' ? '#4A4E55' : $ink['edge']).'" stroke-width="2.5"/>';
        $out .= '<rect x="'.Svg::n($x0).'" y="'.Svg::n($top).'" width="'.Svg::n($stripW).'" height="'.$rollH.'" rx="10" fill="url(#rshade)"/>';
        $out .= Svg::dimH($x0, $x0 + $stripW, $top - 14, $top - 70, Svg::caption($widthMm), 'up');
        $shade = '<linearGradient id="rshade" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FFFFFF" stop-opacity="0.35"/><stop offset="0.4" stop-color="#FFFFFF" stop-opacity="0"/><stop offset="1" stop-color="#000000" stop-opacity="0.25"/></linearGradient>';

        return Svg::document($out, $gradient.$shade);
    }

    /**
     * @param  array<string, string>  $paper
     */
    private function receiptFront(float $widthMm, array $paper): string
    {
        $stripW = $this->stripWidth($widthMm, 'receipt');
        $stripH = 800;
        $x0 = (Svg::SIZE - $stripW) / 2;
        $y0 = Svg::MARGIN + 138 + (Svg::BOX - 138 - $stripH) / 2 + 6;
        $path = Svg::stripPath($x0, $y0, $stripW, $stripH, 12);
        $out = '<path d="'.$path.'" fill="'.Svg::SHADOW.'" transform="translate(8 8)"/>';
        $out .= '<path d="'.$path.'" fill="'.$paper['fill'].'" stroke="'.$paper['edge'].'" stroke-width="2.5" stroke-linejoin="round"/>';
        $out .= Svg::dimH($x0, $x0 + $stripW, $y0 - 14, $y0 - 70, Svg::caption($widthMm), 'up');

        return Svg::document($out);
    }

    /**
     * The side view: material disc with winding rings, core ring + hole (none when coreless), inner and outer
     * diameter captions; ribbons add the core notch and the ink-side tail (OUT / IN).
     *
     * @param  array<string, mixed>  $material  fill, edge, ring (+ checker)
     * @param  array{ink: array<string, mixed>, winding: string, notch: string}|null  $ribbon
     */
    private function side(float $diameter, bool $exact, ?float $core, ?float $wall, array $material, ?array $ribbon = null): string
    {
        $cx = 600;
        $cy = 560;
        $radius = 380;
        $scale = 2 * $radius / $diameter;
        $checker = $material['checker'] ?? false;
        $fill = $checker ? 'url(#chk)' : $material['fill'];
        $out = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$radius.'" fill="'.$fill.'" stroke="'.$material['edge'].'" stroke-width="3"/>';

        if ($checker) {
            $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$radius.'" fill="#FFFFFF" fill-opacity="0.18"/>';
        }

        $hole = 0.0;
        $coreOuter = 0.0;
        $label = '';

        if ($core !== null) {
            $label = 'Ø '.Svg::caption($core);
            $ring = $wall !== null ? min(60, max(14, $wall * $scale)) : 14;
            $hole = max($core / 2 * $scale, (Svg::textWidth($label) + 48) / 2);
            $hole = min($hole, $radius - 30 - $ring);
            $coreOuter = $hole + $ring;
        }

        for ($k = $coreOuter + 16; $k < $radius - 8; $k += 16) {
            $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.Svg::n($k).'" fill="none" stroke="'.$material['ring'].'" stroke-opacity="0.55" stroke-width="1.5"/>';
        }

        if ($core !== null) {
            $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.Svg::n($coreOuter).'" fill="'.self::CORE['fill'].'" stroke="'.self::CORE['edge'].'" stroke-width="2.5"/>';
            $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.Svg::n($hole).'" fill="#FFFFFF" stroke="'.self::CORE['edge'].'" stroke-width="2.5"/>';

            if ($ribbon !== null && $ribbon['notch'] !== 'none') {
                $out .= '<rect x="'.($cx - 13).'" y="'.Svg::n($cy - $coreOuter - 1).'" width="26" height="'.Svg::n($coreOuter - $hole + 2).'" fill="#FFFFFF" stroke="'.self::CORE['edge'].'" stroke-width="2.5"/>';
                $out .= '<rect x="'.Svg::n($cx - 11.5).'" y="'.Svg::n($cy - $hole - 3).'" width="23" height="6" fill="#FFFFFF"/>';
            }

            $out .= Svg::line($cx - $hole + 4, $cy, $cx + $hole - 4, $cy).Svg::arrow($cx - $hole + 2, $cy, 'l').Svg::arrow($cx + $hole - 2, $cy, 'r');
            $out .= Svg::text($label, $cx, $cy - Svg::TEXT_GAP);
        }

        if ($ribbon !== null) {
            $tailY = $cy - $radius;
            $tailEnd = 1110;
            $inkFill = $ribbon['ink']['fill'];
            $out_ = $ribbon['winding'] === 'out';
            $topFill = $out_ ? $inkFill : self::BACKCOAT;
            $bottomFill = $out_ ? self::BACKCOAT : $inkFill;
            $out .= '<rect x="'.$cx.'" y="'.Svg::n($tailY - 18).'" width="'.($tailEnd - $cx).'" height="9" fill="'.$topFill.'"/>';
            $out .= '<rect x="'.$cx.'" y="'.Svg::n($tailY - 9).'" width="'.($tailEnd - $cx).'" height="9" fill="'.$bottomFill.'"/>';
            $out .= '<rect x="'.$cx.'" y="'.Svg::n($tailY - 18).'" width="'.($tailEnd - $cx).'" height="18" fill="none" stroke="#4A4E55" stroke-width="2"/>';
            $out .= $out_ ? Svg::text('OUT', 900, $tailY - 18 - Svg::TEXT_GAP) : Svg::text('IN', 900, $tailY + Svg::TEXT_GAP + Svg::CAP);
        }

        $out .= Svg::dimH($cx - $radius, $cx + $radius, $cy, $cy + $radius + 50, ($exact ? '' : '≈ ').'Ø '.Svg::caption($diameter), 'down');

        return Svg::document($out);
    }

    /**
     * The shaded three-quarter "3D" roll on its edge with a short tail on the floor (no captions).
     *
     * @param  array<string, mixed>  $o
     */
    private function roll3d(array $o): string
    {
        $diameter = (float) $o['D'];
        $R = $diameter / 2;
        $core = $o['core'];
        $Rc = $core !== null ? $core / 2 + ($o['wall'] ?: $diameter * 0.02) : 0.0;
        $Rh = $core !== null ? $core / 2 : 0.0;
        $width = (float) $o['width'];
        $Lw = min(max($width, 0.12 * $diameter), 2.6 * $diameter) * 0.9;
        $k = 0.42;
        $phi = -20 * M_PI / 180;
        $u = [cos($phi), sin($phi)];
        $n = [-$u[1], $u[0]];
        $F = [0.0, 0.0];
        $B = [$u[0] * $Lw, $u[1] * $Lw];
        $P = fn (array $c, float $a, float $b): array => [$c[0] + $a * $u[0] + $b * $n[0], $c[1] + $a * $u[1] + $b * $n[1]];
        $v = [-0.5, 0.42];
        $T = (float) $o['tail'];
        $tail = [$P($F, 0, $R), $P($B, 0, $R)];
        $tail[] = [$tail[1][0] + $v[0] * $T, $tail[1][1] + $v[1] * $T];
        $tail[] = [$tail[0][0] + $v[0] * $T, $tail[0][1] + $v[1] * $T];
        // Fit (S11b fix): every drawn point counts: both end-face ellipses (48 points each, as drawn), the tail, and
        // the floor shadow's horizontal ellipse, so nothing at an extreme size runs past the 1200 px canvas.
        $points = $tail;

        foreach ([$F, $B] as $centre) {
            for ($i = 0; $i < 48; $i++) {
                $t = $i / 48 * 2 * M_PI;
                $points[] = $P($centre, cos($t) * $k * $R, sin($t) * $R);
            }
        }

        $floor = $P([($F[0] + $B[0]) / 2, ($F[1] + $B[1]) / 2], 0, $R);
        $points[] = [$floor[0] - ($Lw / 2 + 0.7 * $R), $floor[1] - 0.2 * $R];
        $points[] = [$floor[0] + ($Lw / 2 + 0.7 * $R), $floor[1] + 0.2 * $R];
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        [$minX, $maxX, $minY, $maxY] = [min($xs), max($xs), min($ys), max($ys)];
        $sc = min(Svg::BOX * 0.92 / ($maxX - $minX), Svg::BOX * 0.92 / ($maxY - $minY));
        $tx = Svg::SIZE / 2 - $sc * ($minX + $maxX) / 2;
        $ty = Svg::SIZE / 2 - $sc * ($minY + $maxY) / 2;
        $X = fn (array $p): array => [Svg::n($tx + $sc * $p[0]), Svg::n($ty + $sc * $p[1])];
        $poly = fn (array $list): string => 'M'.implode('L', array_map(fn (array $p): string => implode(' ', $X($p)), $list)).'Z';
        $ellipse = function (array $c, float $rr) use ($P, $poly, $k): string {
            $list = [];

            for ($i = 0; $i < 48; $i++) {
                $t = $i / 48 * 2 * M_PI;
                $list[] = $P($c, cos($t) * $k * $rr, sin($t) * $rr);
            }

            return $poly($list);
        };
        $halfBack = function (array $c, float $rr) use ($P, $k): array {
            $list = [];

            for ($i = 0; $i <= 24; $i++) {
                $t = -M_PI / 2 + $i / 24 * M_PI;
                $list[] = $P($c, cos($t) * $k * $rr, sin($t) * $rr);
            }

            return $list;
        };

        [$g0x, $g0y] = $X($P($F, 0, -$R));
        [$g1x, $g1y] = $X($P($F, 0, $R));
        $defs = '<linearGradient id="shade3" gradientUnits="userSpaceOnUse" x1="'.$g0x.'" y1="'.$g0y.'" x2="'.$g1x.'" y2="'.$g1y.'">'
            .'<stop offset="0" stop-color="#FFFFFF" stop-opacity="0.55"/><stop offset="0.35" stop-color="#FFFFFF" stop-opacity="0"/><stop offset="1" stop-color="#000000" stop-opacity="0.3"/></linearGradient>'
            .'<radialGradient id="flr"><stop offset="0" stop-color="#000000" stop-opacity="0.16"/><stop offset="1" stop-color="#000000" stop-opacity="0"/></radialGradient>'
            .'<linearGradient id="hole3" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3E3428"/><stop offset="1" stop-color="'.self::CORE['inside'].'"/></linearGradient>';

        [$midX, $midY] = $X($P([($F[0] + $B[0]) / 2, ($F[1] + $B[1]) / 2], 0, $R));
        $out = '<ellipse cx="'.$midX.'" cy="'.$midY.'" rx="'.Svg::n($sc * ($Lw / 2 + $R * 0.7)).'" ry="'.Svg::n($sc * $R * 0.2).'" fill="url(#flr)"/>';
        $body = [$P($F, 0, -$R), $P($B, 0, -$R), ...$halfBack($B, $R), $P($F, 0, $R)];
        $out .= '<path d="'.$poly($body).'" fill="'.$o['bodyFill'].'" stroke="'.$o['edge'].'" stroke-width="2.5" stroke-linejoin="round"/>';

        foreach ($o['bands'] ?? [] as [$from, $to, $bandFill]) {
            $a1 = $from / $width * $Lw;
            $a2 = $to / $width * $Lw;
            $list = [];

            for ($i = 0; $i <= 24; $i++) {
                $list[] = $P($F, $a1, sin(-M_PI / 2 + $i / 24 * M_PI) * $R);
            }

            for ($i = 24; $i >= 0; $i--) {
                $list[] = $P($F, $a2, sin(-M_PI / 2 + $i / 24 * M_PI) * $R);
            }

            $out .= '<path d="'.$poly($list).'" fill="'.$bandFill.'"/>';
        }

        $out .= '<path d="'.$poly($body).'" fill="url(#shade3)"/>';

        if ($T > 0) {
            $out .= '<path d="'.$poly($tail).'" fill="'.$o['tailFill'].'" stroke="'.$o['edge'].'" stroke-width="2.5" stroke-linejoin="round"/>';

            if (isset($o['labels'])) {
                $A = $tail[0];
                $AX = [($tail[1][0] - $A[0]) / $width, ($tail[1][1] - $A[1]) / $width];
                $map = fn (float $x, float $y): array => [$A[0] + $AX[0] * $x + $v[0] * $y, $A[1] + $AX[1] * $x + $v[1] * $y];
                $labels = $o['labels'];
                $geo = $o['geo'];
                $y = $geo['row_gap'] / 2;

                while ($y < $T - 0.5) {
                    $y2 = min($y + $labels['h'], $T);

                    for ($c = 0; $c < $labels['N']; $c++) {
                        $lx = $geo['side'] + $c * ($labels['w'] + $geo['gap']);
                        $out .= '<path d="'.$poly([$map($lx, $y), $map($lx + $labels['w'], $y), $map($lx + $labels['w'], $y2), $map($lx, $y2)]).'" fill="#FFFFFF" stroke="#8C887F" stroke-width="2"/>';
                    }

                    $y += $labels['h'] + $geo['row_gap'];
                }
            }
        }

        $out .= '<path d="'.$ellipse($F, $R).'" fill="'.$o['faceFill'].'" stroke="'.$o['edge'].'" stroke-width="2.5"/>';

        for ($rr = $Rc + ($R - $Rc) / 9; $rr < $R - ($R - $Rc) / 20; $rr += ($R - $Rc) / 9) {
            $out .= '<path d="'.$ellipse($F, $rr).'" fill="none" stroke="'.$o['ring'].'" stroke-opacity="0.55" stroke-width="1.5"/>';
        }

        if ($core !== null) {
            $out .= '<path d="'.$ellipse($F, $Rc).'" fill="'.self::CORE['fill'].'" stroke="'.self::CORE['edge'].'" stroke-width="2.5"/>';
            $out .= '<path d="'.$ellipse($F, $Rh).'" fill="url(#hole3)" stroke="'.self::CORE['edge'].'" stroke-width="2"/>';

            if (($o['notch'] ?? 'none') !== 'none') {
                $nw = 0.35 * $Rc;
                $out .= '<path d="'.$poly([$P($F, -$nw / 2, -$Rc), $P($F, $nw / 2, -$Rc), $P($F, $nw / 2, -$Rh), $P($F, -$nw / 2, -$Rh)]).'" fill="#3E3428" stroke="'.self::CORE['edge'].'" stroke-width="1.5"/>';
            }
        }

        $out .= '<path d="'.$ellipse($F, $R).'" fill="url(#shade3)" fill-opacity="0.5"/>';

        return Svg::document($out, $defs);
    }
}
