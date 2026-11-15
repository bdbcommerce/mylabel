{{--
    Product page: the compatibility list. Add a product we sell through an ARIA 1.2 combobox (from 3 characters, at most
    20 results, SearchTerm rules; ↑/↓ move, Enter adds, Esc clears) or a free-text model (one per normalised key,
    ProductCompatibility::modelKey()). Saved with the page.
--}}
@php($results = $this->compatResults)
<section class="{{ $cardClass }}" aria-labelledby="product-compat-title" data-compat>
    <div class="{{ $cardHead }}">
        <h2 id="product-compat-title" class="text-[15px] font-bold">{{ __('products.compat.title') }}</h2>
        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.compat.hint') }}</p>
    </div>
    <div class="{{ $cardBody }}">
        @if ($compat === [])
            <p class="text-sm text-ink-soft" data-compat-empty>{{ __('products.compat.empty') }}</p>
        @else
            <ul class="divide-y divide-line rounded-[11px] border border-line">
                @foreach ($compat as $index => $row)
                    <li wire:key="compat-{{ $row['product_id'] ?? 'm-'.\App\Models\ProductCompatibility::modelKey((string) $row['model_name']) }}" class="flex items-center gap-2 px-3 py-1.5"
                        data-compat-row="{{ $row['product_id'] ?? $row['model_name'] }}">
                        <span class="min-w-0 flex-1 text-sm break-words sm:text-[13px]">{{ $row['label'] }}</span>
                        <x-crm.badge :tone="$row['product_id'] ? 'info' : 'muted'">{{ $row['product_id'] ? __('products.compat.our_product') : __('products.compat.model') }}</x-crm.badge>
                        @if ($canManage)
                            <button type="button" wire:click="removeCompat({{ $index }})" aria-label="{{ __('products.compat.remove', ['name' => $row['label']]) }}"
                                    class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-[9px] text-bad-fg hover:bg-bad-bg sm:size-9">
                                <x-crm.icon name="close" :size="16" />
                            </button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($canManage)
            <div data-guard-ignore class="relative"
                 x-data="{
                     active: -1,
                     options() { return [...this.$refs.list?.querySelectorAll('[role=option]') ?? []]; },
                     move(step) {
                         const options = this.options();
                         if (options.length === 0) { return; }
                         this.active = (this.active + step + options.length) % options.length;
                         options[this.active].scrollIntoView({ block: 'nearest' });
                     },
                     pick() {
                         const option = this.options()[this.active];
                         if (option) { $wire.addCompatProduct(Number(option.dataset.id)); this.active = -1; }
                     },
                 }"
                 x-on:compat-results.window="active = -1">
                <label for="product-compat-search" class="{{ $labelClass }}">{{ __('products.compat.search_label') }}</label>
                <input id="product-compat-search" type="text" role="combobox" autocomplete="off" aria-autocomplete="list" aria-controls="product-compat-list"
                       x-bind:aria-expanded="options().length > 0 ? 'true' : 'false'"
                       x-bind:aria-activedescendant="active >= 0 && options()[active] ? options()[active].id : ''"
                       wire:model.live.debounce.300ms="compatSearch" placeholder="{{ __('products.compat.search_placeholder') }}"
                       x-on:input="active = -1" x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)"
                       x-on:keydown.enter.prevent="pick()" x-on:keydown.escape.prevent="$wire.set('compatSearch', '')"
                       aria-describedby="product-compat-status" class="{{ $inputClass }}" data-compat-search>
                <p id="product-compat-status" class="{{ $hintClass }}" aria-live="polite">
                    @if (! \App\Services\Search\SearchTerm::isLongEnough($compatSearch))
                        {{ __('products.compat.min_chars') }}
                    @else
                        {{ trans_choice('products.compat.results', $results->count(), ['count' => $results->count()]) }}
                    @endif
                </p>
                <ul id="product-compat-list" x-ref="list" role="listbox" aria-label="{{ __('products.compat.search_label') }}"
                    @class(['mt-1 max-h-72 overflow-y-auto rounded-[11px] border border-line bg-white shadow-lg', 'hidden' => $results->isEmpty()])>
                    @foreach ($results as $result)
                        <li id="compat-option-{{ $result->id }}" role="option" data-id="{{ $result->id }}" wire:key="compat-option-{{ $result->id }}"
                            x-bind:aria-selected="options()[active]?.dataset.id === '{{ $result->id }}' ? 'true' : 'false'"
                            x-on:click="$wire.addCompatProduct({{ $result->id }})" x-on:mousedown.prevent
                            class="flex min-h-11 cursor-pointer flex-wrap items-center gap-x-2 px-3 py-2 text-sm hover:bg-muted-bg aria-selected:bg-primary-light sm:text-[13px]">
                            <span class="min-w-0 flex-1 font-semibold break-words">{{ $result->name }}</span>
                            <span class="font-mono text-xs text-ink-soft">{{ $result->sku }}</span>
                            @if ($result->status !== \App\Enums\ProductStatus::Active)<x-crm.badge :tone="$result->status->tone()">{{ $result->status->label() }}</x-crm.badge>@endif
                        </li>
                    @endforeach
                </ul>
            </div>

            <div data-guard-ignore>
                <label for="product-compatModel" class="{{ $labelClass }}">{{ __('products.compat.model_label') }}</label>
                <div class="flex flex-col gap-2 sm:flex-row">
                    <input id="product-compatModel" type="text" maxlength="128" wire:model="compatModel" placeholder="{{ __('products.compat.model_placeholder') }}"
                           x-on:keydown.enter.prevent="$wire.addCompatModel()" aria-describedby="product-compatModel-hint @error('compatModel') product-compatModel-error @enderror"
                           @error('compatModel') aria-invalid="true" @enderror class="{{ $inputClass }} sm:flex-1" data-compat-model>
                    <button type="button" wire:click="addCompatModel" data-action="add-compat-model"
                            class="inline-flex min-h-11 flex-none cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('products.compat.add') }}</button>
                </div>
                <p id="product-compatModel-hint" class="{{ $hintClass }}">{{ __('products.compat.model_hint') }}</p>
                @error('compatModel')<p id="product-compatModel-error" class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
    </div>
</section>
