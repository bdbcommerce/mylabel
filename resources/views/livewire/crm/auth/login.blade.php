<div class="w-full max-w-sm rounded-[14px] border border-line bg-white p-5 sm:p-6">
    <h1 class="mb-1 text-[22px] font-bold">{{ __('crm.auth.title') }}</h1>
    <p class="mb-5 text-[13px] text-ink-soft">{{ __('crm.auth.subtitle') }}</p>

    <div class="mb-5 grid grid-cols-2 gap-1 rounded-[11px] bg-muted-bg p-1" role="tablist">
        @foreach (['password' => __('crm.auth.method_password'), 'telegram' => __('crm.auth.method_telegram')] as $methodKey => $methodLabel)
            <button type="button" role="tab" wire:click="useMethod('{{ $methodKey }}')" wire:key="method-{{ $methodKey }}"
                    aria-selected="{{ $method === $methodKey ? 'true' : 'false' }}"
                    @class([
                        'min-h-11 cursor-pointer rounded-[9px] px-2 py-2 text-sm leading-tight font-semibold sm:min-h-0 sm:px-3 sm:text-[13px]',
                        'bg-white text-ink shadow-sm' => $method === $methodKey,
                        'text-ink-soft hover:text-ink' => $method !== $methodKey,
                    ])>{{ $methodLabel }}</button>
        @endforeach
    </div>

    @if ($method === 'password')
        <form wire:submit="authenticate" class="space-y-4" wire:key="form-password">
            <div>
                <label for="email" class="mb-1.5 block text-sm font-semibold sm:text-[13px]">{{ __('crm.auth.email') }}</label>
                <input wire:model="email" id="email" type="email" autocomplete="username" required autofocus
                       class="w-full rounded-[9px] border border-line bg-canvas px-3 py-2.5 text-base outline-none sm:text-sm focus:border-primary focus:ring-2 focus:ring-primary-light">
                @error('email') <p class="mt-1.5 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password" class="mb-1.5 block text-sm font-semibold sm:text-[13px]">{{ __('crm.auth.password') }}</label>
                <input wire:model="password" id="password" type="password" autocomplete="current-password" required
                       class="w-full rounded-[9px] border border-line bg-canvas px-3 py-2.5 text-base outline-none sm:text-sm focus:border-primary focus:ring-2 focus:ring-primary-light">
                @error('password') <p class="mt-1.5 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
            </div>

            <button type="submit" wire:loading.attr="disabled"
                    class="min-h-12 w-full cursor-pointer rounded-[9px] bg-primary px-4 py-3 text-[15px] font-semibold sm:min-h-0 sm:text-[13px] text-white hover:bg-primary-dark disabled:opacity-60">
                <span wire:loading.remove wire:target="authenticate">{{ __('crm.auth.submit') }}</span>
                <span wire:loading wire:target="authenticate">{{ __('crm.auth.submitting') }}</span>
            </button>
        </form>
    @elseif (! $codeSent)
        <form wire:submit="sendCode" class="space-y-4" wire:key="form-phone">
            <div>
                <label for="phone" class="mb-1.5 block text-sm font-semibold sm:text-[13px]">{{ __('crm.auth.phone') }}</label>
                <input wire:model="phone" id="phone" type="tel" inputmode="tel" autocomplete="tel" required autofocus
                       placeholder="+998 90 123 45 67"
                       class="w-full rounded-[9px] border border-line bg-canvas px-3 py-2.5 text-base outline-none sm:text-sm focus:border-primary focus:ring-2 focus:ring-primary-light">
                @error('phone') <p class="mt-1.5 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                <p class="mt-1.5 text-[12.5px] text-ink-soft">{{ __('crm.auth.phone_hint') }}</p>
            </div>

            <button type="submit" wire:loading.attr="disabled"
                    class="min-h-12 w-full cursor-pointer rounded-[9px] bg-primary px-4 py-3 text-[15px] font-semibold sm:min-h-0 sm:text-[13px] text-white hover:bg-primary-dark disabled:opacity-60">
                <span wire:loading.remove wire:target="sendCode">{{ __('crm.auth.send_code') }}</span>
                <span wire:loading wire:target="sendCode">{{ __('crm.auth.sending_code') }}</span>
            </button>
        </form>
    @else
        <form wire:submit="verifyCode" class="space-y-4" wire:key="form-code">
            <p class="rounded-[9px] bg-info-bg px-3 py-2.5 text-[13px] text-info-fg">{{ __('crm.auth.code_sent', ['phone' => $phone]) }}</p>

            <div>
                <label for="code" class="mb-1.5 block text-sm font-semibold sm:text-[13px]">{{ __('crm.auth.code') }}</label>
                <input wire:model="code" id="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus
                       class="w-full rounded-[9px] border border-line bg-canvas px-3 py-2.5 text-center font-mono text-xl tracking-[0.5em] outline-none focus:border-primary focus:ring-2 focus:ring-primary-light">
                @error('code') <p class="mt-1.5 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
                @error('phone') <p class="mt-1.5 text-[12.5px] text-bad-fg">{{ $message }}</p> @enderror
            </div>

            <button type="submit" wire:loading.attr="disabled"
                    class="min-h-12 w-full cursor-pointer rounded-[9px] bg-primary px-4 py-3 text-[15px] font-semibold sm:min-h-0 sm:text-[13px] text-white hover:bg-primary-dark disabled:opacity-60">
                <span wire:loading.remove wire:target="verifyCode">{{ __('crm.auth.submit') }}</span>
                <span wire:loading wire:target="verifyCode">{{ __('crm.auth.submitting') }}</span>
            </button>

            <div class="flex flex-wrap items-center justify-between gap-x-3 text-sm sm:text-[13px]">
                <button type="button" wire:click="sendCode" class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary hover:underline">{{ __('crm.auth.resend_code') }}</button>
                <button type="button" wire:click="useAnotherNumber" class="inline-flex min-h-11 cursor-pointer items-center text-ink-soft hover:underline">{{ __('crm.auth.another_number') }}</button>
            </div>
        </form>
    @endif

    {{-- Local only (APP_ENV=local): seeded staff accounts, click to fill the form. --}}
    @if ($this->devAccounts->isNotEmpty())
        <section class="mt-6 rounded-[11px] border border-dashed border-warn-fg bg-warn-bg p-3" aria-labelledby="dev-accounts-title">
            <div class="mb-2 flex items-center justify-between gap-2">
                <h2 id="dev-accounts-title" class="text-xs font-bold tracking-wide text-warn-fg uppercase">{{ __('dev.accounts_title') }}</h2>
                <span class="text-[12px] text-warn-fg">{{ __('dev.password_is') }} <code class="rounded bg-white/70 px-1 font-mono font-bold">{{ \App\Livewire\Crm\Auth\Login::DEV_PASSWORD }}</code></span>
            </div>
            <ul class="space-y-1">
                @foreach ($this->devAccounts as $devAccount)
                    <li wire:key="dev-account-{{ $devAccount->id }}">
                        <button type="button" wire:click="fillDevAccount('{{ $devAccount->email }}')"
                                class="flex min-h-11 w-full cursor-pointer items-center justify-between gap-3 rounded-lg bg-white/70 px-3 py-2 text-left sm:min-h-0 text-[12.5px] hover:bg-white">
                            <span class="font-semibold text-ink">{{ __('crm.roles.'.$devAccount->getRoleNames()->first()) }}</span>
                            <span class="truncate font-mono text-ink-soft">{{ $devAccount->email }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-[12px] text-warn-fg">{{ __('dev.accounts_hint') }}</p>
        </section>
    @endif
</div>
