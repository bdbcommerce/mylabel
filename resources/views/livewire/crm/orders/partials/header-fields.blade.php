{{--
    The order header fields (EditsOrderHeader), shared by step 1 of a new order and the header editor in a new
    order's panel. $p: id prefix ('c' step 1, 'h' panel). $compact: the panel version (one column, the client fixed).
    Client search starts after 3 characters. 16px inputs and 44px targets on phones.
--}}
@php($compact = $compact ?? false)
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($labelClass = 'mb-1 flex flex-wrap items-center gap-1.5 text-sm font-semibold sm:text-[12.5px]')
@php($hintClass = 'mt-1 text-[12.5px] text-ink-soft')
@php($errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg')
@php($localeNames = config('crm.locale_names'))
@php($company = $this->company)
@php($defaultContactId = $company?->default_contact_user_id)
@php($invalid = fn (string $field, string $id) => $errors->has($field) ? 'aria-invalid=true aria-describedby='.$id.'-error' : '')
@php($contractPreview = $compact ? null : $this->contractPreview)

<div @class(['grid gap-x-6 gap-y-5', 'lg:grid-cols-2' => ! $compact])>
    <div class="flex min-w-0 flex-col gap-5">
        @unless ($compact)
            <h2 class="-mb-2 text-[15px] font-bold">{{ __('crm.offer_editor.client_and_recipient') }}</h2>
        @endunless

        {{-- Client: picked in step 1, fixed afterwards (its contract was issued to it). --}}
        <div data-field="client">
            @if ($company)
                <div class="{{ $labelClass }}">{{ __('crm.offers.form.client') }}</div>
                <div class="rounded-[11px] border border-line bg-canvas px-3 py-2.5" data-client-summary>
                    <div class="font-semibold break-words">{{ $company->displayName() }}</div>
                    <div class="text-sm break-words text-ink-soft sm:text-[12.5px]">{{ $company->legal_name }} · {{ $company->tax_id ?? '—' }}</div>
                    @if ($compact)
                        <p class="mt-1 text-[12.5px] text-ink-soft" data-client-fixed>{{ __('orders.header.client_fixed') }}</p>
                    @else
                        <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px] text-ink-soft">
                            <span>{{ $company->manager ? __('crm.offer_editor.manager', ['name' => $company->manager->name]) : __('orders.header.no_manager') }}</span>
                            <span>{{ $company->priceType ? __('crm.offer_editor.card_price_type', ['type' => $company->priceType->name]) : __('crm.offer_editor.card_no_price_type') }}</span>
                            @if ($this->clientAgreement)<span class="font-semibold text-info-fg">{{ __('crm.offer_editor.agreement', ['number' => $this->clientAgreement->number]) }}</span>@endif
                        </div>
                        <button type="button" wire:click="changeClient" id="{{ $p }}-change-client"
                                class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[12.5px]">
                            {{ __('crm.offers.form.change_client') }}
                        </button>
                    @endif
                </div>
            @else
                <label for="{{ $p }}-client-search" class="{{ $labelClass }}">{{ __('crm.offers.form.client') }}</label>
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary" data-guard-ignore>
                    <x-crm.icon name="search" :size="14" />
                    <input id="{{ $p }}-client-search" type="search" wire:model.live.debounce.300ms="clientSearch" autocomplete="off"
                           x-on:input="document.getElementById(@js($p.'-client-results'))?.setAttribute('data-stale', '')"
                           placeholder="{{ __('crm.offer_editor.client_search') }}" aria-describedby="{{ $p }}-client-hint {{ $errors->has('companyId') ? $p.'-client-search-error' : '' }}"
                           @if ($errors->has('companyId')) aria-invalid="true" @endif
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                @error('companyId') <p id="{{ $p }}-client-search-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
                @if (! \App\Services\Search\SearchTerm::isLongEnough($clientSearch))
                    <p id="{{ $p }}-client-hint" class="{{ $hintClass }}" data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
                @else
                    <p id="{{ $p }}-client-hint" class="sr-only">{{ __('crm.offer_editor.client_search') }}</p>
                    <ul id="{{ $p }}-client-results" class="mt-2 max-h-80 divide-y divide-line overflow-y-auto rounded-[9px] border border-line transition-opacity data-stale:pointer-events-none data-stale:opacity-40" data-client-results
                        data-term="{{ $clientSearch }}" wire:loading.attr="data-stale" wire:target="clientSearch"
                        x-on:click.capture="if ($el.hasAttribute('data-stale') || $el.dataset.term !== document.getElementById(@js($p.'-client-search'))?.value) { $event.preventDefault(); $event.stopImmediatePropagation(); }">
                        @forelse ($this->clients as $client)
                            <li wire:key="{{ $p }}-client-{{ $client->id }}">
                                <button type="button" wire:click="selectClient({{ $client->id }})"
                                        class="flex min-h-11 w-full cursor-pointer flex-col items-start gap-0.5 px-3 py-2 text-left hover:bg-muted-bg">
                                    <span class="font-semibold break-words">{{ $client->displayName() }}</span>
                                    <span class="text-[12.5px] break-words text-ink-soft">
                                        {{ $client->tax_id ?? '—' }} · {{ $client->priceType?->name ?? __('crm.offer_editor.card_no_price_type') }} · {{ $client->contract_type?->label() ?? __('orders.contract.type_not_set') }}@if ($client->manager) · {{ $client->manager->name }}@endif
                                    </span>
                                </button>
                            </li>
                        @empty
                            <li class="px-3 py-3 text-sm text-ink-soft">{{ __('crm.offers.form.no_clients') }}</li>
                        @endforelse
                    </ul>
                @endif
            @endif
        </div>

        {{-- Sales contract (step 1): what Continue will do; the type is asked only when the card has none. --}}
        @if ($company && ! $compact)
            <div data-field="contract">
                @if ($company->contract_type === null)
                    <fieldset>
                        <legend class="{{ $labelClass }}" id="{{ $p }}-contract-type">{{ __('orders.contract.label') }}</legend>
                        <p class="mb-2 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-contract-type-missing>{{ __('orders.contract.type_missing') }}</p>
                        <div class="flex flex-col gap-1.5" @if ($errors->has('contractType')) aria-describedby="{{ $p }}-contract-type-error" @endif>
                            @foreach (\App\Enums\ContractType::cases() as $type)
                                <label wire:key="{{ $p }}-contract-type-{{ $type->value }}" class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                    <input type="radio" name="{{ $p }}-contract-type" value="{{ $type->value }}" wire:model.live="contractType" class="mt-1 accent-primary" @if ($loop->first) id="{{ $p }}-contract-type-first" @endif>
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-semibold">{{ $type->label() }}</span>
                                        <span class="block text-[12.5px] text-ink-soft">{{ $type->hint() }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('contractType') <p id="{{ $p }}-contract-type-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
                    </fieldset>
                @endif
                @if ($contractPreview && $contractPreview['type'])
                    <div class="mt-2 rounded-[11px] border border-line bg-white px-3 py-2.5 text-[13px]" data-contract-preview="{{ $contractPreview['existing'] ? 'reuse' : 'issue' }}">
                        <div class="font-semibold">{{ __('orders.contract.label') }}</div>
                        @if ($contractPreview['existing'])
                            <p class="mt-0.5">{{ __('orders.contract.preview_reuse', ['number' => $contractPreview['existing']->number, 'date' => $contractPreview['existing']->contract_date->format('d.m.Y')]) }}</p>
                        @elseif ($contractPreview['type'] === \App\Enums\ContractType::Annual)
                            <p class="mt-0.5">{{ __('orders.contract.preview_annual_first', ['year' => today()->year, 'number' => $contractPreview['next']]) }}</p>
                        @else
                            <p class="mt-0.5">{{ __('orders.contract.preview_per_order', ['number' => $contractPreview['next']]) }}</p>
                        @endif
                        @unless ($contractPreview['existing'])
                            <p class="mt-0.5 text-[12px] text-ink-soft">{{ __('orders.contract.preview_hint') }}</p>
                        @endunless
                    </div>
                @endif
            </div>
        @endif

        {{-- Recipient --}}
        @if ($company)
            <div data-field="recipient">
                @if ($this->contacts->isEmpty())
                    <div class="{{ $labelClass }}">{{ __('crm.offer_ui.recipient') }}</div>
                    <div class="rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-no-contacts>
                        {{ __('crm.offer_ui.no_contacts') }} {{ __('crm.offer_editor.no_contacts_continue') }}
                        @can('customers.view')
                            <a href="{{ route('crm.clients.show', $company) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_editor.open_client_card') }} ↗</a>
                        @endcan
                    </div>
                @elseif ($compact || $this->contacts->count() > 6)
                    <label for="{{ $p }}-contact" class="{{ $labelClass }}">{{ __('crm.offer_ui.recipient') }}</label>
                    <select id="{{ $p }}-contact" wire:model.live="contactUserId" class="{{ $inputClass }} cursor-pointer">
                        <option value="">{{ __('crm.offers.form.no_contact') }}</option>
                        @foreach ($this->contacts as $contact)
                            <option value="{{ $contact->id }}" wire:key="{{ $p }}-contact-{{ $contact->id }}">{{ $contact->name }}{{ $contact->pivot->contact_role ? ' — '.$contact->pivot->contact_role->label() : '' }}{{ $contact->id === $defaultContactId ? ' · ★' : '' }}</option>
                        @endforeach
                    </select>
                @else
                    <fieldset>
                        <legend class="{{ $labelClass }}">{{ __('crm.offer_ui.recipient') }}</legend>
                        <div class="flex flex-col gap-1.5">
                            @foreach ($this->contacts as $contact)
                                <label wire:key="{{ $p }}-contact-{{ $contact->id }}" class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                    <input type="radio" name="{{ $p }}-contact" value="{{ $contact->id }}" wire:model.live="contactUserId" class="mt-1 accent-primary" @if ($loop->first) id="{{ $p }}-contact" @endif>
                                    <span class="min-w-0 flex-1">
                                        <span class="flex flex-wrap items-center gap-1.5 font-semibold">
                                            <span class="break-words">{{ $contact->name }}</span>
                                            @if ($contact->id === $defaultContactId)<x-crm.badge tone="info">{{ __('crm.offer_editor.default_contact') }}</x-crm.badge>@endif
                                            @if ($contact->pivot->contact_role)<x-crm.badge tone="muted">{{ $contact->pivot->contact_role->label() }}</x-crm.badge>@endif
                                        </span>
                                        <span class="block text-[12.5px] break-words text-ink-soft">{{ collect([$contact->pivot->position, $contact->phone ? \App\Services\Settings\CompanyDetails::formatPhone($contact->phone) : null, $localeNames[$contact->locale] ?? null])->filter()->implode(' · ') }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
            </div>
        @endif
    </div>

    <div class="flex min-w-0 flex-col gap-5">
        @unless ($compact)
            <h2 class="-mb-2 text-[15px] font-bold">{{ __('crm.offer_editor.terms') }}</h2>
        @endunless

        {{-- Price type (internal) --}}
        <div data-field="price-type">
            <label for="{{ $p }}-price-type" class="{{ $labelClass }}">
                {{ __('crm.offer_ui.price_type') }} <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge>
            </label>
            <select id="{{ $p }}-price-type" wire:model.live="priceTypeId" class="{{ $inputClass }} cursor-pointer" aria-required="true" {!! $invalid('priceTypeId', $p.'-price-type') !!}>
                @if ($priceTypeId === null)
                    <option value="">{{ __('crm.offer_ui.price_type_choose') }}</option>
                @endif
                @foreach ($this->priceTypes as $priceType)
                    <option value="{{ $priceType->id }}" wire:key="{{ $p }}-price-type-{{ $priceType->id }}">{{ $priceType->name }}{{ $company && $priceType->id === $company->price_type_id ? ' — '.__('crm.offer_ui.price_type_from_card') : '' }}</option>
                @endforeach
            </select>
            @error('priceTypeId') <p id="{{ $p }}-price-type-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
            @if ($company && $company->price_type_id === null)
                <p class="mt-1 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-price-type-required>{{ __('orders.errors.price_type_missing') }}</p>
            @endif
        </div>

        {{-- Document language (print / PDF) --}}
        <div data-field="language">
            <label for="{{ $p }}-language" class="{{ $labelClass }}">{{ __('orders.header.language') }}</label>
            <select id="{{ $p }}-language" wire:model.live="language" class="{{ $inputClass }} cursor-pointer" {!! $invalid('language', $p.'-language') !!}>
                @foreach ($localeNames as $code => $name)
                    <option value="{{ $code }}" lang="{{ $code }}" wire:key="{{ $p }}-language-{{ $code }}">{{ $name }}</option>
                @endforeach
            </select>
            @error('language') <p id="{{ $p }}-language-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
            <p class="{{ $hintClass }}" data-language-mode>{{ $languageChosen || $contactUserId === null ? __('orders.header.language_hint') : __('crm.offer_editor.language_follows') }}</p>
        </div>

        {{-- Payment terms --}}
        <div data-field="payment-terms">
            <label for="{{ $p }}-payment-terms" class="{{ $labelClass }}">{{ __('orders.header.payment_terms_days') }}</label>
            <input id="{{ $p }}-payment-terms" type="text" inputmode="numeric" wire:model.live.debounce.400ms="paymentTermsDays" class="{{ $inputClass }} max-w-40"
                   aria-describedby="{{ $p }}-payment-terms-hint{{ $errors->has('paymentTermsDays') ? ' '.$p.'-payment-terms-error' : '' }}" @if ($errors->has('paymentTermsDays')) aria-invalid="true" @endif>
            <p id="{{ $p }}-payment-terms-hint" class="{{ $hintClass }}">{{ __('orders.header.payment_terms_hint') }}</p>
            @error('paymentTermsDays') <p id="{{ $p }}-payment-terms-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
        </div>

        {{-- Delivery address --}}
        <div data-field="delivery">
            <label for="{{ $p }}-delivery" class="{{ $labelClass }}">{{ __('orders.header.delivery') }}</label>
            <select id="{{ $p }}-delivery" wire:model.live="deliveryAddressId" class="{{ $inputClass }} cursor-pointer" {!! $invalid('deliveryAddressId', $p.'-delivery') !!}>
                <option value="">{{ __('orders.header.pickup') }}</option>
                @foreach ($this->addresses as $address)
                    <option value="{{ $address->id }}" wire:key="{{ $p }}-address-{{ $address->id }}">{{ $address->address }}{{ $address->type === \App\Enums\AddressType::Delivery && $address->is_default ? ' ★' : '' }}</option>
                @endforeach
            </select>
            @error('deliveryAddressId') <p id="{{ $p }}-delivery-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
        </div>

        {{-- Internal note --}}
        <div data-field="notes">
            <label for="{{ $p }}-notes" class="{{ $labelClass }}">
                {{ __('crm.offer_ui.notes_internal') }} <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge>
            </label>
            <textarea id="{{ $p }}-notes" wire:model.live.debounce.500ms="notes" rows="3" maxlength="2000" aria-describedby="{{ $p }}-notes-hint{{ $errors->has('notes') ? ' '.$p.'-notes-error' : '' }}"
                      @if ($errors->has('notes')) aria-invalid="true" @endif
                      class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:text-[13px]"></textarea>
            <p id="{{ $p }}-notes-hint" class="{{ $hintClass }}">{{ __('orders.header.notes_hint') }}</p>
            @error('notes') <p id="{{ $p }}-notes-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
        </div>
    </div>
</div>
