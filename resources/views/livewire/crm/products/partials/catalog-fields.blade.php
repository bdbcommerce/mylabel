{{-- Product page: the CRM-owned catalog fields (category, brand, kind, serial tracking, warranty, quantities, country, status, badge). --}}
<section class="{{ $cardClass }}" aria-labelledby="product-catalog-title" data-catalog-fields>
    <div class="{{ $cardHead }}"><h2 id="product-catalog-title" class="text-[15px] font-bold">{{ __('products.form.catalog') }}</h2></div>
    <div class="{{ $cardBody }}">
        <div>
            <label for="product-status" class="{{ $labelClass }}">{{ __('products.fields.status') }}</label>
            <select id="product-status" wire:model="status" @disabled($disabled) {{ $invalid('status') }} class="{{ $inputClass }} cursor-pointer" aria-describedby="product-status-hint">
                @foreach (\App\Enums\ProductStatus::cases() as $statusOption)
                    <option value="{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
            </select>
            <p id="product-status-hint" class="{{ $hintClass }}">{{ __('products.form.publish_hint') }}</p>
            @error('status')<p id="product-status-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="product-categoryId" class="{{ $labelClass }}">{{ __('products.fields.category') }}</label>
            <select id="product-categoryId" wire:model.live="categoryId" @disabled($disabled) {{ $invalid('categoryId') }} class="{{ $inputClass }} cursor-pointer">
                <option value="">{{ __('products.form.no_category') }}</option>
                @foreach ($categories as $categoryOption)
                    <option value="{{ $categoryOption->id }}" wire:key="category-option-{{ $categoryOption->id }}">{{ $categoryOption->parent ? $categoryOption->parent->displayName().' › ' : '' }}{{ $categoryOption->displayName() }}</option>
                @endforeach
            </select>
            @error('categoryId')<p id="product-categoryId-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="product-brandId" class="{{ $labelClass }}">{{ __('products.fields.brand') }}</label>
            <select id="product-brandId" wire:model="brandId" @disabled($disabled) {{ $invalid('brandId') }} class="{{ $inputClass }} cursor-pointer">
                <option value="">{{ __('products.list.no_brand') }}</option>
                @foreach ($brands as $brandOption)
                    <option value="{{ $brandOption->id }}" wire:key="brand-option-{{ $brandOption->id }}">{{ $brandOption->name }}</option>
                @endforeach
            </select>
            @error('brandId')<p id="product-brandId-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="product-badge" class="{{ $labelClass }}">{{ __('products.fields.badge') }}</label>
            <select id="product-badge" wire:model="badge" @disabled($disabled) {{ $invalid('badge') }} class="{{ $inputClass }} cursor-pointer">
                <option value="">{{ __('products.list.no_badge') }}</option>
                @foreach (\App\Enums\ProductBadge::cases() as $badgeOption)
                    <option value="{{ $badgeOption->value }}">{{ $badgeOption->label() }}</option>
                @endforeach
            </select>
            @error('badge')<p id="product-badge-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <div>
            <label for="product-kind" class="{{ $labelClass }}">{{ __('products.fields.kind') }}</label>
            <select id="product-kind" wire:model="kind" @disabled($disabled) {{ $invalid('kind') }} class="{{ $inputClass }} cursor-pointer">
                @foreach (\App\Enums\ProductKind::cases() as $kindOption)
                    <option value="{{ $kindOption->value }}">{{ __("products.kinds.{$kindOption->value}") }}</option>
                @endforeach
            </select>
            @error('kind')<p id="product-kind-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <label class="{{ $checkLabel }}">
            <input type="checkbox" wire:model="isSerialized" @disabled($disabled) class="size-4 accent-primary" data-field="is-serialized"> {{ __('products.fields.is_serialized') }}
        </label>

        <div class="grid grid-cols-2 gap-3">
            @foreach (['warrantyMonths' => ['warranty_months', 'numeric'], 'minOrderQty' => ['min_order_qty', 'decimal'], 'packQty' => ['pack_qty', 'decimal']] as $property => [$label, $inputmode])
                <div @class(['col-span-2' => $property === 'warrantyMonths'])>
                    <label for="product-{{ $property }}" class="{{ $labelClass }}">{{ __("products.fields.{$label}") }}</label>
                    <input id="product-{{ $property }}" type="text" inputmode="{{ $inputmode }}" wire:model="{{ $property }}" @disabled($disabled) {{ $invalid($property) }} class="{{ $inputClass }}">
                    @error($property)<p id="product-{{ $property }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>

        <div>
            <label for="product-countryOfOrigin" class="{{ $labelClass }}">{{ __('products.fields.country_of_origin') }}</label>
            <input id="product-countryOfOrigin" type="text" maxlength="2" autocapitalize="characters" spellcheck="false" wire:model.live.blur="countryOfOrigin" @disabled($disabled)
                   {{ $invalid('countryOfOrigin') }} aria-describedby="product-countryOfOrigin-hint" class="{{ $inputClass }} w-24 font-mono uppercase">
            <p id="product-countryOfOrigin-hint" class="{{ $hintClass }}">
                @if (preg_match('/^[A-Za-z]{2}$/', $countryOfOrigin) === 1)
                    {{ \App\Services\Shop\ProductSpecs::countryName($countryOfOrigin) }} ·
                @endif
                {{ __('products.form.country_hint') }}
            </p>
            @error('countryOfOrigin')<p id="product-countryOfOrigin-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>
    </div>
</section>
