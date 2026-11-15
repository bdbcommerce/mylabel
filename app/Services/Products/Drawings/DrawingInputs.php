<?php

namespace App\Services\Products\Drawings;

use App\Enums\CoreNotch;
use App\Enums\DrawingView;
use App\Enums\LabelMaterial;
use App\Enums\LinerColour;
use App\Enums\PaperType;
use App\Enums\RibbonColour;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;

/**
 * The resolved inputs of one product's drawings (S11b spec §7–8): the typed spec values (from the saved spec row or the
 * CRM form's unsaved values), the Settings figures and the roll diameter (entered = exact, else calculated, else
 * unknown). hash() covers exactly what changes the pixels; missing() says which spec fields block the drawing and
 * missingForDiameter() which inputs block the side and "3D" views.
 */
final class DrawingInputs
{
    /**
     * Bump on any drawing rule change: every product is redrawn by the next products:redraw.
     * 2 (2026-11-15): the "3D" view fits every drawn point inside the canvas.
     */
    public const VERSION = 2;

    public const LABEL = 'label';

    public const RIBBON = 'ribbon';

    public const RECEIPT = 'receipt';

    /**
     * @param  array<string, mixed>  $params  resolved values the drawer reads (and the hash covers)
     * @param  list<string>  $missing  required spec fields that are empty (nothing can be drawn)
     * @param  list<string>  $missingForDiameter  what the diameter calculation lacks: labels_per_roll, length, thickness, core_wall
     * @param  array<string, mixed>  $extra  display-only values (material, calculated receipt length) outside the hash
     */
    private function __construct(
        public readonly string $type,
        public readonly array $params,
        public readonly array $missing,
        public readonly array $missingForDiameter,
        public readonly array $extra = [],
    ) {}

    /**
     * @param  array<string, mixed>  $values  roll_width_mm, columns, height_mm, material, core_mm, labels_per_roll, roll_diameter_mm, liner_colour
     */
    public static function label(array $values, DrawingSettings $settings): self
    {
        $geometry = config('shop.label_geometry');
        $roll = self::number($values['roll_width_mm'] ?? null);
        $columns = (int) (self::number($values['columns'] ?? null) ?? 1);
        $height = self::number($values['height_mm'] ?? null);
        $core = self::number($values['core_mm'] ?? null);
        $material = LabelMaterial::tryFrom(self::enumValue($values['material'] ?? null));
        $perRoll = self::number($values['labels_per_roll'] ?? null);
        $entered = self::number($values['roll_diameter_mm'] ?? null);
        $liner = LinerColour::tryFrom(self::enumValue($values['liner_colour'] ?? null)) ?? LinerColour::LightYellow;
        $wall = $settings->coreWallMm('label');

        $missing = array_keys(array_filter(['roll_width_mm' => $roll, 'height_mm' => $height, 'core_mm' => $core], fn (?float $value): bool => $value === null));

        if ($columns < $geometry['min_columns'] || $columns > $geometry['max_columns']) {
            $missing[] = 'columns';
        }

        [$diameter, $exact, $missingForDiameter] = [$entered, $entered !== null, []];

        if ($entered === null) {
            $thickness = $material !== null ? $settings->thicknessMm('label', $material->value) : null;
            $missingForDiameter = array_keys(array_filter([
                'labels_per_roll' => $perRoll,
                'thickness' => $thickness,
                'core_wall' => $wall,
            ], fn (?float $value): bool => $value === null));

            if ($missingForDiameter === [] && $missing === []) {
                $length = RollSize::labelLength((int) $perRoll, $columns, $height, (float) $geometry['row_gap_mm']);
                $diameter = (float) RollSize::diameter($core + 2 * $wall, $length, $thickness);
            }
        }

        return new self(self::LABEL, [
            'roll_width_mm' => $roll,
            'columns' => $columns,
            'height_mm' => $height,
            'label_geometry' => [
                'gap' => (float) $geometry['gap_across_mm'],
                'side' => (float) $geometry['side_margin_mm'],
                'row_gap' => (float) $geometry['row_gap_mm'],
            ],
            'liner_colour' => $liner->value,
            'core_mm' => $core,
            'core_wall_mm' => $wall,
            'diameter_mm' => $diameter,
            'diameter_exact' => $exact,
        ], $missing, $missingForDiameter, ['material' => $material?->value]);
    }

