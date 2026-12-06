{{-- S16 Part B: cron heartbeat, queue backlog and the overall 1C exchange status above the lines. --}}
@php
    $fmt = fn (?float $minutes) => $minutes === null ? '—' : ($minutes < 60 ? __('crm.sync.health.minutes', ['n' => (int) floor($minutes)]) : __('crm.sync.health.hours', ['n' => (int) floor($minutes / 60)]));
    $cronTone = ['ok' => 'ok', 'warn' => 'warn', 'down' => 'bad', 'never' => 'muted'][$health['cron']['level']];
@endphp
<section class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3" aria-label="{{ __('crm.sync.health.strip') }}" data-sync-health-strip>
    <div class="rounded-[14px] border border-line bg-white px-4 py-3 text-[13px]" data-sync-cron>
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="font-semibold">{{ __('crm.sync.health.cron') }}</span>
            <x-crm.badge :tone="$cronTone" data-cron-level="{{ $health['cron']['level'] }}">{{ __('crm.sync.health.cron_level.'.$health['cron']['level']) }}</x-crm.badge>
        </div>
        <p class="mt-1 text-ink-soft">
            @if ($health['cron']['last_ran_at'])
                {{ __('crm.sync.health.cron_last', ['at' => $health['cron']['last_ran_at']->translatedFormat('j M, H:i'), 'ago' => $fmt($health['cron']['age_minutes'])]) }}
            @else
                {{ __('crm.sync.health.cron_never') }}
            @endif
        </p>
        @if ($health['cron']['level'] === 'down')
            <p class="mt-1 text-bad-fg">{{ __('crm.sync.health.cron_down_note') }}</p>
        @endif
        @if ($health['cron']['commands_stale'])
            {{-- Beats come but the scheduled commands (separate processes) don't: the likely cause, named. --}}
            <p class="mt-1 font-semibold text-bad-fg" role="alert" data-commands-stale>{{ __('crm.sync.health.commands_stale') }}</p>
        @endif
    </div>
    <div class="rounded-[14px] border border-line bg-white px-4 py-3 text-[13px]" data-sync-queue>
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="font-semibold">{{ __('crm.sync.health.queue') }}</span>
            <x-crm.badge :tone="$health['queue']['problem'] ? 'bad' : 'ok'">{{ __($health['queue']['problem'] ? 'crm.sync.health.status.failing' : 'crm.sync.health.status.ok') }}</x-crm.badge>
        </div>
        <p class="mt-1 text-ink-soft tabular-nums">{{ __('crm.sync.health.queue_line', ['waiting' => $health['queue']['waiting'], 'oldest' => $fmt($health['queue']['oldest_minutes']), 'failed' => $health['queue']['failed']]) }}</p>
        <p class="text-ink-soft tabular-nums" data-queue-running>{{ __('crm.sync.health.queue_running', ['running' => $health['queue']['running']]) }}</p>
        @if ($health['queue']['stuck_running'] > 0)
            <p class="mt-1 text-bad-fg" data-queue-stuck-running>{{ __('crm.sync.health.queue_stuck_running', ['count' => $health['queue']['stuck_running']]) }}</p>
        @endif
        @if ($health['queue']['failed'] > 0 && $canRun)
            <div class="mt-1 flex flex-wrap gap-x-3">
                <button type="button" wire:click="retryFailedJobs" class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary-dark hover:underline sm:min-h-0" data-retry-failed>{{ __('crm.sync.health.retry_failed') }}</button>
                <button type="button" data-discard-failed class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-bad-fg hover:underline sm:min-h-0"
                        x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('crm.sync.health.discard_title')) }}, body: {{ \Illuminate\Support\Js::from(trans_choice('crm.sync.health.discard_body', $health['queue']['failed'], ['count' => $health['queue']['failed']]).' '.__('crm.sync.health.discard_list', ['jobs' => $failedJobs])) }}, confirm: {{ \Illuminate\Support\Js::from(__('crm.sync.health.discard_confirm')) }}, tone: 'danger', action: () => $wire.discardFailedJobs() })">{{ __('crm.sync.health.discard_failed') }}</button>
            </div>
        @endif
    </div>
    <div class="rounded-[14px] border border-line bg-white px-4 py-3 text-[13px]" data-sync-overall>
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="font-semibold">{{ __('crm.sync.health.overall') }}</span>
            <x-crm.badge :tone="['ok' => 'ok', 'late' => 'warn', 'failing' => 'bad'][$health['overall']]" data-overall="{{ $health['overall'] }}">{{ __('crm.sync.health.status.'.$health['overall']) }}</x-crm.badge>
        </div>
        @if ($canManageAlerts)
            <label class="mt-2 flex min-h-11 cursor-pointer items-center gap-2 sm:min-h-0">
                <input type="checkbox" wire:click="toggleAlerts" @checked($alertsOn) class="size-4" data-alerts-toggle>
                <span>{{ __('crm.sync.health.alerts_toggle') }}</span>
            </label>
        @else
            <p class="mt-1 text-ink-soft">{{ __($alertsOn ? 'crm.sync.health.alerts_on' : 'crm.sync.health.alerts_off') }}</p>
        @endif
    </div>
</section>
