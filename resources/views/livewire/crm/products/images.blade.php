{{--
    Product photos (2026-10-29). Without a product: a picker (name, SKU or barcode). With one: upload several, order,
    main photo, alt text, delete (x-crm.confirm-modal).
--}}
@php($product = $this->product)
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.catalog') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.products') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.products') }}</a>
        <span aria-hidden="true">/</span>
        @if ($product)
            <a href="{{ route('crm.products.photos') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0" data-back-to-picker>{{ __('products.images.title') }}</a>
            <span aria-hidden="true">/</span>
            <span class="font-mono">{{ $product->sku }}</span>
        @else
            <span>{{ __('products.images.title') }}</span>
        @endif
    </nav>
@if (! $product)
    @php($searchLong = \App\Services\Search\SearchTerm::isLongEnough($productSearch))
    <h1 class="text-[22px] font-bold">{{ __('products.images.title') }}</h1>
    <p class="mt-1 text-sm text-ink-soft">{{ __('products.images.picker_intro') }}</p>
    <section class="mt-4 max-w-[760px] overflow-hidden rounded-[14px] border border-line bg-white" data-product-picker>
        <div class="px-4 py-4 sm:px-4.5">
            <label for="photo-product-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('products.images.find_product') }}</label>
            <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary">
                <x-crm.icon name="search" :size="14" />
                <input id="photo-product-search" type="search" autocomplete="off" wire:model.live.debounce.300ms="productSearch" autofocus
                       aria-describedby="photo-product-search-hint" placeholder="{{ __('products.images.search_placeholder') }}"
                       class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
            </div>
            <p id="photo-product-search-hint" @class(['mt-1 text-[12.5px] text-ink-soft', 'sr-only' => $searchLong])>{{ __('crm.offer_editor.min_chars') }}</p>
        </div>
        @if ($searchLong)
            <ul class="divide-y divide-line border-t border-line" aria-live="polite" data-product-results>
                @forelse ($this->productResults as $result)
                    <li wire:key="photo-product-{{ $result->id }}">
                        <a href="{{ route('crm.products.images', $result) }}" class="flex min-h-11 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm hover:bg-muted-bg sm:px-4.5 sm:text-[13px]" data-product-result="{{ $result->id }}">
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold break-words">{{ $result->name }}</span>
                                <span class="block font-mono text-xs text-ink-soft">{{ $result->sku }}@if ($result->barcode) · {{ $result->barcode }}@endif</span>
                            </span>
                            <x-crm.badge :tone="$result->images_count ? 'ok' : 'muted'">{{ trans_choice('products.images.count', $result->images_count, ['count' => $result->images_count]) }}</x-crm.badge>
                        </a>
                    </li>
                @empty
                    <li class="px-4 py-3 text-sm text-ink-soft sm:px-4.5">{{ __('crm.offers.form.no_products') }}</li>
                @endforelse
            </ul>
        @endif
    </section>
