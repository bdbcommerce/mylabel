<div>
    @php($group = collect(config('crm.groups'))->search(fn (array $sections) => in_array($section, $sections, true)))

    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __("crm.nav.groups.{$group}") }} / {{ __("crm.nav.{$section}") }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __("crm.nav.{$section}") }}</h1>
        </div>
    </div>

    <div class="overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="flex min-h-11 w-full items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft sm:min-h-0 sm:w-auto sm:max-w-xs sm:min-w-40 sm:flex-1 sm:py-[7px]">
                <x-crm.icon name="search" :size="14" />
                <input wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('crm.list.search') }}"
                       aria-label="{{ __('crm.list.search') }}" class="min-h-11 w-full border-none bg-transparent text-base sm:min-h-0 text-ink outline-none sm:py-0 sm:text-[13px]">
            </div>
        </div>

        {{-- Phones get no table header: once rows exist they render as stacked cards below sm. --}}
        <div class="hidden overflow-x-auto sm:block">
            <table class="w-full min-w-[560px] border-collapse text-[13px]">
                <thead>
                    <tr>
                        @foreach ($this->columns() as $column)
                            <th class="border-b border-line px-4.5 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">
                                {{ __("crm.columns.{$column}") }}
                            </th>
                        @endforeach
                    </tr>
                </thead>
            </table>
        </div>

        <x-crm.empty-state :icon="config('crm.sections.'.$section.'.icon')" :title="__('crm.list.not_built_title')" :hint="__('crm.list.not_built_hint')" />

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => 0, 'to' => 0, 'total' => 0]) }}</span>
        </div>
    </div>
</div>
