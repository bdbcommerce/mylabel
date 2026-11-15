<?php

namespace App\Livewire\Crm\Deliveries;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryStatus;
use App\Models\CompanyAddress;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockBalance;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\Quantity;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Pricing\StockAvailability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * New delivery of an accepted order (/crm/orders/{order}/deliveries/create) and editing a pending one
 * (/crm/deliveries/{delivery}/edit), spec §3.4. Every goods line is prefilled with its open quantity (0 skips it;
 * services are never listed). Method cards: own courier (address, contact, courier), pickup (nothing), transport
 * company (address, contact, carrier name, tracking). The address comes from the client's addresses or a typed
 * "other address" for this delivery only (never saved to the card). Beyond-stock lines only warn. Blocked client /
 * nothing open: the form is read-only with the reason. Everything is re-checked by DeliveryWorkflow under lock.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    public const OTHER_ADDRESS = 'other';

    public ?Order $order = null;

    public ?Delivery $delivery = null;

    /** @var array<int|string, string> new qty per order_items.id */
    public array $qty = [];

    public string $method = 'courier';

    public string $addressChoice = '';

    public string $addressText = '';

    public string $addressRegion = '';

    public string $contactName = '';

    public string $contactPhone = '';

    public string $courierId = '';

    public string $carrierName = '';

    public string $trackingNo = '';

    public string $plannedDate = '';

    public string $instructions = '';

    public string $notes = '';

    /** @var list<string> */
    public array $formErrors = [];

    /** Fingerprint of the form as opened, for the unsaved-changes guard. */
    public string $initialState = '';

    public function mount(?Order $order = null, ?Delivery $delivery = null): void
    {
        abort_unless(auth()->user()->can('deliveries.manage'), 403);

        if ($delivery?->exists) {
            $this->authorize('update', $delivery);
            $this->delivery = $delivery;
            $this->order = $delivery->order;
            $this->fillFromDelivery($delivery);
            $this->initialState = $this->stateFingerprint();

            return;
        }

        abort_unless($order?->exists && $order->isVisibleTo(auth()->user()), 404);
        $this->order = $order;

        foreach ($this->lines as $line) {
            $this->qty[$line['id']] = OfferDocument::quantity($line['open']);
        }

        $this->addressChoice = $order->delivery_address_id !== null ? (string) $order->delivery_address_id : ($this->addresses->first()?->id ? (string) $this->addresses->first()->id : self::OTHER_ADDRESS);
        $this->fillContactFromAddress();
        $this->initialState = $this->stateFingerprint();
    }

    /**
     * Whether anything differs from how the form was opened (x-crm.unsaved-guard).
     */
    public function isTouched(): bool
    {
        return $this->initialState !== '' && $this->stateFingerprint() !== $this->initialState;
    }

    private function stateFingerprint(): string
    {
        return md5((string) json_encode([$this->qty, $this->method, $this->addressChoice, $this->addressText, $this->addressRegion, $this->contactName, $this->contactPhone,
            $this->courierId, $this->carrierName, $this->trackingNo, $this->plannedDate, $this->instructions, $this->notes]));
    }

    private function fillFromDelivery(Delivery $delivery): void
    {
        $own = $delivery->items()->get()->mapWithKeys(fn ($item): array => [$item->order_item_id => (float) $item->qty]);

        foreach ($this->lines as $line) {
            $this->qty[$line['id']] = OfferDocument::quantity($own[$line['id']] ?? 0);
        }

        $this->method = $delivery->method->value;
        $this->addressChoice = $delivery->address_id !== null ? (string) $delivery->address_id : self::OTHER_ADDRESS;
        $this->addressText = (string) $delivery->address_text;
        $this->addressRegion = (string) $delivery->address_region;
        $this->contactName = (string) $delivery->contact_name;
        $this->contactPhone = (string) $delivery->contact_phone;
        $this->courierId = (string) ($delivery->assigned_user_id ?? '');
        $this->carrierName = (string) $delivery->carrier_name;
        $this->trackingNo = (string) $delivery->tracking_no;
        $this->plannedDate = $delivery->planned_at?->format('Y-m-d') ?? '';
        $this->instructions = (string) $delivery->courier_instructions;
        $this->notes = (string) $delivery->notes;
    }

    public function updatedAddressChoice(): void
    {
        $this->fillContactFromAddress();
    }

    private function fillContactFromAddress(): void
    {
        $address = $this->addresses->firstWhere('id', (int) $this->addressChoice);
        $contact = $this->order?->contact;

        if ($address !== null) {
            $this->addressText = trim(implode(', ', array_filter([$address->address, $address->city])));
            $this->addressRegion = (string) $address->region;
        } elseif ($this->addressChoice === self::OTHER_ADDRESS && $this->delivery === null) {
            $this->addressText = '';
            $this->addressRegion = '';
        }

        $this->contactName = (string) ($address?->contact_name ?: $this->contactName ?: $contact?->name);
        $this->contactPhone = (string) ($address?->contact_phone ?: $this->contactPhone ?: $contact?->phone);
    }

    /**
     * @return Collection<int, CompanyAddress>
     */
    #[Computed]
    public function addresses(): Collection
    {
        return CompanyAddress::query()->where('company_id', $this->order->company_id)->orderByDesc('is_default')->orderBy('id')->get();
    }

    /**
     * Goods lines with ordered / accepted / on other pending deliveries / open (this delivery's own qty counts as
     * open when editing) / available in 1C stock (on hand in the warehouse).
     *
     * @return list<array{id: int, line_no: int, name: string, sku: ?string, unit: string, serialized: bool, ordered: float, accepted: float, pending: float, open: float, available: float, whole: bool}>
     */
    #[Computed]
    public function lines(): array
    {
        $quantities = $this->order->lineQuantities();
        $own = $this->delivery === null ? collect() : $this->delivery->items()->get()->mapWithKeys(fn ($item): array => [$item->order_item_id => Quantity::milli($item->qty)]);
        $goods = $this->order->items->filter(fn (OrderItem $item): bool => $item->isGoods());
        $onHand = StockBalance::query()->whereIn('product_id', $goods->pluck('product_id'))
            ->when($this->delivery?->warehouse_id ?? app(StockAvailability::class)->defaultWarehouseId(), fn ($query, int $warehouseId) => $query->where('warehouse_id', $warehouseId))
            ->groupBy('product_id')->selectRaw('product_id, SUM(on_hand) as qty')->pluck('qty', 'product_id');

        return $goods->map(function (OrderItem $item) use ($quantities, $own, $onHand): array {
            $line = $quantities[$item->id];
            $ownMilli = (int) ($own[$item->id] ?? 0);

            return [
                'id' => $item->id,
                'line_no' => (int) $item->line_no,
                'name' => $item->name,
                'sku' => $item->sku,
                'unit' => (string) $item->unit,
                'serialized' => (bool) $item->product?->is_serialized,
                'ordered' => $line['ordered'],
                'accepted' => $line['accepted'],
                'pending' => Quantity::fromMilli(Quantity::milli($line['pending']) - $ownMilli),
                'open' => Quantity::fromMilli(Quantity::milli($line['open']) + $ownMilli),
                'available' => (float) ($onHand[$item->product_id] ?? 0),
                'whole' => Quantity::isWholeUnit($item->unit),
            ];
        })->values()->all();
    }

    /**
     * Why a new delivery can't be made (blocked client, nothing open, order not accepted), or null.
     */
    #[Computed]
    public function refusal(): ?string
    {
        if ($this->delivery !== null) {
            return null;
        }

        $response = Gate::inspect('create', [Delivery::class, $this->order]);

        return $response->allowed() ? null : ($response->message() ?: __('deliveries.errors.nothing_open'));
    }

    #[Computed]
    public function hasServices(): bool
    {
        return $this->order->items->contains(fn (OrderItem $item): bool => ! $item->isGoods());
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function couriers(): Collection
    {
        return User::role('delivery')->orderBy('name')->get(['id', 'name']);
    }

    public function save(DeliveryWorkflow $workflow): void
    {
        $this->formErrors = [];
        $lines = collect($this->qty)
            ->map(fn (mixed $qty, int|string $id): array => ['order_item_id' => (int) $id, 'qty' => str_replace([',', ' '], ['.', ''], trim((string) $qty))])
            ->filter(fn (array $line): bool => $line['qty'] !== '' && (! is_numeric($line['qty']) || (float) $line['qty'] != 0))
            ->values()->all();

        if ($lines === []) {
            $this->formErrors = [__('deliveries.ui.form.no_lines')];

            return;
        }

        $method = DeliveryMethod::tryFrom($this->method) ?? DeliveryMethod::Courier;
        $input = [
            'method' => $method->value,
            'lines' => $lines,
            'address_id' => $this->addressChoice === self::OTHER_ADDRESS || $this->addressChoice === '' ? null : (int) $this->addressChoice,
            'address_text' => $this->addressText,
            'address_region' => $this->addressRegion,
            'contact_name' => $this->contactName,
            'contact_phone' => $this->contactPhone,
            'assigned_user_id' => $this->courierId === '' ? null : (int) $this->courierId,
            'carrier_name' => $this->carrierName,
            'tracking_no' => $this->trackingNo,
            'planned_at' => $this->plannedDate === '' ? null : $this->plannedDate.' 09:00',
            'courier_instructions' => $this->instructions,
            'notes' => $this->notes,
        ];

        if ($method->needsAddress() && trim($this->contactPhone) === '') {
            $this->formErrors[] = __('deliveries.ui.form.phone_required');
        }

        if ($this->formErrors !== []) {
            return;
        }

        try {
            $result = $this->delivery === null
                ? $workflow->create($this->order, auth()->user(), $input)
                : $workflow->update($this->delivery, auth()->user(), $input);
        } catch (TransitionNotAllowed $exception) {
            $this->formErrors = [$exception->getMessage()];

            return;
        } catch (AuthorizationException $exception) {
            $this->formErrors = [$this->delivery?->fresh()?->isCompleted()
                ? __('deliveries.ui.form.completed_meanwhile')
                : ($this->order->fresh()->status->value === 'cancelled' ? __('deliveries.ui.form.order_cancelled') : $exception->getMessage())];

            return;
        }

        session()->flash('status', collect([__($this->delivery === null ? 'deliveries.ui.flash.created' : 'deliveries.ui.flash.saved'), ...$result['warnings']])->implode(' '));
        $this->redirectRoute('crm.deliveries.show', $result['delivery'], navigate: false);
    }

    public function render(): View
    {
        $this->order->loadMissing(['company', 'salesContract', 'contact', 'items.product']);

        return view('livewire.crm.deliveries.form', [
            'methods' => DeliveryMethod::cases(),
            'readOnly' => $this->refusal !== null,
            'pendingOfOrder' => $this->refusal !== null ? $this->order->deliveries()->where('status', DeliveryStatus::Pending)->get(['id', 'number']) : collect(),
        ])->title($this->delivery ? __('deliveries.ui.form.edit_title', ['number' => $this->delivery->number]) : __('deliveries.ui.form.new_title'));
    }
}
