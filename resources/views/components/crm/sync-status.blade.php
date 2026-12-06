{{--
    S16 Part C: a document's 1C status on a list row / card / quick view (App\Services\OneC\DocumentSyncStatus):
    sent (+ 1C number), waiting, waiting for … in 1C, problem, cancel / close in 1C by hand, not sent yet; nothing when
    not applicable or the type's 1C endpoint isn't connected. The problem's reason stays on the document page.
    $compact (table cells): the badge wraps inside its cell instead of widening the column (content-sized tables size a
    column by its longest word then); nothing is cut, and the tooltip carries the same text plus the detail; the full text stays in the DOM
    (screen readers) and the tooltip. A detail (receipt expenses n/m) is visible on cards and sr-only in compact cells.
--}}
@props(['document', 'compact' => false])
@php($syncStatus = \App\Services\OneC\DocumentSyncStatus::for($document))
@if ($syncStatus !== null)
    <span {{ $attributes->merge(['data-sync-status' => $syncStatus['state'], 'data-sync-state' => $syncStatus['legacy'], 'title' => $syncStatus['title']])->class([
        'inline-flex items-center px-2.5 py-0.5 text-xs font-semibold',
        'rounded-full' => ! $compact,
        'max-w-full rounded-md whitespace-normal text-left' => $compact,
        'bg-ok-bg text-ok-fg' => $syncStatus['tone'] === 'ok',
        'bg-info-bg text-info-fg' => $syncStatus['tone'] === 'info',
        'bg-warn-bg text-warn-fg' => $syncStatus['tone'] === 'warn',
        'bg-bad-bg text-bad-fg' => $syncStatus['tone'] === 'bad',
        'bg-muted-bg text-muted-fg' => $syncStatus['tone'] === 'muted',
    ]) }}><span @class(['min-w-0 break-words' => $compact])>{{ $syncStatus['label'] }}</span>@if ($syncStatus['detail'])<span @class(['sr-only' => $compact, 'ml-1 font-normal' => ! $compact]) data-sync-detail>· {{ $syncStatus['detail'] }}</span>@endif</span>
@endif
