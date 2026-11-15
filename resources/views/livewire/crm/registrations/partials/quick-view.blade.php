@php
    $company = $registration->company;
    $account = $registration->telegramAccount;
    $lead = $registration->personLead();
    // S4: a website contact usually has no Telegram: nothing is sent, staff call them.
    $canNotify = \App\Services\Registrations\RegistrationReview::canNotify($registration);
    $phone = $registration->user?->phone ?? $registration->lead?->contact_phone;
    $callHint = __('website.crm.registration.call_client', ['phone' => \App\Services\Settings\CompanyDetails::formatPhone($phone) ?? '—']);
    $needsStir = blank($registration->tax_id);
    $isNewCompany = $company !== null && ! $company->isRegistrationApproved();
    $addable = \App\Services\Registrations\RegistrationReview::addableTypes($registration, $company);
    $stirStatus = \App\Services\Registrations\StirCheck::statusOf($registration);
    $lookup = (array) ($registration->stir_lookup ?? []);
    $selects = [];
    if ($isNewCompany || $company?->manager_id === null) {
        $selects[] = [
            'name' => 'manager',
            'label' => __('crm.registrations.manager'),
            'hint' => __('crm.registrations.manager_hint'),
            'value' => (string) auth()->id(),
            'options' => $this->managers->map(fn ($manager) => ['value' => (string) $manager->id, 'label' => $manager->name.($manager->id === auth()->id() ? ' ('.__('crm.registrations.you').')' : '')])->values()->all(),
        ];
    }
    if ($isNewCompany && $company->is_client && $company->price_type_id === null) {
        $selects[] = [
            'name' => 'price_type',
            'label' => __('crm.registrations.price_type'),
            'hint' => collect([$registration->wants_dealer_prices ? __('crm.registrations.wants_dealer_hint') : __('crm.registrations.price_type_hint'), auth()->user()->hasRole('admin') ? null : __('companies.terms.admin_only_hint')])->filter()->implode(' '),
            'value' => (string) (\App\Services\Pricing\DefaultPriceType::forNewClient()?->id ?? ''),
            'options' => $this->priceTypes->map(fn ($priceType) => ['value' => (string) $priceType->id, 'label' => $priceType->name])->values()->all(),
        ];
    }
    $personLocale = \App\Services\Registrations\RegistrationNotice::localeFor($registration);
    $languageName = config('crm.locale_names.'.$personLocale, $personLocale);
    $approveDialog = [
        'title' => __('crm.registrations.approve_title', ['name' => $registration->full_name]),
        'body' => __('crm.registrations.approve_body', ['company' => $company?->legal_name ?? $registration->company_name ?? $registration->tax_id]),
        'confirm' => __('crm.registrations.approve'),
        'busy' => __('crm.registrations.approving'),
        'selects' => $selects,
        'checks' => array_map(fn ($type) => ['value' => $type->value, 'label' => __('crm.registrations.also_add_type', ['type' => $type->label()])], $addable),
        'checksLabel' => $addable !== [] ? __('crm.registrations.also_add_types') : '',
        'tick' => $stirStatus !== 'found' ? ['label' => __('crm.registrations.stir_tick'), 'error' => __('crm.registrations.errors.stir_unverified')] : null,
        'note' => collect([$stirStatus !== 'found' ? __('crm.registrations.stir_check.hint.'.$stirStatus) : null, $canNotify ? null : $callHint])->filter()->implode(' '),
        'preview' => $canNotify ? [
            'label' => __('crm.registrations.preview_label', ['language' => $languageName]),
            'text' => \App\Services\Registrations\RegistrationNotice::plain(\App\Services\Registrations\RegistrationNotice::approvedHtml($registration)),
            'button' => __('telegram.assistant.open_mini_app_button', [], $personLocale),
        ] : null,
    ];
    $rejectDialog = [
        'title' => __('crm.registrations.reject_title', ['name' => $registration->full_name]),
        'body' => $registration->joined_existing_company ? __('crm.registrations.reject_body_join', ['company' => $company?->displayName() ?? $registration->tax_id]) : __('crm.registrations.reject_body'),
        'confirm' => __('crm.registrations.reject'),
        'busy' => __('crm.registrations.rejecting'),
        'tone' => 'danger',
        'selects' => [[
            'name' => 'reason_code',
            'label' => __('crm.registrations.reject_reason'),
            'value' => \App\Enums\RegistrationRejectReason::Verify->value,
            'fillsReason' => true,
            'options' => array_map(fn (\App\Enums\RegistrationRejectReason $reason) => ['value' => $reason->value, 'label' => $reason->label(), 'fill' => $reason->template($personLocale)], \App\Enums\RegistrationRejectReason::cases()),
        ]],
        'reason' => 'required',
        'reasonError' => __('crm.registrations.errors.message_required'),
        'reasonValue' => \App\Enums\RegistrationRejectReason::Verify->template($personLocale),
        'reasonLabel' => __('crm.registrations.reject_message', ['language' => $languageName]),
        'preview' => ['label' => __('crm.registrations.preview_label', ['language' => $languageName]), 'fromReason' => true],
    ];
    if (! $canNotify) {
        // No Telegram: only the reason is recorded; no message to write or preview.
        $rejectDialog['selects'][0]['fillsReason'] = false;
        $rejectDialog = array_merge($rejectDialog, ['reason' => null, 'reasonValue' => '', 'preview' => null, 'note' => $callHint]);
    }
