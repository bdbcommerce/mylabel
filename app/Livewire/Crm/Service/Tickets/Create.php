<?php

namespace App\Livewire\Crm\Service\Tickets;

use App\Enums\EquipmentStatus;
use App\Enums\ProductStatus;
use App\Enums\RegistrationStatus;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketType;
use App\Livewire\Crm\Service\Concerns\ServiceTicketActions;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\Lead;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Policies\ServiceTicketPolicy;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Search\SearchTerm;
use App\Services\ServiceTickets\EquipmentRegister;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use App\Services\ServiceTickets\TicketView;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * New service ticket (S14 spec screens 3–4; C5: one page, not two-step): job type → client + contact → unit (serial
 * typed or scanned; a found unit with an owner fills an empty client, never replaces a chosen one) → warranty result
 * (+ the override for technical service / admin, C7) → intake (repair), visit (on-site) or test (pre-sale).
 * ?lead= prefills from a repair lead (sales managers may open a ticket only this way, decision A); ?equipment= from a
 * unit page; ?type= the job type. "Arizani ochish" creates the numbered ticket and opens its page.
 */
#[Layout('layouts::crm')]
class Create extends Component
{
    #[Url(as: 'lead', except: '')]
    public string $leadId = '';

    #[Url(as: 'equipment', except: '')]
    public string $equipmentParam = '';

    #[Url(as: 'type', except: '')]
    public string $type = 'repair';

    public string $companySearch = '';

    public ?int $companyId = null;

    public bool $companyFromSerial = false;

    public ?int $contactId = null;

    public string $serialSearch = '';

    public ?int $equipmentId = null;

    public bool $manual = false;

    /** @var array{product_id: ?int, model_text: string, serial: string, sold_by_us: bool, sold_at: string, warranty_until: string, warranty_source_note: string} */
    public array $unit = ['product_id' => null, 'model_text' => '', 'serial' => '', 'sold_by_us' => false, 'sold_at' => '', 'warranty_until' => '', 'warranty_source_note' => ''];

    public string $unitProductSearch = '';

    public string $billing = '';

    public string $billingReason = '';

    public string $fault = '';

    public string $accessories = '';

    public string $condition = '';

    public string $technicianId = '';

    public string $notes = '';

    public string $visitDate = '';

    public string $visitTime = '';

    public string $siteAddress = '';

    public string $siteAddressText = '';

    public function mount(): void
    {
        $user = auth()->user();
        $lead = $this->lead();

        if ($lead !== null) {
            $this->authorize('createFromLead', [ServiceTicket::class, $lead]);
            $details = is_array($lead->details) ? $lead->details : [];
            $this->fault = (string) ($details['fault'] ?? '');
            $this->serialSearch = (string) ($details['serial'] ?? '');
            $this->unit['model_text'] = (string) ($details['device_model'] ?? '');
            $this->unit['serial'] = (string) ($details['serial'] ?? '');

            if ($lead->matched_company_id !== null && $this->clientQuery()->whereKey($lead->matched_company_id)->exists()) {
                $this->companyId = (int) $lead->matched_company_id;
                $this->contactId = $lead->matched_user_id !== null ? (int) $lead->matched_user_id : null;
            }

            $this->findExactUnit();
        } else {
            $this->authorize('create', ServiceTicket::class);
        }

        if (! in_array($this->type, ['repair', 'on_site', 'pre_sale'], true) || ($lead !== null && $this->type === 'pre_sale')) {
            $this->type = 'repair';
        }

        if (ctype_digit($this->equipmentParam) && ($unit = Equipment::query()->find((int) $this->equipmentParam)) !== null) {
            $this->type = $unit->status === EquipmentStatus::InStock ? 'pre_sale' : 'repair';
            $this->pickUnit($unit->id);
        }

        $this->contactId ??= $this->company?->default_contact_user_id;
        $this->visitDate = today()->addDay()->format('Y-m-d');
        $this->visitTime = '10:00';
        $this->siteAddress = (string) ($this->company?->addresses()->orderByDesc('is_default')->value('id') ?? 'other');

        if (! ServiceTicketPolicy::isTechnical($user)) {
            $this->technicianId = '';
        }
    }

    public function lead(): ?Lead
    {
        return ctype_digit($this->leadId) ? Lead::query()->find((int) $this->leadId) : null;
    }

    /**
     * @return Builder<Company>
     */
    private function clientQuery(): Builder
    {
        return Company::query()->where('is_client', true)->where('registration_status', RegistrationStatus::Approved)->visibleTo(auth()->user());
    }

