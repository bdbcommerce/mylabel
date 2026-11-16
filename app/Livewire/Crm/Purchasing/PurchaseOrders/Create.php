<?php

namespace App\Livewire\Crm\Purchasing\PurchaseOrders;

use App\Enums\CompanyStatus;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Pricing\StockAvailability;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * New purchase order, step 1 (S12 spec §3.2): the supplier (combobox of approved, non-archived suppliers by name /
 * STIR, from 3 characters, 20 results; blocked ones listed but not pickable, G3), the optional expected date (B2),
 * supplier ref, document language (ru for a foreign supplier) and internal note; warehouse and currency read-only (G20,
 * D1). "Continue to lines" creates the numbered draft (PurchaseOrderWorkflow::create) and opens the editor.
 */
#[Layout('layouts::crm')]
class Create extends Component
{
    #[Url(as: 'supplier', except: null)]
    public ?int $supplierId = null;

    public string $supplierSearch = '';

    public string $expectedAt = '';

    public string $supplierRef = '';

    public string $language = '';

    public string $notes = '';

    public function mount(): void
    {
        $this->authorize('create', PurchaseOrder::class);
    }

    #[Computed]
    public function supplier(): ?Company
    {
        return $this->supplierId === null ? null : self::suppliers()->find($this->supplierId);
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function supplierResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->supplierSearch)) {
            return collect();
        }

        return self::suppliers()->search(SearchTerm::clean($this->supplierSearch))->orderBy('legal_name')->limit(SearchTerm::LIMIT)->get();
    }

    public function pickSupplier(int $companyId): void
    {
        $company = self::suppliers()->find($companyId);

        if ($company === null || $company->status === CompanyStatus::Blocked) {
            return;
        }

        $this->supplierId = $company->id;
        $this->supplierSearch = '';
        $this->language = $company->is_foreign ? 'ru' : 'uz';
        $this->resetErrorBag('supplier');
        unset($this->supplier, $this->supplierResults);
    }

    public function clearSupplier(): void
    {
        $this->supplierId = null;
        unset($this->supplier);
    }

    public function continueToLines(PurchaseOrderWorkflow $workflow): void
    {
        $this->authorize('create', PurchaseOrder::class);
        $this->resetErrorBag();

        if ($this->supplier === null) {
            $this->addError('supplier', __('purchasing.create.supplier_required'));

            return;
        }

        try {
            $purchaseOrder = $workflow->create(auth()->user(), [
                'company_id' => $this->supplier->id,
                'expected_at' => $this->expectedAt,
                'supplier_ref' => $this->supplierRef,
                'language' => $this->language,
                'notes' => $this->notes,
            ]);
        } catch (TransitionNotAllowed $exception) {
            $this->addError($exception->field === 'expected_at' ? 'expectedAt' : 'supplier', $exception->getMessage());

            return;
        }

        $this->redirectRoute('crm.purchase-orders.edit', $purchaseOrder, navigate: false);
    }

    /**
     * @return Builder<Company>
     */
    public static function suppliers(): Builder
    {
        return Company::query()->where('is_supplier', true)->where('registration_status', RegistrationStatus::Approved);
    }

    public function render(): View
    {
        $warehouseId = app(StockAvailability::class)->defaultWarehouseId();

        return view('livewire.crm.purchasing.purchase-orders.create', [
            'warehouse' => $warehouseId === null ? null : Warehouse::find($warehouseId),
            'searchLong' => SearchTerm::isLongEnough($this->supplierSearch),
        ])->title(__('purchasing.create.title'));
    }
}
