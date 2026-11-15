<div wire:poll.30s.visible>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.integrations') }} / {{ __('crm.nav.sync-1c') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.sync-1c') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-ink-soft">{{ __('crm.sync.intro') }}</p>
    </div>

    @if (! $isConnected)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="alert" data-sync-not-configured>
            <div class="font-semibold">{{ __('crm.sync.not_configured_title') }}</div>
            <div class="mt-0.5">{{ __('crm.sync.not_configured_body') }}</div>
        </div>
    @else
        <div class="mb-4 text-[13px] text-ink-soft" data-sync-connected>{{ __('crm.sync.connected', ['host' => $host]) }}</div>
    @endif

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <ul class="divide-y divide-line">
            @foreach ($types as $type)
                @php($run = $this->latestRuns->get($type->displayOperation()))
                @php($configured = $type->isConfigured())
                @php($isRunning = $run !== null && $run->status === \App\Enums\IntegrationLogStatus::Pending)
                <li wire:key="sync-{{ $type->value }}" class="flex flex-col gap-3 px-4 py-3.5 @3xl:flex-row @3xl:items-center sm:px-4.5" data-sync-line="{{ $type->value }}">
                    <div class="min-w-0 flex-1 @3xl:max-w-[34%]">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-semibold">{{ $type->label() }}</span>
                            <span class="rounded-full bg-muted-bg px-2 py-0.5 text-[11.5px] font-bold whitespace-nowrap text-muted-fg">{{ __('crm.sync.direction.'.$type->direction()->value) }}</span>
                        </div>
                        <div class="mt-0.5 text-[12.5px] text-ink-soft">{{ $type->hint() }}</div>
                    </div>

                    <div class="min-w-0 flex-1 text-[13px]">
                        @if ($type === \App\Enums\OneCSyncType::Offers)
                            @php($counts = $this->offerCounts)
                            <div class="mb-1 flex flex-wrap items-center gap-1.5" data-offer-sync-counts>
                                <x-crm.badge tone="info">{{ __('crm.sync.document_state.pending') }}: {{ $counts['pending'] }}</x-crm.badge>
                                <x-crm.badge tone="ok">{{ __('crm.sync.document_state.synced') }}: {{ $counts['synced'] }}</x-crm.badge>
                                <x-crm.badge :tone="$counts['failed'] > 0 ? 'bad' : 'muted'">{{ __('crm.sync.document_state.failed') }}: {{ $counts['failed'] }}</x-crm.badge>
                            </div>
                            @if ($counts['failed'] > 0)
                                <p class="mb-1 font-semibold text-bad-fg" role="alert" data-offer-sync-problem>{{ __('crm.sync.offer_problem', ['count' => $counts['failed']]) }}</p>
                            @endif
                        @elseif ($type === \App\Enums\OneCSyncType::SalesContracts)
                            @php($counts = $this->contractCounts)
                            <div class="mb-1 flex flex-wrap items-center gap-1.5" data-contract-sync-counts>
                                <x-crm.badge tone="info">{{ __('crm.sync.document_state.pending') }}: {{ $counts['pending'] }}</x-crm.badge>
                                <x-crm.badge tone="ok">{{ __('crm.sync.document_state.synced') }}: {{ $counts['synced'] }}</x-crm.badge>
                                <x-crm.badge :tone="$counts['failed'] > 0 ? 'bad' : 'muted'">{{ __('crm.sync.document_state.failed') }}: {{ $counts['failed'] }}</x-crm.badge>
                            </div>
                            @if ($counts['failed'] > 0)
                                <p class="mb-1 font-semibold text-bad-fg" role="alert" data-contract-sync-problem>{{ __('orders.sync.contract_problem', ['count' => $counts['failed']]) }}</p>
                            @endif
                        @endif
                        @if ($run === null)
                            <span class="text-ink-soft">{{ __('crm.sync.never_run') }}</span>
                        @else
                            <div class="flex flex-wrap items-center gap-1.5">
                                @if ($isRunning)
                                    <x-crm.badge tone="info">{{ __('crm.sync.result.running') }}</x-crm.badge>
                                @elseif ($run->status === \App\Enums\IntegrationLogStatus::Success)
                                    <x-crm.badge :tone="$run->records_failed > 0 ? 'warn' : 'ok'">{{ $run->records_failed > 0 ? __('crm.sync.result.partial') : __('crm.sync.result.ok') }}</x-crm.badge>
                                @else
                                    <x-crm.badge tone="bad">{{ __('crm.sync.result.error') }}</x-crm.badge>
                                @endif
                                <time class="text-ink-soft tabular-nums" datetime="{{ $run->started_at?->toIso8601String() }}">
                                    {{ ($run->started_at ?? $run->created_at)->timezone(config('app.timezone'))->translatedFormat('j M Y, H:i') }}
                                </time>
                                @if ($run->trigger)
                                    <span class="text-ink-soft">· {{ $run->trigger->label() }}@if ($run->triggeredBy) ({{ $run->triggeredBy->name }})@endif</span>
                                @endif
                            </div>
                            @unless ($isRunning)
                                <div class="mt-1 text-ink-soft tabular-nums" data-sync-counts>
                                    {{ __('crm.sync.counts', ['created' => $run->records_created, 'updated' => $run->records_updated, 'failed' => $run->records_failed]) }}
                                </div>
                            @endunless
                            @if ($type === \App\Enums\OneCSyncType::CompanyCreate && $lastCompany)
                                <div class="mt-1 text-ink-soft">{{ __('crm.sync.last_company', ['company' => $lastCompany->displayName()]) }}</div>
                            @endif
                            @if ($run->error)
                                <p class="mt-1 line-clamp-2 break-words {{ $run->status === \App\Enums\IntegrationLogStatus::Failed ? 'text-bad-fg' : 'text-warn-fg' }}" title="{{ $run->error }}">{{ $run->error }}</p>
                            @endif
                        @endif
                    </div>

                    <div class="flex flex-none flex-col items-stretch gap-1 @3xl:w-44 @3xl:items-end">
                        @unless ($configured)
                            <x-crm.badge tone="muted" class="self-start @3xl:self-end">{{ __('crm.sync.not_configured') }}</x-crm.badge>
                        @endunless
                        @if ($canRun)
                            @if ($configured)
                                <button type="button" data-sync-now="{{ $type->value }}"
                                        x-on:click="$store.confirm.ask({ title: @js(__('crm.sync.confirm.title', ['type' => $type->label()])), body: @js(__('crm.sync.confirm.body')), confirm: @js(__('crm.sync.sync_now')), busy: @js(__('crm.sync.confirm.busy')), action: () => $wire.syncNow(@js($type->value)) })"
                                        class="inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                                    <x-crm.icon name="sync" :size="15" /> {{ __('crm.sync.sync_now') }}
                                </button>
                            @else
                                <button type="button" disabled aria-disabled="true" data-sync-now-disabled="{{ $type->value }}" title="{{ __('crm.sync.not_configured_line') }}"
                                        class="inline-flex min-h-11 cursor-not-allowed items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold text-ink-soft opacity-60 sm:min-h-9 sm:text-[13px]">
                                    <x-crm.icon name="sync" :size="15" /> {{ __('crm.sync.sync_now') }}
                                </button>
                            @endif
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </div>
</div>
