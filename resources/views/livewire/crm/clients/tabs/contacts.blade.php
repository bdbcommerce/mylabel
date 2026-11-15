{{--
    Contacts (spec §5): active contacts (role, position, phone with a Telegram mark, email, default, primary company,
    "Can't order"), Add contact (phone first; a known person is linked, never duplicated; staff refused), Edit person,
    Make default / Make primary / Detach (one link; a default contact asks for the new default), Waiting for approval
    (Mini App joins, read-only), then the Telegram contacts card (built).
--}}
@php($card = 'overflow-hidden rounded-[14px] border border-line bg-white')
@php($btn = 'inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[13px]')
@php($btnPrimary = 'inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]')
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary aria-[invalid=true]:border-red-400 disabled:bg-muted-bg sm:min-h-9 sm:text-[13px]')
@php($lbl = 'block text-sm font-semibold sm:text-[13px]')
@php($rows = $this->contacts)
@php($active = $rows->filter(fn ($row) => $row['link']->status === \App\Enums\ContactStatus::Active))
@php($pending = $rows->filter(fn ($row) => $row['link']->status === \App\Enums\ContactStatus::Pending))
@php($input_ = function (string $model, string $label, string $type = 'text', bool $required = false, bool $disabled = false, ?string $hint = null) use ($input, $lbl, $errors) {
    $id = 'f-'.str_replace('.', '-', $model);
    $error = $errors->first($model);

    return '<div><label for="'.$id.'" class="'.$lbl.'">'.e($label).($required ? '<span class="text-bad-fg">*</span>' : '').'</label>'
        .'<input id="'.$id.'" type="'.$type.'" wire:model'.($model === 'contact.phone' || $model === 'contact.email' ? '.live.debounce.400ms' : '').'="'.$model.'" class="'.$input.'"'.($type === 'tel' ? ' placeholder="+998"' : '').($disabled ? ' disabled' : '').($error ? ' aria-invalid="true" aria-describedby="'.$id.'-e"' : '').'>'
        .($hint ? '<p class="mt-1 text-[12.5px] text-ink-soft">'.e($hint).'</p>' : '')
        .($error ? '<p id="'.$id.'-e" class="mt-1 text-[12.5px] text-bad-fg">'.e($error).'</p>' : '').'</div>';
})
@php($roleSelect = fn (string $model) => '<div><label for="f-'.str_replace('.', '-', $model).'" class="'.$lbl.'">'.e(__('companies.fields.contact_role')).'<span class="text-bad-fg">*</span></label><select id="f-'.str_replace('.', '-', $model).'" wire:model="'.$model.'" class="'.$input.'">'.collect(\App\Enums\ContactRole::cases())->map(fn ($role) => '<option value="'.$role->value.'">'.e($role->label()).'</option>')->implode('').'</select></div>')

