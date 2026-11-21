{{--
    Status badge. Tone is picked by the status's role in its document's
    lifecycle, not its literal word: muted = not started, info = in progress,
    warn = needs attention, ok = terminal success, bad = terminal failure.
--}}
@props(['tone' => 'muted'])

<span {{ $attributes->class([
    'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold',
    'bg-ok-bg text-ok-fg' => $tone === 'ok',
    'bg-info-bg text-info-fg' => $tone === 'info',
    'bg-warn-bg text-warn-fg' => $tone === 'warn',
    'bg-bad-bg text-bad-fg' => $tone === 'bad',
    'bg-muted-bg text-muted-fg' => $tone === 'muted',
    'bg-investment-bg text-investment' => $tone === 'investment',
    'bg-violet-50 text-violet-800' => $tone === 'violet',
]) }}>{{ $slot }}</span>
