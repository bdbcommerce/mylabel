{{--
    An invoice's lines (spec §3.2): № · Product (name + SKU) · Qty · Price incl. VAT · VAT (rate + amount) · Amount.
    Goods lines first (the delivery's accepted qty, read-only), then a "Services" group. On the draft page ($choices
    given) each service line has a tick (wire:model.live, the total follows); unticked rows are grey; the D3 lock is a
    disabled ticked box with the "Last delivery" chip and the group hint. Narrow tables (container width) drop the
    price below 28rem and the VAT column below 36rem; both then sit under the name.
--}}
@php($doc = \App\Services\Documents\OfferDocument::class)
@php($choices = $choices ?? null)
@php($goods = $invoice->items->reject->isService()->values())
@php($serviceRows = $choices !== null
    ? $choices->map(fn ($row) => ['line' => $row['item'], 'ticked' => $row['locked'] || in_array($row['item']->id, $services ?? [], true), 'locked' => $row['locked'], 'choice' => true])
    : $invoice->items->filter->isService()->values()->map(fn ($line) => ['line' => $line, 'ticked' => true, 'locked' => false, 'choice' => false]))
@php($th = 'border-b border-line px-2 @md:px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase')
@php($td = 'px-2 @md:px-3 py-3 align-top')

<div class="@container">
    <table class="w-full table-fixed border-collapse text-[13px]" data-invoice-lines>
        {{-- No colgroup: the fixed layout takes its widths from the visible header cells, so hidden columns never
             leave an empty track (QA M1). --}}
        <thead>
            <tr>
                <th class="{{ $th }} w-7 @md:w-9">№</th>
                <th class="{{ $th }}">{{ __('invoices.lines.product') }}</th>
                <th class="{{ $th }} w-16 text-right @md:w-20">{{ __('invoices.lines.qty') }}</th>
                <th class="{{ $th }} hidden w-28 text-right @md:table-cell">{{ __('invoices.lines.price') }}</th>
                <th class="{{ $th }} hidden w-28 text-right @xl:table-cell">{{ __('invoices.lines.vat') }}</th>
                <th class="{{ $th }} w-24 text-right @md:w-28">{{ __('invoices.lines.amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($goods as $index => $line)
                <tr class="border-b border-line" wire:key="invoice-goods-{{ $line->id }}" data-invoice-line="goods">
                    <td class="{{ $td }} text-ink-soft">{{ $index + 1 }}</td>
                    <td class="{{ $td }} break-words">
                        <span class="font-semibold">{{ $line->name }}</span>
                        @if ($line->sku)<span class="block font-mono text-[12px] text-ink-soft">{{ $line->sku }}</span>@endif
                        <span class="block text-[12px] text-ink-soft @md:hidden"><x-crm.money :amount="$line->unit_price" :currency="false" /> · {{ __('invoices.lines.vat_short', ['rate' => (float) $line->vat_rate]) }} <x-crm.money :amount="$line->vat_amount" :currency="false" /></span>
                        <span class="hidden text-[12px] text-ink-soft @md:block @xl:hidden">{{ __('invoices.lines.vat_short', ['rate' => (float) $line->vat_rate]) }} <x-crm.money :amount="$line->vat_amount" :currency="false" /></span>
                    </td>
                    <td class="{{ $td }} text-right whitespace-nowrap">{{ $doc::quantity($line->qty) }} <span class="text-ink-soft">{{ $doc::unit($line->unit) }}</span></td>
                    <td class="{{ $td }} hidden text-right @md:table-cell"><x-crm.money :amount="$line->unit_price" :currency="false" /></td>
                    <td class="{{ $td }} hidden text-right @xl:table-cell">{{ (float) $line->vat_rate }}%<span class="block text-ink-soft"><x-crm.money :amount="$line->vat_amount" :currency="false" /></span></td>
                    <td class="{{ $td }} text-right font-semibold"><x-crm.money :amount="$line->line_total" :currency="false" /></td>
                </tr>
            @endforeach

            @if ($serviceRows->isNotEmpty())
                @php($groupHint = match (true) {
                    $choices !== null && $choices->contains(fn ($row) => $row['locked']) => $invoice->delivery_id === null ? __('invoices.lines.locked_services_invoice') : __('invoices.lines.locked_hint'),
                    $choices !== null => __('invoices.lines.tick_hint'),
                    default => null,
                })
                @php($groupLocked = $choices !== null && $choices->contains(fn ($row) => $row['locked']))
                {{-- The group row spans exactly the visible columns at each container width (4 / 5 / 6; QA M1). --}}
                <tr class="bg-canvas" data-services-group>
                    @foreach ([[4, '@md:hidden'], [5, 'hidden @md:table-cell @xl:hidden'], [6, 'hidden @xl:table-cell']] as [$span, $visibility])
                        <td colspan="{{ $span }}" class="{{ $visibility }} px-3 py-2 text-[12.5px] font-bold tracking-wide text-ink-soft uppercase">
                            {{ __('invoices.lines.services') }}
                            @if ($groupHint)
                                <span class="mt-0.5 block text-[12.5px] font-normal tracking-normal normal-case" @if ($groupLocked && $loop->first) data-services-locked-hint @endif>{{ $groupHint }}</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
                @foreach ($serviceRows as $index => $entry)
                    @php($line = $entry['line'])
                    <tr wire:key="invoice-service-{{ $line->id }}" data-invoice-line="service" @class(['border-b border-line', 'text-ink-soft opacity-60' => ! $entry['ticked']])>
                        <td class="{{ $td }} text-ink-soft">{{ $goods->count() + $index + 1 }}</td>
                        <td class="{{ $td }} break-words">
                            @if ($entry['choice'])
                                <label class="flex min-h-11 cursor-pointer items-start gap-2 sm:min-h-0">
                                    @if ($entry['locked'])
                                        <input type="checkbox" checked disabled class="mt-0.5 size-5 flex-none sm:size-4" aria-label="{{ __('invoices.lines.tick_label', ['name' => $line->name]) }}">
                                    @else
                                        <input type="checkbox" value="{{ $line->id }}" wire:model.live="services" class="mt-0.5 size-5 flex-none cursor-pointer sm:size-4"
                                               aria-label="{{ __('invoices.lines.tick_label', ['name' => $line->name]) }}" data-service-tick="{{ $line->id }}">
                                    @endif
                                    <span class="min-w-0">
                                        <span class="font-semibold">{{ $line->name }}</span>
                                        @if ($entry['locked'] && $invoice->delivery_id !== null)<x-crm.badge tone="info" class="ml-1">{{ __('invoices.lines.locked_chip') }}</x-crm.badge>@endif
                                        @if ($line->sku)<span class="block font-mono text-[12px] text-ink-soft">{{ $line->sku }}</span>@endif
                                    </span>
                                </label>
                            @else
                                <span class="font-semibold">{{ $line->name }}</span>
                                @if ($line->sku)<span class="block font-mono text-[12px] text-ink-soft">{{ $line->sku }}</span>@endif
                            @endif
                            <span class="block text-[12px] text-ink-soft @md:hidden"><x-crm.money :amount="$line->unit_price" :currency="false" /> · {{ __('invoices.lines.vat_short', ['rate' => (float) $line->vat_rate]) }} <x-crm.money :amount="$line->vat_amount" :currency="false" /></span>
                        </td>
                        <td class="{{ $td }} text-right whitespace-nowrap">{{ $doc::quantity($line->qty) }} <span class="text-ink-soft">{{ $doc::unit($line->unit) }}</span></td>
                        <td class="{{ $td }} hidden text-right @md:table-cell"><x-crm.money :amount="$line->unit_price" :currency="false" /></td>
                        <td class="{{ $td }} hidden text-right @xl:table-cell">{{ (float) $line->vat_rate }}%<span class="block text-ink-soft"><x-crm.money :amount="$line->vat_amount" :currency="false" /></span></td>
                        <td class="{{ $td }} text-right font-semibold"><x-crm.money :amount="$line->line_total" :currency="false" /></td>
                    </tr>
                @endforeach
            @endif
        </tbody>
    </table>
</div>
