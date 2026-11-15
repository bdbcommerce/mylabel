{{--
    Bank accounts (spec §4.8, decisions 10 + Q3/Q4): admin + finance add / edit / remove, every change logged; full
    numbers for admin, finance and purchase manager, last 4 digits for everyone else.
--}}
@php($accounts = $company->bankAccounts()->orderByDesc('is_default')->orderBy('id')->get())
<section @class([$editing === 'bank' ? $editingCard : $card]) aria-labelledby="bk-title" data-bank-card>
    <div class="{{ $head }}">
        <div class="min-w-0 flex-1">
            <h2 id="bk-title" class="text-[15px] font-bold">{{ __('companies.bank.title') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ $can['bank'] ? __('companies.bank.hint_editor') : __('companies.bank.hint_viewer') }}</p>
        </div>
        @if ($can['bank'] && $editing !== 'bank')
            <button type="button" wire:click="startEdit('bank')" class="{{ $btn }}" data-action="add-bank"><x-crm.icon name="plus" :size="14" /> {{ __('companies.bank.add') }}</button>
        @endif
    </div>
    {!! $savedLine('bank') ? '<div class="px-4 pt-3 sm:px-4.5">'.$savedLine('bank').'</div>' : '' !!}
    @if ($editing === 'bank')
        <form wire:submit="saveBank" class="{{ $body }} flex flex-col gap-3 border-b border-line" novalidate>
            <p class="rounded-lg bg-warn-bg px-3 py-2 text-[13px] text-warn-fg">{{ __('companies.bank.warning') }}</p>
            <div class="grid gap-3 sm:grid-cols-2">
                {!! $field('bank.bank_name', __('companies.fields.bank_name'), required: true) !!}
                @if ($company->is_foreign)
                    {!! $field('bank.swift', __('companies.fields.swift'), required: true) !!}
                    {!! $field('bank.account_number', __('companies.fields.iban'), required: true) !!}
                @else
                    {!! $field('bank.mfo', __('companies.fields.mfo'), required: true) !!}
                    {!! $field('bank.account_number', __('companies.fields.account_number'), required: true) !!}
                @endif
                <div>
                    <label for="f-bank-currency" class="{{ $lbl }}">{{ __('companies.fields.currency') }}</label>
                    <select id="f-bank-currency" wire:model="bank.currency" class="{{ $input }}">
                        @foreach (\App\Services\Companies\BankAccounts::CURRENCIES as $currency)
                            <option value="{{ $currency }}">{{ $currency }}</option>
                        @endforeach
                    </select>
                    @error('bank.currency')<p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                </div>
            </div>
            <label class="flex min-h-11 items-center gap-2 text-sm sm:text-[13px]"><input type="checkbox" wire:model="bank.is_default" class="size-4 accent-primary"> {{ __('companies.bank.default') }}</label>
            <div class="flex justify-end gap-2">
                <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                <button type="submit" class="{{ $btnPrimary }}" data-action="save-bank">{{ __('crm.settings.save') }}</button>
            </div>
        </form>
    @endif
    @if ($accounts->isEmpty())
        <p class="{{ $body }} text-sm text-ink-soft">{{ __('companies.bank.none') }}</p>
    @else
        <ul class="divide-y divide-line">
            @foreach ($accounts as $account)
                <li wire:key="bank-{{ $account->id }}" class="flex flex-wrap items-start gap-2 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" data-bank-account="{{ $account->id }}">
                    <div class="min-w-0 flex-1">
                        <div class="font-semibold">{{ $account->bank_name }} @if ($account->is_default)<x-crm.badge tone="ok">{{ __('companies.bank.default_badge') }}</x-crm.badge>@endif</div>
                        <div class="mt-0.5 font-mono tabular-nums" data-account-number>
                            {{ $can['bankNumbers'] ? \App\Services\Companies\BankAccounts::grouped($account->account_number) : \App\Services\Companies\BankAccounts::mask($account->account_number) }} · {{ $account->currency }}
                        </div>
                        <div class="text-ink-soft">{{ $account->swift ? 'SWIFT '.$account->swift : 'MFO '.($account->mfo ?? '—') }}</div>
                    </div>
                    @if ($can['bank'] && $editing === null)
                        <button type="button" wire:click="startEdit('bank', {{ $account->id }})" class="{{ $btn }}">{{ __('companies.edit') }}</button>
                        <button type="button" class="{{ $btn }}" aria-label="{{ __('companies.bank.remove') }}" data-action="remove-bank"
                                x-on:click="$store.confirm.ask({ title: @js(__('companies.bank.remove_title')), body: @js(\App\Services\Companies\BankAccounts::describe($account)), confirm: @js(__('companies.bank.remove')), tone: 'danger', action: () => $wire.removeBank({{ $account->id }}) })"><x-crm.icon name="trash" :size="14" /></button>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
