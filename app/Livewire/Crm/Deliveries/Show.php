<?php

namespace App\Livewire\Crm\Deliveries;

use App\Livewire\Crm\Concerns\ChecksEDocuments;
use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Deliveries\Concerns\DeliveryPanelActions;
use App\Models\Delivery;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One delivery (S10 spec §3.3) on x-crm.document-page: lines on the left (shipped, accepted, serials; no prices), the
 * panel holds the commands the viewer may take, details, the address snapshot with map and call links, courier
 * instructions, the internal note, the handover, photos, 1C and history. A courier (own deliveries only, else 404)
 * gets the courier panel: no internal note, history, 1C, creator, warehouse, links or cancel reason. Pending
 * deliveries the viewer may complete also get a sticky bottom bar with "Complete". deliveries.manage may add
 * waybill photos to a completed delivery (decision 4, 2026-11-11).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use ChecksEDocuments;
    use CreatesClientInvoices;
    use DeliveryPanelActions;
    use WithFileUploads;

    public const RELATIONS = [
        'order.salesContract', 'company', 'courier', 'creator', 'completer', 'warehouse',
        'items.orderItem.product', 'items.serials', 'attachments', 'activeInvoice',
    ];

    public Delivery $delivery;

    /** @var array<int, mixed> */
    public array $newPhotos = [];

    public function mount(Delivery $delivery): void
    {
        $this->authorize('view', $delivery);
        $this->delivery = $delivery;
        $this->notice = session('status');
    }

    protected function panelDelivery(): ?Delivery
    {
        return $this->delivery;
    }

    protected function eDocumentHost(): ?Model
    {
        return $this->delivery;
    }

    protected function afterPanelAction(): void
    {
        $this->delivery->refresh();
    }

    public function savePhotos(DeliveryWorkflow $workflow): void
    {
        $this->authorize('addPhotos', $this->delivery);
        $this->resetErrorBag('newPhotos');

        try {
            $workflow->addPhotos($this->delivery, auth()->user(), array_values($this->newPhotos));
        } catch (TransitionNotAllowed $exception) {
            $this->addError('newPhotos', $exception->getMessage());

            return;
        }

        $this->newPhotos = [];
        $this->notice = __('deliveries.ui.flash.photos_added');
        $this->delivery->refresh();
    }

    public function render(): View
    {
        $this->delivery->load([...self::RELATIONS, 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')]);

        return view('livewire.crm.deliveries.show', [
            'isCourier' => ! auth()->user()->can('deliveries.manage'),
        ])->title($this->delivery->number);
    }
}
