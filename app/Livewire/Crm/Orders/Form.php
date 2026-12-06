<?php

namespace App\Livewire\Crm\Orders;

use App\Enums\OrderStatus;
use App\Enums\PriceSource;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Livewire\Crm\Orders\Concerns\EditsOrderHeader;
use App\Livewire\Crm\Orders\Concerns\OrderPanelActions;
use App\Models\Company;
use App\Models\Order;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Tender;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Documents\UnpricedLines;
use App\Services\Payments\CreditPosition;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\RepriceNotice;
use App\Services\Pricing\StockAvailability;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New order, step 2 "Lines" = a new order's page (user decisions 2026-10-21; the offers editor's pattern). A header
 * summary with "Edit header" (the panel's Details: Apply/Cancel, a price type change re-prices after a confirm; the
 * client is fixed), the product search (from 3 characters, with availability in the default warehouse; a product
 * already on the order raises that line's qty), one-row lines (phones: a bottom sheet) and a sticky bar with
 * Accept order… and Save. Accept saves first, then shows the reservation summary. Lines can only be edited while
 * the order is new: an accepted/delivered/cancelled order redirects to its read-only page.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use EditsOrderHeader;
    use OrderPanelActions {
        acceptOrder as protected acceptFromPanel;
        cancelOrder as protected cancelFromPanel;
        acceptOverCredit as protected acceptOverCreditFromPanel;
        prepareOverride as protected prepareOverrideFromPanel;
    }

    #[Locked]
    public string $orderId;

    /**
     * @var array<string, mixed>
     */
    #[Locked]
    public array $applied = [];

    public string $productSearch = '';

    /**
     * @var list<array{key: string, item_id: ?int, product_id: ?int, sku: ?string, name: string, unit: string, vat_rate: float, qty: string, discount_pct: string, unit_price: string, manual: bool, price_source: string, unavailable: bool, unavailable_reason: ?string, offer_price: ?string}>
     */
    public array $lines = [];

    #[Locked]
    public bool $dirty = false;

    #[Locked]
    public ?string $highlightKey = null;

    #[Locked]
    public int $highlightTick = 0;

    #[Locked]
    public string $statusMessage = '';

    /**
     * Set by the last save when the client's price agreement started or ended and automatic prices moved (S8).
     */
    #[Locked]
    public ?string $repriceNotice = null;

    #[Locked]
    public bool $openHeader = false;

    #[Locked]
    public bool $justCreated = false;

    public function mount(Order $order): void
    {
        $this->authorize('view', $order);

        $this->orderId = $order->id;
        $this->loadOrder($order);

        if ($order->status !== OrderStatus::New || ! auth()->user()->can('update', $order)) {
            $this->redirectRoute('crm.orders.show', $order);

            return;
        }

        if (session('order_created') === $order->id) {
            $this->justCreated = true;
            $order->loadMissing('salesContract');
            $this->statusMessage = __('orders.editor.created', ['number' => $order->number, 'contract' => $order->salesContract?->number ?? '—']);
        }

        $this->openHeader = request()->query('step') === 'header';
    }

    #[Computed]
    public function order(): Order
    {
        return Order::findOrFail($this->orderId);
    }

    protected function panelOrder(): ?Order
    {
        return $this->order;
    }

    protected function asksContractType(): bool
    {
        return false;
    }

    #[Computed]
    public function appliedCompany(): ?Company
    {
        return Company::withTrashed()->with('priceType:id,name')->find($this->applied['companyId']);
    }

    /**
     * Lines can be priced once the applied header has an active client and an existing price type.
     */
    public function canAddProducts(): bool
    {
        return $this->appliedCompany !== null
            && $this->appliedCompany->isActiveClient()
            && $this->applied['priceTypeId'] !== null
            && PriceType::query()->whereKey($this->applied['priceTypeId'])->exists();
    }

    /**
     * Lines with no price (0 not typed by hand, user 2026-12-06): how many and the first one's key (the fix button).
     *
     * @return array{count: int, first: ?string}
     */
    public function unpricedLines(): array
    {
        return UnpricedLines::inEditor($this->lines);
    }

    /**
     * Why Accept is disabled right now, or null.
     */
    #[Computed]
    public function acceptBlockedReason(): ?string
    {
        return match (true) {
            $this->lines === [] => __('orders.editor.accept_blocked.no_lines'),
            collect($this->lines)->contains(fn (array $line): bool => $line['product_id'] === null) => __('orders.errors.line_without_product'),
            $this->unpricedLines()['count'] > 0 => UnpricedLines::orderMessage($this->unpricedLines()['count']),
            $this->creditCheck !== null && $this->creditCheck['blocked'] => __('credit.block.accept_hint'),
            default => null,
        };
    }

    /**
     * The credit block for the saved order (S11 Part C), shown in the panel and on the sticky bar's Accept.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function creditCheck(): ?array
    {
        $order = $this->order->fresh();

        return $order?->company === null ? null : CreditPosition::check($order->company, $order);
    }

    /**
     * Product search results with the client's price, its source, availability in the default warehouse and the qty
     * already on the order.
     *
     * @return list<array{product: Product, price: float, source: PriceSource, available: float, on_order: ?string, stock: string}>
     */
    #[Computed]
    public function productResults(): array
    {
        if (! SearchTerm::isLongEnough($this->productSearch) || ! $this->canAddProducts()) {
            return [];
        }

        $query = Product::query()->where('status', ProductStatus::Active);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
        });
        $products = $query->orderBy('name')->limit(SearchTerm::LIMIT)->get();

        $available = app(StockAvailability::class)->forProducts($products->pluck('id')->all());
        $prices = app(PriceResolver::class)->resolveMany(
            $this->appliedCompany,
            $products->mapWithKeys(fn (Product $product): array => [$product->id => [$product, 1]])->all(),
            priceTypeId: $this->applied['priceTypeId'],
        );
        $onOrder = collect($this->lines)->reject(fn (array $line): bool => $line['unavailable'])->groupBy('product_id')
            ->map(fn ($lines): float => (float) $lines->sum(fn (array $line): float => is_numeric($line['qty']) ? (float) $line['qty'] : 0));

        return $products->map(function (Product $product) use ($available, $prices, $onOrder): array {
            $resolved = $prices[$product->id] ?? null;
            $stock = (float) ($available[$product->id] ?? 0);
            $wanted = (float) ($onOrder[$product->id] ?? 0) + max(1, (float) $product->min_order_qty);

            return [
                'product' => $product,
                'price' => $resolved?->unitPrice ?? DocumentTotals::wholeSum($product->base_price),
                'source' => $resolved?->source ?? PriceSource::Base,
                'available' => $stock,
                'on_order' => $onOrder->has($product->id) ? self::formatQty($onOrder[$product->id]) : null,
                'stock' => match (true) {
                    $product->kind === ProductKind::Service => 'service',
                    $stock <= 0 => 'none',
                    $stock < $wanted => 'short',
                    default => 'ok',
                },
            ];
        })->all();
    }

    /**
     * @return array<int, array{line_total: float, vat_amount: float}>
     */
    #[Computed]
    public function lineAmounts(): array
    {
        return collect($this->lines)->map(fn (array $line): array => DocumentTotals::line(
            is_numeric($line['qty']) ? $line['qty'] : 0,
            is_numeric($line['unit_price']) ? $line['unit_price'] : 0,
            is_numeric($line['discount_pct']) ? $line['discount_pct'] : 0,
            $line['vat_rate'],
        ))->all();
    }

    /**
     * @return array{subtotal: float, vat_total: float, total: float}
     */
    #[Computed]
    public function totals(): array
    {
        return DocumentTotals::header($this->lineAmounts);
    }

    public function headerChanged(): bool
    {
        foreach (['contactUserId', 'priceTypeId', 'language', 'paymentTermsDays', 'deliveryAddressId', 'notes'] as $field) {
            if ($this->{$field} !== $this->applied[$field]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply the header fields; a price type change with lines asks first (the first call returns the confirm).
     *
     * @return array{confirm?: bool, applied?: bool, title?: string, body?: string, summary?: list<array{0: string, 1: string}>}
     */
    public function applyHeader(bool $confirmed = false): array
    {
        $this->authorize('update', $this->order);
        $this->companyId = $this->applied['companyId'];
        $this->validate($this->headerRules());

        if (! $this->headerChanged()) {
            return ['applied' => true];
        }

        $reprice = $this->lines !== [] && $this->priceTypeId !== $this->applied['priceTypeId'];

        if ($reprice && ! $confirmed) {
            return [
                'confirm' => true,
                'title' => __('crm.offer_editor.reprice.title'),
                'body' => __('orders.editor.reprice_body'),
                'summary' => $this->repricePreview(),
            ];
        }

        $this->applied = $this->headerFields();
        unset($this->appliedCompany, $this->productResults);
        $affected = $reprice ? $this->repriceLines() : 0;

        $this->dirty = true;
        $this->statusMessage = $reprice
            ? trans_choice('crm.offer_editor.header_applied_repriced', $affected, ['count' => $affected])
            : __('crm.offer_editor.header_applied');

        return ['applied' => true];
    }

    public function cancelHeader(): void
    {
        $this->fillHeaderFields($this->applied);
        $this->resetErrorBag(self::HEADER_FIELDS);
    }

    /**
     * Add a product; one already on the order raises that line's qty by 1 instead.
     */
    public function addProduct(int $productId): void
    {
        if (! $this->canAddProducts()) {
            return;
        }

        $product = Product::where('status', ProductStatus::Active)->find($productId);

        if ($product === null) {
            return;
        }

        foreach ($this->lines as $index => $line) {
            if ($line['product_id'] === $product->id && ! $line['unavailable']) {
                $qty = is_numeric($line['qty']) ? (float) $line['qty'] : 0;
                $this->lines[$index]['qty'] = self::formatQty($qty + 1);

                if (! $line['manual']) {
                    $this->repriceIndexes([$index]);
                }

                $this->flashLine($index, __('crm.offer_editor.qty_increased', [
                    'qty' => $this->lines[$index]['qty'].' '.Product::unitLabel($line['unit']),
                    'line' => $index + 1,
                    'name' => $line['name'],
                ]));

                return;
            }
        }

        $this->lines[] = [
            'key' => (string) Str::ulid(),
            'item_id' => null,
            'product_id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'unit' => $product->unit,
            'vat_rate' => (float) $product->vat_rate,
            'qty' => self::formatQty(max(1, (float) $product->min_order_qty)),
            'discount_pct' => '0',
            'unit_price' => '0',
            'manual' => false,
            'price_source' => PriceSource::Base->value,
            'unavailable' => false,
            'unavailable_reason' => null,
            'offer_price' => null,
        ];

        $index = array_key_last($this->lines);
        $this->repriceIndexes([$index]);
        $this->flashLine($index, __('crm.offer_editor.line_added', ['line' => $index + 1, 'name' => $product->name]));
    }

    public function removeLine(int $index): void
    {
        if (! isset($this->lines[$index])) {
            return;
        }

        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->dirty = true;
    }

    public function resetPrice(int $index): void
    {
        if (! isset($this->lines[$index]) || $this->lines[$index]['unavailable']) {
            return;
        }

        $this->lines[$index]['manual'] = false;
        $this->repriceIndexes([$index]);
        $this->dirty = true;
        unset($this->lineAmounts, $this->totals);
    }

    public function updatedLines(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key, 2), 2, null);
        $index = (int) $index;

        if (! isset($this->lines[$index])) {
            return;
        }

        $this->dirty = true;

        if ($field === 'unit_price') {
            $this->lines[$index]['manual'] = true;
            $this->lines[$index]['price_source'] = PriceSource::Manual->value;
        }

        if ($field === 'qty' && ! $this->lines[$index]['manual'] && ! $this->lines[$index]['unavailable']) {
            $this->repriceIndexes([$index]);
        }
    }

    /**
     * Save (sticky bar, Ctrl/⌘+S): stays on the page.
     */
    public function save(OrderWorkflow $workflow): void
    {
        if ($this->persist($workflow) !== null) {
            $this->statusMessage = trim(__('orders.editor.saved').' '.$this->repriceNotice);
            $this->dispatch('crm-guard-clean');
        }
    }

    /**
     * Accept, part 1: save unsaved changes first, then the reservation summary.
     *
     * @return array{dialog?: array<string, mixed>, error?: string}
     */
    public function prepareAccept(OrderWorkflow $workflow): array
    {
        if (($error = $this->saveBeforeAccept($workflow)) !== null) {
            return ['error' => $error];
        }

        $order = $this->order;

        if (($error = $this->refusal('accept', $order)) !== null) {
            return ['error' => $error];
        }

        $order->load('items.product');

        if ($order->items->isEmpty()) {
            return ['error' => $this->failed(__('orders.errors.no_lines'))];
        }

        // S11 Part C: the saved lines decide the credit block.
        unset($this->creditCheck);
        $credit = CreditPosition::check($order->company, $order);

        if ($credit['blocked']) {
            return ['error' => $this->failed(__('credit.errors.blocked'))];
        }

        $dialog = $this->acceptDialog($order, $workflow->stockPreview($order));
        $dialog['signature'] .= '|'.$credit['signature'];

        return ['dialog' => $dialog];
    }

    /**
     * "Accept anyway" from the editor: save first, then the trait's dialog; on success the read-only page opens.
     *
     * @return array{changed: bool, message: string, dialog: array<string, mixed>}|string|null
     */
    public function acceptOverCredit(OrderWorkflow $workflow, string $signature = '', string $reason = ''): array|string|null
    {
        $result = $this->acceptOverCreditFromPanel($workflow, $signature, $reason);

        if ($result === null) {
            session()->flash('status', __('credit.override.flash'));
            $this->redirectRoute('crm.orders.show', $this->orderId);
        }

        return $result;
    }

    /**
     * Accept, part 2: on success the order is no longer editable, so its read-only page opens.
     *
     * @return array{changed: bool, message: string, dialog: array<string, mixed>}|string|null
     */
    public function acceptOrder(OrderWorkflow $workflow, string $signature = ''): array|string|null
    {
        $result = $this->acceptFromPanel($workflow, $signature);

        if ($result === null) {
            session()->flash('status', __('orders.flash.accepted'));
            $this->redirectRoute('crm.orders.show', $this->orderId);
        }

        return $result;
    }

    public function cancelOrder(OrderWorkflow $workflow, string $reason = ''): ?string
    {
        $result = $this->cancelFromPanel($workflow, $reason);

        if ($result === null) {
            session()->flash('status', $this->notice);
            $this->redirectRoute('crm.orders.show', $this->orderId);
        }

        return $result;
    }

    /**
     * "Accept anyway" from the editor (user 2026-11-14): unsaved lines and header are saved first, like the plain Accept,
     * so the credit check (dialog, then again under lock) uses the new total.
     *
     * @return array{dialog?: array<string, mixed>, error?: string}
     */
    public function prepareOverride(OrderWorkflow $workflow): array
    {
        if (($error = $this->saveBeforeAccept($workflow)) !== null) {
            return ['error' => $error];
        }

        unset($this->creditCheck);

        return $this->prepareOverrideFromPanel($workflow);
    }

    /**
     * Saves unsaved changes before an accept; returns the error to show, or null.
     */
    private function saveBeforeAccept(OrderWorkflow $workflow): ?string
    {
        if (! $this->dirty && ! $this->headerChanged()) {
            return null;
        }

        try {
            if ($this->headerChanged()) {
                $this->applied = $this->headerFields();
            }

            if ($this->persist($workflow) === null) {
                return $this->getErrorBag()->first('transition') ?: __('crm.offer_editor.fix_errors');
            }
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return __('crm.offer_editor.fix_errors');
        }

        $this->dispatch('crm-guard-clean');

        return null;
    }

    private function persist(OrderWorkflow $workflow): ?Order
    {
        $order = $this->order;
        $this->authorize('update', $order);

        $existingItemIds = $order->items()->pluck('id')->all();

        Validator::make([...$this->applied, 'lines' => $this->lines], [
            ...$this->headerRules(),
            'lines' => ['array'],
            'lines.*.item_id' => ['nullable', 'integer', Rule::in($existingItemIds)],
            'lines.*.product_id' => ['nullable', 'integer', 'required_without:lines.*.item_id', Rule::exists('products', 'id')],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'regex:/^\d+(\.\d{1,3})?$/'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
        ], $this->messages(), $this->validationAttributes())->validate();

        $lines = collect($this->lines)->map(fn (array $line): array => [
            'item_id' => $line['item_id'],
            'product_id' => $line['product_id'],
            'qty' => $line['qty'],
            'discount_pct' => $line['discount_pct'] === '' ? 0 : $line['discount_pct'],
            'unit_price' => $line['manual'] ? $line['unit_price'] : null,
        ])->all();

        $before = RepriceNotice::snapshot($order->price_agreement_id, $order->items()->get());

        try {
            $saved = $workflow->update($order, auth()->user(), $this->headerForWorkflow($this->applied), $lines);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return null;
        }

        $this->repriceNotice = RepriceNotice::compare($before, $saved->price_agreement_id, $saved->items()->get());
        $this->resetErrorBag();
        unset($this->order);
        $this->loadOrder($saved->fresh(), keepFields: $this->headerChanged());

        return $saved;
    }

    private function loadOrder(Order $order, bool $keepFields = false): void
    {
        $this->applied = [
            'companyId' => $order->company_id,
            'contactUserId' => $order->contact_user_id,
            'priceTypeId' => $order->price_type_id,
            'language' => $order->language ?: 'uz',
            'languageChosen' => true,
            'paymentTermsDays' => $order->payment_terms_days === null ? '' : (string) $order->payment_terms_days,
            'deliveryAddressId' => $order->delivery_address_id,
            'notes' => (string) $order->notes,
            'contractType' => null,
        ];

        if (! $keepFields) {
            $this->fillHeaderFields($this->applied);
        }

        $order->loadMissing('items.product');
        $this->lines = $order->items->map(fn ($item): array => [
            'key' => (string) Str::ulid(),
            'item_id' => $item->id,
            'product_id' => $item->product_id,
            'sku' => $item->sku,
            'name' => $item->name,
            'unit' => $item->unit,
            'vat_rate' => (float) $item->vat_rate,
            'qty' => self::formatQty($item->qty),
            'discount_pct' => (string) (float) $item->discount_pct,
            'unit_price' => (string) (int) $item->unit_price,
            'manual' => $item->price_source === PriceSource::Manual,
            'price_source' => $item->price_source->value,
            'unavailable' => Product::unavailableReason($item->product) !== null,
            'unavailable_reason' => Product::unavailableReason($item->product),
            // Copied from the accepted offer (user 2026-11-27): kept on save until priced by hand (marker T).
            'offer_price' => $item->offer_unit_price === null ? null : (string) (int) $item->offer_unit_price,
        ])->all();

        $this->dirty = false;
        $this->highlightKey = null;
        unset($this->appliedCompany, $this->acceptBlockedReason, $this->creditCheck);
    }

    private function flashLine(int $index, string $message): void
    {
        $this->highlightKey = $this->lines[$index]['key'];
        $this->highlightTick++;
        $this->statusMessage = $message;
        $this->dirty = true;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function repricePreview(): array
    {
        $before = $this->totals['total'];
        $snapshot = [$this->lines, $this->applied];

        $this->applied = $this->headerFields();
        $affected = $this->repriceLines();
        $kept = count($this->lines) - $affected;
        $after = DocumentTotals::header(collect($this->lines)->map(fn (array $line): array => DocumentTotals::line(
            is_numeric($line['qty']) ? $line['qty'] : 0, is_numeric($line['unit_price']) ? $line['unit_price'] : 0,
            is_numeric($line['discount_pct']) ? $line['discount_pct'] : 0, $line['vat_rate'],
        ))->all())['total'];

        [$this->lines, $this->applied] = $snapshot;

        $money = fn (float $amount): string => number_format($amount, 0, ',', ' ').' '.__('crm.documents.currency');

        return [
            [__('crm.offer_ui.confirm.reprice_lines'), (string) $affected],
            [__('crm.offer_ui.confirm.reprice_kept'), (string) $kept],
            [__('crm.offer_ui.confirm.reprice_total'), $money($before).' → '.$money($after)],
        ];
    }

    /**
     * Re-price every automatic line; returns how many were re-priced (agreement prices count as kept).
     */
    private function repriceLines(): int
    {
        // Lines copied from the accepted offer keep its price (they count as kept).
        $automatic = array_keys(array_filter($this->lines, fn (array $line): bool => ! $line['manual'] && ! $line['unavailable'] && ($line['offer_price'] ?? null) === null));
        $this->repriceIndexes($automatic);

        return count(array_filter($automatic, fn (int $index): bool => $this->lines[$index]['price_source'] !== PriceSource::Agreement->value));
    }

    /**
     * @param  list<int>  $indexes
     */
    private function repriceIndexes(array $indexes): void
    {
        $products = Product::withTrashed()
            ->whereIn('id', collect($indexes)->map(fn (int $index) => $this->lines[$index]['product_id'])->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        $requests = [];

        foreach ($indexes as $index) {
            $line = $this->lines[$index];

            // A line copied from the accepted offer shows (and saves) the offer's price, not today's (S15 Q2).
            if (($line['offer_price'] ?? null) !== null) {
                $this->lines[$index]['unit_price'] = $line['offer_price'];

                continue;
            }

            $product = $line['product_id'] === null ? null : $products->get($line['product_id']);

            if ($product !== null) {
                $requests[$index] = [$product, is_numeric($line['qty']) && (float) $line['qty'] > 0 ? $line['qty'] : 1];
            }
        }

        $company = $this->appliedCompany;
        $prices = $company === null || $requests === []
            ? []
            : app(PriceResolver::class)->resolveMany($company, $requests, priceTypeId: $this->applied['priceTypeId']);

        foreach ($requests as $index => [$product]) {
            $resolved = $prices[$index] ?? null;

            $this->lines[$index]['unit_price'] = (string) (int) ($resolved?->unitPrice ?? DocumentTotals::wholeSum($product->base_price));
            $this->lines[$index]['price_source'] = ($resolved?->source ?? PriceSource::Base)->value;
        }
    }

    private static function formatQty(float|string $qty): string
    {
        return rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.');
    }

    public function render(): View
    {
        $order = $this->order;
        $order->loadMissing(['manager:id,name', 'creator:id,name', 'salesContract', 'offer:id,number,manager_id,created_by', 'priceType:id,name']);
        $order->load(['statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')]);

        return view('livewire.crm.orders.form', [
            'order' => $order,
            'appliedPriceType' => $this->applied['priceTypeId'] === null ? null : PriceType::find($this->applied['priceTypeId']),
            'unsaved' => $this->dirty || $this->headerChanged(),
            // Marker T (S15 D14): "Tender narxi (lot …)" on a tender-won order, else "Taklif narxi (OFR-…)".
            'offerPriceHint' => $this->offerPriceHint($order),
        ])->title($order->number);
    }

    private function offerPriceHint(Order $order): string
    {
        $tender = $order->offer_id === null ? null : Tender::query()->where('offer_id', $order->offer_id)->first(['id', 'external_ref', 'title', 'manager_id', 'created_by']);

        if ($tender !== null && filled($tender->external_ref)) {
            return __('tenders_ui.order_editor.tender_hint', ['lot' => $tender->external_ref]);
        }

        return __('tenders_ui.order_editor.offer_hint', ['offer' => $order->offer?->number ?? '—']);
    }
}
