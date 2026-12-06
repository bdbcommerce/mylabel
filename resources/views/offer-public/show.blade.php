@extends('offer-public.layout')

{{--
    A sent, valid offer: the A4 document (the same partial as print and PDF) with a sticky summary card on desktop,
    a compact one-row-lines layout below 860px. Accept opens a confirmation dialog (works without JS: ?accept=1).
    Never shows notes, price type, price sources, agreement, history, stock or internal ids.
--}}
@php($doc = \App\Services\Documents\OfferDocument::class)
@php($vatTotal = collect($vatByRate)->sum())
@php($vatLabel = collect($vatByRate)->keys()->map(fn ($rate) => __('offer_document.vat_line', ['rate' => $rate]))->implode(', '))
@php($daysText = $daysLeft !== null && $daysLeft >= 0 ? trans_choice('offer_document.page_ui.days_left', $daysLeft, ['count' => $daysLeft]) : null)
@php($pdfUrl = route('offers.public.pdf', ['link' => $link]))
@php($phone = \App\Services\Settings\CompanyDetails::formatPhone($managerPhone))
@php($canAccept = ! $isStaff)
@php($firstInvalid = collect(['customer_name', 'customer_phone'])->first(fn (string $field): bool => $errors->has($field)))

@section('content')
    @if ($isStaff)
        <div class="banner" role="note">{{ __('offer_document.page_ui.staff_banner') }}</div>
    @endif

    @include('offer-public.letterhead')

    <div class="strip">
        <div class="strip-row">
            <span>{{ $texts['title'] }} <b>{{ __('offer_document.number') }} {{ $offer->number }}</b>@if ($date) · {{ $date }}@endif</span>
            <span>{!! __('offer_document.page_ui.prepared_for', ['client' => '<b>'.e($client?->legal_name).'</b>']) !!}</span>
        </div>
    </div>

    {{-- Desktop / tablet: the A4 document and the summary card. --}}
    <main class="pro-body">
        <div class="sheet">@include('offer-document.sheet')</div>

        <aside class="side" aria-label="{{ __('offer_document.page_ui.summary') }}">
            <div class="card">
                <div class="lbl">{{ __('offer_document.page_ui.summary') }}</div>
                <div class="sum-total">{{ $doc::money($total) }} <span>{{ __('offer_document.currency') }}</span></div>
                @foreach ($vatByRate as $rate => $vat)
                    <div class="muted" style="font-size: 14px">{{ __('offer_document.vat_line', ['rate' => $rate]) }}: {{ $doc::money($vat) }} {{ __('offer_document.currency') }}</div>
                @endforeach
                <dl class="kv">
                    <dt>{{ __('offer_document.page_ui.items') }}</dt><dd>{{ $items->count() }}</dd>
                    @if ($validUntil)
                        <dt>{{ __('offer_document.valid_until') }}</dt><dd>{{ $validUntil }}@if ($daysText)<br><span class="muted" style="font-size: 13px">{{ $daysText }}</span>@endif</dd>
                    @endif
                    @if ($texts['payment_terms'])
                        <dt>{{ __('offer_document.page_ui.payment') }}</dt><dd>{{ \Illuminate\Support\Str::limit($texts['payment_terms'], 80) }}</dd>
                    @endif
                </dl>
                @if ($canAccept)
                    <a class="btn solid full" href="?accept=1#accept" data-open-accept>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>{{ __('offer_document.page_ui.accept') }}</a>
                @endif
                <div class="two">
                    <a class="btn" href="{{ $pdfUrl }}">{{ __('offer_document.page_ui.pdf') }}</a>
                    <button class="btn" type="button" data-print>{{ __('offer_document.page_ui.print') }}</button>
                </div>
                <p class="fine">{{ __('offer_document.page_ui.no_payment_here') }}</p>
            </div>
            @include('offer-public.manager-card')
        </aside>
    </main>

    {{-- Phones: compact layout, lines still one row each, actions in a bottom bar. --}}
    <main class="compact">
        <div class="card">
            <div class="lbl">{{ $texts['title'] }}</div>
            <h1 style="margin: 2px 0 0; font-size: 21px">{{ __('offer_document.number') }} {{ $offer->number }}</h1>
            @if ($date)<div class="muted">{{ $date }}</div>@endif
            @if ($validUntil)
                <div style="margin-top: 8px; font-size: 14.5px">{{ __('offer_document.valid_until') }}: <b>{{ $validUntil }}</b>@if ($daysText) · {{ $daysText }}@endif</div>
            @endif
            <div style="margin-top: 10px; font-size: 14.5px"><span class="muted">{{ __('offer_document.buyer') }}:</span><br><b>{{ $client?->legal_name }}</b></div>
        </div>
        <div class="card" style="background: #eef2ff; border-color: #c7d2fe">
            <div class="ttl-row"><span>{{ __('offer_document.total') }}</span><b style="font-size: 20px; white-space: nowrap">{{ $doc::money($total) }} {{ __('offer_document.currency') }}</b></div>
            @foreach ($vatByRate as $rate => $vat)
                <div class="ttl-row muted" style="font-size: 14px"><span>{{ __('offer_document.vat_line', ['rate' => $rate]) }}</span><span>{{ $doc::money($vat) }} {{ __('offer_document.currency') }}</span></div>
            @endforeach
        </div>
        @if ($texts['intro'])
            <p style="margin: 2px 2px 0; white-space: pre-line">{{ $texts['intro'] }}</p>
        @endif
        <div class="lbl" style="margin-top: 4px">{{ __('offer_document.page_ui.products', ['count' => $items->count()]) }}</div>
        <div class="card" style="padding: 6px 8px">@include('offer-public.lines')</div>
        <div class="card">
            @if ($columns['discount'] && $discount > 0)
                <div class="ttl-row"><span class="muted">{{ __('offer_document.gross') }}</span><span>{{ $doc::money($gross) }} {{ __('offer_document.currency') }}</span></div>
                <div class="ttl-row"><span class="muted">{{ __('offer_document.discount') }}</span><span>−{{ $doc::money($discount) }} {{ __('offer_document.currency') }}</span></div>
            @endif
            <div class="ttl-row" style="font-weight: 800; font-size: 17px"><span>{{ __('offer_document.total') }}</span><span>{{ $doc::money($total) }} {{ __('offer_document.currency') }}</span></div>
        </div>
        @foreach (['payment_terms', 'delivery', 'warranty'] as $field)
            @if ($texts[$field])
                <details class="term" @if ($loop->first) open @endif><summary>{{ __("offer_document.terms.{$field}") }}</summary><p>{{ $texts[$field] }}</p></details>
            @endif
        @endforeach
        @include('offer-public.manager-card')
        <div class="muted" style="font-size: 13px; text-align: center; padding: 4px 8px">
            {{ $company->get('legal_name') }}@if ($company->get('tax_id')) · {{ __('offer_document.tin') }} {{ $company->get('tax_id') }}@endif
            {{-- No signatory and no director (user 2026-12-06: the company has none): no dangling "Director:" label. --}}
            @if ($texts['position'] && filled($signatoryName = $signatory ?? $company->get('director_name')))<br>{{ $texts['position'] }}: {{ $signatoryName }}@endif
        </div>
    </main>

    <nav class="m-bar" aria-label="{{ __('offer_document.page_ui.summary') }}">
        <button class="btn" type="button" data-print>{{ __('offer_document.page_ui.print') }}</button>
        <a class="btn" href="{{ $pdfUrl }}">{{ __('offer_document.page_ui.pdf_short') }}</a>
        @if ($canAccept)
            <a class="btn solid" href="?accept=1#accept" data-open-accept>{{ __('offer_document.page_ui.accept_short') }}</a>
        @else
            <a class="btn" href="tel:+{{ $managerPhone }}">{{ __('offer_document.page_ui.call_short') }}</a>
        @endif
    </nav>

    <footer class="foot">
        <div class="foot-row">
            <span>{{ $company->get('legal_name') }}@if ($company->get('tax_id')) · {{ __('offer_document.tin') }} {{ $company->get('tax_id') }}@endif @if ($company->get('address')) · {{ $company->get('address') }}@endif</span>
            <span>{{ __('offer_document.page_ui.personal_link') }}</span>
        </div>
    </footer>

    @if ($canAccept)
        <dialog id="accept" aria-labelledby="accept-title" aria-describedby="accept-intro" @if ($confirmOpen) data-open-on-load @endif>
            <form method="POST" action="{{ route('offers.public.accept', ['link' => $link]) }}" novalidate data-accept-form>
                @csrf
                <h2 id="accept-title">{{ __('offer_document.accept.title', ['number' => $offer->number]) }}</h2>
                <p id="accept-intro" class="muted" style="margin: 0">{{ __('offer_document.accept.intro') }}</p>
                <div class="sum-box">
                    <div class="muted" style="font-size: 14px">{{ __('offer_document.accept.total', ['count' => $items->count()]) }}</div>
                    <div class="tt">{{ $doc::money($total) }} {{ __('offer_document.currency') }}</div>
                    @foreach ($vatByRate as $rate => $vat)
                        <div class="muted" style="font-size: 14px">{{ __('offer_document.vat_line', ['rate' => $rate]) }}: {{ $doc::money($vat) }} {{ __('offer_document.currency') }}</div>
                    @endforeach
                </div>
                <div @class(['fld', 'err' => $errors->has('customer_name')])>
                    <label for="acc-name">{{ __('offer_document.accept.name') }} <span class="req" aria-hidden="true">*</span></label>
                    <input id="acc-name" name="customer_name" type="text" autocomplete="name" required maxlength="100" value="{{ old('customer_name') }}" @if ($firstInvalid === 'customer_name') autofocus @endif
                           @error('customer_name') aria-invalid="true" aria-describedby="acc-name-e" @enderror>
                    @error('customer_name')<div class="em" id="acc-name-e" role="alert">{{ $message }}</div>@enderror
                </div>
                <div @class(['fld', 'err' => $errors->has('customer_phone')])>
                    <label for="acc-phone">{{ __('offer_document.accept.phone') }} <span class="req" aria-hidden="true">*</span></label>
                    <input id="acc-phone" name="customer_phone" type="tel" inputmode="tel" autocomplete="tel" required maxlength="32" value="{{ old('customer_phone', '+998 ') }}" @if ($firstInvalid === 'customer_phone') autofocus @endif
                           aria-describedby="acc-phone-h @error('customer_phone') acc-phone-e @enderror" @error('customer_phone') aria-invalid="true" @enderror>
                    <div class="muted" id="acc-phone-h" style="font-size: 13px; margin-top: 3px">{{ __('offer_document.accept.phone_hint') }}</div>
                    @error('customer_phone')<div class="em" id="acc-phone-e" role="alert">{{ $message }}</div>@enderror
                </div>
                <p class="muted" style="font-size: 13.5px; margin: 4px 0 0">{{ __('offer_document.accept.agree') }}</p>
                <div class="acts">
                    <button class="btn" type="button" data-close-accept>{{ __('offer_document.accept.cancel') }}</button>
                    <button class="btn solid" type="submit" data-confirm-label="{{ __('offer_document.accept.confirming') }}">{{ __('offer_document.accept.confirm') }}</button>
                </div>
            </form>
        </dialog>
    @endif

    <script>
        (() => {
            document.querySelectorAll('[data-print]').forEach((button) => button.addEventListener('click', () => window.print()));

            document.querySelectorAll('.lt .nm').forEach((button) => button.addEventListener('click', () => {
                const more = document.getElementById(button.getAttribute('aria-controls'));
                const open = button.getAttribute('aria-expanded') !== 'true';
                button.setAttribute('aria-expanded', String(open));
                more.hidden = ! open;
            }));

            const dialog = document.getElementById('accept');
            if (! dialog || typeof dialog.showModal !== 'function') { return; }
            let opener = null;
            const open = (trigger) => {
                opener = trigger;
                dialog.showModal();
                const field = dialog.querySelector('[aria-invalid="true"]') || dialog.querySelector('#acc-name');
                field.focus();
                // An old "#accept" link: drop the fragment and re-assert focus after the browser's fragment navigation.
                if (location.hash === '#accept') {
                    history.replaceState(history.state, '', location.pathname + location.search);
                    requestAnimationFrame(() => field.focus());
                }
            };
            document.querySelectorAll('[data-open-accept]').forEach((link) => link.addEventListener('click', (event) => { event.preventDefault(); open(link); }));
            dialog.querySelector('[data-close-accept]').addEventListener('click', () => dialog.close());
            dialog.addEventListener('close', () => opener && opener.focus());
            dialog.querySelector('[data-accept-form]').addEventListener('submit', (event) => {
                const submit = event.target.querySelector('[type=submit]');
                if (submit.disabled) { event.preventDefault(); return; }
                submit.disabled = true;
                submit.setAttribute('aria-busy', 'true');
                submit.textContent = submit.dataset.confirmLabel;
            });
            if (dialog.hasAttribute('data-open-on-load')) { open(document.querySelector('[data-open-accept]')); }
        })();
    </script>
@endsection
