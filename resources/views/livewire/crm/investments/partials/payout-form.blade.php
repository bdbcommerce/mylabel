{{-- Request a payout (spec §3.5): type cards with their cap, amount (≤ cap), optional withholding → net, the investor's own accounts (D5 lock with the reason), note. --}}
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base font-normal outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
<section id="payout" class="overflow-hidden rounded-[14px] border border-line bg-white" data-payout-form>
    <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('investments_ui.payout.request') }}</h2></div>
    <div class="grid gap-3 px-4 py-4 sm:px-4.5">
        <fieldset class="grid gap-2 sm:grid-cols-2">
            <legend class="mb-1 text-[13px] font-semibold">{{ __('investments_ui.payout.type') }}</legend>
            @foreach ($payoutTypes as $type)
                @php($cap = $type === \App\Enums\InvestmentPayoutType::ProfitShare ? $this->caps['profit'] : $this->caps['principal'])
                <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                    <input type="radio" wire:model.live="payoutType" value="{{ $type->value }}" class="mt-1 size-4 accent-primary">
                    <span><b>{{ $type->label() }}</b><span class="block text-[12.5px] text-ink-soft">{{ __('investments_ui.payout.available') }} <x-crm.money :amount="$cap" /></span></span>
                </label>
            @endforeach
        </fieldset>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="text-[13px] font-semibold">{{ __('investments_ui.payout.amount') }}
                <input type="text" inputmode="numeric" wire:model="payoutAmount" class="{{ $input }}" @error('amount') aria-invalid="true" @enderror>
                @error('amount')<span class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
            </label>
            <label class="text-[13px] font-semibold">{{ __('investments_ui.payout.tax') }}
                <input type="text" inputmode="numeric" wire:model="payoutTax" class="{{ $input }}" @error('tax_withheld') aria-invalid="true" @enderror>
                <span class="mt-1 block text-[12px] font-normal text-ink-soft">{{ strlen((string) $agreement->company->tax_id) === 14 ? __('investments_ui.payout.tax_hint_individual') : __('investments_ui.payout.tax_hint') }}</span>
                @error('tax_withheld')<span class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
            </label>
        </div>
        <fieldset class="grid gap-2">
            <legend class="mb-1 text-[13px] font-semibold">{{ __('investments_ui.payout.account') }}</legend>
            @forelse ($this->bankAccounts as $account)
                @php($lockedReason = $this->lockedAccounts[$account->id] ?? null)
                <label @class(['flex min-h-11 items-start gap-3 rounded-[11px] border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-light', 'cursor-pointer' => ! $lockedReason, 'opacity-60' => $lockedReason])>
                    <input type="radio" wire:model="payoutAccount" value="{{ $account->id }}" class="mt-1 size-4 accent-primary" @disabled($lockedReason)>
                    <span>{{ $account->bank_name }} · {{ \App\Services\Companies\BankAccounts::mask($account->account_number) }}@if ($lockedReason)<span class="block text-[12px] text-ink-soft">{{ $lockedReason }}</span>@endif</span>
                </label>
            @empty
                <p class="text-[13px] text-ink-soft">{{ __('investments_ui.payout.no_accounts') }}</p>
            @endforelse
            @error('company_bank_account_id')<span class="text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
        </fieldset>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.payout.note') }}
            <textarea wire:model="payoutNote" rows="2" class="{{ $input }} py-2"></textarea>
        </label>
        <div>
            <button type="button" data-action="request-payout"
                    x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('investments_ui.payout.request')) }}, body: {{ \Illuminate\Support\Js::from(__('investments_ui.payout.confirm_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('investments_ui.payout.send')) }}, busy: {{ \Illuminate\Support\Js::from(__('crm.confirm.working')) }}, action: () => $wire.requestPayout() })"
                    class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('investments_ui.payout.send') }}…</button>
        </div>
    </div>
</section>
