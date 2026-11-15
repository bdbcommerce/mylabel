{{--
    Reduce quantity / Close remaining of an accepted order (spec §3.7, as a page). Per line: ordered · accepted ·
    on the way · minimum (accepted + on the way) · new quantity; reason required; live preview of the new total.
    Prices never change; the reduced qty leaves the reservation; the order goes to 1C again.
--}}
@php($inputClass = 'min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($close = $mode === 'close')
@php($nothingAccepted = collect($quantities)->every(fn ($line) => ! $line['goods'] || $line['accepted'] == 0))
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.orders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.orders') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.orders.show', $order) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">{{ $order->number }}</a>
    </nav>
    <h1 class="mb-1 text-[22px] font-bold">{{ __($close ? 'deliveries.ui.reduce.close_title' : 'deliveries.ui.reduce.title', ['number' => $order->number]) }}</h1>
    <p class="mb-4 text-sm text-ink-soft">{{ $close ? __('deliveries.ui.reduce.close_intro') : __('deliveries.ui.reduce.intro') }}</p>

    @if ($close && $nothingAccepted)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="alert" data-close-refused>{{ __('orders.errors.close_nothing_accepted') }}</div>
    @endif

    @if ($formErrors !== [])
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-data x-init="$el.focus()" data-error-summary>
            <ul class="list-disc pl-5">@foreach ($formErrors as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <form wire:submit="save" novalidate class="flex flex-col gap-4 pb-24">
        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <ul class="divide-y divide-line">
                @foreach ($order->items as $item)
                    @php($line = $quantities[$item->id])
                    @php($floor = $line['accepted'] + $line['pending'])
                    <li class="flex flex-wrap items-center gap-3 px-4 py-3 sm:px-4.5" wire:key="reduce-{{ $item->id }}" data-reduce-line="{{ $item->line_no }}">
                        <div class="min-w-0 flex-1 basis-60">
                            <div class="font-semibold break-words">{{ $item->name }}</div>
                            <div class="mt-1 flex flex-wrap gap-x-3 text-xs text-ink-soft">
                                <span>{{ __('deliveries.ui.columns.ordered') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['ordered']) }} {{ $item->unit }}</span>
                                @if ($line['goods'])
                                    <span>{{ __('deliveries.ui.columns.accepted') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['accepted']) }}</span>
                                    <span>{{ __('deliveries.ui.columns.on_the_way') }}: {{ \App\Services\Documents\OfferDocument::quantity($line['pending']) }}</span>
                                    <span class="font-semibold text-ink">{{ __('deliveries.ui.columns.minimum') }}: {{ \App\Services\Documents\OfferDocument::quantity($floor) }}</span>
                                @endif
                            </div>
                            @if ($line['goods'] && $floor >= $line['ordered'])
                                <p class="mt-1 text-[12px] text-ink-soft">{{ __('deliveries.ui.reduce.unchanged') }}</p>
                            @endif
                        </div>
                        <div class="w-36">
                            <label for="reduce-qty-{{ $item->id }}" class="sr-only">{{ __('deliveries.ui.columns.new_qty') }}: {{ $item->name }}</label>
                            <input id="reduce-qty-{{ $item->id }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="qty.{{ $item->id }}" @disabled($line['goods'] && $floor >= $line['ordered'])
                                   x-on:keydown.enter.prevent class="{{ $inputClass }} text-right" @if ($loop->first) autofocus @endif>
                        </div>
                    </li>
                @endforeach
            </ul>
            <p class="border-t border-line px-4 py-3 text-sm sm:px-4.5" aria-live="polite" data-reduce-preview>
                {{ __('deliveries.ui.reduce.preview', ['old' => \App\Services\Documents\OfferDocument::money($order->total), 'new' => \App\Services\Documents\OfferDocument::money($newTotal)]) }}
                <span class="block text-[12.5px] text-ink-soft">{{ __('deliveries.ui.reduce.preview_hint') }}</span>
            </p>
        </section>

        <section class="rounded-[14px] border border-line bg-white p-4 sm:p-4.5">
            <label for="reduce-reason" class="mb-1 block text-[13px] font-semibold">{{ __('crm.confirm.reason') }} <span class="text-bad-fg">*</span></label>
            <textarea id="reduce-reason" wire:model="reason" rows="2" maxlength="1000" class="{{ $inputClass }} py-2"></textarea>
        </section>

        <div class="sticky bottom-0 z-20 -mx-4 flex items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border">
            <a href="{{ route('crm.orders.show', $order) }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</a>
            <button type="submit" @disabled($close && $nothingAccepted) class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]" data-action="save-reduce">{{ __('deliveries.ui.reduce.save') }}</button>
        </div>
    </form>
</div>
