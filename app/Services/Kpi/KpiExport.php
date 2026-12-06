<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;
use App\Enums\KpiMeasure;
use App\Models\ClientInvoice;
use App\Models\KpiEntry;
use App\Models\KpiExportLog;
use App\Models\KpiMonth;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Support\Facades\Gate;

/**
 * Export data of a closed KPI month (S15a review §3.3, original §6): a summary sheet (person, role, per KPI fact /
 * plan / achievement / score, total score) read from the frozen snapshot, so it always reproduces the closed month,
 * and a ledger detail sheet (the month's rows). No XLSX package is installed, so each sheet is a CSV (UTF-8 with BOM,
 * so Excel opens Cyrillic and oʻ correctly). Admin + finance only. Bonus money is computed outside the CRM.
 */
class KpiExport
{
    /**
     * The KPI columns of the summary, in order.
     *
     * @var list<KpiCode>
     */
    public const SUMMARY_CODES = [KpiCode::SalesRevenue, KpiCode::NewPayingClients, KpiCode::ServiceRevenue];

    public function __construct(private KpiScoring $scoring) {}

    /**
     * One row per person (design review m2): Month, person, role, then fact / plan / achievement / score per KPI code
     * (a score only where the KPI is scored: technicians and fact-only people leave it empty, K16), the total score,
     * the company block (fact / plan / achievement, filled only on the "Menejersiz" and "Kompaniya" rows) and a Status
     * column telling payroll how to read the row. Empty cells stay empty, never 0.
     *
     * @return list<list<string|int|float|null>> header first
     *
     * @throws TransitionNotAllowed
     */
    public function summary(string $period, User $viewer): array
    {
        $month = $this->closedMonth($period, $viewer);
        $report = $this->scoring->report($month->period);
        $header = [__('kpi.export.month'), __('kpi.export.person'), __('kpi.export.role')];

        foreach (self::SUMMARY_CODES as $code) {
            foreach (['fact', 'plan', 'achievement', 'score'] as $column) {
                $header[] = $code->label().' — '.__("kpi.export.{$column}");
            }
        }

        $header[] = __('kpi.export.total');

        foreach (['fact', 'plan', 'achievement'] as $column) {
            $header[] = __('kpi.code.company_revenue').' — '.__("kpi.export.{$column}");
        }

        $header[] = __('kpi.export.status');

        // S15a-2 (spec §13.2): per measure its target (with ≥ / ≤), fact, score and status, after the v1 columns.
        foreach (KpiMeasure::cases() as $measure) {
            foreach (['target', 'fact', 'score', 'measure_status'] as $column) {
                $header[] = $measure->label().' — '.__("kpi.export.{$column}");
            }
        }

        // S15a-2 part 2: D2, the couriers' plan KPI, after the measures (fact / plan / achievement / score).
        foreach (['fact', 'plan', 'achievement', 'score'] as $column) {
            $header[] = KpiCode::CompletedDeliveries->label().' — '.__("kpi.export.{$column}");
        }

        $measureCells = count(KpiMeasure::cases()) * 4 + 4;
        $rows = [$header];
        $empty = fn (int $count): array => array_fill(0, $count, null);
        $codeCells = count(self::SUMMARY_CODES) * 4;

        foreach ($report['people'] as $person) {
            $row = [$month->period, $person['name'], implode(', ', array_map(fn (string $role): string => __("crm.roles.{$role}"), $person['roles']))];

            foreach (self::SUMMARY_CODES as $code) {
                $kpi = $person['kpis'][$code->value] ?? null;
                $isScored = ($kpi['mode'] ?? null) === 'scored';
                array_push($row, self::whole($kpi['fact'] ?? null), self::whole($kpi['plan'] ?? null), self::percent($kpi['achievement'] ?? null), $isScored ? self::percent($kpi['score'] ?? null) : null);
            }

            $row[] = self::percent($person['total']);
            // QA: from the row's own total, for every scored role (S15a-2: D2 and the measures count too).
            $missingPlan = collect($person['kpis'] ?? [])->contains(fn (array $kpi): bool => ($kpi['mode'] ?? null) === 'scored' && ($kpi['plan'] ?? null) === null);
            // S15a-2 part 4: purchase managers and admins have information-only measures and no total.
            $scoreRole = array_intersect($person['roles'] ?? [], (array) config('crm.kpi.score_roles', [])) !== [];
            $status = match (true) {
                $person['total'] !== null => 'scored',
                $missingPlan => 'no_plan',
                ! $scoreRole => 'info_only',
                default => 'no_total',
            };
            $rows[] = [...$row, ...$empty(3), __("kpi.export.status_{$status}"), ...self::measureCells($person['measures'] ?? []), ...self::planCells($person['kpis'][KpiCode::CompletedDeliveries->value] ?? null)];
        }

        $company = $report['company'];
        $rows[] = [$month->period, __('kpi.export.unassigned'), '', ...$empty($codeCells + 1), self::whole($company['unassigned']), null, null, __('kpi.export.status_company_only'), ...$empty($measureCells)];
        $rows[] = [$month->period, __('kpi.code.company_revenue'), '', ...$empty($codeCells + 1), self::whole($company['fact']), self::whole($company['plan']), self::percent($company['achievement']), __('kpi.export.status_info_only'), ...$empty($measureCells)];

        return $rows;
    }

