{{-- Compare (mockup screen 6; App\Livewire\Shop\Compare). The table scrolls sideways inside its own box on phones (the
     page never does), the first column stays put. "Show only differences" hides equal rows in the browser. On load the
     browser's list becomes this page's list (a shared link), removals here update it too. --}}
<div class="wrap pb-12" x-data="{ onlyDiff: false }" x-init="$store.compare.adopt(@js($browserList))" data-shop-compare-page>
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ __('shop.compare_page.title') }}</span>
    </nav>

    <div class="page-head">
        <h1 id="shop-compare-title">{{ __('shop.compare_page.title') }}</h1>

        @if ($dropped !== [])
            <p class="note-inline" role="status" data-shop-compare-dropped>{{ __('shop.compare_page.dropped', ['names' => implode(', ', $dropped)]) }}</p>
        @endif

        @if ($products->isNotEmpty())
            <p class="muted">{{ trans_choice('shop.compare_page.intro', $products->count()) }}</p>
            <div class="cmp-tools">
                <label class="check">
                    <input type="checkbox" x-model="onlyDiff" data-shop-only-diff>
                    <span>{{ __('shop.compare_page.only_diff') }}</span>
                </label>
                @if ($products->count() < \App\Livewire\Shop\Compare::MAX && $category)
                    <a class="btn btn-ghost btn-sm" href="{{ route('shop.category', $category) }}">+ {{ __('shop.compare_page.add_more') }}</a>
                @endif
                <button type="button" class="btn btn-ghost btn-sm" wire:click="clear">{{ __('shop.compare_page.clear') }}</button>
            </div>
        @endif
    </div>

    @if ($products->isEmpty())
        <div class="empty" data-shop-compare-empty>
            <x-shop.icon name="compare" />
            <h2 class="mt-2.5 text-xl">{{ __('shop.compare_page.empty_title') }}</h2>
            <p class="muted">{{ __('shop.compare_page.empty_text') }}</p>
            <div class="flex flex-wrap justify-center gap-2.5">
                <a class="btn btn-primary" x-show="$store.compare.items.length" x-cloak :href="$store.compare.url()"
                   x-text="@js(__('shop.compare_page.open_list', ['count' => '__N__'])).replace('__N__', $store.compare.items.length)"></a>
                <a class="btn btn-secondary" href="{{ route('shop.home') }}">{{ __('shop.compare_page.to_catalog') }}</a>
            </div>
        </div>
    @else
        <div class="cmp-wrap" tabindex="0" role="region" aria-label="{{ __('shop.compare_page.scroll_hint') }}" :class="onlyDiff && 'only-diff'">
            <table class="cmp" style="--cmp-cols: {{ $products->count() }}">
                <caption class="sr-only">{{ __('shop.compare_page.table') }}</caption>
                <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">{{ __('shop.compare_page.feature') }}</span></th>
                        @foreach ($products as $product)
                            <th scope="col" wire:key="head-{{ $product->id }}">
                                <div class="cmp-head">
                                    @if ($cards[$product->id]['image'])
                                        <img class="card-photo" src="{{ $cards[$product->id]['image'] }}" alt="" loading="lazy">
                                    @else
                                        <span class="ph"><x-shop.icon :name="$cards[$product->id]['icon']" /></span>
                                    @endif
                                    <a href="{{ route('shop.product', $product) }}">{{ $product->name }}</a>
                                    <span class="caption">{{ __('shop.sku', ['sku' => $product->sku]) }}</span>
                                </div>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr @class(['diff' => $row['differs'] && $products->count() > 1]) @unless ($row['differs']) data-same @endunless data-row="{{ $row['key'] }}" wire:key="row-{{ $row['key'] }}">
                            <th scope="row">
                                {{ $row['label'] }}
                                @if ($row['differs'] && $products->count() > 1)<span class="sr-only"> ({{ __('shop.compare_page.differs') }})</span>@endif
                            </th>
                            @foreach ($products as $product)
                                <td>
                                    @if ($row['key'] === 'price')
                                        <x-shop.price :price="$cards[$product->id]['price']" :unit="$product->unit" :from="$cards[$product->id]['saas'] ?? false" />
                                    @elseif ($row['key'] === 'stock')
                                        <x-shop.stock-pill :state="$cards[$product->id]['stock']" />
                                    @else
                                        {{ $row['values'][$product->id] }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    <tr>
                        <th scope="row"><span class="sr-only">{{ __('shop.compare_page.remove') }}</span></th>
                        @foreach ($products as $product)
                            <td wire:key="acts-{{ $product->id }}">
                                <div class="cmp-acts">
                                    <a class="btn btn-secondary btn-sm" href="{{ route('shop.product', $product) }}">{{ __('shop.card.details') }}<span class="sr-only">: {{ $product->name }}</span></a>
                                    <button type="button" class="btn btn-ghost btn-sm" wire:click="remove({{ $product->id }})" aria-label="{{ __('shop.compare_page.remove_label', ['name' => $product->name]) }}">{{ __('shop.compare_page.remove') }}</button>
                                </div>
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="caption mt-6">{{ __('shop.footer.prices_note') }}</p>
    @endif
</div>
