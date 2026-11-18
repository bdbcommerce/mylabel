{{--
    New company (S8 spec §3, screen 3). Four groups; the STIR duplicate check runs live and again on submit. A duplicate
    disables Create, links to the existing company; an admin may "Create as a branch…" (reason required).
--}}
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary aria-[invalid=true]:border-red-400 sm:min-h-9 sm:text-[13px]')
@php($label = 'block text-sm font-semibold sm:text-[13px]')
@php($duplicate = $this->duplicate)
@php($fieldTargets = ['taxId' => 'nc-stir', 'country' => 'nc-country', 'foreignRegistrationNo' => 'nc-foreign-no', 'legalName' => 'nc-legal', 'shortName' => 'nc-short', 'vatCode' => 'nc-vat', 'phone' => 'nc-phone', 'email' => 'nc-email', 'types' => 'nc-types', 'priceTypeId' => 'nc-price-type', 'contractType' => 'nc-contract', 'managerId' => 'nc-manager', 'isForeign' => 'nc-foreign', 'contact.phone' => 'nc-c-phone', 'contact.name' => 'nc-c-name', 'contact.email' => 'nc-c-email'])
@php($formErrors = collect(array_keys($fieldTargets))->filter(fn ($field) => $errors->has($field)))
@php($branchDialog = [
    'title' => __('companies.create.branch_title'),
    'body' => __('companies.create.branch_body'),
    'confirm' => __('companies.create.branch_confirm'),
    'busy' => __('companies.create.creating'),
    'tone' => 'primary',
    'reason' => 'required',
    'reasonLabel' => __('companies.create.branch_reason'),
])
<div class="pb-24 sm:pb-0" data-guard-scope
     x-data="{
         busy: false,
         async go(branchNote = null) {
             {{-- Ctrl+S too: a duplicate alert blocks Create; only the admin's branch confirm passes a note. --}}
             if (this.busy || (branchNote === null && document.querySelector('[data-duplicate]'))) { return; }
             this.busy = true;
             const url = await $wire.createCompany(branchNote);
             this.busy = false;
             if (! url) { return; }
             window.crmLeaving = true;
             window.location.assign(url);
         },
     }"
     x-on:keydown.window.prevent.ctrl.s="go()" x-on:keydown.window.prevent.meta.s="go()">
    <x-crm.unsaved-guard :dirty="$this->isTouched()" track-input
                         :title="__('companies.create.discard_title')" :body="__('companies.create.discard_body')"
                         :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route($asSupplier ? 'crm.suppliers' : 'crm.customers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ $asSupplier ? __('crm.nav.suppliers') : __('crm.nav.customers') }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ $asSupplier ? __('companies.list.new_supplier') : __('companies.list.new_company') }}</span>
    </nav>
    <h1 class="mb-4 text-[22px] font-bold">{{ $asSupplier ? __('companies.list.new_supplier') : __('companies.list.new_company') }}</h1>

    @if ($formErrors->isNotEmpty())
        <div class="mb-4 max-w-[900px] rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1"
             x-init="$nextTick(() => $el.focus())" data-error-summary wire:key="error-summary-{{ $formErrors->implode('-') }}">
            <p class="font-semibold">{{ __('crm.offer_editor.error_summary') }}</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($formErrors as $field)
                    <li wire:key="es-{{ $field }}"><a href="#{{ $fieldTargets[$field] }}" class="inline-flex min-h-11 items-center underline sm:min-h-0" x-on:click.prevent="document.getElementById(@js($fieldTargets[$field]))?.focus()">{{ $errors->first($field) }}</a></li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="flex max-w-[900px] flex-col gap-4">
        {{-- Tax number --}}
        <section class="rounded-[14px] border border-line bg-white" aria-labelledby="nc-g-stir">
            <div class="border-b border-line px-4 py-3.5 sm:px-5">
                <h2 id="nc-g-stir" class="text-[15px] font-bold">{{ __('companies.create.group_stir') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('companies.create.stir_hint') }}</p>
            </div>
            <div class="flex flex-col gap-3 px-4 py-4 sm:px-5">
                @if (auth()->user()->can('suppliers.manage'))
                    <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm sm:text-[13px]">
                        <input id="nc-foreign" type="checkbox" wire:model.live="isForeign" class="size-4 accent-primary" data-field="is_foreign">
                        <span><b>{{ __('companies.create.foreign') }}</b> <span class="text-ink-soft">{{ __('companies.create.foreign_hint') }}</span></span>
                    </label>
                @endif
                @if ($isForeign)
                    <div class="grid gap-3 sm:grid-cols-[8rem_1fr]">
                        <div>
                            <label for="nc-country" class="{{ $label }}">{{ __('companies.fields.country') }}<span class="text-bad-fg">*</span></label>
                            <input id="nc-country" type="text" maxlength="2" wire:model.live.debounce.400ms="country" class="{{ $input }} uppercase" placeholder="AE" @error('country') aria-invalid="true" aria-describedby="nc-country-e" @enderror>
                            @error('country')<p id="nc-country-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="nc-foreign-no" class="{{ $label }}">{{ __('companies.fields.foreign_registration_no') }}<span class="text-bad-fg">*</span></label>
                            <input id="nc-foreign-no" type="text" wire:model.live.debounce.400ms="foreignRegistrationNo" class="{{ $input }}" @error('foreignRegistrationNo') aria-invalid="true" aria-describedby="nc-foreign-no-e" @enderror>
                            @error('foreignRegistrationNo')<p id="nc-foreign-no-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                        </div>
                    </div>
                @else
                    <div class="max-w-xs">
                        <label for="nc-stir" class="{{ $label }}">{{ __('companies.fields.stir') }}<span class="text-bad-fg">*</span></label>
                        <input id="nc-stir" type="text" inputmode="numeric" autocomplete="off" wire:model.live.debounce.400ms="taxId" class="{{ $input }} font-mono" data-field="stir"
                               @error('taxId') aria-invalid="true" aria-describedby="nc-stir-e" @enderror>
                        @error('taxId')<p id="nc-stir-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('companies.create.lookup_not_connected') }}</p>
                    </div>
                @endif

                @if ($duplicate)
                    @php($existing = $duplicate['company'])
                    <div @class(['rounded-[11px] border px-4 py-3 text-sm', 'border-red-200 bg-bad-bg text-bad-fg' => $duplicate['kind'] === 'approved', 'border-amber-200 bg-warn-bg text-warn-fg' => $duplicate['kind'] !== 'approved']) role="alert" data-duplicate="{{ $duplicate['kind'] }}">
                        <p>{{ __('companies.create.duplicate.'.$duplicate['kind'], ['name' => $existing?->displayName() ?? $duplicate['registration']?->company_name ?? '—', 'manager' => $existing?->manager?->name ?? __('companies.list.unassigned')]) }}</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            @if ($existing && $duplicate['kind'] !== 'pending')
                                <a href="{{ route('crm.clients.show', $existing) }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-current/30 bg-white px-3 font-semibold text-ink hover:bg-muted-bg sm:min-h-8" data-guard-skip>{{ __('companies.create.open_existing') }}</a>
                            @endif
                            @if ($duplicate['kind'] === 'pending' && $duplicate['registration'] && auth()->user()->can('registrations.view'))
                                <a href="{{ route('crm.registrations', ['registration' => $duplicate['registration']->id]) }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-current/30 bg-white px-3 font-semibold text-ink hover:bg-muted-bg sm:min-h-8" data-guard-skip>{{ __('crm.company_card.open_registration') }}</a>
                            @endif
                            @if ($duplicate['kind'] === 'approved' && $isAdmin && ! $isForeign)
                                <button type="button" x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($branchDialog) }}, { action: (input) => go(input.reason) }))"
                                        class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-current/30 bg-white px-3 font-semibold text-ink hover:bg-muted-bg sm:min-h-8" data-action="create-branch">{{ __('companies.create.branch_button') }}</button>
                            @endif
                            @if ($duplicate['kind'] === 'archived')
                                @if ($isAdmin)
                                    <button type="button" x-on:click="$store.confirm.ask({ title: @js(__('companies.archive.restore_title')), body: @js(__('companies.archive.restore_body')), confirm: @js(__('companies.archive.restore')), tone: 'primary', action: async () => { const url = await $wire.restoreDuplicate(); if (url) { window.crmLeaving = true; window.location.assign(url); } } })"
                                            class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-current/30 bg-white px-3 font-semibold text-ink hover:bg-muted-bg sm:min-h-8" data-action="restore-duplicate">{{ __('companies.archive.restore') }}</button>
                                @else
                                    <span class="self-center">{{ __('companies.create.ask_admin_restore') }}</span>
                                @endif
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </section>

        {{-- Company --}}
        <section class="rounded-[14px] border border-line bg-white" aria-labelledby="nc-g-company">
            <div class="border-b border-line px-4 py-3.5 sm:px-5"><h2 id="nc-g-company" class="text-[15px] font-bold">{{ __('companies.create.group_company') }}</h2></div>
            <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 sm:px-5">
                @foreach ([['legalName', 'nc-legal', 'legal_name', true, 'text'], ['shortName', 'nc-short', 'short_name', false, 'text'], ['vatCode', 'nc-vat', 'vat_code', false, 'text'], ['phone', 'nc-phone', 'phone', false, 'tel'], ['email', 'nc-email', 'email', false, 'email']] as [$model, $id, $key, $required, $type])
                    <div wire:key="f-{{ $model }}">
                        <label for="{{ $id }}" class="{{ $label }}">{{ __('companies.fields.'.$key) }}@if ($required)<span class="text-bad-fg">*</span>@endif</label>
                        <input id="{{ $id }}" type="{{ $type }}" wire:model="{{ $model }}" class="{{ $input }}" @if ($type === 'tel') placeholder="+998" @endif
                               @error($model) aria-invalid="true" aria-describedby="{{ $id }}-e" @enderror>
                        @error($model)<p id="{{ $id }}-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Selling --}}
        <section class="rounded-[14px] border border-line bg-white" aria-labelledby="nc-g-selling">
            <div class="border-b border-line px-4 py-3.5 sm:px-5"><h2 id="nc-g-selling" class="text-[15px] font-bold">{{ __('companies.create.group_selling') }}</h2></div>
            <div class="flex flex-col gap-4 px-4 py-4 sm:px-5">
                <fieldset id="nc-types" tabindex="-1" @error('types') aria-describedby="nc-types-e" @enderror>
                    <legend class="{{ $label }}">{{ __('crm.company_card.types_title') }}<span class="text-bad-fg">*</span></legend>
                    <div class="mt-1 grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                        @foreach (\App\Enums\CompanyType::general() as $companyType)
                            @php($disabled = ($companyType === \App\Enums\CompanyType::Buyer && (! $this->canGiveBuyer() || $isForeign)))
                            <label wire:key="type-{{ $companyType->value }}" @class(['flex min-h-11 items-center gap-3 rounded-[11px] border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-light', 'cursor-pointer' => ! $disabled, 'opacity-60' => $disabled])>
                                <input type="checkbox" wire:model.live="types.{{ $companyType->value }}" class="size-4 accent-primary" @disabled($disabled) data-company-type="{{ $companyType->value }}">
                                <span class="font-semibold">{{ $companyType->label() }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('types')<p id="nc-types-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                </fieldset>

                @if ($types['buyer'] ?? false)
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="nc-price-type" class="{{ $label }}">{{ __('companies.fields.price_type') }}</label>
                            <select id="nc-price-type" wire:model="priceTypeId" class="{{ $input }}">
                                @foreach ($this->priceTypes as $type)
                                    @php($allowed = \App\Services\Pricing\DefaultPriceType::mayAssign(auth()->user(), $type))
                                    <option value="{{ $type->id }}" @disabled(! $allowed) wire:key="nc-pt-{{ $type->id }}">{{ $type->name }}{{ $allowed ? '' : ' — '.__('companies.terms.admin_only_short') }}</option>
                                @endforeach
                            </select>
                            @unless ($isAdmin)<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('companies.terms.admin_only_hint') }}</p>@endunless
                            @error('priceTypeId')<p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="nc-contract" class="{{ $label }}">{{ __('orders.contract.label') }}</label>
                            <select id="nc-contract" wire:model="contractType" class="{{ $input }}">
                                <option value="">{{ __('orders.contract.type_not_set') }}</option>
                                @foreach (\App\Enums\ContractType::cases() as $option)
                                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="nc-manager" class="{{ $label }}">{{ __('companies.fields.manager') }}</label>
                            @if ($this->picksManager())
                                <select id="nc-manager" wire:model="managerId" class="{{ $input }}">
                                    <option value="">{{ __('companies.list.unassigned') }}</option>
                                    @foreach ($managers as $managerOption)
                                        <option value="{{ $managerOption->id }}" wire:key="nc-m-{{ $managerOption->id }}">{{ $managerOption->name }}</option>
                                    @endforeach
                                </select>
                                @error('managerId')<p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                            @else
                                <p id="nc-manager" class="mt-2 text-sm">{{ auth()->user()->name }} <span class="text-ink-soft">({{ __('companies.create.you_are_manager') }})</span></p>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </section>

        {{-- First contact (optional, collapsed) --}}
        <section class="rounded-[14px] border border-line bg-white" aria-labelledby="nc-g-contact" x-data="{ open: @js($errors->has('contact.*')) }">
            <h2 id="nc-g-contact" class="text-[15px] font-bold">
                <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="nc-contact-body" class="flex min-h-11 w-full cursor-pointer items-center justify-between px-4 py-3 text-left sm:px-5">
                    <span>{{ __('companies.create.group_contact') }} <span class="font-normal text-ink-soft">{{ __('companies.create.optional') }}</span></span>
                    <x-crm.icon name="chevron-down" :size="16" class="text-ink-soft" x-bind:class="open && 'rotate-180'" />
                </button>
            </h2>
            <div id="nc-contact-body" x-show="open" x-cloak class="grid gap-3 border-t border-line px-4 py-4 sm:grid-cols-2 sm:px-5">
                @foreach ([['contact.phone', 'nc-c-phone', 'contact_phone', 'tel'], ['contact.name', 'nc-c-name', 'contact_name', 'text'], ['contact.email', 'nc-c-email', 'contact_email', 'email'], ['contact.position', 'nc-c-position', 'position', 'text']] as [$model, $id, $key, $type])
                    <div wire:key="cf-{{ $id }}">
                        <label for="{{ $id }}" class="{{ $label }}">{{ __('companies.fields.'.$key) }}</label>
                        <input id="{{ $id }}" type="{{ $type }}" wire:model="{{ $model }}" class="{{ $input }}" @if ($type === 'tel') placeholder="+998" @endif @error($model) aria-invalid="true" aria-describedby="{{ $id }}-e" @enderror>
                        @error($model)<p id="{{ $id }}-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                    </div>
                @endforeach
                <div>
                    <label for="nc-c-role" class="{{ $label }}">{{ __('companies.fields.contact_role') }}</label>
                    <select id="nc-c-role" wire:model="contact.contact_role" class="{{ $input }}">
                        @foreach ($contactRoles as $role)
                            <option value="{{ $role->value }}">{{ $role->label() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </section>
    </div>

    <div class="fixed inset-x-0 bottom-0 z-20 flex max-w-[900px] gap-2 border-t border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)] sm:static sm:mt-5 sm:justify-end sm:border-0 sm:bg-transparent sm:p-0 sm:shadow-none">
        <a href="{{ route($asSupplier ? 'crm.suppliers' : 'crm.customers') }}" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-10 sm:flex-none sm:text-[13px]">{{ __('crm.offer_editor.cancel') }}</a>
        <button type="button" x-on:click="go()" x-bind:disabled="busy || {{ $duplicate !== null ? 'true' : 'false' }}" @disabled($duplicate !== null) data-action="create-company"
                class="inline-flex min-h-11 flex-[2] cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60 sm:min-h-10 sm:flex-none sm:text-[13px]">
            <span x-text="busy ? @js(__('companies.create.creating')) : @js(__('companies.create.submit'))">{{ __('companies.create.submit') }}</span>
        </button>
    </div>
</div>