    /**
     * Every ledger row of the month (header first).
     *
     * @return list<list<string|int|float|null>>
     *
     * @throws TransitionNotAllowed
     */
    public function ledger(string $period, User $viewer): array
    {
        $month = $this->closedMonth($period, $viewer);
        $rows = [[
            __('kpi.export.entry'), __('kpi.export.event_at'), __('kpi.export.person'), __('kpi.export.kpi'), __('kpi.export.kind'),
            __('kpi.export.amount'), __('kpi.export.amount_net'), __('kpi.export.source'), __('kpi.export.company'),
            __('kpi.export.bank_date'), __('kpi.export.reason'), __('kpi.export.trigger'), __('kpi.export.caused_by'),
            __('kpi.export.self_caused'), __('kpi.export.cause'), __('kpi.export.cause_text'), __('kpi.export.new_client'),
            __('kpi.export.payment'), __('kpi.export.invoices'),
        ]];

        $entries = KpiEntry::query()->where('period', $month->period)->orderBy('id')
            ->with(['company:id,legal_name,short_name', 'causer:id,name'])->get();
        $orders = Order::query()->whereKey($entries->where('source_type', (new Order)->getMorphClass())->pluck('source_id')->unique()->all())->pluck('number', 'id');
        $invoices = ClientInvoice::withTrashed()->whereKey($entries->where('source_type', (new ClientInvoice)->getMorphClass())->pluck('source_id')->unique()->all())->pluck('number', 'id');

        foreach ($entries as $entry) {
            $rows[] = [
                $entry->id,
                $entry->event_at?->format('Y-m-d H:i'),
                $entry->user_name ?? __('kpi.export.unassigned'),
                $entry->kpi_code->label(),
                $entry->kind->label(),
                self::whole($entry->amount),
                self::whole($entry->amount_net),
                $orders->get($entry->source_id) ?? $invoices->get($entry->source_id) ?? $entry->source_id,
                $entry->company?->short_name ?: $entry->company?->legal_name,
                $entry->bank_date?->format('Y-m-d'),
                $entry->reason->label(),
                $entry->trigger?->label(),
                $entry->causer?->name ?? ($entry->caused_by === null ? __('kpi.export.system') : null),
                $entry->self_caused ? __('kpi.export.yes') : '',
                $entry->cause->label(),
                $entry->cause_text,
                $entry->new_client ? __('kpi.export.yes') : '',
                $entry->payment_number,
                collect($entry->meta['invoices'] ?? [])->pluck('number')->filter()->implode(', '),
            ];
        }

        return $rows;
    }

