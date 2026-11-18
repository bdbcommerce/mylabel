{{-- The principal bar (spec §0 / Q: three parts + legend, never colour alone): returned · tied (in goods) · free. --}}
@php($total = max(1.0, $principal['returned'] + $principal['tied'] + $principal['free']))
<div class="px-4 pb-4 text-sm sm:px-4.5" data-principal>
    <div class="flex h-3 overflow-hidden rounded-full bg-muted-bg" aria-hidden="true">
        <span class="bg-ok-fg" style="width: {{ round($principal['returned'] / $total * 100, 2) }}%"></span>
        <span class="bg-investment" style="width: {{ round($principal['tied'] / $total * 100, 2) }}%"></span>
        <span class="bg-primary" style="width: {{ round($principal['free'] / $total * 100, 2) }}%"></span>
    </div>
    <dl class="mt-2 grid grid-cols-[minmax(0,auto)_1fr] gap-x-3 gap-y-1 text-[13px]">
        <dt class="text-ink-soft">{{ __('investments_ui.principal.contributed') }}</dt><dd class="text-right"><x-crm.money :amount="$principal['contributed']" /></dd>
        <dt class="text-ink-soft"><span class="mr-1 inline-block size-2.5 rounded-full bg-ok-fg"></span>{{ __('investments_ui.principal.returned') }}</dt><dd class="text-right"><x-crm.money :amount="$principal['returned']" /></dd>
        <dt class="text-ink-soft"><span class="mr-1 inline-block size-2.5 rounded-full bg-investment"></span>{{ __('investments_ui.principal.tied') }}</dt><dd class="text-right"><x-crm.money :amount="$principal['tied']" /></dd>
        <dt class="text-ink-soft"><span class="mr-1 inline-block size-2.5 rounded-full bg-primary"></span>{{ __('investments_ui.principal.free') }}</dt><dd class="text-right"><x-crm.money :amount="$principal['free']" /></dd>
    </dl>
    <p class="mt-1.5 text-[12px] text-ink-soft">{{ __('investments_ui.principal.hint') }}</p>
</div>
