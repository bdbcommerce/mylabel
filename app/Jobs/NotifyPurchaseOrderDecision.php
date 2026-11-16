<?php

namespace App\Jobs;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells a purchase order's submitter in Telegram that an admin approved it or returned it with a comment (S12 G14),
 * in their language. Ids only; nobody is told when the submitter has no Telegram (the CRM history is the record).
 * A failure never touches the PO.
 */
class NotifyPurchaseOrderDecision implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    /**
     * @param  string  $decision  approved | returned
     */
    public function __construct(public string $purchaseOrderId, public string $decision, public ?string $comment = null) {}

    public function handle(BotApi $bot): void
    {
        $purchaseOrder = PurchaseOrder::with(['company' => fn ($query) => $query->withTrashed(), 'submitter', 'approver:id,name'])->find($this->purchaseOrderId);
        $recipient = $purchaseOrder?->submitter;

        if ($purchaseOrder === null || $recipient === null || ! $recipient->hasTelegram()) {
            return;
        }

        $locale = $recipient->preferredLocale();
        $text = __('purchase_orders.telegram.'.$this->decision, [
            'number' => e($purchaseOrder->number),
            'supplier' => e($purchaseOrder->company?->displayName() ?? '—'),
            'name' => e($purchaseOrder->approver?->name ?? '—'),
            'comment' => e((string) $this->comment),
        ], $locale);

        self::send($bot, $recipient, $text, $purchaseOrder, __('purchase_orders.telegram.open', [], $locale));
    }

    /**
     * Send with an "Open" button when the PO page exists and its link is https (Telegram refuses other button URLs).
     */
    public static function send(BotApi $bot, User $recipient, string $text, PurchaseOrder $purchaseOrder, string $button): void
    {
        $url = NotifyAdminsOfPurchaseOrderApproval::pageUrl($purchaseOrder);
        $markup = $url !== null && str_starts_with($url, 'https://') ? ['inline_keyboard' => [[['text' => $button, 'url' => $url]]]] : [];

        try {
            $bot->sendMessage((int) $recipient->telegram_chat_id, $text, $markup);
        } catch (RequestException $exception) {
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Purchase order notice not delivered: Telegram refused the chat.', ['user_id' => $recipient->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Purchase order notice failed after retries.', ['purchase_order_id' => $this->purchaseOrderId, 'error' => $exception?->getMessage()]);
    }
}