    /**
     * @param  array<string, mixed>  $values  type, width_mm, length_m, core_mm, winding, colour, core_notch, roll_diameter_mm
     */
    public static function ribbon(array $values, DrawingSettings $settings): self
    {
        $width = self::number($values['width_mm'] ?? null);
        $length = self::number($values['length_m'] ?? null);
        $core = self::number($values['core_mm'] ?? null);
        $type = RibbonType::tryFrom(self::enumValue($values['type'] ?? null));
        $winding = RibbonWinding::tryFrom(self::enumValue($values['winding'] ?? null));
        $colour = RibbonColour::tryFrom(self::enumValue($values['colour'] ?? null)) ?? RibbonColour::Black;
        $notch = CoreNotch::tryFrom(self::enumValue($values['core_notch'] ?? null)) ?? CoreNotch::None;
        $entered = self::number($values['roll_diameter_mm'] ?? null);
        $wall = $settings->coreWallMm('ribbon');

        $missing = array_keys(array_filter(['width_mm' => $width, 'core_mm' => $core, 'winding' => $winding], fn (mixed $value): bool => $value === null));

        [$diameter, $exact, $missingForDiameter] = [$entered, $entered !== null, []];

        if ($entered === null) {
            $thickness = $type !== null ? $settings->thicknessMm('ribbon', $type->value) : null;
            $missingForDiameter = array_keys(array_filter([
                'length' => $length,
                'thickness' => $thickness,
                'core_wall' => $wall,
            ], fn (?float $value): bool => $value === null));

            if ($missingForDiameter === [] && $missing === []) {
                $diameter = (float) RollSize::diameter($core + 2 * $wall, $length * 1000, $thickness);
            }
        }

        return new self(self::RIBBON, [
            'width_mm' => $width,
            'colour' => $colour->value,
            'winding' => $winding?->value,
            'core_notch' => $notch->value,
            'core_mm' => $core,
            'core_wall_mm' => $wall,
            'diameter_mm' => $diameter,
            'diameter_exact' => $exact,
        ], $missing, $missingForDiameter, ['ribbon_type' => $type?->value]);
    }

    /**
     * @param  array<string, mixed>  $values  paper_width_mm, core_mm (empty = coreless), length_m, outer_diameter_mm, paper_type
     */
    public static function receipt(array $values, DrawingSettings $settings): self
    {
        $width = self::number($values['paper_width_mm'] ?? null);
        $core = self::number($values['core_mm'] ?? null);
        $length = self::number($values['length_m'] ?? null);
        $entered = self::number($values['outer_diameter_mm'] ?? null);
        $paper = PaperType::tryFrom(self::enumValue($values['paper_type'] ?? null)) ?? PaperType::Thermal;
        $wall = $settings->coreWallMm('receipt');
        $thickness = $settings->thicknessMm('paper', $paper->value);
        $coreOuter = RollSize::coreOuter($core, $wall);

        $missing = [];

        if ($width === null) {
            $missing[] = 'paper_width_mm';
        }

        if ($length === null && $entered === null) {
            $missing[] = 'length_m';
        }

        $missingForDiameter = [];
        $calculatedLength = null;
        $diameter = $entered;

        if ($entered === null && $length !== null) {
            $missingForDiameter = array_keys(array_filter(['thickness' => $thickness, 'core_wall' => $coreOuter], fn (?float $value): bool => $value === null));

            if ($missingForDiameter === []) {
                $diameter = (float) RollSize::diameter($coreOuter, $length * 1000, $thickness);
            }
        } elseif ($entered !== null && $length === null && $thickness !== null && $coreOuter !== null) {
            $calculatedLength = RollSize::lengthMetres($entered, $coreOuter, $thickness);
        }

        return new self(self::RECEIPT, [
            'paper_width_mm' => $width,
            'paper_type' => $paper->value,
            'core_mm' => $core,
            'core_wall_mm' => $core === null ? null : $wall,
            'diameter_mm' => $diameter,
            'diameter_exact' => $entered !== null,
        ], $missing, $missingForDiameter, ['length_m' => $length, 'calculated_length_m' => $calculatedLength]);
    }

    public function canDrawFront(): bool
    {
        return $this->missing === [];
    }

    public function diameter(): ?float
    {
        return $this->canDrawFront() ? $this->params['diameter_mm'] : null;
    }

    public function isDiameterExact(): bool
    {
        return (bool) $this->params['diameter_exact'];
    }

    /**
     * The views this product gets, in gallery order: front always (when the spec is complete), side and "3D" only with
     * a known diameter.
     *
     * @return list<DrawingView>
     */
    public function views(): array
    {
        if (! $this->canDrawFront()) {
            return [];
        }

        return $this->diameter() !== null ? [DrawingView::Front, DrawingView::Side, DrawingView::Roll] : [DrawingView::Front];
    }

    /**
     * First 12 hex of sha256 over the canonical JSON (sorted keys) of the version, the type and the resolved params.
     */
    public function hash(): string
    {
        $payload = ['drawing_version' => self::VERSION, 'type' => $this->type, ...$this->params];

        return substr(hash('sha256', (string) json_encode(self::sortKeys($payload), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)), 0, 12);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function sortKeys(array $value): array
    {
        ksort($value);

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sortKeys($item) : (is_float($item) ? round($item, 3) : $item), $value);
    }

    private static function number(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = str_replace([',', ' '], ['.', ''], trim($value));
        }

        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 1) : null;
    }

    private static function enumValue(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
    }
}
