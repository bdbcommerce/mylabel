<?php

namespace App\Jobs;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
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
 * A purchase order waits for approval (S12 G14): every admin with Telegram except the submitter is told, in their own
 * language: number, supplier, total incl. VAT, who submitted it, with an "Open" button once the PO page exists.
 * Ids only; skipped when the PO is no longer waiting. A failed delivery is logged, never retried.
 */
class NotifyAdminsOfPurchaseOrderApproval implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $purchaseOrderId) {}

    public function handle(BotApi $bot): void
    {
        $purchaseOrder = PurchaseOrder::with(['company' => fn ($query) => $query->withTrashed(), 'submitter:id,name'])->find($this->purchaseOrderId);

        if ($purchaseOrder === null || $purchaseOrder->status !== PurchaseOrderStatus::PendingApproval) {
            return;
        }

        foreach (self::recipients($purchaseOrder) as $recipient) {
            $locale = $recipient->preferredLocale();
            $text = implode("\n", [
                '<b>'.__('purchase_orders.telegram.approval_title', [], $locale).'</b>',
                __('purchase_orders.telegram.number', ['number' => e($purchaseOrder->number)], $locale),
                __('purchase_orders.telegram.supplier', ['name' => e($purchaseOrder->company?->displayName() ?? '—')], $locale),
                __('purchase_orders.telegram.total', ['amount' => OfferDocument::money((float) $purchaseOrder->total)], $locale),
                __('purchase_orders.telegram.submitted_by', ['name' => e($purchaseOrder->submitter?->name ?? '—')], $locale),
            ]);

            try {
                NotifyPurchaseOrderDecision::send($bot, $recipient, $text, $purchaseOrder, __('purchase_orders.telegram.open', [], $locale));
            } catch (Throwable $exception) {
                Log::warning('Purchase order approval notice not delivered.', ['purchase_order_id' => $purchaseOrder->id, 'user_id' => $recipient->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * Admins with Telegram, the submitter left out (they know).
     *
     * @return Collection<int, User>
     */
    public static function recipients(PurchaseOrder $purchaseOrder): Collection
    {
        return User::role('admin')->whereNotNull('telegram_chat_id')
            ->when($purchaseOrder->submitted_by !== null, fn ($query) => $query->whereKeyNot($purchaseOrder->submitted_by))
            ->get()
            ->filter(fn (User $user): bool => $user->hasTelegram())
            ->values();
    }

    /**
     * The PO page link, or null while the screens aren't built (S12 part C).
     */
    public static function pageUrl(PurchaseOrder $purchaseOrder): ?string
    {
        return Route::has('crm.purchase-orders.show') ? route('crm.purchase-orders.show', $purchaseOrder) : null;
    }
}
