<?php

namespace App\Services\ServiceTickets;

use App\Enums\EquipmentStatus;
use App\Enums\PriceSource;
use App\Enums\ProductKind;
use App\Enums\ReservationStatus;
use App\Enums\ServiceItemKind;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\Quantity;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\StockAvailability;
use Illuminate\Support\Collection;

/**
 * A ticket's lines (S14 Q6, review §3, C6, C21): every line is a CRM product; its kind follows the product (service =
 * labour, else a part). Prices resolve like orders (agreement > price type > base) for the ticket's client, or a
 * manual price; whole sums incl. VAT. Billable: paid tickets bill every line unless it is unticked with a reason (an
 * override); warranty / internal lines never bill. Goods lines reserve their full qty in the default warehouse on
 * save (morph service_ticket_item); a line whose product has less available than its tickets and orders hold is
 * short (short_since). A serialized part picks an in-stock unit (held while on the line). Callers hold the ticket
 * locked.
 */
class ServiceTicketLines
{
    public function __construct(private PriceResolver $prices, private StockAvailability $stock) {}

    /**
     * Replace the ticket's lines with $inputs (each: item_id?, product_id, qty, unit_price? (manual), discount_pct?,
     * is_billable?, non_billable_reason?, equipment_id?). Returns [changed, warnings, overridden].
     *
     * @param  list<array<string, mixed>>  $inputs
     * @return array{changed: bool, warnings: list<string>, overridden: bool}
     *
     * @throws TransitionNotAllowed
     */
    public function replace(ServiceTicket $ticket, array $inputs, User $actor): array
    {
        $existing = $ticket->items()->lockForUpdate()->get()->keyBy('id');
        $products = Product::withTrashed()->whereIn('id', collect($inputs)->pluck('product_id')->filter()->unique()->all())->get()->keyBy('id');
        $warnings = [];
        $overridden = false;
        $kept = [];
        $lines = [];
        $resolveRequests = [];

        foreach (array_values($inputs) as $index => $input) {
            $no = $index + 1;
            $current = isset($input['item_id']) ? $existing->get((int) $input['item_id']) : null;
            $product = $products->get((int) ($input['product_id'] ?? 0)) ?? $current?->product;

            if ($product === null) {
                throw TransitionNotAllowed::on("lines.{$index}.product_id", __('service.errors.line_product_required', ['line' => $no]));
            }

            $keepsProduct = $current !== null && (int) $current->product_id === (int) $product->id;

            if (! $keepsProduct && ! $product->isQuotable()) {
                throw TransitionNotAllowed::on("lines.{$index}.product_id", __('crm.offers.errors.product_unavailable', ['name' => $product->name]));
            }

            $qty = (float) ($input['qty'] ?? 0);

            if ($qty <= 0 || ! Quantity::fitsUnit($qty, $product->unit)) {
                throw TransitionNotAllowed::on("lines.{$index}.qty", __('service.errors.line_qty', ['line' => $no]));
            }

            $kind = ServiceItemKind::forProduct($product->kind);
            $equipmentId = filled($input['equipment_id'] ?? null) ? (int) $input['equipment_id'] : null;

            if ($equipmentId !== null && ($kind !== ServiceItemKind::Part || ! $product->is_serialized || Quantity::milli($qty) !== 1000)) {
                throw TransitionNotAllowed::on("lines.{$index}.equipment_id", __('service.errors.line_unit_needs_single_serialized', ['line' => $no]));
            }

            $manual = isset($input['unit_price']) && $input['unit_price'] !== '' && $input['unit_price'] !== null;

            if (! $manual && ! $product->isQuotable()) {
                // An archived product already on the line keeps its price (E10).
                $manual = true;
                $input['unit_price'] = (float) $current->unit_price;
                $source = $current->price_source;
            }

            if (! $manual) {
                $resolveRequests[$index] = [$product, $qty];
            }

            $lines[$index] = compact('no', 'current', 'product', 'qty', 'kind', 'equipmentId', 'manual') + ['input' => $input, 'source' => $source ?? null];
            unset($source);
        }

        $resolved = $resolveRequests === [] ? [] : $this->prices->resolveMany($ticket->company, $resolveRequests);
        $billsClient = $ticket->billing->billsClient();
        $warningPct = (float) config('crm.service.manual_price_warning_pct', 20);
        $rows = [];

        foreach ($lines as $index => $line) {
            $input = $line['input'];

            if ($line['manual']) {
                $unitPrice = DocumentTotals::wholeSum($input['unit_price']);

                if ($unitPrice < 0) {
                    throw TransitionNotAllowed::on("lines.{$index}.unit_price", __('service.errors.line_price', ['line' => $line['no']]));
                }

                $source = $line['source'] ?? PriceSource::Manual;
                // S15a-2 (addendum §7): the list price behind a manual price, else the snapshot already on the line.
                $listUnitPrice = $line['product']->isQuotable()
                    ? $this->prices->resolveMany($ticket->company, [[$line['product'], $line['qty']]])[0]->unitPrice
                    : ($line['current']?->list_unit_price !== null ? (float) $line['current']->list_unit_price : null);

                if ($source === PriceSource::Manual && $line['product']->isQuotable()) {
                    $reference = (float) $listUnitPrice;

                    if ($reference > 0 && $unitPrice < $reference * (100 - $warningPct) / 100) {
                        $warnings[] = __('service.warnings.manual_price_low', ['line' => $line['no'], 'pct' => (int) $warningPct]);
                    }
                }
            } else {
                $unitPrice = $resolved[$index]->unitPrice;
                $source = $resolved[$index]->source;
                $listUnitPrice = $unitPrice;
            }

            $billable = $billsClient && (bool) ($input['is_billable'] ?? true);
            $reason = null;

            if ($billsClient && ! $billable) {
                $reason = filled($input['non_billable_reason'] ?? null) ? mb_substr(trim((string) $input['non_billable_reason']), 0, 1000) : null;

                if ($reason === null) {
                    throw TransitionNotAllowed::on("lines.{$index}.non_billable_reason", __('service.errors.non_billable_reason', ['line' => $line['no']]));
                }

                $overridden = $overridden || $line['current'] === null || $line['current']->is_billable || $line['current']->non_billable_reason !== $reason;
            }

            $discount = min(100.0, max(0.0, (float) ($input['discount_pct'] ?? $line['current']?->discount_pct ?? 0)));
            $vatRate = $line['current'] !== null && (int) $line['current']->product_id === (int) $line['product']->id ? (float) $line['current']->vat_rate : (float) $line['product']->vat_rate;

            $rows[$index] = [
                'item' => $line['current'],
                'values' => [
                    'line_no' => $line['no'],
                    'kind' => $line['kind'],
                    'product_id' => $line['product']->id,
                    'sku' => $line['product']->sku,
                    'name' => $line['product']->name,
                    'unit' => $line['product']->unit,
                    'qty' => $line['qty'],
                    'unit_price' => $unitPrice,
                    'list_unit_price' => $listUnitPrice,
                    'discount_pct' => $discount,
                    'price_source' => $source,
                    'vat_rate' => $vatRate,
                    'is_billable' => $billable,
                    'non_billable_reason' => $reason,
                    'equipment_id' => $line['equipmentId'],
                    ...DocumentTotals::line($line['qty'], $unitPrice, $discount, $vatRate),
                ],
            ];
        }

        $changed = $this->write($ticket, $existing, $rows, $actor);
        $warnings = [...$warnings, ...$this->reserve($ticket, $actor)];
        $this->refreshTotals($ticket);

        return ['changed' => $changed, 'warnings' => array_values(array_unique($warnings)), 'overridden' => $overridden];
    }

