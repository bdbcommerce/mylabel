{{--
    S16 Part C: the "1C problem" / "1C waiting" chips (?sync=), shown only while the type's 1C endpoint is connected;
    otherwise one "1C not connected" hint (rows then show no 1C status).
--}}
@php($chipClass ??= fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@if (\App\Services\OneC\DocumentSyncStatus::connected($for))
    @foreach (($only ?? ['problem', 'waiting']) as $syncChip)
        <button type="button" wire:click="toggleSync('{{ $syncChip }}')" wire:key="sync-chip-{{ $syncChip }}"
                class="{{ $chipClass($sync === $syncChip, true) }}" aria-pressed="{{ $sync === $syncChip ? 'true' : 'false' }}" data-sync-chip="{{ $syncChip }}">{{ __('crm.sync.document_status.chips.'.$syncChip) }}</button>
    @endforeach
@else
    <span class="inline-flex min-h-11 items-center px-1 sm:min-h-0 text-[12.5px] text-ink-soft" data-sync-not-connected>{{ __('crm.sync.document_status.not_connected') }}</span>
@endif
