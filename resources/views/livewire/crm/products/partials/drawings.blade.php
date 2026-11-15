{{--
    Product page, right column (S11b): "Drawn images". Status of the saved drawings (queued polls every 5 s, ready,
    failed with Redraw for products.manage, off with the reason), the effective category setting, an unsaved preview
    drawn by the server renderer from the form's current values (data: URIs, nothing written) and the "Don't draw
    images" tick (saved with the main Save).
--}}
@php
    $drawing = $this->drawing;
    $drawings = app(\App\Services\Products\Drawings\ProductDrawings::class);
    $status = $product->drawing_status;
    $savedOff = $drawings->offReason($product);
    $savedInputs = $savedOff === null ? $drawings->inputsFor($product) : null;
    $autoCount = $product->images->where('source', \App\Enums\ImageSource::Auto)->count();
    $category = $drawing['category'];
    $stateWord = $drawing['categoryDraws'] ? __('products.drawings.on') : __('products.drawings.off_state');
    $sourceText = match ($drawing['categorySource']) {
        'own' => __('products.drawings.source.own', ['state' => $stateWord, 'category' => $category?->displayName()]),
        'parent' => __('products.drawings.source.parent', ['state' => $stateWord, 'category' => $category?->parent?->displayName()]),
        default => __('products.drawings.source.default'),
    };
    $views = \App\Enums\DrawingView::cases();
@endphp
<section class="{{ $cardClass }}" aria-labelledby="product-drawings-title" data-drawings
         @if ($status === \App\Enums\DrawingStatus::Queued) wire:poll.5s @endif>
    <div class="{{ $cardHead }}">
        <h2 id="product-drawings-title" class="text-[15px] font-bold">{{ __('products.drawings.title') }}</h2>
        <p class="mt-0.5 text-[12.5px] text-ink-soft" data-drawing-category>
            {{ __('products.drawings.category_state', ['state' => $sourceText]) }}
            @if ($category && auth()->user()->can('categories.manage'))
                · <a href="{{ route('crm.categories.edit', $drawing['categorySource'] === 'parent' ? $category->parent : $category) }}" class="font-semibold text-primary hover:underline">{{ __('products.drawings.category.title') }}</a>
            @endif
        </p>
    </div>
    <div class="{{ $cardBody }}">
        <div class="flex flex-col gap-1 text-[13px]" data-drawing-status="{{ $savedOff !== null ? 'off' : ($status?->value ?? 'pending') }}">
            @if ($savedOff !== null && $autoCount === 0)
                <div><x-crm.badge tone="muted">{{ __('products.drawings.status.off') }}</x-crm.badge></div>
                <p class="text-ink-soft">{{ __("products.drawings.off.{$savedOff}") }}</p>
            @elseif ($status === \App\Enums\DrawingStatus::Queued)
                <div><x-crm.badge tone="info">{{ __('products.drawings.status.queued') }}</x-crm.badge></div>
                <p class="text-ink-soft">{{ __('products.drawings.status.queued_text') }}</p>
            @elseif ($status === \App\Enums\DrawingStatus::Failed)
                <div><x-crm.badge tone="bad">{{ __('products.drawings.status.failed') }}</x-crm.badge></div>
                <p>{{ $product->drawing_error }} {{ __('products.drawings.status.failed_kept') }}</p>
                @if ($canManage)
                    <div>
                        <button type="button" wire:click="redraw" wire:loading.attr="disabled" wire:target="redraw" data-action="redraw"
                                class="mt-1 inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                            {{ __('products.drawings.regenerate') }}
                        </button>
                    </div>
                @endif
            @elseif ($status === \App\Enums\DrawingStatus::Ready && $autoCount > 0)
                @if ($autoCount < 3)
                    <div><x-crm.badge tone="warn">{{ __('products.drawings.status.ready_front') }}</x-crm.badge></div>
                    @if ($savedInputs)
                        <p class="text-ink-soft" data-drawing-missing>
                            {{ __('products.drawings.missing.intro', ['reasons' => $this->missingReasons($savedInputs)]) }}
                            @if (in_array('thickness', $savedInputs->missingForDiameter, true) || in_array('core_wall', $savedInputs->missingForDiameter, true))
                                @can('settings.manage')
                                    <a href="{{ route('crm.settings.drawings') }}" class="font-semibold text-primary hover:underline">{{ __('products.drawings.missing.settings_link') }}</a>
                                @else
                                    ({{ __('products.drawings.missing.settings_link') }})
                                @endcan
                            @endif
                        </p>
                    @endif
                @else
                    <div><x-crm.badge tone="ok">{{ __('products.drawings.status.ready', ['date' => $product->drawing_updated_at?->translatedFormat('j M Y, H:i')]) }}</x-crm.badge></div>
                    <p class="text-ink-soft">{{ __('products.drawings.status.ready_count', ['count' => $autoCount]) }}</p>
                @endif
            @else
                <div><x-crm.badge tone="muted">{{ __('products.drawings.status.pending') }}</x-crm.badge></div>
                <p class="text-ink-soft">{{ __('products.drawings.status.pending_text') }}</p>
            @endif
        </div>

        @if ($drawing['off'] === null && $drawing['inputs'])
            @if ($drawing['unsaved'] && $canManage)
                <p class="rounded-[11px] bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-drawing-unsaved>{{ __('products.drawings.preview_unsaved') }}</p>
            @endif
            <ul class="grid grid-cols-3 gap-2" aria-live="polite" data-drawing-previews>
                @foreach ($views as $view)
                    <li wire:key="drawing-preview-{{ $view->value }}" class="flex flex-col gap-1" data-drawing-preview="{{ $view->value }}">
                        @if (isset($drawing['previews'][$view->value]))
                            <img src="{{ $drawing['previews'][$view->value] }}" alt="{{ $view->label() }}" class="aspect-square w-full rounded-lg border border-line bg-white object-contain">
                        @else
                            <div class="flex aspect-square w-full items-center justify-center rounded-lg border border-dashed border-line bg-canvas p-1.5 text-center text-[11.5px] leading-tight text-ink-soft" data-drawing-cannot>
                                {{ __('products.drawings.cannot_draw', ['reason' => $this->missingReasons($drawing['inputs'])]) }}
                            </div>
                        @endif
                        <span class="text-center text-[12px] text-ink-soft">{{ $view->label() }}</span>
                    </li>
                @endforeach
            </ul>
        @elseif ($drawing['off'] !== null && ($drawing['off'] !== $savedOff || $autoCount > 0))
            <p class="text-[13px] text-ink-soft" data-drawing-off-preview>{{ __("products.drawings.off.{$drawing['off']}") }}</p>
        @endif

        <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
            <input type="checkbox" wire:model.live="drawImagesOff" @disabled($disabled) class="mt-0.5 size-4 accent-primary" data-field="draw-images-off">
            <span>
                <span class="block text-sm font-semibold sm:text-[13px]">{{ __('products.drawings.tick') }}</span>
                <span class="block text-[12.5px] text-ink-soft">{{ __('products.drawings.tick_hint') }}</span>
            </span>
        </label>

        @if ($canManage)
            <a href="{{ route('crm.products.images', $product) }}" class="inline-flex min-h-11 items-center gap-1 self-start text-[13px] font-semibold text-primary hover:underline sm:min-h-0">
                <x-crm.icon name="image" :size="14" /> {{ __('products.drawings.photos_link') }}
            </a>
        @endif
    </div>
</section>
