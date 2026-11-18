{{-- The list's "Keyingi qadam" (spec §3.1): what has to happen next, overdue dates with the word and an icon. --}}
@php($s = \App\Enums\InvestmentAgreementStatus::class)
@php($confirmed = $agreement->settlements->contains(fn ($settlement) => $settlement->status === \App\Enums\InvestmentSettlementStatus::Confirmed))
@if ($agreement->isWaiting() || $confirmed)
    <span>{{ __('investments_ui.next.admin') }}</span>
@elseif ($agreement->status === $s::Active && $agreement->ends_on)
    <span>{{ __('investments_ui.next.until', ['date' => $agreement->ends_on->translatedFormat('j M')]) }}</span>
@elseif ($agreement->status === $s::Ended)
    <span class="text-bad-fg"><x-crm.icon name="warn" :size="12" class="inline" /> {{ __('investments_ui.next.settle', ['days' => (int) max(0, $agreement->ends_on?->diffInDays(today()) ?? 0)]) }}</span>
@elseif ($agreement->status === $s::RunOff && $agreement->run_off_next_settlement_on)
    @php($late = ! $agreement->run_off_next_settlement_on->gt(today()))
    <span @class(['text-bad-fg' => $late])>@if ($late)<x-crm.icon name="warn" :size="12" class="inline" /> {{ __('investments_ui.next.run_off_late', ['date' => $agreement->run_off_next_settlement_on->translatedFormat('j M')]) }}@else{{ __('investments_ui.next.run_off', ['date' => $agreement->run_off_next_settlement_on->translatedFormat('j M')]) }}@endif</span>
@else
    <span class="text-ink-soft">—</span>
@endif
