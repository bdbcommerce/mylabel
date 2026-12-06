<?php

namespace App\Services\OneC;

use App\Enums\GoodsReceiptStatus;
use App\Enums\OfferSource;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationStatus;
use App\Enums\SyncState;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\Refund;
use App\Models\SalesContract;
use App\Models\ServiceTicket;
use App\Models\SupplierInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One 1C status per document row (S16 Part C, user 2026-12-06), from the existing sync state columns and awaits*
 * helpers only (no new source of truth, no query of its own: the list eager-loads what the helpers read):
 * sent (with the 1C number when 1C returned one), waiting, waiting for … (client / order / delivery / parts / supplier /
 * purchase order in 1C: never a problem), problem, not sent yet (the document hasn't reached the stage that goes to
 * 1C), cancel / close in 1C by hand, or nothing (not applicable). Nothing at all while the type's endpoint is not
 * configured (the column header says "1C not connected" once instead). Never a money figure or a hidden relation.
 */
class DocumentSyncStatus
{
    /**
     * State => badge tone (the 5-colour rule).
     */
    public const TONES = [
        'sent' => 'ok', 'waiting' => 'info', 'waiting_for' => 'muted', 'problem' => 'bad', 'manual' => 'warn', 'not_sent' => 'muted',
    ];

    private const WAITS_FOR_LABELS = [
        'client_verification' => 'website.crm.sync_awaiting_client', 'client' => 'website.crm.sync_awaiting_company',
        'order' => 'deliveries.ui.sync_awaiting_order', 'delivery' => 'invoices.one_c.awaiting_delivery',
        'supplier' => 'purchasing.one_c.awaiting.supplier', 'purchase_order' => 'purchasing.one_c.awaiting.purchase_order',
    ];

    /**
     * Statuses after which a document is never pushed again (QA fix 5): a failed push there is no 1C problem any more;
     * it reads "cancel / close in 1C by hand" when 1C had it, else nothing.
     *
     * @var array<class-string<Model>, list<string>>
     */
    private const CANCELLED = [
        Order::class => ['cancelled'], Delivery::class => ['cancelled'], ClientInvoice::class => ['cancelled'], Refund::class => ['cancelled'],
        PurchaseOrder::class => ['cancelled', 'closed'], GoodsReceipt::class => ['cancelled'], SupplierInvoice::class => ['rejected'],
        ServiceTicket::class => ['cancelled'],
    ];

    /**
     * Worst first: the receipt + its expenses show the worst of them.
     */
    private const RANK = ['problem' => 0, 'manual' => 1, 'waiting_for' => 2, 'waiting' => 3, 'not_sent' => 4, 'sent' => 5];

    /**
     * The 1C type a document class goes with.
     *
     * @var array<class-string<Model>, OneCSyncType>
     */
    public static function typeOf(Model|string $document): ?OneCSyncType
    {
        $class = is_string($document) ? $document : $document::class;

        return match ($class) {
            Offer::class => OneCSyncType::Offers,
            Order::class => OneCSyncType::Orders,
            SalesContract::class => OneCSyncType::SalesContracts,
            Delivery::class => OneCSyncType::Deliveries,
            ClientInvoice::class => OneCSyncType::ClientInvoices,
            Refund::class => OneCSyncType::Refunds,
            PurchaseOrder::class => OneCSyncType::PurchaseOrders,
            GoodsReceipt::class => OneCSyncType::GoodsReceipts,
            SupplierInvoice::class => OneCSyncType::SupplierInvoices,
            ServiceTicket::class => OneCSyncType::ServiceParts,
            Company::class => OneCSyncType::CompanyCreate,
            default => null,
        };
    }

    public static function connected(Model|string $document): bool
    {
        return self::typeOf($document)?->isConfigured() ?? false;
    }

