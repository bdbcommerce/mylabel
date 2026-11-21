{{--
    "Nega avtomatik tasdiqlanmadi" (spec §2, addendum §9.6): the stored failed checks, worst first (blocking ✕,
    exception ✕ "admin", stops-auto !). Each row's button focuses its field or opens its line. Shown before approval
    and on a matched / manually approved invoice; an auto-approved one passed every check.
--}}
@php($order = fn (array $check) => ($code = \App\Enums\SupplierInvoiceCheck::tryFrom($check['code'] ?? '')) ? ($code->blocking() ? 0 : ($code->exception() ? 1 : 2)) : 1)
@php($sorted = collect($checks)->sortBy($order)->values())
<section class="rounded-[14px] border border-line bg-white" aria-labelledby="si-checks-title" data-checks>
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
        <h2 id="si-checks-title" class="text-[15px] font-bold">{{ __('supplier_invoices.ui.checks.title') }}</h2>
        <span class="ml-auto text-[12.5px] text-ink-soft" aria-live="polite" data-checks-count>
            {{ $sorted->isEmpty() ? __('supplier_invoices.ui.checks.all_pass') : trans_choice('supplier_invoices.ui.checks.failed', $sorted->count(), ['count' => $sorted->count()]) }}
        </span>
    </div>
    @if ($sorted->isEmpty())
        <p class="px-4 py-3 text-[13px] text-ok-fg" data-checks-clean>✓ {{ $invoice->auto_approved ? __('supplier_invoices.ui.checks.auto') : __('supplier_invoices.ui.checks.all_pass') }}</p>
    @else
        <ul class="divide-y divide-line">
            @foreach ($sorted as $check)
                @php($kind = $order($check))
                @php($target = $this->checkTarget($check))
                <li class="flex items-start gap-2.5 px-4 py-2.5 text-[13px]" wire:key="check-{{ $loop->index }}-{{ $check['code'] }}" data-check="{{ $check['code'] }}">
                    <span aria-hidden="true" @class(['mt-0.5 font-bold', 'text-bad-fg' => $kind < 2, 'text-warn-fg' => $kind === 2])>{{ $kind < 2 ? '✕' : '!' }}</span>
                    <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">
                        {{ \App\Services\Documents\SupplierInvoiceMatcher::messages([$check])[0] }}
                        @if ($kind === 1)<span class="ml-1 text-[12px] text-ink-soft">· {{ __('supplier_invoices.ui.checks.admin') }}</span>@endif
                    </span>
                    @if (isset($target['line']))
                        <button type="button" wire:click="openLine({{ $target['line'] }})" class="inline-flex min-h-11 flex-none cursor-pointer items-center text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0" data-check-jump>{{ __('supplier_invoices.ui.checks.open_line', ['line' => $check['line']]) }}</button>
                    @elseif (isset($target['field']))
                        <button type="button" x-data x-on:click="const el = document.getElementById({{ \Illuminate\Support\Js::from($target['field']) }}); el?.scrollIntoView({ block: 'center' }); el?.focus()" class="inline-flex min-h-11 flex-none cursor-pointer items-center text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0" data-check-jump>{{ __('supplier_invoices.ui.checks.show') }}</button>
                    @endif
                    @if ($check['code'] === 'product_unlinked' && $user->can('viewAny', \App\Models\SupplierProductAlias::class))
                        <a href="{{ route('crm.supplier-invoices.unmatched') }}" class="inline-flex min-h-11 flex-none items-center text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('supplier_invoices.ui.tabs.unmatched') }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
