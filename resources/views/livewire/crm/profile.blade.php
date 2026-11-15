<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.profile.title') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ $user->name }}</h1>
    </div>

    <div class="grid max-w-3xl grid-cols-1 gap-4">
        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.profile.account') }}</h2></div>
            <dl class="grid grid-cols-1 gap-x-4 gap-y-1 px-4 py-4 text-sm sm:grid-cols-[140px_1fr] sm:gap-y-3 sm:px-4.5 sm:text-[13px] [&>dd]:mb-2.5 sm:[&>dd]:mb-0">
                <dt class="text-ink-soft">{{ __('crm.columns.email') }}</dt><dd class="break-all">{{ $user->email }}</dd>
                <dt class="text-ink-soft">{{ __('crm.columns.phone') }}</dt><dd>{{ $user->phone ? '+'.$user->phone : '—' }}</dd>
                <dt class="text-ink-soft">{{ __('crm.columns.roles') }}</dt>
                <dd class="flex flex-wrap gap-1.5">
                    @foreach ($user->getRoleNames() as $roleName)
                        <x-crm.badge tone="info" wire:key="role-{{ $roleName }}">{{ __("crm.roles.{$roleName}") }}</x-crm.badge>
                    @endforeach
                </dd>
            </dl>
        </section>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-work-phone>
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.profile.contact_on_offers') }}</h2></div>
            <form wire:submit="saveWorkPhone" class="px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                <label for="work-phone" class="mb-1 block font-semibold">{{ __('crm.profile.work_phone') }}</label>
                <div class="flex flex-col gap-2 sm:flex-row">
                    <input id="work-phone" type="tel" inputmode="tel" wire:model="workPhone" placeholder="+998 71 200 45 45" aria-describedby="work-phone-hint"
                           class="min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:max-w-xs sm:text-[13px]">
                    <button type="submit" class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('crm.profile.save') }}</button>
                </div>
                <p id="work-phone-hint" class="mt-1.5 text-ink-soft">{{ __('crm.profile.work_phone_hint') }}</p>
                @error('workPhone') <p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                @if ($workPhoneSaved) <p class="mt-1 text-[12.5px] text-ok-fg" role="status">{{ $workPhoneSaved }}</p> @endif
            </form>
        </section>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.profile.language') }}</h2></div>
            <div class="px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('crm.profile.language') }}">
                    @foreach (config('crm.locale_names') as $localeCode => $localeName)
                        <label wire:key="locale-{{ $localeCode }}" lang="{{ $localeCode }}"
                               @class([
                                   'inline-flex min-h-12 cursor-pointer items-center gap-2 rounded-[9px] border px-4 text-sm font-semibold',
                                   'border-primary bg-primary-light text-primary-dark' => $locale === $localeCode,
                                   'border-line bg-white text-ink hover:bg-muted-bg' => $locale !== $localeCode,
                               ])>
                            <input type="radio" wire:model.live="locale" value="{{ $localeCode }}" class="accent-primary">
                            {{ $localeName }}
                        </label>
                    @endforeach
                </div>
                @error('locale') <p class="mt-1.5 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                <p class="mt-3 text-ink-soft">{{ __('crm.profile.language_hint') }}</p>
            </div>
        </section>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 class="text-[15px] font-bold">Telegram</h2>
                @if ($user->hasTelegram())
                    <x-crm.badge tone="ok">{{ __('crm.profile.telegram_connected') }}</x-crm.badge>
                @else
                    <x-crm.badge tone="muted">{{ __('crm.profile.telegram_not_connected') }}</x-crm.badge>
                @endif
            </div>

            <div class="space-y-4 px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                @if ($user->hasTelegram())
                    <p>{{ __('crm.profile.telegram_connected_hint', ['username' => $user->telegram_username ? '@'.$user->telegram_username : '—', 'date' => $user->telegram_linked_at ? \App\Services\Documents\OfferDocument::sentenceDate($user->telegram_linked_at) : null]) }}</p>
                    <button type="button" data-action="disconnect-telegram"
                            x-on:click="$store.confirm.ask({ title: @js(__('crm.confirm.disconnect_title')), body: @js(__('crm.profile.disconnect_confirm')), confirm: @js(__('crm.confirm.disconnect_confirm')), tone: 'danger', action: () => $wire.disconnectTelegram() })"
                            class="min-h-11 w-full cursor-pointer rounded-[9px] border border-red-200 bg-white px-4 py-2.5 text-sm font-semibold text-red-600 hover:bg-bad-bg sm:w-auto sm:text-[13px]">
                        {{ __('crm.profile.disconnect') }}
                    </button>
                @elseif ($telegramLinkUrl)
                    {{-- Poll so the page flips to "connected" as soon as the bot finishes linking. --}}
                    <div wire:poll.4s class="space-y-3">
                        <p>{{ __('crm.profile.link_steps') }}</p>
                        <a href="{{ $telegramLinkUrl }}" target="_blank" rel="noopener"
                           class="inline-flex min-h-11 w-full items-center justify-center rounded-[9px] bg-primary px-4 py-3 text-[15px] font-semibold text-white hover:bg-primary-dark sm:w-auto sm:text-[13px]">
                            {{ __('crm.profile.open_telegram') }}
                        </a>
                        <p class="text-ink-soft">{{ __('crm.profile.link_expires') }}</p>
                    </div>
                @else
                    <p class="text-ink-soft">{{ __('crm.profile.telegram_why') }}</p>
                    <button type="button" wire:click="connectTelegram"
                            class="min-h-11 w-full cursor-pointer rounded-[9px] bg-primary px-4 py-3 text-[15px] font-semibold text-white hover:bg-primary-dark sm:w-auto sm:text-[13px]">
                        {{ __('crm.profile.connect') }}
                    </button>
                @endif
            </div>
        </section>
    </div>
</div>
