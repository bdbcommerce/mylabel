{{-- S16 Part B: one type's health (rule visible), its documents (waiting / waiting for … / stuck, linked) and history. --}}
@php
    $statusTone = ['ok' => 'ok', 'late' => 'warn', 'failing' => 'bad', 'not_configured' => 'muted'][$row['status']];
    $route = $row['list_route'];
@endphp
<div class="mb-1 flex flex-wrap items-center gap-1.5" data-sync-health="{{ $row['type']->value }}">
    <x-crm.badge :tone="$statusTone" data-health-status="{{ $row['status'] }}">{{ __('crm.sync.health.status.'.$row['status']) }}</x-crm.badge>
    @if ($row['configured'])
        <span class="text-[12.5px] text-ink-soft" data-health-rule>
            {{ __('crm.sync.health.rule', [
                'last' => $row['last_success_at']?->timezone(config('app.timezone'))->translatedFormat('j M, H:i') ?? '—',
                'every' => $row['interval_minutes'] !== null ? __('crm.sync.health.minutes', ['n' => (int) $row['interval_minutes']]) : __('crm.sync.health.on_event'),
                'failures' => $row['consecutive_failures'],
                'limit' => (int) config('one_c.monitoring.failing_runs', 3),
            ]) }}
        </span>
    @endif
</div>
@if ($row['counts'] !== null)
    {{-- Each link opens the list filtered to exactly the counted rows; a type without a list (contracts) is counted only. --}}
    <div class="mb-1 flex flex-wrap items-center gap-1.5 text-[12.5px]" data-health-counts>
        @if ($route)
            <a href="{{ route($route, ['sync' => 'waiting']) }}" class="hover:underline" data-health-waiting><x-crm.badge tone="info">{{ __('crm.sync.health.waiting', ['n' => $row['counts']['waiting']]) }}</x-crm.badge></a>
        @else
            <x-crm.badge tone="info">{{ __('crm.sync.health.waiting', ['n' => $row['counts']['waiting']]) }}</x-crm.badge>
        @endif
        @if ($row['counts']['awaiting'] !== null)
            <x-crm.badge tone="muted">{{ __('crm.sync.health.awaiting', ['n' => $row['counts']['awaiting']]) }}</x-crm.badge>
        @endif
        @if ($route)
            <a href="{{ route($route, ['sync' => 'problem']) }}" class="hover:underline" data-health-stuck><x-crm.badge :tone="$row['counts']['stuck'] > 0 ? 'bad' : 'muted'">{{ __('crm.sync.health.stuck', ['n' => $row['counts']['stuck']]) }}</x-crm.badge></a>
        @else
            <x-crm.badge :tone="$row['counts']['stuck'] > 0 ? 'bad' : 'muted'" data-health-stuck>{{ __('crm.sync.health.stuck', ['n' => $row['counts']['stuck']]) }}</x-crm.badge>
        @endif
    </div>
@elseif ($row['inbound'] && $row['configured'])
    <div class="mb-1 text-[12.5px] text-ink-soft" data-health-cursor>{{ __('crm.sync.health.cursor', ['cursor' => $row['cursor'] ?? '—']) }}</div>
@endif
@if ($row['runs']->isNotEmpty())
    <details class="mt-1 text-[12.5px]" data-health-history>
        <summary class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary-dark sm:min-h-0">{{ __('crm.sync.health.history', ['n' => $row['runs']->count()]) }}</summary>
        <ul class="mt-1 divide-y divide-line rounded-lg border border-line">
            @foreach ($row['runs'] as $history)
                <li class="px-3 py-2" wire:key="sync-history-{{ $history->id }}">
                    <div class="flex flex-wrap items-center gap-1.5 tabular-nums">
                        <x-crm.badge :tone="['success' => $history->records_failed > 0 ? 'warn' : 'ok', 'failed' => 'bad', 'pending' => 'info'][$history->status->value] ?? 'muted'">{{ __('crm.sync.health.run.'.$history->status->value) }}</x-crm.badge>
                        <span>{{ ($history->started_at ?? $history->created_at)->timezone(config('app.timezone'))->translatedFormat('j M, H:i') }}</span>
                        @if ($history->started_at && $history->finished_at)<span class="text-ink-soft">· {{ __('crm.sync.health.seconds', ['n' => max(0, (int) $history->started_at->diffInSeconds($history->finished_at))]) }}</span>@endif
                        <span class="text-ink-soft">· {{ __('crm.sync.counts', ['created' => $history->records_created, 'updated' => $history->records_updated, 'failed' => $history->records_failed]) }}</span>
                    </div>
                    @foreach ((array) ($history->response['warnings'] ?? []) as $warning)
                        <p class="text-warn-fg">{{ \App\Services\OneC\SyncResult::render($warning) }}</p>
                    @endforeach
                    @if ($history->error)
                        <p class="break-words text-bad-fg">{{ \Illuminate\Support\Str::limit(\App\Services\OneC\ExchangeHealth::scrub($history->error), 300) }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
@endif
