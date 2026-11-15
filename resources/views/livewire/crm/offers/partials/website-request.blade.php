{{--
    Website request notices (S4), above the offer's commands: the client is a pending (unverified) company → Send is
    blocked until the registration is approved ("Open registration"); the requester is a pending contact of an
    approved client → "Confirm as contact" (customers.manage) makes them a Send recipient.
--}}
@if ($offer->isFromWebsite() && $offer->status === \App\Enums\OfferStatus::Draft)
    @php($awaitsVerification = $offer->awaitsClientVerification())
    @php($registration = $awaitsVerification ? $offer->company?->registrations()->pending()->latest('id')->first() : null)
    @php($pendingRequester = $awaitsVerification ? null : \App\Services\Registrations\WebsiteDrafts::pendingRequesterLink($offer))

    @if ($awaitsVerification)
        <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="status" data-verify-client>
            <p class="font-semibold">{{ __('website.crm.offer.unverified_title') }}</p>
            <p id="verify-client-{{ $offer->id }}" class="mt-0.5">{{ __('website.crm.errors.verify_first') }}</p>
            @if ($registration && auth()->user()->can('registrations.view'))
                <a href="{{ route('crm.registrations', ['registration' => $registration->id]) }}" data-action="open-registration"
                   class="mt-1 inline-flex min-h-11 items-center font-semibold underline sm:min-h-0">{{ __('website.crm.offer.open_registration') }}</a>
            @endif
        </div>
    @elseif ($pendingRequester)
        <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg" role="status" data-pending-requester>
            <p>{{ __('website.crm.offer.pending_contact', ['name' => $offer->requester?->name ?? '—', 'phone' => \App\Services\Settings\CompanyDetails::formatPhone($offer->requester?->phone) ?? '—']) }}</p>
            @can('customers.manage')
                <button type="button" data-action="confirm-requester"
                        x-on:click="$store.confirm.ask({
                            title: {{ \Illuminate\Support\Js::from(__('website.crm.offer.confirm_contact_title', ['name' => $offer->requester?->name ?? '—'])) }},
                            body: {{ \Illuminate\Support\Js::from(__('website.crm.offer.confirm_contact_body', ['company' => $offer->company?->displayName() ?? '—'])) }},
                            confirm: {{ \Illuminate\Support\Js::from(__('website.crm.offer.confirm_contact')) }},
                            trigger: $el,
                            action: () => $wire.confirmRequesterContact(),
                        })"
                        class="mt-1 inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('website.crm.offer.confirm_contact') }}</button>
            @endcan
        </div>
    @endif
@endif
