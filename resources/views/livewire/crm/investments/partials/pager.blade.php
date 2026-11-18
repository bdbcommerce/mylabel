{{-- The CRM list footer (design review departure 8): "showing x–y of z" and 44px previous / next buttons. --}}
<div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]" data-pager>
    <span>{{ __('crm.list.showing', ['from' => $page->firstItem() ?? 0, 'to' => $page->lastItem() ?? 0, 'total' => $page->total()]) }}</span>
    <div class="flex gap-1.5">
        <button type="button" wire:click="previousPage" @disabled($page->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
        <button type="button" wire:click="nextPage" @disabled(! $page->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
    </div>
</div>
