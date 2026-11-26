<?php

namespace App\Livewire\Crm\Invoices;

use App\Enums\ClientInvoiceStatus;
use App\Livewire\Crm\Concerns\ChecksEDocuments;
use App\Livewire\Crm\Invoices\Concerns\InvoicePanelActions;
use App\Models\ClientInvoice;
use App\Models\OrderItem;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One client invoice (S11 spec §3.2) on x-crm.document-page: lines on the left (the delivery's accepted goods,
 * read-only, then the service lines; a draft ticks service lines in and out, the D3 lock keeps some ticked), the panel
 * holds the commands, details, due date (editable on a draft), payment, totals, our bank details, the internal note,
 * 1C and history. A draft also gets a sticky bar (Save · Issue…). Viewers (sales manager in order scope, operator,
 * technical-service) see it read-only.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use ChecksEDocuments;
    use InvoicePanelActions;

    public const RELATIONS = [
        'company', 'order.items.product', 'order.salesContract', 'delivery', 'salesContract', 'manager', 'creator',
        'issuer', 'items.orderItem', 'serviceTicket',
    ];

    public ClientInvoice $invoice;

    public string $dueDate = '';

    /** @var list<int> order_items.id of the ticked service lines */
    public array $services = [];

    public string $notes = '';

    public function mount(ClientInvoice $invoice): void
    {
        $this->authorize('view', $invoice);
        $this->invoice = $invoice;
        $this->fillForm();
        $this->notice = session('status');
    }

    protected function panelInvoice(): ?ClientInvoice
    {
        return $this->invoice;
    }

    protected function eDocumentHost(): ?Model
    {
        return $this->invoice;
    }

    #[Computed]
    public function canEdit(): bool
    {
        return auth()->user()->can('update', $this->invoice);
    }

    /**
     * The draft's service lines to tick (spec §3.2): the ones it carries plus the order's unbilled ones, with lock state.
     *
     * @return Collection<int, array{item: OrderItem, locked: bool}>
     */
    #[Computed]
    public function serviceChoices(): Collection
    {
        $order = $this->invoice->order;

        if (! $this->invoice->isDraft() || $order === null) {
            return collect();
        }

        $billing = app(InvoiceBilling::class);
        $own = $this->invoice->items->filter->isService()->pluck('order_item_id')->map(fn ($id): int => (int) $id)->all();
        $locked = $this->servicesLocked();
        $unbilled = $billing->unbilledServiceLines($order)->pluck('id')->all();

        return $order->items
            ->filter(fn (OrderItem $item): bool => in_array($item->id, $own, true) || in_array($item->id, $unbilled, true))
            ->map(fn (OrderItem $item): array => ['item' => $item, 'locked' => $locked])
            ->values();
    }

    /**
     * Service invoices take every service line; a delivery invoice locks them when it completes the order (D3).
     */
    #[Computed]
    public function servicesLocked(): bool
    {
        if ($this->invoice->delivery === null) {
            return true;
        }

        return $this->invoice->order !== null && app(InvoiceBilling::class)->locksServices($this->invoice->order, $this->invoice->delivery);
    }

    /**
     * The draft's total with the current ticks (unsaved), shown live; issued invoices show the stored total.
     *
     * @return array{total: float, vat: float}
     */
    #[Computed]
    public function liveTotals(): array
    {
        if (! $this->invoice->isDraft()) {
            return ['total' => (float) $this->invoice->total, 'vat' => (float) $this->invoice->vat_total];
        }

        $goods = $this->invoice->items->reject->isService();
        $ticked = $this->serviceChoices->filter(fn (array $row): bool => $row['locked'] || in_array($row['item']->id, $this->services, true))->pluck('item');
        $header = DocumentTotals::header($goods->concat($ticked));

        return ['total' => $header['total'], 'vat' => $header['vat_total']];
    }

    public function isDirty(): bool
    {
        if (! $this->invoice->isDraft()) {
            return false;
        }

        $saved = $this->invoice->items->filter->isService()->pluck('order_item_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $current = collect($this->services)->map(fn ($id): int => (int) $id)->sort()->values()->all();

        return $this->dueDate !== $this->dueBaseline()
            || $this->notes !== (string) $this->invoice->notes
            || (! $this->servicesLocked && $saved !== $current);
    }

    public function save(InvoiceWorkflow $workflow): void
    {
        $this->persist($workflow, notice: true);
    }

    protected function beforeIssue(): bool
    {
        return ! $this->isDirty() || $this->persist(app(InvoiceWorkflow::class), notice: false);
    }

    protected function afterInvoiceDeleted(ClientInvoice $invoice): void
    {
        session()->flash('status', __('invoices.delete.flash'));

        if ($invoice->order !== null && $invoice->order->isVisibleTo(auth()->user())) {
            $this->redirectRoute('crm.orders.show', $invoice->order);

            return;
        }

        $this->redirectRoute('crm.invoices');
    }

    protected function afterInvoiceAction(): void
    {
        $this->invoice->refresh();
        $this->resetComputed();
        $this->fillForm();
    }

    private function persist(InvoiceWorkflow $workflow, bool $notice): bool
    {
        $this->authorize('update', $this->invoice);
        $this->resetErrorBag();

        if ($this->dueDate === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dueDate)) {
            $this->addError('dueDate', __('invoices.errors.due_date_required'));

            return false;
        }

        // Only a date the user changed now is checked and saved (it becomes hand-picked). An untouched automatic date
        // is recomputed at Issue; an untouched hand-picked one is checked again there (QA M2).
        $dueChanged = $this->dueDate !== $this->dueBaseline();

        if ($dueChanged && $this->dueDate < today()->format('Y-m-d')) {
            $this->addError('dueDate', __('invoices.errors.due_before_today'));

            return false;
        }

        try {
            $workflow->updateDraft($this->invoice, auth()->user(), [
                ...($dueChanged ? ['due_date' => $this->dueDate] : []),
                'services' => $this->servicesLocked ? [] : array_values(array_map('intval', $this->services)),
                'notes' => $this->notes,
            ]);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());
            $this->invoice->refresh();
            $this->resetComputed();

            return false;
        }

        $this->invoice->refresh();
        $this->resetComputed();
        $this->fillForm();
        $this->dispatch('crm-guard-clean');

        if ($notice) {
            $this->notice = __('invoices.flash.saved');
        }

        return true;
    }

    private function fillForm(): void
    {
        $this->invoice->load(self::RELATIONS);
        $this->dueDate = $this->dueBaseline();
        $this->notes = (string) $this->invoice->notes;
        $this->services = $this->invoice->items->filter->isService()->pluck('order_item_id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * What the date field shows when opened: the hand-picked date, else the date Issue would set today (D1).
     */
    private function dueBaseline(): string
    {
        return $this->invoice->effectiveDueDate()?->format('Y-m-d') ?? '';
    }

    private function resetComputed(): void
    {
        unset($this->serviceChoices, $this->servicesLocked, $this->liveTotals, $this->canEdit);
    }

    public function render(): View
    {
        $this->invoice->load([...self::RELATIONS, 'allocations.payment', 'allocations.creator', 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')]);

        return view('livewire.crm.invoices.show', [
            'statusEnum' => ClientInvoiceStatus::class,
        ])->title($this->invoice->displayNumber());
    }
}
