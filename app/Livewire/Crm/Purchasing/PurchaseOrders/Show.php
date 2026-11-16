<?php

namespace App\Livewire\Crm\Purchasing\PurchaseOrders;

use App\Livewire\Crm\Purchasing\Concerns\PurchaseOrderPanelActions;
use App\Models\PurchaseOrder;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One purchase order (S12 spec §3.4) on x-crm.document-page: lines on the left (with received / open once receiving
 * starts), the panel holds the commands the viewer may take, details, receipts, totals (money roles only, D2), the
 * internal note, 1C and history. A draft opens the editor for those who may edit it. Header-only fields (expected
 * date, supplier ref) stay editable until the PO is cancelled (G7).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use PurchaseOrderPanelActions;

    public PurchaseOrder $purchaseOrder;

    public string $expectedAt = '';

    public string $supplierRef = '';

    public function mount(PurchaseOrder $purchaseOrder): void
    {
        $this->authorize('view', $purchaseOrder);

        if ($purchaseOrder->isDraft() && auth()->user()->can('updateLines', $purchaseOrder)) {
            $this->redirectRoute('crm.purchase-orders.edit', $purchaseOrder, navigate: false);

            return;
        }

        $this->purchaseOrder = $purchaseOrder;
        $this->notice = session('status');
        $this->fillHeader();
    }

    protected function panelPurchaseOrder(): ?PurchaseOrder
    {
        return $this->purchaseOrder;
    }

    protected function afterPanelAction(): void
    {
        $this->purchaseOrder->refresh();
        $this->fillHeader();
    }

    /**
     * G7: expected date and supplier ref, without re-approval and without a 1C push.
     */
    public function saveHeader(PurchaseOrderWorkflow $workflow): void
    {
        $this->authorize('update', $this->purchaseOrder);
        $this->resetErrorBag();

        try {
            $workflow->update($this->purchaseOrder, auth()->user(), ['expected_at' => $this->expectedAt, 'supplier_ref' => $this->supplierRef]);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('header', $exception->getMessage());

            return;
        }

        $this->notice = __('purchasing.flash.header_saved');
        $this->afterPanelAction();
    }

    private function fillHeader(): void
    {
        $this->expectedAt = $this->purchaseOrder->expected_at?->toDateString() ?? '';
        $this->supplierRef = (string) $this->purchaseOrder->supplier_ref;
    }

    public function render(): View
    {
        $this->purchaseOrder->load(self::relations());

        return view('livewire.crm.purchasing.purchase-orders.show')->title($this->purchaseOrder->number);
    }

    /**
     * @return array<int|string, mixed>
     */
    public static function relations(): array
    {
        return [
            'company' => fn ($query) => $query->withTrashed(),
            'warehouse', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'items.product',
            'goodsReceipts' => fn ($query) => $query->with('items')->orderBy('created_at'),
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ];
    }
}
