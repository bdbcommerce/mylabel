<div x-data="{ dirty: false }" x-on:input="dirty = true" x-on:change="dirty = true" x-on:settings-clean.window="dirty = false"
     x-init="window.addEventListener('beforeunload', (event) => { if (dirty) { event.preventDefault(); event.returnValue = ''; } })">
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($groups = ['legal' => ['legal_name', 'address', 'tax_id', 'vat_code', 'oked', 'director_name'], 'bank' => ['bank_name', 'bank_account', 'bank_mfo'], 'contacts' => ['phone', 'email', 'website']])
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.settings.nav.company') }}</h1>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav', ['activePage' => 'company'])

        <form wire:submit="save" class="flex max-w-3xl flex-col gap-4 pb-24">
            <p class="text-sm text-ink-soft">{{ __('crm.settings.company.intro') }}</p>

            @if ($saved)
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $saved }}</div>
            @endif

            @foreach ($groups as $group => $fields)
                <section class="overflow-hidden rounded-[14px] border border-line bg-white" wire:key="group-{{ $group }}">
                    <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __("crm.settings.company.{$group}") }}</h2></div>
                    <div class="grid gap-4 px-4 py-4 sm:grid-cols-2 sm:px-4.5">
                        @foreach ($fields as $field)
                            <div @class(['sm:col-span-2' => in_array($field, ['legal_name', 'address'], true)]) wire:key="field-{{ $field }}">
                                <label for="company-{{ $field }}" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __("crm.settings.company.fields.{$field}") }}</label>
                                <input id="company-{{ $field }}" type="{{ $field === 'email' ? 'email' : 'text' }}" wire:model="details.{{ $field }}"
                                       @if (in_array($field, ['tax_id', 'bank_account', 'bank_mfo'], true)) inputmode="numeric" @endif
                                       @if ($field === 'phone') inputmode="tel" @endif
                                       @if (trans()->has("crm.settings.company.hints.{$field}")) aria-describedby="company-{{ $field }}-hint" @endif
                                       class="{{ $inputClass }}">
                                @if (trans()->has("crm.settings.company.hints.{$field}"))
                                    <p id="company-{{ $field }}-hint" class="mt-1 text-[12px] text-ink-soft">{{ __("crm.settings.company.hints.{$field}") }}</p>
                                @endif
                                @error("details.{$field}") <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach

            <section class="overflow-hidden rounded-[14px] border border-line bg-white">
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.settings.company.logo') }}</h2></div>
                <div class="flex flex-wrap items-center gap-4 px-4 py-4 sm:px-4.5">
                    @if ($logo && $logo->isPreviewable())
                        <img src="{{ $logo->temporaryUrl() }}" alt="" class="h-14 w-auto rounded border border-line bg-white p-1">
                    @elseif ($logoUrl && ! $removeLogo)
                        <img src="{{ $logoUrl }}" alt="" class="h-14 w-auto rounded border border-line bg-white p-1">
                    @endif
                    <div class="min-w-0 flex-1">
                        <label for="company-logo" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('crm.settings.company.fields.logo') }}</label>
                        <input id="company-logo" type="file" wire:model="logo" accept="image/png,image/jpeg" aria-describedby="company-logo-hint" class="block w-full text-sm">
                        <p id="company-logo-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('crm.settings.company.hints.logo') }}</p>
                        @error('logo') <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                        @if ($logoUrl && ! $logo)
                            <label class="mt-2 inline-flex min-h-11 items-center gap-2 text-sm sm:min-h-0">
                                <input type="checkbox" wire:model.live="removeLogo" class="accent-primary"> {{ __('crm.settings.company.remove_logo') }}
                            </label>
                        @endif
                    </div>
                </div>
            </section>

            {{-- Sticky save bar, shown only when something changed. --}}
            <div x-show="dirty" x-cloak class="fixed inset-x-0 bottom-0 z-20 border-t border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)]" data-save-bar>
                <div class="mx-auto flex max-w-3xl flex-wrap items-center justify-end gap-2">
                    <span class="mr-auto text-sm font-semibold text-warn-fg">{{ __('crm.settings.unsaved') }}</span>
                    <button type="button" wire:click="discard" class="min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.settings.discard') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">
                        <span wire:loading.remove wire:target="save">{{ __('crm.settings.save') }}</span>
                        <span wire:loading wire:target="save">{{ __('crm.settings.saving') }}</span>
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
