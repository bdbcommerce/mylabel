<?php

namespace App\Jobs;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells a courier in Telegram that a delivery was assigned to them (S10 F20), in their language: number, planned
 * date, client, address. Ids only; skipped when the delivery is no longer pending or no longer theirs, or the
 * courier has no Telegram. No prices. A failure never touches the delivery.
 */
class NotifyCourierOfDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(public string $deliveryId, public int $courierId) {}

    public function handle(BotApi $bot): void
    {
        $delivery = Delivery::with('company')->find($this->deliveryId);
        $courier = User::find($this->courierId);

        if ($delivery === null || $courier === null || ! $courier->hasTelegram()
            || $delivery->status !== DeliveryStatus::Pending || $delivery->assigned_user_id !== $courier->id) {
            return;
        }

        $locale = $courier->preferredLocale();
        $text = __('deliveries.telegram.assigned', [
            'number' => e($delivery->number),
            'company' => e($delivery->company?->displayName() ?? '—'),
            'date' => $delivery->planned_at?->locale(config('crm.date_locales.'.$locale, $locale))->translatedFormat('j F, H:i') ?? __('deliveries.telegram.no_date', [], $locale),
            'address' => e($delivery->address_text ?? '—'),
        ], $locale);

        NotifyPriceAgreementDecision::send($bot, $courier, $text, route('crm.deliveries'), __('deliveries.telegram.open', [], $locale));
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Courier delivery notice failed after retries.', ['delivery_id' => $this->deliveryId, 'error' => $exception?->getMessage()]);
    }
}
