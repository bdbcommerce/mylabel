<?php

namespace App\Services\Kpi\Measures;

use App\Enums\AttachmentKind;
use App\Models\Delivery;
use App\Services\Kpi\KpiPeriods;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The courier's completed deliveries of a month (original review §2.4): assigned to them (assigned_user_id), completed
 * (delivered / partial) with delivered_at in the month and something accepted. Shared by D1, D3, D4 and the D2 fact
 * (one query per instance and month).
 */
class CourierDeliveries
{
    /**
     * @var array<string, Collection<int, Delivery>>
     */
    private array $cache = [];

    /**
     * @return Collection<int, Delivery>
     */
    public function forPeriod(string $period): Collection
    {
        return $this->cache[$period] ??= Delivery::query()->tap(fn (Builder $query) => $query->completed())
            ->whereNotNull('assigned_user_id')
            ->where('delivered_at', '>=', KpiPeriods::start($period))->where('delivered_at', '<', KpiPeriods::end($period))
            ->whereHas('items', fn (Builder $items) => $items->where('qty_accepted', '>', 0))
            ->withCount(['attachments as photos_count' => fn (Builder $query) => $query->where('kind', AttachmentKind::SignedDeliveryNote->value)])
            ->with('company:id,legal_name,short_name')
            ->get(['id', 'number', 'company_id', 'assigned_user_id', 'planned_at', 'delivered_at', 'recipient_name', 'partial_reason_code']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(Delivery $delivery, string $result): array
    {
        return [
            'type' => $delivery->getMorphClass(), 'id' => (string) $delivery->id, 'number' => $delivery->number,
            'client' => $delivery->company?->short_name ?: $delivery->company?->legal_name,
            'date' => $delivery->planned_at?->copy()->setTimezone(config('app.timezone'))->toDateString(),
            'date2' => $delivery->delivered_at?->copy()->setTimezone(config('app.timezone'))->toDateString(),
            'result' => $result, 'value' => null,
        ];
    }
}
