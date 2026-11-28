{{--
    A command button in a document panel (x-crm.document-page): full-width, labelled, with an optional icon.
    Variants: primary, secondary, danger. Pass href for a link; every other attribute (wire:click, x-on:click,
    type, ...) goes on the element.
    To confirm first, pass wire-action (the Livewire method) and the confirm-* props; the button then opens
    x-crm.confirm-modal and calls the method with the reason when one is asked for:
        <x-crm.panel-action variant="danger" :label="…" wire-action="delete" :confirm-title="…" :confirm-body="…"
                            :confirm-label="…" :confirm-busy="…" confirm-tone="danger" confirm-reason="required" />
    hint: a short line under the button.
--}}
@props([
    'label', 'icon' => null, 'variant' => 'secondary', 'href' => null, 'type' => 'button', 'hint' => null,
    'wireAction' => null, 'confirmTitle' => null, 'confirmBody' => null, 'confirmLabel' => null, 'confirmBusy' => null,
    'confirmTone' => null, 'confirmReason' => null, 'confirmReasonLabel' => null, 'confirmSummary' => [],
    'confirmWarningTitle' => null, 'confirmWarnings' => [], 'confirmNote' => null, 'hintId' => null,
])

{{-- A blocked command that keeps its focus for the reason (S15 D12): pass aria-disabled="true", aria-describedby and
     hint + hint-id; it does nothing when activated. --}}
@php($classes = 'doc-action inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] px-4 text-[15px] font-semibold disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:cursor-not-allowed aria-disabled:opacity-60 min-[1100px]:min-h-10 min-[1100px]:text-[13px] '.match ($variant) {
    'primary' => 'bg-primary text-white hover:bg-primary-dark',
    'danger' => 'border border-red-200 bg-white text-red-600 hover:bg-bad-bg',
    default => 'border border-line bg-white text-ink hover:bg-muted-bg',
})

@php($confirmCall = $wireAction && $confirmTitle
    ? '$store.confirm.ask(Object.assign('.\Illuminate\Support\Js::from([
        'title' => $confirmTitle,
        'body' => $confirmBody,
        'confirm' => $confirmLabel ?? $label,
        'busy' => $confirmBusy,
        'tone' => $confirmTone ?? ($variant === 'danger' ? 'danger' : 'primary'),
        'reason' => $confirmReason,
        'reasonLabel' => $confirmReasonLabel,
        'summary' => $confirmSummary,
        'warningTitle' => $confirmWarningTitle,
        'warnings' => array_values($confirmWarnings),
        'note' => $confirmNote,
    ]).', { action: (input) => $wire.call('.\Illuminate\Support\Js::from($wireAction).($confirmReason ? ', input.reason' : '').') }))'
    : null)

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>
        @if ($icon)<x-crm.icon :name="$icon" :size="16" />@endif
        <span>{{ $label }}</span>
    </a>
@else
    <button type="{{ $type }}" @if ($confirmCall) x-on:click="{{ $confirmCall }}" @endif {{ $attributes->class($classes) }}>
        @if ($icon)<x-crm.icon :name="$icon" :size="16" />@endif
        <span>{{ $label }}</span>
    </button>
@endif
@if ($hint)
    <p class="-mt-1 px-1 text-[12.5px] text-ink-soft" @if ($hintId) id="{{ $hintId }}" @endif>{{ $hint }}</p>
@endif
