<?php

namespace App\Services\Kpi;

use App\Enums\KpiCode;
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
     * @return list<list<string|int|float|null>> header first
     *
     * @throws TransitionNotAllowed
     */
    public function summary(string $period, User $viewer): array
    {
        $month = $this->closedMonth($period, $viewer);
        $report = $this->scoring->report($month->period);
        $header = [__('kpi.export.person'), __('kpi.export.role')];

        foreach (self::SUMMARY_CODES as $code) {
            foreach (['fact', 'plan', 'achievement', 'score'] as $column) {
                $header[] = $code->label().' — '.__("kpi.export.{$column}");
            }
        }

        $header[] = __('kpi.export.total');
        $rows = [$header];

        foreach ($report['people'] as $person) {
            $row = [$person['name'], implode(', ', array_map(fn (string $role): string => __("crm.roles.{$role}"), $person['roles']))];

            foreach (self::SUMMARY_CODES as $code) {
                $kpi = $person['kpis'][$code->value] ?? null;
                array_push($row, self::whole($kpi['fact'] ?? null), self::whole($kpi['plan'] ?? null), self::percent($kpi['achievement'] ?? null), self::percent($kpi['score'] ?? null));
            }

            $row[] = self::percent($person['total']);
            $rows[] = $row;
        }

        $company = $report['company'];
        $rows[] = [__('kpi.export.unassigned'), '', self::whole($company['unassigned']), ...array_fill(0, count(self::SUMMARY_CODES) * 4 - 1, null), null];
        $rows[] = [__('kpi.code.company_revenue'), '', self::whole($company['fact']), self::whole($company['plan']), self::percent($company['achievement']), ...array_fill(0, count(self::SUMMARY_CODES) * 4 - 3, null), null];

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
