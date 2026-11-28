{{--
    Overview (spec §4.1-§4.8): left = Company details, Addresses, Bank accounts; right = Sales terms, Manager and status,
    Types, Registration, Archive. Two columns from 1100px. Each card edits on its own (Edit → Save / Cancel).
--}}
@php($card = 'overflow-hidden rounded-[14px] border border-line bg-white')
@php($editingCard = 'overflow-hidden rounded-[14px] border border-primary bg-white ring-2 ring-primary/20')
@php($head = 'flex flex-wrap items-start gap-2 border-b border-line px-4 py-3.5 sm:px-4.5')
@php($body = 'px-4 py-4 sm:px-4.5')
@php($btn = 'inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[13px]')
@php($btnPrimary = 'inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-9 sm:text-[13px]')
@php($btnDanger = 'inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 text-[15px] font-semibold text-red-600 hover:bg-bad-bg sm:min-h-9 sm:text-[13px]')
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary aria-[invalid=true]:border-red-400 sm:min-h-9 sm:text-[13px]')
@php($lbl = 'block text-sm font-semibold sm:text-[13px]')
@php($kv = 'grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 text-sm sm:text-[13px]')
@php($savedLine = fn (string $name) => $savedCard === $name && $saved ? '<p class="mb-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2 text-sm text-ok-fg" role="status" data-saved="'.$name.'">'.e($saved).'</p>' : '')
@php($field = function (string $model, string $label, string $type = 'text', bool $required = false) use ($input, $lbl, $errors) {
    $id = 'f-'.str_replace('.', '-', $model);
    $error = $errors->first($model);

    return '<div><label for="'.$id.'" class="'.$lbl.'">'.e($label).($required ? '<span class="text-bad-fg">*</span>' : '').'</label>'
        .'<input id="'.$id.'" type="'.$type.'" wire:model="'.$model.'" class="'.$input.'"'.($error ? ' aria-invalid="true" aria-describedby="'.$id.'-e"' : '').'>'
        .($error ? '<p id="'.$id.'-e" class="mt-1 text-[12.5px] text-bad-fg">'.e($error).'</p>' : '').'</div>';
})

