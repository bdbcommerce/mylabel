{{--
    "Refund money…" (S11 spec §3.8): amount (≤ credit), reason (fixed list; text for "other"), bank account radio cards
    (full numbers, admin / finance only; D5 accounts disabled with the reason linked), note. Bottom sheet on phones.
    Opens on the amount; Esc / Cancel close it and focus returns to the opener. Component trait: CreatesRefunds.
--}}
@if ($refundOpen)
    @php($inputClass = 'min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
    <div class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center" data-refund-modal
         x-data="{ opener: document.activeElement, close() { $wire.closeRefund().then(() => this.opener?.focus?.({ preventScroll: true })); } }"
         x-init="$nextTick(() => $refs.amount.focus())" x-on:keydown.escape.window="close()">
        <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
        <form wire:submit="createRefund" role="dialog" aria-modal="true" aria-labelledby="refund-title" x-trap.inert.noscroll="true"
              class="relative max-h-[92dvh] w-full overflow-y-auto rounded-t-[16px] bg-white p-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-lg sm:rounded-[14px] sm:p-5">
            <h2 id="refund-title" class="text-lg font-bold">{{ __('refunds.create.title') }}</h2>

            @if ($refundError)
                <div class="mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-sm text-bad-fg" role="alert" tabindex="-1" x-init="$el.focus()" data-refund-error>{{ $refundError }}</div>
            @endif

            <label for="refund-amount" class="mt-4 mb-1 block text-[13px] font-semibold">{{ __('refunds.fields.amount') }}</label>
            <input id="refund-amount" x-ref="amount" type="text" inputmode="numeric" wire:model="refundForm.amount" class="{{ $inputClass }}" aria-describedby="refund-amount-hint">
            <p id="refund-amount-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('refunds.create.max', ['amount' => \App\Services\Documents\OfferDocument::money(max(0, (float) $refundCredit))]) }}</p>

            <label for="refund-reason" class="mt-3 mb-1 block text-[13px] font-semibold">{{ __('refunds.fields.reason') }}</label>
            <select id="refund-reason" wire:model.live="refundForm.reason_code" class="{{ $inputClass }} cursor-pointer">
                @foreach (\App\Enums\RefundReason::cases() as $reason)
                    <option value="{{ $reason->value }}">{{ $reason->label() }}</option>
                @endforeach
            </select>

            <label for="refund-text" class="mt-3 mb-1 block text-[13px] font-semibold">{{ __('refunds.fields.text') }}@if ($refundForm['reason_code'] === 'other') *@endif</label>
            <textarea id="refund-text" wire:model="refundForm.reason_text" rows="2" maxlength="1000" class="w-full rounded-[9px] border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]"></textarea>

            <fieldset class="mt-3">
                <legend class="mb-1 text-[13px] font-semibold">{{ __('refunds.fields.account') }}</legend>
                @forelse ($this->refundAccounts as $row)
                    @php($account = $row['account'])
                    <label @class(['mb-2 flex min-h-11 items-start gap-2 rounded-[9px] border px-3 py-2 text-sm', 'cursor-pointer border-line hover:bg-muted-bg' => $row['refusal'] === null, 'border-line bg-muted-bg opacity-70' => $row['refusal'] !== null]) wire:key="refund-account-{{ $account->id }}">
                        <input type="radio" name="refund-account" value="{{ $account->id }}" wire:model="refundForm.bank_account_id" class="mt-1 size-4 flex-none"
                               @disabled($row['refusal'] !== null) @if ($row['refusal']) aria-describedby="refund-account-d5-{{ $account->id }}" @endif>
                        <span class="min-w-0">
                            <span class="font-semibold">{{ $account->bank_name }}</span>@if ($account->is_default) <x-crm.badge tone="muted">{{ __('refunds.create.default') }}</x-crm.badge>@endif
                            <span class="block font-mono text-[12.5px] break-all">{{ $account->mfo ? __('offer_document.mfo').' '.$account->mfo.' · ' : '' }}{{ $account->account_number }}</span>
                            @if ($row['refusal'])<span id="refund-account-d5-{{ $account->id }}" class="block text-[12.5px] text-warn-fg" data-d5>{{ $row['refusal'] }}</span>@endif
                        </span>
                    </label>
                @empty
                    <p class="text-sm text-bad-fg" data-no-account>{{ __('refunds.create.no_account') }}</p>
                @endforelse
            </fieldset>

            <p class="mt-2 text-[12.5px] text-ink-soft">{{ __('refunds.create.note') }}</p>

            <div class="mt-4 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" x-on:click="close()" class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-10 sm:text-[13px]">{{ __('crm.confirm.cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="createRefund" class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-10 sm:text-[13px]" data-action="create-refund">{{ __('refunds.create.submit') }}</button>
            </div>
        </form>
    </div>
@endif
