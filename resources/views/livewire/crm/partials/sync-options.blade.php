{{-- S16 Part C (QA fix): the "1C problem" / "1C waiting" filters as options of a list's phone dropdown (value "{prefix}{state}"). --}}
@if (\App\Services\OneC\DocumentSyncStatus::connected($for))
    @foreach (($only ?? ['problem', 'waiting']) as $syncOption)
        <option value="{{ ($prefix ?? 'sync:').$syncOption }}" @selected($sync === $syncOption) wire:key="sync-option-{{ $syncOption }}" data-sync-option="{{ $syncOption }}">{{ __('crm.sync.document_status.chips.'.$syncOption) }}</option>
    @endforeach
@endif
