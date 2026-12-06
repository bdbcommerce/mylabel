{{--
    Product page (S7): description + SEO per language, specs, compatibility and advanced SEO on the left; catalog fields
    and the read-only "From 1C" card on the right (stacked below 1100px). One Save (Ctrl/⌘+S) in the sticky bar.
    Without products.manage everything is read-only.
--}}
@php
    $inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg disabled:text-ink-soft sm:min-h-9 sm:text-[13px]';
    $areaClass = 'w-full rounded-lg border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:text-[13px]';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $hintClass = 'mt-1 text-[12.5px] text-ink-soft';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $cardBody = 'flex flex-col gap-4 px-4 py-4 sm:px-4.5';
    $checkLabel = 'inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm sm:min-h-9 sm:text-[13px]';
    $locales = config('crm.locales');
    $default = config('crm.default_locale');
    $errorTabs = $this->errorTabs();
    $fieldId = fn (string $key) => 'product-'.str_replace('.', '-', $key);
    $invalid = fn (string $key) => $errors->has($key) ? 'aria-invalid=true aria-describedby='.$fieldId($key).'-error' : '';
    $disabled = ! $canManage;
@endphp
<div data-guard-scope x-data="{ tab: @js($default) }"
     x-on:product-save-failed.window="setTimeout(() => { const summary = document.querySelector('[data-error-summary]'); if (summary) { summary.setAttribute('tabindex', '-1'); summary.focus(); } }, 0)"
     @if ($canManage) x-on:keydown.ctrl.s.window.prevent="$wire.save()" x-on:keydown.meta.s.window.prevent="$wire.save()" @endif>
    @if ($canManage)
        <x-crm.unsaved-guard :dirty="$dirty" track-input :title="__('products.form.leave_title')" :body="__('products.form.leave_body')" :confirm="__('products.form.leave_discard')" :cancel="__('products.form.leave_keep')" />
    @endif

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.catalog') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.products') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.products') }}</a>
    </nav>

    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <h1 class="min-w-0 text-[22px] font-bold break-words">{{ $product->name }}</h1>
        <x-crm.badge :tone="$product->status->tone()">{{ $product->status->label() }}</x-crm.badge>
    </div>
    <div class="mt-1 flex flex-wrap items-center gap-x-1 gap-y-1 text-[13px]">
        <span class="mr-2 font-mono text-ink-soft">{{ $product->sku }}</span>
        @if ($canManage)
            <a href="{{ route('crm.products.images', $product) }}" class="inline-flex min-h-11 items-center gap-1 rounded-lg px-2 font-semibold text-primary hover:bg-primary-light sm:min-h-8" data-photos-link="{{ $product->id }}">
                <x-crm.icon name="image" :size="14" /> {{ __('products.list.photos') }} ({{ $product->images->where('source', \App\Enums\ImageSource::Upload)->count() }})
            </a>
        @endif
        @if ($isSaas && auth()->user()->can('admin-only'))
            <a href="{{ route('crm.products.saas-pricing', $product) }}" class="inline-flex min-h-11 items-center gap-1 rounded-lg px-2 font-semibold text-primary hover:bg-primary-light sm:min-h-8" data-saas-pricing-link="{{ $product->id }}">
                <x-crm.icon name="price-types" :size="14" /> {{ __('products.list.saas') }}
            </a>
        @endif
        @if ($inShop)
            <a href="{{ route('shop.product', $product) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-1 rounded-lg px-2 font-semibold text-primary hover:bg-primary-light sm:min-h-8" data-shop-link="{{ $product->id }}">
                <x-crm.icon name="external" :size="14" /> {{ __('products.form.open_in_shop') }}
            </a>
        @else
            <span class="px-2 text-ink-soft" data-not-in-shop>{{ __('products.form.not_in_shop') }}</span>
        @endif
    </div>

    @unless ($canManage)
        <p class="mt-2 text-[13px] text-ink-soft" data-view-only>{{ __('products.form.view_only') }}</p>
    @endunless

    <p class="sr-only" role="status" data-saved-live>{{ $saved }}</p>
    @if ($saved)
        <div class="mt-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
    @endif

    @include('livewire.crm.website.partials.error-summary', ['idPrefix' => 'product', 'errorTabs' => $errorTabs])

    <form wire:submit="save" novalidate class="mt-4 grid items-start gap-4 min-[1100px]:grid-cols-[minmax(0,1fr)_360px]">
        <div class="flex min-w-0 flex-col gap-4">
            {{-- Description + SEO per language --}}
            <section class="{{ $cardClass }}" aria-labelledby="product-texts-title" data-texts>
                <div class="{{ $cardHead }}">
                    <h2 id="product-texts-title" class="text-[15px] font-bold">{{ __('products.form.texts') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.form.texts_hint') }}</p>
                </div>
                @include('livewire.crm.website.partials.language-tabs', ['idPrefix' => 'product', 'states' => collect($locales)->mapWithKeys(fn ($locale) => [$locale => $this->languageState($locale)])->all(), 'errorTabs' => $errorTabs])
                @foreach ($locales as $locale)
                    @php($isDefault = $locale === $default)
                    @php($language = config("crm.locale_names.{$locale}"))
                    <div id="product-panel-{{ $locale }}" role="tabpanel" aria-labelledby="product-tab-{{ $locale }}" x-show="tab === '{{ $locale }}'" @unless ($isDefault) x-cloak @endunless
                         class="flex flex-col gap-4 border-t border-line px-4 py-4 sm:px-4.5" wire:key="product-panel-{{ $locale }}" data-panel="{{ $locale }}">
                        <div>
                            <span class="{{ $labelClass }}">{{ __('products.fields.description') }}</span>
                            <x-crm.rich-text :id="$fieldId('texts.'.$locale.'.description')" :model="'texts.'.$locale.'.description'" :locale="$locale"
                                             :label="__('products.fields.description').' ('.$language.')'" :content="$texts[$locale]['description'] ?? ''"
                                             :editable="$canManage" :images="false" :images-hint="__('products.form.images_hint')"
                                             :invalid="$errors->has('texts.'.$locale.'.description')" />
                            @unless ($isDefault)<p class="{{ $hintClass }}">{{ __('products.form.falls_back') }}</p>@endunless
                            @error('texts.'.$locale.'.description')<p id="{{ $fieldId('texts.'.$locale.'.description') }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        </div>

                        @foreach (['seo_title' => [255, 0], 'seo_description' => [500, 3], 'seo_keywords' => [500, 0]] as $field => [$max, $rows])
                            @php($key = "texts.{$locale}.{$field}")
                            @php($required = $isDefault && in_array($field, \App\Models\Product::PUBLISH_REQUIRED_TEXTS, true))
                            <div wire:key="product-{{ $locale }}-{{ $field }}">
                                <label for="{{ $fieldId($key) }}" class="{{ $labelClass }}">{{ __("products.fields.{$field}") }}@if ($required)<span class="text-bad-fg" aria-hidden="true">*</span>@endif</label>
                                @if ($rows > 0)
                                    <textarea id="{{ $fieldId($key) }}" rows="{{ $rows }}" maxlength="{{ $max }}" lang="{{ $locale }}" wire:model="{{ $key }}" @disabled($disabled)
                                              @unless ($isDefault) placeholder="{{ $texts[$default][$field] ?? '' }}" @endunless {{ $invalid($key) }} class="{{ $areaClass }}"></textarea>
                                @else
                                    <input id="{{ $fieldId($key) }}" type="text" maxlength="{{ $max }}" lang="{{ $locale }}" wire:model="{{ $key }}" @disabled($disabled)
                                           @unless ($isDefault) placeholder="{{ $texts[$default][$field] ?? '' }}" @endunless {{ $invalid($key) }} class="{{ $inputClass }}">
                                @endif
                                @if ($required)<p class="{{ $hintClass }}">{{ __('products.form.publish_hint') }}</p>@endif
                                @error($key)<p id="{{ $fieldId($key) }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </section>

            @include('livewire.crm.products.partials.specs')

            @include('livewire.crm.products.partials.compatibility')

            {{-- Advanced SEO --}}
            <section class="{{ $cardClass }}" aria-labelledby="product-seo-title">
                <div class="{{ $cardHead }}"><h2 id="product-seo-title" class="text-[15px] font-bold">{{ __('products.form.seo_advanced') }}</h2></div>
                <div class="{{ $cardBody }}">
                    <div>
                        <label for="product-canonicalUrl" class="{{ $labelClass }}">{{ __('products.fields.canonical_url') }}</label>
                        <input id="product-canonicalUrl" type="url" maxlength="255" wire:model="canonicalUrl" @disabled($disabled) autocapitalize="off" spellcheck="false" {{ $invalid('canonicalUrl') }} class="{{ $inputClass }} font-mono">
                        <p class="{{ $hintClass }}">{{ __('products.form.canonical_hint') }}</p>
                        @error('canonicalUrl')<p id="product-canonicalUrl-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="product-ogImage" class="{{ $labelClass }}">{{ __('products.fields.og_image') }}</label>
                        <input id="product-ogImage" type="text" maxlength="255" wire:model="ogImage" @disabled($disabled) autocapitalize="off" spellcheck="false" {{ $invalid('ogImage') }} class="{{ $inputClass }} font-mono">
                        <p class="{{ $hintClass }}">{{ __('products.form.og_hint') }}</p>
                        @error('ogImage')<p id="product-ogImage-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="product-robotsMeta" class="{{ $labelClass }}">{{ __('products.fields.robots_meta') }}</label>
                        <select id="product-robotsMeta" wire:model="robotsMeta" @disabled($disabled) {{ $invalid('robotsMeta') }} class="{{ $inputClass }} cursor-pointer">
                            @foreach (\App\Livewire\Crm\Products\Form::ROBOTS as $robots)
                                <option value="{{ $robots }}">{{ $robots === '' ? __('products.form.robots_default') : $robots }}</option>
                            @endforeach
                        </select>
                        @error('robotsMeta')<p id="product-robotsMeta-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="product-structuredData" class="{{ $labelClass }}">{{ __('products.fields.structured_data') }}</label>
                        <textarea id="product-structuredData" rows="6" wire:model="structuredData" @disabled($disabled) spellcheck="false" {{ $invalid('structuredData') }} class="{{ $areaClass }} font-mono"></textarea>
                        <p class="{{ $hintClass }}">{{ __('products.form.structured_hint') }}</p>
                        @error('structuredData')<p id="product-structuredData-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    </div>
                </div>
            </section>
        </div>

        <div class="flex min-w-0 flex-col gap-4">
            @include('livewire.crm.products.partials.catalog-fields')

            @include('livewire.crm.products.partials.drawings')

            {{-- From 1C: read-only --}}
            <section class="{{ $cardClass }}" aria-labelledby="product-1c-title" data-one-c-fields>
                <div class="{{ $cardHead }}">
                    <h2 id="product-1c-title" class="flex items-center gap-2 text-[15px] font-bold"><x-crm.icon name="lock" :size="14" /> {{ __('products.one_c.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.one_c.hint') }}</p>
                </div>
                @php($dimensions = collect([$product->length, $product->width, $product->height])->filter(fn ($value) => $value !== null))
                <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 px-4 py-4 text-[13px] sm:px-4.5">
                    @foreach ([
                        'sku' => $product->sku,
                        'name' => $product->name,
                        'unit' => \App\Models\Product::unitLabel($product->unit),
                        'base_price' => null,
                        'compare_at_price' => $product->compare_at_price,
                        'vat_rate' => $product->vat_rate !== null ? rtrim(rtrim((string) $product->vat_rate, '0'), '.').'%' : null,
                        'barcode' => $product->barcode,
                        'supplier_ref' => $product->supplier_ref,
                        'weight' => $product->weight !== null ? rtrim(rtrim((string) $product->weight, '0'), '.') : null,
                        'dimensions' => $dimensions->count() === 3 ? $dimensions->map(fn ($value) => rtrim(rtrim((string) $value, '0'), '.'))->implode(' × ') : null,
                        // S16 (crm/item): classifier, package and accountant codes, short name; the main supplier below.
                        'class_code' => $product->class_code,
                        'package_code' => $product->package_code,
                        'acc_code' => $product->acc_code,
                        'acc_name' => $product->acc_name,
                        'short_name' => $product->short_name,
                        'main_supplier' => null,
                        'external_1c_id' => $product->external_1c_id,
                        'synced_at' => $product->synced_at?->translatedFormat('j M Y, H:i') ?? __('products.one_c.never'),
                    ] as $field => $value)
                        <dt class="text-ink-soft">{{ __("products.one_c.{$field}") }}</dt>
                        <dd class="min-w-0 break-words" data-one-c="{{ $field }}">
                            @if ($field === 'base_price')
                                <x-crm.money :amount="$product->base_price" />
                            @elseif ($field === 'compare_at_price' && $value !== null)
                                <x-crm.money :amount="$value" />
                            @elseif ($field === 'main_supplier')
                                {{-- Display only (meaning to be confirmed with 1C): a link only when the viewer may open the company
                                     card; an investor-only company stays hidden from users without investments.view. --}}
                                @php($supplier = $product->mainSupplier)
                                @if ($supplier === null)
                                    <span class="text-ink-soft">{{ filled($product->main_supplier_external_id) ? __('products.one_c.supplier_unmatched') : '—' }}</span>
                                @elseif ($supplier->trashed())
                                    <span class="text-ink-soft" data-main-supplier-archived>{{ __('products.one_c.supplier_archived') }}</span>
                                @elseif (auth()->user()->can('view', $supplier))
                                    <a href="{{ route('crm.clients.show', $supplier) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-main-supplier-link>{{ $supplier->displayName() }}</a>
                                @elseif (! $supplier->isInvestorOnly() || auth()->user()->can('investments.view'))
                                    <span data-main-supplier-text>{{ $supplier->displayName() }}</span>
                                @else
                                    —
                                @endif
                            @else
                                <span @class(['font-mono' => in_array($field, ['sku', 'barcode', 'supplier_ref', 'external_1c_id', 'class_code', 'package_code', 'acc_code'], true)])>{{ $value ?? '—' }}</span>
                            @endif
                        </dd>
                    @endforeach
                </dl>
                {{-- S12 G31: expected stock from purchase orders (purchase-orders.view only; information, not availability). --}}
                @if ($expected = \App\Livewire\Crm\Purchasing\ExpectedHints::card($product->id, auth()->user()))
                    <div class="border-t border-line px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" data-expected>
                        <p class="font-semibold text-expected">{{ __('purchasing.expected.label') }}: {{ \App\Services\Documents\OfferDocument::quantity($expected['total']) }}</p>
                        <ul class="mt-1 space-y-0.5">
                            @foreach ($expected['rows'] as $row)
                                <li><a href="{{ route('crm.purchase-orders.show', $row['purchase_order_id']) }}" class="inline-flex min-h-11 items-center font-mono text-primary hover:underline sm:min-h-0">{{ $row['number'] }}</a> · {{ \App\Services\Documents\OfferDocument::quantity($row['open']) }} {{ \App\Models\Product::unitLabel($row['unit']) }} · {{ \App\Livewire\Crm\Purchasing\ExpectedHints::date($row['expected_at']) }}</li>
                            @endforeach
                            @foreach ($expected['pending'] as $pendingPo)
                                <li class="text-ink-soft"><a href="{{ route('crm.purchase-orders.show', $pendingPo) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">{{ $pendingPo->number }}</a> · {{ __('purchasing.expected.not_counted') }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>
        </div>

        @if ($canManage)
            <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur min-[1100px]:col-span-2">
                <button type="submit" wire:loading.attr="disabled" wire:target="save" data-action="save"
                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]" aria-keyshortcuts="Control+S">
                    <x-crm.icon name="save" :size="15" />
                    <span wire:loading.remove wire:target="save">{{ __('products.form.save') }}</span>
                    <span wire:loading wire:target="save">{{ __('products.form.saving') }}</span>
                </button>
                <a href="{{ route('crm.products') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('categories.form.back') }}</a>
            </div>
        @endif
    </form>
</div>
