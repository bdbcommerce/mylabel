<?php

namespace App\Livewire\Crm\Purchasing\GoodsReceipts;

use App\Enums\CompanyStatus;
use App\Enums\ExpenseAllocationMethod;
use App\Enums\GoodsReceiptExpenseType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrderItem;
use App\Services\Documents\GoodsReceiptView;
use App\Services\Documents\GoodsReceiptWorkflow;
use App\Services\Documents\PurchaseOrderExpectations;
use App\Services\Documents\Quantity;
use App\Services\Documents\ReceiptExpenseAllocator;
use App\Services\Documents\TransitionNotAllowed;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One goods receipt, every state on one URL (S12 spec §3.5–§3.7, Q2):
 *
 * - draft (not waiting), for goods-receipts.manage: counting form — accepted / rejected per PO line (≤ open qty, D5),
 *   reject reason, condition, supplier warranty, serial scan / paste list for serialized products (trim + case only,
 *   user decision), received date + time (B3, warning past 7 days), Save (Ctrl/⌘+S), Submit for approval…, Delete;
 * - waiting: read-only lines, Withdraw (submitter / admin); for an approver the expenses card (add / edit / delete in
 *   a dialog: type, amount incl. VAT, VAT 12 % or 0 % (B1), provider company or free text, document no. + date, split
 *   method; weight refused without weights, by-hand shares must add up) and the landed-cost preview computed by the
 *   server (GoodsReceiptView), then Return… / Approve…;
 * - posted / cancelled: read-only, stored allocations, Cancel… (admin), the receiving sheet.
 *
 * Expenses and landed cost only for money roles (GoodsReceiptPolicy::viewMoney): server-side, never in the payload of
 * others. Every command goes through GoodsReceiptWorkflow (authorised there on the locked rows).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public GoodsReceipt $receipt;

    public ?string $notice = null;

    /**
     * @var list<array{purchase_order_item_id: int, qty_received: string, qty_rejected: string, reject_reason_code: string, reject_reason_text: string, condition: string, supplier_warranty_months: string, serials: list<string>}>
     */
    public array $lines = [];

    public string $receivedAt = '';

    public string $deliveryNote = '';

    public string $notes = '';

    public bool $expenseOpen = false;

    public ?int $expenseId = null;

    /**
     * @var array{type: string, type_text: string, amount: string, vat_rate: string, provider_mode: string, provider_company_id: string, provider_name: string, document_number: string, document_date: string, allocation_method: string, manual_shares: array<int|string, string>}
     */
    public array $expense = [];

    /** @var list<string> */
    public array $expenseWarnings = [];

    /**
     * Server serial errors per line index, by serial (review M3: shown beside the serial in the line dialog).
     *
     * @var array<int, array<string, string>>
     */
    public array $serialErrors = [];

    public function mount(GoodsReceipt $receipt): void
    {
        $this->authorize('view', $receipt);
        $this->receipt = $receipt;
        $this->notice = session('status');
        $this->fillFromModel();
        $this->resetExpenseForm();
    }

    private function fillFromModel(): void
    {
        $this->receipt->load('items');
        $this->receivedAt = $this->receipt->received_at?->copy()->setTimezone(config('app.timezone'))->format('Y-m-d\TH:i') ?? '';
        $this->deliveryNote = (string) $this->receipt->supplier_delivery_note;
        $this->notes = (string) $this->receipt->notes;
        $this->lines = $this->receipt->items->sortBy('line_no')->map(fn (GoodsReceiptItem $item): array => [
            'purchase_order_item_id' => (int) $item->purchase_order_item_id,
            'qty_received' => self::plain($item->qty_received),
            'qty_rejected' => self::plain($item->qty_rejected),
            'reject_reason_code' => (string) $item->reject_reason_code?->value,
            'reject_reason_text' => (string) $item->reject_reason_text,
            'condition' => (string) ($item->condition?->value ?? 'new'),
            'supplier_warranty_months' => $item->supplier_warranty_months === null ? '' : (string) $item->supplier_warranty_months,
            'serials' => $item->serialList(),
        ])->values()->all();
    }

    /**
     * PO lines by id (name, sku, unit, serialized, ordered) for the rows.
     *
     * @return Collection<int, PurchaseOrderItem>
     */
    #[Computed]
    public function poItems(): Collection
    {
        return PurchaseOrderItem::query()->where('purchase_order_id', $this->receipt->purchase_order_id)->with('product')->orderBy('line_no')->get()->keyBy('id');
    }

    /**
     * Open qty per PO line for this receipt (its own qty counts as open again).
     *
     * @return array<int, float>
     */
    #[Computed]
    public function open(): array
    {
        $po = $this->receipt->purchaseOrder()->firstOrFail();

        return array_map(fn (int $milli): float => Quantity::fromMilli($milli), app(GoodsReceiptWorkflow::class)->openQuantities($po, $this->poItems->values(), $this->receipt));
    }

    public function canEdit(): bool
    {
        return auth()->user()->can('update', $this->receipt);
    }

    public function money(): bool
    {
        return GoodsReceiptView::showsMoney(auth()->user(), $this->receipt);
    }

    public function save(GoodsReceiptWorkflow $workflow): bool
    {
        $this->authorize('update', $this->receipt);
        $this->resetErrorBag();

        try {
            $workflow->update($this->receipt, auth()->user(), [
                'received_at' => $this->receivedAt === '' ? null : Carbon::parse($this->receivedAt, config('app.timezone')),
                'supplier_delivery_note' => $this->deliveryNote,
                'notes' => $this->notes,
            ], array_map(fn (array $line): array => [
                ...$line,
                'reject_reason_code' => $line['reject_reason_code'] ?: null,
                'supplier_warranty_months' => $line['supplier_warranty_months'] === '' ? null : $line['supplier_warranty_months'],
                'serials' => array_values(array_filter(array_map('trim', $line['serials']), fn (string $serial): bool => $serial !== '')),
            ], $this->lines));
        } catch (TransitionNotAllowed $exception) {
            $this->addError($this->errorKey($exception), $exception->getMessage());

            return false;
        }

        $this->refreshReceipt(__('purchasing.flash.saved'));
        $this->dispatch('crm-guard-clean');

        return true;
    }

    public function submitReceipt(GoodsReceiptWorkflow $workflow): ?string
    {
        if (! $this->save($workflow)) {
            // A line error is shown on the row and linked from the summary: close the dialog. Others stay in it.
            return $this->getErrorBag()->has('transition') ? $this->getErrorBag()->first('transition') : null;
        }

        return $this->run(fn () => $workflow->submit($this->receipt, auth()->user()), __('purchasing.flash.gr_submitted'));
    }

    public function deleteReceipt(GoodsReceiptWorkflow $workflow): ?string
    {
        $poId = $this->receipt->purchase_order_id;
        $error = $this->run(fn () => $workflow->delete($this->receipt, auth()->user()), __('purchasing.flash.deleted'), refresh: false);

        if ($error === null) {
            session()->flash('status', __('purchasing.flash.deleted'));
            $this->redirectRoute('crm.purchase-orders.show', $poId, navigate: false);
        }

        return $error;
    }

    public function withdrawReceipt(GoodsReceiptWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->withdraw($this->receipt, auth()->user()), __('purchasing.flash.withdrawn'));
    }

    public function returnReceipt(GoodsReceiptWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->run(fn () => $workflow->returnToDraft($this->receipt, auth()->user(), $reason), __('purchasing.flash.returned'));
    }

    public function approveReceipt(GoodsReceiptWorkflow $workflow): ?string
    {
        return $this->run(function () use ($workflow): void {
            $warnings = $workflow->approve($this->receipt, auth()->user())['warnings'];
            $this->expenseWarnings = $warnings;
        }, __('purchasing.flash.gr_approved'));
    }

    public function cancelReceipt(GoodsReceiptWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->run(fn () => $workflow->cancel($this->receipt, auth()->user(), $reason), __('purchasing.flash.gr_cancelled'));
    }

    public function newExpense(): void
    {
        $this->authorize('manageExpenses', $this->receipt);
        $this->resetExpenseForm();
        $this->expenseOpen = true;
    }

    public function editExpense(int $expenseId): void
    {
        $this->authorize('manageExpenses', $this->receipt);
        $expense = $this->receipt->expenses()->findOrFail($expenseId);
        $this->resetErrorBag();
        $this->expenseId = $expense->id;
        $this->expense = [
            'type' => $expense->type->value,
            'type_text' => (string) $expense->type_text,
            'amount' => self::plain($expense->amount),
            'vat_rate' => self::plain($expense->vat_rate),
            'provider_mode' => $expense->provider_company_id ? 'company' : 'name',
            'provider_company_id' => (string) ($expense->provider_company_id ?? ''),
            'provider_name' => (string) $expense->provider_name,
            'document_number' => (string) $expense->document_number,
            'document_date' => $expense->document_date?->toDateString() ?? '',
            'allocation_method' => $expense->allocation_method->value,
            'manual_shares' => array_map(fn ($share): string => (string) $share, (array) ($expense->manual_shares ?? [])),
        ];
        $this->expenseOpen = true;
    }

    public function closeExpense(): void
    {
        $this->expenseOpen = false;
        $this->resetErrorBag('expense');
    }

    public function saveExpense(GoodsReceiptWorkflow $workflow): void
    {
        $this->authorize('manageExpenses', $this->receipt);
        $this->resetErrorBag();
        $input = [
            'type' => $this->expense['type'],
            'type_text' => $this->expense['type_text'],
            'amount' => self::digits($this->expense['amount']),
            'vat_rate' => $this->expense['vat_rate'],
            'provider_company_id' => $this->expense['provider_mode'] === 'company' ? $this->expense['provider_company_id'] : null,
            'provider_name' => $this->expense['provider_mode'] === 'name' ? $this->expense['provider_name'] : null,
            'document_number' => $this->expense['document_number'],
            'document_date' => $this->expense['document_date'],
            'allocation_method' => $this->expense['allocation_method'],
            'manual_shares' => array_map(fn ($share): string => self::digits($share), $this->expense['manual_shares']),
        ];

        try {
            $result = $this->expenseId === null
                ? $workflow->addExpense($this->receipt, auth()->user(), $input)
                : $workflow->updateExpense($this->receipt->expenses()->findOrFail($this->expenseId), auth()->user(), $input);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('expense', $exception->getMessage());

            if ($exception->field !== null && str_starts_with($exception->field, 'expense:')) {
                $this->addError('expense.'.substr($exception->field, 8), $exception->getMessage());
            }

            return;
        }

        $this->expenseWarnings = $result['warnings'];
        $this->expenseOpen = false;
        $this->refreshReceipt(__('purchasing.flash.expense_saved'));
    }

    public function deleteExpense(GoodsReceiptWorkflow $workflow, int $expenseId): ?string
    {
        $expense = $this->receipt->expenses()->find($expenseId);

        return $expense === null ? null : $this->run(fn () => $workflow->deleteExpense($expense, auth()->user()), __('purchasing.flash.expense_deleted'));
    }

    /**
     * Companies an expense may be billed by (addendum §5): transport / other / supplier, approved, not archived.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function providers(): Collection
    {
        return Company::query()->where('registration_status', RegistrationStatus::Approved)
            ->where(fn ($query) => $query->where('is_transport', true)->orWhere('is_other', true)->orWhere('is_supplier', true))
            ->orderBy('legal_name')->get(['id', 'legal_name', 'short_name', 'status', 'external_1c_id', 'is_transport', 'is_other', 'is_supplier']);
    }

    /**
     * Products of accepted lines without a weight: the weight method is disabled with them listed.
     *
     * @return list<string>
     */
    public function missingWeights(): array
    {
        return ReceiptExpenseAllocator::missingWeights($this->receipt->items()->with(['product', 'purchaseOrderItem'])->get());
    }

    private function resetExpenseForm(): void
    {
        $this->expenseId = null;
        $this->expense = [
            'type' => GoodsReceiptExpenseType::Delivery->value, 'type_text' => '', 'amount' => '', 'vat_rate' => '12',
            'provider_mode' => 'company', 'provider_company_id' => '', 'provider_name' => '', 'document_number' => '',
            'document_date' => '', 'allocation_method' => ExpenseAllocationMethod::Value->value, 'manual_shares' => [],
        ];
    }

    /**
     * @param  Closure(): mixed  $action
     */
    private function run(Closure $action, string $notice, bool $refresh = true): ?string
    {
        $this->resetErrorBag('transition');

        try {
            $action();
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        if ($refresh) {
            $this->refreshReceipt($notice);
        }

        return null;
    }

    private function refreshReceipt(string $notice): void
    {
        $this->receipt->refresh();
        $this->fillFromModel();
        unset($this->open, $this->poItems);
        $this->serialErrors = [];
        $this->notice = $notice;
    }

    /**
     * Where a refused save / submit belongs (review M3): a line's input ("lines.{i}.{part}"), a serial (its line's
     * serials, the serial flagged in the dialog), the received date, or the page.
     */
    private function errorKey(TransitionNotAllowed $exception): string
    {
        $this->serialErrors = [];
        $field = (string) $exception->field;

        if (preg_match('/^(line|serial):(\d+):(.+)$/', $field, $match) !== 1) {
            return $field === 'received_at' ? 'receivedAt' : 'transition';
        }

        $index = collect($this->lines)->search(fn (array $line): bool => (int) $line['purchase_order_item_id'] === (int) $match[2]);

        if ($index === false) {
            return 'transition';
        }

        if ($match[1] === 'serial') {
            $this->serialErrors[$index][$match[3]] = $exception->getMessage();

            return "lines.{$index}.serials";
        }

        return "lines.{$index}.{$match[3]}";
    }

    /**
     * The summary link of an error key: the input to focus, and whether it sits in the line dialog.
     *
     * @return array{target: string, dialog: ?int}
     */
    public static function errorTarget(string $key): array
    {
        if (preg_match('/^lines\.(\d+)\.(qty_received|qty_rejected|reason|condition|warranty|serials)$/', $key, $match) === 1) {
            return match ($match[2]) {
                'qty_received' => ['target' => "gr-accepted-{$match[1]}", 'dialog' => null],
                'qty_rejected' => ['target' => "gr-rejected-{$match[1]}", 'dialog' => null],
                default => ['target' => "gr-line-title-{$match[1]}", 'dialog' => (int) $match[1]],
            };
        }

        return ['target' => $key === 'receivedAt' ? 'gr-received-at' : 'gr-lines', 'dialog' => null];
    }

    private static function digits(mixed $value): string
    {
        return preg_replace('/[\s\x{00A0}]+/u', '', (string) $value) ?? '';
    }

    private static function plain(float|int|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    /**
     * PO status after approving (for the Approve confirm): received if every line is then fully accepted.
     */
    public function poStatusAfterApproval(): PurchaseOrderStatus
    {
        $received = app(PurchaseOrderExpectations::class)->receivedQuantities([$this->receipt->purchase_order_id]);
        $mine = $this->receipt->items->groupBy('purchase_order_item_id')->map(fn ($items): int => $items->sum(fn ($item): int => Quantity::milli($item->qty_received)));
        $all = $this->poItems->every(fn (PurchaseOrderItem $item): bool => ($received[$item->id] ?? 0) + ($mine[$item->id] ?? 0) >= Quantity::milli($item->qty));

        return $all ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartiallyReceived;
    }

    public function render(): View
    {
        $this->receipt->load([
            'purchaseOrder', 'company' => fn ($query) => $query->withTrashed(), 'warehouse', 'receiver:id,name', 'submitter:id,name', 'approver:id,name',
            'items.equipment', 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);
        $money = $this->money();
        $view = app(GoodsReceiptView::class);

        return view('livewire.crm.purchasing.goods-receipts.show', [
            'money' => $money,
            'editing' => $this->canEdit(),
            'expenses' => $money ? $this->receipt->expenses()->with(['provider', 'allocations'])->get() : collect(),
            'landed' => $money ? $view->landedCost($this->receipt) : null,
            'blockedStatus' => CompanyStatus::Blocked,
        ])->title($this->receipt->number);
    }
}
