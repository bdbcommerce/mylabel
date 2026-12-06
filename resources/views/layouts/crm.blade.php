<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ isset($title) ? $title.' — ' : '' }}{{ __('crm.brand') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
@php($staff = auth()->user())
@php($initials = str($staff->name)->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''))
@php($roleName = $staff->getRoleNames()->first())
@php($navBadges = app(\App\Services\Telegram\NavBadges::class)->for($staff))
{{-- Below 901px the sidebar is an off-canvas drawer; while it is open the page behind it does not scroll.
     While closed on mobile it is inert (unreachable by keyboard/screen reader). Crossing the breakpoint closes it,
     which also releases the scroll lock. While a document panel drawer (x-crm.document-page) is open, it reports
     that with the crm-doc-drawer event and the top bar and sidebar become inert too. x-crm.confirm-modal (end of
     body) is the one confirmation dialog of the CRM. --}}
<body class="bg-canvas font-sans text-ink antialiased"
      x-data="{
          navOpen: false,
          docDrawerOpen: false,
          isDesktop: window.matchMedia('(min-width: 901px)').matches,
          init() {
              window.matchMedia('(min-width: 901px)').addEventListener('change', (event) => {
                  this.isDesktop = event.matches;
                  this.navOpen = false;
              });
              this.$watch('navOpen', (open) => {
                  if (! open && ! this.isDesktop && this.$refs.sidebar.contains(document.activeElement)) {
                      this.$refs.navToggle.focus();
                  }
              });
          },
      }"
      @keydown.escape.window="if (! $store.confirm.open) { navOpen = false }"
      @crm-doc-drawer="docDrawerOpen = $event.detail.open"
      :class="navOpen && 'max-[900px]:overflow-hidden'">
