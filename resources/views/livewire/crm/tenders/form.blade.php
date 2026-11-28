{{--
    New tender / edit (S15 spec screen 3, D6): one page. Client combobox (active clients, 3 characters, ≤ 20), locked
    once an offer is linked; platform free text + datalist (D7); deadline date + time (Tashkent; a past one warns with
    role=status, never blocks); expected amount in whole sums. A final tender edits only the portal contract no. and the
    notes (the rest as text). Error summary (role=alert, takes focus) + inline errors. Unsaved guard; Ctrl/⌘+S saves.
--}}
@php($fieldIds = ['companyId' => 'tn-client', 'title' => 'tn-title', 'platform' => 'tn-platform', 'externalRef' => 'tn-lot', 'deadlineDate' => 'tn-deadline', 'deadlineTime' => 'tn-time', 'amount' => 'tn-amount', 'portalContractRef' => 'tn-portal', 'notes' => 'tn-notes'])
@php($formErrors = collect(\App\Livewire\Crm\Tenders\Form::FIELDS)->filter(fn ($field) => $errors->has($field))->values())
@php($input = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($label = 'mb-1 block text-sm font-semibold sm:text-[13px]')
@php($hint = 'mt-1 text-[12.5px] text-ink-soft')
@php($error = 'mt-1 text-[12.5px] font-semibold text-bad-fg')
@php($readonly = 'py-1.5 text-sm break-words sm:text-[13px]')
@php($invalid = fn (string $field) => $errors->has($field) ? 'aria-invalid=true' : '')
@php($company = $this->company)
@php($V = \App\Services\Tenders\TenderView::class)
<div class="pb-24 sm:pb-0" data-guard-scope
     x-on:keydown.ctrl.s.window.prevent="$wire.save()" x-on:keydown.meta.s.window.prevent="$wire.save()">
    <x-crm.unsaved-guard :dirty="$this->isDirty()" track-input
                         :title="$tender ? __('tenders_ui.form.guard_title') : __('tenders_ui.form.guard_new_title')"
                         :body="$tender ? __('tenders_ui.form.guard_body') : __('tenders_ui.form.guard_new_body')"
                         :confirm="__('crm.offer_editor.discard')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.tenders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.tenders') }}</a>
        <span aria-hidden="true">/</span>
        @if ($tender)
            <a href="{{ route('crm.tenders.show', $tender) }}" @class(['inline-flex min-h-11 items-center hover:underline sm:min-h-0', 'font-mono' => filled($tender->external_ref)])>{{ $tender->key() }}</a>
            <span aria-hidden="true">/</span>
        @endif
    </nav>
    <h1 class="mb-4 text-[22px] font-bold">
        @if (! $tender) {{ __('tenders_ui.form.title_new') }} @elseif ($final) {{ __('tenders_ui.form.title_final', ['status' => $tender->status->label()]) }} @else {{ __('tenders_ui.form.title_edit') }} @endif
    </h1>

    <div class="flex max-w-[880px] flex-col gap-4">
        @error('transition')
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
        @enderror

        @if ($formErrors->isNotEmpty())
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg outline-none" role="alert" tabindex="-1"
                 x-init="$nextTick(() => $el.focus())" data-error-summary wire:key="tender-errors-{{ $formErrors->implode('-') }}">
                <p class="font-semibold">{{ trans_choice('tenders_ui.form.error_summary', $formErrors->count(), ['n' => $formErrors->count()]) }}</p>
                <ul class="mt-1 list-disc pl-5">
                    @foreach ($formErrors as $field)
                        <li wire:key="tender-error-{{ $field }}"><a href="#{{ $fieldIds[$field] }}" class="inline-flex min-h-11 items-center underline sm:min-h-0" x-on:click.prevent="document.getElementById(@js($fieldIds[$field]))?.focus()">{{ $errors->first($field) }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($final)
            <div class="rounded-[11px] border border-line bg-canvas px-4 py-3 text-sm text-ink-soft" data-final-notice>{{ __('tenders_ui.form.final_notice') }}</div>
        @endif

        <section class="rounded-[14px] border border-line bg-white px-4 py-5 sm:px-6">
            <div class="flex flex-col gap-4">
                {{-- Client --}}
                <div data-field="client">
                    @if ($company)
                        <div class="{{ $label }}">{{ __('tenders_ui.fields.client') }} @if ($clientEditable)<span class="text-bad-fg" aria-hidden="true">*</span>@endif</div>
                        <div class="flex flex-wrap items-center gap-2 rounded-[11px] border border-line bg-canvas px-3 py-2.5" data-client-summary>
                            <span class="min-w-0 flex-1"><b class="break-words">{{ $company->displayName() }}</b>@if ($company->tax_id)<span class="text-ink-soft"> · {{ __('tenders_ui.list.stir', ['tin' => $company->tax_id]) }}</span>@endif</span>
                            @if ($clientEditable)
                                <button type="button" id="tn-client" wire:click="changeClient" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[12.5px]">{{ __('tenders_ui.form.client_change') }}</button>
                            @else
                                <x-crm.icon name="lock" :size="14" class="text-ink-soft" />
                            @endif
                        </div>
                        @if (! $clientEditable && ! $final)
                            <p class="{{ $hint }}" data-client-locked>{{ $tender?->offer_id !== null ? __('tenders_ui.form.client_locked') : __('tenders_ui.form.client_locked_status') }}</p>
                        @endif
                        @error('companyId')<p id="tn-client-error" class="{{ $error }}">{{ $message }}</p>@enderror
                    @else
                        @php($clients = $this->clients)
                        <label for="tn-client" class="{{ $label }}">{{ __('tenders_ui.fields.client') }} <span class="text-bad-fg" aria-hidden="true">*</span></label>
                        <div x-data="{ active: -1, options() { return [...$el.querySelectorAll('[role=option]')]; },
                                       move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: 'nearest' }); },
                                       pick() { const o = this.options(); if (this.active >= 0 && o[this.active]) { o[this.active].click(); return true; } return false; } }" data-guard-ignore>
                            <input id="tn-client" type="search" role="combobox" autocomplete="off" wire:model.live.debounce.300ms="clientSearch"
                                   aria-autocomplete="list" @if (\App\Services\Search\SearchTerm::isLongEnough($clientSearch)) aria-controls="tn-client-results" @endif aria-expanded="{{ $clients->isNotEmpty() ? 'true' : 'false' }}"
                                   x-bind:aria-activedescendant="active >= 0 ? 'tn-client-option-' + active : null"
                                   aria-describedby="tn-client-hint @error('companyId') tn-client-error @enderror" {{ $invalid('companyId') }}
                                   placeholder="{{ __('tenders_ui.form.client_search') }}"
                                   x-on:input="active = -1; document.getElementById('tn-client-results')?.setAttribute('data-stale', '')"
                                   x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                                   x-on:keydown.enter="if (pick()) { $event.preventDefault(); }"
                                   x-on:keydown.escape="if ($el.value !== '') { $event.preventDefault(); $wire.set('clientSearch', ''); }"
                                   class="{{ $input }}">
                            <p id="tn-client-hint" class="{{ $hint }}">{{ __('tenders_ui.form.client_hint') }}</p>
                            @error('companyId')<p id="tn-client-error" class="{{ $error }}">{{ $message }}</p>@enderror
                            <p class="sr-only" role="status" aria-live="polite">{{ \App\Services\Search\SearchTerm::isLongEnough($clientSearch) ? ($clients->isNotEmpty() ? __('tenders_ui.form.client_found', ['n' => $clients->count()]) : __('tenders_ui.form.client_none')) : '' }}</p>
                            @if (\App\Services\Search\SearchTerm::isLongEnough($clientSearch))
                                <ul id="tn-client-results" role="listbox" aria-label="{{ __('tenders_ui.fields.client') }}" wire:loading.attr="data-stale" wire:target="clientSearch"
                                    class="mt-2 max-h-72 divide-y divide-line overflow-y-auto rounded-[9px] border border-line transition-opacity data-stale:pointer-events-none data-stale:opacity-40" data-client-results>
                                    @forelse ($clients as $client)
                                        <li id="tn-client-option-{{ $loop->index }}" role="option" aria-selected="false" x-bind:aria-selected="(active === {{ $loop->index }}).toString()" wire:key="tn-client-{{ $client->id }}" wire:click="selectClient({{ $client->id }})"
                                            x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                            class="flex min-h-11 cursor-pointer flex-col justify-center px-3 py-2 hover:bg-muted-bg">
                                            <span class="font-semibold break-words">{{ $client->displayName() }}</span>
                                            <span class="text-[12.5px] text-ink-soft">{{ $client->tax_id ?? '—' }}@if ($client->manager) · {{ $client->manager->name }}@endif</span>
                                        </li>
                                    @empty
                                        <li class="px-3 py-3 text-ink-soft">{{ __('tenders_ui.form.client_none') }}</li>
                                    @endforelse
                                </ul>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <{{ $final ? 'span' : 'label' }} @unless ($final) for="tn-title" @endunless class="{{ $label }}">{{ __('tenders_ui.fields.title') }} @unless ($final)<span class="text-bad-fg" aria-hidden="true">*</span>@endunless</{{ $final ? 'span' : 'label' }}>
                        @if ($final)
                            <p class="{{ $readonly }}" id="tn-title">{{ $title }}</p>
                        @else
                            <input id="tn-title" type="text" wire:model="title" maxlength="255" class="{{ $input }}" aria-required="true" {{ $invalid('title') }} @error('title') aria-describedby="tn-title-error" @enderror>
                            @error('title')<p id="tn-title-error" class="{{ $error }}">{{ $message }}</p>@enderror
                        @endif
                    </div>
                    <div>
                        <{{ $final ? 'span' : 'label' }} @unless ($final) for="tn-platform" @endunless class="{{ $label }}">{{ __('tenders_ui.fields.platform') }}</{{ $final ? 'span' : 'label' }}>
                        @if ($final)
                            <p class="{{ $readonly }}" id="tn-platform">{{ $platform ?: '—' }}</p>
                        @else
                            <input id="tn-platform" type="text" wire:model="platform" list="tn-platforms" maxlength="255" class="{{ $input }}" aria-describedby="tn-platform-hint @error('platform') tn-platform-error @enderror" {{ $invalid('platform') }}>
                            <datalist id="tn-platforms">
                                @foreach ($this->platforms as $option)<option value="{{ $option }}"></option>@endforeach
                            </datalist>
                            <p id="tn-platform-hint" class="{{ $hint }}">{{ __('tenders_ui.form.platform_hint') }}</p>
                            @error('platform')<p id="tn-platform-error" class="{{ $error }}">{{ $message }}</p>@enderror
                        @endif
                    </div>
                    <div>
                        <{{ $final ? 'span' : 'label' }} @unless ($final) for="tn-lot" @endunless class="{{ $label }}">{{ __('tenders_ui.fields.lot') }}</{{ $final ? 'span' : 'label' }}>
                        @if ($final)
                            <p class="{{ $readonly }} font-mono" id="tn-lot">{{ $externalRef ?: '—' }}</p>
                        @else
                            <input id="tn-lot" type="text" wire:model="externalRef" maxlength="64" class="{{ $input }} font-mono" aria-describedby="tn-lot-hint @error('externalRef') tn-lot-error @enderror" {{ $invalid('externalRef') }}>
                            <p id="tn-lot-hint" class="{{ $hint }}">{{ __('tenders_ui.form.lot_hint') }}</p>
                            @error('externalRef')<p id="tn-lot-error" class="{{ $error }}">{{ $message }}</p>@enderror
                        @endif
                    </div>
                    <div>
                        <{{ $final ? 'span' : 'label' }} @unless ($final) for="tn-deadline" @endunless class="{{ $label }}">{{ __('tenders_ui.fields.deadline') }} @unless ($final)<span class="text-bad-fg" aria-hidden="true">*</span>@endunless</{{ $final ? 'span' : 'label' }}>
                        @if ($final)
                            <p class="{{ $readonly }}" id="tn-deadline">{{ $V::moment($tender->deadline_at) }}</p>
                        @else
                            <div class="flex gap-2">
                                <input id="tn-deadline" type="date" wire:model.live.blur="deadlineDate" class="{{ $input }}" aria-required="true" aria-describedby="tn-deadline-hint @error('deadlineDate') tn-deadline-error @enderror" {{ $invalid('deadlineDate') }}>
                                <label for="tn-time" class="sr-only">{{ __('tenders_ui.fields.time') }}</label>
                                <input id="tn-time" type="time" wire:model.live.blur="deadlineTime" class="{{ $input }} max-w-[8.5rem]" aria-required="true" @error('deadlineTime') aria-describedby="tn-time-error" @enderror {{ $invalid('deadlineTime') }}>
                            </div>
                            <p id="tn-deadline-hint" class="{{ $hint }}">{{ $tender ? __('tenders_ui.form.deadline_edit_hint') : __('tenders_ui.form.deadline_hint') }}</p>
                            @if ($past = $this->pastDeadline)
                                <p class="mt-2 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" role="status" data-deadline-past>{{ __('tenders_ui.form.deadline_past', ['date' => $V::moment($past)]) }}</p>
                            @endif
                            @error('deadlineDate')<p id="tn-deadline-error" class="{{ $error }}">{{ $message }}</p>@enderror
                            @error('deadlineTime')<p id="tn-time-error" class="{{ $error }}">{{ $message }}</p>@enderror
                        @endif
                    </div>
                    <div>
                        <{{ $final ? 'span' : 'label' }} @unless ($final) for="tn-amount" @endunless class="{{ $label }}">{{ __('tenders_ui.fields.amount') }}</{{ $final ? 'span' : 'label' }}>
                        @if ($final)
                            <p class="{{ $readonly }}" id="tn-amount">@if ($tender->amount !== null)<x-crm.money :amount="$tender->amount" />@else — @endif</p>
                        @else
                            <input id="tn-amount" type="text" inputmode="numeric" wire:model="amount" maxlength="20" class="{{ $input }} tabular-nums" aria-describedby="tn-amount-hint @error('amount') tn-amount-error @enderror" {{ $invalid('amount') }}>
                            <p id="tn-amount-hint" class="{{ $hint }}">{{ __('tenders_ui.form.amount_hint') }}</p>
                            @error('amount')<p id="tn-amount-error" class="{{ $error }}">{{ $message }}</p>@enderror
                        @endif
                    </div>
                    @if ($tender)
                        <div>
                            <label for="tn-portal" class="{{ $label }}">{{ __('tenders_ui.fields.portal_ref') }}</label>
                            <input id="tn-portal" type="text" wire:model="portalContractRef" maxlength="64" placeholder="{{ __('tenders_ui.form.portal_ref_placeholder') }}" class="{{ $input }} font-mono" aria-describedby="tn-portal-hint @error('portalContractRef') tn-portal-error @enderror" {{ $invalid('portalContractRef') }}>
                            <p id="tn-portal-hint" class="{{ $hint }}">{{ __('tenders_ui.form.portal_ref_hint') }}</p>
                            @error('portalContractRef')<p id="tn-portal-error" class="{{ $error }}">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    <div class="sm:col-span-2">
                        <label for="tn-notes" class="{{ $label }}">{{ __('tenders_ui.fields.notes') }}</label>
                        <textarea id="tn-notes" rows="3" wire:model="notes" maxlength="5000" aria-describedby="tn-notes-hint @error('notes') tn-notes-error @enderror" {{ $invalid('notes') }}
                                  class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]"></textarea>
                        <p id="tn-notes-hint" class="{{ $hint }}">{{ __('tenders_ui.form.notes_hint') }}</p>
                        @error('notes')<p id="tn-notes-error" class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3 border-t border-line pt-3" data-manager-line>
                    <div class="min-w-0 flex-1">
                        <div class="text-[12.5px] font-semibold text-ink-soft">{{ __('tenders_ui.fields.manager') }}</div>
                        <div><b>{{ $manager?->name ?? '—' }}</b>@if (! $tender && $company && $manager && $manager->id === $company->manager_id) <span class="text-[12.5px] text-ink-soft">· {{ __('tenders_ui.form.manager_client') }}</span>@endif</div>
                        @unless ($tender)<p class="{{ $hint }}">{{ __('tenders_ui.form.manager_hint') }}</p>@endunless
                    </div>
                    @if ($tender && auth()->user()->can('reassign', $tender))
                        <button type="button" x-on:click="{{ \App\Livewire\Crm\Tenders\TenderDialogs::reassign($tender, $tender->offer, \App\Livewire\Crm\Tenders\Concerns\TenderCommands::stampOf($tender)) }}" data-action="reassign"
                                class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('tenders_ui.reassign.button') }}</button>
                    @endif
                </div>
                @if ($notice)
                    <p class="rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2 text-sm text-ok-fg" role="status">{{ $notice }}</p>
                @endif
            </div>
        </section>

        <div class="fixed inset-x-0 bottom-0 z-20 flex flex-wrap items-center gap-2 border-t border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)] sm:static sm:justify-end sm:rounded-[14px] sm:border sm:px-4.5 sm:pb-3 sm:shadow-none" data-save-bar>
            <span class="hidden flex-1 text-[13px] sm:block {{ $tender && $this->isDirty() ? 'font-semibold text-warn-fg' : 'text-ink-soft' }}">{{ $tender ? ($this->isDirty() ? __('tenders_ui.form.unsaved') : '') : __('tenders_ui.form.create_hint') }}</span>
            <a href="{{ $tender ? route('crm.tenders.show', $tender) : route('crm.tenders') }}" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-10 sm:flex-none sm:text-[13px]">{{ __('tenders_ui.form.cancel') }}</a>
            <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" data-action="save"
                    class="inline-flex min-h-11 flex-[2] cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-10 sm:flex-none sm:text-[13px]">
                <span wire:loading.remove wire:target="save">{{ $tender ? __('tenders_ui.form.save') : __('tenders_ui.form.create') }}</span>
                <span wire:loading wire:target="save">{{ $tender ? __('tenders_ui.form.saving') : __('tenders_ui.form.creating') }}</span>
                @if ($tender)<span class="hidden rounded border border-indigo-300 px-1 text-[11px] font-normal sm:inline">Ctrl+S</span>@endif
            </button>
        </div>
    </div>
</div>
