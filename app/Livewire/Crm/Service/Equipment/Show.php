<?php

namespace App\Livewire\Crm\Service\Equipment;

use App\Enums\EquipmentCondition;
use App\Enums\EquipmentTestDecision;
use App\Enums\ProductStatus;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\Product;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Search\SearchTerm;
use App\Services\ServiceTickets\EquipmentRegister;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * A unit of the register (S14 spec screen 13; C14: a card page like the company card). Facts, the failed-test decision
 * box (R12), the serial-conflict box with three resolutions, the "Egasi va kafolat" and "Uskuna" cards edited inline
 * (Edit → Save / Cancel; owner, warranty end and product changes need a reason, B), service history, origin and the
 * register history. Return to stock (R3) and the manual-1C "done" (admin, C18). Edits for equipment.manage
 * (technical service, admin); everyone else with equipment.view reads it.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public Equipment $equipment;

    public ?string $editing = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public string $ownerSearch = '';

    public string $productSearch = '';

    public string $reason = '';

    public ?string $notice = null;

    public function mount(Equipment $equipment): void
    {
        abort_unless(auth()->user()->can('equipment.view'), 403);
        abort_if($equipment->company !== null && $equipment->company->isInvestorOnly() && ! auth()->user()->can('investments.view'), 404);
        $this->equipment = $equipment;
    }

    public function canManage(): bool
    {
        return auth()->user()->can('equipment.manage');
    }

    public function edit(string $card): void
    {
        abort_unless($this->canManage() && in_array($card, ['owner', 'unit'], true), 403);
        $unit = $this->equipment;
        $this->editing = $card;
        $this->reason = '';
        $this->ownerSearch = '';
        $this->productSearch = '';
        $this->resetErrorBag();
        $this->form = $card === 'owner'
            ? ['company_id' => $unit->company_id, 'sold_at' => $unit->sold_at?->format('Y-m-d') ?? '', 'warranty_until' => $unit->warranty_until?->format('Y-m-d') ?? '', 'supplier_warranty_until' => $unit->supplier_warranty_until?->format('Y-m-d') ?? '', 'warranty_source_note' => (string) $unit->warranty_source_note]
            : ['serial_number' => $unit->serial_number, 'product_id' => $unit->product_id, 'model_text' => (string) $unit->model_text, 'condition' => $unit->condition->value, 'counter_reading' => (string) ($unit->counter_reading ?? ''), 'notes' => (string) $unit->notes];
    }

    public function cancelEdit(): void
    {
        $this->editing = null;
        $this->resetErrorBag();
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function ownerResults(): Collection
    {
        return SearchTerm::isLongEnough($this->ownerSearch)
            ? Company::query()->where('registration_status', RegistrationStatus::Approved)->visibleTo(auth()->user())->search(SearchTerm::clean($this->ownerSearch))->limit(SearchTerm::LIMIT)->get()
            : new Collection;
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->productSearch)) {
            return new Collection;
        }

        $query = Product::query()->where('status', ProductStatus::Active);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'name', $term);
            SearchTerm::like($query, 'sku', $term, or: true);
        });

        return $query->limit(SearchTerm::LIMIT)->get();
    }

    public function setOwner(?int $companyId): void
    {
        $this->form['company_id'] = $companyId;
        $this->ownerSearch = '';
    }

    public function setProduct(?int $productId): void
    {
        $this->form['product_id'] = $productId;
        $this->productSearch = '';
    }

    public function save(EquipmentRegister $register): void
    {
        abort_unless($this->canManage() && $this->editing !== null, 403);
        $this->resetErrorBag();

        try {
            $this->equipment = $register->update($this->equipment, auth()->user(), $this->form, $this->reason);
        } catch (TransitionNotAllowed $exception) {
            $this->addError($exception->field === null ? 'form' : 'form.'.$exception->field, $exception->getMessage());

            return;
        }

        $this->editing = null;
        $this->notice = __('service_ui.flash.saved');
    }

    public function returnToStock(EquipmentRegister $register, string $reason = ''): ?string
    {
        return $this->run(fn () => $register->returnToStock($this->equipment, auth()->user(), $reason), __('service_ui.equipment.flash.returned'));
    }

    public function decide(EquipmentRegister $register, string $decision, string $text = ''): ?string
    {
        $choice = EquipmentTestDecision::tryFrom($decision);

        if ($choice === null) {
            return __('service.errors.resolution_required');
        }

        return $this->run(fn () => $register->decideFailedTest($this->equipment, auth()->user(), $choice, $text), __('service_ui.equipment.flash.decided'));
    }

    /**
     * @param  array<string, string>  $inputs  serial (correct_serial)
     */
    public function resolveConflict(EquipmentRegister $register, string $resolution, string $reason = '', array $inputs = []): ?string
    {
        return $this->run(fn () => $register->resolveConflict($this->equipment, auth()->user(), $resolution, $reason, $inputs['serial'] ?? null), __('service_ui.equipment.flash.conflict'));
    }

    public function manualDone(EquipmentRegister $register): ?string
    {
        return $this->run(fn () => $register->markManualOneCDone($this->equipment, auth()->user()), __('service_ui.equipment.flash.manual_done'));
    }

    private function run(callable $action, string $notice): ?string
    {
        try {
            $action();
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            return $exception->getMessage();
        }

        $this->equipment->refresh();
        $this->notice = $notice;

        return null;
    }

    public function render(): View
    {
        $this->equipment->load([
            'product', 'company' => fn ($query) => $query->withTrashed(), 'goodsReceiptItem.goodsReceipt.company', 'deliveryItem.delivery.order', 'serialConflictDeliveryItem.delivery.company',
            'serviceTickets' => fn ($query) => $query->with('company:id,legal_name,short_name')->latest(),
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);

        return view('livewire.crm.service.equipment.show', [
            'conditions' => EquipmentCondition::cases(),
            'openTicket' => $this->equipment->openTicket(),
            'repairTicket' => $this->equipment->serviceTickets->first(fn ($ticket) => $ticket->isOpen() && ! $ticket->isPreSale()),
        ])->title($this->equipment->serial_number);
    }
}
