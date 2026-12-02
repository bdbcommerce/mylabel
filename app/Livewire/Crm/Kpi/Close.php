<?php

namespace App\Livewire\Crm\Kpi;

use App\Livewire\Crm\Kpi\Concerns\ReplacesQueryParameter;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiAccess;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiReconciler;
use App\Services\Kpi\KpiScoring;
use App\Services\Kpi\KpiScreens;
use App\Services\Kpi\KpiTicketMix;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /crm/kpi/close (S15a spec screen 6, 8F, K25–K27): kpi.close (finance, admin; else 403). The oldest ended unclosed
 * month by default; what freezes, the pre-close checks (never blocking; a reconcile runs on load and again on confirm),
 * the working-day-5 deadline card, the own-rows ban (review §6) with the sole-closer exception, the confirm modal with
 * one required tick, then the closed state with the warnings as they were. A close lost to someone else shows who.
 */
#[Layout('layouts::crm')]
class Close extends Component
{
    use ReplacesQueryParameter;

    #[Url(as: 'month', history: true, except: '')]
    public string $month = '';

    /**
     * Set when someone else closed the month between page load and confirm: [name, date].
     *
     * @var array{name: string, date: string}|null
     */
    public ?array $raced = null;

    public bool $justClosed = false;

    public string $checkedAt = '';

    public function mount(): void
    {
        abort_unless($this->allowed(), 403);
        $pending = app(KpiMonthClose::class)->pending(auth()->user());

        if (! self::closable($this->month)) {
            $requested = $this->month;
            $this->month = $pending['periods'][0] ?? '';

            if ($requested !== '') {
                $this->replaceQueryParameter('month', $this->month);
            }
        }

        $this->reconcile();
    }

    /**
     * A month changed by a Livewire update (QA: a malformed one must not break the page): anything that is not an
     * ended KPI month becomes "nothing chosen", so nothing can be closed by a tampered value.
     */
    public function updatedMonth(): void
    {
        $this->raced = null;
        $this->justClosed = false;

        if (! self::closable($this->month)) {
            $this->month = '';
        }
    }

    private static function closable(string $month): bool
    {
        return KpiPeriods::isValid($month) && $month < KpiPeriods::current() && $month >= KpiScreens::firstMonth();
    }

    /**
     * Fresh numbers for the confirm modal (spec: computed on load and again on confirm), or the refusal text.
     *
     * @return array<string, mixed>|string
     */
    public function prepareClose(): array|string
    {
        abort_unless($this->allowed(), 403);
        $this->reconcile();

        if (($refusal = app(KpiMonthClose::class)->refusal($this->month, auth()->user())) !== null) {
            return $refusal;
        }

        $items = $this->checks(app(KpiMonthClose::class)->warnings($this->month));
        $open = collect($items)->where('tone', 'warn')->count();
        $totals = $this->totals();
        $label = KpiScreens::monthLabel($this->month);

        return [
            'title' => __('kpi_ui.close.confirm_title', ['month' => $label]),
            'body' => __('kpi_ui.close.confirm_body'),
            'summary' => [
                [__('kpi_ui.names.company_revenue'), KpiScreens::whole($totals['company']).' '.__('crm.documents.currency')],
                [__('kpi_ui.close.entries'), __('kpi_ui.close.entries_value', ['plus' => $totals['plus_count'], 'minus' => $totals['minus_count']])],
                [__('kpi_ui.close.open_warnings'), (string) $open],
            ],
            'tick' => [
                'label' => $open > 0 ? trans_choice('kpi_ui.close.tick', $open, ['month' => $label, 'n' => $open]) : __('kpi_ui.close.tick_none', ['month' => $label]),
                'error' => __('kpi_ui.close.tick_error'),
            ],
            'note' => $this->ownRowCount() > 0 ? __('kpi_ui.close.sole_note') : '',
            'confirm' => __('kpi_ui.close.confirm'),
            'busy' => __('kpi_ui.close.busy'),
            'tone' => 'danger',
        ];
    }

