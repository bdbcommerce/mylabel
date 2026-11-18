{{-- Carry items of an agreement (carry-in / carry-out, spec §3.2): kind, product / sale, qty, landed unit cost, frozen fraction, tied principal, status. --}}
<section class="overflow-hidden rounded-[14px] border border-line bg-white" data-carry="{{ $key }}">
    <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ $title }}</h2>
        @if ($items->isNotEmpty())<a href="{{ route('crm.investments.carry-items', ['q' => $agreement->number]) }}" class="text-[13px] text-primary hover:underline" data-carry-link>{{ __('investments_ui.carry.open_list') }}</a>@endif</div>
    @forelse ($items as $item)
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 text-sm last:border-b-0 sm:px-4.5" wire:key="carry-{{ $key }}-{{ $item->id }}">
            <div class="min-w-0">
                <span class="mr-1 rounded bg-muted-bg px-1.5 py-0.5 text-[11.5px] font-semibold">{{ $item->kind->label() }}</span>
                <span class="break-words">{{ $item->product?->name }}</span>
                <div class="text-[12.5px] text-ink-soft">{{ rtrim(rtrim(number_format((float) $item->qty, 3, ',', ' '), '0'), ',') }} × <x-crm.money :amount="$item->landed_unit_cost" :currency="false" /> · {{ number_format((float) $item->funded_fraction * 100, 1, ',', '') }}%
                    @if ($key === 'out' && $item->toAgreement) → {{ $item->toAgreement->number }}@elseif ($key === 'out') · {{ __('investments_ui.carry.run_off') }}@endif</div>
            </div>
            <div class="text-right">
                <div class="font-semibold"><x-crm.money :amount="(float) $item->cost_total * (float) $item->funded_fraction" /></div>
                <x-crm.badge :tone="match ($item->status) { \App\Enums\InvestmentCarryStatus::Open => 'info', \App\Enums\InvestmentCarryStatus::Recognised => 'ok', \App\Enums\InvestmentCarryStatus::WrittenOff => 'bad', default => 'muted' }">{{ $item->status->label() }}</x-crm.badge>
            </div>
        </div>
    @empty
        <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ $empty }}</p>
    @endforelse
</section>
