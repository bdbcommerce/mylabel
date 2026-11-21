{{--
    Tab row of the supplier-invoice pages (spec addendum §9.2), manage users only: Invoices · Unmatched items (count of
    texts, amber, hidden at 0) · Dictionary. Below sm a select. $current: list / unmatched / dictionary.
--}}
@if (auth()->user()->can('viewAny', \App\Models\SupplierProductAlias::class))
    @php($unmatchedCount = $unmatchedCount ?? app(\App\Services\Documents\SupplierProductAliases::class)->unmatched()->count())
    @php($tabs = ['list' => route('crm.supplier-invoices'), 'unmatched' => route('crm.supplier-invoices.unmatched'), 'dictionary' => route('crm.supplier-invoices.dictionary')])
    <nav aria-label="{{ __('supplier_invoices.ui.tabs.label') }}" class="mb-4" data-si-tabs>
        <select class="min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base sm:hidden" aria-label="{{ __('supplier_invoices.ui.tabs.label') }}"
                x-data x-on:change="window.location.href = $event.target.value">
            @foreach ($tabs as $tab => $url)
                <option value="{{ $url }}" @selected($current === $tab)>{{ __("supplier_invoices.ui.tabs.{$tab}") }}@if ($tab === 'unmatched' && $unmatchedCount > 0) ({{ $unmatchedCount }})@endif</option>
            @endforeach
        </select>
        <ul class="hidden gap-1 border-b border-line sm:flex">
            @foreach ($tabs as $tab => $url)
                <li>
                    <a href="{{ $url }}" @if ($current === $tab) aria-current="page" @endif data-tab="{{ $tab }}"
                       @class(['-mb-px inline-flex min-h-10 items-center gap-2 border-b-2 px-3 text-[13px] font-semibold', 'border-primary text-primary-dark' => $current === $tab, 'border-transparent text-ink-soft hover:text-ink' => $current !== $tab])>
                        {{ __("supplier_invoices.ui.tabs.{$tab}") }}
                        @if ($tab === 'unmatched' && $unmatchedCount > 0)
                            <span class="rounded-full bg-amber-400 px-1.5 text-[11px] font-bold text-ink tabular-nums" data-unmatched-count>{{ $unmatchedCount }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