    /**
     * @return array{state: string, tone: string, label: string, title: string, detail: ?string, legacy: string}|null
     */
    public static function for(Model $document): ?array
    {
        if (! self::connected($document)) {
            return null;
        }

        $status = match (true) {
            $document instanceof Company => self::company($document),
            $document instanceof GoodsReceipt => self::receipt($document),
            default => self::document($document),
        };

        return $status === null ? null : self::present(...$status);
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}|null [state, waits for, 1C number, extra title]
     */
    private static function document(Model $document): ?array
    {
        if ($document instanceof GoodsReceipt ? self::receiptNeedsManualCancel($document) : (method_exists($document, 'needsManualOneCCancel') && $document->needsManualOneCCancel())) {
            return ['manual', 'cancel', $document->getAttribute('external_1c_number'), null];
        }

        if ($document instanceof PurchaseOrder && $document->needsManualOneCClose()) {
            return ['manual', 'close', $document->external_1c_number, null];
        }

        $state = $document->getAttribute('sync_state');

        // A cancelled / rejected / closed document is never pushed again: no waiting, no problem (QA fix 5).
        if (self::cancelled($document)) {
            return null;
        }

        if (! $state instanceof SyncState) {
            // Never queued: a service ticket only goes to 1C with parts on close; a rejected / expired offer that never
            // went is not applicable.
            $closedOffer = $document instanceof Offer && in_array($document->status?->value, ['rejected', 'expired'], true);

            return $document instanceof ServiceTicket || $closedOffer ? null : ['not_sent', null, null, null];
        }

        // A website offer waits for its client (verification, or the 1C id) whether its last push failed or not (as before).
        if ($document instanceof Offer && $state !== SyncState::Synced && ($waitsFor = self::waitsFor($document)) !== null) {
            return ['waiting_for', $waitsFor, null, null];
        }

        return match ($state) {
            SyncState::Synced => ['sent', null, $document->getAttribute('external_1c_number'), null],
            SyncState::Failed => ['problem', null, null, null],
            SyncState::Pending => ($waitsFor = self::waitsFor($document)) !== null ? ['waiting_for', $waitsFor, null, null] : ['waiting', null, null, null],
        };
    }

    private static function waitsFor(Model $document): ?string
    {
        return match (true) {
            $document instanceof Offer && $document->isFromWebsite() && $document->awaitsClientVerification() => 'client_verification',
            $document instanceof Offer && $document->awaitsCompanyInOneC() => 'client',
            $document instanceof ServiceTicket && $document->awaitsCompanyInOneC() => 'client',
            $document instanceof Delivery && $document->awaitsOrderInOneC() => 'order',
            $document instanceof ClientInvoice && $document->awaitsDeliveryInOneC() => 'delivery',
            $document instanceof ClientInvoice && $document->awaitsOrderInOneC() => 'order',
            // The parts check without a query per row: a ticket gets its sync state only when it closes with parts.
            $document instanceof ClientInvoice && $document->service_ticket_id !== null && $document->serviceTicket !== null
                && $document->serviceTicket->sync_state !== null && blank($document->serviceTicket->external_1c_id) => 'parts',
            $document instanceof PurchaseOrder && $document->awaitsSupplierInOneC() => 'supplier',
            $document instanceof GoodsReceipt && $document->awaitsPurchaseOrderInOneC() => 'purchase_order',
            default => null,
        };
    }

    /**
     * A receipt and its expenses: the worst state wins; the title says how many expenses 1C has.
     *
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}|null
     */
    private static function receipt(GoodsReceipt $receipt): ?array
    {
        if ($receipt->status === GoodsReceiptStatus::Draft) {
            return ['not_sent', null, null, null];
        }

        $own = self::document($receipt);

        if ($own === null || ! $receipt->relationLoaded('expenses')) {
            return $own;
        }

        $expenses = $receipt->expenses->filter(fn (GoodsReceiptExpense $expense): bool => $expense->cancelled_at === null);
        $worst = $own;

        foreach ($expenses as $expense) {
            $state = match ($expense->sync_state) {
                SyncState::Failed => 'problem',
                SyncState::Pending => 'waiting',
                SyncState::Synced => 'sent',
                default => 'not_sent',
            };

            if (self::RANK[$state] < self::RANK[$worst[0]]) {
                $worst = [$state, null, $own[2], null];
            }
        }

        $title = $expenses->isEmpty() ? null : __('crm.sync.document_status.expenses', [
            'sent' => $expenses->filter(fn (GoodsReceiptExpense $expense): bool => $expense->sync_state === SyncState::Synced)->count(), 'total' => $expenses->count(),
        ]);

        return [$worst[0], $worst[1], $worst[2], $title];
    }

    /**
     * A company only shows while it waits to be created in 1C by its STIR (approved, STIR, not foreign, no 1C id).
     *
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}|null
     */
    private static function company(Company $company): ?array
    {
        if (filled($company->external_1c_id) || $company->is_foreign || blank($company->tax_id) || $company->registration_status !== RegistrationStatus::Approved || $company->trashed()) {
            return null;
        }

        return ['waiting', null, null, null];
    }

    private static function cancelled(Model $document): bool
    {
        $status = $document->getAttribute('status');

        return $status !== null && in_array($status instanceof \BackedEnum ? $status->value : (string) $status, self::CANCELLED[$document::class] ?? [], true);
    }

    /**
     * GoodsReceipt::needsManualOneCCancel() from the loaded expenses (no query per row).
     */
    private static function receiptNeedsManualCancel(GoodsReceipt $receipt): bool
    {
        if ($receipt->status !== GoodsReceiptStatus::Cancelled) {
            return false;
        }

        return filled($receipt->external_1c_id) || ($receipt->relationLoaded('expenses')
            ? $receipt->expenses->contains(fn (GoodsReceiptExpense $expense): bool => filled($expense->external_1c_id))
            : $receipt->needsManualOneCCancel());
    }