    /**
     * A person's measure cells (target with ≥ / ≤, fact, score, status), in KpiMeasure order; a measure the person
     * doesn't have stays empty. The score is filled only when it counts in the total.
     *
     * @param  array<string, array<string, mixed>>  $measures
     * @return list<?string>
     */
    private static function planCells(?array $kpi): array
    {
        if ($kpi === null) {
            return [null, null, null, null];
        }

        return [self::whole($kpi['fact'] ?? null), self::whole($kpi['plan'] ?? null), self::percent($kpi['achievement'] ?? null), ($kpi['mode'] ?? null) === 'scored' ? self::percent($kpi['score'] ?? null) : null];
    }

    private static function measureCells(array $measures): array
    {
        $cells = [];

        foreach (KpiMeasure::cases() as $measure) {
            $result = $measures[$measure->value] ?? null;

            if ($result === null) {
                array_push($cells, null, null, null, null);

                continue;
            }

            // A count is a whole number; a percentage, hours or days one decimal (S15a-2 part 2).
            $number = fn (mixed $value): ?string => ($result['unit'] ?? 'pct') === 'count' ? self::whole($value) : self::percent($value);
            $target = match ($result['type']) {
                'at_least' => '≥ '.$number($result['target']),
                'not_more_than' => '≤ '.$number($result['target']),
                default => null,
            };
            $status = match (true) {
                $result['fact'] === null => 'no_items',
                $result['info_only'] => 'info_only',
                default => 'scored',
            };

            array_push($cells, $target, $number($result['fact']), $result['counts'] ? self::percent($result['score']) : null, __("kpi.export.measure_status_{$status}"));
        }

        return $cells;
    }

    /**
     * Money and counts in the export: a plain whole number, no separators (e.g. 6900000, -1900000).
     */
    public static function whole(int|float|string|null $value): ?string
    {
        return $value === null ? null : (string) (int) round((float) $value);
    }

    /**
     * Achievement, score, weight in the export: one decimal with a decimal comma (e.g. 105,8), rounded half up.
     */
    public static function percent(int|float|string|null $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 1, ',', '');
    }

    /**
     * Both sheets as CSV, logged as downloaded by $viewer (spec §9 export log).
     *
     * @return array{summary: string, ledger: string}
     *
     * @throws TransitionNotAllowed
     */
    public function files(string $period, User $viewer): array
    {
        $files = ['summary' => self::csv($this->summary($period, $viewer)), 'ledger' => self::csv($this->ledger($period, $viewer))];

        foreach (array_keys($files) as $file) {
            KpiExportLog::query()->create(['period' => $period, 'file' => $file, 'format' => 'csv', 'user_id' => $viewer->id]);
        }

        return $files;
    }

    /**
     * One sheet (summary | entries) as CSV for a download, logged as one export row (spec §9, screen 7).
     *
     * @throws TransitionNotAllowed
     */
    public function download(string $period, string $file, User $viewer): string
    {
        $csv = self::csv($file === 'summary' ? $this->summary($period, $viewer) : $this->ledger($period, $viewer));
        KpiExportLog::query()->create(['period' => $period, 'file' => $file === 'summary' ? 'summary' : 'ledger', 'format' => 'csv', 'user_id' => $viewer->id]);

        return $csv;
    }

    /**
     * One sheet as CSV text: UTF-8 with BOM, semicolon separated (spec K18: Excel in uz/ru locales), every line ending in CRLF.
     *
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\u{FEFF}");

        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (mixed $value): string => $value === null ? '' : (string) $value, $row), ';', '"', '', "\r\n");
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function closedMonth(string $period, User $viewer): KpiMonth
    {
        $month = KpiMonth::query()->where('period', $period)->first();

        if ($month === null || ! $month->isClosed()) {
            throw new TransitionNotAllowed(__('kpi.errors.export_open_month', ['period' => $period]));
        }

        Gate::forUser($viewer)->authorize('export', $month);

        return $month;
    }
}
