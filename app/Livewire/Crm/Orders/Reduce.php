<?php

namespace App\Livewire\Crm\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\Quantity;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * "Reduce quantity…" / "Close remaining…" of an accepted order (S10 decision 9, spec §3.7) as its own page
 * (/crm/orders/{order}/reduce, ?mode=close; the spec's alternative to a large confirm modal, so the shared
 * x-crm.confirm-modal stays unchanged). Per line: ordered, accepted, on pending deliveries, minimum and the new
 * quantity (Close remaining prefills every goods line with its minimum); reason required; a live preview of the new
 * order total. OrderWorkflow re-checks every rule under lock. orders.manage within the order's scope.
 */
#[Layout('layouts::crm')]
class Reduce extends Component
{
    public Order $order;

    #[Url(except: '')]
    public string $mode = '';

    /** @var array<int|string, string> */
    public array $qty = [];

    public string $reason = '';

    /** @var list<string> */
    public array $formErrors = [];

    public function mount(Order $order): void
    {
        $this->authorize('reduceLines', $order);
        $this->order = $order;

        foreach ($order->lineQuantities() as $id => $line) {
            $floor = Quantity::fromMilli(Quantity::milli($line['accepted']) + Quantity::milli($line['pending']));
            $this->qty[$id] = OfferDocument::quantity($this->mode === 'close' && $line['goods'] ? $floor : $line['ordered']);
        }
    }

    public function save(OrderWorkflow $workflow): void
    {
        $this->formErrors = [];
        $current = $this->order->items()->get()->keyBy('id');
        $changes = collect($this->qty)
            ->map(fn (mixed $qty): string => str_replace([',', ' '], ['.', ''], trim((string) $qty)))
            ->filter(fn (string $qty, int|string $id): bool => isset($current[(int) $id]) && (! is_numeric($qty) || Quantity::milli($qty) !== Quantity::milli($current[(int) $id]->qty)))
            ->all();

        if (trim($this->reason) === '') {
            $this->formErrors[] = __('orders.errors.reason_required');
        }

        if ($changes === []) {
            $this->formErrors[] = __('orders.errors.reduce_nothing');
        }

        if ($this->formErrors !== []) {
            return;
        }

        try {
            $workflow->reduceLines($this->order, auth()->user(), $changes, $this->reason);
        } catch (TransitionNotAllowed|AuthorizationException $exception) {
            if ($exception instanceof AuthorizationException && ! $this->order->fresh()->isVisibleTo(auth()->user())) {
                throw $exception;
            }

            $this->formErrors = [$exception->getMessage()];

            return;
        }

        session()->flash('status', __('deliveries.ui.reduce.saved'));
        $this->redirectRoute('crm.orders.show', $this->order);
    }

    public function render(): View
    {
        $this->order->loadMissing(['company', 'items.product']);
        $quantities = $this->order->lineQuantities();
        $preview = $this->order->items->map(function (OrderItem $item): array {
            $qty = str_replace([',', ' '], ['.', ''], trim((string) ($this->qty[$item->id] ?? $item->qty)));

            return is_numeric($qty) ? DocumentTotals::line($qty, $item->unit_price, $item->discount_pct, $item->vat_rate) : ['line_total' => (float) $item->line_total, 'vat_amount' => (float) $item->vat_amount];
        });

        return view('livewire.crm.orders.reduce', [
            'quantities' => $quantities,
            'newTotal' => DocumentTotals::header($preview)['total'],
        ])->title(__($this->mode === 'close' ? 'deliveries.ui.reduce.close_title' : 'deliveries.ui.reduce.title', ['number' => $this->order->number]));
    }
}
