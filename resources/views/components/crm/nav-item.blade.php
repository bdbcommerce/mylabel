@props(['section', 'definition', 'badge' => null, 'warn' => false, 'bad' => false, 'parts' => null, 'href' => null])

@php($isSoon = $definition['soon'] ?? false)
@php($routeName = $definition['route'] ?? "crm.{$section}")
@php($isActive = ! $isSoon && request()->routeIs($routeName, "{$routeName}.*"))

@if ($isSoon)
    <div class="flex min-h-11 cursor-not-allowed items-center gap-2.5 rounded-lg px-2.5 py-2 text-[15px] min-[901px]:min-h-0 min-[901px]:text-sm font-medium text-ink-soft opacity-55"
         title="{{ __('crm.nav.soon_hint') }}">
        <x-crm.icon :name="$definition['icon']" class="opacity-80" />
        <span>{{ __("crm.nav.{$section}") }}</span>
        <span class="ml-auto rounded-full bg-muted-bg px-1.5 py-px text-[10px] font-bold tracking-wide text-muted-fg uppercase">{{ __('crm.nav.soon') }}</span>
    </div>
@else
    <a href="{{ $href ?? route($routeName) }}"
       @class([
           'flex min-h-11 items-center gap-2.5 rounded-lg px-2.5 py-2 text-[15px] min-[901px]:min-h-0 min-[901px]:text-sm',
           'bg-primary-light font-semibold text-primary-dark' => $isActive,
           'font-medium text-ink-soft hover:bg-muted-bg' => ! $isActive,
       ])
       @if ($isActive) aria-current="page" @endif>
        <x-crm.icon :name="$definition['icon']" @class(['opacity-80' => ! $isActive]) />
        <span>{{ __("crm.nav.{$section}") }}</span>
        @if ($badge)
            <span @class(['ml-auto min-w-5 rounded-full px-1.5 py-px text-center text-[11px] font-bold tabular-nums', 'bg-primary text-white' => ! $warn && ! $bad, 'bg-amber-400 text-ink' => $warn && ! $bad, 'bg-red-600 text-white' => $bad]) @if ($warn) data-nav-badge-warn @endif @if ($bad) data-nav-badge-bad @endif @if ($parts) title="{{ $parts }}" @endif data-nav-badge="{{ $section }}">
                {{ $badge > 99 ? '99+' : $badge }}<span class="sr-only"> {{ trans_choice('crm.nav.badge.'.$section, $badge, ['count' => $badge]) }}@if ($parts): {{ $parts }}@endif</span>
            </span>
        @endif
    </a>
@endif
