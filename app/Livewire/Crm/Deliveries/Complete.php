<?php

namespace App\Livewire\Crm\Deliveries;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\Quantity;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * /crm/deliveries/{delivery}/complete (S10 spec §3.5), phone first: per line what the client accepted (default =
 * shipped; "All accepted" / "Nothing accepted"), the recipient (for a carrier: the driver or office; pickup adds the
 * power of attorney; carrier needs the tracking number), one reason when anything is short ("Other" needs the
 * text; "Damaged" shows the 1C write-off hint), up to 3 waybill photos and optional serials on serialized lines.
 * Confirmed in x-crm.confirm-modal; DeliveryWorkflow::complete() re-checks everything under the lock. A delivery
 * someone else completed meanwhile shows "Already completed by X at HH:MM" and keeps the entries. The assigned
 * courier or deliveries.manage only.
 */
#[Layout('layouts::crm')]
class Complete extends Component
{
    use WithFileUploads;

    public Delivery $delivery;

    /** @var array<int|string, string> accepted qty per delivery_items.id */
    public array $accepted = [];

    /** @var array<int|string, array<int, string>> serials per delivery_items.id */
    public array $serials = [];

    public string $recipientName = '';

    public string $powerOfAttorneyNo = '';

    public string $trackingNo = '';

    public string $carrierName = '';

    public string $reasonCode = '';

    public string $reasonText = '';

    /** @var array<int, mixed> */
    public array $photos = [];

    /** @var list<string> */
    public array $formErrors = [];

    public ?string $conflict = null;

    /** Fingerprint of the page as opened, for the unsaved-changes guard. */
    public string $initialState = '';

    public function mount(Delivery $delivery): void
    {
        $response = Gate::inspect('complete', $delivery);

        if ($response->denied() && ! ($delivery->isCompleted() && $delivery->isVisibleTo(auth()->user()))) {
            $response->authorize();
        }

        if ($delivery->isCompleted()) {
            $this->redirectRoute('crm.deliveries.show', $delivery);

            return;
        }

        $this->delivery = $delivery;

        foreach ($delivery->items as $item) {
            $this->accepted[$item->id] = OfferDocument::quantity((float) $item->qty);
        }

        $this->trackingNo = (string) $delivery->tracking_no;
        $this->carrierName = (string) $delivery->carrier_name;
        $this->initialState = $this->stateFingerprint();
    }

    public function removePhoto(int $index): void
    {
        unset($this->photos[$index]);
        $this->photos = array_values($this->photos);
    }

    public function complete(DeliveryWorkflow $workflow): ?string
    {
        $this->formErrors = [];
        $this->conflict = null;

        $input = [
            'accepted' => collect($this->accepted)->map(fn (mixed $qty): string => str_replace([',', ' '], ['.', ''], trim((string) $qty)))->all(),
            'recipient_name' => $this->recipientName,
            'reason_code' => $this->reasonCode,
            'reason_text' => $this->reasonText,
            'power_of_attorney_no' => $this->powerOfAttorneyNo,
            'serials' => collect($this->serials)->map(fn (mixed $list): array => array_values((array) $list))->all(),
            'photos' => array_values($this->photos),
        ];

        if ($this->delivery->method === DeliveryMethod::TransportCompany) {
            $input['tracking_no'] = $this->trackingNo;
            $input['carrier_name'] = $this->carrierName;
        }

        try {
            $workflow->complete($this->delivery, auth()->user(), $input);
        } catch (TransitionNotAllowed $exception) {
            $fresh = $this->delivery->fresh();

            if ($fresh?->isCompleted()) {
                $this->conflict = __('deliveries.ui.complete.conflict', ['name' => $fresh->completer?->name ?? '—', 'time' => $fresh->delivered_at?->format('H:i') ?? '—']);

                return $this->conflict;
            }

            $this->formErrors = [$exception->getMessage()];

            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            if (! $this->delivery->fresh()?->isVisibleTo(auth()->user())) {
                throw $exception;
            }

            $this->formErrors = [$exception->getMessage()];

            return $exception->getMessage();
        }

        session()->flash('status', __('deliveries.ui.flash.completed'));

        auth()->user()->can('deliveries.manage')
            ? $this->redirectRoute('crm.deliveries.show', $this->delivery)
            : $this->redirectRoute('crm.deliveries');

        return null;
    }

    /**
     * Whether anything was entered since the page opened (x-crm.unsaved-guard).
     */
    public function isTouched(): bool
    {
        return $this->initialState !== '' && ($this->photos !== [] || $this->stateFingerprint() !== $this->initialState);
    }

    private function stateFingerprint(): string
    {
        return md5((string) json_encode([$this->accepted, $this->serials, $this->recipientName, $this->powerOfAttorneyNo, $this->trackingNo, $this->carrierName, $this->reasonCode, $this->reasonText]));
    }

    public function render(): View
    {
        $this->delivery->loadMissing(['company', 'order', 'items.orderItem.product']);

        return view('livewire.crm.deliveries.complete', [
            'reasons' => DeliveryShortReason::cases(),
            'lines' => $this->delivery->items->map(fn (DeliveryItem $item): array => [
                'id' => $item->id,
                'name' => (string) $item->orderItem?->name,
                'sku' => $item->orderItem?->sku,
                'unit' => (string) $item->orderItem?->unit,
                'qty' => (float) $item->qty,
                'serialized' => (bool) $item->orderItem?->product?->is_serialized,
                'whole' => Quantity::isWholeUnit($item->orderItem?->unit),
            ])->values()->all(),
        ])->title(__('deliveries.ui.complete.title').' · '.$this->delivery->number);
    }
}