    /**
     * Bring every goods line's active reservation to its qty (C21: on save) and set or clear short_since. Returns the
     * "short" warnings. Labour lines hold nothing.
     *
     * @return list<string>
     */
    public function reserve(ServiceTicket $ticket, ?User $actor): array
    {
        $items = $ticket->items()->with('product')->get();
        $warehouseId = $this->stock->defaultWarehouseId();

        foreach ($items as $item) {
            $wanted = $item->isGoods() ? Quantity::milli($item->qty) : 0;
            $this->setReserved($item, $wanted, $warehouseId, $actor);
        }

        return $this->refreshShortness($ticket);
    }

    /**
     * Re-check which goods lines are short (available after every active reservation < 0 for their product).
     *
     * @return list<string> one warning per short line
     */
    public function refreshShortness(ServiceTicket $ticket): array
    {
        $items = $ticket->items()->get();
        $goods = $items->filter(fn (ServiceTicketItem $item): bool => $item->isGoods() && $item->product_id !== null);
        $available = $this->stock->forProducts($goods->pluck('product_id')->unique()->values()->all());
        $warnings = [];

        foreach ($items as $item) {
            $short = $item->isGoods() && $item->product_id !== null && ($available[$item->product_id] ?? 0) < 0;

            if ($short && $item->short_since === null) {
                $item->forceFill(['short_since' => now()])->save();
            } elseif (! $short && $item->short_since !== null) {
                $item->forceFill(['short_since' => null])->save();
            }

            if ($short) {
                $warnings[] = __('service.warnings.line_short', ['line' => $item->line_no, 'name' => $item->name]);
            }
        }

        return $warnings;
    }

