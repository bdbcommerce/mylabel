{{-- S16 Part C: under the list's status header, "1C not connected" while the type's 1C endpoint isn't configured. --}}
@props(['for'])
@unless (\App\Services\OneC\DocumentSyncStatus::connected($for))
    <span class="block font-normal tracking-normal normal-case" data-sync-not-connected>{{ __('crm.sync.document_status.not_connected') }}</span>
@endunless
