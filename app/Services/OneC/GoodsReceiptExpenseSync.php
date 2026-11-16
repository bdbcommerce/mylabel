<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushGoodsReceiptExpenseToOneC;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptExpenseAllocation;
use App\Models\IntegrationLog;
use App\Services\OneC\Handlers\OutboundPusher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Receipt expenses → 1C (S12 addendum §6): each approved expense is its own 1C document ("Поступление доп. расходов"),
 * sent once after its receipt is in 1C, key goods_receipt_expense:{id}, never updated; cancel never sent. Waits
 * ("Waiting for the receipt in 1C" / "Waiting for the provider in 1C", never flagged) for the receipt's 1C id and for
 * a CRM provider company's 1C id (the push runs create-by-STIR first; a foreign provider needs a manual link). A free
 * text provider goes as a name. The provider wait holds only this expense, never the receipt. "1C problem" from the
 * FIRST failure, back-off like receipts. Not configured: expenses quietly stay waiting.
 */
class GoodsReceiptExpenseSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        $endpoint = (array) config('one_c.endpoints.goods_receipt_expenses', []);

        return OneCClient::isConfigured() && filled($endpoint['method'] ?? null) && filled($endpoint['path'] ?? null);
    }

    /**
     * @return Builder<GoodsReceiptExpense>
     */
    public static function dueQuery(): Builder
    {
        return GoodsReceiptExpense::query()
            ->whereNull('cancelled_at')
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    public static function retryAllNow(): int
    {
        return GoodsReceiptExpense::query()->whereNull('cancelled_at')
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * The receipt was just approved (inside its transaction): its expenses wait for it in 1C.
     */
    public function markApproved(GoodsReceiptExpense $expense): void
    {
        $expense->forceFill(['sync_state' => SyncState::Pending, 'sync_attempts' => 0, 'sync_next_attempt_at' => now()])->save();
    }

    /**
     * The receipt now has its 1C id: its waiting expenses are due right away.
     */
    public function receiptReady(string $receiptId): void
    {
        $this->due(GoodsReceiptExpense::query()->where('goods_receipt_id', $receiptId));
    }

    /**
     * A provider company now has its 1C id: its waiting expenses are due right away.
     */
    public function companyReady(int $companyId): void
    {
        $this->due(GoodsReceiptExpense::query()->where('provider_company_id', $companyId));
    }

    /**
     * Send the expense. Returns 'created' | 'skipped' (nothing to do, or still waiting).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(int $expenseId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $expense = GoodsReceiptExpense::query()->with(['goodsReceipt', 'provider', 'allocations.goodsReceiptItem.product'])->find($expenseId);

        if ($expense === null || ! self::isConfigured() || $expense->cancelled_at !== null || $expense->sync_state === null
            || $expense->sync_state === SyncState::Synced || filled($expense->external_1c_id) || ! $expense->goodsReceipt?->isPosted()) {
            return 'skipped';
        }

        if (blank($expense->goodsReceipt->external_1c_id)) {
            $this->markWaiting($expense);

            return 'skipped';
        }

        if ($expense->provider !== null && blank($expense->provider->external_1c_id)) {
            $this->createProviderFirst($expense, $trigger);

            if (blank($expense->provider->external_1c_id)) {
                $this->markWaiting($expense);

                return 'skipped';
            }
        }

        $endpoint = (array) config('one_c.endpoints.goods_receipt_expenses', []);
        $key = "goods_receipt_expense:{$expense->id}";
        $payload = self::payload($expense, $endpoint);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'goods_receipt_expenses.push',
            'entity_type' => $expense->getMorphClass(),
            'entity_id' => (string) $expense->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'receipt' => $expense->goodsReceipt->number],
            'error' => null,
            'http_status' => null,
        ])->save();

        try {
            $header = config('one_c.idempotency_header');
            $response = $this->client->send((string) $endpoint['method'], (string) $endpoint['path'], (array) ($endpoint['query'] ?? []), $payload, filled($header) ? [(string) $header => $key] : []);
            $newId = data_get($response, $endpoint['response_id_path'] ?? 'id');

            if (blank($newId) || ! is_scalar($newId)) {
                throw new OneCException(__('crm.sync.errors.no_id_returned'), 422);
            }

            $number = data_get($response, $endpoint['response_number_path'] ?? 'number');
        } catch (OneCException $exception) {
            $this->markFailed($expense);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        GoodsReceiptExpense::query()->whereKey($expense->id)->toBase()->update([
            'external_1c_id' => (string) $newId,
            'external_1c_number' => filled($number) && is_scalar($number) ? (string) $number : null,
            'sync_state' => SyncState::Synced->value,
            'synced_at' => now(),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);
        $log->update(['status' => IntegrationLogStatus::Success, 'response' => ['external_1c_id' => (string) $newId], 'records_created' => 1, 'finished_at' => now()]);

        return 'created';
    }

    /**
     * The expense as sent to 1C (addendum §6 table): receipt, type (+ 1C expense item), provider, amount with VAT,
     * document no. + date, the method and our split per receipt line (net). Renamed through fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(GoodsReceiptExpense $expense, array $endpoint): array
    {
        $receipt = $expense->goodsReceipt;

        $header = [
            'id' => (string) $expense->id,
            'goods_receipt_external_id' => $receipt?->external_1c_id,
            'goods_receipt_number' => $receipt?->number,
            'goods_receipt_1c_number' => $receipt?->external_1c_number,
            'type' => $expense->type->value,
            'type_text' => $expense->type_text,
            'expense_item' => data_get($endpoint, 'expense_items.'.$expense->type->value),
            'provider_external_id' => $expense->provider?->external_1c_id,
            'provider_tax_id' => $expense->provider?->tax_id,
            'provider_name' => $expense->providerLabel(),
            'amount' => (float) $expense->amount,
            'vat_rate' => (float) $expense->vat_rate,
            'vat_amount' => (float) $expense->vat_amount,
            'currency' => 'UZS',
            'document_number' => $expense->document_number,
            'document_date' => $expense->document_date?->format('Y-m-d'),
            'allocation_method' => $expense->allocation_method->value,
        ];

        $lines = $expense->allocations
            ->map(fn (GoodsReceiptExpenseAllocation $allocation): array => OutboundPusher::mapOut([
                'goods_receipt_line_no' => (int) $allocation->goodsReceiptItem?->line_no,
                'product_external_id' => $allocation->goodsReceiptItem?->product?->external_1c_id,
                'basis' => (float) $allocation->basis,
                'amount_net' => (float) $allocation->net_amount,
            ], (array) ($endpoint['line_fields'] ?? [])))
            ->values()->all();

        $mapped = OutboundPusher::mapOut($header, (array) ($endpoint['fields'] ?? []));
        $mapped[$endpoint['lines_key'] ?? 'lines'] = $lines;

        return $mapped;
    }

    /**
     * @param  Builder<GoodsReceiptExpense>  $query
     */
    private function due(Builder $query): void
    {
        $ids = $query->whereNull('cancelled_at')->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        GoodsReceiptExpense::whereKey($ids)->toBase()->update(['sync_attempts' => 0, 'sync_next_attempt_at' => now()]);

        if (self::isConfigured()) {
            $ids->each(fn (int $id) => PushGoodsReceiptExpenseToOneC::dispatch($id)->afterCommit());
        }
    }

    private function createProviderFirst(GoodsReceiptExpense $expense, SyncTrigger $trigger): void
    {
        $provider = $expense->provider;

        if ($provider === null || blank($provider->tax_id) || $provider->is_foreign || ! OneCSyncType::CompanyCreate->isConfigured()) {
            return;
        }

        app(SyncRunner::class)->run(OneCSyncType::CompanyCreate, $trigger, null, (string) $provider->id);
        $provider->refresh();
    }

    private function markWaiting(GoodsReceiptExpense $expense): void
    {
        GoodsReceiptExpense::query()->whereKey($expense->id)->toBase()->update([
            'sync_attempts' => DB::raw('sync_attempts + 1'),
            'sync_next_attempt_at' => now()->addMinutes(GoodsReceiptSync::delay((int) $expense->sync_attempts + 1)),
        ]);
    }

    private function markFailed(GoodsReceiptExpense $expense): void
    {
        $attempts = (int) GoodsReceiptExpense::query()->whereKey($expense->id)->value('sync_attempts') + 1;

        GoodsReceiptExpense::query()->whereKey($expense->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(GoodsReceiptSync::delay($attempts)),
            'sync_state' => SyncState::Failed->value,
        ]);
    }
}