<div class="flex flex-col gap-4">
    <section class="{{ $card }}" aria-labelledby="ct-title" data-contacts-card>
        <div class="flex flex-wrap items-start gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
            <div class="min-w-0 flex-1">
                <h2 id="ct-title" class="text-[15px] font-bold">{{ __('companies.contacts.title') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('companies.contacts.hint') }}</p>
            </div>
            @if ($can['update'] && $editing === null)
                <button type="button" wire:click="startEdit('contact')" class="{{ $btnPrimary }}" data-action="add-contact"><x-crm.icon name="plus" :size="14" /> {{ __('companies.contacts.add') }}</button>
            @endif
        </div>

        @if ($savedCard === 'contacts' && $saved)
            <p class="mx-4 mt-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2 text-sm text-ok-fg sm:mx-4.5" role="status" data-saved="contacts">{{ $saved }}</p>
        @endif

        @if ($editing === 'contact')
            @php($lookup = $this->contactLookup)
            @php($state = $lookup['state'] ?? 'new')
            <form wire:submit="addContact" class="flex flex-col gap-3 border-b border-line bg-canvas px-4 py-4 sm:px-4.5" novalidate data-add-contact>
                <h3 class="text-sm font-bold">{{ __('companies.contacts.add') }}</h3>
                <div class="grid gap-3 sm:grid-cols-2">
                    {!! $input_('contact.phone', __('companies.fields.phone'), 'tel', true) !!}
                    {!! $input_('contact.email', __('companies.fields.email'), 'email') !!}
                </div>
                @if ($state === 'staff')
                    <div class="rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-sm text-bad-fg" role="alert" data-lookup="staff">{{ __('companies.contacts.errors.staff') }}</div>
                @elseif ($state === 'here')
                    <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-sm text-warn-fg" role="alert" data-lookup="here">{{ __('companies.contacts.errors.already_here') }} <a href="#contact-{{ $lookup['user']->id }}" class="font-semibold underline">{{ $lookup['user']->name }}</a></div>
                @elseif ($state === 'person')
                    @php($existing = $lookup['user'])
                    <div class="rounded-[11px] border border-line bg-white px-3 py-2 text-sm" role="status" data-lookup="person">
                        <b>{{ __('companies.contacts.exists_title') }}</b>
                        <div>{{ $existing->name }} · +{{ $existing->phone }}</div>
                        @php($theirs = $existing->companyLinks()->with('company:id,legal_name,short_name')->get())
                        @if ($theirs->isNotEmpty())
                            <div class="text-ink-soft">{{ __('companies.contacts.also_contact_of', ['companies' => $theirs->map(fn ($l) => $l->company?->displayName().($l->is_primary ? ' ('.__('companies.contacts.primary_short').')' : ''))->filter()->implode(', ')]) }}</div>
                        @endif
                    </div>
                @endif
                @if ($state === 'new')
                    <div class="grid gap-3 sm:grid-cols-2">
                        {!! $input_('contact.name', __('companies.fields.name'), 'text', true) !!}
                        {!! $input_('contact.work_phone', __('companies.fields.work_phone'), 'tel') !!}
                    </div>
                @endif
                @if (in_array($state, ['new', 'person'], true))
                    <div class="grid gap-3 sm:grid-cols-2">
                        {!! $roleSelect('contact.contact_role') !!}
                        {!! $input_('contact.position', __('companies.fields.position')) !!}
                    </div>
                    <label class="flex min-h-11 items-center gap-2 text-sm sm:text-[13px]"><input type="checkbox" wire:model="contact.can_order" class="size-4 accent-primary"> {{ __('companies.contacts.can_order') }}</label>
                @endif
                <div class="flex justify-end gap-2">
                    <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                    <button type="submit" class="{{ $btnPrimary }}" @disabled(in_array($state, ['staff', 'here'], true)) data-action="save-contact">{{ $state === 'person' ? __('companies.contacts.link') : __('crm.settings.save') }}</button>
                </div>
            </form>
        @endif

        @if ($active->isEmpty())
            <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5" data-contacts-empty>{{ __('companies.contacts.empty') }}</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($active as $row)
                    @php($user = $row['user'])
                    @php($link = $row['link'])
                    @php($isDefault = (int) $company->default_contact_user_id === $user->id)
                    <li id="contact-{{ $user->id }}" wire:key="contact-{{ $user->id }}" class="px-4 py-3 text-sm target:bg-primary-light sm:px-4.5 sm:text-[13px]" data-contact="{{ $user->id }}">
                        @if ($editing === 'person' && $editingId === $user->id)
                            <form wire:submit="savePerson" class="flex flex-col gap-3" novalidate data-edit-person>
                                <h3 class="text-sm font-bold">{{ __('companies.contacts.person') }}</h3>
                                @if ($row['others'])
                                    <p class="rounded-lg bg-info-bg px-3 py-2 text-[13px] text-info-fg">{{ __('companies.contacts.also_contact_of_edit', ['companies' => implode(', ', $row['others'])]) }}</p>
                                @endif
                                <div class="grid gap-3 sm:grid-cols-2">
                                    {!! $input_('person.name', __('companies.fields.name'), 'text', true) !!}
                                    {!! $input_('person.phone', __('companies.fields.phone'), 'tel', false, $user->phone_verified_at !== null, $user->phone_verified_at !== null ? __('companies.contacts.verified_phone') : null) !!}
                                    {!! $input_('person.email', __('companies.fields.email'), 'email') !!}
                                    {!! $input_('person.work_phone', __('companies.fields.work_phone'), 'tel') !!}
                                </div>
                                <h3 class="text-sm font-bold">{{ __('companies.contacts.at_company', ['name' => $company->displayName()]) }}</h3>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    {!! $roleSelect('person.contact_role') !!}
                                    {!! $input_('person.position', __('companies.fields.position')) !!}
                                </div>
                                <label class="flex min-h-11 items-center gap-2"><input type="checkbox" wire:model="person.can_order" class="size-4 accent-primary"> {{ __('companies.contacts.can_order') }}</label>
                                <div class="flex justify-end gap-2">
                                    <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                                    <button type="submit" class="{{ $btnPrimary }}" data-action="save-person">{{ __('crm.settings.save') }}</button>
                                </div>
                            </form>
                        @else
                            <div class="flex flex-wrap items-start gap-3">
                                <span class="flex size-9 flex-none items-center justify-center rounded-full bg-primary-light text-[13px] font-bold text-primary-dark" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <b>{{ $user->name }}</b>
                                        @if ($link->contact_role)<x-crm.badge tone="info">{{ $link->contact_role->label() }}</x-crm.badge>@endif
                                        @if ($isDefault)<x-crm.badge tone="ok" data-default-contact>{{ __('companies.contacts.default') }}</x-crm.badge>@endif
                                        @if (! $link->can_order)<x-crm.badge tone="muted">{{ __('companies.contacts.cant_order') }}</x-crm.badge>@endif
                                    </div>
                                    <div class="mt-0.5 text-ink-soft">
                                        {{ collect([$link->position, $user->phone ? '+'.$user->phone.($user->phone_verified_at ? ' ✓ Telegram' : '') : null, $user->email])->filter()->implode(' · ') }}
                                    </div>
                                    <div class="mt-0.5 text-[12.5px] text-ink-soft" data-primary>{{ $link->is_primary ? __('companies.contacts.primary_here') : __('companies.contacts.primary_at', ['name' => $row['primaryElsewhere'] ?? '—']) }}</div>
                                </div>
                                @if ($can['update'] && $editing === null)
                                    @php($addressed = app(\App\Services\Companies\CompanyContacts::class)->addressedDocuments($company, $user))
                                    @php($otherContacts = $active->filter(fn ($r) => $r['user']->id !== $user->id)->map(fn ($r) => ['value' => (string) $r['user']->id, 'label' => $r['user']->name])->values())
                                    @php($detachDialog = [
                                        'title' => __('companies.contacts.detach_title', ['name' => $user->name]),
                                        'body' => collect([__('companies.contacts.detach_body'), ($addressed['offers'] + $addressed['orders']) > 0 ? __('companies.contacts.detach_addressed', ['offers' => $addressed['offers'], 'orders' => $addressed['orders'], 'name' => $user->name]) : null, $isDefault && $otherContacts->isEmpty() ? __('companies.contacts.no_default_left') : null])->filter()->implode(' '),
                                        'confirm' => __('companies.contacts.detach'),
                                        'tone' => 'danger',
                                        'selects' => $isDefault && $otherContacts->isNotEmpty() ? [['name' => 'newDefault', 'label' => __('companies.contacts.new_default'), 'value' => $otherContacts->first()['value'], 'options' => $otherContacts->all()]] : [],
                                    ])
                                    <div class="flex items-center gap-1.5">
                                        <button type="button" wire:click="startEdit('person', {{ $user->id }})" class="{{ $btn }}" data-action="edit-person">{{ __('companies.edit') }}</button>
                                        {{-- The rest in the row's ⋮ menu (spec §5, S8 QA L7). --}}
                                        <x-crm.row-menu :label="__('companies.contacts.more', ['name' => $user->name])" data-contact-menu>
                                            @unless ($isDefault)
                                                <x-crm.row-menu-item data-action="make-default" x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('companies.contacts.make_default_title', ['name' => $user->name])) }}, body: {{ \Illuminate\Support\Js::from(__('companies.contacts.make_default_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('companies.contacts.make_default')) }}, tone: 'primary', action: () => $wire.makeDefaultContact({{ $user->id }}) })">{{ __('companies.contacts.make_default') }}</x-crm.row-menu-item>
                                            @endunless
                                            @unless ($link->is_primary)
                                                <x-crm.row-menu-item data-action="make-primary" wire:click="makePrimaryCompany({{ $user->id }})">{{ __('companies.contacts.make_primary') }}</x-crm.row-menu-item>
                                            @endunless
                                            @if ($conversationFor = ($this->telegramContacts->firstWhere('account.user_id', $user->id)['conversation'] ?? null))
                                                @can('telegram-conversations.view')
                                                    <a href="{{ route('crm.telegram.show', $conversationFor) }}" role="menuitem" tabindex="-1" class="flex min-h-11 w-full items-center px-3 text-[15px] hover:bg-muted-bg focus:bg-muted-bg focus:outline-none sm:min-h-9 sm:text-[13px]">{{ __('companies.contacts.open_conversation') }}</a>
                                                @endcan
                                            @endif
                                            <x-crm.row-menu-item danger data-action="detach"
                                                x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($detachDialog) }}, { action: (input) => $wire.detachContact({{ $user->id }}, (input.selects || {}).newDefault || null) }))">{{ __('companies.contacts.detach') }}</x-crm.row-menu-item>
                                        </x-crm.row-menu>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($pending->isNotEmpty())
            <div class="border-t border-line" data-pending-contacts>
                <h3 class="px-4 pt-3 pb-1 text-sm font-bold sm:px-4.5">{{ __('companies.flags.pending') }}</h3>
                <ul class="divide-y divide-line">
                    @foreach ($pending as $row)
                        <li wire:key="pending-{{ $row['user']->id }}" class="flex flex-wrap items-center gap-2 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]">
                            <span class="min-w-0 flex-1"><b>{{ $row['user']->name }}</b> <span class="text-ink-soft">{{ $row['user']->phone ? '+'.$row['user']->phone : '' }}</span></span>
                            <x-crm.badge tone="warn">{{ __('crm.company_card.contact_status.pending') }}</x-crm.badge>
                            @can('registrations.view')
                                @php($pendingRegistration = \App\Models\CompanyRegistration::pending()->where('company_id', $company->id)->where('user_id', $row['user']->id)->latest('id')->first())
                                <a href="{{ route('crm.registrations', array_filter(['registration' => $pendingRegistration?->id])) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0" data-open-registration>{{ __('crm.company_card.open_registration') }}</a>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    @include('livewire.crm.clients.partials.telegram-contacts')
</div>