    /**
     * @return array{state: string, tone: string, label: string, title: string, detail: ?string, legacy: string}
     */
    private static function present(string $state, ?string $waitsFor, ?string $number, ?string $extra): array
    {
        // The labels the document pages already use where one exists, so a state reads the same everywhere.
        $label = match ($state) {
            'waiting_for' => __(self::WAITS_FOR_LABELS[$waitsFor] ?? "crm.sync.document_status.waiting_for.{$waitsFor}"),
            'manual' => __("crm.sync.document_status.manual.{$waitsFor}"),
            'sent' => __('crm.sync.document_state.synced'),
            'waiting' => __('crm.sync.document_state.pending'),
            'problem' => __('crm.sync.document_state.failed'),
            default => __("crm.sync.document_status.{$state}"),
        };

        $shown = $state === 'sent' && filled($number) ? $label.' · '.$number : $label;

        return [
            'state' => $state,
            'tone' => self::TONES[$state],
            'label' => $shown,
            // The tooltip carries everything a cut compact label may hide (the 1C number, the detail).
            'title' => trim($shown.($extra !== null ? ' · '.$extra : '')),
            // Extra detail (a receipt's "expenses n/m in 1C"): read by screen readers too, not only a tooltip.
            'detail' => $extra,
            // The data-sync-state value the lists had before (tests, styles): pending / synced / failed / awaiting_*.
            'legacy' => match ($state) {
                'sent' => 'synced', 'waiting' => 'pending', 'problem' => 'failed',
                'waiting_for' => 'awaiting_'.match ($waitsFor) {
                    'client_verification' => 'client', 'client' => 'company', default => $waitsFor
                },
                default => $state,
            },
        ];
    }

    /**
     * The "1C problem" / "1C waiting" rows (?sync=problem|waiting, the lists' own 1C chips and the health counts all use
     * this, so a count always equals what its link lists). Problem = the badge reads problem: a failed push of a
     * document still to be pushed (cancelled / rejected / closed ones excluded, QA fix 5); a receipt also when one of its
     * active expenses failed (worst state, QA fix 4). Waiting = waiting or waiting for … and not a problem.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function filter(Builder $query, string $sync): Builder
    {
        $model = $query->getModel();

        if ($model instanceof Company) {
            return $sync === 'waiting'
                ? $query->whereNull($model->qualifyColumn('external_1c_id'))->whereNotNull($model->qualifyColumn('tax_id'))->where($model->qualifyColumn('is_foreign'), false)
                    ->where($model->qualifyColumn('registration_status'), RegistrationStatus::Approved->value)
                : ($sync === 'problem' ? $query->whereRaw('1 = 0') : $query);
        }

        if (! in_array($sync, ['problem', 'waiting'], true)) {
            return $query;
        }

        $state = $model->qualifyColumn('sync_state');
        $cancelled = self::CANCELLED[$model::class] ?? [];
        $live = fn (Builder $builder) => $cancelled === [] ? $builder : $builder->whereNotIn($model->qualifyColumn('status'), $cancelled);

        if ($model instanceof GoodsReceipt) {
            $expense = fn (SyncState $expenseState) => fn (Builder $expenses) => $expenses->whereNull('cancelled_at')->where('sync_state', $expenseState->value);
            $problem = fn (Builder $builder) => $builder->where(fn (Builder $either) => $either->where($state, SyncState::Failed->value)->orWhereHas('expenses', $expense(SyncState::Failed)));
            $query->where($model->qualifyColumn('status'), GoodsReceiptStatus::Posted->value);

            return $sync === 'problem'
                ? $problem($query)
                : $query->whereNot(fn (Builder $not) => $problem($not))
                    ->where(fn (Builder $either) => $either->where($state, SyncState::Pending->value)->orWhereHas('expenses', $expense(SyncState::Pending)));
        }

        if ($model instanceof Offer) {
            // A website offer waiting for its client (verification or the 1C id) reads "waiting for …" even after a failed push.
            $awaitsClient = fn (Builder $builder) => $builder->where($model->qualifyColumn('source'), OfferSource::Website->value)
                ->whereHas('company', fn (Builder $company) => $company->whereNull('external_1c_id')->orWhere('registration_status', RegistrationStatus::Pending->value));

            return $sync === 'problem'
                ? $query->where($state, SyncState::Failed->value)->whereNot(fn (Builder $not) => $awaitsClient($not))
                : $query->where(fn (Builder $either) => $either->where($state, SyncState::Pending->value)
                    ->orWhere(fn (Builder $failed) => $awaitsClient($failed->where($state, SyncState::Failed->value))));
        }

        return $live($query)->where($state, ($sync === 'problem' ? SyncState::Failed : SyncState::Pending)->value);
    }
}