    /**
     * The irreversible close (KpiMonthClose re-checks everything under the month lock).
     */
    public function closeMonth(bool $ticked = false): ?string
    {
        abort_unless($this->allowed(), 403);

        if (! $ticked) {
            return __('kpi_ui.close.tick_error');
        }

        try {
            app(KpiMonthClose::class)->close($this->month, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            $month = KpiMonth::query()->with('closer:id,name')->where('period', $this->month)->first();

            if ($month?->isClosed()) {
                $this->raced = ['name' => $month->closer?->name ?? '—', 'date' => $month->closed_at->timezone(config('app.timezone'))->format('d.m.Y H:i')];

                return null;
            }

            return $exception->getMessage();
        }

        $this->justClosed = true;

        return null;
    }

    public function render(): View
    {
        abort_unless($this->allowed(), 403);
        $viewer = auth()->user();
        $closer = app(KpiMonthClose::class);
        $record = $this->month !== '' ? KpiMonth::query()->with('closer:id,name')->where('period', $this->month)->first() : null;
        $closed = $this->month !== '' && ($record?->isClosed() ?? false);
        $earlier = $this->month !== '' && ! $closed ? $closer->earliestOpenBefore($this->month) : null;

        $mode = match (true) {
            $this->month === '' => 'nothing',
            $closed => 'closed',
            $earlier !== null => 'earlier',
            default => 'ready',
        };

        $warnings = $closed ? (array) ($record->warnings ?? []) : ($mode === 'ready' ? $closer->warnings($this->month) : []);
        $ownRows = $mode === 'ready' ? $this->ownRowCount() : 0;
        $sole = User::permission('kpi.close')->count() === 1;
        $lastClosed = KpiMonth::query()->whereNotNull('closed_at')->max('period');

        return view('livewire.crm.kpi.close', [
            'mode' => $mode,
            'record' => $record,
            'earlier' => $earlier,
            'items' => $this->checks($warnings, $closed),
            'totals' => $this->month !== '' ? $this->totals() : null,
            'deadline' => $this->month !== '' ? KpiScreens::deadline($this->month) : null,
            'snapshotDeadline' => $closed ? ($record->snapshot['on_time'] ?? null) : null,
            'ownRows' => $ownRows,
            'blocked' => $ownRows > 0 && ! $sole,
            'lastClosed' => $lastClosed,
            'current' => KpiPeriods::current(),
            'canExport' => KpiAccess::seesAll($viewer),
        ])->title(__('kpi_ui.sections.close'));
    }

    private function allowed(): bool
    {
        return auth()->user()->can('kpi.close');
    }

    private function reconcile(): void
    {
        app(KpiReconciler::class)->dirty();
        $this->checkedAt = now()->timezone(config('app.timezone'))->format('d.m.Y H:i');
    }

    private function ownRowCount(): int
    {
        return $this->month === '' ? 0 : KpiEntry::query()->counted()->where('period', $this->month)->where('user_id', auth()->id())->count();
    }

    /**
     * What freezes (spec screen 6): company total, plus / minus rows, unassigned, people with a measure, ticket mix.
     *
     * @return array<string, mixed>
     */
    private function totals(): array
    {
        $entries = KpiEntry::query()->counted()->where('period', $this->month);
        $report = app(KpiScoring::class)->report($this->month);
        $people = collect($report['people']);

        return [
            'company' => (float) ($report['company']['fact'] ?? 0),
            'plus_count' => (clone $entries)->where('amount', '>', 0)->count(),
            'plus' => (float) (clone $entries)->where('amount', '>', 0)->sum('amount'),
            'minus_count' => (clone $entries)->where('amount', '<', 0)->count(),
            'minus' => (float) (clone $entries)->where('amount', '<', 0)->sum('amount'),
            'unassigned_count' => (clone $entries)->whereNull('user_id')->where('amount', '>', 0)->count(),
            'unassigned' => (float) ($report['company']['unassigned'] ?? 0),
            'sales_people' => $people->filter(fn (array $row): bool => in_array('sales-manager', $row['roles'] ?? [], true))->count(),
            'tech_people' => $people->filter(fn (array $row): bool => in_array('technical-service', $row['roles'] ?? [], true))->count(),
            'tickets' => (int) collect($report['ticket_mix'] ?? app(KpiTicketMix::class)->compute($this->month))->sum('total'),
        ];
    }

    /**
     * The check list (spec screen 6 notes, §7 kpi.close_checks / close_warn): warn lines (counted in the tick), ok lines
     * and information lines; links to the existing filtered lists (plain text after closing).
     *
     * @param  array<string, mixed>  $warnings
     * @return list<array{key: string, tone: string, text: string, sub: ?string, link: ?string, link_label: ?string}>
     */
    private function checks(array $warnings, bool $closed = false): array
    {
        if ($warnings === []) {
            return [];
        }

        $viewer = auth()->user();
        $month = mb_strtolower(KpiScreens::monthName($this->month));
        $payments = $viewer->can('payments.view');
        $items = [];
        $add = function (string $key, bool $warn, string $text, ?string $okText, ?string $sub, ?string $link, ?string $linkLabel) use (&$items, $closed): void {
            if (! $warn && ($okText === null || $closed)) {
                return;
            }

            $items[] = [
                'key' => $key, 'tone' => $warn ? 'warn' : 'ok', 'text' => $warn ? $text : $okText,
                'sub' => $warn && ! $closed ? $sub : null, 'link' => $warn && ! $closed ? $link : null, 'link_label' => $linkLabel,
            ];
        };

        $unallocated = (array) ($warnings['unallocated'] ?? []);
        $add('unallocated', ($unallocated['count'] ?? 0) > 0,
            trans_choice('kpi_ui.checks.unallocated', (int) ($unallocated['count'] ?? 0), ['n' => $unallocated['count'] ?? 0, 'month' => $month, 'amount' => KpiScreens::whole($unallocated['amount'] ?? 0)]),
            __('kpi_ui.checks.unallocated_ok'), __('kpi_ui.checks.unallocated_why'),
            $payments ? route('crm.payments', ['f' => 'unallocated']) : null, __('kpi_ui.checks.open_payments'));

        $review = (int) ($warnings['needs_review']['count'] ?? 0) + (int) ($warnings['unknown_payer']['count'] ?? 0);
        $add('review', $review > 0,
            trans_choice('kpi_ui.checks.review', $review, ['n' => $review, 'unknown' => (int) ($warnings['unknown_payer']['count'] ?? 0)]),
            __('kpi_ui.checks.review_ok'), __('kpi_ui.checks.review_why'),
            $payments ? route('crm.payments', ['f' => 'review']) : null, __('kpi_ui.checks.open_payments'));

        $held = (int) ($warnings['investor_held']['count'] ?? 0);
        $add('investor_held', $held > 0,
            trans_choice('kpi_ui.checks.investor_held', $held, ['n' => $held]),
            __('kpi_ui.checks.investor_held_ok', ['month' => $month]), null,
            $payments ? route('crm.payments', ['f' => 'investor']) : null, __('kpi_ui.checks.open_payments'));

        $toInvoice = (int) ($warnings['to_invoice']['count'] ?? 0);
        $add('to_invoice', $toInvoice > 0,
            trans_choice('kpi_ui.checks.to_invoice', $toInvoice, ['n' => $toInvoice, 'month' => $month]),
            __('kpi_ui.checks.to_invoice_ok'), __('kpi_ui.checks.to_invoice_why'),
            $viewer->can('client-invoices.manage') ? route('crm.invoices', ['f' => 'to_bill']) : null, __('kpi_ui.checks.open_list'));

        $noPlan = collect($warnings['no_plan'] ?? []);
        $add('no_plan', $noPlan->isNotEmpty(),
            trans_choice('kpi_ui.checks.no_plan', $noPlan->count(), ['n' => $noPlan->count(), 'names' => $noPlan->pluck('name')->implode(', ')]),
            __('kpi_ui.checks.no_plan_ok'), __('kpi_ui.checks.no_plan_why'),
            route('crm.kpi.plans', ['quarter' => KpiScreens::quarterOf($this->month)]), __('kpi_ui.checks.open_plans'));

        $import = (array) ($warnings['payments_import'] ?? []);
        $importDate = isset($import['last_success_at']) ? Carbon::parse($import['last_success_at'])->timezone(config('app.timezone'))->format('d.m.Y H:i') : '—';
        $add('payments_import', (bool) ($import['stale'] ?? true),
            __('kpi_ui.checks.import_stale', ['date' => $importDate, 'month' => $month]),
            __('kpi_ui.checks.import_ok', ['date' => $importDate]), null,
            $viewer->can('integrations.view') ? route('crm.sync-1c') : null, __('kpi_ui.checks.open_sync'));

        $self = (int) ($warnings['self_caused']['count'] ?? 0);

        if ($self > 0) {
            $items[] = ['key' => 'self_caused', 'tone' => 'info', 'text' => trans_choice('kpi_ui.checks.self_caused', $self, ['n' => $self]), 'sub' => $closed ? null : __('kpi_ui.checks.self_caused_why'), 'link' => null, 'link_label' => null];
        }

        if (! $closed) {
            $previous = KpiPeriods::previous($this->month);

            if ($previous >= KpiScreens::firstMonth()) {
                $items[] = ['key' => 'previous', 'tone' => 'ok', 'text' => __('kpi_ui.checks.previous_closed', ['month' => KpiScreens::monthLabel($previous)]), 'sub' => null, 'link' => null, 'link_label' => null];
            }

            $items[] = ['key' => 'reconciled', 'tone' => 'ok', 'text' => __('kpi_ui.checks.reconciled', ['date' => $this->checkedAt]), 'sub' => null, 'link' => null, 'link_label' => null];
        }

        return $items;
    }
}
