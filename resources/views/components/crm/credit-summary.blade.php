{{--
    The shared exposure table (S11 spec §0 "crm.credit.summary", review §4.1): owed A + not yet invoiced B (+ this
    order C) − unallocated credit D = exposure, then the limit and over by / headroom. Rows come from
    CreditPosition::rows(), so the order panel, the accept / override dialogs, the Moliya tab and the Telegram text say
    the same. $check = CreditPosition::check() or for().
--}}
@props(['check', 'withOrder' => false])

<table {{ $attributes->class('w-full text-sm sm:text-[13px]') }} data-credit-summary>
    <tbody>
        @foreach (\App\Services\Payments\CreditPosition::rows($check, $withOrder) as [$label, $amount, $kind])
            <tr @class(['border-t border-line font-bold' => $kind === 'total', 'text-bad-fg font-semibold' => $kind === 'over', 'text-ink-soft' => $kind === 'limit'])>
                <td class="py-1 pr-3">{{ $label }}</td>
                <td class="py-1 text-right whitespace-nowrap tabular-nums">{{ $amount }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
