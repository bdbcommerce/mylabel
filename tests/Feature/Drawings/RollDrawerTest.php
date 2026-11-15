<?php

namespace Tests\Feature\Drawings;

use App\Enums\DrawingView;
use App\Models\Setting;
use App\Services\Products\Drawings\DrawingInputs;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\Drawings\RollDrawer;
use App\Services\Products\Drawings\RollSize;
use App\Services\Products\Drawings\Svg;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S11b drawing rules: golden SVG fixtures (byte-compared; regenerate with UPDATE_DRAWING_FIXTURES=1 after a deliberate
 * rule change and a DrawingInputs::VERSION bump), the roll-size formula, front-only cases and the inputs hash.
 * The front and side fixtures are byte-identical to the approved mockup's MLDraw script; the "3D" ones differ since
 * drawing version 2 fits every drawn point inside the canvas (the mockup's fit let extreme rolls run past the edge).
 */
class RollDrawerTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../../Fixtures/drawings';

    private function settings(): DrawingSettings
    {
        return app(DrawingSettings::class);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $label = fn (float $roll, int $columns, float $height, string $liner, float $core, ?float $diameter): array => [
            'roll_width_mm' => $roll, 'columns' => $columns, 'height_mm' => $height, 'material' => 'thermal',
            'core_mm' => $core, 'labels_per_roll' => 1000, 'roll_diameter_mm' => $diameter, 'liner_colour' => $liner,
        ];
        $ribbon = fn (float $width, string $colour, string $winding, string $notch, float $core): array => [
            'type' => 'wax', 'width_mm' => $width, 'length_m' => 300, 'core_mm' => $core, 'winding' => $winding,
            'colour' => $colour, 'core_notch' => $notch, 'roll_diameter_mm' => 68,
        ];

        return [
            'label 58x40 yellow' => ['label', $label(61, 1, 40, 'light_yellow', 40, 90)],
            'label 30x20 three across transparent' => ['label', $label(97, 3, 20, 'transparent', 40, 110)],
            'label 100x150 white' => ['label', $label(103, 1, 150, 'white', 76, 200)],
            'label 58x30 blue' => ['label', $label(61, 1, 30, 'blue', 25, 95)],
            'label 43x25 two across' => ['label', $label(91.5, 2, 25, 'light_yellow', 40, 120)],
            'label 25.4 decimal' => ['label', $label(28.4, 1, 25.4, 'white', 25.4, 80.5)],
            'label extreme thin 250x5' => ['label', $label(250, 1, 5, 'light_yellow', 76, 300)],
            'label extreme tall 10x500' => ['label', $label(13, 1, 500, 'blue', 25, 60)],
            'ribbon black out' => ['ribbon', $ribbon(110, 'black', 'out', 'none', 25.4)],
            'ribbon white in one notch' => ['ribbon', $ribbon(57, 'white', 'in', 'one', 12.7)],
            'ribbon gold out both notches' => ['ribbon', $ribbon(110, 'gold', 'out', 'both', 25.4)],
            'ribbon silver wide' => ['ribbon', $ribbon(220, 'silver', 'out', 'none', 25.4)],
            'ribbon red narrow' => ['ribbon', $ribbon(20, 'red', 'in', 'none', 12.7)],
            'ribbon blue' => ['ribbon', $ribbon(80, 'blue', 'out', 'both', 12.7)],
            'receipt 57 cored thermal' => ['receipt', ['paper_width_mm' => 57, 'core_mm' => 12, 'length_m' => null, 'outer_diameter_mm' => 45, 'paper_type' => 'thermal']],
            'receipt 80 coreless offset' => ['receipt', ['paper_width_mm' => 80, 'core_mm' => null, 'length_m' => null, 'outer_diameter_mm' => 80, 'paper_type' => 'offset']],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('cases')]
    public function test_drawings_match_the_golden_fixtures(string $type, array $values): void
    {
        $inputs = match ($type) {
            'label' => DrawingInputs::label($values, $this->settings()),
            'ribbon' => DrawingInputs::ribbon($values, $this->settings()),
            default => DrawingInputs::receipt($values, $this->settings()),
        };
        $svgs = app(RollDrawer::class)->draw($inputs);
        $this->assertSame(['front', 'side', 'roll'], array_keys($svgs));

        $name = str_replace([' ', '.'], ['-', '_'], $this->dataName());

        foreach ($svgs as $view => $svg) {
            $file = self::FIXTURES."/{$name}-{$view}.svg";

            if (getenv('UPDATE_DRAWING_FIXTURES')) {
                @mkdir(self::FIXTURES, 0777, true);
                file_put_contents($file, $svg);
            }

            $this->assertFileExists($file);
            $this->assertSame(file_get_contents($file), $svg, "{$name} {$view} differs from its fixture.");
            $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 1200" width="1200" height="1200">', $svg);
            $this->assertStringNotContainsString('<text', $svg);
            $this->assertStringNotContainsString('<filter', $svg);
            $this->assertStringNotContainsString('href', $svg);
        }
    }

    public function test_the_same_inputs_give_byte_identical_files(): void
    {
        $values = self::cases()['label 30x20 three across transparent'][1];

        $this->assertSame(
            app(RollDrawer::class)->draw(DrawingInputs::label($values, $this->settings())),
            app(RollDrawer::class)->draw(DrawingInputs::label($values, $this->settings())),
        );
    }

    public function test_captions_use_a_decimal_comma_and_no_unit(): void
    {
        $this->assertSame('25,4', Svg::caption(25.4));
        $this->assertSame('58', Svg::caption(58.0));
        $this->assertSame('76', Svg::caption(76));
        $this->assertSame('0', Svg::n(-0.001));
        $this->assertSame('12.35', Svg::n(12.345));
    }

    public function test_the_roll_size_formula_rounds_half_up(): void
    {
        // D = √(do² + 4·L·t/π): core 40 + 2 × 3 wall = 46; 1000 labels of 40 + 3 mm on one column; 80 µm.
        $this->assertSame((int) round(sqrt(46 ** 2 + 4 * 43000 * 0.08 / M_PI)), RollSize::diameter(46, 43000, 0.08));
        $this->assertSame(81, RollSize::diameter(46, 43000, 0.08));
        // L = π·(D² − do²)/(4·t), whole metres; coreless do = 0.
        $this->assertSame((int) round(M_PI * (80 ** 2) / (4 * 0.06) / 1000), RollSize::lengthMetres(80, 0, 0.06));
        $this->assertSame(43000.0, RollSize::labelLength(1000, 1, 40, 3));
        $this->assertSame(86000.0, RollSize::labelLength(3000, 3, 40, 3) * 2, 'three across: ⌈3000 / 3⌉ rows');
        $this->assertSame(0.0, RollSize::coreOuter(null, null));
        $this->assertNull(RollSize::coreOuter(12, null));
    }

    public function test_a_label_diameter_is_calculated_from_the_settings_or_entered(): void
    {
        $values = ['roll_width_mm' => 61, 'columns' => 1, 'height_mm' => 40, 'material' => 'thermal', 'core_mm' => 40, 'labels_per_roll' => 1000, 'roll_diameter_mm' => null];

        $inputs = DrawingInputs::label($values, $this->settings());
        $this->assertNull($inputs->diameter());
        $this->assertSame([DrawingView::Front], $inputs->views(), 'No diameter: front view only (Q5).');
        $this->assertSame(['thickness', 'core_wall'], $inputs->missingForDiameter);

        Setting::create(['key' => DrawingSettings::thicknessKey('label', 'thermal'), 'value' => 80]);
        Setting::create(['key' => DrawingSettings::wallKey('label'), 'value' => 3]);
        $inputs = DrawingInputs::label($values, $this->settings());
        $this->assertSame(81.0, $inputs->diameter());
        $this->assertFalse($inputs->isDiameterExact());
        $this->assertCount(3, $inputs->views());

        $entered = DrawingInputs::label([...$values, 'roll_diameter_mm' => 110], $this->settings());
        $this->assertSame(110.0, $entered->diameter(), 'An entered diameter wins.');
        $this->assertTrue($entered->isDiameterExact());

        $noCount = DrawingInputs::label([...$values, 'labels_per_roll' => null], $this->settings());
        $this->assertSame(['labels_per_roll'], $noCount->missingForDiameter);
    }

    public function test_the_side_view_marks_a_calculated_diameter_with_approx(): void
    {
        Setting::create(['key' => DrawingSettings::thicknessKey('ribbon', 'wax'), 'value' => 8.4]);
        Setting::create(['key' => DrawingSettings::wallKey('ribbon'), 'value' => 1.5]);
        $values = ['type' => 'wax', 'width_mm' => 110, 'length_m' => 300, 'core_mm' => 25.4, 'winding' => 'out'];

        $calculated = DrawingInputs::ribbon($values, $this->settings());
        $this->assertSame((float) RollSize::diameter(28.4, 300000, 0.0084), $calculated->diameter());
        $approx = Svg::text('≈ Ø '.Svg::caption($calculated->diameter()), 600, 1058);
        $this->assertStringContainsString($approx, app(RollDrawer::class)->view($calculated, DrawingView::Side));

        $entered = DrawingInputs::ribbon([...$values, 'roll_diameter_mm' => 70], $this->settings());
        $this->assertStringContainsString(Svg::text('Ø 70', 600, 1058), app(RollDrawer::class)->view($entered, DrawingView::Side));
        $this->assertStringContainsString(Svg::text('OUT', 900, 146), app(RollDrawer::class)->view($entered, DrawingView::Side));
    }

    public function test_receipt_rolls_keep_both_values_and_calculate_the_missing_one(): void
    {
        $both = DrawingInputs::receipt(['paper_width_mm' => 80, 'core_mm' => 12, 'length_m' => 80, 'outer_diameter_mm' => 81], $this->settings());
        $this->assertSame(81.0, $both->diameter());
        $this->assertTrue($both->isDiameterExact());
        $this->assertSame(80.0, $both->extra['length_m']);

        $lengthOnly = DrawingInputs::receipt(['paper_width_mm' => 80, 'core_mm' => 12, 'length_m' => 80], $this->settings());
        $this->assertSame([DrawingView::Front], $lengthOnly->views(), 'Only a length and no paper thickness: front only.');

        Setting::create(['key' => DrawingSettings::thicknessKey('paper', 'thermal'), 'value' => 60]);
        $coreless = DrawingInputs::receipt(['paper_width_mm' => 57, 'core_mm' => null, 'length_m' => 30], $this->settings());
        $this->assertSame((float) RollSize::diameter(0, 30000, 0.06), $coreless->diameter(), 'Coreless: do = 0, no wall needed.');
        $this->assertStringNotContainsString('#C49A5C', app(RollDrawer::class)->view($coreless, DrawingView::Side), 'No core drawn.');

        $cored = DrawingInputs::receipt(['paper_width_mm' => 57, 'core_mm' => 12, 'length_m' => 30], $this->settings());
        $this->assertSame(['core_wall'], $cored->missingForDiameter);

        Setting::create(['key' => DrawingSettings::wallKey('receipt'), 'value' => 2]);
        $diameterOnly = DrawingInputs::receipt(['paper_width_mm' => 80, 'core_mm' => 12, 'outer_diameter_mm' => 80], $this->settings());
        $this->assertSame(RollSize::lengthMetres(80, 16, 0.06), $diameterOnly->extra['calculated_length_m']);

        $this->assertSame(['paper_width_mm', 'length_m'], DrawingInputs::receipt(['core_mm' => 12], $this->settings())->missing);
    }

    public function test_the_hash_changes_with_every_drawing_input_and_only_those(): void
    {
        $base = ['roll_width_mm' => 61, 'columns' => 1, 'height_mm' => 40, 'material' => 'thermal', 'core_mm' => 40, 'labels_per_roll' => 1000, 'roll_diameter_mm' => 90, 'liner_colour' => 'light_yellow'];
        $hash = DrawingInputs::label($base, $this->settings())->hash();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $hash);

        foreach (['roll_width_mm' => 97, 'columns' => 2, 'height_mm' => 30, 'core_mm' => 76, 'roll_diameter_mm' => 95, 'liner_colour' => 'blue'] as $field => $value) {
            $this->assertNotSame($hash, DrawingInputs::label([...$base, $field => $value], $this->settings())->hash(), "{$field} changes the hash");
        }

        $this->assertSame($hash, DrawingInputs::label([...$base, 'material' => 'polypropylene', 'labels_per_roll' => 500], $this->settings())->hash(), 'Material and count only matter through a calculated diameter.');

        Setting::create(['key' => DrawingSettings::wallKey('label'), 'value' => 3]);
        $this->assertNotSame($hash, DrawingInputs::label($base, $this->settings())->hash(), 'The core wall draws the ring.');

        $ribbon = ['type' => 'wax', 'width_mm' => 110, 'length_m' => 300, 'core_mm' => 25.4, 'winding' => 'out', 'colour' => 'black', 'core_notch' => 'none', 'roll_diameter_mm' => 70];
        $ribbonHash = DrawingInputs::ribbon($ribbon, $this->settings())->hash();

        foreach (['width_mm' => 57, 'core_mm' => 12.7, 'winding' => 'in', 'colour' => 'gold', 'core_notch' => 'one', 'roll_diameter_mm' => 72] as $field => $value) {
            $this->assertNotSame($ribbonHash, DrawingInputs::ribbon([...$ribbon, $field => $value], $this->settings())->hash(), "ribbon {$field} changes the hash");
        }

        $receipt = ['paper_width_mm' => 80, 'core_mm' => 12, 'length_m' => 80, 'outer_diameter_mm' => 80, 'paper_type' => 'thermal'];
        $receiptHash = DrawingInputs::receipt($receipt, $this->settings())->hash();

        foreach (['paper_width_mm' => 57, 'core_mm' => null, 'outer_diameter_mm' => 81, 'paper_type' => 'offset'] as $field => $value) {
            $this->assertNotSame($receiptHash, DrawingInputs::receipt([...$receipt, $field => $value], $this->settings())->hash(), "receipt {$field} changes the hash");
        }
    }

    public function test_a_settings_change_that_keeps_the_rounded_diameter_keeps_the_hash(): void
    {
        $values = ['roll_width_mm' => 61, 'columns' => 1, 'height_mm' => 40, 'material' => 'thermal', 'core_mm' => 40, 'labels_per_roll' => 1000];
        Setting::create(['key' => DrawingSettings::wallKey('label'), 'value' => 3]);
        $thickness = Setting::create(['key' => DrawingSettings::thicknessKey('label', 'thermal'), 'value' => 80]);
        $hash = DrawingInputs::label($values, $this->settings())->hash();

        $thickness->update(['value' => 80.1]);
        $this->assertSame(81.0, DrawingInputs::label($values, $this->settings())->diameter());
        $this->assertSame($hash, DrawingInputs::label($values, $this->settings())->hash());

        $thickness->update(['value' => 120]);
        $this->assertNotSame($hash, DrawingInputs::label($values, $this->settings())->hash());
    }

    /**
     * Extremes of the spec's size ranges (labels 10–250 × 5–500 mm, ribbons 20–250 mm, receipt rolls 30–120 mm and
     * Ø 20–300 mm), with small and large diameters.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function extremes(): array
    {
        $label = fn (float $roll, int $columns, float $height, float $core, float $diameter): array => ['label', [
            'roll_width_mm' => $roll, 'columns' => $columns, 'height_mm' => $height, 'material' => 'thermal', 'core_mm' => $core,
            'labels_per_roll' => 100, 'roll_diameter_mm' => $diameter, 'liner_colour' => 'transparent',
        ]];
        $ribbon = fn (float $width, float $diameter): array => ['ribbon', [
            'type' => 'wax', 'width_mm' => $width, 'length_m' => 300, 'core_mm' => 25.4, 'winding' => 'in', 'colour' => 'white',
            'core_notch' => 'both', 'roll_diameter_mm' => $diameter,
        ]];
        $receipt = fn (float $width, ?float $core, float $diameter): array => ['receipt', [
            'paper_width_mm' => $width, 'core_mm' => $core, 'outer_diameter_mm' => $diameter, 'paper_type' => 'thermal',
        ]];

        return [
            'label 250x5 Ø300' => $label(250, 1, 5, 76, 300),
            'label 250x5 Ø30' => $label(250, 1, 5, 25, 30),
            'label 13x500 Ø60' => $label(13, 1, 500, 25, 60),
            'label 13x5 Ø400' => $label(13, 1, 5, 25, 400),
            'label 250x500 six across Ø300' => $label(250, 6, 500, 76, 300),
            'label 110 three across Ø30' => $label(110, 3, 25, 25, 30),
            'ribbon 20 Ø200' => $ribbon(20, 200),
            'ribbon 250 Ø40' => $ribbon(250, 40),
            'ribbon 110 Ø68' => $ribbon(110, 68),
            'receipt 30 Ø300' => $receipt(30, 12, 300),
            'receipt 120 Ø20 coreless' => $receipt(120, null, 20),
            'receipt 120 Ø300' => $receipt(120, 80, 300),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('extremes')]
    public function test_every_view_stays_inside_the_canvas_at_extreme_sizes(string $type, array $values): void
    {
        $inputs = match ($type) {
            'label' => DrawingInputs::label($values, $this->settings()),
            'ribbon' => DrawingInputs::ribbon($values, $this->settings()),
            default => DrawingInputs::receipt($values, $this->settings()),
        };

        foreach (app(RollDrawer::class)->draw($inputs) as $view => $svg) {
            $coordinates = [];

            // Absolute shapes: paths outside the lettering groups (glyph paths use their own 10-unit space), rects,
            // circles, lines and the floor-shadow ellipse.
            $shapes = preg_replace('/<g transform="translate[^>]*>.*?<\/g>/s', '', $svg);
            preg_match_all('/ d="([^"]+)"/', (string) $shapes, $paths);
            foreach ($paths[1] as $d) {
                preg_match_all('/-?\d+(?:\.\d+)?/', $d, $numbers);
                array_push($coordinates, ...array_map('floatval', $numbers[0]));
            }

            preg_match_all('/<ellipse cx="([\d.-]+)" cy="([\d.-]+)" rx="([\d.-]+)" ry="([\d.-]+)"/', $svg, $ellipses, PREG_SET_ORDER);
            foreach ($ellipses as [, $cx, $cy, $rx, $ry]) {
                array_push($coordinates, $cx - $rx, $cx + $rx, $cy - $ry, $cy + $ry);
            }

            preg_match_all('/ (?:x1|x2|y1|y2|cx|cy|x|y)="([\d.-]+)"/', (string) $shapes, $attributes);
            array_push($coordinates, ...array_map('floatval', $attributes[1]));

            $this->assertNotEmpty($coordinates);
            $this->assertGreaterThanOrEqual(0, min($coordinates), "{$view} starts before the canvas.");
            $this->assertLessThanOrEqual(1200, max($coordinates), "{$view} runs past the 1200 px canvas.");
        }
    }
}
