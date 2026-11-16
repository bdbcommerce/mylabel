<?php

namespace App\Jobs;

use App\Models\GoodsReceipt;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * A goods receipt waits for approval (S12 addendum §1): everyone who approves receipts (admins) with Telegram, except
 * the submitter, is told in their own language: receipt, PO, supplier, accepted / rejected qty, who counted it. No
 * money. Ids only; skipped when it no longer waits. A failed delivery is logged, never retried.
 */
class NotifyAdminsOfGoodsReceiptApproval implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $receiptId) {}

    public function handle(BotApi $bot): void
    {
        $receipt = GoodsReceipt::with(['purchaseOrder', 'company' => fn ($query) => $query->withTrashed(), 'submitter:id,name', 'items'])->find($this->receiptId);

        if ($receipt === null || ! $receipt->isWaiting()) {
            return;
        }

        foreach (self::recipients($receipt) as $recipient) {
            $locale = $recipient->preferredLocale();
            $text = implode("\n", [
                '<b>'.__('goods_receipts.telegram.approval_title', [], $locale).'</b>',
                __('goods_receipts.telegram.number', ['number' => e($receipt->number), 'po' => e($receipt->purchaseOrder?->number ?? '—')], $locale),
                __('goods_receipts.telegram.supplier', ['name' => e($receipt->company?->displayName() ?? '—')], $locale),
                __('goods_receipts.telegram.counts', [
                    'accepted' => OfferDocument::quantity((float) $receipt->items->sum('qty_received')),
                    'rejected' => OfferDocument::quantity((float) $receipt->items->sum('qty_rejected')),
                ], $locale),
                __('goods_receipts.telegram.submitted_by', ['name' => e($receipt->submitter?->name ?? '—')], $locale),
            ]);

            try {
                NotifyGoodsReceiptDecision::send($bot, $recipient, $text, $receipt, __('goods_receipts.telegram.open', [], $locale));
            } catch (Throwable $exception) {
                Log::warning('Goods receipt approval notice not delivered.', ['goods_receipt_id' => $receipt->id, 'user_id' => $recipient->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    public static function recipients(GoodsReceipt $receipt): Collection
    {
        return User::permission('goods-receipts.approve')->whereNotNull('telegram_chat_id')
            ->when($receipt->submitted_by !== null, fn ($query) => $query->whereKeyNot($receipt->submitted_by))
            ->get()->values();
    }

    /**
     * The receipt page link, or null while the screens aren't built (S12 part C).
     */
    public static function pageUrl(GoodsReceipt $receipt): ?string
    {
        return Route::has('crm.goods-receipts.show') ? route('crm.goods-receipts.show', $receipt) : null;
    }
}
