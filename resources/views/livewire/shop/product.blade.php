{{-- Product page (mockup screens 3, 4a–4c, 12f, 13d). App\Livewire\Shop\Product. --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@php
    $isDevice = $product->kind === \App\Enums\ProductKind::Equipment;
    $isSaas = $saas !== null;
    $sections = [['shop-sec-desc', __('shop.product.description')], ['shop-sec-specs', __('shop.product.specs')]];
    if ($isSaas) { array_unshift($sections, ['shop-sec-calc', __('shop.saas.jump')]); }
    if ($otherSizes->isNotEmpty()) { $sections[] = ['shop-sec-sizes', __('shop.product.other_sizes')]; }
    $hasPrinterBlock = $product->labelPrinterSpec !== null;
    $hasFitsPrinters = $product->labelSpec !== null || $product->ribbonSpec !== null;
    if ($hasPrinterBlock) { $sections[] = ['shop-sec-compat', __('shop.product.compat_printer')]; }
    elseif ($hasFitsPrinters) { $sections[] = ['shop-sec-compat', __('shop.product.fits_printers')]; }
    elseif ($compat['accessories']->isNotEmpty()) { $sections[] = ['shop-sec-compat', __('shop.product.accessories')]; }
    if ($compat['fits'] !== []) { $sections[] = ['shop-sec-fits', __('shop.product.fits_devices')]; }
@endphp
<div class="wrap pb-12" x-data="shopBuyQty">
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        @if ($parent)
            <span aria-hidden="true">/</span><a href="{{ route('shop.category', $parent) }}">{{ $parent->displayName() }}</a>
        @endif
        @if ($category)
            <span aria-hidden="true">/</span><a href="{{ route('shop.category', $category) }}">{{ $category->displayName() }}</a>
        @endif
        <span aria-hidden="true">/</span><span aria-current="page">{{ $product->name }}</span>
    </nav>

    <div class="pdp">
        {{-- Gallery: the main image first, then uploaded photos, then the drawn front / side / "3D" views (S11b, SVG).
             A drawn image shows the "Drawing · sizes in mm" caption (images carry no units), tied with aria-describedby.
             No images yet → the category icon. --}}
        @php($drawnIndexes = $images->values()->filter(fn ($image) => $image->isAuto())->keys()->values()->all())
        <div class="gallery" x-data="{ current: 0, drawn: @js($drawnIndexes) }" data-shop-gallery>
            <x-shop.badge :badge="$product->badge" />
            @if ($images->isEmpty())
                <div class="ph" role="img" aria-label="{{ __('shop.product.no_photo', ['name' => $product->name]) }}"><x-shop.icon :name="$card['icon']" /></div>
            @else
                @foreach ($images as $image)
                    <img class="gallery-main" src="{{ $image->url() }}" alt="{{ $imageAlts[$image->id] }}" width="1200" height="1200"
                         @if (! $loop->first) style="display: none" loading="lazy" @endif x-show="current === {{ $loop->index }}"
                         @if ($image->isAuto()) aria-describedby="shop-drawing-caption" data-drawn="{{ $image->view?->value }}" @endif
                         wire:key="img-{{ $image->id }}">
                @endforeach
                @if ($drawnIndexes !== [])
                    <p class="drawn-cap" id="shop-drawing-caption" x-show="drawn.includes(current)" @unless (in_array(0, $drawnIndexes, true)) style="display: none" @endunless data-drawing-caption>
                        <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M2 14l3-1 8-8-2-2-8 8-1 3z" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>
                        {{ __('shop.drawing.caption') }}{{ $drawingApprox ? __('shop.drawing.caption_approx') : '' }}
                    </p>
                @endif
                @if ($images->count() > 1)
                    <div class="thumbs" role="group" aria-label="{{ __('shop.product.photos') }}">
                        @foreach ($images as $image)
                            <button type="button" @click="current = {{ $loop->index }}" :aria-pressed="current === {{ $loop->index }}"
                                    aria-pressed="{{ $loop->first ? 'true' : 'false' }}" wire:key="thumb-{{ $image->id }}">
                                <img src="{{ $image->url() }}" alt="" loading="lazy">
                                <span class="sr-only">{{ __('shop.product.photo_n', ['n' => $loop->iteration, 'total' => $images->count()]) }}@if ($image->isAuto()) {{ __('shop.drawing.thumb') }}@endif</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            @endif
        </div>

        <div class="pdp-info">
            <div class="pdp-meta">
                @if ($product->brand)
                    <a class="link-ui" href="{{ route('shop.brand', $product->brand) }}" data-product-brand>{{ $product->brand->name }}<span class="sr-only">: {{ __('shop.brand.all_products') }}</span></a>
                @endif
                <span>{{ __('shop.sku', ['sku' => $product->sku]) }}</span>
                @if ($category)
                    <a class="link-ui font-medium" href="{{ route('shop.category', $category) }}">{{ $category->displayName() }}</a>
                @endif
            </div>
            <h1 id="shop-product-title">{{ $product->name }}</h1>

            <div class="buy-box" data-shop-buy-box>
                <div class="flex flex-wrap items-center gap-2">
                    <x-shop.stock-pill :state="$card['stock']" />
                    <span class="caption">{{ __("shop.product.stock_note.{$card['stock']}") }}</span>
                </div>
                <x-shop.price :price="$card['price']" :unit="$product->unit" :from="$isSaas" />
                @if ($isSaas)
                    {{-- A calculable SaaS product (S4): "Add to quote" adds the calculator's current configuration and period
                         (one Quote List line, SaasQuote); the calculator is one tap away to change it first. --}}
                    <x-shop.quote-button :product="$product" :saas="true" class="btn-block" data-shop-main-add />
                    <a class="btn btn-secondary btn-block" href="#shop-sec-calc" data-shop-saas-jump><x-shop.icon name="calc" />{{ __('shop.saas.jump') }}</a>
                @else
                    {{-- S4: quantity (the product's 1C unit, 1–9,999) + "Add to quote"; price-on-request products too. --}}
                    @php($unitLabel = \App\Models\Product::unitLabel($product->unit))
                    <div class="q-buy">
                        <div class="qty" role="group" aria-label="{{ __('shop.quote_page.qty_of', ['name' => $product->name]) }}">
                            <button type="button" @click="setQty(Number(qty) - 1)" :aria-disabled="qty <= 1 ? 'true' : 'false'" aria-label="{{ __('shop.quote_page.qty_less') }}">−</button>
                            <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="4" autocomplete="off" value="1" data-shop-buy-qty
                                   x-model="qty" @change="setQty(qty)" @keydown.enter.prevent="setQty(qty); $store.quote.add({{ $product->id }}, qty)"
                                   aria-label="{{ __('shop.quote_page.qty_label', ['unit' => $unitLabel !== '' ? $unitLabel : __('shop.quote_page.piece')]) }}">
                            <button type="button" @click="setQty(Number(qty) + 1)" :aria-disabled="qty >= {{ \App\Services\Shop\QuoteList::MAX_QTY }} ? 'true' : 'false'" aria-label="{{ __('shop.quote_page.qty_more') }}">+</button>
                        </div>
                        <x-shop.quote-button :product="$product" qty="qty" class="q-buy-btn btn-lg" data-shop-main-add />
                    </div>
                @endif
                {{-- Secondary actions on one quiet row (redesign 2026-12): call as a text link, the Compare tick. --}}
                <div class="buy-sub">
                    @unless ($isSaas)
                        <a class="btn-link" href="tel:+{{ $storefront->phoneDigits() }}">
                            <x-shop.icon name="phone" class="ic ic-sm" />{{ __('shop.product.call', ['phone' => $storefront->phoneDisplay()]) }}
                        </a>
                    @endunless
                    <x-shop.compare-tick :product="$product" class="cmp-tick-pdp" />
                </div>
                <div class="dealer-note"><x-shop.icon name="info" class="ic ic-sm" /><span>{{ __('shop.product.dealer_note') }} <x-shop.dealer-link class="link" :label="__('forms.dealer.partner_link')" /></span></div>
            </div>

            <ul class="facts">
                @if ($isDevice && $warrantyMonths)
                    <li><x-shop.icon name="shield" /><span><strong>{{ __('shop.product.facts.warranty', ['period' => trans_choice('shop.product.months', $warrantyMonths)]) }}</strong> — {{ __('shop.product.facts.warranty_rest') }}</span></li>
                    <li><x-shop.icon name="link" /><span>{{ __('shop.product.facts.setup') }}</span></li>
                @endif
                @if ($card['stock'] !== 'service')
                    <li><x-shop.icon name="truck" /><span>{{ __('shop.product.facts.delivery') }}</span></li>
                @endif
                <li><x-shop.icon name="list" /><span>{{ __('shop.product.facts.no_payment') }}</span></li>
            </ul>
        </div>
    </div>

    <nav class="anchor-nav" aria-label="{{ __('shop.product.sections') }}">
        @foreach ($sections as [$anchor, $label])
            <a href="#{{ $anchor }}">{{ $label }}</a>
        @endforeach
    </nav>

    @if ($isSaas)
        @include('livewire.shop.partials.saas-calculator')
    @endif

    {{-- Description and specs side by side from 1280px (redesign 2026-12); stacked below. --}}
    <div class="pdp-pair">
    <section class="pdp-sec" id="shop-sec-desc" aria-labelledby="shop-h-desc">
        <h2 id="shop-h-desc">{{ __('shop.product.description') }}</h2>
        @if ($description !== '')
            <div class="pdp-desc article-body">{!! $descriptionHtml !!}</div>
        @else
            <p class="muted max-w-3xl">{{ __('shop.product.no_description', ['name' => $product->name]) }}</p>
        @endif
    </section>

    <section class="pdp-sec" id="shop-sec-specs" aria-labelledby="shop-h-specs">
        <h2 id="shop-h-specs">{{ __('shop.product.specs') }}</h2>
        <table class="spec" data-shop-specs>
            <caption class="sr-only">{{ __('shop.product.specs_of', ['name' => $product->name]) }}</caption>
            <tbody>
                @foreach ($specRows as $row)
                    <tr data-spec="{{ $row['key'] }}"><th scope="row">{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </section>
    </div>

    @if ($otherSizes->isNotEmpty())
        {{-- Other sizes (label rolls only): same material and core, nearest size first, up to 12 (ConsumablesFinder). --}}
        <section class="pdp-sec" id="shop-sec-sizes" aria-labelledby="shop-h-sizes" data-shop-other-sizes>
            <h2 id="shop-h-sizes">{{ __('shop.product.other_sizes') }}</h2>
            <p class="muted">{{ __('shop.product.other_sizes_text', ['core' => \App\Services\Shop\ProductSpecs::formatNumber((float) $product->labelSpec->core_mm)]) }}</p>
            <ul class="size-chips">
                @foreach ($otherSizes as $item)
                    @php($itemCard = $cards[$item->id])
                    <li wire:key="size-{{ $item->id }}">
                        <a class="size-chip" href="{{ route('shop.product', $item) }}" data-other-size="{{ $item->id }}">
                            <strong>{{ __('shop.product.other_size_chip', [
                                'width' => \App\Services\Shop\ProductSpecs::formatNumber((float) $item->labelSpec->width_mm),
                                'height' => \App\Services\Shop\ProductSpecs::formatNumber((float) $item->labelSpec->height_mm),
                                'columns' => $item->labelSpec->columns,
                            ]) }}</strong>
                            <span class="size-chip-name">{{ $item->name }}</span>
                            <span class="size-chip-price">
                                @if ($itemCard['price'] !== null)
                                    {{ __('shop.money', ['amount' => number_format((float) $itemCard['price'], 0, '.', " ")]) }}
                                @else
                                    {{ __('shop.price.on_request') }}
                                @endif
                            </span>
                            <x-shop.stock-pill :state="$itemCard['stock']" />
                        </a>
                    </li>
                @endforeach
            </ul>
            <p class="caption mt-2.5 mb-0">{{ __('shop.footer.prices_note') }}</p>
        </section>
    @endif

    @if ($product->labelSpec !== null)
        @php($labelSpec = $product->labelSpec)
        <x-shop.label-widget variant="small" id="lw-pdp" :cores="$labelCores" :values="[
            'roll' => (float) $labelSpec->roll_width_mm, 'height' => (float) $labelSpec->height_mm, 'columns' => $labelSpec->columns,
            'material' => $labelSpec->material->value, 'core' => (float) $labelSpec->core_mm,
        ]" />
    @endif

    @if ($hasPrinterBlock)
        @php($printer = $product->labelPrinterSpec)
        <section class="pdp-sec" id="shop-sec-compat" aria-labelledby="shop-h-compat" data-shop-compat="printer">
            <h2 id="shop-h-compat">{{ __('shop.product.compat_printer') }}</h2>
            @include('livewire.shop.partials.printer-media', ['printer' => $printer])
            <div class="finder-links">
                <a class="btn btn-secondary btn-sm" href="{{ route('shop.find', ['model' => $product->name]) }}" data-shop-finder-link>{{ __('shop.search_page.consumables_for', ['model' => $product->name]) }}</a>
                <a class="btn btn-ghost btn-sm" href="{{ route('shop.find.labels', ['printer' => $product->slug]) }}">{{ __('shop.finder.size_for_printer') }}</a>
            </div>

            <div class="group-h"><h3>{{ __('shop.product.labels') }}</h3>@if ($compat['labels_total'])<span class="pill pill-muted">{{ $compat['labels_total'] }}</span>@endif</div>
            @if ($compat['labels']->isNotEmpty())
                <div class="pgrid cols-4">
                    @foreach ($compat['labels'] as $item)
                        <x-shop.product-card :product="$item" :card="$cards[$item->id]" wire:key="lbl-{{ $item->id }}" />
                    @endforeach
                </div>
            @else
                <p class="muted">{{ __('shop.product.no_labels') }}</p>
            @endif

            @if ($printer->takesRibbon())
                <div class="group-h"><h3>{{ __('shop.product.ribbons') }}</h3>@if ($compat['ribbons_total'])<span class="pill pill-muted">{{ $compat['ribbons_total'] }}</span>@endif</div>
                @if ($compat['ribbons']->isNotEmpty())
                    <div class="pgrid cols-4">
                        @foreach ($compat['ribbons'] as $item)
                            <x-shop.product-card :product="$item" :card="$cards[$item->id]" wire:key="rbn-{{ $item->id }}" />
                        @endforeach
                    </div>
                @else
                    <p class="muted">{{ __('shop.product.no_ribbons') }}</p>
                @endif
            @endif

            <div class="group-h"><h3>{{ __('shop.product.printer_parts') }}</h3>@if ($compat['accessories']->isNotEmpty())<span class="pill pill-muted">{{ $compat['accessories']->count() }}</span>@endif</div>
            @if ($compat['accessories']->isNotEmpty())
                <div class="pgrid cols-4">
                    @foreach ($compat['accessories'] as $item)
                        <x-shop.product-card :product="$item" :card="$cards[$item->id]" wire:key="acc-{{ $item->id }}" />
                    @endforeach
                </div>
            @else
                <p class="muted">{{ __('shop.product.no_parts') }}</p>
            @endif
        </section>
    @elseif ($hasFitsPrinters)
        <section class="pdp-sec" id="shop-sec-compat" aria-labelledby="shop-h-compat" data-shop-compat="media">
            <h2 id="shop-h-compat">{{ __('shop.product.fits_printers') }}</h2>
            <div class="req-box">
                <h3>{{ __('shop.product.requirements') }}</h3>
                <ul>
                    @if ($label = $product->labelSpec)
                        <li>{{ __('shop.product.label_req_roll', ['width' => \App\Services\Shop\ProductSpecs::formatNumber((float) $label->roll_width_mm), 'columns' => $label->columns]) }}</li>
                        <li>{{ __('shop.product.label_req_core', ['core' => \App\Services\Shop\ProductSpecs::formatNumber((float) $label->core_mm)]) }}</li>
                        <li>{{ $label->material->needsRibbon() ? __('shop.product.label_req_ribbon') : __('shop.product.label_req_thermal') }}</li>
                    @elseif ($ribbon = $product->ribbonSpec)
                        <li>{{ __('shop.product.ribbon_req_tt') }}</li>
                        <li>{{ __('shop.product.ribbon_req_size', ['width' => \App\Services\Shop\ProductSpecs::formatNumber((float) $ribbon->width_mm), 'length' => \App\Services\Shop\ProductSpecs::formatNumber((float) $ribbon->length_m)]) }}</li>
                        <li>{{ __('shop.product.ribbon_req_core', ['core' => \App\Services\Shop\ProductSpecs::formatNumber((float) $ribbon->core_mm), 'winding' => strtoupper($ribbon->winding->value)]) }}</li>
                    @endif
                </ul>
            </div>
            @if ($compat['printers']->isNotEmpty())
                <ul class="fits">
                    @foreach ($compat['printers'] as $printer)
                        <li wire:key="fit-{{ $printer->id }}">
                            <span class="model"><x-shop.icon name="lprinter" />{{ $printer->name }}</span>
                            <span class="acts"><a class="btn btn-secondary btn-sm" href="{{ route('shop.product', $printer) }}">{{ __('shop.product.view_printer') }}<span class="sr-only">: {{ $printer->name }}</span></a></span>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="muted">{{ __('shop.product.no_printers') }}</p>
            @endif
            <p class="caption mt-2.5">{{ __('shop.product.fits_note') }}</p>
        </section>
    @elseif ($compat['accessories']->isNotEmpty())
        <section class="pdp-sec" id="shop-sec-compat" aria-labelledby="shop-h-compat" data-shop-compat="accessories">
            <h2 id="shop-h-compat">{{ __('shop.product.accessories') }}</h2>
            <div class="pgrid cols-4">
                @foreach ($compat['accessories'] as $item)
                    <x-shop.product-card :product="$item" :card="$cards[$item->id]" wire:key="acc-{{ $item->id }}" />
                @endforeach
            </div>
        </section>
    @endif

    @if ($compat['fits'] !== [])
        <section class="pdp-sec" id="shop-sec-fits" aria-labelledby="shop-h-fits" data-shop-compat="fits">
            <h2 id="shop-h-fits">{{ __('shop.product.fits_devices') }}</h2>
            <ul class="fits">
                @foreach ($compat['fits'] as $fit)
                    <li wire:key="dev-{{ $loop->index }}">
                        <span class="model"><x-shop.icon :name="$fit['product']?->category?->icon ?? 'box'" />{{ $fit['name'] }}</span>
                        @if ($fit['product'])
                            <span class="acts"><a class="btn btn-secondary btn-sm" href="{{ route('shop.product', $fit['product']) }}">{{ __('shop.product.view_device') }}<span class="sr-only">: {{ $fit['name'] }}</span></a></span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="pdp-sec" aria-labelledby="shop-h-service">
        <div class="note-box">
            <x-shop.icon :name="$isDevice ? 'shield' : 'tools'" />
            <div>
                <h2 id="shop-h-service" class="text-lg">{{ $isDevice ? __('shop.product.service_title') : __('shop.product.help_title') }}</h2>
                <p>{{ $isDevice ? __('shop.product.service_text') : __('shop.product.help_text') }}</p>
                <div class="flex flex-wrap gap-2">
                    <a class="btn btn-secondary btn-sm" href="tel:+{{ $storefront->phoneDigits() }}">{{ __('shop.product.call', ['phone' => $storefront->phoneDisplay()]) }}</a>
                    @if ($isDevice)
                        <a class="btn btn-ghost btn-sm" href="{{ route('shop.service') }}" data-shop-nav="service">{{ __('shop.nav.service') }}</a>
                    @endif
                </div>
            </div>
        </div>
        <p class="caption mt-4">{{ __('shop.footer.prices_note') }}</p>
    </section>

    {{-- Sticky price bar, phones only (below 901px; user, 2026-10-31): the estimate price and a Call button stay in view.
         It sits under the Compare bar; resources/js/shop.js (syncBottomBars) pads the page so neither covers content.
         S4: its button is "Add to quote" (the buy box's quantity; a SaaS product adds the calculator's configuration). --}}
    <div class="pdp-bar" role="region" aria-label="{{ __('shop.product.bar') }}" data-shop-pdp-bar>
        <div class="pdp-bar-txt">
            @if ($isSaas)
                {{-- SaaS calculator (S3): the chosen configuration's monthly price, live from shopSaasCalc (event shop-saas-quote). --}}
                @php($barPrice = \App\Services\Shop\SaasShowcase::money($saas['quote']['monthly_price']).__('shop.price.per_month'))
                <div class="contents" wire:ignore x-data="{ price: @js($barPrice), note: @js(__('shop.product.bar_estimate')) }"
                      @shop-saas-quote.window="if ($event.detail.id === 'sc') { price = $event.detail.bar; note = $event.detail.barNote }">
                    <strong data-shop-pdp-bar-price x-text="price">{{ $barPrice }}</strong>
                    <span data-shop-pdp-bar-note x-text="note">{{ __('shop.product.bar_estimate') }}</span>
                </div>
            @elseif ($card['price'] !== null)
                <strong data-shop-pdp-bar-price>{{ __('shop.money', ['amount' => number_format((float) $card['price'], 0, '.', "\u{00A0}")]).($product->unit === 'month' ? __('shop.price.per_month') : '') }}</strong>
                <span>{{ __('shop.product.bar_estimate') }}</span>
            @else
                <strong data-shop-pdp-bar-price>{{ __('shop.price.on_request') }}</strong>
                <span>{{ __('shop.price.on_request_note') }}</span>
            @endif
        </div>
        <x-shop.quote-button :product="$product" :saas="$isSaas" :label="__('shop.quote_add.card_label')" :show-state="false" qty="qty" data-shop-bar-add />
    </div>
</div>
