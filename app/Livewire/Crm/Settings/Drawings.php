<?php

namespace App\Livewire\Crm\Settings;

use App\Models\Setting;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\Drawings\ProductDrawings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings → Drawings (S11b, settings.manage = admin): material thickness in µm (label materials, ribbon types,
 * paper types) and core walls in mm (label, ribbon, receipt cores), used to calculate the roll diameter on the
 * auto-drawn images. Every figure is optional (empty = not set; nothing is invented). Saving queues a redraw of
 * every product of an affected type; the inputs hash makes products whose rounded diameter stays the same a no-op.
 */
#[Layout('layouts::crm')]
class Drawings extends Component
{
    /** @var array<string, array<string, string>> group => key => µm as typed */
    public array $thickness = [];

    /** @var array<string, string> kind => mm as typed */
    public array $walls = [];

    public ?string $saved = null;

    public function mount(DrawingSettings $settings): void
    {
        $this->authorize('settings.manage');
        $this->fill($this->current($settings));
    }

    /**
     * @return array{thickness: array<string, array<string, string>>, walls: array<string, string>}
     */
    private function current(DrawingSettings $settings): array
    {
        $thickness = [];

        foreach (DrawingSettings::thicknessKeys() as $group => $keys) {
            foreach ($keys as $key) {
                $thickness[$group][$key] = self::plain($settings->thicknessMicrons($group, $key));
            }
        }

        $walls = [];

        foreach (DrawingSettings::WALL_KINDS as $kind) {
            $walls[$kind] = self::plain($settings->coreWallMm($kind));
        }

        return ['thickness' => $thickness, 'walls' => $walls];
    }

    public function isDirty(): bool
    {
        return $this->normalised() !== $this->current(app(DrawingSettings::class));
    }

    /**
     * @return array{thickness: array<string, array<string, string>>, walls: array<string, string>}
     */
    private function normalised(): array
    {
        $clean = fn (mixed $value): string => str_replace([',', ' '], ['.', ''], trim((string) $value));
        $thickness = [];

        foreach (DrawingSettings::thicknessKeys() as $group => $keys) {
            foreach ($keys as $key) {
                $value = $clean($this->thickness[$group][$key] ?? '');
                $thickness[$group][$key] = is_numeric($value) ? self::plain((float) $value) : $value;
            }
        }

        $walls = [];

        foreach (DrawingSettings::WALL_KINDS as $kind) {
            $value = $clean($this->walls[$kind] ?? '');
            $walls[$kind] = is_numeric($value) ? self::plain((float) $value) : $value;
        }

        return ['thickness' => $thickness, 'walls' => $walls];
    }

    public function save(DrawingSettings $settings, ProductDrawings $drawings): void
    {
        $this->authorize('settings.manage');
        $this->saved = null;
        $this->resetErrorBag();

        $values = $this->normalised();
        $this->fill($values);
        $errors = [];

        foreach ($values['thickness'] as $group => $keys) {
            foreach ($keys as $key => $value) {
                if ($value !== '' && (! is_numeric($value) || (float) $value <= 0 || (float) $value > DrawingSettings::THICKNESS_MAX)) {
                    $errors["thickness.{$group}.{$key}"] = __('products.drawings.settings.errors.thickness', ['max' => DrawingSettings::THICKNESS_MAX]);
                }
            }
        }

        foreach ($values['walls'] as $kind => $value) {
            if ($value !== '' && (! is_numeric($value) || (float) $value < DrawingSettings::WALL_MIN || (float) $value > DrawingSettings::WALL_MAX)) {
                $errors["walls.{$kind}"] = __('products.drawings.settings.errors.wall', ['min' => '0,1', 'max' => DrawingSettings::WALL_MAX]);
            }
        }

        if ($errors !== []) {
            $this->dispatch('drawing-settings-failed');

            throw ValidationException::withMessages($errors);
        }

        $before = $this->current($settings);
        $changedTypes = [];

        DB::transaction(function () use ($values, $before, &$changedTypes): void {
            foreach ($values['thickness'] as $group => $keys) {
                foreach ($keys as $key => $value) {
                    if ($value !== $before['thickness'][$group][$key]) {
                        $this->store(DrawingSettings::thicknessKey($group, $key), $value);
                        $changedTypes[] = $group === 'paper' ? 'receipt' : $group;
                    }
                }
            }

            foreach ($values['walls'] as $kind => $value) {
                if ($value !== $before['walls'][$kind]) {
                    $this->store(DrawingSettings::wallKey($kind), $value);
                    $changedTypes[] = $kind;
                }
            }
        });

        if ($changedTypes !== []) {
            $drawings->queueTypes(array_values(array_unique($changedTypes)));
        }

        $this->saved = __('products.drawings.settings.saved');
    }

    private function store(string $key, string $value): void
    {
        if ($value === '') {
            Setting::query()->where('key', $key)->first()?->delete();

            return;
        }

        Setting::query()->updateOrCreate(['key' => $key], ['value' => round((float) $value, 1), 'updated_by' => auth()->id()]);
    }

    private static function plain(?float $value): string
    {
        if ($value === null) {
            return '';
        }

        return rtrim(rtrim(number_format(round($value, 1), 1, '.', ''), '0'), '.');
    }

    public function render(): View
    {
        return view('livewire.crm.settings.drawings', [
            'dirty' => $this->isDirty(),
        ])->title(__('products.drawings.settings.title'));
    }
}
