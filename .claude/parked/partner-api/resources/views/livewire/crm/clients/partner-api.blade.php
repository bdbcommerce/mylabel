{{--
    Partner price API of one company (user, 2026-10-29): token, endpoint, the picked products, Save (generates the
    file) and Rebuild now. Confirmations use x-crm.confirm-modal ($store.confirm), copying uses window.crmCopyText.
--}}
@php($company = $this->company)
@php($feed = $this->feed)
@php($tokenState = $feed?->hasToken() ? 'active' : ($feed?->token_revoked_at ? 'revoked' : 'none'))
@php($tokenTone = ['active' => 'ok', 'revoked' => 'warn', 'none' => 'muted'][$tokenState])
@php($productSearchLong = \App\Services\Search\SearchTerm::isLongEnough($productSearch))
@php($copyBox = "{ result: '', async copy() { const copied = await window.crmCopyText(this.\$refs.value.value, this.\$refs.value); this.\$refs.value.select(); this.result = copied ? 'copied' : 'manual'; if (copied) { setTimeout(() => this.result = '', 3000); } } }")
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.sales') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.clients.show', $company) }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0" data-back-to-company>{{ $company->displayName() }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ __('partner_api.title') }}</span>
    </nav>
    <h1 class="text-[22px] font-bold break-words">{{ __('partner_api.title') }}</h1>
    <p class="mt-1 max-w-[760px] text-sm text-ink-soft">{{ __('partner_api.intro', ['company' => $company->displayName(), 'type' => $company->priceType?->name ?? '—']) }}</p>

    @if (! $company->isActiveClient())
        <div class="mt-3 max-w-[760px] rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-suspended>{{ __('partner_api.suspended') }}</div>
    @endif

    <p class="sr-only" role="status" data-saved>{{ $saved }}</p>
    @if ($saved)
        <div class="mt-3 max-w-[760px] rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg" aria-hidden="true">{{ $saved }}</div>
    @endif

    {{-- The file --}}
    <section class="mt-4 max-w-[760px] overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="feed-file-title" data-feed-file>
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
            <div class="min-w-0 flex-1">
                <h2 id="feed-file-title" class="text-[15px] font-bold">{{ __('partner_api.file.title') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('partner_api.file.hint') }}</p>
            </div>
            @if ($feed)
                <button type="button" data-action="rebuild"
                        x-on:click="$store.confirm.ask({ title: @js(__('partner_api.file.rebuild_title')), body: @js(__('partner_api.file.rebuild_body')), confirm: @js(__('partner_api.file.rebuild')), busy: @js(__('partner_api.file.rebuilding')), tone: 'primary', action: () => $wire.rebuild() })"
                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                    <x-crm.icon name="sync" :size="15" /> {{ __('partner_api.file.rebuild') }}
                </button>
            @endif
        </div>
        <dl class="grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 px-4 py-4 text-sm sm:px-4.5">
            <dt class="text-ink-soft">{{ __('partner_api.file.generated_at') }}</dt>
            <dd data-generated-at>{{ $feed?->generated_at?->translatedFormat('j M Y, H:i') ?? __('partner_api.file.never') }}</dd>
            <dt class="text-ink-soft">{{ __('partner_api.file.products') }}</dt>
            <dd data-product-count>{{ $feed?->product_count ?? 0 }}</dd>
            @if ($feed && $feed->skippedCount() > 0)
                <dt class="text-ink-soft">{{ __('partner_api.file.skipped') }}</dt>
                <dd class="font-semibold text-warn-fg" data-skipped-count>{{ trans_choice('partner_api.file.skipped_count', $feed->skippedCount(), ['count' => $feed->skippedCount()]) }}</dd>
            @endif
            <dt class="text-ink-soft">{{ __('partner_api.file.last_used') }}</dt>
            <dd data-last-used>{{ $feed?->token_last_used_at?->translatedFormat('j M Y, H:i') ?? __('partner_api.file.never') }}</dd>
        </dl>
    </section>

    {{-- Token --}}
    <section class="mt-4 max-w-[760px] overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="token-card-title" data-token-card data-token-state="{{ $tokenState }}">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
            <div class="min-w-0 flex-1">
                <h2 id="token-card-title" class="text-[15px] font-bold">{{ __('partner_api.token.title') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('partner_api.token.hint') }}</p>
            </div>
            <x-crm.badge :tone="$tokenTone">{{ __('partner_api.token.state.'.$tokenState) }}</x-crm.badge>
        </div>
        <div class="flex flex-col gap-3 px-4 py-4 text-sm sm:px-4.5">
            @if ($newToken)
                <div class="rounded-[11px] border border-amber-200 bg-warn-bg p-3" data-new-token x-data="{{ $copyBox }}">
                    <p class="font-semibold text-warn-fg">{{ __('partner_api.token.shown_once') }}</p>
                    <label for="new-token" class="sr-only">{{ __('partner_api.token.title') }}</label>
                    <div class="mt-2 flex gap-2">
                        <input id="new-token" x-ref="value" type="text" readonly value="{{ $newToken }}" x-on:focus="$el.select()"
                               class="min-h-11 min-w-0 flex-1 rounded-lg border border-line bg-white px-2.5 font-mono text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[12px]">
                        <button type="button" x-on:click="copy()" data-action="copy-token"
                                class="inline-flex min-h-11 flex-none cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">
                            <x-crm.icon name="copy" :size="15" />
                            <span x-text="result === 'copied' ? @js(__('crm.offer_ui.link.copied')) : @js(__('crm.offer_ui.link.copy'))">{{ __('crm.offer_ui.link.copy') }}</span>
                        </button>
                    </div>
                    <p x-show="result === 'manual'" x-cloak class="mt-1 text-[12.5px] font-semibold text-ink">{{ __('crm.offer_ui.link.copy_manual_short') }}</p>
                    <p class="sr-only" role="status" x-text="result === 'copied' ? @js(__('crm.offer_ui.link.copied')) : (result === 'manual' ? @js(__('crm.offer_ui.link.copy_manual_short')) : '')"></p>
                    <button type="button" wire:click="forgetNewToken" data-action="token-done"
                            class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('partner_api.token.done') }}</button>
                </div>
            @endif

            @if ($tokenState === 'active')
                <p class="text-ink-soft" data-token-meta>
                    {{ __('partner_api.token.meta', ['hint' => $feed->token_hint, 'date' => $feed->token_created_at?->translatedFormat('j M Y, H:i') ?? '—', 'name' => $feed->tokenCreator?->name ?? '—']) }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" data-action="regenerate-token"
                            x-on:click="$store.confirm.ask({ title: @js(__('partner_api.token.regenerate_title')), body: @js(__('partner_api.token.regenerate_body')), confirm: @js(__('partner_api.token.regenerate')), tone: 'danger', action: () => $wire.issueToken() })"
                            class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('partner_api.token.regenerate') }}</button>
                    <button type="button" data-action="revoke-token"
                            x-on:click="$store.confirm.ask({ title: @js(__('partner_api.token.revoke_title')), body: @js(__('partner_api.token.revoke_body')), confirm: @js(__('partner_api.token.revoke')), tone: 'danger', action: () => $wire.revokeToken() })"
                            class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold text-bad-fg hover:bg-bad-bg sm:min-h-9 sm:text-[13px]">{{ __('partner_api.token.revoke') }}</button>
                </div>
            @else
                @if ($tokenState === 'revoked')
                    <p class="text-ink-soft" data-token-revoked>{{ __('partner_api.token.revoked_at', ['date' => $feed->token_revoked_at->translatedFormat('j M Y, H:i')]) }}</p>
                @endif
                <div>
                    <button type="button" data-action="create-token"
                            x-on:click="$store.confirm.ask({ title: @js(__('partner_api.token.create_title')), body: @js(__('partner_api.token.create_body')), confirm: @js(__('partner_api.token.create')), tone: 'primary', action: () => $wire.issueToken() })"
                            class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('partner_api.token.create') }}</button>
                </div>
            @endif

            <div class="border-t border-line pt-3" x-data="{{ $copyBox }}" data-endpoint>
                <label for="partner-endpoint" class="mb-1 block text-[12.5px] font-semibold text-ink-soft">{{ __('partner_api.endpoint.label') }}</label>
                <div class="flex gap-2">
                    <input id="partner-endpoint" x-ref="value" type="text" readonly value="{{ $endpoint }}" x-on:focus="$el.select()"
                           class="min-h-11 min-w-0 flex-1 rounded-lg border border-line bg-canvas px-2.5 font-mono text-base text-ink-soft outline-none focus:border-primary sm:min-h-9 sm:text-[12px]">
                    <button type="button" x-on:click="copy()" data-action="copy-endpoint"
                            class="inline-flex min-h-11 flex-none cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">
                        <x-crm.icon name="copy" :size="15" />
                        <span x-text="result === 'copied' ? @js(__('crm.offer_ui.link.copied')) : @js(__('crm.offer_ui.link.copy'))">{{ __('crm.offer_ui.link.copy') }}</span>
                    </button>
                </div>
                <p x-show="result === 'manual'" x-cloak class="mt-1 text-[12.5px] font-semibold text-ink">{{ __('crm.offer_ui.link.copy_manual_short') }}</p>
                <p class="sr-only" role="status" x-text="result === 'copied' ? @js(__('crm.offer_ui.link.copied')) : (result === 'manual' ? @js(__('crm.offer_ui.link.copy_manual_short')) : '')"></p>
                <p class="mt-1.5 text-[12.5px] text-ink-soft">{{ __('partner_api.endpoint.hint') }}</p>
            </div>
        </div>
    </section>

    {{-- Products --}}
    <section class="mt-4 max-w-[760px] overflow-hidden rounded-[14px] border border-line bg-white @container" aria-labelledby="feed-products-title" data-feed-products>
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
            <h2 id="feed-products-title" class="text-[15px] font-bold">{{ __('partner_api.products.title') }} <span class="font-normal text-ink-soft">{{ count($productIds) }}</span></h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('partner_api.products.hint') }}</p>
        </div>

        <div class="px-4 py-4 sm:px-4.5"
             x-data="{
                 active: -1,
                 options() { return [...$el.querySelectorAll('[role=option]')]; },
                 move(step) { const count = this.options().length; if (! count) { return; } this.active = (this.active + step + count) % count; this.options()[this.active]?.scrollIntoView({ block: 'nearest' }); },
                 async pick(productId) { await $wire.addProduct(productId); this.active = -1; $refs.productSearch.focus(); $refs.productSearch.select(); },
             }">
            <label for="partner-product-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('partner_api.products.add') }}</label>
            <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary" x-on:click="$refs.productSearch.focus()">
                <x-crm.icon name="search" :size="14" />
                <input id="partner-product-search" x-ref="productSearch" type="search" autocomplete="off" wire:model.live.debounce.300ms="productSearch"
                       role="combobox" aria-autocomplete="list" aria-controls="partner-product-results" aria-describedby="partner-product-search-hint"
                       aria-expanded="{{ $productSearchLong ? 'true' : 'false' }}"
                       x-bind:aria-activedescendant="active >= 0 ? 'partner-product-option-' + active : null"
                       x-on:input="active = -1; document.getElementById('partner-product-results')?.setAttribute('data-stale', '')"
                       x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                       x-on:keydown.enter.prevent="if (active >= 0) { options()[active]?.click(); }"
                       x-on:keydown.escape.prevent="$wire.set('productSearch', ''); active = -1"
                       placeholder="{{ __('partner_api.products.search_placeholder') }}"
                       class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
            </div>
            @if (! $productSearchLong)
                <p id="partner-product-search-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('crm.offer_editor.min_chars') }}</p>
            @else
                <p id="partner-product-search-hint" class="sr-only">{{ __('crm.offer_editor.results_label') }}</p>
                <ul id="partner-product-results" role="listbox" aria-label="{{ __('crm.offer_editor.results_label') }}"
                    class="mt-2 max-h-80 divide-y divide-line overflow-y-auto rounded-[9px] border border-line transition-opacity data-stale:pointer-events-none data-stale:opacity-40"
                    data-term="{{ $productSearch }}" wire:loading.attr="data-stale" wire:target="productSearch"
                    x-on:click.capture="if ($el.hasAttribute('data-stale') || $el.dataset.term !== $refs.productSearch.value) { $event.preventDefault(); $event.stopImmediatePropagation(); }">
                    @forelse ($this->productResults as $result)
                        @php($onList = in_array($result->id, $productIds, true))
                        <li id="partner-product-option-{{ $loop->index }}" role="option" wire:key="partner-result-{{ $result->id }}"
                            x-bind:aria-selected="(active === {{ $loop->index }}).toString()" aria-selected="false"
                            x-on:click="pick({{ $result->id }})" x-on:mouseenter="active = {{ $loop->index }}"
                            x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                            class="flex min-h-11 cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-left hover:bg-muted-bg" data-product-result="{{ $result->id }}">
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold break-words">{{ $result->name }}</span>
                                <span class="block font-mono text-xs text-ink-soft">{{ $result->sku }}@if ($result->barcode) · {{ $result->barcode }}@endif</span>
                            </span>
                            @if ($onList)
                                <x-crm.badge tone="info">{{ __('partner_api.products.on_list') }}</x-crm.badge>
                            @endif
                        </li>
                    @empty
                        <li class="px-3 py-3 text-sm text-ink-soft" role="presentation">{{ __('crm.offers.form.no_products') }}</li>
                    @endforelse
                </ul>
            @endif
        </div>

        @if ($productIds === [])
            <p class="border-t border-line px-4 py-4 text-sm text-ink-soft sm:px-4.5" data-no-products>{{ __('partner_api.products.empty') }}</p>
        @else
            <ul class="divide-y divide-line border-t border-line" data-picked-list>
                @foreach ($this->pickedProducts as $product)
                    @php($reason = \App\Models\Product::unavailableReason($product))
                    @php($price = $this->pickedPrices[$product->id] ?? null)
                    @php($noPrice = $reason === null && ($price === null || $price->unitPrice <= 0))
                    <li wire:key="picked-{{ $product->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" data-picked="{{ $product->id }}">
                        <div class="min-w-0 flex-1">
                            <div class="font-semibold break-words">{{ $product->name }}</div>
                            <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-ink-soft">
                                <span class="font-mono">{{ $product->sku }}</span>
                                @if ($product->brand)<span>· {{ $product->brand->name }}</span>@endif
                                @if ($reason)
                                    <x-crm.badge tone="warn" data-unavailable="{{ $reason }}">{{ __('partner_api.products.unavailable.'.$reason) }}</x-crm.badge>
                                @elseif ($noPrice)
                                    <x-crm.badge tone="warn" data-no-price>{{ __('partner_api.products.no_price') }}</x-crm.badge>
                                @endif
                                @if ($canManageImages && ! $product->trashed())
                                    <a href="{{ route('crm.products.images', $product) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0" data-product-images>{{ trans_choice('partner_api.products.images', $product->images_count, ['count' => $product->images_count]) }}</a>
                                @endif
                            </div>
                        </div>
                        @if ($price && ! $noPrice)
                            <span class="flex flex-wrap items-center gap-1.5 tabular-nums">
                                <x-crm.money :amount="$price->unitPrice" class="font-semibold" />
                                <x-crm.badge tone="muted">{{ __('crm.documents.price_source.'.$price->source->value) }}</x-crm.badge>
                            </span>
                        @endif
                        <button type="button" wire:click="removeProduct({{ $product->id }})" data-action="remove-product"
                                aria-label="{{ __('partner_api.products.remove', ['name' => $product->name]) }}"
                                class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg hover:text-bad-fg sm:size-8">
                            <x-crm.icon name="close" :size="16" />
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="sticky bottom-0 flex flex-wrap items-center gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-4.5">
            @if ($dirty)
                <span class="text-[12.5px] font-semibold text-warn-fg" data-unsaved>{{ __('partner_api.products.unsaved') }}</span>
            @endif
            <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" data-action="save"
                    class="ml-auto inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]">
                <span wire:loading.remove wire:target="save">{{ __('partner_api.products.save') }}</span>
                <span wire:loading wire:target="save">{{ __('crm.settings.saving') }}</span>
            </button>
        </div>
    </section>
</div>
