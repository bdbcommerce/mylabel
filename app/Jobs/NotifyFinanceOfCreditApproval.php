<?php

namespace App\Jobs;

use App\Models\DocumentStatusHistory;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Ask finance to approve" (S11 Part C, spec §3.10, Q10): tells finance and admins with Telegram, each in their own
 * language, that a blocked order waits: order, client, order total, exposure against the limit, up to 3 overdue
 * invoices ("and N more"), who asked and their comment, with an "Open order" button. Carries ids only; the numbers come
 * from the request's history row (what the requester saw). A failed delivery is logged, never retried.
 */
class NotifyFinanceOfCreditApproval implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $orderId, public int $historyId) {}

    public function handle(BotApi $bot): void
    {
        $order = Order::with('company')->find($this->orderId);
        $entry = DocumentStatusHistory::with('user:id,name')->find($this->historyId);

        if ($order === null || $entry === null) {
            return;
        }

        foreach (self::recipients() as $recipient) {
            $locale = $recipient->preferredLocale();

            try {
                NotifyPriceAgreementDecision::send($bot, $recipient, self::text($order, $entry, $locale), route('crm.orders.show', $order), __('credit.telegram.open', [], $locale));
            } catch (Throwable $exception) {
                Log::warning('Credit approval notice not delivered.', ['order_id' => $order->id, 'user_id' => $recipient->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    public static function text(Order $order, DocumentStatusHistory $entry, string $locale): string
    {
        $meta = (array) $entry->meta;
        $money = fn (mixed $amount): string => OfferDocument::money((float) $amount);
        $overdue = collect($meta['overdue'] ?? []);
        $lines = [
            '<b>'.__('credit.telegram.title', [], $locale).'</b>',
            __('credit.telegram.order', ['number' => e($order->number)], $locale),
            __('credit.telegram.client', ['name' => e($order->company?->legal_name ?? '—')], $locale),
            __('credit.telegram.total', ['amount' => $money($order->total)], $locale),
            $meta['limit'] === null
                ? __('credit.telegram.exposure_no_limit', ['amount' => $money($meta['exposure'] ?? 0)], $locale)
                : __(($meta['over_by'] ?? null) ? 'credit.telegram.exposure_over' : 'credit.telegram.exposure', ['amount' => $money($meta['exposure'] ?? 0), 'limit' => $money($meta['limit']), 'over' => $money($meta['over_by'] ?? 0)], $locale),
        ];

        if ($overdue->isNotEmpty()) {
            $shown = $overdue->take(3)->map(fn (array $row): string => __('credit.telegram.overdue_item', ['number' => e($row['number']), 'amount' => $money($row['amount']), 'days' => $row['days']], $locale))->implode('; ');
            $more = $overdue->count() > 3 ? ' '.__('credit.telegram.more', ['count' => $overdue->count() - 3], $locale) : '';
            $lines[] = __('credit.telegram.overdue', ['list' => $shown.$more], $locale);
        }

        $lines[] = __('credit.telegram.requested_by', ['name' => e($entry->user?->name ?? '—')], $locale);

        if (filled($entry->comment)) {
            $lines[] = __('credit.telegram.comment', ['text' => e($entry->comment)], $locale);
        }

        return implode("\n", $lines);
    }

    /**
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        return User::role(['finance', 'admin'])->whereNotNull('telegram_chat_id')->orderBy('id')->get();
    }
}
