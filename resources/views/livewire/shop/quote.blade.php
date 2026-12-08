{{-- Quote List, step 1 of 3 (App\Livewire\Shop\Quote; mockup renderQuote / saasQuoteLine). Not a cart: every amount is
     the Client price incl. VAT and labelled an estimate; the manager confirms prices in the offer. --}}
@use('App\Services\Shop\SaasShowcase')
@use('App\Services\Shop\QuoteList')
@inject('cardsService', 'App\Services\Shop\ProductCards')
@php
    $cards = $summary->isEmpty() ? [] : $cardsService->present(new \Illuminate\Database\Eloquent\Collection(array_map(fn ($line) => $line->product, $summary->lines)));
    $pieces = array_sum(array_map(fn ($line) => $line->qty, $productLines));
@endphp
<div class="wrap pb-12" x-data @shop-quote-focus-title.window="$nextTick(() => document.getElementById('shop-quote-title')?.focus())" data-shop-quote-page>
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ __('shop.quote_page.title') }}</span>
    </nav>

    <div class="page-head">
        <h1 id="shop-quote-title" tabindex="-1">{{ __('shop.quote_page.title') }}</h1>
        @include('livewire.shop.partials.quote-stepper', ['step' => 1])
    </div>

    <p class="sr-only" role="status" data-shop-quote-status>{{ $status }}</p>

    @if ($dropped !== [])
        <div class="notice notice-warn" data-shop-quote-dropped>
            <x-shop.icon name="info" />
            <p>{{ __('shop.quote_page.dropped', ['names' => implode(', ', $dropped)]) }}</p>
        </div>
    @endif

    @if ($summary->isEmpty())
        <div class="empty mb-12" data-shop-quote-empty>
            <x-shop.icon name="list" />
            <h2 class="mt-2 text-xl">{{ __('shop.quote_page.empty_title') }}</h2>
            <p class="muted">{{ __('shop.quote_page.empty_text') }}</p>
            <div class="flex flex-wrap justify-center gap-2.5">
                <a class="btn btn-primary" href="{{ route('shop.home') }}">{{ __('shop.quote_page.to_catalog') }}</a>
                <a class="btn btn-secondary" href="{{ route('shop.find') }}">{{ __('shop.quote_page.find_consumables') }}</a>
            </div>
        </div>
    @else
        <div class="notice">
            <x-shop.icon name="info" />
            <p><strong>{{ __('shop.quote_page.not_cart') }}</strong> {{ __('shop.quote_page.not_cart_text') }}</p>
        </div>

        <div class="q-layout">
            <div>
                <h2 class="sr-only">{{ __('shop.quote_page.lines') }}</h2>
                <ul class="q-lines">
                    @foreach ($summary->lines as $line)
                        @php
                            $product = $line->product;
                            $card = $cards[$product->id];
                            $url = route('shop.product', $product);
                            $errorHere = $lineError !== null && $lineError['key'] === $line->key;
                            $unit = \App\Models\Product::unitLabel($product->unit);
                        @endphp
                        <li @class(['q-line', 'is-saas' => $line->isSaas()]) wire:key="ql-{{ $line->key }}" data-quote-line="{{ $line->key }}">
                            <a class="q-img" href="{{ $url }}" tabindex="-1" aria-hidden="true">
                                @if ($card['image'])
                                    <img src="{{ $card['image'] }}" alt="" loading="lazy" decoding="async">
                                @else
                                    <span class="ph"><x-shop.icon :name="$card['icon']" /></span>
                                @endif
                            </a>
                            <div class="info">
                                <a href="{{ $url }}">{{ $product->name }}</a>
                                @if ($line->isSaas())
                                    <div class="q-cfg" data-quote-config>{{ $line->configuration }}</div>
                                    <div class="caption">{{ __('shop.quote_page.saas_qty', ['period' => trans_choice('saas.period', $line->months, ['count' => $line->months]), 'monthly' => SaasShowcase::money($line->unitPrice)]) }}</div>
                                @else
                                    <div class="caption">{{ __('shop.sku', ['sku' => $product->sku]) }}</div>
                                @endif
                                <div class="my-1.5"><x-shop.stock-pill :state="$card['stock']" /></div>
                                @if ($line->needsPrice())
                                    <span class="pill pill-warn" data-quote-price-needed>{{ __('shop.quote_page.price_needed') }}</span>
                                    <div class="caption">{{ __('shop.quote_page.price_needed_note') }}</div>
                                @elseif (! $line->isSaas())
                                    <div class="caption">{{ __('shop.quote_page.unit_price', ['unit' => $unit !== '' ? $unit : __('shop.quote_page.piece'), 'price' => SaasShowcase::money($line->unitPrice)]) }}</div>
                                @endif
                            </div>
                            <div class="row">
                                @if ($line->isSaas())
                                    <a class="btn btn-ghost btn-sm" href="{{ $url }}#shop-sec-calc">{{ __('shop.quote_page.change_config') }}<span class="sr-only">: {{ $product->name }}</span></a>
                                @else
                                    <div class="q-qty-wrap">
                                        <div class="qty" role="group" aria-label="{{ __('shop.quote_page.qty_of', ['name' => $product->name]) }}">
                                            <button type="button" wire:click="decrement('{{ $line->key }}')" aria-disabled="{{ $line->qty <= QuoteList::MIN_QTY ? 'true' : 'false' }}"
                                                    aria-label="{{ __('shop.quote_page.qty_less') }}">−</button>
                                            <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="4" autocomplete="off"
                                                   id="qty-{{ $line->key }}" wire:model="quantities.{{ $line->key }}" wire:change="saveQty('{{ $line->key }}')"
                                                   @keydown.enter.prevent="$event.target.blur()"
                                                   aria-label="{{ __('shop.quote_page.qty_label', ['unit' => $unit !== '' ? $unit : __('shop.quote_page.piece')]) }}"
                                                   @if ($errorHere) aria-invalid="true" aria-describedby="qty-err-{{ $line->key }}" @endif>
                                            <button type="button" wire:click="increment('{{ $line->key }}')" aria-disabled="{{ $line->qty >= QuoteList::MAX_QTY ? 'true' : 'false' }}"
                                                    aria-label="{{ __('shop.quote_page.qty_more') }}">+</button>
                                        </div>
                                        @if ($errorHere)
                                            <p class="field-error" id="qty-err-{{ $line->key }}" data-quote-qty-error>{{ $lineError['message'] }}</p>
                                        @endif
                                    </div>
                                @endif
                                <div class="line-total">
                                    <span class="caption">{{ __('shop.quote_page.line_total') }}</span>
                                    <strong>{{ $line->needsPrice() ? '—' : SaasShowcase::money($line->lineTotal) }}</strong>
                                </div>
                                <button type="button" class="btn btn-ghost btn-sm" wire:click="remove('{{ $line->key }}', @js($product->name))" data-quote-remove>
                                    <x-shop.icon name="trash" class="ic ic-sm" />{{ __('shop.quote_page.remove') }}<span class="sr-only">: {{ $product->name }}</span>
                                </button>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <div class="mt-4 flex flex-wrap gap-2.5" x-data="shopConfirm">
                    <a class="btn btn-ghost btn-sm" href="{{ route('shop.home') }}">{{ __('shop.quote_page.add_more') }}</a>
                    <button type="button" class="btn btn-ghost btn-sm" @click="open($event)" data-quote-clear>{{ __('shop.quote_page.clear') }}</button>

                    <div class="layer cmp-dialog" x-show="shown" x-cloak role="alertdialog" aria-modal="true" aria-labelledby="shop-quote-clear-title"
                         aria-describedby="shop-quote-clear-text" @keydown.escape.stop="close()" @keydown.tab="trap($event)">
                        <button type="button" class="layer-backdrop" tabindex="-1" aria-label="{{ __('shop.close') }}" @click="close()"></button>
                        <div class="cmp-dialog-box">
                            <h2 id="shop-quote-clear-title">{{ __('shop.quote_page.clear_title') }}</h2>
                            <p id="shop-quote-clear-text">{{ trans_choice('shop.quote_page.clear_text', $summary->count(), ['count' => $summary->count()]) }}</p>
                            <div class="cmp-dialog-acts">
                                <button type="button" class="btn btn-primary" @click="close(false); $wire.clear()" data-quote-clear-confirm>{{ __('shop.quote_page.clear_confirm') }}</button>
                                <button type="button" class="btn btn-secondary" x-ref="cancel" @click="close()">{{ __('shop.quote_page.clear_cancel') }}</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <aside class="summary" aria-labelledby="shop-quote-sum-title">
                <h2 id="shop-quote-sum-title">{{ __('shop.quote_page.summary') }}</h2>
                @if ($productLines !== [])
                    <div class="sum-row"><span>{{ __('shop.quote_page.products') }}</span><span>{{ trans_choice('shop.quote_page.products_count', count($productLines), ['count' => count($productLines), 'pieces' => SaasShowcase::number($pieces)]) }}</span></div>
                @endif
                @if ($saasLines !== [])
                    <div class="sum-row"><span>{{ __('shop.quote_page.cloud') }}</span><span>{{ trans_choice('shop.quote_page.cloud_count', count($saasLines), ['count' => count($saasLines)]) }}</span></div>
                @endif
                @if ($summary->priceNeededCount() > 0)
                    <div class="sum-row"><span>{{ __('shop.quote_page.price_needed') }}</span><span data-quote-price-needed-count>{{ trans_choice('shop.quote_page.lines_count', $summary->priceNeededCount(), ['count' => $summary->priceNeededCount()]) }}</span></div>
                @endif
                <div class="sum-row"><span>{{ __('shop.quote_page.vat') }}</span><span>{{ SaasShowcase::money($summary->vatTotal) }}</span></div>
                <div class="sum-row"><span>{{ __('shop.quote_page.delivery') }}</span><span>{{ __('shop.quote_page.in_offer') }}</span></div>
                <div class="sum-total">
                    <span>{{ __('shop.quote_page.total') }} <span class="est-tag">{{ __('shop.quote_page.estimate_tag') }}</span></span>
                    <strong data-quote-total>{{ SaasShowcase::money($summary->total) }}</strong>
                </div>
                <p class="caption m-0">{{ __('shop.quote_page.total_note') }}</p>
                @if ($summary->priceNeededCount() > 0)
                    <p class="caption m-0">{{ __('shop.quote_page.total_note_price_needed') }}</p>
                @endif
                <a class="btn btn-primary btn-lg btn-block btn-wrap" href="{{ route('shop.quote.request') }}" data-quote-continue>{{ __('shop.quote_page.continue') }}</a>
            </aside>
        </div>
    @endif
</div>
