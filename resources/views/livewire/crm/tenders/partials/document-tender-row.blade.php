{{--
    The "Tender" row of an offer / order panel (S15 spec screen 9): "Lot … · platform", a link only with tenders.view
    + the tender in scope; else plain text (no title, no status). $info = TenderView::forDocument().
--}}
@if ($info)
    <dt class="text-ink-soft">{{ __('tenders_ui.offer_page.row') }}</dt>
    <dd class="break-words" data-detail="tender">
        @if ($info['url'])
            <a href="{{ $info['url'] }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0" data-tender-link>{{ $info['label'] }}</a>
        @else
            <span data-tender-plain>{{ $info['label'] }}</span>
        @endif
        @if ($info['sub'])<span class="block text-[12.5px] text-ink-soft">{{ $info['sub'] }}</span>@endif
    </dd>
@endif
