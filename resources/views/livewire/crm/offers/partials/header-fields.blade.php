{{--
    The offer header fields (EditsOfferHeader), shared by step 1 of a new offer and the header editor in the draft's
    panel. $p: id prefix ('c' step 1, 'h' panel). $compact: the panel version (one column, recipient as a select).
    Client and product searches start after 3 characters (user, 2026-10-20). 16px inputs and 44px targets on phones.
--}}
@php($compact = $compact ?? false)
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($labelClass = 'mb-1 flex flex-wrap items-center gap-1.5 text-sm font-semibold sm:text-[12.5px]')
@php($hintClass = 'mt-1 text-[12.5px] text-ink-soft')
@php($errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg')
@php($localeNames = config('crm.locale_names'))
@php($company = $this->company)
@php($defaultContactId = $company?->default_contact_user_id)
@php($currentTemplate = $this->templates->firstWhere('id', $templateId))
@php($invalid = fn (string $field, string $id) => $errors->has($field) ? 'aria-invalid=true aria-describedby='.$id.'-error' : '')

<div @class(['grid gap-x-6 gap-y-5', 'lg:grid-cols-2' => ! $compact])>
    <div class="flex min-w-0 flex-col gap-5">
        @unless ($compact)
            <h2 class="-mb-2 text-[15px] font-bold">{{ __('crm.offer_editor.client_and_recipient') }}</h2>
        @endunless

        {{-- Client --}}
        <div data-field="client">
            @if ($company)
                <div class="{{ $labelClass }}">{{ __('crm.offers.form.client') }}</div>
                <div class="rounded-[11px] border border-line bg-canvas px-3 py-2.5" data-client-summary>
                    <div class="font-semibold break-words">{{ $company->displayName() }}</div>
                    <div class="text-sm break-words text-ink-soft sm:text-[12.5px]">
                        {{ $company->legal_name }} · {{ $company->tax_id ?? '—' }}
                    </div>
                    @unless ($compact)
                        <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px] text-ink-soft">
                            @if ($company->manager)<span>{{ __('crm.offer_editor.manager', ['name' => $company->manager->name]) }}</span>@endif
                            <span>{{ $company->priceType ? __('crm.offer_editor.card_price_type', ['type' => $company->priceType->name]) : __('crm.offer_editor.card_no_price_type') }}</span>
                            @if ($this->clientAgreement)<span class="font-semibold text-info-fg">{{ __('crm.offer_editor.agreement', ['number' => $this->clientAgreement->number]) }}</span>@endif
                        </div>
                    @endunless
                    @if ($this->lockedClientId() === null)
                        <button type="button" wire:click="changeClient" id="{{ $p }}-change-client"
                                class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[12.5px]">
                            {{ __('crm.offers.form.change_client') }}
                        </button>
                    @else
                        <p class="mt-2 text-[12.5px] text-ink-soft" data-client-locked>{{ property_exists($this, 'tenderId') && $this->tenderId ? __('tenders_ui.offer_page.client_locked') : __('website.crm.offer.client_locked') }}</p>
                    @endif
                </div>
            @else
                <label for="{{ $p }}-client-search" class="{{ $labelClass }}">{{ __('crm.offers.form.client') }}</label>
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary" data-guard-ignore>
                    <x-crm.icon name="search" :size="14" />
                    {{-- Typing marks the shown results stale (greyed, not clickable) until the server answers. --}}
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
                                        {{ $client->tax_id ?? '—' }} · {{ $client->priceType?->name ?? __('crm.offer_editor.card_no_price_type') }} · {{ trans_choice('crm.offer_editor.contacts_count', $client->contacts_count, ['count' => $client->contacts_count]) }}@if ($client->manager) · {{ $client->manager->name }}@endif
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

        {{-- Recipient --}}
        @if ($company)
            <div data-field="recipient">
                @if ($this->contacts->isEmpty())
                    <div class="{{ $labelClass }}">{{ __('crm.offer_ui.recipient') }}</div>
                    <div class="rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-no-contacts>
                        {{ __('crm.offer_ui.no_contacts') }} {{ __('crm.offer_editor.no_contacts_continue') }}
                        @if (Route::has('crm.customers'))
                            <a href="{{ route('crm.customers') }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_editor.open_client_card') }} ↗</a>
                        @endif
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

        {{-- Valid until --}}
        <div data-field="valid-until">
            <label for="{{ $p }}-valid-until" class="{{ $labelClass }}">{{ __('crm.offers.valid_until') }}</label>
            <input id="{{ $p }}-valid-until" type="date" wire:model.live.debounce.500ms="validUntil" min="{{ today()->toDateString() }}" class="{{ $inputClass }}" {!! $invalid('validUntil', $p.'-valid-until') !!}>
            @error('validUntil') <p id="{{ $p }}-valid-until-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
            @unless ($compact)
                <p class="{{ $hintClass }}">{{ __('crm.offer_editor.valid_until_hint', ['days' => $validityDays ?? 14]) }}</p>
            @endunless
        </div>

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
                <p class="mt-1 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-price-type-required>
                    {{ __('crm.offer_ui.price_type_missing') }}
                    @if (Route::has('crm.customers'))
                        <a href="{{ route('crm.customers') }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_editor.set_on_card') }} ↗</a>
                    @endif
                </p>
            @endif
        </div>

        {{-- Language --}}
        <div data-field="language">
            <label for="{{ $p }}-language" class="{{ $labelClass }}">{{ __('crm.offer_ui.language') }}</label>
            <select id="{{ $p }}-language" wire:model.live="language" class="{{ $inputClass }} cursor-pointer" @if ($this->templateProblem) aria-describedby="{{ $p }}-template-warning" @endif {!! $invalid('language', $p.'-language') !!}>
                @foreach ($localeNames as $code => $name)
                    <option value="{{ $code }}" lang="{{ $code }}" wire:key="{{ $p }}-language-{{ $code }}">{{ $name }}</option>
                @endforeach
            </select>
            @error('language') <p id="{{ $p }}-language-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
            <p class="{{ $hintClass }}" data-language-mode>{{ $languageChosen || $contactUserId === null ? __('crm.offer_editor.language_chosen') : __('crm.offer_editor.language_follows') }}</p>
        </div>

        {{-- Template, with the language completeness warning (warns, never blocks here) --}}
        <div data-field="template">
            <label for="{{ $p }}-template" class="{{ $labelClass }}">{{ __('crm.offer_ui.template') }}</label>
            @if ($this->templates->isEmpty())
                <p class="rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg">{{ __('crm.offer_editor.no_templates') }}</p>
            @else
                <select id="{{ $p }}-template" wire:model.live="templateId" class="{{ $inputClass }} cursor-pointer" @if ($this->templateProblem) aria-describedby="{{ $p }}-template-warning" @endif {!! $invalid('templateId', $p.'-template') !!}>
                    @foreach ($this->templates as $template)
                        @php($languages = collect($template->completeLanguages())->map(fn ($code) => strtoupper($code))->implode(', '))
                        <option value="{{ $template->id }}" wire:key="{{ $p }}-template-{{ $template->id }}">{{ $template->name }} — {{ $languages !== '' ? $languages : __('crm.offer_ui.template_no_languages') }}</option>
                    @endforeach
                </select>
                @unless ($compact)
                    <p class="{{ $hintClass }}">{{ __('crm.offer_editor.template_hint') }}</p>
                @endunless
            @endif
            @error('templateId') <p id="{{ $p }}-template-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
            @if ($this->templateProblem)
                <div id="{{ $p }}-template-warning" class="mt-1 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-template-warning>
                    <p><b>{{ $this->templateProblem }}</b> {{ __('crm.offer_editor.template_warning_hint') }}</p>
                    <div class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1">
                        @foreach ($currentTemplate?->completeLanguages() ?? [] as $code)
                            <button type="button" wire:click="$set('language', '{{ $code }}')" wire:key="{{ $p }}-fix-language-{{ $code }}"
                                    class="inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_switch_language', ['language' => $localeNames[$code]]) }}</button>
                        @endforeach
                        <button type="button" x-on:click="document.getElementById(@js($p.'-template'))?.focus()"
                                class="inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_choose_template') }}</button>
                        @if ($currentTemplate && ! $currentTemplate->trashed())
                            @can('settings.manage')
                                <a href="{{ route('crm.settings.offer-templates.edit', $currentTemplate) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('crm.offer_ui.fix_fill_texts', ['language' => $localeNames[$language] ?? $language]) }} ↗</a>
                            @else
                                <span>{{ __('crm.offer_ui.ask_admin', ['language' => $localeNames[$language] ?? $language, 'template' => $currentTemplate->name]) }}</span>
                            @endcan
                        @endif
                    </div>
                </div>
            @endif
        </div>

        {{-- Internal note --}}
        <div data-field="notes">
            <label for="{{ $p }}-notes" class="{{ $labelClass }}">
                {{ __('crm.offer_ui.notes_internal') }} <x-crm.badge tone="muted">{{ __('crm.offer_ui.internal') }}</x-crm.badge>
            </label>
            <textarea id="{{ $p }}-notes" wire:model.live.debounce.500ms="notes" rows="3" maxlength="2000" aria-describedby="{{ $p }}-notes-hint{{ $errors->has('notes') ? ' '.$p.'-notes-error' : '' }}"
                      @if ($errors->has('notes')) aria-invalid="true" @endif
                      class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:text-[13px]"></textarea>
            <p id="{{ $p }}-notes-hint" class="{{ $hintClass }}">{{ __('crm.offer_editor.notes_hint') }}</p>
            @error('notes') <p id="{{ $p }}-notes-error" class="{{ $errorClass }}">{{ $message }}</p> @enderror
        </div>
    </div>
</div>
