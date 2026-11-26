<?php

namespace App\Services\ServiceTickets;

use App\Enums\ServiceItemKind;
use App\Enums\ServiceTicketStatus;
use App\Models\ServiceTicketItem;
use App\Models\User;
use App\Services\Documents\PurchaseOrderExpectations;
use App\Services\Documents\Quantity;
use Illuminate\Support\Collection;

/**
 * "Servis uchun qismlar" (S14 review §3, §8 default 9; spec screen 14, C19): short goods lines on open tickets, for the
 * purchase manager (read-only; ordering stays a normal PO, no PO ↔ ticket link). Open to purchase-orders.manage or
 * service-tickets.view. No prices. The badge counts products whose short qty isn't covered by open approved / sent
 * POs.
 */
class PartsWanted
{
    public function __construct(private PurchaseOrderExpectations $expectations) {}

    public static function canView(User $user): bool
    {
        return $user->can('purchase-orders.manage') || $user->can('service-tickets.view');
    }

    /**
     * One row per short line, oldest first.
     *
     * @return Collection<int, array{product_id: int, sku: ?string, name: string, unit: string, qty: float, ticket_id: string, ticket_number: string, short_since: mixed}>
     */
    public function rows(): Collection
    {
        return ServiceTicketItem::query()
            ->join('service_tickets', 'service_tickets.id', '=', 'service_ticket_items.service_ticket_id')
            ->where('service_ticket_items.kind', ServiceItemKind::Part->value)
            ->whereNotNull('service_ticket_items.short_since')
            ->whereNotNull('service_ticket_items.product_id')
            ->whereIn('service_tickets.status', array_map(fn (ServiceTicketStatus $status): string => $status->value, ServiceTicketStatus::open()))
            ->whereNull('service_tickets.deleted_at')
            ->orderBy('service_ticket_items.short_since')
            ->get([
                'service_ticket_items.product_id', 'service_ticket_items.sku', 'service_ticket_items.name', 'service_ticket_items.unit',
                'service_ticket_items.qty', 'service_ticket_items.short_since', 'service_tickets.id as ticket_id', 'service_tickets.number as ticket_number',
            ])
            ->map(fn (ServiceTicketItem $item): array => [
                'product_id' => (int) $item->product_id,
                'sku' => $item->sku,
                'name' => (string) $item->name,
                'unit' => (string) $item->unit,
                'qty' => (float) $item->qty,
                'ticket_id' => (string) $item->getAttribute('ticket_id'),
                'ticket_number' => (string) $item->getAttribute('ticket_number'),
                'short_since' => $item->short_since,
            ]);
    }

    /**
     * Products whose wanted qty on open tickets is more than the open approved / sent POs bring.
     */
    public function uncoveredCount(): int
    {
        $wanted = [];

        foreach ($this->rows() as $row) {
            $wanted[$row['product_id']] = ($wanted[$row['product_id']] ?? 0) + Quantity::milli($row['qty']);
        }

        $expected = $this->expectations->totals(array_keys($wanted));

        return count(array_filter($wanted, fn (int $milli, int $productId): bool => Quantity::milli($expected[$productId] ?? 0) < $milli, ARRAY_FILTER_USE_BOTH));
    }
}
