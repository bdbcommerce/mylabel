<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">
                <a href="{{ route('crm.users') }}" class="py-3.5 hover:underline sm:py-0">{{ __('crm.nav.users') }}</a> / {{ $user->name }}
            </div>
            <h1 class="mt-1 text-[22px] font-bold">{{ $user->name }}</h1>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 min-[1100px]:grid-cols-[1fr_2fr]">
        <section class="self-start overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.profile.account') }}</h2></div>
            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 px-4 py-4 text-sm sm:grid-cols-[110px_1fr] sm:gap-y-3 sm:px-4.5 sm:text-[13px] [&>dd]:mb-2.5 sm:[&>dd]:mb-0">
                <dt class="text-ink-soft">{{ __('crm.columns.email') }}</dt><dd class="break-all">{{ $user->email }}</dd>
                <dt class="text-ink-soft">{{ __('crm.columns.phone') }}</dt><dd>{{ $user->phone ? '+'.$user->phone : '—' }}</dd>
                <dt class="text-ink-soft">{{ __('crm.columns.roles') }}</dt>
                <dd class="flex flex-wrap gap-1.5">
                    @forelse ($user->getRoleNames() as $roleName)
                        <x-crm.badge tone="info" wire:key="role-{{ $roleName }}">{{ __("crm.roles.{$roleName}") }}</x-crm.badge>
                    @empty
                        <x-crm.badge tone="bad">{{ __('crm.roles.none') }}</x-crm.badge>
                    @endforelse
                </dd>
                <dt class="text-ink-soft"><label for="user-work-phone">{{ __('crm.profile.work_phone') }}</label></dt>
                <dd>
                    <form wire:submit="saveWorkPhone" class="flex flex-col gap-1.5 sm:flex-row" data-work-phone>
                        <input id="user-work-phone" type="tel" inputmode="tel" wire:model="workPhone" aria-describedby="user-work-phone-hint"
                               class="min-h-11 w-full rounded-lg border border-line bg-canvas px-2.5 text-base outline-none focus:border-primary sm:min-h-0 sm:py-1.5 sm:text-[13px]">
                        <button type="submit" class="min-h-11 cursor-pointer rounded-lg border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-0 sm:text-[12.5px]">{{ __('crm.profile.save') }}</button>
                    </form>
                    <p id="user-work-phone-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('crm.profile.work_phone_hint') }}</p>
                    @error('workPhone') <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                    @if ($workPhoneSaved) <p class="mt-1 text-[12.5px] text-ok-fg" role="status">{{ $workPhoneSaved }}</p> @endif
                </dd>
                <dt class="text-ink-soft"><label for="user-locale">{{ __('crm.columns.language') }}</label></dt>
                <dd>
                    <select id="user-locale" wire:model.live="locale"
                            class="min-h-11 w-full cursor-pointer rounded-lg border border-line bg-canvas px-2.5 py-1.5 text-base outline-none focus:border-primary sm:min-h-0 sm:w-auto sm:text-[13px]">
                        @foreach (config('crm.locale_names') as $localeCode => $localeName)
                            <option value="{{ $localeCode }}" lang="{{ $localeCode }}">{{ $localeName }}</option>
                        @endforeach
                    </select>
                    @error('locale') <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                </dd>
                <dt class="text-ink-soft">Telegram</dt>
                <dd>
                    @if ($user->hasTelegram())
                        <div class="flex flex-wrap items-center gap-2">
                            <x-crm.badge tone="ok">{{ $user->telegram_username ? '@'.$user->telegram_username : __('crm.profile.telegram_connected') }}</x-crm.badge>
                            <button type="button" data-action="unlink-telegram"
                                    x-on:click="$store.confirm.ask({ title: @js(__('crm.confirm.unlink_title')), body: @js(__('crm.sessions.unlink_confirm')), confirm: @js(__('crm.confirm.unlink_confirm')), busy: @js(__('crm.confirm.unlinking')), tone: 'danger', action: () => $wire.unlinkTelegram() })"
                                    class="inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-red-600 hover:underline sm:min-h-0 sm:text-[12.5px]">{{ __('crm.sessions.unlink') }}</button>
                        </div>
                    @else
                        <x-crm.badge tone="muted">{{ __('crm.profile.telegram_not_connected') }}</x-crm.badge>
                    @endif
                </dd>
            </dl>
        </section>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex flex-col items-stretch gap-3 border-b border-line px-4 py-4 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:px-4.5">
                <div>
                    <h2 class="text-[15px] font-bold">{{ __('crm.sessions.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('crm.sessions.hint') }}</p>
                </div>
                @if ($this->sessions->isNotEmpty())
                    <button type="button" data-action="end-all-sessions"
                            x-on:click="$store.confirm.ask({ title: @js(__('crm.confirm.end_all_title', ['name' => $user->name])), body: @js(__('crm.confirm.end_all_body', ['name' => $user->name])), confirm: @js(__('crm.confirm.end_all_confirm')), busy: @js(__('crm.confirm.ending')), tone: 'danger', action: () => $wire.endAllSessions() })"
                            class="min-h-11 w-full cursor-pointer rounded-[9px] border border-red-200 bg-white px-3 py-1.5 text-sm font-semibold text-red-600 hover:bg-bad-bg sm:min-h-0 sm:w-auto sm:text-[12.5px]">
                        {{ __('crm.sessions.end_all') }}
                    </button>
                @endif
            </div>

            @if ($this->sessions->isEmpty())
                <x-crm.empty-state icon="users" :title="__('crm.sessions.none_title')" :hint="__('crm.sessions.none_hint')" />
            @else
                {{-- Phones: one card per device with its End button always visible. --}}
                <ul class="divide-y divide-line sm:hidden">
                    @foreach ($this->sessions as $session)
                        <li wire:key="session-card-{{ $session->id }}" class="px-4 py-3.5 text-sm">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold">{{ $this->deviceLabel($session->user_agent) }}</span>
                                @if ($session->id === session()->getId())
                                    <x-crm.badge tone="info">{{ __('crm.sessions.this_device') }}</x-crm.badge>
                                @endif
                            </div>
                            <div class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-ink-soft">
                                <span class="font-mono text-[13px] break-all">{{ $session->ip_address ?? '—' }}</span>
                                <span>{{ \Illuminate\Support\Carbon::createFromTimestamp($session->last_activity)->diffForHumans() }}</span>
                            </div>
                            <button type="button" x-on:click="$store.confirm.ask({ title: @js(__('crm.confirm.end_session_title')), body: @js(__('crm.confirm.end_session_body')), confirm: @js(__('crm.confirm.end_session_confirm')), busy: @js(__('crm.confirm.ending')), tone: 'danger', action: () => $wire.endSession(@js($session->id)) })"
                                    class="mt-2.5 min-h-11 w-full cursor-pointer rounded-[9px] border border-red-200 bg-white px-3 text-sm font-semibold text-red-600 hover:bg-bad-bg">
                                {{ __('crm.sessions.end') }}
                            </button>
                        </li>
                    @endforeach
                </ul>

                <div class="hidden overflow-x-auto sm:block">
                    <table class="w-full min-w-[560px] border-collapse text-[13px]">
                        <thead>
                            <tr>
                                @foreach (['device', 'ip', 'last_active'] as $column)
                                    <th class="border-b border-line px-4.5 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __("crm.sessions.{$column}") }}</th>
                                @endforeach
                                <th class="border-b border-line"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->sessions as $session)
                                <tr wire:key="session-{{ $session->id }}" class="border-b border-line last:border-b-0">
                                    <td class="px-4.5 py-3 whitespace-nowrap">
                                        <span class="font-semibold">{{ $this->deviceLabel($session->user_agent) }}</span>
                                        @if ($session->id === session()->getId())
                                            <x-crm.badge tone="info" class="ml-1.5">{{ __('crm.sessions.this_device') }}</x-crm.badge>
                                        @endif
                                    </td>
                                    <td class="px-4.5 py-3 font-mono text-xs whitespace-nowrap text-ink-soft">{{ $session->ip_address ?? '—' }}</td>
                                    <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ \Illuminate\Support\Carbon::createFromTimestamp($session->last_activity)->diffForHumans() }}</td>
                                    <td class="px-4.5 py-3 text-right">
                                        <button type="button" x-on:click="$store.confirm.ask({ title: @js(__('crm.confirm.end_session_title')), body: @js(__('crm.confirm.end_session_body')), confirm: @js(__('crm.confirm.end_session_confirm')), busy: @js(__('crm.confirm.ending')), tone: 'danger', action: () => $wire.endSession(@js($session->id)) })"
                                                class="cursor-pointer rounded-lg border border-red-200 bg-white px-3 py-1.5 text-[12.5px] font-semibold text-red-600 hover:bg-bad-bg">
                                            {{ __('crm.sessions.end') }}
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</div>
