<?php

namespace App\Jobs;

use App\Models\DocumentStatusHistory;
use App\Models\Order;
use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * S11 Q9: when finance / admin accept an order over the credit block, the person who asked them gets a Telegram notice
 * in their language ("ORD-… accepted: <name> overrode the credit block") with an "Open order" button. Ids only;
 * nothing is sent when the requester has no Telegram or did the override themselves.
 */
class NotifyRequesterOfCreditOverride implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $orderId, public int $requestHistoryId) {}

    public function handle(BotApi $bot): void
    {
        $order = Order::with('company')->find($this->orderId);
        $request = DocumentStatusHistory::with('user')->find($this->requestHistoryId);
        $requester = $request?->user;
        $overrider = $order?->credit_override_by === null ? null : User::find($order->credit_override_by);

        if ($order === null || $requester === null || ! $requester->hasTelegram() || $requester->id === $overrider?->id) {
            return;
        }

        $locale = $requester->preferredLocale();

        try {
            NotifyPriceAgreementDecision::send($bot, $requester, __('credit.telegram.overridden', [
                'number' => e($order->number),
                'name' => e($overrider?->name ?? '—'),
                'client' => e($order->company?->displayName() ?? '—'),
            ], $locale), route('crm.orders.show', $order), __('credit.telegram.open', [], $locale));
        } catch (Throwable $exception) {
            Log::warning('Credit override notice not delivered.', ['order_id' => $order->id, 'user_id' => $requester->id, 'error' => $exception->getMessage()]);
        }
    }
}
