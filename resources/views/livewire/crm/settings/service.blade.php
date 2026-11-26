{{-- Settings → Xizmat (S14 R8): the diagnosis product and the intake receipt texts per language. --}}
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.settings.nav.service') }}</h1>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav', ['activePage' => 'service'])

        <form wire:submit="save" class="flex max-w-3xl flex-col gap-4" novalidate>
            <p class="sr-only" role="status">{{ $saved }}</p>
            @if ($saved)<div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true">{{ $saved }}</div>@endif

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-card="diagnosis">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 class="text-[15px] font-bold">{{ __('service_ui.settings.fee_title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('service_ui.settings.fee_intro') }}</p>
                </div>
                <div class="px-4 py-4 sm:px-4.5">
                    <label for="diagnosis-product" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('service_ui.settings.product') }}</label>
                    <select id="diagnosis-product" wire:model="productId" class="min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]" @error('productId') aria-invalid="true" aria-describedby="diagnosis-product-error" @enderror>
                        <option value="">—</option>
                        @foreach ($this->products as $product)<option value="{{ $product->id }}">{{ $product->name }} · {{ $product->sku }}</option>@endforeach
                    </select>
                    <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.settings.product_hint') }}</p>
                    @error('productId')<p id="diagnosis-product-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                </div>
            </section>

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-card="texts">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 class="text-[15px] font-bold">{{ __('service_ui.settings.texts_title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('service_ui.settings.texts_intro') }}</p>
                </div>
                {{-- Tablist as the S8 company card: ←/→ (Home/End) move and open, only the open tab is in the tab order. --}}
                <div class="flex gap-1 border-b border-line px-4 pt-2 sm:px-4.5" role="tablist" aria-label="{{ __('service_ui.settings.texts_title') }}"
                     x-data="{ go(event, step) { const tabs = [...$el.querySelectorAll('[role=tab]')]; const at = tabs.indexOf(event.target); const next = step === 'first' ? tabs[0] : (step === 'last' ? tabs[tabs.length - 1] : tabs[(at + step + tabs.length) % tabs.length]); next.focus(); next.click(); } }"
                     x-on:keydown.arrow-right.prevent="go($event, 1)" x-on:keydown.arrow-left.prevent="go($event, -1)" x-on:keydown.home.prevent="go($event, 'first')" x-on:keydown.end.prevent="go($event, 'last')">
                    @foreach ($locales as $locale)
                        @php($filled = trim($feeText[$locale] ?? '') !== '' && trim($storageText[$locale] ?? '') !== '')
                        <button type="button" role="tab" id="service-tab-{{ $locale }}" aria-controls="service-tabpanel" tabindex="{{ $tab === $locale ? '0' : '-1' }}"
                                wire:click="$set('tab', '{{ $locale }}')" aria-selected="{{ $tab === $locale ? 'true' : 'false' }}" wire:key="tab-{{ $locale }}"
                                @class(['inline-flex min-h-11 items-center gap-1.5 rounded-t-lg border-b-2 px-3 text-sm font-semibold sm:min-h-9', 'border-primary text-primary-dark' => $tab === $locale, 'border-transparent text-ink-soft' => $tab !== $locale])>
                            {{ strtoupper($locale) }} <span @class(['size-2 rounded-full', 'bg-green-600' => $filled, 'bg-slate-300' => ! $filled]) aria-hidden="true"></span>
                            <span class="sr-only">{{ $filled ? __('service_ui.settings.filled') : __('service_ui.settings.empty') }}</span>
                        </button>
                    @endforeach
                </div>
                <div class="grid gap-3 px-4 py-4 sm:px-4.5" role="tabpanel" id="service-tabpanel" aria-labelledby="service-tab-{{ $tab }}">
                    <div>
                        <label for="fee-{{ $tab }}" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('service_ui.settings.fee_text') }} ({{ strtoupper($tab) }})</label>
                        <textarea id="fee-{{ $tab }}" wire:model="feeText.{{ $tab }}" rows="2" maxlength="600" class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base sm:text-[13px]"></textarea>
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.settings.fee_empty') }}</p>
                        @error("feeText.{$tab}")<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="storage-{{ $tab }}" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('service_ui.settings.storage_text') }} ({{ strtoupper($tab) }})</label>
                        <textarea id="storage-{{ $tab }}" wire:model="storageText.{{ $tab }}" rows="3" maxlength="600" class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base sm:text-[13px]"></textarea>
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.settings.storage_hint') }}</p>
                        @error("storageText.{$tab}")<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div class="rounded-[11px] bg-canvas px-3 py-2.5 text-[12.5px]" data-preview>
                        <p class="font-semibold text-ink-soft">{{ __('service_ui.settings.preview') }}</p>
                        @if (trim($feeText[$tab] ?? '') !== '')<p><strong>{{ __('service_ui.print.fee', [], $tab) }}:</strong> {{ $feeText[$tab] }}</p>@endif
                        @if (trim($storageText[$tab] ?? '') !== '')<p><strong>{{ __('service_ui.print.storage', [], $tab) }}:</strong> {{ $storageText[$tab] }}</p>@endif
                    </div>
                </div>
            </section>

            <div class="flex justify-end">
                <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-5 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-10 sm:text-[13px]" wire:loading.attr="disabled" data-action="save">{{ __('crm.settings.save') }}</button>
            </div>
        </form>
    </div>
</div>
