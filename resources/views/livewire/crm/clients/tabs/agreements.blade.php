{{-- The client's price agreements (spec §8): the one in force on top, then the others; New agreement in scope. --}}
@php($agreements = $this->agreements)
@php($inForce = $agreements->first(fn ($a) => $a->isInForce()))
<section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="ag-title" data-agreements-tab>
    <div class="flex flex-wrap items-start gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
        <div class="min-w-0 flex-1">
            <h2 id="ag-title" class="text-[15px] font-bold">{{ __('companies.tabs.agreements') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('agreements.card_hint', ['type' => $company->priceType?->name ?? '—']) }}</p>
        </div>
        @if ($can['newAgreement'])
            <button type="button" wire:click="newAgreement" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-action="new-agreement">+ {{ __('agreements.new') }}</button>
        @endif
    </div>
    <div class="px-4 py-3 sm:px-4.5">
        @if ($inForce)
            <div class="rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg" data-in-force>
                {!! __('agreements.in_force', ['number' => '<a href="'.e(route('crm.price-agreements.show', $inForce)).'" class="font-mono font-semibold underline">'.e($inForce->number).'</a>', 'date' => e($inForce->valid_to->translatedFormat('j M Y'))]) !!}
            </div>
        @endif
        @if ($company->status === \App\Enums\CompanyStatus::Blocked)
            <p class="mt-2 rounded-lg bg-muted-bg px-3 py-2 text-[13px] text-ink-soft">{{ __('agreements.blocked_client') }}</p>
        @endif
    </div>
    @if ($agreements->isEmpty())
        <p class="px-4 pb-6 text-sm text-ink-soft sm:px-4.5">{{ __('agreements.none_for_client', ['type' => $company->priceType?->name ?? '—']) }}</p>
    @else
        @include('livewire.crm.price-agreements.partials.table', ['agreements' => $agreements, 'showClient' => false])
    @endif
</section>
