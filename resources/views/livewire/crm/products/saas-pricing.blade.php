{{--
    SaaS calculator rates of one product (S3, admin only). Resources (range / toggle / select) as collapsible cards with
    a summary line, options, periods and presets; a "Result" card prices the current form while it is valid. Save
    validates server-side (role=alert summary, re-focused on every failed save, + inline errors linked by
    aria-describedby) and reports next to the button; presets that no longer fit are flagged and kept. Removing a
    filled resource and "Turn off calculator" ask first (x-crm.confirm-modal). After add / remove / move the component
    sends `saas-focus` with the id to focus (S3 design review, 2026-10-31).
--}}
@php
    $product = $this->product;
    $inputClass = 'min-h-11 w-full scroll-mt-[calc(var(--spacing-topbar)+0.5rem)] rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $hintClass = 'mt-1 text-[12.5px] text-ink-soft';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $warnClass = 'mt-1 text-[12.5px] font-semibold text-warn-fg';
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $cardBody = 'flex flex-col gap-4 px-4 py-4 sm:px-4.5';
    $button = 'inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:min-h-9 sm:text-[13px]';
    $dangerButton = 'inline-flex min-h-11 min-w-11 flex-none cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 text-sm font-semibold text-bad-fg hover:bg-bad-bg disabled:cursor-default disabled:opacity-40 sm:min-h-9 sm:text-[13px]';
    $toolButton = 'inline-flex min-h-11 min-w-11 flex-none cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-2.5 text-sm font-semibold hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:min-h-9 sm:text-[13px]';
    $fid = fn (string $path): string => 'sp-'.str_replace('.', '-', $path);
    $money = fn (int $amount): string => number_format($amount, 0, '', "\u{00A0}");
    $locales = config('crm.locales');
    $visibleInShop = \App\Services\Shop\Catalog::isVisible($product);
    $maxResources = \App\Services\Pricing\SaasPricingValidator::MAX_RESOURCES;
    $maxOptions = \App\Services\Pricing\SaasPricingValidator::MAX_OPTIONS;
    $maxPeriods = \App\Services\Pricing\SaasPricingValidator::MAX_PERIODS;
    $maxPresets = \App\Services\Pricing\SaasPricingValidator::MAX_PRESETS;
