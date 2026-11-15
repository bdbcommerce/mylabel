{{--
    Pages (S6): the fixed set in footer order. No New page / Delete; each is Published or Hidden. Cards below 56rem.
--}}
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.website') }} / {{ __('crm.nav.website-pages') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.website-pages') }}</h1>
        <p class="mt-1 text-sm text-ink-soft">{{ __('cms.pages.intro') }}</p>
    </div>

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <ul class="divide-y divide-line @4xl:hidden" data-layout="cards">
            @foreach ($pages as $page)
                <li wire:key="page-card-{{ $page->key }}" class="px-3 py-3 sm:px-4.5" data-page="{{ $page->key }}">
                    <a href="{{ route('crm.website.pages.edit', $page) }}" class="inline-flex min-h-11 items-center text-[15px] font-semibold text-primary hover:underline sm:min-h-0 sm:text-sm">{{ $page->name() }}</a>
                    <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[12.5px] text-ink-soft">
                        <x-crm.badge :tone="$page->status->tone()">{{ $page->status->label() }}</x-crm.badge>
                        <span class="font-mono">{{ $page->shopPath('uz') }}</span>
                    </div>
                    <x-crm.lang-chips class="mt-1.5" :states="$page->languageStates()" />
                </li>
            @endforeach
        </ul>

        <div class="hidden overflow-x-auto @4xl:block" data-layout="table">
            <table class="w-full border-collapse text-[13px]">
                <thead>
                    <tr>
                        @foreach (['page', 'address', 'languages', 'status', 'updated'] as $column)
                            <th class="border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __("cms.pages.columns.{$column}") }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($pages as $page)
                        <tr wire:key="page-row-{{ $page->key }}" class="border-b border-line last:border-b-0 hover:bg-canvas">
                            <td class="px-3 py-2.5"><a href="{{ route('crm.website.pages.edit', $page) }}" class="font-semibold text-primary hover:underline">{{ $page->name() }}</a></td>
                            <td class="px-3 py-2.5 font-mono">{{ $page->shopPath('uz') }}</td>
                            <td class="px-3 py-2.5"><x-crm.lang-chips :states="$page->languageStates()" /></td>
                            <td class="px-3 py-2.5"><x-crm.badge :tone="$page->status->tone()">{{ $page->status->label() }}</x-crm.badge></td>
                            <td class="px-3 py-2.5 text-ink-soft">{{ $page->updated_at?->translatedFormat('j M Y') }}@if ($page->updater) · {{ $page->updater->name }}@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
