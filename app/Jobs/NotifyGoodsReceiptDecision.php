<?php

namespace App\Jobs;

use App\Models\GoodsReceipt;
use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the person who submitted a goods receipt that an admin approved it or returned it with a comment (S12
 * addendum §1), in their language. Ids only (the submitter is passed because a return clears submitted_by); nobody is
 * told without Telegram. A failure never touches the receipt.
 */
class NotifyGoodsReceiptDecision implements ShouldQueue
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
    public function __construct(public string $receiptId, public int $submitterId, public string $decision, public ?string $comment = null) {}

    public function handle(BotApi $bot): void
    {
        $receipt = GoodsReceipt::with(['purchaseOrder', 'company' => fn ($query) => $query->withTrashed()])->find($this->receiptId);
        $recipient = User::query()->find($this->submitterId);

        if ($receipt === null || $recipient === null || ! $recipient->hasTelegram()) {
            return;
        }

        $locale = $recipient->preferredLocale();
        $text = __('goods_receipts.telegram.'.$this->decision, [
            'number' => e($receipt->number),
            'po' => e($receipt->purchaseOrder?->number ?? '—'),
            'supplier' => e($receipt->company?->displayName() ?? '—'),
            'comment' => e((string) $this->comment),
        ], $locale);

        self::send($bot, $recipient, $text, $receipt, __('goods_receipts.telegram.open', [], $locale));
    }

    /**
     * Send with an "Open" button once the receipt page exists and its link is https.
     */
    public static function send(BotApi $bot, User $recipient, string $text, GoodsReceipt $receipt, string $button): void
    {
        $url = NotifyAdminsOfGoodsReceiptApproval::pageUrl($receipt);
        $markup = $url !== null && str_starts_with($url, 'https://') ? ['inline_keyboard' => [[['text' => $button, 'url' => $url]]]] : [];

        try {
            $bot->sendMessage((int) $recipient->telegram_chat_id, $text, $markup);
        } catch (RequestException $exception) {
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Goods receipt notice not delivered: Telegram refused the chat.', ['user_id' => $recipient->id, 'status' => $exception->response->status()]);

                return;
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Goods receipt notice failed after retries.', ['goods_receipt_id' => $this->receiptId, 'error' => $exception?->getMessage()]);
    }
}
