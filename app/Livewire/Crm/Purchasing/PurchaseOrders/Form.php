<?php

namespace App\Livewire\Crm\Purchasing\PurchaseOrders;

use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Enums\PurchaseOrderStatus;
use App\Livewire\Crm\Purchasing\Concerns\PurchaseOrderPanelActions;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\Quantity;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Pricing\StockAvailability;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * New purchase order step 2 / edit draft (S12 spec §3.3): header fields, the product combobox (goods with a 1C id,
 * not archived, not services; products without a 1C id listed greyed), last-price prefill from this supplier (G6),
 * the same product again = qty + 1 (G8), qty / price (whole sums incl. VAT) / VAT per line, live totals, a sticky bar
 * with Save (Ctrl/⌘+S) and Submit…, and x-crm.unsaved-guard. Every save goes through PurchaseOrderWorkflow::update,
 * which validates and refuses anything but a draft; Submit saves first.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use PurchaseOrderPanelActions;

    public PurchaseOrder $purchaseOrder;

    /**
     * @var list<array{product_id: int, name: string, sku: ?string, unit: string, qty: string, unit_price: string, vat_rate: string, prefilled: bool}>
     */
    public array $lines = [];

    public string $productSearch = '';

    public string $expectedAt = '';

    public string $supplierRef = '';

    public string $language = 'uz';

    public string $notes = '';

    public ?int $highlight = null;

    public function mount(PurchaseOrder $purchaseOrder): void
    {
        $this->authorize('view', $purchaseOrder);

        if (! $purchaseOrder->isDraft() || ! auth()->user()->can('updateLines', $purchaseOrder)) {
            $this->redirectRoute('crm.purchase-orders.show', $purchaseOrder, navigate: false);

            return;
        }

        $this->purchaseOrder = $purchaseOrder;
        $this->notice = session('status');
        $this->fillFromModel();
    }

    protected function panelPurchaseOrder(): ?PurchaseOrder
    {
        return $this->purchaseOrder;
    }

    protected function afterPanelAction(): void
    {
        $this->purchaseOrder->refresh();

        if (! $this->purchaseOrder->isDraft()) {
            session()->flash('status', $this->notice);
            $this->redirectRoute('crm.purchase-orders.show', $this->purchaseOrder, navigate: false);
        }
    }

    private function fillFromModel(): void
    {
        $this->purchaseOrder->load('items');
        $this->expectedAt = $this->purchaseOrder->expected_at?->toDateString() ?? '';
        $this->supplierRef = (string) $this->purchaseOrder->supplier_ref;
        $this->language = $this->purchaseOrder->language ?: 'uz';
        $this->notes = (string) $this->purchaseOrder->notes;
        $this->lines = $this->purchaseOrder->items->map(fn (PurchaseOrderItem $item): array => [
            'product_id' => (int) $item->product_id,
            'name' => $item->name,
            'sku' => $item->sku,
            'unit' => $item->unit,
            'qty' => self::plain($item->qty),
            'unit_price' => (float) $item->unit_price > 0 ? self::plain($item->unit_price) : '',
            'vat_rate' => self::plain($item->vat_rate),
            'prefilled' => false,
        ])->values()->all();
    }

    /**
     * @return list<array{product: Product, eligible: bool, stock: float, last: ?array{price: float, number: string, date: string}}>
     */
    #[Computed]
    public function productResults(): array
    {
        if (! SearchTerm::isLongEnough($this->productSearch)) {
            return [];
        }

        $query = Product::query()->where('status', '!=', ProductStatus::Archived)->where('kind', '!=', ProductKind::Service);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
        });
        $products = $query->orderBy('name')->limit(SearchTerm::LIMIT)->get();
        $stock = app(StockAvailability::class)->forProducts($products->pluck('id')->all());

        return $products->map(fn (Product $product): array => [
            'product' => $product,
            'eligible' => filled($product->external_1c_id),
            'stock' => (float) ($stock[$product->id] ?? 0),
            'last' => $this->lastPurchase($product->id),
        ])->all();
    }

    /**
     * "last 6 100 000 · PO-… · 3 Oct" from this supplier (G6), or null.
     *
     * @return array{price: float, number: string, date: string}|null
     */
    private function lastPurchase(int $productId): ?array
    {
        $row = PurchaseOrderItem::query()
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_order_items.product_id', $productId)->where('purchase_orders.company_id', $this->purchaseOrder->company_id)
            ->where('purchase_orders.status', '!=', PurchaseOrderStatus::Cancelled->value)->whereNull('purchase_orders.deleted_at')
            ->where('purchase_orders.id', '!=', $this->purchaseOrder->id)->where('purchase_order_items.unit_price', '>', 0)
            ->orderByDesc('purchase_orders.created_at')
            ->first(['purchase_order_items.unit_price', 'purchase_orders.number', 'purchase_orders.created_at as po_date']);

        return $row === null ? null : ['price' => (float) $row->unit_price, 'number' => (string) $row->number, 'date' => (string) $row->po_date];
    }

    public function addProduct(int $productId, PurchaseOrderWorkflow $workflow): void
    {
        $this->authorize('updateLines', $this->purchaseOrder);
        $index = collect($this->lines)->search(fn (array $line): bool => $line['product_id'] === $productId);

        if ($index !== false) {
            $current = is_numeric($this->lines[$index]['qty']) ? (float) $this->lines[$index]['qty'] : 0;
            $this->lines[$index]['qty'] = self::plain($current + 1);
            $this->highlight = $index;
            $this->notice = __('purchasing.form.qty_raised', ['name' => $this->lines[$index]['name']]);
        } else {
            $product = Product::query()->where('status', '!=', ProductStatus::Archived)->where('kind', '!=', ProductKind::Service)->whereNotNull('external_1c_id')->find($productId);

            if ($product === null) {
                $this->addError('lines', __('purchase_orders.errors.product_unavailable'));

                return;
            }

            $price = $workflow->lastPrice($this->purchaseOrder->company_id, $product->id, $this->purchaseOrder->id);
            $supplier = $this->purchaseOrder->supplier();
            $this->lines[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'unit' => $product->unit ?: 'pcs',
                'qty' => '1',
                'unit_price' => $price === null ? '' : self::plain($price),
                'vat_rate' => $supplier?->is_foreign ? '0' : self::plain($product->vat_rate ?? 12),
                'prefilled' => $price !== null,
            ];
            $this->highlight = count($this->lines) - 1;
            $this->notice = null;
        }

        $this->productSearch = '';
        unset($this->productResults);
        $this->dispatch('crm-guard-dirty');
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->highlight = null;
        $this->dispatch('crm-guard-dirty');
    }

    public function updatedLines(mixed $value, string $key): void
    {
        if (str_ends_with($key, '.unit_price')) {
            $this->lines[(int) explode('.', $key)[0]]['prefilled'] = false;
        }
    }

    /**
     * Line totals and the header total, by the same rules as the server (DocumentTotals), never re-implemented in JS.
     *
     * @return array{lines: list<float>, total: float, vat_total: float}
     */
    #[Computed]
    public function totals(): array
    {
        $amounts = array_map(fn (array $line): array => is_numeric($line['qty']) && is_numeric(self::digits($line['unit_price'])) && is_numeric($line['vat_rate'])
            ? DocumentTotals::line($line['qty'], self::digits($line['unit_price']), 0, $line['vat_rate'])
            : ['line_total' => 0.0, 'vat_amount' => 0.0], $this->lines);
        $header = DocumentTotals::header($amounts);

        return ['lines' => array_column($amounts, 'line_total'), 'total' => $header['total'], 'vat_total' => $header['vat_total']];
    }

    public function save(PurchaseOrderWorkflow $workflow): bool
    {
        $this->authorize('updateLines', $this->purchaseOrder);
        $this->resetErrorBag();

        try {
            $workflow->update($this->purchaseOrder, auth()->user(), [
                'expected_at' => $this->expectedAt,
                'supplier_ref' => $this->supplierRef,
                'language' => $this->language,
                'notes' => $this->notes,
            ], array_map(fn (array $line): array => [
                'product_id' => $line['product_id'],
                'qty' => $line['qty'],
                'unit_price' => self::digits($line['unit_price']),
                'vat_rate' => $line['vat_rate'],
            ], $this->lines));
        } catch (TransitionNotAllowed $exception) {
            $key = self::errorKey($exception->field);
            $this->addError($key, $exception->getMessage());

            if ($key !== 'lines') {
                // Also under "lines" (the editor-wide key callers check); the summary lists each message once.
                $this->addError('lines', $exception->getMessage());
            }

            return false;
        }

        $this->purchaseOrder->refresh();
        $this->fillFromModel();
        $this->notice = __('purchasing.flash.saved');
        $this->dispatch('crm-guard-clean');

        return true;
    }

    /**
     * Submit… from the sticky bar: saves the editor first, then submits (the confirm dialog shows the outcome).
     */
    public function saveAndSubmit(PurchaseOrderWorkflow $workflow): ?string
    {
        if (! $this->save($workflow)) {
            return $this->getErrorBag()->first();
        }

        return $this->submitPurchaseOrder($workflow);
    }

    /**
     * Whether submitting now would need an admin (the confirm text; the server decides again under the lock).
     */
    public function submitNeedsApproval(): bool
    {
        return PurchaseOrderWorkflow::needsApproval($this->totals['total']);
    }

    /**
     * "line:2:qty" → "lines.2.qty" (inline under that input, linked from the summary, review M4); else "lines".
     */
    private static function errorKey(?string $field): string
    {
        if ($field !== null && preg_match('/^line:(\d+):(qty|unit_price|vat_rate)$/', $field, $match) === 1) {
            return "lines.{$match[1]}.{$match[2]}";
        }

        return $field === 'expected_at' ? 'expectedAt' : 'lines';
    }

    /**
     * The line index an error key belongs to (its editor opens first when the container is narrow), or null.
     */
    public static function errorLine(string $key): ?int
    {
        return preg_match('/^lines\.(\d+)\./', $key, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * The input an error key belongs to, for the summary link.
     */
    public static function errorTarget(string $key): string
    {
        return match (true) {
            preg_match('/^lines\.(\d+)\.(qty|unit_price|vat_rate)$/', $key, $match) === 1 => ['qty' => 'line-qty-', 'unit_price' => 'line-price-', 'vat_rate' => 'line-vat-'][$match[2]].$match[1],
            $key === 'expectedAt' => 'ed-expected',
            default => 'po-product-search',
        };
    }

    private static function digits(mixed $value): string
    {
        return preg_replace('/[\s\x{00A0}]+/u', '', (string) $value) ?? '';
    }

    private static function plain(float|int|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    public function render(): View
    {
        return view('livewire.crm.purchasing.purchase-orders.form', [
            'searchLong' => SearchTerm::isLongEnough($this->productSearch),
            'qtyStep' => fn (string $unit): string => Quantity::isWholeUnit($unit) ? '1' : '0.001',
        ])->title($this->purchaseOrder->number);
    }
}