    #[Computed]
    public function company(): ?Company
    {
        return $this->companyId === null ? null : $this->clientQuery()->find($this->companyId);
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companyResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->companySearch)) {
            return new Collection;
        }

        return $this->clientQuery()->search(SearchTerm::clean($this->companySearch))->orderBy('legal_name')->limit(SearchTerm::LIMIT)->get();
    }

    public function pickCompany(int $companyId): void
    {
        $company = $this->clientQuery()->findOrFail($companyId);
        $this->companyId = $company->id;
        $this->companyFromSerial = false;
        $this->companySearch = '';
        $this->contactId = $company->default_contact_user_id;
        $this->siteAddress = (string) ($company->addresses()->orderByDesc('is_default')->value('id') ?? 'other');
        unset($this->company, $this->contacts);
    }

    public function clearCompany(): void
    {
        $this->companyId = null;
        $this->contactId = null;
        $this->companyFromSerial = false;
        unset($this->company, $this->contacts);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function contacts(): Collection
    {
        return $this->company?->contacts()->orderBy('name')->get() ?? new Collection;
    }

    /**
     * Serial lookup (spec screen 3): 3+ characters, contains, every product; pre-sale lists our in-stock units only.
     *
     * @return Collection<int, Equipment>
     */
    #[Computed]
    public function serialResults(): Collection
    {
        $results = app(EquipmentRegister::class)->searchSerial($this->serialSearch);

        return $this->type === 'pre_sale' ? $results->filter(fn (Equipment $unit): bool => in_array($unit->status, [EquipmentStatus::InStock, EquipmentStatus::Reserved], true))->values() : $results;
    }

    /**
     * Similar serials ignoring "-", spaces and "/" (review E1), as hints only.
     *
     * @return Collection<int, Equipment>
     */
    #[Computed]
    public function similarSerials(): Collection
    {
        $squashed = preg_replace('/[\s\-\/]+/u', '', Equipment::normalizeSerial($this->serialSearch)) ?? '';

        if (mb_strlen($squashed) < 3 || $this->serialResults->isNotEmpty()) {
            return new Collection;
        }

        return Equipment::query()->with('product', 'company')
            ->whereRaw("replace(replace(replace(serial_normalized, '-', ''), ' ', ''), '/', '') like ?", ['%'.$squashed.'%'])
            ->limit(5)->get();
    }

    public function updatedSerialSearch(): void
    {
        unset($this->serialResults, $this->similarSerials);
        $this->findExactUnit();
    }

    /**
     * One exact normalised match → the unit at once (a scanner sends Enter).
     */
    public function findExactUnit(): void
    {
        $exact = $this->serialResults->filter(fn (Equipment $unit): bool => $unit->serial_normalized === Equipment::normalizeSerial($this->serialSearch));

        if ($exact->count() === 1 && $this->equipmentId === null) {
            $this->pickUnit($exact->first()->id);
        }
    }

    public function pickUnit(int $equipmentId): void
    {
        $unit = Equipment::query()->with('product', 'company')->findOrFail($equipmentId);

        if ($this->type === 'pre_sale' && $unit->status !== EquipmentStatus::InStock) {
            $this->addError('equipment_id', __('service.errors.pre_sale_needs_stock_unit'));

            return;
        }

        $this->equipmentId = $unit->id;
        $this->manual = false;
        $this->resetErrorBag('equipment_id');

        // C5: a found unit with an owner fills an empty client, never replaces a chosen one.
        if ($this->companyId === null && $unit->company_id !== null && $this->clientQuery()->whereKey($unit->company_id)->exists() && $this->type !== 'pre_sale') {
            $this->companyId = (int) $unit->company_id;
            $this->companyFromSerial = true;
            $this->contactId = $this->company?->default_contact_user_id;
            unset($this->company, $this->contacts);
        }
    }

    public function clearUnit(): void
    {
        $this->equipmentId = null;
    }

    public function useManualUnit(): void
    {
        $this->equipmentId = null;
        $this->manual = true;
        $this->unit['serial'] = $this->unit['serial'] !== '' ? $this->unit['serial'] : trim($this->serialSearch);
    }

    #[Computed]
    public function pickedUnit(): ?Equipment
    {
        return $this->equipmentId === null ? null : Equipment::query()->with(['product', 'company', 'deliveryItem.delivery', 'goodsReceiptItem.goodsReceipt'])->find($this->equipmentId);
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function unitProducts(): Collection
    {
        if (! SearchTerm::isLongEnough($this->unitProductSearch)) {
            return new Collection;
        }

        $query = Product::query()->where('status', ProductStatus::Active);
        SearchTerm::apply($query, $this->unitProductSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'name', $term);
            SearchTerm::like($query, 'sku', $term, or: true);
        });

        return $query->orderBy('name')->limit(SearchTerm::LIMIT)->get();
    }

    public function pickUnitProduct(?int $productId): void
    {
        $this->unit['product_id'] = $productId;
        $this->unitProductSearch = '';
    }

    /**
     * The warranty result shown live (spec screen 3): [text, tone, rule billing].
     *
     * @return array{0: string, 1: string, 2: ServiceBilling}
     */
    #[Computed]
    public function warranty(): array
    {
        if ($this->type === 'pre_sale') {
            return [...TicketView::warrantyResult(null, ServiceTicketType::PreSale), ServiceBilling::Internal];
        }

        $until = match (true) {
            $this->pickedUnit !== null => $this->pickedUnit->warranty_until === null ? null : Carbon::parse($this->pickedUnit->warranty_until),
            $this->manual && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->unit['warranty_until']) === 1 => Carbon::parse($this->unit['warranty_until']),
            default => null,
        };

        if ($this->pickedUnit === null && ! $this->manual) {
            return [__('service_ui.warranty.no_unit'), 'muted', ServiceBilling::Paid];
        }

        [$text, $tone] = TicketView::warrantyResult($until);

        return [$text, $tone, $until !== null && $until->gte(today()) ? ServiceBilling::Warranty : ServiceBilling::Paid];
    }

    #[Computed]
    public function overdue(): bool
    {
        return $this->companyId !== null && ClientInvoice::query()->overdue()->where('company_id', $this->companyId)->exists();
    }

    /**
     * "Arizani ochish": true when the ticket was opened (the page then leaves for it); false keeps the form, its errors
     * and the unsaved guard.
     */
    public function create(ServiceTicketWorkflow $workflow): bool
    {
        $this->resetErrorBag();
        $user = auth()->user();

        if ($this->manual && $this->unit['warranty_until'] !== '' && trim($this->unit['warranty_source_note']) === '') {
            $this->addError('unit.warranty_source_note', __('service_ui.create.source_required'));
            $this->dispatch('crm-focus-errors');

            return false;
        }

        try {
            $ticket = match ($this->type) {
                'pre_sale' => $this->equipmentId === null
                    ? throw TransitionNotAllowed::on('equipment_id', __('service.errors.pre_sale_needs_stock_unit'))
                    : $workflow->openPreSale($user, $this->equipmentId, trim($this->notes) ?: null),
                default => $workflow->open($user, array_filter([
                    'type' => $this->type,
                    'company_id' => $this->companyId,
                    'contact_id' => $this->contactId,
                    'equipment_id' => $this->equipmentId,
                    'unit' => $this->manual ? [
                        'product_id' => $this->unit['product_id'],
                        'model_text' => $this->unit['model_text'],
                        'serial' => $this->unit['serial'],
                        'sold_by_us' => $this->unit['sold_by_us'],
                        'sold_at' => $this->unit['sold_at'] ?: null,
                        'warranty_until' => $this->unit['warranty_until'] ?: null,
                        'warranty_source_note' => $this->unit['warranty_source_note'] ?: null,
                    ] : null,
                    'reported_fault' => $this->fault,
                    'accessories' => $this->accessories,
                    'intake_condition' => $this->condition,
                    'billing' => $this->billing !== '' ? $this->billing : null,
                    'billing_reason' => $this->billingReason,
                    'technician_id' => $this->technicianId !== '' ? (int) $this->technicianId : null,
                    'notes' => $this->notes,
                    'lead_id' => $this->lead()?->id,
                    'scheduled_at' => $this->type === 'on_site' && $this->visitDate !== '' && $this->visitTime !== '' ? "{$this->visitDate} {$this->visitTime}" : null,
                    'site_address_id' => $this->type === 'on_site' && ctype_digit($this->siteAddress) ? (int) $this->siteAddress : null,
                    'site_address_text' => $this->type === 'on_site' && ! ctype_digit($this->siteAddress) ? $this->siteAddressText : null,
                ], fn (mixed $value): bool => $value !== null && $value !== '')),
            };
        } catch (TransitionNotAllowed $exception) {
            $this->addError($exception->field ?? 'form', $exception->getMessage());
            $this->dispatch('crm-focus-errors');

            return false;
        } catch (AuthorizationException $exception) {
            $this->addError('form', $exception->getMessage());
            $this->dispatch('crm-focus-errors');

            return false;
        }

        if ($this->type === 'pre_sale' && $this->technicianId !== '' && ServiceTicketPolicy::isTechnical($user)) {
            try {
                $workflow->assign($ticket, $user, (int) $this->technicianId);
            } catch (TransitionNotAllowed) {
                // The ticket is open; the technician can be assigned on its page.
            }
        }

        $ticket->refresh();
        $notice = __('service_ui.create.opened', ['number' => $ticket->number]);

        if (! $ticket->isPreSale()) {
            $notice .= ' '.($ticket->contact?->hasTelegram() ? __('service_ui.create.telegram_sent') : __('service_ui.create.telegram_none'));
        }

        session()->flash('status', $notice);
        session()->flash('service_ticket_opened', $ticket->id);
        $this->redirectRoute('crm.service-tickets.show', $ticket);

        return true;
    }

    public function render(): View
    {
        return view('livewire.crm.service.tickets.create', [
            'technicians' => ServiceTicketActions::technicianOptions(),
            'isTechnical' => ServiceTicketPolicy::isTechnical(auth()->user()),
            'addresses' => $this->company?->addresses()->get() ?? collect(),
        ])->title(__('service_ui.create.title'));
    }
}
