{{--
    The Taklif card (spec screen 4 notes): none (create / link) · draft or sent (link, status, total, validity, manager;
    Replace / Unlink in preparing, Replace only in submitted) · accepted (who accepted + the order) · rejected / expired
    · can't open (§2.5: number + status as plain text, no total, no lines). Phones: header actions in ⋮ and the primary
    next command repeated at the bottom (D10).
--}}
@php($S = \App\Enums\TenderStatus::class)
@php($O = \App\Enums\OfferStatus::class)
@php($D = \App\Livewire\Crm\Tenders\TenderDialogs::class)
@php($V = \App\Services\Tenders\TenderView::class)
@php($open = in_array($tender->status, [$S::Preparing, $S::Submitted], true))
@php($canWork = $editor && $open && $refusals['close'] === null)
@php($canReplace = $canWork && $offer !== null)
@php($canUnlink = $canWork && $offer !== null && $tender->status === $S::Preparing)
@php($canLink = $editor && $tender->status === $S::Preparing && $offer === null)
{{-- Review m3: nothing to link → the command is blocked with the reason, no empty dialog. --}}
@php($linkRefusal = $canReplace || $canLink ? $D::linkRefusal($tender, $offer, auth()->user()) : null)
@php($canCreateOffer = $canLink && auth()->user()->can('create', \App\Models\Offer::class) && $tender->company?->isActiveClient())
@php($btn = 'inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[13px]')
@php($btnDanger = 'inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-red-200 bg-white px-3 text-[15px] font-semibold text-red-600 hover:bg-bad-bg sm:min-h-8 sm:text-[13px]')
<section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="tender-offer-title" data-offer-card>
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
        <h2 id="tender-offer-title" class="text-[15px] font-bold">{{ __('tenders_ui.offer.title') }}</h2>
        @if ($canReplace || $canUnlink || ($offer && $offerOpen))
            <div class="ml-auto hidden gap-2 sm:flex">
                @if ($canReplace && $linkRefusal === null)<button type="button" class="{{ $btn }}" x-on:click="{{ $D::link($tender, $offer, auth()->user(), $stamp) }}" data-action="replace-offer">{{ __('tenders_ui.offer.replace') }}</button>
                @elseif ($canReplace)<button type="button" class="{{ $btn }} cursor-not-allowed opacity-60" aria-disabled="true" aria-describedby="why-link" title="{{ $linkRefusal }}" data-action="replace-offer">{{ __('tenders_ui.offer.replace') }}</button>@endif
                @if ($canUnlink)<button type="button" class="{{ $btnDanger }}" x-on:click="{{ $D::unlink($offer, $stamp) }}" data-action="unlink-offer">{{ __('tenders_ui.offer.unlink') }}</button>@endif
            </div>
            <x-crm.row-menu class="ml-auto sm:hidden" :label="__('tenders_ui.offer.actions')">
                @if ($offer && $offerOpen)
                    <x-crm.row-menu-item x-on:click="window.location.assign({{ \Illuminate\Support\Js::from(route('crm.offers.show', $offer)) }})">{{ __('tenders_ui.offer.open') }}</x-crm.row-menu-item>
                @endif
                @if ($canReplace && $linkRefusal === null)<x-crm.row-menu-item x-on:click="{{ $D::link($tender, $offer, auth()->user(), $stamp) }}">{{ __('tenders_ui.offer.replace') }}</x-crm.row-menu-item>@endif
                @if ($canUnlink)<x-crm.row-menu-item danger x-on:click="{{ $D::unlink($offer, $stamp) }}">{{ __('tenders_ui.offer.unlink') }}</x-crm.row-menu-item>@endif
            </x-crm.row-menu>
        @endif
    </div>

    <div class="px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
        @if ($linkRefusal !== null)
            <p id="why-link" class="mb-3 text-[12.5px] text-ink-soft" data-link-refusal>{{ $linkRefusal }}</p>
        @endif
        @if ($offer === null)
            <div class="py-2 text-center" data-offer-none>
                <p class="text-[14px] font-bold">{{ __('tenders_ui.offer.none_title') }}</p>
                <p class="mx-auto mt-1 max-w-md leading-relaxed text-ink-soft">{{ __('tenders_ui.offer.none_body') }}</p>
                @if ($canLink)
                    <div class="mt-3 flex flex-col justify-center gap-2 sm:flex-row">
                        @if ($canCreateOffer)
                            <a href="{{ route('crm.offers.create', ['client' => $tender->company_id, 'tender' => $tender->id]) }}" data-action="create-offer"
                               class="inline-flex min-h-11 items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('tenders_ui.offer.create') }}</a>
                        @endif
                        @if ($linkRefusal === null)
                            <button type="button" class="{{ $btn }} sm:min-h-9" x-on:click="{{ $D::link($tender, null, auth()->user(), $stamp) }}" data-action="link-offer">{{ __('tenders_ui.offer.link') }}</button>
                        @else
                            <button type="button" class="{{ $btn }} cursor-not-allowed opacity-60 sm:min-h-9" aria-disabled="true" aria-describedby="why-link" data-action="link-offer">{{ __('tenders_ui.offer.link') }}</button>
                        @endif
                    </div>
                @endif
            </div>
        @elseif (! $offerOpen && ! $offer->trashed())
            <div class="flex flex-wrap items-start gap-3 rounded-[11px] border border-line bg-canvas px-3 py-3" data-offer-cannot-open>
                <div class="min-w-0 flex-1">
                    <span class="font-mono font-semibold">{{ $offer->number }}</span> <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
                    <p class="mt-1 text-ink-soft">{{ __('tenders_ui.offer.cannot_open', ['name' => $offer->manager?->name ?? $offer->creator?->name ?? '—']) }}</p>
                </div>
            </div>
            @if ($editor && $open)
                <p class="mt-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-warn-fg">{{ __('tenders_ui.offer.cannot_open_alert', ['name' => $offer->manager?->name ?? $offer->creator?->name ?? '—']) }}</p>
            @endif
        @else
            @php($acceptedEntry = $offer->status === $O::Accepted ? $offer->statusHistory()->whereNull('event')->where('to_status', $O::Accepted->value)->latest('id')->first() : null)
            <div class="flex flex-wrap items-start gap-3 rounded-[11px] border border-line bg-canvas px-3 py-3" data-offer-box>
                <div class="min-w-0 flex-1">
                    @if ($offer->trashed())
                        <span class="font-mono font-semibold">{{ $offer->number }}</span>
                    @else
                        <a href="{{ route('crm.offers.show', $offer) }}" class="font-mono font-semibold text-primary hover:underline">{{ $offer->number }}</a>
                    @endif
                    <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
                    @if ($offer->trashed())
                        <p class="mt-1 text-bad-fg">{{ __('tenders_ui.offer.deleted', ['offer' => $offer->number]) }}</p>
                    @elseif ($offer->status === $O::Accepted)
                        <p class="mt-1 text-ink-soft">
                            @if ($acceptedEntry?->source === \App\Enums\StatusChangeSource::CustomerLink)
                                {{ __('tenders_ui.offer.accepted_by', ['name' => $acceptedEntry->meta['customer_name'] ?? '—', 'date' => $V::moment($acceptedEntry->created_at)]) }}
                            @else
                                {{ __('tenders_ui.offer.accepted_via_tender', ['date' => $acceptedEntry?->created_at?->format('d.m.Y') ?? '—']) }}
                            @endif
                        </p>
                        @if ($order)
                            <p class="mt-0.5">
                                @if (! $order->trashed() && auth()->user()->can('view', $order))
                                    {!! __('tenders_ui.offer.order', ['order' => '<a href="'.e(route('crm.orders.show', $order)).'" class="font-mono font-semibold text-primary hover:underline">'.e($order->number).'</a>']) !!}
                                @else
                                    {{ __('tenders_ui.offer.order', ['order' => $order->number]) }}
                                @endif
                                <x-crm.badge :tone="$order->status->tone()">{{ $order->status->label() }}</x-crm.badge>
                            </p>
                        @endif
                    @else
                        <p class="mt-1 text-ink-soft">
                            {{ collect([
                                trans_choice('tenders_ui.offer.lines', $offer->items_count, ['n' => $offer->items_count]),
                                $offer->language ? __('tenders_ui.offer.language', ['lang' => config('crm.locale_names.'.$offer->language)]) : null,
                            ])->filter()->implode(' · ') }}
                            <span class="block">{{ collect([
                                $offer->valid_until ? __('tenders_ui.offer.valid', ['date' => $offer->valid_until->format('d.m.Y')]) : null,
                                $offer->manager ? __('tenders_ui.offer.manager', ['name' => $offer->manager->name]) : null,
                            ])->filter()->implode(' · ') }}</span>
                        </p>
                    @endif
                </div>
                @unless ($offer->trashed())
                    <div class="text-right">
                        <x-crm.money :amount="$offer->total" :currency="false" class="text-base font-bold" />
                        <span class="block text-[11.5px] text-ink-soft">{{ __('tenders_ui.offer.vat') }}</span>
                    </div>
                @endunless
            </div>
            @if ($offer->status === $O::Draft && $tender->status === $S::Preparing)
                <p class="mt-3 text-ink-soft" data-offer-draft-note>ⓘ {{ __('tenders_ui.offer.draft_note') }}</p>
            @elseif ($offer->status === $O::Expired || ($offer->status === $O::Sent && $offer->valid_until?->lt(today())))
                <p class="mt-3 text-warn-fg">{{ __('tenders_ui.offer.expired_note') }}</p>
            @endif
            @unless ($offer->trashed())
                <div class="mt-3 hidden flex-wrap gap-2 sm:flex">
                    <a href="{{ route('crm.offers.show', $offer) }}" class="{{ $btn }} sm:min-h-9">{{ __('tenders_ui.offer.open') }}</a>
                    @if ($offer->status === $O::Draft && auth()->user()->can('update', $offer))
                        <a href="{{ route('crm.offers.edit', $offer) }}" class="{{ $btn }} sm:min-h-9">{{ __('tenders_ui.offer.edit_lines') }}</a>
                    @endif
                </div>
            @endunless
        @endif

        {{-- D10: the primary next command on phones, so it doesn't need the drawer. --}}
        @if ($editor && $tender->status === $S::Preparing && $offer !== null && $refusals['submit'] === null && ! ($offer->status === $O::Draft && $refusals['send'] !== null))
            <div class="mt-3 flex flex-col gap-2 min-[1100px]:hidden" data-phone-next>
                <button type="button" x-on:click="{{ $D::submit($tender, $offer, $stamp) }}" class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark">{{ __('tenders_ui.commands.submit') }}</button>
                @if ($offerOpen)<a href="{{ route('crm.offers.show', $offer) }}" class="{{ $btn }} sm:hidden">{{ __('tenders_ui.offer.open') }}</a>@endif
            </div>
        @elseif ($editor && $tender->status === $S::Preparing && $offer !== null && ($refusals['submit'] ?? $refusals['send']) !== null)
            <p class="mt-3 rounded-[11px] bg-canvas px-3 py-2 text-[12.5px] text-ink-soft min-[1100px]:hidden" data-phone-blocked>{{ $refusals['submit'] ?? $refusals['send'] }}</p>
        @elseif ($editor && $tender->status === $S::Submitted && $offer !== null && $refusals['won'] === null)
            <div class="mt-3 min-[1100px]:hidden" data-phone-next>
                <button type="button" x-on:click="{{ $D::won($tender, $offer, $liveOrder, $stamp) }}" class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark">{{ __('tenders_ui.commands.won') }}</button>
            </div>
        @endif
    </div>
</section>
