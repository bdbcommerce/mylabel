<?php

namespace App\Livewire\Crm\Offers;

use App\Enums\PriceSource;
use App\Enums\ProductStatus;
use App\Livewire\Crm\Offers\Concerns\EditsOfferHeader;
use App\Livewire\Crm\Offers\Concerns\OfferPanelActions;
use App\Models\Company;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Documents\UnpricedLines;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\RepriceNotice;
use App\Services\Pricing\StockAvailability;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New offer, step 2 "Lines" = the draft's document page (user decisions 2026-10-18…20). Every draft edit opens
 * here (step 1 only creates). On top a compact header summary; "Edit header" opens the panel's Details section,
 * where the header fields (EditsOfferHeader) are edited and Applied: a client or price type change with lines
 * re-prices them after a confirm. $applied holds the header the lines are priced with and that Save writes;
 * unapplied field edits are never saved. Then the product search (from 3 characters; a product already on the
 * offer raises that line's qty), one-row lines (phones: a bottom sheet) and a sticky bar with Save draft and
 * Send to customer (save first, then the recipient picker, then the link is copied by the browser).
 * Prices here are previews from PriceResolver; on save OfferWorkflow re-resolves every non-manual price, so only
 * a typed (manual) price is taken from the browser, and a line whose product was archived keeps its price.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    use EditsOfferHeader, OfferPanelActions;

    #[Locked]
    public string $offerId;

    /**
     * The applied header (same keys as EditsOfferHeader::headerFields()).
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $applied = [];

    public string $productSearch = '';

    /**
     * @var list<array{key: string, item_id: ?int, product_id: ?int, sku: ?string, name: string, unit: string, vat_rate: float, qty: string, discount_pct: string, unit_price: string, manual: bool, price_source: string, unavailable: bool, unavailable_reason: ?string}>
     */
    public array $lines = [];

    /**
     * Changes since the last save (lines or an applied header).
     */
    #[Locked]
    public bool $dirty = false;

    #[Locked]
    public ?string $highlightKey = null;

    #[Locked]
    public int $highlightTick = 0;

    /**
     * The role=status line: "Draft saved", "qty increased to 11", "Header applied · 3 lines re-priced".
     */
    #[Locked]
    public string $statusMessage = '';

    /**
     * Set by the last save when the client's price agreement started or ended and automatic prices moved (S8).
     */
    #[Locked]
    public ?string $repriceNotice = null;

    /**
     * Open the panel on the header (?step=header, or the saved header is no longer valid).
     */
    #[Locked]
    public bool $openHeader = false;

    #[Locked]
    public bool $justCreated = false;

    public function mount(Offer $offer): void
    {
        $this->authorize('update', $offer);

        $this->offerId = $offer->id;
        $this->loadOffer($offer);

        if (session()->has('offer_created')) {
            $this->justCreated = true;
            $this->statusMessage = __('crm.offer_editor.created', ['number' => $offer->number]);
        }

        $this->openHeader = request()->query('step') === 'header';

        $validator = Validator::make($this->headerFields(), $this->headerRules(), $this->messages(), $this->validationAttributes());

        if ($validator->fails()) {
            $this->setErrorBag($validator->errors());
            $this->openHeader = true;
        }
    }

    #[Computed]
    public function offer(): Offer
    {
        return Offer::findOrFail($this->offerId);
    }

    protected function panelOffer(): ?Offer
    {
        return $this->offer;
    }

    /**
     * A website draft waiting for client verification keeps its pending company (S4).
     */
    public function lockedClientId(): ?int
    {
        $offer = $this->offer;

        return $offer->isFromWebsite() && $offer->awaitsClientVerification() ? (int) $offer->company_id : null;
    }

    protected function contactConfirmed(): void
    {
        unset($this->appliedContacts, $this->contacts, $this->sendBlockedReason);
    }

    /**
     * The applied client (the one the lines are priced for).
     */
    #[Computed]
    public function appliedCompany(): ?Company
    {
        return $this->applied['companyId'] === null ? null : Company::withTrashed()->with('priceType:id,name')->find($this->applied['companyId']);
    }

    /**
     * The applied client's contacts (recipient options of Send); the default contact first.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function appliedContacts(): Collection
    {
        $company = $this->appliedCompany;

        if ($company === null) {
            return collect();
        }

        return $company->contacts()->orderBy('name')->get()
            ->sortBy(fn (User $contact): int => $contact->id === $company->default_contact_user_id ? 0 : 1)
            ->values();
    }

    #[Computed]
    public function appliedTemplateProblem(): ?string
    {
        return OfferWorkflow::templateProblem(new Offer(['offer_template_id' => $this->applied['templateId'], 'language' => $this->applied['language']]));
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
     * Why Send is disabled right now, or null (user, 2026-10-20: the reason is shown next to the button).
     */
    #[Computed]
    public function sendBlockedReason(): ?string
    {
        return match (true) {
            $this->lockedClientId() !== null => __('website.crm.errors.verify_first'),
            $this->lines === [] => __('crm.offer_editor.send_blocked.no_lines'),
            $this->unpricedLines()['count'] > 0 => UnpricedLines::offerMessage($this->unpricedLines()['count']),
            $this->appliedContacts->isEmpty() => __('crm.offer_editor.send_blocked.no_contacts'),
            default => $this->appliedTemplateProblem,
        };
    }

    /**
     * Lines can be priced once the applied header has an active client and an existing price type.
     */
    public function canAddProducts(): bool
    {
        return $this->appliedCompany !== null
            && ($this->appliedCompany->isActiveClient() || $this->appliedCompany->id === $this->lockedClientId())
            && $this->applied['priceTypeId'] !== null
            && PriceType::query()->whereKey($this->applied['priceTypeId'])->exists();
    }

    /**
     * Product search results (name or SKU, from 3 characters, at most 20) with the price this client gets, its
     * source, the stock available and the qty already on the offer.
     *
     * @return list<array{product: Product, price: float, source: PriceSource, available: float, on_offer: ?string}>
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
        $onOffer = collect($this->lines)->reject(fn (array $line): bool => $line['unavailable'])->keyBy('product_id');

        return $products->map(function (Product $product) use ($available, $prices, $onOffer): array {
            $resolved = $prices[$product->id] ?? null;

            return [
                'product' => $product,
                'price' => $resolved?->unitPrice ?? DocumentTotals::wholeSum($product->base_price),
                'source' => $resolved?->source ?? PriceSource::Base,
                'available' => $available[$product->id] ?? 0.0,
                'on_offer' => $onOffer->has($product->id) ? $onOffer->get($product->id)['qty'] : null,
            ];
        })->all();
    }

    /**
     * Live line amounts, by line index.
     *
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

    /**
     * Whether the header fields differ from the applied header (shown as "not applied yet"; counts as unsaved).
     */
    public function headerChanged(): bool
    {
        foreach (['companyId', 'contactUserId', 'priceTypeId', 'language', 'templateId', 'validUntil', 'notes'] as $field) {
            if ($this->{$field} !== $this->applied[$field]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apply the header fields. A client or price type change with lines asks first: the first call returns the
     * re-price summary for the confirm modal, the confirmed call applies and re-prices. Invalid fields throw (inline
     * errors). The draft is then "unsaved": Save draft persists it.
     *
     * @return array{confirm?: bool, applied?: bool, title?: string, body?: string, summary?: list<array{0: string, 1: string}>}
     */
    public function applyHeader(bool $confirmed = false): array
    {
        $this->authorize('update', $this->offer);
        $this->validate($this->headerRules());

        if (! $this->headerChanged()) {
            return ['applied' => true];
        }

        $reprice = $this->lines !== []
            && ($this->companyId !== $this->applied['companyId'] || $this->priceTypeId !== $this->applied['priceTypeId']);

        if ($reprice && ! $confirmed) {
            return [
                'confirm' => true,
                'title' => __('crm.offer_editor.reprice.title'),
                'body' => __('crm.offer_ui.confirm.reprice_body'),
                'summary' => $this->repricePreview(),
            ];
        }

        $this->applied = $this->headerFields();
        unset($this->appliedCompany, $this->appliedContacts, $this->appliedTemplateProblem, $this->sendBlockedReason, $this->productResults);
        [$affected] = $reprice ? $this->repriceLines() : [0];

        $this->dirty = true;
        $this->statusMessage = $reprice
            ? trans_choice('crm.offer_editor.header_applied_repriced', $affected, ['count' => $affected])
            : __('crm.offer_editor.header_applied');

        return ['applied' => true];
    }

    /**
     * Put the applied header back into the fields (Cancel in the panel, or Cancel of the re-price confirm).
     */
    public function cancelHeader(): void
    {
        $this->fillHeaderFields($this->applied);
        $this->resetErrorBag(self::HEADER_FIELDS);
    }

    /**
     * Fix button of the send-blocked notice: switch the document language at once (no re-pricing involved).
     */
    public function useLanguage(string $language): void
    {
        if (! in_array($language, config('crm.locales'), true)) {
            return;
        }

        $this->applied['language'] = $language;
        $this->applied['languageChosen'] = true;
        $this->language = $language;
        $this->languageChosen = true;
        unset($this->appliedTemplateProblem, $this->sendBlockedReason);
        $this->dirty = true;
    }

    /**
     * Add a product; one that is already on the offer raises that line's qty by 1 instead (user, 2026-10-19).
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
                    $this->repriceLine($index);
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
        ];

        $index = array_key_last($this->lines);
        $this->repriceLine($index);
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
        $this->repriceLine($index);
        $this->dirty = true;
    }

    /**
     * Typing a price makes the line manual; a quantity change re-prices an automatic line.
     */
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
            $this->repriceLine($index);
        }
    }

    /**
     * Save draft (sticky bar, Ctrl/⌘+S): stays on the page.
     */
    public function save(OfferWorkflow $workflow): void
    {
        if ($this->persist($workflow) !== null) {
            $this->statusMessage = trim(__('crm.offer_editor.saved').' '.$this->repriceNotice);
            $this->dispatch('crm-guard-clean');
        }
    }

    /**
     * Send, part 1: save the draft if anything changed. The recipient picker opens only on ok.
     *
     * @return array{ok: bool, error?: string}
     */
    public function saveForSend(OfferWorkflow $workflow): array
    {
        $error = $this->saveQuietly($workflow);

        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }

        $warning = $this->agreementEndWarning();

        return $warning === null ? ['ok' => true] : ['ok' => true, 'warningTitle' => __('agreements.send_warning_title'), 'warnings' => [$warning]];
    }

    /**
     * S8 (user decision 2026-11-06): the offer stays valid after the client's agreement in force ends. A warning in
     * the send dialog, never a block: the sent offer keeps its prices (review §6.4).
     */
    public function agreementEndWarning(): ?string
    {
        $offer = $this->offer;
        $company = $offer->company;
        $agreement = $company === null ? null : app(PriceResolver::class)->activeAgreement($company);

        if ($agreement === null || $offer->valid_until === null || ! $offer->valid_until->gt($agreement->valid_to)) {
            return null;
        }

        return __('agreements.send_warning', [
            'number' => $agreement->number,
            'date' => $agreement->valid_to->translatedFormat('j M Y'),
            'until' => $offer->valid_until->translatedFormat('j M Y'),
        ]);
    }

    /**
     * Send, part 2 (the picker's "Mark as sent and copy link"): mark the saved draft as sent to the recipient. The
     * page then copies the returned link itself (window.crmCopyText) and opens the offer.
     *
     * @return array{url: string, redirect: string}|string the error to show in the dialog
     */
    public function sendDraft(OfferWorkflow $workflow, ?int $recipientUserId = null): array|string
    {
        if (($error = $this->saveQuietly($workflow)) !== null) {
            return $error;
        }

        $offer = $this->offer;
        $response = Gate::inspect('send', $offer);

        if ($response->denied()) {
            if (! $offer->isVisibleTo(auth()->user())) {
                $response->authorize();
            }

            return $response->message() ?? __('crm.documents.errors.wrong_status', ['status' => $offer->fresh()->status->label()]);
        }

        try {
            $sent = $workflow->send($offer, auth()->user(), $recipientUserId);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return $exception->getMessage();
        }

        session()->flash('status', __('crm.offer_ui.flash.sent_copied'));

        return ['url' => $sent->publicUrl(), 'redirect' => route('crm.offers.show', $sent)];
    }

    /**
     * Save when there are changes; returns the reason it could not be saved, or null.
     */
    private function saveQuietly(OfferWorkflow $workflow): ?string
    {
        if (! $this->dirty) {
            return null;
        }

        try {
            $saved = $this->persist($workflow);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return __('crm.offer_editor.fix_errors');
        }

        return $saved === null ? ($this->getErrorBag()->first('transition') ?: __('crm.offer_editor.fix_errors')) : null;
    }

    private function persist(OfferWorkflow $workflow): ?Offer
    {
        $offer = $this->offer;
        $this->authorize('update', $offer);

        $existingItemIds = $offer->items()->pluck('id')->all();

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

        $before = RepriceNotice::snapshot($offer->price_agreement_id, $offer->items()->get());

        try {
            $saved = $workflow->update($offer, auth()->user(), $this->headerForWorkflow($this->applied), $lines);
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return null;
        }

        $this->repriceNotice = RepriceNotice::compare($before, $saved->price_agreement_id, $saved->items()->get());
        $this->resetErrorBag();
        unset($this->offer);
        $this->loadOffer($saved->fresh(), keepFields: $this->headerChanged());

        return $saved;
    }

    /**
     * Read the saved offer into the applied header and the lines (item ids change on every save).
     */
    private function loadOffer(Offer $offer, bool $keepFields = false): void
    {
        $this->applied = [
            'companyId' => $offer->company_id,
            'contactUserId' => $offer->contact_user_id,
            'priceTypeId' => $offer->price_type_id,
            'language' => $offer->language,
            'languageChosen' => true,
            'templateId' => $offer->offer_template_id,
            'validUntil' => $offer->valid_until?->toDateString() ?? OfferWorkflow::defaultValidUntil()->toDateString(),
            'notes' => (string) $offer->notes,
        ];

        if (! $keepFields) {
            $this->fillHeaderFields($this->applied);
        }

        $offer->loadMissing('items.product');
        $this->lines = $offer->items->map(fn ($item): array => [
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
        ])->all();

        $this->dirty = false;
        $this->highlightKey = null;
        unset($this->appliedCompany, $this->appliedContacts, $this->appliedTemplateProblem, $this->sendBlockedReason);
    }

    private function flashLine(int $index, string $message): void
    {
        $this->highlightKey = $this->lines[$index]['key'];
        $this->highlightTick++;
        $this->statusMessage = $message;
        $this->dirty = true;
    }

    /**
     * The re-price confirm summary: lines re-priced, lines kept, total before → after and, for a new client, its
     * recipient and language.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function repricePreview(): array
    {
        $before = $this->totals['total'];
        $snapshot = [$this->lines, $this->applied];

        $this->applied = $this->headerFields();
        unset($this->appliedCompany);
        [$affected, $kept] = $this->repriceLines();
        $after = DocumentTotals::header(collect($this->lines)->map(fn (array $line): array => DocumentTotals::line(
            is_numeric($line['qty']) ? $line['qty'] : 0, is_numeric($line['unit_price']) ? $line['unit_price'] : 0,
            is_numeric($line['discount_pct']) ? $line['discount_pct'] : 0, $line['vat_rate'],
        ))->all())['total'];

        [$this->lines, $this->applied] = $snapshot;
        unset($this->appliedCompany);

        $money = fn (float $amount): string => number_format($amount, 0, ',', ' ').' '.__('crm.documents.currency');
        $summary = [
            [__('crm.offer_ui.confirm.reprice_lines'), (string) $affected],
            [__('crm.offer_ui.confirm.reprice_kept'), (string) $kept],
            [__('crm.offer_ui.confirm.reprice_total'), $money($before).' → '.$money($after)],
        ];

        if ($this->companyId !== $this->applied['companyId']) {
            $recipient = $this->contacts->firstWhere('id', $this->contactUserId);
            $summary[] = [__('crm.offer_ui.recipient'), $recipient === null ? '—' : $recipient->name.($recipient->id === $this->company?->default_contact_user_id ? ' ★' : '')];
            $summary[] = [__('crm.offer_ui.language'), (string) config('crm.locale_names.'.$this->language, $this->language)];
        }

        return $summary;
    }

    /**
     * Re-price every automatic line. Returns [re-priced, kept] where kept = manual, agreement-priced or
     * unavailable lines.
     *
     * @return array{0: int, 1: int}
     */
    private function repriceLines(): array
    {
        $automatic = array_keys(array_filter($this->lines, fn (array $line): bool => ! $line['manual'] && ! $line['unavailable']));
        $kept = count($this->lines) - count($automatic);
        $affected = 0;

        $this->repriceIndexes($automatic);

        foreach ($automatic as $index) {
            $this->lines[$index]['price_source'] === PriceSource::Agreement->value ? $kept++ : $affected++;
        }

        return [$affected, $kept];
    }

    private function repriceLine(int $index): void
    {
        $this->repriceIndexes([$index]);
    }

    /**
     * Re-price the given lines with one product query and one batch price resolution, for the applied client and
     * price type. A line whose product was archived after it was quoted is never re-priced: callers skip it.
     *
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
        $offer = $this->offer;
        $offer->loadMissing(['manager:id,name', 'creator:id,name']);
        $offer->load(['statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')]);

        return view('livewire.crm.offers.form', [
            'offer' => $offer,
            'appliedTemplate' => $this->applied['templateId'] === null ? null : OfferTemplate::withTrashed()->find($this->applied['templateId']),
            'appliedPriceType' => $this->applied['priceTypeId'] === null ? null : PriceType::find($this->applied['priceTypeId']),
            'unsaved' => $this->dirty || $this->headerChanged(),
        ])->title($offer->number);
    }
}
