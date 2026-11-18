{{-- The last command's outcome (design review Major 1): success as status, a refusal as alert (also for buttons without a dialog). --}}
@if ($notice)
    <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>
@endif
@if ($actionError)
    <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-action-error>{{ $actionError }}</div>
@endif
