{{--
    Create / edit a category (Storefront Phase 2a, categories.manage). Names uz/ru/en, slug, placement (parent, shop
    visibility), icon from the shop sprite, description + SEO, spec attributes; Delete (x-crm.confirm-modal) only
    without products and sub-categories.
--}}
@php
    $inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $hintClass = 'mt-1 text-[12.5px] text-ink-soft';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $cardBody = 'flex flex-col gap-4 px-4 py-4 sm:px-4.5';
    $smallButton = 'flex size-11 flex-none cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9';
    $iconSvgClass = 'size-5 fill-none stroke-current stroke-[1.8] [stroke-linecap:round] [stroke-linejoin:round]';
    $definitions = $this->attributeDefinitions;
    $assignedIds = collect($specs)->pluck('id')->map(fn ($id) => (int) $id)->all();
    $inherited = $this->inheritedSpecs;
@endphp
<div>
    <x-shop.icon-sprite />

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.catalog') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.categories') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.categories') }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ $category ? $category->displayName() : __('categories.form.new_title') }}</span>
    </nav>

    <div class="mb-4 flex flex-wrap items-center gap-3">
        <h1 class="min-w-0 text-[22px] font-bold break-words">{{ $category ? $category->displayName() : __('categories.form.new_title') }}</h1>
        @if ($category && $category->is_active && (! $category->parent || $category->parent->is_active))
            <a href="{{ route('shop.category', $category->slug) }}" target="_blank" rel="noopener" data-action="open-in-shop"
               class="inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-primary hover:underline sm:min-h-0 sm:text-[13px]">
                <x-crm.icon name="external" :size="14" /> {{ __('categories.form.open_in_shop') }}
            </a>
        @endif
    </div>

    <p class="sr-only" role="status" data-saved-live>{{ $saved }}</p>
    @if ($saved)
        <div class="mb-4 max-w-[860px] rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
    @endif

    @if ($errors->any())
        <div class="mb-4 max-w-[860px] rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-error-summary>
            {{ __('categories.form.fix_errors') }}
        </div>
    @endif

    <form class="flex max-w-[860px] flex-col gap-4" novalidate
          x-data="{
              async save(trigger = null) {
                  trigger = trigger ?? document.activeElement;
                  const result = await $wire.save();
                  if (result && result.confirm) {
                      $store.confirm.ask({
                          title: result.title,
                          body: result.body,
                          confirm: @js(__('products.drawings.category.confirm_button')),
                          busy: @js(__('products.drawings.category.busy')),
                          tone: 'danger',
                          trigger: document.querySelector('[data-field=draw-images] input:checked') ?? trigger,
                          action: () => $wire.save(true),
                      });
                  }
              },
          }"
          x-on:submit.prevent="save($event.submitter)">
        {{-- Names --}}
        <section class="{{ $cardClass }}" aria-labelledby="names-title">
            <div class="{{ $cardHead }}">
                <h2 id="names-title" class="text-[15px] font-bold">{{ __('categories.form.names') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('categories.form.names_hint') }}</p>
            </div>
            <div class="{{ $cardBody }} sm:grid sm:grid-cols-3">
                @foreach (['uz' => 'nameUz', 'ru' => 'nameRu', 'en' => 'nameEn'] as $locale => $field)
                    <div wire:key="name-{{ $locale }}">
                        <label for="category-{{ $field }}" class="{{ $labelClass }}">
                            {{ __("categories.fields.name_{$locale}") }}
                            @if ($locale === 'uz')<span class="text-bad-fg" aria-hidden="true">*</span>@endif
                        </label>
                        <input id="category-{{ $field }}" type="text" maxlength="255" lang="{{ $locale }}"
                               @if ($locale === 'uz') wire:model.live.blur="nameUz" required @else wire:model="{{ $field }}" @endif
                               @error($field) aria-invalid="true" aria-describedby="category-{{ $field }}-error" @enderror
                               class="{{ $inputClass }}">
                        @error($field)<p id="category-{{ $field }}-error" class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Address + placement --}}
        <section class="{{ $cardClass }}" aria-labelledby="placement-title">
            <div class="{{ $cardHead }}">
                <h2 id="placement-title" class="text-[15px] font-bold">{{ __('categories.form.placement') }}</h2>
            </div>
            <div class="{{ $cardBody }}">
                <div>
                    <label for="category-slug" class="{{ $labelClass }}">{{ __('categories.fields.slug') }} <span class="text-bad-fg" aria-hidden="true">*</span></label>
                    <input id="category-slug" type="text" maxlength="255" wire:model.live.blur="slug" required autocapitalize="off" spellcheck="false"
                           aria-describedby="category-slug-hint @error('slug') category-slug-error @enderror" @error('slug') aria-invalid="true" @enderror
                           class="{{ $inputClass }} font-mono">
                    <p id="category-slug-hint" class="{{ $hintClass }}">{{ __('categories.form.slug_hint', ['url' => url('/catalog/'.($slug !== '' ? $slug : '…'))]) }}</p>
                    @error('slug')<p id="category-slug-error" class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror
                    @if ($slugChanged)
                        <p class="mt-2 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" role="status" data-slug-warning>
                            {{ __('categories.form.slug_changed', ['old' => $savedSlug]) }}
                        </p>
                    @endif
                </div>

                <div>
                    <label for="category-parent" class="{{ $labelClass }}">{{ __('categories.fields.parent') }}</label>
                    <select id="category-parent" wire:model.live="parentId" @disabled($hasChildren)
                            aria-describedby="category-parent-hint @error('parentId') category-parent-error @enderror" @error('parentId') aria-invalid="true" @enderror
                            class="{{ $inputClass }} cursor-pointer disabled:cursor-default disabled:bg-muted-bg">
                        <option value="">{{ __('categories.form.top_level') }}</option>
                        @foreach ($this->parents as $parentOption)
                            <option value="{{ $parentOption->id }}" wire:key="parent-{{ $parentOption->id }}">{{ $parentOption->displayName() }}</option>
                        @endforeach
                    </select>
                    <p id="category-parent-hint" class="{{ $hintClass }}">{{ $hasChildren ? __('categories.form.parent_locked') : __('categories.form.parent_hint') }}</p>
                    @error('parentId')<p id="category-parent-error" class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror
                </div>

                <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                    <input type="checkbox" wire:model="isActive" class="mt-0.5 size-4 accent-primary" data-field="is-active">
                    <span>
                        <span class="block text-sm font-semibold sm:text-[13px]">{{ __('categories.fields.is_active') }}</span>
                        <span class="block text-[12.5px] text-ink-soft">{{ __('categories.form.active_hint') }}</span>
                    </span>
                </label>

                {{-- S11b: auto-drawn product images (on / off / same as the parent; effective = own ?? parent ?? off) --}}
                <fieldset data-field="draw-images">
                    <legend class="{{ $labelClass }}">{{ __('products.drawings.category.title') }}</legend>
                    <p class="mb-2 text-[12.5px] text-ink-soft">{{ __('products.drawings.category.hint') }}</p>
                    <div class="flex flex-col gap-1.5">
                        @php($drawOptions = $parentId !== ''
                            ? ['' => __('products.drawings.category.inherit', ['state' => $parentDraws ? __('products.drawings.category.on') : __('products.drawings.category.off'), 'parent' => $parentName]), '1' => __('products.drawings.category.on'), '0' => __('products.drawings.category.off')]
                            : ['1' => __('products.drawings.category.on'), '0' => __('products.drawings.category.off')])
                        @foreach ($drawOptions as $value => $optionLabel)
                            <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-[11px] border border-line px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary-light sm:min-h-9 sm:text-[13px]" wire:key="draw-images-{{ $value === '' ? 'inherit' : $value }}">
                                <input type="radio" name="draw-images" value="{{ $value }}" wire:model="drawImages" class="size-4 accent-primary">
                                {{ $optionLabel }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            </div>
        </section>

        {{-- Icon --}}
        <section class="{{ $cardClass }}" aria-labelledby="icon-title">
            <div class="{{ $cardHead }}">
                <h2 id="icon-title" class="text-[15px] font-bold">{{ __('categories.fields.icon') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('categories.form.icon_hint') }}</p>
            </div>
            <fieldset class="px-4 py-4 sm:px-4.5">
                <legend class="sr-only">{{ __('categories.fields.icon') }}</legend>
                <div class="grid grid-cols-[repeat(auto-fill,minmax(3.25rem,1fr))] gap-2">
                    <label class="flex min-h-12 cursor-pointer items-center justify-center rounded-[11px] border border-line text-[12px] font-semibold text-ink-soft has-[:checked]:border-primary has-[:checked]:bg-primary-light has-[:checked]:text-primary-dark has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary">
                        <input type="radio" wire:model="icon" value="" class="sr-only">
                        {{ __('categories.form.no_icon') }}
                    </label>
                    @foreach ($icons as $iconName)
                        <label wire:key="icon-{{ $iconName }}" title="{{ $iconName }}"
                               class="flex min-h-12 cursor-pointer items-center justify-center rounded-[11px] border border-line text-ink has-[:checked]:border-primary has-[:checked]:bg-primary-light has-[:checked]:text-primary-dark has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary">
                            <input type="radio" wire:model="icon" value="{{ $iconName }}" class="sr-only" data-icon-option="{{ $iconName }}">
                            <x-shop.icon :name="$iconName" :class="$iconSvgClass" />
                            <span class="sr-only">{{ $iconName }}</span>
                        </label>
                    @endforeach
                </div>
                @error('icon')<p class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror
            </fieldset>
        </section>

        {{-- Spec attributes --}}
        <section class="{{ $cardClass }}" aria-labelledby="specs-title" data-specs>
            <div class="{{ $cardHead }}">
                <h2 id="specs-title" class="text-[15px] font-bold">{{ __('categories.form.specs') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('categories.form.specs_hint') }}</p>
            </div>
            <div class="{{ $cardBody }}">
                @if ($inherited->isNotEmpty())
                    <div data-inherited-specs>
                        <p class="text-[12.5px] font-semibold text-ink-soft">{{ __('categories.form.inherited_specs') }}</p>
                        <ul class="mt-1.5 flex flex-wrap gap-1.5">
                            @foreach ($inherited as $inheritedAttribute)
                                <li wire:key="inherited-{{ $inheritedAttribute->id }}"><x-crm.badge tone="muted">{{ $inheritedAttribute->label() }}</x-crm.badge></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($specs === [])
                    <p class="text-sm text-ink-soft" data-no-specs>{{ __('categories.form.no_specs') }}</p>
                @else
                    <ol class="divide-y divide-line rounded-[11px] border border-line">
                        @foreach ($specs as $index => $spec)
                            @php($definition = $definitions[(int) $spec['id']] ?? null)
                            <li wire:key="spec-{{ $spec['id'] }}" class="flex flex-wrap items-center gap-2 px-3 py-2" data-spec="{{ $spec['id'] }}">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold break-words sm:text-[13px]">{{ $definition?->label() ?? '#'.$spec['id'] }}</span>
                                    <span class="block font-mono text-xs text-ink-soft">{{ $definition?->key }}@if ($definition?->unit) · {{ $definition->unit }}@endif</span>
                                </span>
                                <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm sm:min-h-9 sm:text-[13px]">
                                    <input type="checkbox" wire:model="specs.{{ $index }}.filterable" class="size-4 accent-primary" data-spec-filterable="{{ $spec['id'] }}">
                                    {{ __('categories.form.filterable') }}
                                </label>
                                <button type="button" wire:click="moveSpec({{ $index }}, -1)" @disabled($loop->first) class="{{ $smallButton }}"
                                        aria-label="{{ __('categories.list.move_up', ['name' => $definition?->label()]) }}">
                                    <x-crm.icon name="chevron-down" :size="16" class="rotate-180" />
                                </button>
                                <button type="button" wire:click="moveSpec({{ $index }}, 1)" @disabled($loop->last) class="{{ $smallButton }}"
                                        aria-label="{{ __('categories.list.move_down', ['name' => $definition?->label()]) }}">
                                    <x-crm.icon name="chevron-down" :size="16" />
                                </button>
                                <button type="button" wire:click="removeSpec({{ $index }})" class="{{ $smallButton }} text-bad-fg"
                                        aria-label="{{ __('categories.form.remove_spec', ['name' => $definition?->label()]) }}">
                                    <x-crm.icon name="close" :size="16" />
                                </button>
                            </li>
                        @endforeach
                    </ol>
                @endif
                @error('specs.*')<p class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror

                @php($available = $definitions->reject(fn ($definition) => in_array($definition->id, $assignedIds, true)))
                @if ($available->isNotEmpty())
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <div class="min-w-0 flex-1">
                            <label for="category-spec-add" class="{{ $labelClass }}">{{ __('categories.form.add_spec') }}</label>
                            <select id="category-spec-add" wire:model="specToAdd" class="{{ $inputClass }} cursor-pointer">
                                <option value="">{{ __('categories.form.choose_spec') }}</option>
                                @foreach ($available as $definition)
                                    <option value="{{ $definition->id }}" wire:key="spec-option-{{ $definition->id }}">{{ $definition->label() }} ({{ $definition->key }})</option>
                                @endforeach
                            </select>
                        </div>
                        <button type="button" wire:click="addSpec" data-action="add-spec"
                                class="inline-flex min-h-11 flex-none cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('categories.form.add') }}</button>
                    </div>
                @endif
            </div>
        </section>

        {{-- Description + SEO --}}
        <section class="{{ $cardClass }}" aria-labelledby="seo-title">
            <div class="{{ $cardHead }}">
                <h2 id="seo-title" class="text-[15px] font-bold">{{ __('categories.form.seo') }}</h2>
            </div>
            <div class="{{ $cardBody }}">
                @foreach (['description' => [5000, 4], 'seoTitle' => [255, 0], 'seoDescription' => [500, 3], 'seoKeywords' => [500, 2]] as $field => [$max, $rows])
                    @php($key = \Illuminate\Support\Str::snake($field))
                    <div wire:key="seo-{{ $field }}">
                        <label for="category-{{ $field }}" class="{{ $labelClass }}">{{ __("categories.fields.{$key}") }}</label>
                        @if ($rows > 0)
                            <textarea id="category-{{ $field }}" wire:model="{{ $field }}" rows="{{ $rows }}" maxlength="{{ $max }}"
                                      @error($field) aria-invalid="true" aria-describedby="category-{{ $field }}-error" @enderror
                                      class="w-full rounded-lg border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:text-[13px]"></textarea>
                        @else
                            <input id="category-{{ $field }}" type="text" wire:model="{{ $field }}" maxlength="{{ $max }}"
                                   @error($field) aria-invalid="true" aria-describedby="category-{{ $field }}-error" @enderror
                                   class="{{ $inputClass }}">
                        @endif
                        @error($field)<p id="category-{{ $field }}-error" class="{{ $errorClass }}" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Commands --}}
        <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur">
            <button type="submit" wire:loading.attr="disabled" wire:target="save" data-action="save"
                    class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]">
                <x-crm.icon name="save" :size="15" /> {{ $category ? __('categories.form.save') : __('categories.form.create') }}
            </button>
            <a href="{{ route('crm.categories') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('categories.form.back') }}</a>

            @if ($category)
                <div class="ml-auto flex flex-col items-end gap-1">
                    @if ($deleteBlockers === [])
                        <button type="button" data-action="delete-category"
                                x-on:click="$store.confirm.ask({ title: @js(__('categories.delete.title', ['name' => $category->displayName()])), body: @js(__('categories.delete.body')), confirm: @js(__('categories.delete.button')), busy: @js(__('categories.delete.busy')), tone: 'danger', action: () => $wire.delete() })"
                                class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 text-[15px] font-semibold text-bad-fg hover:bg-bad-bg sm:min-h-9 sm:text-[13px]">
                            <x-crm.icon name="trash" :size="15" /> {{ __('categories.delete.button') }}
                        </button>
                    @else
                        <button type="button" disabled aria-describedby="category-delete-blocked" data-action="delete-category"
                                class="inline-flex min-h-11 cursor-default items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold text-ink-soft opacity-60 sm:min-h-9 sm:text-[13px]">
                            <x-crm.icon name="trash" :size="15" /> {{ __('categories.delete.button') }}
                        </button>
                        <p id="category-delete-blocked" class="max-w-xs text-right text-[12.5px] text-ink-soft" data-delete-blocked>
                            {{ \App\Services\Categories\CategoryManager::refusal($deleteBlockers) }} {{ $category->is_active ? __('categories.delete.hide_instead') : '' }}
                        </p>
                    @endif
                </div>
            @endif
        </div>
    </form>
</div>
