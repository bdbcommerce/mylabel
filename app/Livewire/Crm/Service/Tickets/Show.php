<?php

namespace App\Livewire\Crm\Service\Tickets;

use App\Enums\EquipmentStatus;
use App\Enums\PriceSource;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Enums\ServiceItemKind;
use App\Enums\ServiceTicketStatus;
use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Purchasing\ExpectedHints;
use App\Livewire\Crm\Service\Concerns\ServiceTicketActions;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\Quantity;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\StockAvailability;
use App\Services\Search\SearchTerm;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use App\Services\ServiceTickets\TicketView;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One service ticket (S14 spec screens 5–10) on x-crm.document-page, with the approved left-column exception (C4): a
 * unit + fault strip, the Diagnostika card, then the lines. The assigned technician (or an admin) edits the diagnosis
 * and the lines while diagnosing / in progress / waiting for parts (C3); Save reserves goods lines (C21) and a save
 * that lifts the billable total above the approved one asks first (R7). Everything else lives in the panel
 * (ServiceTicketActions + TicketDialogs). Handover slip photos are picked in the panel before "Topshirildi".
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use CreatesClientInvoices;
    use ServiceTicketActions;
    use WithFileUploads;

    public ServiceTicket $ticket;

    /** @var list<array<string, mixed>> */
    public array $lines = [];

    public string $diagnosis = '';

    public string $productSearch = '';

    /** @var array<int, mixed> */
    public array $slipPhotos = [];

    /** @var array<int, mixed> slip photos added after the handover */
    public array $morePhotos = [];

    public ?int $highlight = null;

    /** Opened by "Arizani ochish" a moment ago: the banner offers the intake receipt (spec §4.2). */
    public bool $justOpened = false;

    public function mount(ServiceTicket $ticket): void
    {
        $this->authorize('view', $ticket);
        $this->ticket = $ticket;
        $this->notice = session('status');
        $this->justOpened = session('service_ticket_opened') === $ticket->id;
        $this->loadLines();
    }

    protected function panelTicket(): ?ServiceTicket
    {
        return $this->ticket;
    }

    protected function afterPanelAction(): void
    {
        $this->ticket->refresh();
        $this->loadLines();
        unset($this->editable, $this->preview, $this->wouldReapprove);
        $this->justOpened = false;
    }

    /**
     * A command from the panel saves the technician's unsaved diagnosis and lines first (Send estimate, Work done…
     * read them). A save that would send the ticket back for approval (R7) is never done on the way: the page asks
     * first (the reapproval dialog), and the server refuses the command. A failed save stops the command with the
     * reason.
     */
    protected function beforePanelAction(): ?string
    {
        if (! $this->editable || ! $this->isDirty()) {
            return null;
        }

        if ($this->wouldReapprove) {
            $message = __('service_ui.reapproval.command_blocked');
            $this->addError('transition', $message);

            return $message;
        }

        $error = $this->save(app(ServiceTicketWorkflow::class));

        if ($error !== null) {
            $message = __('service_ui.save_errors.failed_first', ['reason' => $error]);
            $this->addError('transition', $message);

            return $message;
        }

        return null;
    }

    protected function slipPhotosForHandover(): array
    {
        return array_values($this->slipPhotos);
    }

    #[Computed]
    public function editable(): bool
    {
        return TicketView::linesEditable($this->ticket, auth()->user());
    }

    public function isDirty(): bool
    {
        return $this->diagnosis !== (string) $this->ticket->diagnosis || $this->lines !== self::linesFrom($this->ticket);
    }

    /**
     * Product search for a new line: active products (search rule), with the client's price, the kind and stock.
     *
     * @return list<array{product: Product, price: float, kind: string, available: float}>
     */
    #[Computed]
    public function productResults(): array
    {
        if (! $this->editable || ! SearchTerm::isLongEnough($this->productSearch)) {
            return [];
        }

        $query = Product::query()->where('status', ProductStatus::Active);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
            SearchTerm::like($query, 'barcode', $term, or: true);
        });
        $products = $query->orderBy('name')->limit(SearchTerm::LIMIT)->get();
        $available = app(StockAvailability::class)->forProducts($products->pluck('id')->all());
        $prices = app(PriceResolver::class)->resolveMany($this->ticket->company, $products->mapWithKeys(fn (Product $product): array => [$product->id => [$product, 1]])->all());

        return $products->map(fn (Product $product): array => [
            'product' => $product,
            'price' => $prices[$product->id]?->unitPrice ?? DocumentTotals::wholeSum($product->base_price),
            'kind' => ServiceItemKind::forProduct($product->kind)->value,
            'available' => (float) ($available[$product->id] ?? 0),
        ])->all();
    }

    public function addProduct(int $productId): void
    {
        abort_unless($this->editable, 403);
        $product = Product::query()->where('status', ProductStatus::Active)->findOrFail($productId);

        foreach ($this->lines as $index => $line) {
            if ((int) $line['product_id'] === $product->id && $line['equipment_id'] === null && ! $product->is_serialized) {
                $this->lines[$index]['qty'] = (string) (self::qtyValue($line['qty']) + 1);
                $this->highlight = $index;
                $this->productSearch = '';

                return;
            }
        }

        $price = app(PriceResolver::class)->resolveMany($this->ticket->company, [[$product, 1]])[0];
        $this->lines[] = [
            'item_id' => null,
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'unit' => $product->unit,
            'kind' => ServiceItemKind::forProduct($product->kind)->value,
            'serialized' => (bool) $product->is_serialized && $product->kind !== ProductKind::Service,
            'qty' => '1',
            'unit_price' => (string) $price->unitPrice,
            'manual' => false,
            'price_source' => $price->source->value,
            'vat_rate' => (float) $product->vat_rate,
            'is_billable' => $this->ticket->billing->billsClient(),
            'non_billable_reason' => null,
            'equipment_id' => null,
        ];
        $this->highlight = array_key_last($this->lines);
        $this->productSearch = '';
    }

    public function removeLine(int $index): void
    {
        abort_unless($this->editable, 403);
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->highlight = null;
    }

    public function setPrice(int $index, string $price = ''): ?string
    {
        abort_unless($this->editable && isset($this->lines[$index]), 403);
        $typed = preg_replace('/[\s\x{00A0}]+/u', '', $price) ?? '';

        if ($typed === '') {
            $product = Product::withTrashed()->find($this->lines[$index]['product_id']);
            $resolved = $product === null ? null : app(PriceResolver::class)->resolveMany($this->ticket->company, [[$product, 1]])[0];
            $this->lines[$index]['unit_price'] = (string) ($resolved?->unitPrice ?? $this->lines[$index]['unit_price']);
            $this->lines[$index]['manual'] = false;
            $this->lines[$index]['price_source'] = $resolved?->source->value;

            return null;
        }

        if (! ctype_digit($typed)) {
            return __('service.errors.line_price', ['line' => $index + 1]);
        }

        $this->lines[$index]['unit_price'] = $typed;
        $this->lines[$index]['manual'] = true;
        $this->lines[$index]['price_source'] = PriceSource::Manual->value;

        return null;
    }

    public function setBillable(int $index, bool $billable, string $reason = ''): ?string
    {
        abort_unless($this->editable && isset($this->lines[$index]) && $this->ticket->isPaid(), 403);

        if (! $billable && trim($reason) === '') {
            return __('crm.confirm.reason_required');
        }

        $this->lines[$index]['is_billable'] = $billable;
        $this->lines[$index]['non_billable_reason'] = $billable ? null : mb_substr(trim($reason), 0, 1000);

        return null;
    }

    public function pickSerial(int $index, string $equipmentId = ''): ?string
    {
        abort_unless($this->editable && isset($this->lines[$index]), 403);
        $this->lines[$index]['equipment_id'] = $equipmentId === '' ? null : (int) $equipmentId;

        if ($equipmentId !== '') {
            $this->lines[$index]['qty'] = '1';
        }

        return null;
    }

    /**
     * In-stock units of a serialized product a line may use (plus the one already picked). Private: never a Livewire
     * action (QA m1, it would hand serial numbers to any viewer); the view gets them only while the lines are editable.
     *
     * @return list<array{value: string, label: string}>
     */
    private function serialOptionsFor(int $productId, ?int $current): array
    {
        return Equipment::query()->where('product_id', $productId)
            ->where(fn (Builder $query) => $query->where('status', EquipmentStatus::InStock)->when($current !== null, fn (Builder $query) => $query->orWhere('id', $current)))
            ->where('id', '!=', (int) $this->ticket->equipment_id)
            ->orderBy('serial_number')->limit(50)->get(['id', 'serial_number'])
            ->map(fn (Equipment $unit): array => ['value' => (string) $unit->id, 'label' => $unit->serial_number])->all();
    }

    /**
     * Preview totals of the unsaved lines: [billable, not billable].
     *
     * @return array{billable: float, free: float, vat: float}
     */
    #[Computed]
    public function preview(): array
    {
        $billable = 0.0;
        $free = 0.0;
        $vat = 0.0;

        foreach ($this->lines as $line) {
            $amounts = DocumentTotals::line(self::qtyValue($line['qty']), is_numeric($line['unit_price']) ? $line['unit_price'] : 0, 0, $line['vat_rate']);

            if ($line['is_billable']) {
                $billable += $amounts['line_total'];
                $vat += $amounts['vat_amount'];
            } else {
                $free += $amounts['line_total'];
            }
        }

        return ['billable' => $billable, 'free' => $free, 'vat' => $vat];
    }

    /**
     * R7: saving now would send a paid ticket at work back for approval.
     */
    #[Computed]
    public function wouldReapprove(): bool
    {
        return $this->ticket->isPaid()
            && in_array($this->ticket->status, [ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts], true)
            && $this->preview['billable'] > (float) ($this->ticket->approved_total ?? 0);
    }

    public function save(ServiceTicketWorkflow $workflow): ?string
    {
        if (! $this->editable) {
            return __('service_ui.lines.locked_now');
        }

        $this->resetErrorBag();
        $input = array_map(fn (array $line): array => array_filter([
            'item_id' => $line['item_id'],
            'product_id' => $line['product_id'],
            'qty' => self::qtyText($line['qty']),
            'unit_price' => $line['manual'] ? $line['unit_price'] : null,
            'is_billable' => $line['is_billable'],
            'non_billable_reason' => $line['non_billable_reason'],
            'equipment_id' => $line['equipment_id'],
        ], fn (mixed $value): bool => $value !== null), $this->lines);

        try {
            $result = $workflow->saveWork($this->ticket, auth()->user(), $input, $this->diagnosis, true);
        } catch (TransitionNotAllowed $exception) {
            $this->addError($exception->field ?? 'lines', $exception->getMessage());

            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            return $exception->getMessage();
        }

        $this->ticket = $result['ticket'];
        $this->loadLines();
        unset($this->editable, $this->preview, $this->wouldReapprove);
        $this->justOpened = false;
        $this->notice = $result['warnings'] === [] ? __('service_ui.flash.saved') : __('service_ui.flash.saved').' '.implode(' ', $result['warnings']);
        $this->dispatch('crm-guard-clean');

        return null;
    }

    /**
     * Signed-slip photos added after the handover (front desk, ≤ 3 in total, logged; as delivery photos).
     */
    public function addSlipPhotos(ServiceTicketWorkflow $workflow): void
    {
        $this->resetErrorBag('morePhotos');

        try {
            $workflow->addSlipPhotos($this->ticket, auth()->user(), array_values($this->morePhotos));
        } catch (TransitionNotAllowed $exception) {
            $this->addError('morePhotos', $exception->getMessage());

            return;
        }

        $this->morePhotos = [];
        $this->ticket->refresh();
        $this->notice = __('service_ui.handover.photos_added');
    }

    /**
     * Removes one picked (not yet saved) slip photo: $field slipPhotos (before the handover) or morePhotos.
     */
    public function dropPhoto(string $field, int $index): void
    {
        abort_unless(in_array($field, ['slipPhotos', 'morePhotos'], true), 404);
        $photos = $this->{$field};
        unset($photos[$index]);
        $this->{$field} = array_values($photos);
    }

    /**
     * A typed quantity as the rest of the app reads it: spaces dropped, a decimal comma = a point ("1,5" = 1.5).
     */
    public static function qtyText(mixed $qty): string
    {
        return str_replace(',', '.', preg_replace('/[\s\x{00A0}]+/u', '', (string) $qty) ?? '');
    }

    public static function qtyValue(mixed $qty): float
    {
        $text = self::qtyText($qty);

        return is_numeric($text) ? (float) $text : 0.0;
    }

    /**
     * The unsaved lines as the Send estimate / Work done dialogs show them (null when nothing is unsaved).
     *
     * @return list<array{name: string, qty: float, total: float, billable: bool}>|null
     */
    private function draftLines(): ?array
    {
        if (! $this->editable || ! $this->isDirty()) {
            return null;
        }

        return array_map(fn (array $line): array => [
            'name' => (string) $line['name'],
            'qty' => self::qtyValue($line['qty']),
            'total' => (float) DocumentTotals::line(self::qtyValue($line['qty']), is_numeric($line['unit_price']) ? $line['unit_price'] : 0, 0, $line['vat_rate'])['line_total'],
            'billable' => (bool) $line['is_billable'],
        ], $this->lines);
    }

    private function loadLines(): void
    {
        $this->ticket->load('items.product');
        $this->lines = self::linesFrom($this->ticket);
        $this->diagnosis = (string) $this->ticket->diagnosis;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function linesFrom(ServiceTicket $ticket): array
    {
        return $ticket->items->map(fn (ServiceTicketItem $item): array => [
            'item_id' => $item->id,
            'product_id' => $item->product_id,
            'name' => $item->name,
            'sku' => $item->sku,
            'unit' => $item->unit,
            'kind' => $item->kind->value,
            'serialized' => $item->isGoods() && (bool) $item->product?->is_serialized,
            'qty' => rtrim(rtrim(number_format((float) $item->qty, 3, '.', ''), '0'), '.'),
            'unit_price' => (string) DocumentTotals::wholeSum($item->unit_price),
            'manual' => $item->price_source === PriceSource::Manual,
            'price_source' => $item->price_source?->value,
            'vat_rate' => (float) $item->vat_rate,
            'is_billable' => (bool) $item->is_billable,
            'non_billable_reason' => $item->non_billable_reason,
            'equipment_id' => $item->equipment_id,
        ])->values()->all();
    }

    public function render(): View
    {
        $this->ticket->load([
            'company' => fn ($query) => $query->withTrashed(), 'contact', 'technician', 'creator', 'manager', 'equipment.product', 'equipment.company',
            'items.product', 'items.equipment', 'items.reservations', 'attachments', 'sourceGoodsReceipt', 'sourceLead', 'estimateApprovedBy', 'approvalRecorder', 'overrideReviewer', 'handedOverBy',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);
        $goods = $this->ticket->items->filter(fn (ServiceTicketItem $item): bool => $item->isGoods() && $item->product_id !== null);
        $draft = $this->draftLines();

        return view('livewire.crm.service.tickets.show', [
            'available' => app(StockAvailability::class)->forProducts($goods->pluck('product_id')->unique()->values()->all()),
            'expected' => ExpectedHints::for($goods->pluck('product_id')->unique()->values()->all(), auth()->user()),
            'qtyFits' => fn (array $line): bool => is_numeric(self::qtyText($line['qty'])) && Quantity::fitsUnit(self::qtyText($line['qty']), $line['unit']),
            'serialOptions' => $this->editable ? collect($this->lines)->map(fn (array $line): array => $line['serialized'] ? $this->serialOptionsFor((int) $line['product_id'], $line['equipment_id']) : [])->all() : [],
            'draft' => $draft,
            'draftTotal' => $draft === null ? null : (float) $this->preview['billable'],
            'refusals' => $this->editable ? TicketView::commandRefusals($this->ticket, $this->lines, $this->diagnosis) : TicketView::commandRefusals($this->ticket),
            'reapproveFirst' => $this->editable && $this->isDirty() && $this->wouldReapprove,
        ])->title($this->ticket->number);
    }
}
