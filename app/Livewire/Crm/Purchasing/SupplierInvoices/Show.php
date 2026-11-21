<?php

namespace App\Livewire\Crm\Purchasing\SupplierInvoices;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Enums\ProductStatus;
use App\Enums\RegistrationStatus;
use App\Enums\SupplierInvoiceCheck;
use App\Enums\SupplierInvoiceLineType;
use App\Models\Company;
use App\Models\GoodsReceiptExpense;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierProductAlias;
use App\Models\User;
use App\Services\Documents\Quantity;
use App\Services\Documents\SupplierInvoiceMatcher;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Documents\SupplierProductAliases;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\SupplierInvoiceSync;
use App\Services\Payments\PaymentAllocations;
use App\Services\Payments\SupplierInvoicePayments;
use App\Services\Search\SearchTerm;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One supplier invoice, every state on one URL (S13 Part C spec §3.2–§3.7, addendum §9): the Telegram file beside the
 * read values; "why it wasn't approved automatically" from the stored checks; header + lines editable by
 * supplier-invoices.manage while new / needs review and not being read (the line dialog links a product, optionally
 * saving a dictionary entry, and a PO line or a receipt expense); the commands of the state (confirm, send with
 * exceptions, prepayment, approve, approve anyway, send back, reopen, reject, read again, reviewed); the payments
 * section from approval (allocate / remove for payments.manage); the 1C state from approval; history.
 *
 * Every command goes through SupplierInvoiceWorkflow / SupplierProductAliases / SupplierInvoicePayments /
 * PaymentAllocations, which authorise on the locked rows; this component only picks the buttons. 404 without
 * supplier-invoices.view. The PO investment tag is never read here.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    public SupplierInvoice $invoice;

    public ?string $notice = null;

    /**
     * @var array{company_id: string, supplier_number: string, supplier_date: string, currency: string, due_date: string}
     */
    public array $header = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $lines = [];

    public ?int $editLine = null;

    /**
     * @var array<string, mixed>
     */
    public array $draft = [];

    public string $productSearch = '';

    public ?int $productId = null;

    public bool $remember = true;

    public string $allocatePaymentId = '';

    public string $allocateAmount = '';

    public function mount(SupplierInvoice $invoice): void
    {
        abort_unless(auth()->user()->can('view', $invoice), 404);
        $this->invoice = $invoice;
        $this->fillFromModel();
    }

    private function fillFromModel(): void
    {
        $this->invoice->load('items');
        $this->header = [
            'company_id' => (string) ($this->invoice->company_id ?? ''),
            'supplier_number' => (string) $this->invoice->supplier_number,
            'supplier_date' => $this->invoice->supplier_date?->toDateString() ?? '',
            'currency' => (string) ($this->invoice->currency ?: 'UZS'),
            'due_date' => $this->invoice->due_date?->toDateString() ?? '',
        ];
        $this->lines = $this->invoice->items->sortBy('line_no')->values()->map(fn (SupplierInvoiceItem $item): array => [
            'line_no' => (int) $item->line_no,
            'line_type' => $item->line_type->value,
            'product_id' => $item->product_id === null ? null : (int) $item->product_id,
            'purchase_order_item_id' => $item->purchase_order_item_id === null ? '' : (string) $item->purchase_order_item_id,
            'goods_receipt_expense_id' => $item->goods_receipt_expense_id === null ? '' : (string) $item->goods_receipt_expense_id,
            'name' => (string) $item->name,
            'raw_description' => (string) $item->raw_description,
            'sku' => (string) $item->sku,
            'unit' => (string) $item->unit,
            'qty' => self::plain($item->qty),
            'line_total' => self::plain($item->line_total),
            'vat_rate' => self::plain($item->vat_rate),
            'vat_amount' => $item->vat_amount_read === null ? '' : self::plain($item->vat_amount_read),
        ])->all();
    }

    public function canEdit(): bool
    {
        return auth()->user()->can('update', $this->invoice) && ! SupplierInvoiceWorkflow::isReadingNow($this->invoice);
    }

    public function beingRead(): bool
    {
        return SupplierInvoiceWorkflow::isReadingNow($this->invoice);
    }

    /**
     * The stored failed checks (review_reasons), as the workflow last wrote them.
     *
     * @return list<array<string, mixed>>
     */
    public function checks(): array
    {
        return array_values((array) $this->invoice->review_reasons);
    }

    /**
     * Approved suppliers for the "Change supplier" select (never investor-only companies: is_supplier is required).
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function suppliers(): Collection
    {
        return Company::query()->where('is_supplier', true)->where('registration_status', RegistrationStatus::Approved)
            ->orderBy('legal_name')->get(['id', 'legal_name', 'short_name', 'tax_id']);
    }

    /**
     * The supplier's open PO lines (billable POs) with ordered / received / invoiced elsewhere / RNI, by id.
     *
     * @return Collection<int, array{id: int, po: string, line_no: int, product_id: int, name: string, unit: string, ordered: float, received: float, invoiced: float, rni: float, vat_rate: float, unit_price: float}>
     */
    #[Computed]
    public function poLines(): Collection
    {
        $companyId = $this->invoice->company_id;
        $linked = $this->invoice->items->pluck('purchase_order_item_id')->filter()->map(fn ($id): int => (int) $id)->all();
        $items = PurchaseOrderItem::query()->with('purchaseOrder:id,number,company_id,status')
            ->where(fn ($query) => $query->whereIn('id', $linked ?: [0])->orWhereHas('purchaseOrder', fn ($po) => $po->where('company_id', $companyId ?? 0)
                ->whereIn('status', array_map(fn ($status) => $status->value, SupplierInvoiceMatcher::BILLABLE_PO_STATUSES))))
            ->orderBy('purchase_order_id')->orderBy('line_no')->get();
        $ids = $items->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $matcher = app(SupplierInvoiceMatcher::class);
        $received = $matcher->receivedQuantities($ids);
        // Open: what is left for this invoice (itself left out). Committed: it takes its own qty, so count it (QA nit).
        $invoiced = $matcher->invoicedQuantities($ids, $this->invoice->isCommitted() ? null : $this->invoice->id);

        return $items->mapWithKeys(fn (PurchaseOrderItem $item): array => [(int) $item->id => [
            'id' => (int) $item->id,
            'po' => (string) $item->purchaseOrder?->number,
            'line_no' => (int) $item->line_no,
            'product_id' => (int) $item->product_id,
            'name' => (string) $item->name,
            'unit' => (string) $item->unit,
            'ordered' => (float) $item->qty,
            'received' => Quantity::fromMilli($received[$item->id] ?? 0),
            'invoiced' => Quantity::fromMilli($invoiced[$item->id] ?? 0),
            'rni' => Quantity::fromMilli(max(0, ($received[$item->id] ?? 0) - ($invoiced[$item->id] ?? 0))),
            'vat_rate' => (float) $item->vat_rate,
            'unit_price' => (float) $item->qty > 0 ? (float) $item->line_total / (float) $item->qty : 0.0,
        ]]);
    }

    /**
     * Approved (posted) receipt expenses this supplier billed, for expense lines.
     *
     * @return Collection<int, GoodsReceiptExpense>
     */
    #[Computed]
    public function expenses(): Collection
    {
        if ($this->invoice->company_id === null) {
            return collect();
        }

        return GoodsReceiptExpense::query()->with('goodsReceipt:id,number,status')
            ->where('provider_company_id', $this->invoice->company_id)->whereNull('cancelled_at')
            ->whereHas('goodsReceipt', fn ($query) => $query->where('status', GoodsReceiptStatus::Posted))
            ->orderByDesc('id')->limit(50)->get()->keyBy('id');
    }

    /**
     * The product combobox of the line dialog (search rule: 3 characters, 20 results; archived ones listed disabled).
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        $term = SearchTerm::clean($this->productSearch);

        if (! SearchTerm::isLongEnough($term)) {
            return collect();
        }

        $query = Product::query();
        SearchTerm::apply($query, $term, fn ($query, string $part) => $query->listSearch($part));

        return $query->orderBy('name')->limit(20)->get(['id', 'name', 'sku', 'status']);
    }

    public function save(SupplierInvoiceWorkflow $workflow): bool
    {
        $this->resetErrorBag();

        if (! $this->canEdit()) {
            throw new AuthorizationException;
        }

        try {
            $workflow->update($this->invoice, auth()->user(), [
                'company_id' => $this->header['company_id'] === '' ? null : (int) $this->header['company_id'],
                'supplier_number' => $this->header['supplier_number'],
                'supplier_date' => $this->header['supplier_date'],
                'currency' => $this->header['currency'],
                'due_date' => $this->header['due_date'],
            ], array_map(fn (array $line): array => self::lineInput($line), $this->lines));
        } catch (TransitionNotAllowed $exception) {
            $this->addError($this->errorKey($exception), $exception->getMessage());

            return false;
        }

        $this->refreshInvoice(__('supplier_invoices.ui.flash.saved'));
        $this->dispatch('crm-guard-clean');

        return true;
    }

    public function openLine(int $index): void
    {
        abort_unless(isset($this->lines[$index]), 404);
        $this->resetErrorBag('draft');
        $this->editLine = $index;
        $this->draft = $this->lines[$index];
        $this->productId = $this->draft['product_id'];
        $this->productSearch = '';
        $this->remember = true;
    }

    public function closeLine(): void
    {
        if ($this->editLine !== null) {
            // Design review minor 2: focus goes back to the line's button once the dialog is gone.
            $this->dispatch('si-line-closed', index: $this->editLine);
        }

        $this->editLine = null;
        $this->draft = [];
        $this->resetErrorBag('draft');
    }

    public function useSuggestion(int $productId): void
    {
        $this->productId = $productId;
    }

    /**
     * "Qoʻllash", the dialog's one commit (design review M1): the values go into the page's lines; when another
     * product was picked the page is saved and the line linked through SupplierProductAliases::linkLine (with
     * "Lugʻatga saqlash": the dictionary entry + every waiting line with that text), then the PO line is picked by
     * the evaluation. Without a product change nothing is saved until Save.
     */
    public function applyLine(SupplierInvoiceWorkflow $workflow, SupplierProductAliases $aliases): void
    {
        if ($this->editLine === null || ! $this->canEdit()) {
            return;
        }

        $this->resetErrorBag('draft');

        foreach (['qty', 'line_total', 'vat_rate'] as $field) {
            $value = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], (string) ($this->draft[$field] ?? ''));

            if (! is_numeric($value) || (float) $value < 0) {
                $this->addError("draft.{$field}", __('supplier_invoices.ui.line.invalid'));
            }

            $this->draft[$field] = $value;
        }

        $line = $this->draft;
        $goods = $line['line_type'] !== SupplierInvoiceLineType::Expense->value;
        $relink = $goods && $this->productId !== null && $this->productId !== $this->lines[$this->editLine]['product_id'];
        $product = $relink ? Product::query()->find($this->productId) : null;

        if ($relink && ($product === null || $product->status === ProductStatus::Archived)) {
            $this->addError('draft.product', __('supplier_invoices.errors.product_archived'));
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        if (! $goods) {
            $line['purchase_order_item_id'] = '';
            $line['product_id'] = null;
        } else {
            $line['goods_receipt_expense_id'] = '';
            $poLine = $line['purchase_order_item_id'] === '' ? null : ($this->poLines[(int) $line['purchase_order_item_id']] ?? null);

            if ($poLine !== null && $line['product_id'] === null && ! $relink) {
                $line['product_id'] = $poLine['product_id'];
            }
        }

        $this->lines[$this->editLine] = $line;

        if (! $relink) {
            $this->closeLine();
            $this->dispatch('crm-guard-dirty');

            return;
        }

        $lineNo = (int) $line['line_no'];

        if (! $this->save($workflow)) {
            return;
        }

        try {
            $result = $aliases->linkLine(auth()->user(), $this->invoice->items()->where('line_no', $lineNo)->firstOrFail(), $product, $this->remember && $this->invoice->company_id !== null);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('draft.product', $exception->getMessage());

            return;
        }

        $others = count(array_diff($result['invoices'], [$this->invoice->id]));
        $this->closeLine();
        $this->refreshInvoice($result['alias'] !== null
            ? trans_choice('supplier_invoices.ui.flash.linked_remembered', $others, ['product' => $product->name, 'count' => $others])
            : __('supplier_invoices.ui.flash.linked', ['product' => $product->name]));
    }

    /**
     * The same commit as "Qoʻllash" (kept for callers that only link).
     */
    public function linkProduct(SupplierInvoiceWorkflow $workflow, SupplierProductAliases $aliases): void
    {
        $this->applyLine($workflow, $aliases);
    }

    /**
     * How many other waiting invoices of this supplier carry the open line's text (the "remember" hint).
     */
    public function sameTextElsewhere(): int
    {
        if ($this->editLine === null || $this->invoice->company_id === null) {
            return 0;
        }

        $item = $this->invoice->items->firstWhere('line_no', $this->lines[$this->editLine]['line_no'] ?? 0);

        if ($item === null) {
            return 0;
        }

        $row = app(SupplierProductAliases::class)->unmatched()->first(fn (array $row): bool => $row['company_id'] === $this->invoice->company_id
            && $row['key'] === SupplierProductAlias::keyFor(SupplierInvoiceMatcher::lineText($item)));

        return $row === null ? 0 : count(array_diff($row['invoices'], [$this->invoice->number]));
    }

    public function confirmMatch(SupplierInvoiceWorkflow $workflow, string $comment = ''): ?string
    {
        if ($this->canEdit() && ! $this->save($workflow)) {
            return $this->firstError();
        }

        $refusal = $this->run(fn () => $workflow->confirmMatch($this->invoice, auth()->user(), $comment === '' ? null : $comment), __('supplier_invoices.ui.flash.confirmed'));

        // Design review F2: the plain button has no dialog to show a refusal in; the page error summary does.
        if ($refusal !== null && $comment === '') {
            $this->addError('transition', $refusal);
        }

        return $refusal;
    }

    public function markPrepayment(SupplierInvoiceWorkflow $workflow, string $reason = ''): ?string
    {
        if ($this->canEdit() && ! $this->save($workflow)) {
            return $this->firstError();
        }

        return $this->run(fn () => $workflow->markPrepayment($this->invoice, auth()->user(), $reason), __('supplier_invoices.ui.flash.prepayment_marked'));
    }

    public function unmarkPrepayment(SupplierInvoiceWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->unmarkPrepayment($this->invoice, auth()->user()), __('supplier_invoices.ui.flash.prepayment_unmarked'));
    }

    public function approve(SupplierInvoiceWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->approve($this->invoice, auth()->user()), __('supplier_invoices.ui.flash.approved'));
    }

    public function approveAnyway(SupplierInvoiceWorkflow $workflow, string $reason = '', bool $bankConfirmed = false): ?string
    {
        return $this->run(fn () => $workflow->approveAnyway($this->invoice, auth()->user(), $reason, $bankConfirmed), __('supplier_invoices.ui.flash.approved'));
    }

    public function sendBack(SupplierInvoiceWorkflow $workflow, string $comment = ''): ?string
    {
        return $this->run(fn () => $workflow->sendBack($this->invoice, auth()->user(), $comment), __('supplier_invoices.ui.flash.sent_back'));
    }

    public function reopen(SupplierInvoiceWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->run(fn () => $workflow->reopen($this->invoice, auth()->user(), $reason), __('supplier_invoices.ui.flash.reopened'));
    }

    public function reject(SupplierInvoiceWorkflow $workflow, string $code = '', string $text = ''): ?string
    {
        return $this->run(fn () => $workflow->reject($this->invoice, auth()->user(), $code, $text), __('supplier_invoices.ui.flash.rejected'));
    }

    public function reparse(SupplierInvoiceWorkflow $workflow): ?string
    {
        return $this->run(fn () => $workflow->requestReparse($this->invoice, auth()->user()), __('supplier_invoices.ui.flash.reparse'));
    }

    public function reviewDifferences(SupplierInvoiceWorkflow $workflow, string $comment = ''): ?string
    {
        return $this->run(fn () => $workflow->reviewGoodsMismatch($this->invoice, auth()->user(), $comment), __('supplier_invoices.ui.flash.reviewed'));
    }

    /**
     * Outgoing confirmed UZS payments to this supplier that may still pay it (SupplierInvoicePayments::refusal()).
     *
     * @return Collection<int, Payment>
     */
    #[Computed]
    public function payableWith(): Collection
    {
        if ($this->invoice->company_id === null || ! in_array($this->invoice->status, SupplierInvoice::PAYABLE_STATUSES, true) || ! auth()->user()->can('payments.manage')) {
            return collect();
        }

        return Payment::query()->where('company_id', $this->invoice->company_id)
            ->where('direction', PaymentDirection::Outgoing)->where('status', PaymentStatus::Confirmed)
            ->where('unallocated_amount', '>', 0)->orderBy('paid_at')->get()
            ->filter(fn (Payment $payment): bool => SupplierInvoicePayments::refusal($payment) === null)->values();
    }

    public function allocate(SupplierInvoicePayments $payments): ?string
    {
        $payment = Payment::query()->find($this->allocatePaymentId);

        if ($payment === null) {
            return __('supplier_invoices.ui.payments.pick');
        }

        return $this->run(function () use ($payments, $payment): void {
            $payments->allocate($payment, auth()->user(), [$this->invoice->id => $this->allocateAmount]);
            $this->allocatePaymentId = '';
            $this->allocateAmount = '';
        }, __('supplier_invoices.ui.flash.allocated'));
    }

    public function removeAllocation(PaymentAllocations $allocations, int $allocationId, string $reason = ''): ?string
    {
        $allocation = PaymentAllocation::query()->whereKey($allocationId)
            ->where('allocatable_type', $this->invoice->getMorphClass())->where('allocatable_id', $this->invoice->id)->first();

        if ($allocation === null) {
            return __('payments.allocate.errors.already_removed');
        }

        return $this->run(fn () => $allocations->remove($allocation, auth()->user(), $reason), __('supplier_invoices.ui.flash.allocation_removed'));
    }

    /**
     * The group message link (t.me/c/… for a supergroup id -100…), or null.
     */
    public static function messageLink(?int $chatId, ?int $messageId): ?string
    {
        if ($chatId === null || $messageId === null || ! str_starts_with((string) $chatId, '-100')) {
            return null;
        }

        return 'https://t.me/c/'.substr((string) $chatId, 4).'/'.$messageId;
    }

    /**
     * The jump target of a check (spec §5): ['line' => index] opens the line dialog, ['field' => id] focuses a field.
     *
     * @param  array<string, mixed>  $check
     * @return array{line?: int, field?: string}
     */
    public function checkTarget(array $check): array
    {
        if (isset($check['line'])) {
            $index = collect($this->lines)->search(fn (array $line): bool => (int) $line['line_no'] === (int) $check['line']);

            return $index === false ? [] : ['line' => (int) $index];
        }

        $field = match ($check['code'] ?? null) {
            SupplierInvoiceCheck::UnknownSupplier->value, SupplierInvoiceCheck::SupplierNotSupplier->value => 'si-company',
            SupplierInvoiceCheck::MissingNumber->value, SupplierInvoiceCheck::Duplicate->value => 'si-number',
            SupplierInvoiceCheck::MissingDate->value => 'si-date',
            SupplierInvoiceCheck::ForeignCurrency->value => 'si-currency',
            SupplierInvoiceCheck::BankMismatch->value, SupplierInvoiceCheck::BankMissing->value => 'si-bank',
            SupplierInvoiceCheck::TotalsMismatch->value => 'si-totals',
            default => null,
        };

        return $field === null ? [] : ['field' => $field];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function lineInput(array $line): array
    {
        $goods = $line['line_type'] !== SupplierInvoiceLineType::Expense->value;

        return [
            'line_type' => $line['line_type'],
            'product_id' => $goods ? $line['product_id'] : null,
            'purchase_order_item_id' => $goods && $line['purchase_order_item_id'] !== '' ? (int) $line['purchase_order_item_id'] : null,
            'goods_receipt_expense_id' => ! $goods && $line['goods_receipt_expense_id'] !== '' ? (int) $line['goods_receipt_expense_id'] : null,
            'name' => $line['name'],
            'raw_description' => $line['raw_description'],
            'sku' => $line['sku'],
            'unit' => $line['unit'],
            'qty' => $line['qty'],
            'line_total' => $line['line_total'],
            'vat_rate' => $line['vat_rate'],
            'vat_amount' => $line['vat_amount'] === '' ? null : $line['vat_amount'],
        ];
    }

    /**
     * @param  Closure(): mixed  $action
     */
    private function run(Closure $action, string $notice): ?string
    {
        $this->resetErrorBag('transition');

        try {
            $action();
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->refreshInvoice($notice);

        return null;
    }

    private function firstError(): string
    {
        return (string) collect($this->getErrorBag()->all())->first();
    }

    private function refreshInvoice(string $notice): void
    {
        $this->invoice->refresh();
        $this->fillFromModel();
        unset($this->poLines, $this->expenses, $this->payableWith);
        $this->notice = $notice;
    }

    /**
     * A refused save's place: a header field, a line ("lines.{i}"), or the page.
     */
    private function errorKey(TransitionNotAllowed $exception): string
    {
        $field = (string) $exception->field;

        if (preg_match('/^line:(\d+):/', $field, $match) === 1) {
            return 'lines.'.((int) $match[1] - 1);
        }

        return in_array($field, ['company_id', 'supplier_number', 'supplier_date', 'currency', 'due_date'], true) ? "header.{$field}" : 'transition';
    }

    private static function plain(float|int|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    public function render(): View
    {
        $this->invoice->load([
            'company' => fn ($query) => $query->withTrashed(), 'submitter:id,name', 'approver:id,name', 'matcher:id,name', 'duplicateOf:id,number',
            'files', 'items.product:id,name,sku,status', 'items.purchaseOrderItem.purchaseOrder:id,number', 'items.goodsReceiptExpense.goodsReceipt:id,number',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);
        $user = auth()->user();
        $allocations = PaymentAllocation::query()->with(['payment', 'creator:id,name'])
            ->where('allocatable_type', $this->invoice->getMorphClass())->where('allocatable_id', $this->invoice->id)->orderBy('id')->get();

        return view('livewire.crm.purchasing.supplier-invoices.show', [
            'user' => $user,
            'editing' => $this->canEdit(),
            'reading' => $this->beingRead(),
            'checks' => $this->checks(),
            'allocations' => $allocations,
            'oneCAwaitsReceipts' => SupplierInvoiceSync::awaitsReceiptsInOneC($this->invoice),
            'editors' => User::query()->whereIn('id', array_filter([$this->invoice->edited_by]))->pluck('name')->all(),
        ])->title($this->invoice->number);
    }
}
