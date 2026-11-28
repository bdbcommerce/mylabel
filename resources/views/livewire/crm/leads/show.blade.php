@php
    $account = $this->account;
    $pending = $this->pendingRegistration;
    $isOpen = $lead->isOpen();
    $inputClass = 'min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 min-[1100px]:min-h-9 min-[1100px]:text-[13px]';
@endphp

<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.leads') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.leads') }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ $lead->name }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>
    @endif
    @error('lead')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-lead-error>{{ $message }}</div>
    @enderror

    <x-crm.document-page storage-key="crm-lead-panel-open" :open-for-errors="$errors->hasAny(['companyName', 'taxId', 'linkCompanyId'])">
        <x-slot:title>{{ $lead->name }}</x-slot:title>

        <x-slot:badges>
            <x-crm.badge :tone="$lead->status->tone()">{{ $lead->status->label() }}</x-crm.badge>
            @if ($pending)
                <x-crm.badge tone="warn" data-registration-pending>{{ __('leads.registration_pending') }}</x-crm.badge>
            @endif
            @if ($lead->manager_id === null)
                <span class="text-xs font-semibold text-warn-fg" data-unassigned>{{ __('leads.unassigned') }}</span>
            @endif
        </x-slot:badges>
        <x-slot:barExtra><x-crm.tasks-count :record="$lead" /></x-slot:barExtra>

        <x-slot:actions>
            @if ($isOpen && $canManage)
                @if ($lead->manager_id === null)
                    <x-crm.panel-action :variant="$pending ? 'secondary' : 'primary'" icon="check" :label="__('leads.actions.take')" wire:click="take" wire:loading.attr="disabled" data-action="take-lead" />
                @endif
                @if ($isAdmin)
                    @php($assignDialog = [
                        'title' => __('leads.assign.title', ['name' => $lead->name]),
                        'body' => __('leads.assign.body'),
                        'confirm' => __('leads.assign.confirm'),
                        'busy' => __('leads.assign.busy'),
                        'optionsLabel' => __('leads.fields.manager'),
                        'options' => $this->managers->map(fn ($manager) => ['value' => (string) $manager->id, 'label' => $manager->name])->values()->all(),
                        'choice' => (string) ($lead->manager_id ?? auth()->id()),
                    ])
                    <button type="button" data-action="assign-lead"
                            x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($assignDialog) }}, { trigger: $el, action: (input) => $wire.assign(input.choice) }))"
                            class="doc-action inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold text-ink hover:bg-muted-bg min-[1100px]:min-h-10 min-[1100px]:text-[13px]">
                        <x-crm.icon name="users" :size="16" /> <span>{{ __('leads.actions.assign') }}</span>
                    </button>
                @endif

                @if ($pending)
                    @can('registrations.view')
                        <x-crm.panel-action variant="primary" icon="customers" :href="route('crm.registrations', ['registration' => $pending->id])"
                                            :label="__('leads.actions.open_registration')" data-action="open-registration" />
                    @endcan
                    <x-crm.panel-action icon="customers" :label="__('leads.actions.create_company')" disabled data-action="create-company"
                                        :hint="__('leads.errors.registration_pending')" />
                    <x-crm.panel-action icon="link" :label="__('leads.actions.link_company')" disabled data-action="link-company" />
                @else
                    <x-crm.panel-action icon="customers" :label="__('leads.actions.create_company')" wire:click="openCompanyForm('create')"
                                        aria-expanded="{{ $companyForm === 'create' ? 'true' : 'false' }}" data-action="create-company" />
                    <x-crm.panel-action icon="link" :label="__('leads.actions.link_company')" wire:click="openCompanyForm('link')"
                                        aria-expanded="{{ $companyForm === 'link' ? 'true' : 'false' }}" data-action="link-company" />
                @endif

                @if ($companyForm === 'create' && ! $pending)
                    <form wire:submit="createCompany" class="flex flex-col gap-2 rounded-[11px] border border-line p-3" data-create-company-form>
                        <label for="lead-company-name" class="text-sm font-semibold min-[1100px]:text-[13px]">{{ __('leads.fields.company_name') }}</label>
                        <input id="lead-company-name" type="text" wire:model="companyName" class="{{ $inputClass }}" @error('companyName') aria-invalid="true" aria-describedby="lead-company-name-error" @enderror>
                        @error('companyName')<p id="lead-company-name-error" class="text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
                        <label for="lead-company-stir" class="text-sm font-semibold min-[1100px]:text-[13px]">{{ __('leads.fields.stir_optional') }}</label>
                        <input id="lead-company-stir" type="text" inputmode="numeric" maxlength="9" wire:model="taxId" class="{{ $inputClass }} tabular-nums" @error('taxId') aria-invalid="true" aria-describedby="lead-company-stir-error" @enderror>
                        @error('taxId')<p id="lead-company-stir-error" class="text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
                        <p class="text-[12.5px] text-ink-soft">{{ __('leads.create_hint') }}</p>
                        <button type="submit" wire:loading.attr="disabled" class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 min-[1100px]:min-h-9 min-[1100px]:text-[13px]">{{ __('leads.actions.create_company_confirm') }}</button>
                    </form>
                @endif

                @if ($companyForm === 'link' && ! $pending)
                    <form wire:submit="linkCompany" class="flex flex-col gap-2 rounded-[11px] border border-line p-3" data-link-company-form>
                        <label for="lead-company-search" class="text-sm font-semibold min-[1100px]:text-[13px]">{{ __('leads.fields.company_search') }}</label>
                        <input id="lead-company-search" type="search" wire:model.live.debounce.300ms="companySearch" class="{{ $inputClass }}" aria-describedby="lead-company-search-hint">
                        <p id="lead-company-search-hint" class="text-[12.5px] text-ink-soft">{{ __('crm.offer_editor.min_chars') }}</p>
                        @if ($this->companyResults->isNotEmpty())
                            <fieldset class="flex flex-col gap-1.5">
                                <legend class="sr-only">{{ __('leads.fields.company') }}</legend>
                                @foreach ($this->companyResults as $result)
                                    <label wire:key="link-company-{{ $result->id }}" class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[9px] border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                        <input type="radio" wire:model="linkCompanyId" value="{{ $result->id }}" class="mt-1 accent-primary">
                                        <span class="min-w-0"><span class="block font-semibold">{{ $result->displayName() }}</span><span class="block font-mono text-xs text-ink-soft">{{ $result->tax_id }}</span></span>
                                    </label>
                                @endforeach
                            </fieldset>
                        @elseif (\App\Services\Search\SearchTerm::isLongEnough($companySearch))
                            <p class="text-[13px] text-ink-soft">{{ __('leads.no_companies') }}</p>
                        @endif
                        @error('linkCompanyId')<p class="text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                        <button type="submit" wire:loading.attr="disabled" class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 min-[1100px]:min-h-9 min-[1100px]:text-[13px]">{{ __('leads.actions.link_company_confirm') }}</button>
                    </form>
                @endif

                {{-- S14 (decision A): a repair lead opens a service ticket, for whoever may see the lead and open tickets from it. --}}
                @if (\Illuminate\Support\Facades\Gate::allows('createFromLead', [\App\Models\ServiceTicket::class, $lead]))
                    <x-crm.panel-action icon="wrench" :label="__('service_ui.lead.open_ticket')" :href="route('crm.service-tickets.create', ['lead' => $lead->id])" data-action="open-service-ticket" />
                @endif

                <x-crm.panel-action variant="danger" icon="close" :label="__('leads.actions.mark_lost')" wire-action="markLost" data-action="mark-lost"
                                    :confirm-title="__('leads.lost.title', ['name' => $lead->name])" :confirm-body="__('leads.lost.body')"
                                    :confirm-label="__('leads.lost.confirm')" :confirm-busy="__('leads.lost.busy')" confirm-tone="danger"
                                    confirm-reason="required" :confirm-reason-label="__('leads.lost.reason')" />
            @elseif ($lead->company)
                @can('customers.view')
                    <x-crm.panel-action :href="route('crm.clients.show', $lead->company)" icon="customers" :label="__('leads.actions.open_company', ['company' => $lead->company->displayName()])" data-action="open-company" />
                    @if ($account?->user)
                        <x-crm.panel-action :href="route('crm.clients.show', ['company' => $lead->company, 'tab' => 'contacts']).'#contact-'.$account->user_id" icon="users" :label="__('leads.actions.open_contact', ['name' => $account->user->name])" data-action="open-contact" />
                    @endif
                @endcan
            @endif
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="lead-details" :title="__('leads.details')">
                <dl class="grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 px-4 pb-4 text-sm sm:px-4.5">
                    <dt class="text-ink-soft">{{ __('leads.fields.status') }}</dt>
                    <dd><x-crm.badge :tone="$lead->status->tone()">{{ $lead->status->label() }}</x-crm.badge></dd>

                    <dt class="text-ink-soft">{{ __('leads.fields.manager') }}</dt>
                    <dd data-manager>@if ($lead->manager) {{ $lead->manager->name }} @else <span class="font-semibold text-warn-fg">{{ __('leads.unassigned') }}</span> @endif</dd>

                    <dt class="text-ink-soft">{{ __('leads.fields.source') }}</dt>
                    <dd>{{ $lead->source->label() }}@if ($lead->kind) · <span data-lead-kind>{{ $lead->kind->label() }}</span>@endif</dd>

                    @if ($lead->contact_phone)
                        <dt class="text-ink-soft">{{ __('leads.phone') }}</dt>
                        <dd><a href="tel:+{{ $lead->contact_phone }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-lead-phone>{{ \App\Services\Settings\CompanyDetails::formatPhone($lead->contact_phone) }}</a></dd>
                    @endif

                    @if ($lead->matchedCompany)
                        <dt class="text-ink-soft">{{ __('leads.matched') }}</dt>
                        <dd class="min-w-0 break-words" data-lead-matched>
                            @can('customers.view')
                                <a href="{{ route('crm.clients.show', $lead->matchedCompany) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0">{{ $lead->matchedCompany->displayName() }}</a>
                            @else
                                {{ $lead->matchedCompany->displayName() }}
                            @endcan
                            <span class="block text-xs text-ink-soft">{{ __('leads.matched_hint') }}</span>
                        </dd>
                    @endif
                    @if ($lead->matchedUser)
                        <dt class="text-ink-soft">{{ __('leads.matched_contact') }}</dt>
                        <dd class="min-w-0 break-words" data-lead-matched-user>{{ $lead->matchedUser->name }}</dd>
                    @endif

                    <dt class="text-ink-soft">{{ __('leads.fields.company_name') }}</dt>
                    <dd class="min-w-0 break-words">
                        @if ($lead->company)
                            @can('customers.view')
                                <a href="{{ route('crm.clients.show', $lead->company) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-company-link>{{ $lead->company->displayName() }}</a>
                            @else
                                {{ $lead->company->displayName() }}
                            @endcan
                        @else
                            {{ $lead->company_name ?? '—' }}
                        @endif
                    </dd>

                    <dt class="text-ink-soft">{{ __('leads.fields.created') }}</dt>
                    <dd>{{ $lead->created_at?->translatedFormat('j M Y, H:i') }}</dd>

                    @if ($lead->notes)
                        <dt class="text-ink-soft">{{ __('leads.fields.notes') }}</dt>
                        <dd class="min-w-0 break-words whitespace-pre-line">{{ $lead->notes }}</dd>
                    @endif
                </dl>
            </x-crm.panel-section>

            @if ($account)
                <x-crm.panel-section name="lead-telegram" :title="__('leads.telegram_person')">
                    @include('livewire.crm.telegram.partials.person-details', ['account' => $account, 'fallbackId' => null])
                </x-crm.panel-section>
            @endif

            @include('livewire.crm.tasks.partials.mount', ['record' => $lead])

            <x-crm.panel-section name="lead-history" :title="__('leads.history')">
                <x-crm.status-timeline :history="$history" :statuses="\App\Enums\LeadStatus::class" />
            </x-crm.panel-section>
        </x-slot:sections>

        @if ($lead->kind)
            {{-- Shop form lead (S5): what the visitor sent, labelled (Lead::detailRows()). --}}
            <section class="mb-4 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="lead-request-heading" data-lead-request>
                <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                    <h2 id="lead-request-heading" class="text-[15px] font-bold">{{ __('leads.request') }}</h2>
                    <x-crm.badge tone="info">{{ $lead->kind->label() }}</x-crm.badge>
                </div>
                <dl class="grid grid-cols-1 gap-x-4 gap-y-1 px-4 py-4 text-sm sm:grid-cols-[minmax(0,14rem)_1fr] sm:gap-y-2.5 sm:px-4.5">
                    @foreach ($lead->detailRows() as $row)
                        <dt @class(['text-ink-soft', 'mt-2 sm:mt-0' => ! $loop->first])>{{ $row['label'] }}</dt>
                        <dd class="min-w-0 break-words whitespace-pre-line" data-detail="{{ $row['key'] }}">{{ $row['value'] }}</dd>
                    @endforeach
                </dl>
            </section>
        @endif

        @if (! $lead->kind || $this->conversationIds !== [])
        <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="lead-conversation-heading">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 id="lead-conversation-heading" class="text-[15px] font-bold">{{ __('telegram.crm.conversations.conversation') }}</h2>
            </div>
            @if ($this->conversationIds !== [] && auth()->user()->can('telegram-conversations.view'))
                <livewire:crm.telegram.conversation-log :conversation-ids="$this->conversationIds" :account-id="$account?->id" :lead-id="$lead->id" :key="'lead-log-'.$lead->id" />
            @else
                <x-crm.empty-state icon="telegram" :title="__('leads.no_conversation')" :hint="__('leads.no_conversation_hint')" />
            @endif
        </section>
        @endif
    </x-crm.document-page>
</div>