<div class="grid gap-4 min-[1100px]:grid-cols-2 min-[1100px]:items-start">
    <div class="flex flex-col gap-4">
        {{-- Company details --}}
        @php($linked = $company->isLinkedToOneC())
        <section @class([$editing === 'details' ? $editingCard : $card]) aria-labelledby="cd-title" data-details-card>
            <div class="{{ $head }}">
                <div class="min-w-0 flex-1">
                    <h2 id="cd-title" class="text-[15px] font-bold">{{ __('companies.details.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ $linked ? __('companies.details.from_1c', ['date' => $company->updated_at?->translatedFormat('j M, H:i')]) : ($company->is_foreign ? __('companies.details.foreign') : __('companies.flags.waiting_1c')) }}</p>
                </div>
                @if ($can['update'] && $editing !== 'details')
                    <button type="button" wire:click="startEdit('details')" class="{{ $btn }}" data-action="edit-details">{{ __('companies.edit') }}</button>
                @endif
            </div>
            <div class="{{ $body }}">
                {!! $savedLine('details') !!}
                @if ($editing === 'details')
                    <form wire:submit="saveDetails" class="flex flex-col gap-3" novalidate>
                        @unless ($linked)
                            <div class="grid gap-3 sm:grid-cols-2">
                                {!! $field('details.legal_name', __('companies.fields.legal_name'), required: true) !!}
                                {!! $field('details.short_name', __('companies.fields.short_name')) !!}
                                <div>
                                    <span class="{{ $lbl }}">{{ __('companies.fields.stir') }}</span>
                                    <p class="mt-2 font-mono text-sm">{{ $company->tax_id ?? '—' }}</p>
                                    <p class="text-[12.5px] text-ink-soft">{{ __('companies.details.stir_fixed') }}</p>
                                </div>
                                {!! $field('details.vat_code', __('companies.fields.vat_code')) !!}
                                {!! $field('details.phone', __('companies.fields.phone'), 'tel') !!}
                                {!! $field('details.email', __('companies.fields.email'), 'email') !!}
                            </div>
                        @endunless
                        <div>
                            <label for="f-details-notes" class="{{ $lbl }}">{{ __('companies.fields.notes') }}</label>
                            <textarea id="f-details-notes" wire:model="details.notes" rows="3" class="{{ $input }} py-2"></textarea>
                        </div>
                        <div class="flex justify-end gap-2">
                            <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                            <button type="submit" class="{{ $btnPrimary }}" data-action="save-details">{{ __('crm.settings.save') }}</button>
                        </div>
                    </form>
                @else
                    <dl class="{{ $kv }}">
                        @foreach ([
                            'legal_name' => $company->legal_name,
                            'short_name' => $company->short_name,
                            $company->is_foreign ? 'foreign_registration_no' : 'stir' => $company->is_foreign ? $company->country.' · '.$company->foreign_registration_no : $company->tax_id,
                            'vat_code' => $company->vat_code,
                            'phone' => $company->phone ? '+'.$company->phone : null,
                            'email' => $company->email,
                        ] as $key => $value)
                            <dt class="flex items-center gap-1 text-ink-soft">@if ($linked)<x-crm.icon name="lock" :size="12" />@endif{{ __('companies.fields.'.$key) }}</dt>
                            <dd class="min-w-0 break-words">{{ $value ?: '—' }}</dd>
                        @endforeach
                        <dt class="text-ink-soft">{{ __('companies.fields.notes') }}</dt>
                        <dd class="min-w-0 break-words whitespace-pre-line">{{ $company->notes ?: '—' }}</dd>
                    </dl>
                    @if ($linked)
                        <p class="mt-3 text-[12.5px] text-ink-soft" data-change-in-1c>{{ __('companies.details.change_in_1c') }}</p>
                    @endif
                @endif
            </div>
        </section>

        {{-- Addresses --}}
        @php($addresses = $company->addresses()->orderByDesc('is_default')->orderBy('id')->get())
        <section @class([$editing === 'address' ? $editingCard : $card]) aria-labelledby="ad-title" data-addresses-card>
            <div class="{{ $head }}">
                <div class="min-w-0 flex-1">
                    <h2 id="ad-title" class="text-[15px] font-bold">{{ __('companies.addresses.title') }}</h2>
                    @if ($company->is_client)<p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('companies.addresses.hint') }}</p>@endif
                </div>
                @if ($can['update'] && $editing !== 'address')
                    <button type="button" wire:click="startEdit('address')" class="{{ $btn }}" data-action="add-address"><x-crm.icon name="plus" :size="14" /> {{ __('companies.addresses.add') }}</button>
                @endif
            </div>
            {!! $savedLine('address') ? '<div class="px-4 pt-3 sm:px-4.5">'.$savedLine('address').'</div>' : '' !!}
            @if ($editing === 'address')
                <form wire:submit="saveAddress" class="{{ $body }} flex flex-col gap-3 border-b border-line" novalidate>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="f-address-type" class="{{ $lbl }}">{{ __('companies.fields.address_type') }}</label>
                            <select id="f-address-type" wire:model="address.type" class="{{ $input }}">
                                @foreach (\App\Enums\AddressType::cases() as $addressType)
                                    <option value="{{ $addressType->value }}">{{ __('companies.addresses.types.'.$addressType->value) }}</option>
                                @endforeach
                            </select>
                        </div>
                        {!! $field('address.address', __('companies.fields.address'), required: true) !!}
                        {!! $field('address.city', __('companies.fields.city')) !!}
                        {!! $field('address.region', __('companies.fields.region')) !!}
                        {!! $field('address.contact_name', __('companies.fields.contact_name')) !!}
                        {!! $field('address.contact_phone', __('companies.fields.contact_phone'), 'tel') !!}
                    </div>
                    <label class="flex min-h-11 items-center gap-2 text-sm sm:text-[13px]"><input type="checkbox" wire:model="address.is_default" class="size-4 accent-primary"> {{ __('companies.addresses.default') }}</label>
                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                        <button type="submit" class="{{ $btnPrimary }}" data-action="save-address">{{ __('crm.settings.save') }}</button>
                    </div>
                </form>
            @endif
            @if ($addresses->isEmpty())
                <p class="{{ $body }} text-sm text-ink-soft">{{ __('companies.addresses.none') }}</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach ($addresses as $addressRow)
                        <li wire:key="address-{{ $addressRow->id }}" class="flex flex-wrap items-start gap-2 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]">
                            <div class="min-w-0 flex-1">
                                <div class="font-semibold">{{ __('companies.addresses.types.'.$addressRow->type->value) }} @if ($addressRow->is_default)<x-crm.badge tone="ok">{{ __('companies.addresses.default_badge') }}</x-crm.badge>@endif</div>
                                <div class="mt-0.5 break-words">{{ collect([$addressRow->address, $addressRow->city, $addressRow->region])->filter()->implode(', ') }}</div>
                                @if ($addressRow->contact_name)<div class="text-ink-soft">{{ __('companies.addresses.receiver', ['name' => $addressRow->contact_name]) }}@if ($addressRow->contact_phone) · +{{ $addressRow->contact_phone }}@endif</div>@endif
                            </div>
                            @if ($can['update'] && $editing === null)
                                <button type="button" wire:click="startEdit('address', {{ $addressRow->id }})" class="{{ $btn }}">{{ __('companies.edit') }}</button>
                                <button type="button" class="{{ $btn }}" aria-label="{{ __('companies.addresses.remove') }}"
                                        x-on:click="$store.confirm.ask({ title: @js(__('companies.addresses.remove_title')), body: @js($addressRow->address), confirm: @js(__('companies.addresses.remove')), tone: 'danger', action: () => $wire.removeAddress({{ $addressRow->id }}) })"><x-crm.icon name="trash" :size="14" /></button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- Bank accounts (both types; edit admin + finance; masked for sales/operator) --}}
        @include('livewire.crm.clients.partials.bank-accounts')
    </div>

    <div class="flex flex-col gap-4">
        {{-- Sales terms --}}
        @if ($company->is_client && $can['client'])
            @include('livewire.crm.clients.partials.sales-terms')
        @endif

        {{-- Manager and status --}}
        <section class="{{ $card }}" aria-labelledby="ms-title" data-manager-card>
            <div class="{{ $head }}"><h2 id="ms-title" class="text-[15px] font-bold">{{ __('companies.manager.title') }}</h2></div>
            <div class="{{ $body }}">
                {!! $savedLine('manager') !!}
                <dl class="{{ $kv }}">
                    @if ($company->is_client)
                        <dt class="text-ink-soft">{{ __('companies.fields.manager') }}</dt>
                        <dd>@include('livewire.crm.clients.partials.manager-cell', ['company' => $company])</dd>
                    @endif
                    <dt class="text-ink-soft">{{ __('companies.fields.status') }}</dt>
                    <dd>
                        @if ($company->trashed())
                            <x-crm.badge tone="muted">{{ __('companies.flags.archived') }}</x-crm.badge>
                        @elseif ($company->status === \App\Enums\CompanyStatus::Blocked)
                            <x-crm.badge tone="bad">{{ __('companies.flags.blocked') }}</x-crm.badge>
                        @else
                            <x-crm.badge tone="ok">{{ __('companies.status.active') }}</x-crm.badge>
                        @endif
                    </dd>
                </dl>
                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($can['take'])
                        <button type="button" class="{{ $btnPrimary }}" data-action="take"
                                x-on:click="$store.confirm.ask({ title: @js(__('companies.manager.take_title')), body: @js(__('companies.manager.take_body')), confirm: @js(__('companies.manager.take')), tone: 'primary', action: () => $wire.take() })">{{ __('companies.manager.take') }}</button>
                    @endif
                    @if ($can['assign'])
                        <button type="button" class="{{ $btn }}" data-action="change-manager"
                                x-on:click="$store.confirm.ask({ title: @js(__('companies.manager.change_title')), body: @js(__('companies.manager.change_body')), confirm: @js(__('crm.settings.save')), tone: 'primary',
                                    selects: [{ name: 'manager', label: @js(__('companies.fields.manager')), value: @js((string) $company->manager_id), options: {{ \Illuminate\Support\Js::from(collect([['value' => '', 'label' => __('companies.list.unassigned')]])->concat($managers->map(fn ($m) => ['value' => (string) $m->id, 'label' => $m->name]))->values()) }} }],
                                    action: (input) => $wire.assignManager(input.selects.manager) })">{{ __('companies.manager.change') }}</button>
                    @endif
                    @if ($can['block'])
                        @if ($company->status === \App\Enums\CompanyStatus::Blocked)
                            <button type="button" class="{{ $btn }}" data-action="unblock"
                                    x-on:click="$store.confirm.ask({ title: @js(__('companies.status.unblock_title')), body: @js(__('companies.status.unblock_body')), confirm: @js(__('companies.status.unblock')), tone: 'primary', reason: 'required', reasonLabel: @js(__('companies.status.comment')), action: (input) => $wire.unblock(input.reason) })">{{ __('companies.status.unblock') }}</button>
                        @else
                            <button type="button" class="{{ $btnDanger }}" data-action="block"
                                    x-on:click="$store.confirm.ask({ title: @js(__('companies.status.block_title', ['name' => $company->displayName()])), body: @js(__('companies.status.block_body')), confirm: @js(__('companies.status.block')), tone: 'danger', reason: 'required', reasonLabel: @js(__('companies.status.reason')), action: (input) => $wire.block(input.reason) })"><x-crm.icon name="ban" :size="14" /> {{ __('companies.status.block') }}</button>
                        @endif
                    @endif
                </div>
            </div>
        </section>

        {{-- Types (built card, kept data-* hooks) --}}
        <section class="{{ $card }}" aria-labelledby="types-card-title" data-types-card>
            <div class="{{ $head }}">
                <div class="min-w-0 flex-1">
                    <h2 id="types-card-title" class="text-[15px] font-bold">{{ __('crm.company_card.types_title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('crm.company_card.types_hint') }}</p>
                </div>
            </div>
            <div class="{{ $body }}">
                <p class="sr-only" role="status">{{ $typesSaved }}</p>
                @if ($typesSaved)
                    <div class="mb-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg" aria-hidden="true" data-types-saved>{{ $typesSaved }}</div>
                @endif
                @if ($can['update'])
                    <form wire:submit="saveTypes" class="flex flex-col gap-2" novalidate>
                        <fieldset @error('types') aria-describedby="types-error" @enderror>
                            <legend class="sr-only">{{ __('crm.company_card.types_title') }}</legend>
                            <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                                @foreach (\App\Enums\CompanyType::general() as $companyType)
                                    @php($locked = $companyType === \App\Enums\CompanyType::Buyer && ! $can['buyerType'])
                                    <label wire:key="company-type-{{ $companyType->value }}" @class(['flex min-h-11 items-center gap-3 rounded-[11px] border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-light', 'cursor-pointer' => ! $locked, 'opacity-60' => $locked])>
                                        <input type="checkbox" wire:model="types.{{ $companyType->value }}" class="size-4 accent-primary" data-company-type="{{ $companyType->value }}" @disabled($locked)>
                                        <span class="font-semibold">{{ $companyType->label() }}@if ($locked)<span class="block text-[12px] font-normal text-ink-soft">{{ __('companies.types.buyer_needs_customers_manage') }}</span>@endif</span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        @error('types')<p id="types-error" class="text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                        <div><button type="submit" wire:loading.attr="disabled" data-action="save-types" class="{{ $btnPrimary }}">{{ __('crm.company_card.save_types') }}</button></div>
                    </form>
                @else
                    <div class="flex flex-wrap gap-1.5" data-company-types>
                        @forelse ($company->types() as $companyType)
                            <x-crm.badge tone="info">{{ $companyType->label() }}</x-crm.badge>
                        @empty
                            <span class="text-sm text-ink-soft">—</span>
                        @endforelse
                    </div>
                @endif
            </div>
        </section>

        {{-- S12b G2 / spec §3.6: the investor flag, only for investments.view; set / clear with investments.manage. --}}
        @if ($can['seeInvestor'])
            <section class="{{ $card }}" data-investor-card>
                <div class="{{ $body }} flex flex-wrap items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <b>{{ __('investments.investor') }}</b>
                        <p class="text-[13px] text-ink-soft">{{ __('investments_ui.company.hint') }}</p>
                    </div>
                    @if ($company->is_investor)<x-crm.badge tone="investment">{{ __('investments.investor') }}</x-crm.badge>@endif
                    @if ($can['setInvestor'])
                        <button type="button" class="{{ $company->is_investor ? $btnDanger : $btnPrimary }}" data-action="{{ $company->is_investor ? 'clear-investor' : 'set-investor' }}"
                                x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from($company->is_investor ? __('investments_ui.company.clear') : __('investments_ui.company.set')) }}, body: {{ \Illuminate\Support\Js::from(__('investments_ui.company.confirm_body')) }}, confirm: {{ \Illuminate\Support\Js::from($company->is_investor ? __('investments_ui.company.clear') : __('investments_ui.company.set')) }}, tone: {{ \Illuminate\Support\Js::from($company->is_investor ? 'danger' : 'primary') }}, action: () => $wire.setInvestor({{ $company->is_investor ? 'false' : 'true' }}) })">{{ $company->is_investor ? __('investments_ui.company.clear') : __('investments_ui.company.set') }}</button>
                    @endif
                </div>
            </section>
        @endif

        @include('livewire.crm.clients.partials.registration-card')

        {{-- Archive / restore (admin) --}}
        @if ($can['archive'])
            @php($open = $this->openDocuments)
            @php($openTotal = array_sum($open))
            <section class="{{ $card }}" data-archive-card>
                <div class="{{ $body }} flex flex-wrap items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <b>{{ __('companies.archive.title') }}</b>
                        <p class="text-[13px] text-ink-soft">{{ __('companies.archive.hint') }}</p>
                    </div>
                    @if ($openTotal > 0)
                        <button type="button" class="{{ $btnDanger }}" data-action="archive"
                                x-on:click="$store.confirm.ask({ title: @js(__('companies.archive.refused_title')), body: @js(__('companies.archive.refused')), confirm: @js(__('companies.archive.ok')), tone: 'primary',
                                    summary: {{ \Illuminate\Support\Js::from(collect($open)->filter()->map(fn ($n, $k) => [__('companies.archive.open.'.$k), $k === 'credit' ? \App\Services\Documents\OfferDocument::money(\App\Services\Payments\CreditPosition::credit($company->id)).' '.__('crm.documents.currency') : (string) $n])->values()) }}, action: () => true })"><x-crm.icon name="archive" :size="14" /> {{ __('companies.archive.button') }}</button>
                    @else
                        <button type="button" class="{{ $btnDanger }}" data-action="archive"
                                x-on:click="$store.confirm.ask({ title: @js(__('companies.archive.confirm_title', ['name' => $company->displayName()])), body: @js(__('companies.archive.confirm_body')), confirm: @js(__('companies.archive.button')), tone: 'danger', reason: 'required', reasonLabel: @js(__('companies.status.reason')), action: (input) => $wire.archive(input.reason) })"><x-crm.icon name="archive" :size="14" /> {{ __('companies.archive.button') }}</button>
                    @endif
                </div>
            </section>
        @elseif ($can['restore'])
            <section class="{{ $card }}" data-restore-card>
                <div class="{{ $body }} flex flex-wrap items-center gap-3">
                    <div class="min-w-0 flex-1"><b>{{ __('companies.flags.archived') }}</b><p class="text-[13px] text-ink-soft">{{ __('companies.archive.restore_body') }}</p></div>
                    <button type="button" class="{{ $btnPrimary }}" data-action="restore"
                            x-on:click="$store.confirm.ask({ title: @js(__('companies.archive.restore_title')), body: @js(__('companies.archive.restore_body')), confirm: @js(__('companies.archive.restore')), tone: 'primary', action: () => $wire.restoreCompany() })">{{ __('companies.archive.restore') }}</button>
                </div>
            </section>
        @endif

        {{-- S15 D24 / D25: tasks linked to the company itself (no roll-up from its documents). --}}
        @include('livewire.crm.tasks.partials.mount', ['record' => $company, 'mode' => 'card'])
    </div>
</div>
