<?php

namespace App\Livewire\Crm\Settings;

use App\Models\DocumentSequence;
use App\Models\SalesContract;
use App\Models\Setting;
use App\Services\Documents\ContractNumberFormat;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\SalesContracts;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings → Contracts (settings.manage, user 2026-10-21): the sales contract number format (tokens, validation, live
 * preview) and the yearly counters. The current and next year's "next number" are editable (e.g. to continue from
 * paper contracts), never at or below a number already issued; skipping numbers ahead asks first. Changes apply to
 * new contracts only. Also holds the purchase order approval threshold (S12 G9, admin only): whole sums, empty =
 * every PO needs approval.
 */
#[Layout('layouts::crm')]
class Contracts extends Component
{
    public string $format = '';

    /**
     * Next number per editable year, as typed.
     *
     * @var array<int, string>
     */
    public array $next = [];

    /**
     * Purchase order approval threshold in whole sums, as typed; empty = not set (every PO needs approval).
     */
    public string $threshold = '';

    public ?string $saved = null;

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->fillFromSettings();
    }

    /**
     * @return list<int>
     */
    public function editableYears(): array
    {
        return [today()->year, today()->year + 1];
    }

    /**
     * One row per year: next number, issued count, last issued contract; current and next year always shown.
     *
     * @return list<array{year: int, next: int, issued: int, last: ?SalesContract, editable: bool, row_exists: bool}>
     */
    #[Computed]
    public function counters(): array
    {
        $sequences = DocumentSequence::query()->where('document_type', SalesContracts::SEQUENCE)->pluck('last_number', 'period');
        $issued = SalesContract::query()->selectRaw('year, count(*) as total, max(seq) as last_seq')->groupBy('year')->get()->keyBy('year');
        $years = collect($sequences->keys())->merge($issued->keys())->merge($this->editableYears())->map(fn ($year): int => (int) $year)->unique()->sortDesc()->values();

        return $years->map(function (int $year) use ($sequences, $issued): array {
            $lastSeq = (int) ($issued[$year]->last_seq ?? 0);

            return [
                'year' => $year,
                'next' => (int) ($sequences[$year] ?? 0) + 1,
                'issued' => (int) ($issued[$year]->total ?? 0),
                'last' => $lastSeq === 0 ? null : SalesContract::query()->with(['company:id,legal_name,short_name', 'orders:id,number,sales_contract_id'])->where('year', $year)->where('seq', $lastSeq)->first(),
                'editable' => in_array($year, $this->editableYears(), true),
                'row_exists' => $sequences->has($year),
            ];
        })->all();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function formatErrors(): array
    {
        return ContractNumberFormat::errors($this->format);
    }

    public function updatedFormat(): void
    {
        unset($this->formatErrors);
        $this->saved = null;
    }

    public function isDirty(): bool
    {
        if ($this->format !== ContractNumberFormat::current() || self::normalThreshold($this->threshold) !== self::storedThreshold()) {
            return true;
        }

        foreach ($this->counters as $row) {
            if ($row['editable'] && trim((string) ($this->next[$row['year']] ?? '')) !== (string) $row['next']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Save the format and the counters. Skipping numbers ahead returns a confirm first (the confirmed call saves).
     *
     * @return array{confirm?: bool, title?: string, body?: string}|null
     */
    public function save(SalesContracts $contracts, bool $confirmed = false): ?array
    {
        $this->authorize('settings.manage');
        $this->resetErrorBag();
        $this->saved = null;

        if ($this->formatErrors !== []) {
            $this->addError('format', $this->formatErrors[0]);

            return null;
        }

        $changes = [];
        $skips = [];

        foreach ($this->counters as $row) {
            if (! $row['editable']) {
                continue;
            }

            $typed = trim((string) ($this->next[$row['year']] ?? ''));

            if ($typed === (string) $row['next']) {
                continue;
            }

            $lastSeq = $row['last']?->seq ?? 0;

            if (! ctype_digit($typed) || (int) $typed < 1) {
                $this->addError("next.{$row['year']}", __('orders.settings.counter_errors.min_one'));

                continue;
            }

            if ((int) $typed <= $lastSeq) {
                $this->addError("next.{$row['year']}", __('orders.settings.counter_errors.too_low', ['min' => $lastSeq + 1, 'number' => $row['last']->number]));

                continue;
            }

            $changes[$row['year']] = (int) $typed;

            if ((int) $typed > $row['next']) {
                $skips[] = __('orders.settings.skip_line', [
                    'from' => ContractNumberFormat::format($this->format, $row['next'], $row['year']),
                    'to' => ContractNumberFormat::format($this->format, (int) $typed - 1, $row['year']),
                ]);
            }
        }

        $threshold = self::normalThreshold($this->threshold);

        if ($threshold === false) {
            $this->addError('threshold', __('purchase_orders.settings.invalid'));
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return null;
        }

        if ($skips !== [] && ! $confirmed) {
            return ['confirm' => true, 'title' => __('orders.settings.skip_title'), 'body' => implode(' ', $skips).' '.__('orders.settings.skip_body')];
        }

        try {
            DB::transaction(function () use ($contracts, $changes, $threshold): void {
                if ($this->format !== ContractNumberFormat::current()) {
                    Setting::query()->updateOrCreate(['key' => ContractNumberFormat::SETTING_KEY], ['value' => $this->format, 'updated_by' => auth()->id()]);
                }

                foreach ($changes as $year => $next) {
                    $contracts->setNextNumber($year, $next);
                }

                if ($threshold !== self::storedThreshold()) {
                    Setting::query()->updateOrCreate(['key' => PurchaseOrderWorkflow::THRESHOLD_SETTING], ['value' => $threshold, 'updated_by' => auth()->id()]);
                }
            });
        } catch (TransitionNotAllowed $exception) {
            $this->addError('counters', $exception->getMessage());

            return null;
        }

        unset($this->counters);
        $this->fillFromSettings();
        $this->saved = __('crm.settings.saved');
        $this->dispatch('settings-clean');

        return null;
    }

    public function discard(): void
    {
        $this->resetErrorBag();
        $this->saved = null;
        unset($this->counters);
        $this->fillFromSettings();
        $this->dispatch('settings-clean');
    }

    private function fillFromSettings(): void
    {
        $this->format = ContractNumberFormat::current();
        $this->threshold = (string) (self::storedThreshold() ?? '');
        unset($this->formatErrors);
        $this->next = collect($this->counters)->filter(fn (array $row): bool => $row['editable'])
            ->mapWithKeys(fn (array $row): array => [$row['year'] => (string) $row['next']])->all();
    }

    /**
     * The typed threshold as whole sums: null = empty (not set), false = invalid. Spaces are allowed ("50 000 000").
     */
    private static function normalThreshold(string $typed): int|false|null
    {
        $typed = preg_replace('/[\s\x{00A0}]+/u', '', $typed) ?? '';

        if ($typed === '') {
            return null;
        }

        return ctype_digit($typed) && strlen($typed) <= 15 ? (int) $typed : false;
    }

    private static function storedThreshold(): ?int
    {
        return PurchaseOrderWorkflow::threshold();
    }

    public function render(): View
    {
        $year = today()->year;
        $nextThisYear = (int) ($this->next[$year] ?? 1);
        $valid = $this->formatErrors === [];

        return view('livewire.crm.settings.contracts', [
            'year' => $year,
            'previewNext' => $valid ? ContractNumberFormat::format($this->format, max(1, $nextThisYear), $year) : null,
            'previewFirstNextYear' => $valid ? ContractNumberFormat::format($this->format, ctype_digit((string) ($this->next[$year + 1] ?? '')) && (int) $this->next[$year + 1] > 0 ? (int) $this->next[$year + 1] : 1, $year + 1) : null,
            'previewPrinted' => $valid ? __('orders.contract_line', ['number' => ContractNumberFormat::format($this->format, max(1, $nextThisYear), $year), 'date' => today()->format('d.m.Y')]) : null,
            'formatWarning' => $valid ? ContractNumberFormat::warning($this->format) : null,
            'dirty' => $this->isDirty(),
        ])->title(__('orders.settings.title'));
    }
}
