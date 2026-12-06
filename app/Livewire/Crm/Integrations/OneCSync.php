<?php

namespace App\Livewire\Crm\Integrations;

use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\RunEDocumentSync;
use App\Jobs\RunOneCSync;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\SalesContract;
use App\Models\Setting;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentSync;
use App\Services\OneC\ContractSync;
use App\Services\OneC\DeliverySync;
use App\Services\OneC\ExchangeAlerts;
use App\Services\OneC\ExchangeHealth;
use App\Services\OneC\GoodsReceiptSync;
use App\Services\OneC\InvoiceSync;
use App\Services\OneC\OfferSync;
use App\Services\OneC\OneCClient;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\OneC\RefundSync;
use App\Services\OneC\ServicePartsSync;
use App\Services\OneC\SupplierInvoiceSync;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Integrations → 1C sync (integrations.view): one line per data type with its direction, last run (Tashkent time),
 * result and counts, and "Sync now" (admin only: no integrations.manage permission exists). No on/off or interval
 * controls; the schedule lives in code (OneCSyncType::schedule()).
 */
#[Layout('layouts::crm')]
class OneCSync extends Component
{
    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('integrations.view');
    }

    /**
     * Queue a run of one data type. Returns an error for the confirm dialog, or null when queued.
     */
    public function syncNow(string $type): ?string
    {
        $this->authorize('integrations.view');
        $this->authorize('admin-only');

        $syncType = OneCSyncType::tryFrom($type);

        if ($syncType === null || ! $syncType->isConfigured()) {
            return __('crm.sync.not_configured_line');
        }

        if ($syncType === OneCSyncType::Offers) {
            OfferSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::SalesContracts) {
            ContractSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::Deliveries) {
            DeliverySync::retryAllNow();
        }

        if ($syncType === OneCSyncType::ClientInvoices) {
            InvoiceSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::Refunds) {
            RefundSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::PurchaseOrders) {
            PurchaseOrderSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::GoodsReceipts) {
            GoodsReceiptSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::SupplierInvoices) {
            SupplierInvoiceSync::retryAllNow();
        }

        if ($syncType === OneCSyncType::ServiceParts) {
            ServicePartsSync::retryAllNow();
        }

        RunOneCSync::dispatch($syncType, SyncTrigger::Manual, auth()->id());

        $this->notice = __('crm.sync.queued', ['type' => $syncType->label()]);
        unset($this->latestRuns, $this->offerCounts, $this->contractCounts);

        return null;
    }

    /**
     * Queue an e-document poll now (S13b; admin only, like the 1C lines).
     */
    public function syncEDocumentsNow(EDocumentDrivers $drivers): ?string
    {
        $this->authorize('integrations.view');
        $this->authorize('admin-only');

        if ($drivers->withCredentials() === []) {
            return __('crm.sync.not_configured_line');
        }

        RunEDocumentSync::dispatch(SyncTrigger::Manual, auth()->id());
        $this->notice = __('crm.sync.queued', ['type' => __('e_documents.sync.label')]);
        unset($this->eDocumentRun);

        return null;
    }

    /**
     * The latest e-document poll (S13b), shown as its own line under the 1C types.
     */
    #[Computed]
    public function eDocumentRun(): ?IntegrationLog
    {
        return IntegrationLog::query()
            ->where('system', IntegrationSystem::EDocuments->value)
            ->where('operation', EDocumentSync::OPERATION)
            ->with('triggeredBy:id,name')
            ->latest('id')
            ->first();
    }

    /**
     * The latest run of every data type, keyed by operation.
     *
     * @return Collection<string, IntegrationLog>
     */
    #[Computed]
    public function latestRuns(): Collection
    {
        $operations = array_map(fn (OneCSyncType $type): string => $type->displayOperation(), OneCSyncType::cases());

        return IntegrationLog::query()
            ->whereIn('id', IntegrationLog::query()
                ->selectRaw('max(id)')
                ->where('system', IntegrationSystem::OneC->value)
                ->whereIn('operation', $operations)
                ->groupBy('operation'))
            ->with('triggeredBy:id,name')
            ->get()
            ->keyBy('operation');
    }

    /**
     * Offers by 1C sync state: pending (waiting), synced, failed (sync problem).
     *
     * @return array<string, int>
     */
    #[Computed]
    public function offerCounts(): array
    {
        $counts = Offer::withTrashed()->whereNotNull('sync_state')->toBase()->selectRaw('sync_state, count(*) as total')->groupBy('sync_state')->pluck('total', 'sync_state');

        return collect(SyncState::cases())->mapWithKeys(fn (SyncState $state): array => [$state->value => (int) ($counts[$state->value] ?? 0)])->all();
    }

    /**
     * Sales contracts by 1C sync state.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function contractCounts(): array
    {
        $counts = SalesContract::query()->whereNotNull('sync_state')->toBase()->selectRaw('sync_state, count(*) as total')->groupBy('sync_state')->pluck('total', 'sync_state');

        return collect(SyncState::cases())->mapWithKeys(fn (SyncState $state): array => [$state->value => (int) ($counts[$state->value] ?? 0)])->all();
    }

    /**
     * S16 Part B: the admins' Telegram alerts on / off (settings.manage).
     */
    public function toggleAlerts(): void
    {
        $this->authorize('settings.manage');
        $setting = Setting::query()->firstOrNew(['key' => ExchangeAlerts::ENABLED]);
        $setting->value = ! ExchangeAlerts::enabled();
        $setting->updated_by = auth()->id();
        $setting->save();
    }

    /**
     * S16 Part B: put every failed job back on its queue (admins, the same gate as "Sync now").
     */
    public function retryFailedJobs(): void
    {
        $this->authorize('admin-only');
        Artisan::call('queue:retry', ['id' => ['all']]);
        Cache::forget('one_c:health_badge');
        $this->notice = __('crm.sync.health.retried');
    }

    /**
     * S16 QA: drop every failed job (admins, after a confirm): a job that can never succeed stops counting as a problem.
     */
    public function discardFailedJobs(): void
    {
        $this->authorize('admin-only');
        Artisan::call('queue:flush');
        Cache::forget('one_c:health_badge');
        $this->notice = __('crm.sync.health.discarded');
    }

    /**
     * What "Discard" would drop, for its confirm: job class short name × count, most first (from the stored payloads).
     */
    public static function failedJobSummary(): string
    {
        return DB::table('failed_jobs')->pluck('payload')
            ->map(fn (string $payload): string => class_basename((string) (json_decode($payload, true)['displayName'] ?? '?')))
            ->countBy()->sortDesc()
            ->map(fn (int $count, string $name): string => "{$name} × {$count}")
            ->implode(', ');
    }

    public function render(): View
    {
        $companyCreate = $this->latestRuns->get(OneCSyncType::CompanyCreate->operation());

        $health = app(ExchangeHealth::class)->report();

        return view('livewire.crm.integrations.one-c-sync', [
            'types' => OneCSyncType::cases(),
            // S16 Part B: health per type, cron heartbeat, queue backlog, overall status.
            'health' => $health,
            'healthByType' => collect($health['types'])->keyBy(fn (array $row): string => $row['type']->value),
            'alertsOn' => ExchangeAlerts::enabled(),
            'canManageAlerts' => auth()->user()->can('settings.manage'),
            'failedJobs' => $health['queue']['failed'] > 0 ? self::failedJobSummary() : '',
            'isConnected' => OneCClient::isConfigured(),
            'host' => parse_url((string) config('one_c.base_url'), PHP_URL_HOST),
            'canRun' => auth()->user()->can('admin-only'),
            'lastCompany' => $companyCreate?->entity_id !== null ? Company::withTrashed()->find($companyCreate->entity_id) : null,
            'eDocumentDrivers' => app(EDocumentDrivers::class),
        ])->title(__('crm.nav.sync-1c'));
    }
}