    public function hasShortLines(ServiceTicket $ticket): bool
    {
        return $ticket->items()->whereNotNull('short_since')->exists();
    }

    /**
     * Release every active reservation of the ticket's lines and free the units picked on them.
     */
    public function releaseAll(ServiceTicket $ticket): void
    {
        foreach ($ticket->items()->get() as $item) {
            $item->activeReservations()->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);
            $this->freeUnit($item->equipment_id);
            $item->forceFill(['short_since' => null])->save();
        }
    }

    /**
     * Close: every goods line's active reservation is consumed (the parts left our stock); written_off_at set.
     */
    public function consumeAll(ServiceTicket $ticket): void
    {
        foreach ($ticket->items()->get() as $item) {
            if (! $item->isGoods()) {
                continue;
            }

            $item->activeReservations()->update(['status' => ReservationStatus::Consumed, 'updated_at' => now()]);
            $item->forceFill(['written_off_at' => now(), 'short_since' => null])->save();
        }
    }

    /**
     * Remove every line (client refusal, review §4).
     */
    public function removeAll(ServiceTicket $ticket): void
    {
        $this->releaseAll($ticket);
        $ticket->items()->delete();
        $this->refreshTotals($ticket);
    }

    /**
     * Add one line (the diagnosis fee). The fee is billable.
     */
    public function addLine(ServiceTicket $ticket, Product $product, float $qty): ServiceTicketItem
    {
        $price = $this->prices->resolveMany($ticket->company, [[$product, $qty]])[0];

        $item = $ticket->items()->create([
            'line_no' => (int) $ticket->items()->max('line_no') + 1,
            'kind' => ServiceItemKind::forProduct($product->kind),
            'product_id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'unit' => $product->unit,
            'qty' => $qty,
            'unit_price' => $price->unitPrice,
            'list_unit_price' => $price->unitPrice,
            'price_source' => $price->source,
            'vat_rate' => (float) $product->vat_rate,
            'is_billable' => $ticket->billing->billsClient(),
            ...DocumentTotals::line($qty, $price->unitPrice, 0, (float) $product->vat_rate),
        ]);
        $this->refreshTotals($ticket);

        return $item;
    }

    /**
     * Header totals = the billable lines (what the client pays; warranty / internal tickets show 0).
     */
    public function refreshTotals(ServiceTicket $ticket): void
    {
        $ticket->forceFill(DocumentTotals::header($ticket->items()->where('is_billable', true)->get()))->save();
    }

    /**
     * Make every line billable (switch to paid) or not (switch to warranty / internal), then recompute the totals.
     */
    public function setBillable(ServiceTicket $ticket, bool $billable): void
    {
        $ticket->items()->update(['is_billable' => $billable, 'non_billable_reason' => null]);
        $this->refreshTotals($ticket);
    }

    /**
     * @param  Collection<int, ServiceTicketItem>  $existing
     * @param  array<int, array{item: ?ServiceTicketItem, values: array<string, mixed>}>  $rows
     */
    private function write(ServiceTicket $ticket, Collection $existing, array $rows, User $actor): bool
    {
        $keep = collect($rows)->pluck('item')->filter()->map(fn (ServiceTicketItem $item): int => $item->id)->all();
        $changed = false;

        foreach ($existing as $item) {
            if (! in_array($item->id, $keep, true)) {
                $item->activeReservations()->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);
                $this->freeUnit($item->equipment_id);
                $item->delete();
                $changed = true;
            }
        }

        foreach ($rows as $row) {
            $values = $row['values'];
            $item = $row['item'];

            if ($values['equipment_id'] !== null && (int) $item?->equipment_id !== (int) $values['equipment_id']) {
                $this->pickUnit((int) $values['equipment_id'], (int) $values['product_id'], $ticket);
            }

            if ($item !== null && $item->equipment_id !== null && (int) $item->equipment_id !== (int) $values['equipment_id']) {
                $this->freeUnit($item->equipment_id);
            }

            if ($item === null) {
                $ticket->items()->create($values);
                $changed = true;

                continue;
            }

            if ((int) $item->product_id !== (int) $values['product_id']) {
                $item->activeReservations()->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);
            }

            $item->fill($values);

            if ($item->isDirty()) {
                $item->save();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Hold a serialized part's unit for the line: an in-stock unit of the line's product, not held elsewhere.
     */
    private function pickUnit(int $equipmentId, int $productId, ServiceTicket $ticket): void
    {
        $unit = Equipment::query()->whereKey($equipmentId)->lockForUpdate()->first();

        if ($unit === null || (int) $unit->product_id !== $productId || $unit->status !== EquipmentStatus::InStock || (int) $unit->id === (int) $ticket->equipment_id) {
            throw TransitionNotAllowed::on('equipment_id', __('service.errors.part_unit_unavailable', ['serial' => $unit?->serial_number ?? '—']));
        }

        $unit->forceFill(['status' => EquipmentStatus::Reserved])->save();
    }

    private function freeUnit(?int $equipmentId): void
    {
        if ($equipmentId === null) {
            return;
        }

        Equipment::query()->whereKey($equipmentId)->where('status', EquipmentStatus::Reserved)->whereNull('test_failed_at')
            ->update(['status' => EquipmentStatus::InStock, 'updated_at' => now()]);
    }

    private function setReserved(ServiceTicketItem $item, int $wanted, ?int $warehouseId, ?User $actor): void
    {
        $active = $item->activeReservations()->orderBy('id')->lockForUpdate()->get();
        $held = (int) $active->sum(fn ($row): int => Quantity::milli($row->qty));

        if ($held === $wanted) {
            return;
        }

        if ($held < $wanted) {
            $warehouseId = $active->first()?->warehouse_id ?? $warehouseId;

            if ($warehouseId !== null && $item->product_id !== null && $item->product?->kind !== ProductKind::Service) {
                $item->reservations()->create([
                    'product_id' => $item->product_id,
                    'warehouse_id' => $warehouseId,
                    'qty' => Quantity::fromMilli($wanted - $held),
                    'status' => ReservationStatus::Active,
                    'created_by' => $actor?->id,
                ]);
            }

            return;
        }

        $release = $held - $wanted;

        foreach ($active->sortByDesc('id') as $row) {
            if ($release <= 0) {
                break;
            }

            $rowQty = Quantity::milli($row->qty);

            if ($rowQty <= $release) {
                $row->update(['status' => ReservationStatus::Released]);
                $release -= $rowQty;

                continue;
            }

            $row->update(['qty' => Quantity::fromMilli($rowQty - $release)]);
            $item->reservations()->create([
                'product_id' => $row->product_id,
                'warehouse_id' => $row->warehouse_id,
                'qty' => Quantity::fromMilli($release),
                'status' => ReservationStatus::Released,
                'created_by' => $actor?->id,
            ]);
            $release = 0;
        }
    }
}