@else
    @php($images = $this->images)
    <h1 class="text-[22px] font-bold break-words">{{ $product->name }}</h1>
    <p class="mt-1 text-sm text-ink-soft">{{ __('products.images.intro') }}</p>

    <p class="sr-only" role="status" data-saved>{{ $saved }}</p>
    @if ($saved)
        <div class="mt-3 max-w-[960px] rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg" aria-hidden="true">{{ $saved }}</div>
    @endif

    <section class="mt-4 max-w-[960px] overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="upload-title" data-upload>
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
            <h2 id="upload-title" class="text-[15px] font-bold">{{ __('products.images.upload_title') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('products.images.upload_hint') }}</p>
        </div>
        {{--
            No wire:model on the file input: Livewire 4 adds a second selection to the first (append) for a multiple
            input (QA 2026-10-30). The change handler uploads with append = false, so a new pick replaces the old one,
            and the field is emptied after a save (product-photos-saved).
        --}}
        <form wire:submit="savePhotos" class="flex flex-col gap-2 px-4 py-4 sm:px-4.5" novalidate
              x-data="{
                  uploading: false,
                  pick(files) {
                      if (! files.length) { return; }
                      this.uploading = true;
                      const done = () => { this.uploading = false; };
                      $wire.$uploadMultiple('photos', files, done, done, () => {}, done, false);
                  },
              }"
              x-on:product-photos-saved.window="$refs.photosInput.value = ''">
            <label for="product-photos" class="text-sm font-semibold sm:text-[13px]">{{ __('products.images.choose') }}</label>
            <input id="product-photos" x-ref="photosInput" type="file" multiple accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                   x-on:change="pick($event.target.files)" data-photos-input
                   @error('photos') aria-describedby="photos-error" @enderror
                   class="min-h-11 w-full rounded-lg border border-line bg-canvas px-2.5 py-2 text-base file:mr-3 file:rounded-md file:border-0 file:bg-primary-light file:px-3 file:py-1.5 file:font-semibold sm:text-[13px]">
            <div x-show="uploading" x-cloak class="text-[12.5px] text-ink-soft" role="status">{{ __('products.images.uploading') }}</div>
            @error('photos')<p id="photos-error" class="text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
            @foreach ($errors->get('photos.*') as $messages)
                <p class="text-[12.5px] font-semibold text-bad-fg" role="alert" data-photo-error>{{ $messages[0] }}</p>
            @endforeach
            <div>
                <button type="submit" wire:loading.attr="disabled" wire:target="savePhotos" x-bind:disabled="uploading" data-action="upload"
                        class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]">{{ __('products.images.upload') }}</button>
            </div>
        </form>
    </section>

    <section class="mt-4 max-w-[960px] overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="photos-title" data-photos>
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
            <h2 id="photos-title" class="text-[15px] font-bold">{{ __('products.images.list_title') }} <span class="font-normal text-ink-soft">{{ $images->count() }}</span></h2>
        </div>
        @if ($images->isEmpty())
            <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5" data-no-photos>{{ __('products.images.none') }}</p>
        @else
            <ul class="grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 sm:p-4.5 lg:grid-cols-3">
                @foreach ($images as $image)
                    <li wire:key="image-{{ $image->id }}" @class(['flex flex-col overflow-hidden rounded-[11px] border', 'border-primary' => $image->is_main, 'border-line' => ! $image->is_main]) data-image="{{ $image->id }}" @if ($image->is_main) data-main @endif>
                        <div class="relative aspect-[4/3] bg-canvas">
                            <img src="{{ $image->url() }}" alt="{{ $image->alt ?? $product->name }}" loading="lazy" class="size-full object-contain">
                            @if ($image->is_main)
                                <span class="absolute top-2 left-2"><x-crm.badge tone="ok">{{ __('products.images.main') }}</x-crm.badge></span>
                            @endif
                        </div>
                        <div class="flex flex-col gap-2 p-3 text-sm sm:text-[13px]">
                            <form wire:submit="saveAlt({{ $image->id }})" class="flex gap-2" novalidate>
                                <label for="alt-{{ $image->id }}" class="sr-only">{{ __('products.images.alt') }}</label>
                                <input id="alt-{{ $image->id }}" type="text" wire:model="alts.{{ $image->id }}" maxlength="255" placeholder="{{ __('products.images.alt') }}"
                                       class="min-h-11 min-w-0 flex-1 rounded-lg border border-line bg-canvas px-2.5 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]">
                                <button type="submit" class="inline-flex min-h-11 flex-none cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">{{ __('products.images.save_alt') }}</button>
                            </form>
                            @error("alts.{$image->id}")<p class="text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                            <div class="flex flex-wrap items-center gap-1.5">
                                @unless ($image->is_main)
                                    <button type="button" wire:click="setMain({{ $image->id }})" data-action="set-main"
                                            class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">{{ __('products.images.set_main') }}</button>
                                @endunless
                                <button type="button" wire:click="move({{ $image->id }}, -1)" @disabled($loop->first) data-action="move-up"
                                        aria-label="{{ __('products.images.move_up') }}"
                                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9">
                                    <x-crm.icon name="chevron-left" :size="16" />
                                </button>
                                <button type="button" wire:click="move({{ $image->id }}, 1)" @disabled($loop->last) data-action="move-down"
                                        aria-label="{{ __('products.images.move_down') }}"
                                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9">
                                    <x-crm.icon name="chevron-right" :size="16" />
                                </button>
                                <button type="button" data-action="delete-image"
                                        x-on:click="$store.confirm.ask({ title: @js(__('products.images.delete_title')), body: @js($image->is_main ? __('products.images.delete_main_body') : __('products.images.delete_body')), confirm: @js(__('products.images.delete')), tone: 'danger', action: () => $wire.delete({{ $image->id }}) })"
                                        class="ml-auto inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 font-semibold text-bad-fg hover:bg-bad-bg sm:min-h-9">
                                    <x-crm.icon name="trash" :size="15" /> {{ __('products.images.delete') }}
                                </button>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @php($autoImages = $this->autoImages)
    @if ($autoImages->isNotEmpty())
        <section class="mt-4 max-w-[960px] overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="auto-images-title" data-auto-images>
            <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                <h2 id="auto-images-title" class="text-[15px] font-bold">{{ __('products.drawings.images.title') }} <span class="font-normal text-ink-soft">{{ $autoImages->count() }}</span></h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">
                    {{ __('products.drawings.images.hint') }}
                    <a href="{{ route('crm.products.show', $product) }}" class="font-semibold text-primary hover:underline">{{ $product->name }}</a>
                </p>
            </div>
            <ul class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 sm:p-4.5">
                @foreach ($autoImages as $image)
                    <li wire:key="auto-image-{{ $image->id }}" @class(['overflow-hidden rounded-[11px] border', 'border-primary' => $image->is_main, 'border-line' => ! $image->is_main]) data-auto-image="{{ $image->view?->value }}">
                        <div class="relative aspect-square bg-white">
                            <img src="{{ $image->url() }}" alt="{{ $image->view?->label() }}" loading="lazy" class="size-full object-contain">
                            @if ($image->is_main)
                                <span class="absolute top-2 left-2"><x-crm.badge tone="ok">{{ __('products.drawings.images.main') }}</x-crm.badge></span>
                            @endif
                        </div>
                        <p class="border-t border-line px-3 py-2 text-[13px]">{{ $image->view?->label() }}</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endif
</div>