<div class="flex min-h-dvh">
    <div x-show="navOpen" x-cloak @click="navOpen = false" class="fixed inset-0 z-[35] bg-ink/40 min-[901px]:hidden"></div>

    <aside class="fixed inset-y-0 left-0 z-40 flex w-sidebar max-w-[85vw] -translate-x-full flex-col border-r border-line bg-white pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] transition-transform duration-200 min-[901px]:max-w-none min-[901px]:translate-x-0"
           x-ref="sidebar" :class="navOpen && 'translate-x-0'" x-effect="$el.inert = (! isDesktop && ! navOpen) || docDrawerOpen">
        <div class="flex h-topbar flex-none items-center border-b border-line pr-2 min-[901px]:pr-0">
            <a href="{{ route('crm.dashboard') }}" class="flex h-full min-w-0 flex-1 items-center gap-2.5 px-5 text-[15px] font-bold">
                <span class="flex size-[30px] flex-none items-center justify-center rounded-[9px] bg-linear-135 from-primary to-violet-500 text-sm font-extrabold text-white">RC</span>
                <span class="truncate">{{ __('crm.brand') }}</span>
            </a>
            <button type="button" x-ref="navClose" @click="navOpen = false"
                    class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg min-[901px]:hidden"
                    aria-label="{{ __('crm.topbar.close_menu') }}">
                <x-crm.icon name="close" :size="20" />
            </button>
        </div>

        <nav class="flex-1 overflow-y-auto px-3 py-3.5" aria-label="{{ __('crm.nav.label') }}">
            {{-- A courier (only deliveries, without deliveries.manage) gets no group headers (S10): "My deliveries" and,
                 since S15 (screen 14), "Tasks" with its badge. Tasks and KPI (every staff role, S15a) don't count in the
                 detection. --}}
            @php($courierNav = $staff->can('deliveries.update-status') && ! $staff->can('deliveries.manage')
                && collect(config('crm.groups'))->flatten()->reject(fn (string $section) => in_array($section, ['dashboard', 'tasks', 'kpi'], true))
                    ->filter(fn (string $section) => is_null(config("crm.sections.{$section}.ability")) || $staff->can(config("crm.sections.{$section}.ability")))
                    ->values()->all() === ['deliveries'])
            @if ($courierNav)
                <a href="{{ route('crm.deliveries') }}" data-courier-nav
                   @class([
                       'flex min-h-11 items-center gap-2.5 rounded-lg px-2.5 py-2 text-[15px] min-[901px]:min-h-0 min-[901px]:text-sm',
                       'bg-primary-light font-semibold text-primary-dark' => request()->routeIs('crm.deliveries', 'crm.deliveries.*'),
                       'font-medium text-ink-soft hover:bg-muted-bg' => ! request()->routeIs('crm.deliveries', 'crm.deliveries.*'),
                   ])
                   @if (request()->routeIs('crm.deliveries', 'crm.deliveries.*')) aria-current="page" @endif>
                    <x-crm.icon name="deliveries" />
                    <span>{{ __('deliveries.ui.courier_title') }}</span>
                </a>
                @can('tasks.view')
                    <div class="mt-1" data-courier-tasks-nav>
                        <x-crm.nav-item section="tasks" :definition="config('crm.sections.tasks')" :badge="$navBadges['tasks'] ?? null" :warn="(bool) ($navBadges['tasks:warn'] ?? false)" />
                    </div>
                @endcan
                {{-- S15a-2 K42: the courier's own KPI, under Tasks, no badge. --}}
                @can('kpi.view')
                    <div class="mt-1" data-courier-kpi-nav>
                        <x-crm.nav-item section="kpi" :definition="config('crm.sections.kpi')" />
                    </div>
                @endcan
            @endif
            @foreach ($courierNav ? [] : config('crm.groups') as $group => $sections)
                @php($visibleSections = collect($sections)->filter(fn (string $section) => is_null(config("crm.sections.{$section}.ability")) || $staff->can(config("crm.sections.{$section}.ability"))))
                @if ($visibleSections->isNotEmpty())
                    @php($hasActiveSection = $visibleSections->contains(fn (string $section) => request()->routeIs($r = config("crm.sections.{$section}.route", "crm.{$section}"), "{$r}.*")))
                    {{-- Collapsed state is a per-browser convenience; the group holding the current page always opens. --}}
                    <div class="mb-3"
                         x-data="{
                             open: true,
                             init() {
                                 let saved = null;
                                 try { saved = localStorage.getItem('crm-nav-{{ $group }}'); } catch (e) {}
                                 this.open = {{ $hasActiveSection ? 'true' : 'false' }} || saved !== 'closed';
                             },
                             toggle() {
                                 this.open = ! this.open;
                                 try { localStorage.setItem('crm-nav-{{ $group }}', this.open ? 'open' : 'closed'); } catch (e) {}
                             },
                         }">
                        <button type="button" @click="toggle()" :aria-expanded="open.toString()" aria-controls="nav-group-{{ $group }}"
                                class="mb-1 flex min-h-11 w-full cursor-pointer items-center justify-between rounded-md px-2.5 py-1 text-[11px] min-[901px]:min-h-0 font-bold tracking-wider text-slate-400 uppercase hover:text-ink-soft">
                            <span>{{ __("crm.nav.groups.{$group}") }}</span>
                            <x-crm.icon name="chevron-right" :size="13" class="transition-transform duration-150" x-bind:class="open && 'rotate-90'" />
                        </button>
                        <div id="nav-group-{{ $group }}" x-show="open" x-collapse.duration.150ms>
                            @foreach ($visibleSections as $section)
                                <x-crm.nav-item :section="$section" :definition="config('crm.sections.'.$section)" :badge="$navBadges[$section] ?? null" :warn="(bool) ($navBadges[$section.':warn'] ?? false)" :bad="(bool) ($navBadges[$section.':bad'] ?? false)" :parts="$navBadges[$section.':parts'] ?? null" :href="$section === 'kpi' ? \App\Services\Kpi\KpiScreens::landingUrl($staff) : null" />
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach
        </nav>

        <div class="flex items-center gap-2.5 border-t border-line p-3">
            <div class="flex size-[34px] flex-none items-center justify-center rounded-full bg-primary text-[13px] font-bold text-white">{{ $initials }}</div>
            <div class="min-w-0 flex-1">
                <a href="{{ route('crm.profile') }}" class="flex min-h-11 items-center text-[15px] font-semibold hover:text-primary min-[901px]:min-h-0 min-[901px]:text-[13px]" data-profile-link><span class="truncate">{{ $staff->name }}</span></a>
                <div class="text-xs text-ink-soft">{{ $roleName ? __("crm.roles.{$roleName}") : __('crm.roles.none') }}</div>
            </div>
            <form method="POST" action="{{ route('crm.logout') }}">
                @csrf
                <button type="submit" class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white text-ink-soft hover:bg-muted-bg min-[901px]:size-[30px] min-[901px]:rounded-[7px]"
                        aria-label="{{ __('crm.auth.logout') }}" title="{{ __('crm.auth.logout') }}">
                    <x-crm.icon name="logout" :size="15" />
                </button>
            </form>
        </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col min-[901px]:ml-sidebar">
        <header class="sticky top-0 z-30 box-content flex h-topbar items-center gap-2 border-b border-line bg-white pt-[env(safe-area-inset-top)] pr-[max(0.75rem,env(safe-area-inset-right))] pl-[max(0.75rem,env(safe-area-inset-left))] sm:gap-3.5 sm:pr-[max(1.25rem,env(safe-area-inset-right))] sm:pl-[max(1.25rem,env(safe-area-inset-left))]"
                :inert="docDrawerOpen">
            <button type="button" x-ref="navToggle" @click="navOpen = ! navOpen; $nextTick(() => navOpen && $refs.navClose.focus())"
                    class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg border border-line bg-white min-[901px]:hidden"
                    :aria-expanded="navOpen.toString()" aria-label="{{ __('crm.topbar.toggle_menu') }}">
                <x-crm.icon name="menu" />
            </button>
            {{-- Top-bar search (S9): only for a user who may search at least one group (none today: delivery). --}}
            @if (app(\App\Services\Search\CrmSearch::class)->groupsFor($staff) !== [])
                <livewire:crm.global-search />
            @endif
            <div class="ml-auto flex items-center gap-1.5 sm:gap-2.5">
                @if (\App\Http\Middleware\DevAutoLogin::isEnabled())
                    <form method="POST" action="{{ route('crm.dev.role', $roleName ?? 'admin') }}"
                          class="flex h-11 min-w-0 items-center gap-1.5 rounded-[9px] border border-dashed border-warn-fg bg-warn-bg px-2 text-xs font-bold text-warn-fg sm:h-9">
                        @csrf
                        <label for="dev-role" class="max-sm:sr-only">DEV</label>
                        <select id="dev-role" x-data @change="$el.form.action = '{{ url('crm/dev/role') }}/' + $el.value; $el.form.submit()"
                                class="max-w-[6.5rem] min-w-0 cursor-pointer bg-transparent text-base font-semibold outline-none sm:max-w-none sm:text-xs" aria-label="{{ __('crm.dev.switch_role') }}">
                            @foreach (config('crm.staff_roles') as $devRole)
                                <option value="{{ $devRole }}" @selected($roleName === $devRole)>{{ __("crm.roles.{$devRole}") }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
                <button type="button" class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white sm:size-9"
                        aria-label="{{ __('crm.topbar.notifications') }}">
                    <x-crm.icon name="bell" :size="17" />
                </button>
                <a href="{{ route('crm.profile') }}" class="flex size-11 flex-none items-center justify-center rounded-full sm:size-8"
                   aria-label="{{ __('crm.profile.title') }}" title="{{ __('crm.profile.title') }}">
                    <span class="flex size-8 items-center justify-center rounded-full bg-primary text-xs font-bold text-white hover:bg-primary-dark">{{ $initials }}</span>
                </a>
            </div>
        </header>

        <main class="w-full pt-4 pr-[max(1rem,env(safe-area-inset-right))] pb-[max(1rem,env(safe-area-inset-bottom))] pl-[max(1rem,env(safe-area-inset-left))] min-[901px]:p-6">
            {{ $slot }}
        </main>
    </div>
</div>

<x-crm.confirm-modal />
<x-crm.copy-toast />
</body>
</html>
