{{--
    New offer step 2 "Lines" = the draft's document page (user decisions 2026-10-18…20): header summary + Edit
    header (opens the panel's Details with the editable header: Apply / Cancel, re-price confirm), the product
    search, one-row lines (phones: tap a row → bottom sheet) and a sticky bar with Send to customer and Save draft.
    The panel keeps Print · PDF, Delete draft, the customer link, details, totals and history. Leaving with unsaved
    changes asks first (x-crm.unsaved-guard).
--}}
@php($cellInput = 'h-9 w-full rounded-md border border-line bg-white px-2 text-right text-[13px] tabular-nums outline-none focus:border-primary')
@php($sheetInput = 'min-h-12 w-full rounded-lg border border-line bg-white px-3 text-right text-base tabular-nums outline-none focus:border-primary')
@php($localeNames = config('crm.locale_names'))
@php($appliedCompany = $this->appliedCompany)
@php($appliedContacts = $this->appliedContacts)
@php($recipient = $appliedContacts->firstWhere('id', $applied['contactUserId']))
@php($headerErrors = $errors->hasAny(\App\Livewire\Crm\Offers\Form::HEADER_FIELDS))
@php($headerChanged = $this->headerChanged())
@php($sendBlocked = $this->sendBlockedReason)
@php($templateProblem = $this->appliedTemplateProblem)
@php($productSearchLong = \App\Services\Search\SearchTerm::isLongEnough($productSearch))
@php($sendDialog = [
    'title' => __('crm.offer_ui.confirm.send_title', ['number' => $offer->number]),
    'body' => __('crm.offer_ui.confirm.send_body'),
    'confirm' => __('crm.offer_ui.confirm.send_confirm'),
    'busy' => __('crm.offer_ui.confirm.send_busy'),
    'tone' => 'primary',
    'options' => $appliedContacts->map(fn ($contact) => [
        'value' => $contact->id,
        'label' => $contact->name.($contact->id === $appliedCompany?->default_contact_user_id ? ' ★' : ''),
        'badge' => $contact->pivot->contact_role?->label(),
        'hint' => collect([$contact->pivot->position, $contact->phone ? \App\Services\Settings\CompanyDetails::formatPhone($contact->phone) : null, $contact->hasTelegram() ? 'Telegram' : null])->filter()->implode(' · '),
    ])->values()->all(),
    'optionsLabel' => __('crm.offer_ui.recipient'),
    'choice' => $recipient?->id ?? $appliedCompany?->default_contact_user_id,
    'note' => __('crm.offer_ui.confirm.send_channel'),
])
<div data-guard-scope data-offer-editor
     x-data="{
         sending: false,
         editHeader(focusId = null) {
             Alpine.$data(document.querySelector('.doc-page')).openPanel();
             $dispatch('crm-open-section', { name: 'details' });
             setTimeout(() => (document.getElementById(focusId ?? '') ?? document.getElementById('h-change-client') ?? document.getElementById('h-client-search'))?.focus({ preventScroll: false }), 120);
         },
         focusDetails() {
             document.querySelector('[aria-controls=doc-section-details]')?.focus();
         },
         async applyHeader() {
             const result = await $wire.applyHeader();
             if (! result) { return; }
             if (result.confirm) {
                 $store.confirm.ask({
                     title: result.title,
                     body: result.body,
                     summary: result.summary,
                     confirm: @js(__('crm.offer_ui.confirm.reprice_confirm')),
                     action: async () => { await $wire.applyHeader(true); this.focusDetails(); },
                     onCancel: () => $wire.cancelHeader(),
                 });
                 return;
             }
             this.focusDetails();
         },
         async send(button) {
             if (this.sending) { return; }
             this.sending = true;
             const saved = await $wire.saveForSend();
             this.sending = false;
             if (! saved || ! saved.ok) { return; }
             const dialog = JSON.parse(button.dataset.sendDialog);
             $store.confirm.ask(Object.assign(dialog, saved.warnings ? { warningTitle: saved.warningTitle, warnings: saved.warnings } : {}, {
                 action: async (input) => {
                     const sent = await $wire.sendDraft(input.choice ? Number(input.choice) : null);
                     if (typeof sent === 'string') { return sent; }
                     if (! sent || ! sent.url) { return @js(__('crm.confirm.failed')); }
                     {{-- Copied by the page itself, right after the click (A5); the result is shown on the offer page. --}}
                     const copied = await window.crmCopyText(sent.url);
                     Alpine.store('copyResult').carry(sent.url, copied);
                     window.crmLeaving = true;
                     window.location.assign(sent.redirect);
                     return false;
                 },
             }));
         },
     }"
     x-on:keydown.ctrl.s.window.prevent="$wire.save()" x-on:keydown.meta.s.window.prevent="$wire.save()">
    <x-crm.unsaved-guard :dirty="$unsaved" track-input
                         :title="__('crm.offer_editor.leave_title')" :body="__('crm.offer_editor.leave_body', ['number' => $offer->number])"
                         :confirm="__('crm.offer_editor.discard')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.offers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.offers') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.offers.show', $offer) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">{{ $offer->number }}</a>
    </nav>

    @include('livewire.crm.offers.partials.stepper', ['step' => 2])

    {{-- S15 D35: a tender's offer says so, with a link back for those who may open the tender. --}}
    @if ($tenderInfo = \App\Services\Tenders\TenderView::forDocument($offer->id, auth()->user()))
        <div class="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-[11px] border border-violet-200 bg-violet-50 px-4 py-3 text-sm text-violet-900" data-tender-banner>
            <span class="font-semibold">{{ __('tenders_ui.offer_page.editor_banner', ['key' => $tenderInfo['url'] ? $tenderInfo['tender']->key() : $tenderInfo['label']]) }}</span>
            @if ($tenderInfo['url'])
                <a href="{{ $tenderInfo['url'] }}" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('tenders_ui.offer_page.editor_banner_link') }}</a>
            @endif
        </div>
    @endif

    <p class="sr-only" role="status" data-status-line>{{ $statusMessage }}</p>
    @if ($statusMessage !== '')
        <div class="mb-3 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-2.5 text-sm text-ok-fg" aria-hidden="true" wire:key="status-{{ md5($statusMessage.$highlightTick) }}">{{ $statusMessage }}</div>
    @endif
    @if ($notice)
        <div class="mb-3 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-2.5 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-3 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror
    @if ($errors->hasAny(['lines', 'lines.*']) || collect($errors->keys())->contains(fn ($key) => str_starts_with($key, 'lines.')))
        <div class="mb-3 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ __('crm.offer_editor.fix_errors') }}</div>
    @endif

    <x-crm.document-page :open-for-errors="$headerErrors || $openHeader">
        <x-slot:title><span class="font-mono">{{ $offer->number }}</span></x-slot:title>

        <x-slot:badges>
            <x-crm.badge :tone="\App\Enums\OfferStatus::Draft->tone()">{{ \App\Enums\OfferStatus::Draft->label() }}</x-crm.badge>
            <x-crm.sync-badge :state="$offer->sync_state" :awaiting-client="$offer->isFromWebsite() && $offer->awaitsClientVerification()" :awaiting-company="$offer->awaitsCompanyInOneC()" />
        </x-slot:badges>
        <x-slot:barExtra><x-crm.tasks-count :record="$offer" /></x-slot:barExtra>

        <x-slot:total><x-crm.money :amount="$this->totals['total']" /></x-slot:total>

        {{-- Save and Send live only in the sticky bar (user, 2026-10-19). --}}
        <x-slot:actions>
            @include('livewire.crm.offers.partials.website-request', ['offer' => $offer])
            <div>
                <div class="mb-1.5 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('crm.offer_ui.customer_document') }}</div>
                <div class="grid grid-cols-2 gap-2">
                    <x-crm.panel-action icon="printer" :label="__('crm.offer_ui.print')" :href="route('crm.offers.print', $offer)" target="_blank" rel="noopener" data-action="print" />
                    <x-crm.panel-action icon="download" :label="__('crm.offer_ui.pdf')" :href="route('crm.offers.pdf', $offer)" data-action="pdf" data-guard-skip />
                </div>
            </div>
            @can('delete', $offer)
                <div class="mt-1 border-t border-dashed border-line pt-3">
                    <x-crm.panel-action variant="danger" icon="trash" :label="__('crm.offers.actions.delete')" data-action="delete"
                                        x-on:click="$store.confirm.ask({
                                            title: {{ \Illuminate\Support\Js::from(__('crm.offer_ui.confirm.delete_title', ['number' => $offer->number])) }},
                                            body: {{ \Illuminate\Support\Js::from(__('crm.offer_ui.confirm.delete_body')) }},
                                            confirm: {{ \Illuminate\Support\Js::from(__('crm.offer_ui.confirm.delete_confirm')) }},
                                            busy: {{ \Illuminate\Support\Js::from(__('crm.offer_ui.confirm.delete_busy')) }},
                                            tone: 'danger',
                                            action: async () => { window.crmLeaving = true; const result = await $wire.delete(); if (typeof result === 'string') { window.crmLeaving = false; } return result; },
                                        })" />
                </div>
            @endcan
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.offers.partials.link-section', ['offer' => $offer, 'quick' => false])

            {{-- The editable offer header (user, 2026-10-19): Apply re-prices after a confirm, Cancel restores. --}}
            <x-crm.panel-section name="details" :title="__('crm.documents.panel.details')" :force-open="$headerErrors || $openHeader" data-header-editor>
                <div class="flex flex-col gap-4 px-4 pt-1 pb-4 sm:px-4.5">
                    @if ($headerErrors)
                        <div class="rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg" role="alert" data-header-errors>{{ __('crm.offer_editor.fix_errors') }}</div>
                    @endif

                    @include('livewire.crm.offers.partials.header-fields', ['p' => 'h', 'compact' => true])

                    <div class="flex flex-col gap-2">
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" wire:click="cancelHeader" @disabled(! $headerChanged) data-action="header-cancel"
                                    class="min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg disabled:cursor-not-allowed disabled:opacity-50 min-[1100px]:min-h-10 min-[1100px]:text-[13px]">{{ __('crm.offer_editor.cancel') }}</button>
                            <button type="button" x-on:click="applyHeader()" @disabled(! $headerChanged) data-action="header-apply"
                                    class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-3 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-50 min-[1100px]:min-h-10 min-[1100px]:text-[13px]">{{ __('crm.offer_editor.apply') }}</button>
                        </div>
                        <p @class(['text-[12.5px]', 'font-semibold text-warn-fg' => $headerChanged, 'text-ink-soft' => ! $headerChanged]) role="status" data-header-state>
                            {{ $headerChanged ? __('crm.offer_editor.header_pending') : __('crm.offer_editor.no_header_changes') }}
                        </p>
                    </div>

                    <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2 border-t border-line pt-3 text-sm sm:text-[13px]">
                        @include('livewire.crm.offers.partials.website-details', ['offer' => $offer])
                        <dt class="text-ink-soft">{{ __('crm.documents.manager') }}</dt>
                        <dd class="break-words">{{ $offer->manager?->name ?? '—' }}</dd>
                        <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt>
                        <dd>{{ $offer->created_at?->translatedFormat('j M Y, H:i') }}@if ($offer->creator) · {{ $offer->creator->name }}@endif</dd>
                        <dt class="text-ink-soft">{{ __('crm.offer_editor.last_saved') }}</dt>
                        <dd>{{ $offer->updated_at?->translatedFormat('j M Y, H:i') }}</dd>
                    </dl>
                </div>
            </x-crm.panel-section>

            <x-crm.panel-section name="totals" :title="__('crm.documents.panel.totals')">
                <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
                    <dt class="font-semibold">{{ __('crm.documents.total_incl_vat') }}</dt>
                    <dd class="text-right text-base font-bold"><x-crm.money :amount="$this->totals['total']" /></dd>
                    <dt class="text-ink-soft">{{ __('crm.documents.vat') }}</dt>
                    <dd class="text-right text-ink-soft"><x-crm.money :amount="$this->totals['vat_total']" /></dd>
                    <dt class="text-ink-soft">{{ __('crm.documents.net') }}</dt>
                    <dd class="text-right text-ink-soft"><x-crm.money :amount="$this->totals['subtotal']" /></dd>
                </dl>
            </x-crm.panel-section>

            @include('livewire.crm.tasks.partials.mount', ['record' => $offer])

            <x-crm.panel-section name="history" :title="__('crm.documents.history')">
                <x-crm.status-timeline :history="$offer->statusHistory" :statuses="\App\Enums\OfferStatus::class" />
            </x-crm.panel-section>
        </x-slot:sections>

        {{-- Header summary (the applied header). --}}
        <section class="@container rounded-[14px] border border-line bg-white px-4 py-3 sm:px-4.5" aria-labelledby="header-summary-title" data-header-summary>
            <div class="flex flex-wrap items-center gap-2">
                <h2 id="header-summary-title" class="text-[15px] font-bold">{{ __('crm.offer_editor.step_header') }}</h2>
                @if ($templateProblem)
                    <x-crm.badge tone="bad" data-cant-send>{{ __('crm.offer_editor.cant_send') }}</x-crm.badge>
                @endif
                <button type="button" x-on:click="editHeader()" data-action="edit-header"
                        class="ml-auto inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                    <x-crm.icon name="edit" :size="15" /> {{ __('crm.offer_editor.edit_header') }}
                </button>
            </div>
            {{-- Columns follow the card width, not the screen (the Details panel takes ~360px): 1 / 2 / 3 label-value pairs. --}}
            <dl class="mt-2 grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-1.5 text-sm sm:text-[13px] @xl:grid-cols-[repeat(2,minmax(0,auto)_1fr)] @4xl:grid-cols-[repeat(3,minmax(0,auto)_1fr)]">
                <dt class="text-ink-soft">{{ __('crm.documents.client') }}</dt>
                <dd class="min-w-0 font-semibold break-words">{{ $appliedCompany?->displayName() ?? '—' }}</dd>
                <dt class="text-ink-soft">{{ __('crm.offer_ui.recipient') }}</dt>
                <dd class="min-w-0 break-words">{{ $recipient?->name ?? '—' }}@if ($recipient?->pivot->contact_role) <x-crm.badge tone="muted">{{ $recipient->pivot->contact_role->label() }}</x-crm.badge>@endif</dd>
                <dt class="text-ink-soft">{{ __('crm.offers.valid_until') }}</dt>
                <dd>{{ $applied['validUntil'] ? \Illuminate\Support\Carbon::parse($applied['validUntil'])->translatedFormat('j M Y') : '—' }}</dd>
                <dt class="text-ink-soft">{{ __('crm.offer_ui.language') }}</dt>
                <dd>{{ $localeNames[$applied['language']] ?? $applied['language'] }}</dd>
                <dt class="text-ink-soft">{{ __('crm.offer_ui.template') }}</dt>
                <dd class="min-w-0 break-words">{{ $appliedTemplate?->name ?? '—' }}</dd>
                <dt class="text-ink-soft">{{ __('crm.offer_ui.price_type') }}</dt>
                <dd class="flex flex-wrap items-center gap-1.5">{{ $appliedPriceType?->name ?? '—' }} <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge></dd>
            </dl>
        </section>

        {{-- Lines: product search + one row per line at every width; phones edit a line in a bottom sheet. --}}
        <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" x-data="{ sheet: null }" x-on:crm-open-line-sheet.window="const key = $event.detail; sheet = key; $nextTick(() => setTimeout(() => { const price = document.getElementById('sheet-price-' + key); price?.focus(); price?.select(); }, 30))" data-lines="editor">
            <div class="flex items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2>
                <span class="text-ink-soft">{{ count($lines) }}</span>
            </div>

            <div class="border-b border-line px-4 py-4 sm:px-4.5" data-guard-ignore
                 x-data="{
                     active: -1,
                     options() { return [...$root.querySelectorAll('[role=option]')]; },
                     move(step) {
                         const options = this.options();
                         if (! options.length) { return; }
                         this.active = (this.active + step + options.length) % options.length;
                         options[this.active].scrollIntoView({ block: 'nearest' });
                     },
                     async pick(productId) {
                         await $wire.addProduct(productId);
                         this.active = -1;
                         $refs.productSearch.focus();
                         $refs.productSearch.select();
                     },
                 }">
                <label for="product-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('crm.offers.form.add_product') }}</label>
                <div @class(['flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary', 'opacity-60' => ! $this->canAddProducts()]) x-on:click="$refs.productSearch.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input id="product-search" x-ref="productSearch" type="search" autocomplete="off" wire:model.live.debounce.300ms="productSearch"
                           role="combobox" aria-autocomplete="list" aria-controls="product-results" aria-describedby="product-search-hint"
                           aria-expanded="{{ $productSearchLong && $this->canAddProducts() ? 'true' : 'false' }}"
                           x-bind:aria-activedescendant="active >= 0 ? 'product-option-' + active : null"
                           x-on:input="active = -1; document.getElementById('product-results')?.setAttribute('data-stale', '')"
                           x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                           x-on:keydown.enter.prevent="if (active >= 0) { options()[active]?.click(); }"
                           x-on:keydown.escape.prevent="$wire.set('productSearch', ''); active = -1"
                           @if ($justCreated) autofocus x-init="$nextTick(() => $el.focus())" @endif
                           placeholder="{{ __('crm.offer_editor.product_search') }}" @disabled(! $this->canAddProducts())
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                @if (! $this->canAddProducts())
                    <p id="product-search-hint" class="mt-1 text-[12.5px] text-warn-fg" data-search-disabled>{{ __('crm.offer_ui.price_type_search_disabled') }}
                        <button type="button" x-on:click="editHeader('h-price-type')" class="inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_editor.edit_header') }}</button>
                    </p>
                @elseif (! $productSearchLong)
                    <p id="product-search-hint" class="mt-1 text-[12.5px] text-ink-soft" data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
                @else
                    <p id="product-search-hint" class="sr-only">{{ __('crm.offer_editor.results_label') }}</p>
                @endif

                @if ($productSearchLong && $this->canAddProducts())
                    <ul id="product-results" role="listbox" aria-label="{{ __('crm.offer_editor.results_label') }}" class="mt-2 max-h-96 divide-y divide-line overflow-y-auto rounded-[9px] border border-line transition-opacity data-stale:pointer-events-none data-stale:opacity-40"
                        data-term="{{ $productSearch }}" wire:loading.attr="data-stale" wire:target="productSearch"
                        x-on:click.capture="if ($el.hasAttribute('data-stale') || $el.dataset.term !== $refs.productSearch.value) { $event.preventDefault(); $event.stopImmediatePropagation(); }">
                        @forelse ($this->productResults as $result)
                            @php($product = $result['product'])
                            @php($unit = \App\Models\Product::unitLabel($product->unit))
                            <li id="product-option-{{ $loop->index }}" role="option" wire:key="product-result-{{ $product->id }}"
                                x-bind:aria-selected="(active === {{ $loop->index }}).toString()" aria-selected="false"
                                x-on:click="pick({{ $product->id }})" x-on:mouseenter="active = {{ $loop->index }}"
                                x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                class="flex min-h-11 cursor-pointer flex-col gap-1 px-3 py-2 text-left hover:bg-muted-bg @xl:flex-row @xl:items-center @xl:justify-between">
                                <span class="min-w-0">
                                    <span class="block font-semibold break-words">{{ $product->name }}</span>
                                    <span class="block font-mono text-xs text-ink-soft">{{ $product->sku }}</span>
                                    @if ($result['on_offer'] !== null)
                                        <span class="mt-0.5 block text-[12px] font-semibold text-info-fg" data-on-offer>{{ __('crm.offer_editor.on_offer', ['qty' => $result['on_offer'].' '.$unit]) }}</span>
                                    @endif
                                </span>
                                <span class="flex flex-wrap items-center gap-1.5 text-sm @xl:justify-end sm:text-[12.5px]">
                                    <x-crm.money :amount="$result['price']" class="font-semibold" />
                                    <x-crm.badge tone="muted">{{ __('crm.documents.price_source.'.$result['source']->value) }}</x-crm.badge>
                                    @if ($result['available'] > 0)
                                        <x-crm.badge tone="ok">{{ __('crm.offer_editor.in_stock', ['qty' => rtrim(rtrim(number_format($result['available'], 3, '.', ''), '0'), '.').' '.$unit]) }}</x-crm.badge>
                                    @else
                                        <x-crm.badge tone="warn">{{ __('crm.offer_editor.out_of_stock') }}</x-crm.badge>
                                    @endif
                                </span>
                            </li>
                        @empty
                            <li class="px-3 py-3 text-sm text-ink-soft" role="presentation">{{ __('crm.offers.form.no_products') }}</li>
                        @endforelse
                    </ul>
                @endif
            </div>

            @if ($lines === [])
                <x-crm.empty-state icon="products" :title="__('crm.offer_editor.no_lines')" :hint="__('crm.offer_editor.no_lines_hint', ['type' => $appliedPriceType?->name ?? '—'])" />
            @else
                <table class="w-full table-fixed border-collapse text-[13px] tabular-nums">
                    <thead>
                        <tr class="text-[11.5px] font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase">
                            <th scope="col" class="border-b border-line px-2 py-2.5 text-left @xl:px-4">{{ __('crm.documents.product') }}</th>
                            <th scope="col" class="w-[54px] truncate border-b border-line px-1.5 py-2.5 text-right @xl:w-24">{{ __('crm.documents.qty') }}</th>
                            <th scope="col" class="w-[72px] truncate border-b border-line px-1.5 py-2.5 text-right @xl:w-32">{{ __('crm.documents.unit_price') }}</th>
                            <th scope="col" class="w-9 truncate border-b border-line px-1.5 py-2.5 text-right @xl:w-20" title="{{ __('crm.offers.form.discount_pct') }}">%</th>
                            <th scope="col" class="w-[80px] truncate border-b border-line px-2 py-2.5 text-right @xl:w-32">{{ __('crm.documents.line_total') }}</th>
                            <th scope="col" class="hidden w-11 border-b border-line @xl:table-cell"><span class="sr-only">{{ __('crm.offers.form.remove_line') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $index => $line)
                            @php($marker = $line['manual'] ? 'manual' : ($line['price_source'] === 'agreement' ? 'agreement' : null))
                            @php($lineError = collect(['product_id', 'qty', 'discount_pct', 'unit_price'])->map(fn ($field) => $errors->first("lines.{$index}.{$field}"))->filter()->first())
                            @php($flash = $line['key'] === $highlightKey)
                            <tr wire:key="line-{{ $line['key'] }}-{{ $flash ? $highlightTick : 0 }}" @class(['border-b border-line align-middle', 'line-flash' => $flash]) data-line-row @if ($flash) data-line-flash @endif>
                                <td class="px-2 py-2 @xl:px-4">
                                    {{-- Phones: the whole name is a 44px target that opens the line's bottom sheet (A8). --}}
                                    <button type="button" x-on:click="sheet = @js($line['key'])"
                                            class="-my-2 block min-h-11 w-full cursor-pointer truncate py-2.5 text-left font-semibold @xl:pointer-events-none @xl:my-0 @xl:min-h-0 @xl:py-0"
                                            aria-label="{{ __('crm.offer_ui.line.edit', ['number' => $index + 1]) }}: {{ $line['name'] }}" title="{{ $line['name'] }}">
                                        {{ $line['name'] }}<span class="hidden font-mono text-xs font-normal text-ink-soft @xl:inline"> · {{ $line['sku'] ?? '—' }}</span>
                                    </button>
                                    @if ($line['unavailable'] ?? false)
                                        <x-crm.badge tone="warn" class="mt-1">{{ __('crm.documents.'.($line['unavailable_reason'] ?? 'archived').'_product') }}</x-crm.badge>
                                    @endif
                                    @if (! $line['manual'] && is_numeric($line['unit_price']) && (float) $line['unit_price'] <= 0)
                                        <x-crm.badge tone="warn" class="mt-1" data-price-needed>{{ __('website.crm.offer.price_needed') }}</x-crm.badge>
                                    @endif
                                    @if ($line['manual'] && $line['product_id'] !== null && ! ($line['unavailable'] ?? false))
                                        <button type="button" wire:click="resetPrice({{ $index }})" class="hidden cursor-pointer text-[12px] font-semibold text-primary hover:underline @xl:inline">{{ __('crm.offers.form.reset_price') }}</button>
                                    @endif
                                    @if ($lineError)
                                        <p class="mt-1 text-[12px] text-bad-fg">{{ $lineError }}</p>
                                    @endif
                                </td>
                                <td class="px-1.5 py-2 text-right">
                                    <span class="@xl:hidden">{{ $line['qty'] }}</span>
                                    <label for="line-qty-{{ $line['key'] }}" class="sr-only">{{ __('crm.documents.qty') }} ({{ \App\Models\Product::unitLabel($line['unit']) }})</label>
                                    <input id="line-qty-{{ $line['key'] }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $index }}.qty" class="{{ $cellInput }} hidden @xl:block">
                                </td>
                                <td class="px-1.5 py-2 text-right">
                                    <div class="flex items-center justify-end gap-1">
                                        @if ($marker)
                                            <span @class(['inline-flex size-2 flex-none rounded-full @xl:size-auto @xl:rounded @xl:px-1 @xl:text-[10px] @xl:leading-4 @xl:font-bold', 'bg-amber-500 @xl:bg-warn-bg @xl:text-warn-fg' => $marker === 'manual', 'bg-blue-500 @xl:bg-info-bg @xl:text-info-fg' => $marker === 'agreement'])
                                                  title="{{ __("crm.offer_ui.line.{$marker}_hint") }}" data-price-marker="{{ $marker }}"><span class="sr-only @xl:not-sr-only">{{ __("crm.offer_ui.line.{$marker}") }}</span></span>
                                        @endif
                                        <span class="truncate @xl:hidden"><x-crm.money :amount="is_numeric($line['unit_price']) ? $line['unit_price'] : 0" :currency="false" /></span>
                                        <label for="line-price-{{ $line['key'] }}" class="sr-only">{{ __('crm.documents.unit_price') }}</label>
                                        <input id="line-price-{{ $line['key'] }}" type="text" inputmode="numeric" wire:model.live.debounce.400ms="lines.{{ $index }}.unit_price"
                                               @class([$cellInput, 'hidden @xl:block', 'border-amber-400 bg-warn-bg' => $line['manual']])>
                                    </div>
                                </td>
                                <td class="px-1.5 py-2 text-right text-ink-soft">
                                    <span class="@xl:hidden">{{ (float) $line['discount_pct'] > 0 ? (float) $line['discount_pct'].'%' : '—' }}</span>
                                    <label for="line-discount-{{ $line['key'] }}" class="sr-only">{{ __('crm.offers.form.discount_pct') }}</label>
                                    <input id="line-discount-{{ $line['key'] }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $index }}.discount_pct" class="{{ $cellInput }} hidden @xl:block">
                                </td>
                                <td class="truncate px-2 py-2 text-right font-semibold"><x-crm.money :amount="$this->lineAmounts[$index]['line_total'] ?? 0" :currency="false" /></td>
                                <td class="hidden px-1 py-2 text-center @xl:table-cell">
                                    <button type="button" wire:click="removeLine({{ $index }})" aria-label="{{ __('crm.offers.form.remove_line') }}: {{ $line['name'] }}" title="{{ __('crm.offers.form.remove_line') }}"
                                            class="inline-flex size-9 cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-bad-bg hover:text-red-600">
                                        <x-crm.icon name="close" :size="15" />
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="4" class="px-2 pt-3 pb-3 text-[11.5px] text-ink-soft @xl:px-4">{{ __('crm.offer_ui.line.legend') }}</td>
                            <td class="px-2 pt-3 pb-3 text-right font-bold"><x-crm.money :amount="$this->totals['total']" :currency="false" /></td>
                            <td class="hidden @xl:table-cell"></td>
                        </tr>
                    </tfoot>
                </table>

                {{-- Phone editing: a bottom sheet per line (16px inputs, no iOS zoom, 48px buttons). --}}
                @foreach ($lines as $index => $line)
                    <div wire:key="line-sheet-{{ $line['key'] }}" x-show="sheet === @js($line['key'])" x-cloak class="fixed inset-0 z-[60] flex items-end" x-on:keydown.escape.stop="sheet = null" data-line-sheet>
                        <div class="absolute inset-0 bg-ink/45" x-on:click="sheet = null" aria-hidden="true"></div>
                        <div class="relative max-h-[92dvh] w-full overflow-y-auto rounded-t-2xl bg-white px-4 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))]" role="dialog" aria-modal="true"
                             aria-labelledby="line-sheet-title-{{ $line['key'] }}" x-trap.inert.noscroll="sheet === @js($line['key'])">
                            <h3 id="line-sheet-title-{{ $line['key'] }}" class="text-base font-bold">{{ __('crm.offer_ui.line.sheet_title', ['number' => $index + 1]) }}</h3>
                            <p class="mt-0.5 text-sm break-words">{{ $line['name'] }} · <span class="font-mono text-ink-soft">{{ $line['sku'] ?? '—' }}</span></p>
                            @if ($line['unavailable'] ?? false)
                                <p class="mt-2 rounded-lg bg-warn-bg px-3 py-2 text-[13px] text-warn-fg">{{ __('crm.documents.'.($line['unavailable_reason'] ?? 'archived').'_product_hint') }}</p>
                            @endif
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                <div>
                                    <label for="sheet-qty-{{ $line['key'] }}" class="mb-1 block text-sm font-semibold">{{ __('crm.documents.qty') }} ({{ \App\Models\Product::unitLabel($line['unit']) }})</label>
                                    <input id="sheet-qty-{{ $line['key'] }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $index }}.qty" class="{{ $sheetInput }}">
                                </div>
                                <div>
                                    <label for="sheet-discount-{{ $line['key'] }}" class="mb-1 block text-sm font-semibold">{{ __('crm.offers.form.discount_pct') }}</label>
                                    <input id="sheet-discount-{{ $line['key'] }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $index }}.discount_pct" class="{{ $sheetInput }}">
                                </div>
                                <div class="col-span-2">
                                    <label for="sheet-price-{{ $line['key'] }}" class="mb-1 block text-sm font-semibold">{{ __('crm.documents.unit_price') }}</label>
                                    <input id="sheet-price-{{ $line['key'] }}" type="text" inputmode="numeric" wire:model.live.debounce.400ms="lines.{{ $index }}.unit_price" @class([$sheetInput, 'border-amber-400 bg-warn-bg' => $line['manual']])>
                                    @if ($line['manual'] && $line['product_id'] !== null && ! ($line['unavailable'] ?? false))
                                        <button type="button" wire:click="resetPrice({{ $index }})" class="mt-1 inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-primary hover:underline">{{ __('crm.offers.form.reset_price') }}</button>
                                    @endif
                                </div>
                            </div>
                            <div class="mt-3 flex items-center justify-between text-sm">
                                <span class="text-ink-soft">{{ __('crm.documents.line_total') }}</span>
                                <x-crm.money :amount="$this->lineAmounts[$index]['line_total'] ?? 0" class="text-base font-bold" />
                            </div>
                            <div class="mt-4 grid grid-cols-2 gap-2">
                                <button type="button" wire:click="removeLine({{ $index }})" x-on:click="sheet = null"
                                        class="min-h-12 cursor-pointer rounded-[9px] border border-red-200 bg-white px-4 text-[15px] font-semibold text-red-600 hover:bg-bad-bg">{{ __('crm.offers.form.remove_line') }}</button>
                                <button type="button" x-on:click="sheet = null"
                                        class="min-h-12 cursor-pointer rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark">{{ __('crm.offer_ui.line.done') }}</button>
                            </div>
                        </div>
                    </div>
                @endforeach
            @endif
        </section>

        {{-- Sticky bar under the lines (user, 2026-10-19): total · lines · save state | Send to customer… | Save draft. --}}
        <div class="sticky bottom-0 z-20 rounded-[14px] border border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)] backdrop-blur sm:px-4.5"
             role="region" aria-label="{{ __('crm.offer_editor.bar_label') }}" data-sticky-bar>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <div class="min-w-0 flex-1 basis-full text-sm sm:basis-auto sm:text-[13px]" data-save-state>
                    <b class="tabular-nums"><x-crm.money :amount="$this->totals['total']" /></b>
                    · {{ trans_choice('crm.offer_editor.lines_count', count($lines), ['count' => count($lines)]) }}<br>
                    @if ($dirty)
                        <span class="font-semibold text-warn-fg" data-unsaved>{{ __('crm.offer_editor.unsaved') }}</span>
                    @else
                        <span class="text-ink-soft">{{ __('crm.offer_editor.saved_at', ['time' => $offer->updated_at?->format('H:i')]) }}</span>
                    @endif
                    @if ($headerChanged)
                        · <span class="font-semibold text-warn-fg" data-header-not-applied>{{ __('crm.offer_editor.header_not_applied') }}</span>
                    @endif
                </div>
                @can('send', $offer)
                    <button type="button" x-on:click="send($el)" data-action="send" data-send-dialog="{{ json_encode($sendDialog) }}"
                            @if ($sendBlocked) disabled aria-describedby="send-blocked-reason" @endif x-bind:aria-busy="sending ? 'true' : null"
                            class="inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg disabled:cursor-not-allowed disabled:opacity-60 sm:min-h-10 sm:flex-none sm:text-[13px]">
                        <x-crm.icon name="send" :size="16" /> {{ __('crm.offer_editor.send') }}
                    </button>
                @endcan
                <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save,saveForSend,sendDraft" data-action="save"
                        class="inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-10 sm:flex-none sm:text-[13px]">
                    <x-crm.icon name="save" :size="16" />
                    <span wire:loading.remove wire:target="save">{{ __('crm.offers.form.save') }}</span>
                    <span wire:loading wire:target="save">{{ __('crm.offer_editor.saving') }}</span>
                </button>
            </div>

            @if ($sendBlocked && $templateProblem && $sendBlocked === $templateProblem)
                {{-- The template lacks the chosen language (A6): the blocking reason with its fixes. --}}
                <div id="send-blocked-reason" class="mt-2 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" role="alert" data-send-blocked>
                    <p>{{ $templateProblem }}</p>
                    <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1">
                        @foreach ($appliedTemplate?->completeLanguages() ?? [] as $code)
                            <button type="button" wire:click="useLanguage('{{ $code }}')" wire:key="bar-fix-language-{{ $code }}"
                                    class="inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_switch_language', ['language' => $localeNames[$code]]) }}</button>
                        @endforeach
                        <button type="button" x-on:click="editHeader('h-template')" class="inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_choose_template') }}</button>
                        @if ($appliedTemplate && ! $appliedTemplate->trashed())
                            @can('settings.manage')
                                <a href="{{ route('crm.settings.offer-templates.edit', $appliedTemplate) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_fill_texts', ['language' => $localeNames[$applied['language']] ?? $applied['language']]) }} ↗</a>
                            @else
                                <span class="inline-flex min-h-11 items-center sm:min-h-0">{{ __('crm.offer_ui.ask_admin', ['language' => $localeNames[$applied['language']] ?? $applied['language'], 'template' => $appliedTemplate->name]) }}</span>
                            @endcan
                        @endif
                    </div>
                </div>
            @elseif ($sendBlocked)
                @php($unpriced = $this->unpricedLines())
                <p id="send-blocked-reason" class="mt-2 text-[12.5px] text-ink-soft" data-send-blocked-reason>
                    {{ $sendBlocked }}
                    @if ($unpriced['count'] > 0 && $sendBlocked === \App\Services\Documents\UnpricedLines::offerMessage($unpriced['count']))
                        {{-- Desktop: focus the price cell; phones (cell hidden): open the line's sheet. --}}
                        <button type="button" data-action="fix-unpriced" x-on:click="const field = document.getElementById(@js('line-price-'.$unpriced['first'])); if (field && field.offsetParent) { field.focus(); field.select(); } else { $dispatch('crm-open-line-sheet', @js($unpriced['first'])); }"
                                class="ml-1 inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary underline sm:min-h-0">{{ __('unpriced.fix_line') }}</button>
                    @endif
                    @if ($this->lockedClientId() !== null && auth()->user()->can('registrations.view') && ($pendingRegistration = $appliedCompany?->registrations()->pending()->latest('id')->first()))
                        <a href="{{ route('crm.registrations', ['registration' => $pendingRegistration->id]) }}" data-action="open-registration-bar"
                           class="ml-1 inline-flex min-h-11 items-center font-semibold text-primary underline sm:min-h-0">{{ __('website.crm.offer.open_registration') }}</a>
                    @endif
                </p>
            @endif
        </div>
    </x-crm.document-page>
</div>
