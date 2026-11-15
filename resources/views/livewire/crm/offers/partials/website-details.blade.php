{{-- Website request details (S4) as <dt>/<dd> pairs for an offer panel's Details list. --}}
@if ($offer->isFromWebsite())
    <dt class="text-ink-soft">{{ __('website.crm.offer.source') }}</dt>
    <dd><x-crm.badge tone="info" data-website-source>{{ __('website.crm.offer.from_website') }}</x-crm.badge></dd>
    @if ($offer->requester)
        <dt class="text-ink-soft">{{ __('website.crm.offer.requester') }}</dt>
        <dd class="break-words" data-detail="requester">
            {{ $offer->requester->name }}
            @if ($offer->requester->phone)
                · <a href="tel:+{{ $offer->requester->phone }}" class="text-primary hover:underline">{{ \App\Services\Settings\CompanyDetails::formatPhone($offer->requester->phone) }}</a>
                @if ($offer->requester->phone_verified_at === null)
                    <x-crm.badge tone="warn">{{ __('website.crm.offer.phone_unverified') }}</x-crm.badge>
                @endif
            @endif
        </dd>
    @endif
    @if ($offer->contact_preference)
        <dt class="text-ink-soft">{{ __('website.crm.offer.contact_preference') }}</dt>
        <dd data-detail="contact-preference">{{ $offer->contact_preference->label() }}</dd>
    @endif
    @if ($offer->delivery_choice)
        <dt class="text-ink-soft">{{ __('website.crm.offer.delivery') }}</dt>
        <dd class="break-words" data-detail="delivery">
            {{ $offer->delivery_choice->label() }}
            @if ($offer->delivery_choice === \App\Enums\OfferDeliveryChoice::Address)
                <div class="text-ink-soft">{{ collect([$offer->delivery_region?->label(), $offer->delivery_address])->filter()->implode(', ') }}</div>
            @endif
        </dd>
    @endif
    @if (filled($offer->customer_notes))
        <dt class="text-ink-soft">{{ __('website.crm.offer.customer_notes') }}</dt>
        <dd class="break-words whitespace-pre-line" data-detail="customer-notes">{{ $offer->customer_notes }}</dd>
    @endif
@endif