@endphp

<div class="fixed inset-0 z-[55]" wire:key="registration-quick-view-{{ $registration->id }}" data-quick-view
     x-data="{
         close() {
             const id = @js((string) $registration->id);
             $wire.closeRegistration().then(() => [...document.querySelectorAll(`[data-registration-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true }));
         },
     }"
     x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
     x-on:keydown.escape.window="if (! $store.confirm.open) { close() }">
    <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
    <aside role="dialog" aria-modal="true" aria-labelledby="registration-quick-view-title" x-trap.inert.noscroll="true"
           class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[440px] sm:border-l sm:border-line">
        <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
            <div class="min-w-0 flex-1">
                <h2 id="registration-quick-view-title" x-ref="heading" tabindex="-1" class="text-lg leading-tight font-bold outline-none">
                    <span class="sr-only">{{ __('crm.registrations.quick_view_label') }} </span>{{ $registration->full_name }}
                </h2>
                <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                    <x-crm.badge :tone="$registration->status->tone()">{{ $registration->status->label() }}</x-crm.badge>
                    <x-crm.badge tone="muted" data-registration-source="{{ $registration->source?->value }}">{{ $registration->source?->label() }}</x-crm.badge>
                    <span class="text-xs text-ink-soft">{{ $registration->created_at?->translatedFormat('j M Y, H:i') }}</span>
                </div>
            </div>
            <button type="button" x-on:click="close()" class="-mr-1 flex min-h-11 flex-none cursor-pointer items-center gap-1 rounded-lg px-2 text-sm font-semibold text-ink-soft hover:bg-muted-bg sm:size-9 sm:justify-center sm:px-0"
                    aria-label="{{ __('crm.offer_ui.close_quick_view') }}">
                <x-crm.icon name="close" :size="18" /><span class="sm:sr-only">{{ __('crm.offer_ui.close_quick_view') }}</span>
            </button>
        </div>

        @if ($notice)
            <div class="mx-4 mt-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg sm:mx-4.5" role="status" data-notice>{{ $notice }}</div>
        @endif

        @php($decidedMeanwhile = ! $registration->isPending() && in_array($registration->id, $openedWhilePending, true) && $registration->reviewed_by !== auth()->id())
        @if ($decidedMeanwhile)
            <div class="mx-4 mt-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-sm text-warn-fg sm:mx-4.5" role="status" data-decided-meanwhile>
                {{ __('crm.registrations.decided_meanwhile', ['status' => $registration->status->label(), 'name' => $registration->reviewer?->name ?? '—', 'ago' => $registration->reviewed_at?->diffForHumans() ?? '—']) }}
            </div>
            <div class="doc-actions mt-3 flex flex-col gap-2 px-4 sm:px-4.5">
                <button type="button" disabled data-action="approve-registration" class="inline-flex min-h-11 w-full cursor-not-allowed items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white opacity-50 sm:min-h-10 sm:text-[13px]">{{ __('crm.registrations.approve_open') }}</button>
                <button type="button" disabled data-action="reject-registration" class="inline-flex min-h-11 w-full cursor-not-allowed items-center justify-center gap-2 rounded-[9px] border border-red-200 bg-white px-4 text-[15px] font-semibold text-red-600 opacity-50 sm:min-h-10 sm:text-[13px]">{{ __('crm.registrations.reject_open') }}</button>
            </div>
        @elseif ($registration->isPending())
            @can('registrations.approve')
                <div class="doc-actions mt-3 flex flex-col gap-2 px-4 sm:px-4.5">
                    @if ($needsStir)
                        {{-- S4: a website request is approved only with a STIR (entered below). --}}
                        <button type="button" data-action="approve-registration" disabled aria-describedby="stir-required-{{ $registration->id }}"
                                class="inline-flex min-h-11 w-full cursor-not-allowed items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white opacity-50 sm:min-h-10 sm:text-[13px]">
                            <x-crm.icon name="check" :size="16" /> {{ __('crm.registrations.approve_open') }}
                        </button>
                        <p id="stir-required-{{ $registration->id }}" class="text-[12.5px] text-warn-fg" data-stir-required>{{ __('website.crm.errors.stir_required') }}</p>
                    @else
                        <button type="button" data-action="approve-registration"
                                x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($approveDialog) }}, { trigger: $el, action: (input) => $wire.approve({{ $registration->id }}, input.selects.manager ?? null, input.selects.price_type ?? null, input.checks, input.ticked) }))"
                                class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-10 sm:text-[13px]">
                            <x-crm.icon name="check" :size="16" /> {{ __('crm.registrations.approve_open') }}
                        </button>
                    @endif
                    <button type="button" data-action="reject-registration"
                            x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($rejectDialog) }}, { trigger: $el, action: (input) => $wire.reject({{ $registration->id }}, input.selects.reason_code, input.reason) }))"
                            class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-red-200 bg-white px-4 text-[15px] font-semibold text-red-600 hover:bg-bad-bg sm:min-h-10 sm:text-[13px]">
                        <x-crm.icon name="close" :size="16" /> {{ __('crm.registrations.reject_open') }}
                    </button>
                </div>
            @endcan
        @else
            <div class="mx-4 mt-3 rounded-[11px] border border-line bg-canvas px-3 py-2.5 text-sm sm:mx-4.5" data-decided>
                {{ __('crm.registrations.decided', ['status' => $registration->status->label(), 'name' => $registration->reviewer?->name ?? '—', 'date' => $registration->reviewed_at?->translatedFormat('j M Y, H:i') ?? '—']) }}
                @if ($registration->rejection_reason_code)
                    <div class="mt-1"><span class="text-ink-soft">{{ __('crm.registrations.reject_reason') }}:</span> {{ $registration->rejection_reason_code->label() }}</div>
                @endif
                @if ($registration->rejection_reason)
                    <div class="mt-1 border-l-4 border-red-200 pl-2 text-ink-soft" data-sent-message>{{ $registration->rejection_reason }}</div>
                @endif
                @if ($registration->stir_confirmed_at)
                    <div class="mt-1 text-ink-soft" data-stir-confirmed>{{ __('crm.registrations.stir_confirmed', ['name' => $registration->stirConfirmer?->name ?? '—', 'date' => $registration->stir_confirmed_at->translatedFormat('j M Y, H:i')]) }}</div>
                @endif
            </div>
        @endif

        <section class="mt-4 border-t border-line px-4 py-3 sm:px-4.5">
            <h3 class="text-[15px] font-bold">{{ __('crm.registrations.person') }}</h3>
            <dl class="mt-2 grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 text-sm">
                <dt class="text-ink-soft">{{ __('telegram.crm.conversations.name') }}</dt>
                <dd class="min-w-0 break-words">{{ $registration->full_name }}</dd>
                <dt class="text-ink-soft">{{ __('telegram.crm.conversations.phone') }}</dt>
                <dd class="tabular-nums">
                    @if ($phone)
                        <a href="tel:+{{ $phone }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0">+{{ $phone }}</a>
                        @if ($registration->user && $registration->user->phone_verified_at === null)
                            <x-crm.badge tone="warn" data-phone-unverified>{{ __('website.crm.offer.phone_unverified') }}</x-crm.badge>
                        @endif
                    @else
                        —
                    @endif
                </dd>
                <dt class="text-ink-soft">{{ __('telegram.crm.conversations.username') }}</dt>
                <dd>{{ $account?->username ? '@'.$account->username : '—' }}</dd>
                <dt class="text-ink-soft">{{ __('telegram.crm.conversations.language') }}</dt>
                <dd>{{ $account?->language_code ?? '—' }}</dd>
            </dl>
            @if (! $canNotify && $registration->isPending())
                <p class="mt-2 rounded-[11px] border border-line bg-canvas px-3 py-2 text-[13px]" data-call-client>{{ $callHint }}</p>
            @endif
            <div class="mt-2 flex flex-wrap gap-x-4">
                @if ($lead && $lead->isVisibleTo(auth()->user()))
                    <a href="{{ route('crm.leads.show', $lead) }}" class="inline-flex min-h-11 items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-lead-link>{{ __('crm.registrations.open_lead') }}</a>
                @endif
                @if ($account && auth()->user()->can('telegram-conversations.view') && ($conversation = $account->conversations()->latest('last_message_at')->first()))
                    <a href="{{ route('crm.telegram.show', $conversation) }}" class="inline-flex min-h-11 items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-conversation-link>{{ __('crm.registrations.open_conversation') }}</a>
                @endif
            </div>
        </section>

        <section class="border-t border-line px-4 py-3 sm:px-4.5">
            <h3 class="text-[15px] font-bold">{{ __('crm.registrations.company') }}</h3>
            <dl class="mt-2 grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 text-sm">
                <dt class="text-ink-soft">{{ __('crm.registrations.case_label') }}</dt>
                <dd class="min-w-0 break-words">@include('livewire.crm.registrations.partials.case', ['registration' => $registration])</dd>
                <dt class="text-ink-soft">{{ __('crm.registrations.typed_name') }}</dt>
                <dd class="min-w-0 break-words">{{ $registration->company_name ?? '—' }}</dd>
                <dt class="text-ink-soft">{{ __('crm.registrations.stir') }}</dt>
                <dd class="flex flex-wrap items-center gap-1.5"><span class="font-mono">{{ $registration->tax_id ?? '—' }}</span>@include('livewire.crm.registrations.partials.stir-badge', ['registration' => $registration])</dd>
                @if (filled($lookup['legal_name'] ?? null))
                    <dt class="text-ink-soft">{{ __('crm.registrations.registry_name') }}</dt>
                    <dd @class(['min-w-0 break-words', 'font-semibold text-warn-fg' => filled($registration->company_name) && mb_strtolower($registration->company_name) !== mb_strtolower($lookup['legal_name'])])>{{ $lookup['legal_name'] }}</dd>
                @endif
                @if ($registration->joined_existing_company && $company)
                    <dt class="text-ink-soft">{{ __('crm.registrations.company_manager') }}</dt>
                    <dd>{{ $company->manager?->name ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('crm.registrations.company_types') }}</dt>
                    <dd class="flex flex-wrap gap-1">@foreach ($company->types() as $type)<x-crm.badge tone="muted">{{ $type->label() }}</x-crm.badge>@endforeach</dd>
                @endif
                <dt class="text-ink-soft">{{ __('crm.registrations.requested_types') }}</dt>
                <dd class="flex flex-wrap gap-1">
                    @foreach ($registration->types() as $type)
                        <x-crm.badge tone="info">{{ in_array($type, $addable, true) ? '+ ' : '' }}{{ $type->label() }}</x-crm.badge>
                    @endforeach
                </dd>
                @if ($registration->wants_dealer_prices)
                    {{-- S5: came through the shop's "Become a dealer"; the approver still picks the price type. --}}
                    <dt class="text-ink-soft">{{ __('crm.registrations.price_type') }}</dt>
                    <dd data-wants-dealer><x-crm.badge tone="warn">{{ __('crm.registrations.wants_dealer') }}</x-crm.badge></dd>
                @endif
            </dl>
            @if ($registration->isPending() && $registration->isFromWebsite() && ! $registration->joined_existing_company && auth()->user()->can('registrations.approve'))
                {{-- S4: staff get the STIR by phone and enter it here (required before approving). --}}
                <form wire:submit="saveStir({{ $registration->id }})" class="mt-3" data-stir-form>
                    <label for="registration-stir" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ $needsStir ? __('website.crm.registration.enter_stir') : __('website.crm.registration.change_stir') }}</label>
                    <div class="flex gap-2">
                        <input id="registration-stir" type="text" inputmode="numeric" autocomplete="off" maxlength="20" wire:model="stirInput"
                               @error('stirInput') aria-invalid="true" aria-describedby="registration-stir-error" @enderror
                               class="min-h-11 w-full rounded-lg border border-line bg-canvas px-3 font-mono text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]">
                        <button type="submit" wire:loading.attr="disabled" wire:target="saveStir"
                                class="inline-flex min-h-11 flex-none cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-60 sm:min-h-9 sm:text-[13px]">{{ __('website.crm.registration.save_stir') }}</button>
                    </div>
                    @error('stirInput')
                        <p id="registration-stir-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>
                    @enderror
                </form>
            @endif
            @if (! $needsStir && $stirStatus !== 'found' && auth()->user()->can('registrations.approve'))
                <p class="mt-2 text-[12.5px] text-ink-soft">{{ __("crm.registrations.stir_check.hint.{$stirStatus}") }}</p>
                <button type="button" wire:click="recheckStir({{ $registration->id }})" wire:loading.attr="disabled" data-action="recheck-stir"
                        class="mt-2 inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-60 sm:min-h-10 sm:w-auto sm:text-[13px]">
                    {{ __('crm.registrations.stir_check.recheck') }}
                </button>
            @endif
        </section>
        @if ($registration->isFromWebsite())
            <section class="border-t border-line px-4 py-3 sm:px-4.5" data-website-drafts>
                <h3 class="text-[15px] font-bold">{{ __('website.crm.registration.drafts') }}</h3>
                {{-- Every draft is listed; only the ones this user may open are links (S4 QA D3, user 2026-11-03). --}}
                @forelse ($this->websiteDrafts as $draft)
                    @can('view', $draft)
                        <a href="{{ route('crm.offers.show', $draft) }}" wire:key="website-draft-{{ $draft->id }}"
                           class="mt-1 flex min-h-11 items-center justify-between gap-2 text-sm sm:min-h-0" data-website-draft="{{ $draft->id }}">
                            <span class="font-mono font-semibold text-primary hover:underline">{{ $draft->number }}</span>
                            <span class="flex items-center gap-1.5"><x-crm.badge :tone="$draft->status->tone()">{{ $draft->status->label() }}</x-crm.badge><x-crm.money :amount="$draft->total" /></span>
                        </a>
                    @else
                        <div wire:key="website-draft-{{ $draft->id }}" class="mt-1 flex min-h-11 items-center justify-between gap-2 text-sm sm:min-h-0"
                             data-website-draft="{{ $draft->id }}" data-website-draft-unlinked>
                            <span class="font-mono font-semibold">{{ $draft->number }}</span>
                            <span class="flex items-center gap-1.5"><x-crm.badge :tone="$draft->status->tone()">{{ $draft->status->label() }}</x-crm.badge><x-crm.money :amount="$draft->total" /></span>
                        </div>
                    @endcan
                @empty
                    <p class="mt-1 text-sm text-ink-soft">{{ __('website.crm.registration.no_drafts') }}</p>
                @endforelse
            </section>

            @if ($registration->isPending() && ! $registration->joined_existing_company && auth()->user()->can('registrations.approve'))
                {{-- "Belongs to existing company" (S4): the drafts and the person move to the chosen client. --}}
                <section class="border-t border-line px-4 py-3 sm:px-4.5" data-merge>
                    <h3 class="text-[15px] font-bold">{{ __('website.crm.registration.merge_title') }}</h3>
                    <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('website.crm.registration.merge_hint') }}</p>
                    <label for="registration-merge-search" class="sr-only">{{ __('website.crm.registration.merge_search') }}</label>
                    <input id="registration-merge-search" type="search" autocomplete="off" wire:model.live.debounce.300ms="mergeSearch" placeholder="{{ __('website.crm.registration.merge_search') }}"
                           class="mt-2 min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px]">
                    @if (\App\Services\Search\SearchTerm::isLongEnough($mergeSearch))
                        <ul class="mt-2 divide-y divide-line rounded-[11px] border border-line" data-merge-results>
                            @forelse ($this->mergeCompanies as $candidate)
                                <li wire:key="merge-{{ $candidate->id }}">
                                    <button type="button" data-merge-company="{{ $candidate->id }}"
                                            x-on:click="$store.confirm.ask({
                                                title: {{ \Illuminate\Support\Js::from(__('website.crm.registration.merge_confirm_title', ['company' => $candidate->displayName()])) }},
                                                body: {{ \Illuminate\Support\Js::from(__('website.crm.registration.merge_confirm_body', ['company' => $candidate->displayName()])) }},
                                                confirm: {{ \Illuminate\Support\Js::from(__('website.crm.registration.merge_confirm')) }},
                                                trigger: $el,
                                                action: () => $wire.mergeInto({{ $registration->id }}, {{ $candidate->id }}),
                                            })"
                                            class="flex min-h-11 w-full cursor-pointer flex-col items-start px-3 py-2 text-left hover:bg-muted-bg">
                                        <span class="text-sm font-semibold">{{ $candidate->displayName() }}</span>
                                        <span class="text-xs text-ink-soft">{{ $candidate->tax_id ?? '—' }}@if ($candidate->manager) · {{ $candidate->manager->name }}@endif</span>
                                    </button>
                                </li>
                            @empty
                                <li class="px-3 py-2 text-sm text-ink-soft">{{ __('website.crm.registration.merge_none') }}</li>
                            @endforelse
                        </ul>
                    @endif
                </section>
            @endif
        @endif
    </aside>
</div>
