<?php

namespace App\Livewire\Crm\Service;

use App\Livewire\Crm\Purchasing\ExpectedHints;
use App\Models\ServiceTicket;
use App\Services\Documents\PurchaseOrderExpectations;
use App\Services\Documents\Quantity;
use App\Services\ServiceTickets\PartsWanted as PartsWantedQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Xaridlar → "Servis uchun qismlar" (S14 spec screen 14, review §8 default 9, C19): one row per product short on open
 * tickets — what to order, not who to call. No prices. "Xarid qoplamagan" (default) hides products the open
 * approved / sent POs cover. Ticket numbers link only when the viewer may open the ticket, else plain text (QA n1).
 */
#[Layout('layouts::crm')]
class PartsWanted extends Component
{
    #[Url(as: 'f', except: 'uncovered')]
    public string $filter = 'uncovered';

    public function mount(): void
    {
        $this->authorize('service-parts.view');
    }

    public function setFilter(string $filter): void
    {
        $this->filter = $filter === 'all' ? 'all' : 'uncovered';
    }

    /**
     * @return Collection<int, array{product_id: int, sku: ?string, name: string, unit: string, qty: float, tickets: list<array{id: string, number: string}>, since: ?Carbon, expected: float, covered: bool}>
     */
    #[Computed]
    public function rows(): Collection
    {
        $rows = app(PartsWantedQuery::class)->rows();
        $expected = app(PurchaseOrderExpectations::class)->totals($rows->pluck('product_id')->unique()->values()->all());

        $grouped = $rows->groupBy('product_id')->map(function (Collection $lines, int $productId) use ($expected): array {
            $first = $lines->first();
            $wanted = (int) $lines->sum(fn (array $line): int => Quantity::milli($line['qty']));

            return [
                'product_id' => $productId,
                'sku' => $first['sku'],
                'name' => $first['name'],
                'unit' => $first['unit'],
                'qty' => Quantity::fromMilli($wanted),
                'tickets' => $lines->map(fn (array $line): array => ['id' => $line['ticket_id'], 'number' => $line['ticket_number']])->unique('id')->values()->all(),
                'since' => $lines->min('short_since') === null ? null : Carbon::parse($lines->min('short_since')),
                'expected' => (float) ($expected[$productId] ?? 0),
                'covered' => Quantity::milli($expected[$productId] ?? 0) >= $wanted,
            ];
        })->values();

        return $this->filter === 'all' ? $grouped : $grouped->reject(fn (array $row): bool => $row['covered'])->values();
    }

    public function render(): View
    {
        $user = auth()->user();
        $ticketIds = $this->rows->flatMap(fn (array $row): array => array_column($row['tickets'], 'id'))->unique()->values()->all();

        return view('livewire.crm.service.parts-wanted', [
            'visible' => $ticketIds === [] ? [] : ServiceTicket::query()->visibleTo($user)->whereIn('id', $ticketIds)->pluck('id')->all(),
            'hints' => ExpectedHints::for($this->rows->pluck('product_id')->all(), $user),
            'flagDays' => (int) config('crm.service.parts_waiting_flag_days', 14),
        ])->title(__('crm.nav.service-parts'));
    }
}