@endphp
<div data-guard-scope
     x-data
     x-on:saas-focus.window="setTimeout(() => { const el = document.getElementById($event.detail.id); if (el) { el.focus(); el.scrollIntoView({ block: 'nearest' }); } }, 0)">
    <x-crm.unsaved-guard :dirty="$unsaved" track-input
                         :title="__('saas.form.leave_title')" :body="__('saas.form.leave_body')"
                         :confirm="__('saas.form.discard')" :cancel="__('saas.form.keep_editing')" />

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.catalog') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.products') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.products') }}</a>
        <span aria-hidden="true">/</span>
        <span aria-current="page">{{ $product->name }}</span>
    </nav>

    <div class="mb-1 flex flex-wrap items-center gap-3">
        <h1 id="sp-title" tabindex="-1" class="min-w-0 text-[22px] font-bold break-words outline-none">{{ __('saas.form.title') }}</h1>
        <x-crm.badge :tone="$isOn ? 'ok' : 'muted'">{{ $isOn ? __('saas.form.status_on') : __('saas.form.status_off') }}</x-crm.badge>
    </div>
    <p class="text-sm break-words">{{ $product->name }} <span class="font-mono text-ink-soft">{{ $product->sku }}</span></p>
    <p class="mt-1 max-w-[860px] text-sm text-ink-soft">{{ __('saas.form.intro') }}</p>
    @if ($visibleInShop)
        <a href="{{ route('shop.product', $product) }}" target="_blank" rel="noopener" data-action="open-in-shop"
           class="mt-1 inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-primary hover:underline sm:min-h-0 sm:text-[13px]">
            <x-crm.icon name="external" :size="14" /> {{ __('saas.form.open_in_shop') }}
        </a>
    @endif

    <p class="sr-only" role="status" data-saved-live>{{ $announcement ?? $saved }}</p>
    @if ($saved)
        <div class="mt-4 max-w-[860px] rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
    @endif

    @if ($stalePresets !== [] && ! $unsaved)
        <div class="mt-4 max-w-[860px] rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-stale-presets>
            <p class="font-semibold">{{ __('saas.form.stale_title') }}</p>
            <p class="mt-0.5">{{ __('saas.form.stale_body') }}</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($stalePresets as $name)
                    <li>{{ $name }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! $isOn)
        <div class="mt-4 max-w-[860px] rounded-[11px] border border-line bg-muted-bg px-4 py-3 text-sm" data-calculator-off>{{ __('saas.form.off_notice') }}</div>
    @endif

    @if ($errors->any())
        <div class="mt-4 max-w-[860px] rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" data-error-summary
             wire:key="error-summary-{{ $attempt }}" x-data x-init="$nextTick(() => $el.focus())">
            <p class="font-semibold">{{ __('saas.form.fix_errors') }}</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($errors->messages() as $path => $messages)
                    <li wire:key="err-{{ $attempt }}-{{ $path }}"><a href="#{{ $fid($path) }}" class="inline-flex min-h-11 items-center underline sm:min-h-0" data-guard-skip>{{ $messages[0] }}</a></li>
                @endforeach
            </ul>
        </div>
    @endif

    <form wire:submit="save" class="mt-4 flex max-w-[860px] flex-col gap-4" novalidate>
        {{-- Resources --}}
        <section class="{{ $cardClass }}" aria-labelledby="sp-resources-title">
            <div class="{{ $cardHead }}">
                <h2 id="sp-resources-title" class="flex items-center gap-2 text-[15px] font-bold">{{ __('saas.form.resources') }} <x-crm.badge>{{ count($resources) }}</x-crm.badge></h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('saas.form.resources_hint') }}</p>
                @error('resources')<p id="{{ $fid('resources') }}" class="{{ $errorClass }}" tabindex="-1">{{ $message }}</p>@enderror
            </div>
            <div class="{{ $cardBody }}">
                @foreach ($resources as $i => $resource)
                    @php
                        $p = "resources.{$i}";
                        $uid = $resource['uid'];
                        $name = trim($resource['label']['uz'] ?? '') !== '' ? $resource['label']['uz'] : (trim($resource['key']) !== '' ? $resource['key'] : __('saas.form.new_resource'));
                        $isOpen = $open[$uid] ?? false;
                        $isFilled = trim($resource['key']) !== '' || trim($resource['label']['uz'] ?? '') !== '';
                        $hasNotes = collect($resource['hint'] ?? [])->filter(fn ($text) => trim((string) $text) !== '')->isNotEmpty();
                        $notesShown = ($notesOpen[$uid] ?? false) || $hasNotes;
                        $removeBody = $presets === []
                            ? __('saas.form.remove_resource_body', ['name' => $name])
                            : trans_choice('saas.form.remove_resource_body_presets', count($presets), ['name' => $name, 'count' => count($presets)]);
                    @endphp
                    <fieldset wire:key="res-{{ $uid }}" class="rounded-[11px] border border-line" data-resource="{{ $i }}">
                        <legend class="sr-only">{{ __('saas.form.resource_n', ['n' => $i + 1, 'name' => $name]) }}</legend>
                        <div class="flex flex-wrap items-center gap-2 p-3 sm:p-4">
                            <span class="flex size-7 flex-none items-center justify-center rounded-full bg-primary-light text-[13px] font-bold" aria-hidden="true">{{ $i + 1 }}</span>
                            <button type="button" id="sp-res-{{ $uid }}-toggle" wire:click="toggleResource('{{ $uid }}')" data-action="toggle-resource"
                                    aria-expanded="{{ $isOpen ? 'true' : 'false' }}" aria-controls="sp-res-{{ $uid }}-body"
                                    class="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center gap-2 rounded-lg text-left hover:bg-muted-bg sm:min-h-9">
                                <span @class(['flex-none transition-transform', '-rotate-90' => ! $isOpen]) aria-hidden="true"><x-crm.icon name="chevron-down" :size="16" /></span>
                                <span class="min-w-0">
                                    <span class="block font-semibold break-words">{{ $name }}</span>
                                    <span class="block text-[12.5px] text-ink-soft break-words" data-resource-summary>{{ $this->summary($resource) }}</span>
                                </span>
                            </button>
                            <x-crm.badge tone="info">{{ __("saas.form.types.{$resource['type']}") }}</x-crm.badge>
                            <div class="flex gap-1.5">
                                <button type="button" id="sp-res-{{ $uid }}-up" wire:click="moveResource({{ $i }}, -1)" @disabled($loop->first) class="{{ $toolButton }}" data-action="move-up"
                                        title="{{ __('saas.form.up') }}" aria-label="{{ __('saas.form.move_up', ['name' => $name]) }}">
                                    <span class="rotate-180" aria-hidden="true"><x-crm.icon name="chevron-down" :size="16" /></span><span class="hidden sm:inline" aria-hidden="true">{{ __('saas.form.up') }}</span>
                                </button>
                                <button type="button" id="sp-res-{{ $uid }}-down" wire:click="moveResource({{ $i }}, 1)" @disabled($loop->last) class="{{ $toolButton }}" data-action="move-down"
                                        title="{{ __('saas.form.down') }}" aria-label="{{ __('saas.form.move_down', ['name' => $name]) }}">
                                    <span aria-hidden="true"><x-crm.icon name="chevron-down" :size="16" /></span><span class="hidden sm:inline" aria-hidden="true">{{ __('saas.form.down') }}</span>
                                </button>
                                <button type="button" class="{{ $dangerButton }}" data-action="remove-resource" title="{{ __('saas.form.remove') }}"
                                        aria-label="{{ __('saas.form.remove_resource', ['name' => $name]) }}"
                                        @if ($isFilled)
                                            x-on:click="$store.confirm.ask({ title: @js(__('saas.form.remove_resource_title')), body: @js($removeBody), confirm: @js(__('saas.form.remove')), tone: 'danger', action: () => $wire.removeResource({{ $i }}) })"
                                        @else
                                            wire:click="removeResource({{ $i }})"
                                        @endif>
                                    <x-crm.icon name="trash" :size="15" /><span class="hidden sm:inline" aria-hidden="true">{{ __('saas.form.remove') }}</span>
                                </button>
                            </div>
                        </div>

                        <div id="sp-res-{{ $uid }}-body" @if (! $isOpen) hidden @endif class="border-t border-line p-3 sm:p-4" data-resource-body>
                            @if ($isOpen)
                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.key", 'label' => __('saas.form.key'), 'required' => true, 'hint' => __('saas.form.key_hint'), 'mono' => true, 'live' => true])
                                    <div>
                                        <label for="{{ $fid("{$p}.type") }}" class="{{ $labelClass }}">{{ __('saas.form.type') }}</label>
                                        <select id="{{ $fid("{$p}.type") }}" wire:model.live="{{ $p }}.type" class="{{ $inputClass }} cursor-pointer">
                                            @foreach (\App\Services\Pricing\SaasPricing::TYPES as $type)
                                                <option value="{{ $type }}">{{ __("saas.form.types.{$type}") }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    @if ($resource['type'] === 'range')
                                        <div>
                                            <label for="{{ $fid("{$p}.unit") }}" class="{{ $labelClass }}">{{ __('saas.form.unit') }}</label>
                                            <select id="{{ $fid("{$p}.unit") }}" wire:model.live="{{ $p }}.unit" class="{{ $inputClass }} cursor-pointer"
                                                    @error("{$p}.unit") aria-invalid="true" aria-describedby="{{ $fid("{$p}.unit") }}-error" @enderror>
                                                @foreach ($units as $unit)
                                                    @php $unitLabel = explode('|', \App\Services\Pricing\SaasQuote::unitLabelLine($unit, app()->getLocale()))[0]; @endphp
                                                    <option value="{{ $unit }}">{{ $unitLabel }}@if ($unitLabel !== $unit) ({{ $unit }})@endif</option>
                                                @endforeach
                                            </select>
                                            @error("{$p}.unit")<p id="{{ $fid("{$p}.unit") }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                                        </div>
                                        @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.price", 'label' => __('saas.form.price_unit'), 'required' => true, 'numeric' => true])
                                        <div class="grid grid-cols-2 gap-3 sm:col-span-2 sm:grid-cols-4">
                                            @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.min", 'label' => __('saas.form.min'), 'required' => true, 'numeric' => true])
                                            @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.max", 'label' => __('saas.form.max'), 'required' => true, 'numeric' => true])
                                            @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.step", 'label' => __('saas.form.step'), 'required' => true, 'numeric' => true])
                                            @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.default", 'label' => __('saas.form.default'), 'required' => true, 'numeric' => true])
                                        </div>
                                    @elseif ($resource['type'] === 'toggle')
                                        @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.price", 'label' => __('saas.form.price_month'), 'required' => true, 'numeric' => true])
                                        <div>
                                            <label for="{{ $fid("{$p}.default") }}" class="{{ $labelClass }}">{{ __('saas.form.default_state') }}</label>
                                            <select id="{{ $fid("{$p}.default") }}" wire:model="{{ $p }}.default" class="{{ $inputClass }} cursor-pointer">
                                                <option value="0">{{ __('saas.form.off') }}</option>
                                                <option value="1">{{ __('saas.form.on') }}</option>
                                            </select>
                                        </div>
                                    @else
                                        <div>
                                            <label for="{{ $fid("{$p}.default") }}" class="{{ $labelClass }}">{{ __('saas.form.default_option') }}</label>
                                            <select id="{{ $fid("{$p}.default") }}" wire:model="{{ $p }}.default" class="{{ $inputClass }} cursor-pointer"
                                                    @error("{$p}.default") aria-invalid="true" aria-describedby="{{ $fid("{$p}.default") }}-error" @enderror>
                                                <option value="">{{ __('saas.form.choose') }}</option>
                                                @foreach ($resource['options'] as $option)
                                                    @if (trim($option['code']) !== '')
                                                        <option value="{{ trim($option['code']) }}">{{ trim($option['label']['uz'] ?? '') !== '' ? $option['label']['uz'] : $option['code'] }}</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                            @error("{$p}.default")<p id="{{ $fid("{$p}.default") }}-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                                        </div>
                                    @endif
                                </div>

                                <h3 class="mt-4 mb-2 text-[13px] font-bold">{{ __('saas.form.names') }}</h3>
                                <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-3">
                                    @foreach ($locales as $locale)
                                        @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.label.{$locale}", 'label' => __("saas.form.name_{$locale}"), 'required' => $locale === 'uz', 'hint' => $locale === 'uz' ? null : __('saas.form.fallback_hint'), 'lang' => $locale, 'live' => $locale === 'uz'])
                                    @endforeach
                                </div>

                                <div class="mt-3">
                                    <button type="button" wire:click="toggleNotes('{{ $uid }}')" @disabled($hasNotes) data-action="toggle-notes"
                                            aria-expanded="{{ $notesShown ? 'true' : 'false' }}" aria-controls="sp-res-{{ $uid }}-notes"
                                            class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 text-sm font-semibold text-primary hover:underline disabled:cursor-default disabled:text-ink sm:min-h-0 sm:text-[13px]">
                                        <span @class(['transition-transform', '-rotate-90' => ! $notesShown]) aria-hidden="true"><x-crm.icon name="chevron-down" :size="14" /></span>
                                        {{ __('saas.form.notes') }}
                                    </button>
                                    <div id="sp-res-{{ $uid }}-notes" @if (! $notesShown) hidden @endif class="mt-2 grid grid-cols-1 items-end gap-3 sm:grid-cols-3">
                                        @if ($notesShown)
                                            @foreach ($locales as $locale)
                                                @include('livewire.crm.products.partials.saas-field', ['path' => "{$p}.hint.{$locale}", 'label' => __("saas.form.hint_{$locale}"), 'lang' => $locale])
                                            @endforeach
                                        @endif
                                    </div>
                                </div>

                                @if ($resource['type'] === 'select')
                                    <h3 class="mt-4 mb-2 flex items-center gap-2 text-[13px] font-bold">{{ __('saas.form.options') }} <x-crm.badge>{{ count($resource['options']) }}</x-crm.badge></h3>
                                    @error("{$p}.options")<p id="{{ $fid("{$p}.options") }}" class="{{ $errorClass }} mb-2" tabindex="-1">{{ $message }}</p>@enderror
                                    <div class="flex flex-col gap-3">
                                        @foreach ($resource['options'] as $j => $option)
                                            @php $o = "{$p}.options.{$j}"; @endphp
                                            <div wire:key="opt-{{ $uid }}-{{ $j }}" role="group" aria-label="{{ __('saas.form.option_n', ['n' => $j + 1]) }}"
                                                 class="grid grid-cols-1 gap-3 rounded-lg bg-canvas p-3 sm:grid-cols-2 lg:grid-cols-[repeat(5,minmax(0,1fr))_auto] lg:items-end" data-option="{{ $j }}">
                                                @include('livewire.crm.products.partials.saas-field', ['path' => "{$o}.code", 'label' => __('saas.form.code', ['n' => $j + 1]), 'required' => true, 'mono' => true, 'live' => true])
                                                @include('livewire.crm.products.partials.saas-field', ['path' => "{$o}.price", 'label' => __('saas.form.option_price'), 'required' => true, 'numeric' => true])
                                                @foreach ($locales as $locale)
                                                    @include('livewire.crm.products.partials.saas-field', ['path' => "{$o}.label.{$locale}", 'label' => __("saas.form.name_{$locale}"), 'required' => $locale === 'uz', 'lang' => $locale, 'live' => $locale === 'uz'])
                                                @endforeach
                                                <button type="button" wire:click="removeOption({{ $i }}, {{ $j }})" class="{{ $dangerButton }}" data-action="remove-option" title="{{ __('saas.form.remove') }}"
                                                        aria-label="{{ __('saas.form.remove_option', ['n' => $j + 1, 'name' => $name]) }}"><x-crm.icon name="trash" :size="15" /><span aria-hidden="true">{{ __('saas.form.remove') }}</span></button>
                                            </div>
                                        @endforeach
                                    </div>
                                    @php $optionsFull = count($resource['options']) >= $maxOptions; @endphp
                                    <div class="mt-3 flex flex-wrap items-center gap-2">
                                        <button type="button" id="sp-res-{{ $uid }}-add-option" wire:click="addOption({{ $i }})" @disabled($optionsFull) class="{{ $button }}" data-action="add-option"
                                                @if ($optionsFull) aria-describedby="sp-res-{{ $uid }}-options-full" @endif>+ {{ __('saas.form.add_option') }}</button>
                                        @if ($optionsFull)<span id="sp-res-{{ $uid }}-options-full" class="text-[12.5px] text-ink-soft">{{ __('saas.form.at_most', ['max' => $maxOptions]) }}</span>@endif
                                    </div>
                                @endif
                            @endif
                        </div>
                    </fieldset>
                @endforeach

                @php $resourcesFull = count($resources) >= $maxResources; @endphp
                <div class="flex flex-wrap items-center gap-2" role="group" aria-labelledby="sp-add-resource-label">
                    <span id="sp-add-resource-label" class="text-sm font-semibold sm:text-[13px]">{{ __('saas.form.add_label') }}</span>
                    @foreach (\App\Services\Pricing\SaasPricing::TYPES as $type)
                        <button type="button" id="sp-add-{{ $type }}" wire:click="addResource('{{ $type }}')" @disabled($resourcesFull) class="{{ $button }}" data-action="add-{{ $type }}">+ {{ __("saas.form.add_{$type}") }}</button>
                    @endforeach
                    @if ($resourcesFull)<span class="text-[12.5px] text-ink-soft">{{ __('saas.form.at_most', ['max' => $maxResources]) }}</span>@endif
                </div>
            </div>
        </section>

        {{-- Periods --}}
        <section class="{{ $cardClass }}" aria-labelledby="sp-periods-title">
            <div class="{{ $cardHead }}">
                <h2 id="sp-periods-title" class="flex items-center gap-2 text-[15px] font-bold">{{ __('saas.form.periods') }} <x-crm.badge>{{ count($periods) }}</x-crm.badge></h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('saas.form.periods_hint') }}</p>
                @error('periods')<p id="{{ $fid('periods') }}" class="{{ $errorClass }}" tabindex="-1">{{ $message }}</p>@enderror
            </div>
            <div class="{{ $cardBody }}">
                @foreach ($periods as $k => $period)
                    @php $isRequiredPeriod = $this->isRequiredPeriod($k); @endphp
                    <div wire:key="period-{{ $k }}" role="group" aria-label="{{ __('saas.form.period_n', ['n' => $k + 1]) }}"
                         class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-start gap-3" data-period="{{ $k }}">
                        @include('livewire.crm.products.partials.saas-field', ['path' => "periods.{$k}.months", 'label' => __('saas.form.months'), 'required' => true, 'numeric' => true])
                        @include('livewire.crm.products.partials.saas-field', ['path' => "periods.{$k}.discount", 'label' => __('saas.form.discount'), 'required' => true, 'numeric' => true, 'warning' => $warnings["periods.{$k}.discount"] ?? null])
                        <div class="pt-6 sm:pt-[22px]">
                            <button type="button" wire:click="removePeriod({{ $k }})" @disabled($isRequiredPeriod) class="{{ $dangerButton }}" data-action="remove-period"
                                    title="{{ $isRequiredPeriod ? __('saas.form.required_period') : __('saas.form.remove') }}"
                                    aria-label="{{ __('saas.form.remove_period', ['n' => $k + 1]) }}" @if ($isRequiredPeriod) aria-describedby="sp-periods-{{ $k }}-required" @endif>
                                <x-crm.icon name="trash" :size="15" /><span class="hidden sm:inline" aria-hidden="true">{{ __('saas.form.remove') }}</span>
                            </button>
                            @if ($isRequiredPeriod)<p id="sp-periods-{{ $k }}-required" class="mt-1 text-[12.5px] text-ink-soft" data-required-period>{{ __('saas.form.required_period') }}</p>@endif
                        </div>
                    </div>
                @endforeach
                @php $periodsFull = count($periods) >= $maxPeriods; @endphp
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="sp-add-period" wire:click="addPeriod" @disabled($periodsFull) class="{{ $button }}" data-action="add-period">+ {{ __('saas.form.add_period') }}</button>
                    @if ($periodsFull)<span class="text-[12.5px] text-ink-soft">{{ __('saas.form.at_most', ['max' => $maxPeriods]) }}</span>@endif
                </div>
            </div>
        </section>

        {{-- Presets --}}
        <section class="{{ $cardClass }}" aria-labelledby="sp-presets-title">
            <div class="{{ $cardHead }}">
                <h2 id="sp-presets-title" tabindex="-1" class="flex items-center gap-2 text-[15px] font-bold outline-none">{{ __('saas.form.presets') }} <x-crm.badge>{{ count($presets) }}</x-crm.badge></h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('saas.form.presets_hint') }}</p>
                @error('presets')<p id="{{ $fid('presets') }}" class="{{ $errorClass }}" tabindex="-1">{{ $message }}</p>@enderror
            </div>
            <div class="{{ $cardBody }}">
                @forelse ($presets as $q => $preset)
                    @php
                        $pp = "presets.{$q}";
                        $issues = $presetIssues[$preset['key']] ?? [];
                    @endphp
                    <fieldset wire:key="preset-{{ $preset['key'] }}" class="rounded-[11px] border border-line p-3 sm:p-4" data-preset="{{ $q }}">
                        <legend class="sr-only">{{ __('saas.form.preset_n', ['n' => $q + 1]) }}</legend>
                        @if ($issues !== [])
                            <div class="mb-2"><x-crm.badge tone="warn" data-preset-hidden>{{ __('saas.form.hidden_in_shop') }}</x-crm.badge></div>
                        @endif
                        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-[repeat(3,minmax(0,1fr))_auto]">
                            @foreach ($locales as $locale)
                                @include('livewire.crm.products.partials.saas-field', ['path' => "{$pp}.label.{$locale}", 'label' => __("saas.form.preset_name_{$locale}"), 'required' => $locale === 'uz', 'lang' => $locale])
                            @endforeach
                            <button type="button" wire:click="removePreset({{ $q }})" class="{{ $dangerButton }}" data-action="remove-preset" title="{{ __('saas.form.remove') }}"
                                    aria-label="{{ __('saas.form.remove_preset', ['n' => $q + 1]) }}"><x-crm.icon name="trash" :size="15" /><span aria-hidden="true">{{ __('saas.form.remove') }}</span></button>
                        </div>
                        <h3 class="mt-3 mb-2 text-[13px] font-bold">{{ __('saas.form.preset_values') }}</h3>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            @foreach ($resources as $resource)
                                @php
                                    $vid = 'sp-preset-'.$q.'-'.$resource['uid'];
                                    $vlabel = trim($resource['label']['uz'] ?? '') !== '' ? $resource['label']['uz'] : ($resource['key'] !== '' ? $resource['key'] : __('saas.form.new_resource'));
                                    $issue = $issues[$resource['uid']] ?? null;
                                    $hintId = $resource['type'] === 'range' ? "{$vid}-hint" : null;
                                    $describedBy = trim(($hintId ?? '').' '.($issue ? "{$vid}-issue" : ''));
                                @endphp
                                <div wire:key="pv-{{ $preset['key'] }}-{{ $resource['uid'] }}">
                                    <label for="{{ $vid }}" class="{{ $labelClass }}">{{ $vlabel }}</label>
                                    @if ($resource['type'] === 'range')
                                        <input id="{{ $vid }}" type="text" inputmode="numeric" wire:model.live.blur="presets.{{ $q }}.values.{{ $resource['uid'] }}" class="{{ $inputClass }}"
                                               @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
                                        <p id="{{ $hintId }}" class="{{ $hintClass }}">{{ __('saas.form.allowed_range', ['min' => $resource['min'], 'max' => $resource['max'], 'step' => $resource['step']]) }}</p>
                                    @elseif ($resource['type'] === 'toggle')
                                        <select id="{{ $vid }}" wire:model.live="presets.{{ $q }}.values.{{ $resource['uid'] }}" class="{{ $inputClass }} cursor-pointer"
                                                @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
                                            <option value="0">{{ __('saas.form.off') }}</option>
                                            <option value="1">{{ __('saas.form.on') }}</option>
                                        </select>
                                    @else
                                        <select id="{{ $vid }}" wire:model.live="presets.{{ $q }}.values.{{ $resource['uid'] }}" class="{{ $inputClass }} cursor-pointer"
                                                @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
                                            @if ($issue)<option value="{{ $preset['values'][$resource['uid']] ?? '' }}" disabled>{{ __('saas.form.choose') }}</option>@endif
                                            @foreach ($resource['options'] as $option)
                                                @if (trim($option['code']) !== '')
                                                    <option value="{{ trim($option['code']) }}">{{ trim($option['label']['uz'] ?? '') !== '' ? $option['label']['uz'] : $option['code'] }}</option>
                                                @endif
                                            @endforeach
                                        </select>
                                    @endif
                                    @if ($issue)<p id="{{ $vid }}-issue" class="{{ $warnClass }}" data-preset-issue>{{ $issue }}</p>@endif
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                @empty
                    <p class="text-sm text-ink-soft" data-no-presets>{{ __('saas.form.no_presets') }}</p>
                @endforelse
                @php $presetsFull = count($presets) >= $maxPresets; @endphp
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="sp-add-preset" wire:click="addPreset" @disabled($presetsFull) class="{{ $button }}" data-action="add-preset">+ {{ __('saas.form.add_preset') }}</button>
                    @if ($presetsFull)<span class="text-[12.5px] text-ink-soft">{{ __('saas.form.at_most', ['max' => $maxPresets]) }}</span>@endif
                </div>
            </div>
        </section>

        {{-- Result (S10, light version): the current form state priced by SaasCalculator. --}}
        <section class="{{ $cardClass }}" aria-labelledby="sp-result-title" data-result>
            <div class="{{ $cardHead }}">
                <h2 id="sp-result-title" class="text-[15px] font-bold">{{ __('saas.form.result') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('saas.form.result_hint') }}</p>
            </div>
            <div class="{{ $cardBody }}">
                @if ($result === null)
                    <p class="text-sm text-ink-soft" data-result-invalid>{{ __('saas.form.result_invalid') }}</p>
                @else
                    <p class="text-sm">{{ __('saas.form.result_from') }} <strong class="text-[17px]" data-result-from>{{ __('saas.form.per_month', ['price' => $money($result['from'])]) }}</strong></p>
                    <ul class="flex flex-col divide-y divide-line text-sm sm:text-[13px]">
                        @foreach ($result['periods'] as $row)
                            <li class="flex flex-wrap justify-between gap-x-4 gap-y-0.5 py-2" data-result-period>
                                <span class="font-semibold">{{ $row['label'] }}</span>
                                <span>{{ __('saas.form.result_row', ['monthly' => $money($row['monthly']), 'total' => $money($row['total'])]) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        {{-- Sticky command bar --}}
        <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center gap-x-3 gap-y-2 border-t border-line bg-white/95 px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border">
            <button type="submit" wire:loading.attr="disabled" wire:target="save" data-action="save"
                    class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]">
                <x-crm.icon name="save" :size="15" /> {{ __('saas.form.save') }}
            </button>
            <span class="min-w-0 text-[13px]" data-save-status>
                @if ($status)
                    @if ($statusTone === 'warn')
                        <a href="#sp-presets-title" data-guard-skip class="font-semibold text-warn-fg underline">{{ $status }}</a>
                    @else
                        <span @class(['font-semibold', 'text-ok-fg' => $statusTone === 'ok', 'text-bad-fg' => $statusTone === 'bad'])>{{ $status }}</span>
                    @endif
                @elseif ($unsaved)
                    <span class="text-ink-soft">{{ __('saas.form.status_unsaved') }}</span>
                @endif
            </span>
            @if ($isOn)
                <button type="button" data-action="turn-off" class="{{ $dangerButton }} ml-auto"
                        x-on:click="$store.confirm.ask({ title: @js(__('saas.form.turn_off_title')), body: @js(__('saas.form.turn_off_body')), confirm: @js(__('saas.form.turn_off')), busy: @js(__('saas.form.turning_off')), tone: 'danger', action: () => $wire.turnOff() })">
                    {{ __('saas.form.turn_off') }}
                </button>
            @endif
        </div>
    </form>
</div>
