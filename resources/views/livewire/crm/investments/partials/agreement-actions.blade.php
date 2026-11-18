{{-- The agreement's commands by state (spec §3.2 table); each one only when the policy allows it, confirms via x-crm.confirm-modal. --}}
@php($s = \App\Enums\InvestmentAgreementStatus::class)
@php($user = auth()->user())
@php($busy = __('crm.confirm.working'))
@php($reasonLabel = __('crm.confirm.reason'))

@if ($agreement->isWaiting())
    <p class="rounded-[9px] bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" data-waiting>{{ __('investments_ui.actions.waiting', ['days' => (int) $agreement->submitted_at->diffInDays(now())]) }}</p>
@endif

@can('update', $agreement)
    {{-- Disabled with the reason until the paper fields are filled (design review Minor 13). --}}
    @php($missing = collect(['starts_on', 'ends_on', 'signed_on', 'paper_number'])->first(fn ($field) => blank($agreement->getAttribute($field))))
    @if ($missing)
        <x-crm.panel-action variant="primary" icon="send" :label="__('investments_ui.actions.submit')" disabled data-action="submit" :hint="__('investments_ui.actions.missing', ['field' => __('investments_ui.fields.'.$missing)])" />
    @else
        <x-crm.panel-action variant="primary" icon="send" :label="__('investments_ui.actions.submit')" data-action="submit" wire-action="submit"
                            :confirm-title="__('investments_ui.actions.submit_title', ['number' => $agreement->number])" :confirm-body="__('investments_ui.actions.submit_body')" :confirm-busy="$busy" />
    @endif
@endcan
@can('requestPayout', $agreement)
    <x-crm.panel-action icon="payments" :label="__('investments_ui.payout.request')" href="#payout" data-action="jump-payout" x-on:click="$el.closest('.doc-page') && Alpine.$data($el.closest('.doc-page')).isDesktop === false && Alpine.$data($el.closest('.doc-page')).closePanel()" />
@endcan
@php($latestApproved = $agreement->settlements->where('status', \App\Enums\InvestmentSettlementStatus::Approved)->sortByDesc('approved_at')->first())
@if ($latestApproved && $user->can('reopen', $latestApproved))
    <x-crm.panel-action icon="edit" :label="__('investments_ui.actions.latest_settlement')" :href="route('crm.investments.settlements.show', ['agreement' => $agreement->id, 'settlement' => $latestApproved->id])" data-action="latest-settlement" />
@endif
@can('delete', $agreement)
    <x-crm.panel-action variant="danger" icon="trash" :label="__('investments_ui.actions.delete')" data-action="delete" wire-action="deleteDraft"
                        :confirm-title="__('investments_ui.actions.delete_title', ['number' => $agreement->number])" :confirm-body="__('investments_ui.actions.delete_body')" :confirm-busy="$busy" />
@endcan
@can('withdraw', $agreement)
    <x-crm.panel-action icon="undo" :label="__('investments_ui.actions.withdraw')" wire:click="withdraw" data-action="withdraw" />
@endcan
@can('decide', $agreement)
    @if ($user->can('activate', $agreement))
        <x-crm.panel-action variant="primary" icon="check" :label="__('investments_ui.actions.activate')" data-action="activate" wire-action="activate"
                            :confirm-title="__('investments_ui.actions.activate_title', ['number' => $agreement->number])" :confirm-body="__('investments_ui.actions.activate_body')"
                            :confirm-note="\App\Policies\InvestmentAgreementPolicy::isOwnedBy($user, $agreement) ? __('investments_ui.actions.self_activation') : null" :confirm-busy="$busy" />
    @else
        <x-crm.panel-action variant="primary" icon="check" :label="__('investments_ui.actions.activate')" disabled data-action="activate" :hint="__('investments_ui.actions.own_hint')" />
    @endif
    <x-crm.panel-action icon="undo" :label="__('investments_ui.actions.return')" data-action="return" wire-action="returnToDraft"
                        :confirm-title="__('investments_ui.actions.return_title')" :confirm-body="__('investments_ui.actions.return_body')" confirm-reason="required" :confirm-reason-label="__('investments_ui.actions.comment')" :confirm-busy="$busy" />
@endcan

@if ($agreement->status === $s::Ended || $agreement->status === $s::RunOff)
    @can('startSettlement', $agreement)
        @if ($openSettlement)
            <x-crm.panel-action variant="primary" icon="file" :label="__('investments_ui.actions.open_settlement')" :href="route('crm.investments.settlements.show', ['agreement' => $agreement->id, 'settlement' => $openSettlement->id])" data-action="open-settlement" />
        @else
            <x-crm.panel-action variant="primary" icon="file" :label="__('investments_ui.actions.start_settlement')" wire:click="startSettlement" data-action="start-settlement" />
        @endif
    @endcan
@endif
@can('skipQuarter', $agreement)
    <x-crm.panel-action icon="chevron-right" :label="__('investments_ui.actions.skip')" data-action="skip-quarter" wire-action="skipQuarter"
                        :confirm-title="__('investments_ui.actions.skip_title')" :confirm-body="__('investments_ui.actions.skip_body')" :confirm-busy="$busy" />
@endcan
@can('moveCarryOver', $agreement)
    @if ($agreement->renewal && in_array($agreement->renewal->status, [$s::Draft, $s::Active], true))
        <x-crm.panel-action icon="send" :label="__('investments_ui.actions.move', ['number' => $agreement->renewal->number])" data-action="move-carry-over" wire-action="moveCarryOver"
                            :confirm-title="__('investments_ui.actions.move', ['number' => $agreement->renewal->number])" :confirm-body="__('investments_ui.actions.move_body')" :confirm-busy="$busy" />
    @endif
@endcan
@can('endRunOff', $agreement)
    <x-crm.panel-action variant="danger" icon="ban" :label="__('investments_ui.actions.end_run_off')" data-action="end-run-off" wire-action="endRunOff"
                        :confirm-title="__('investments_ui.actions.end_run_off')" :confirm-body="__('investments_ui.actions.end_run_off_body')" confirm-reason="required" :confirm-reason-label="$reasonLabel" :confirm-busy="$busy" />
@endcan

@can('renew', $agreement)
    @if ($agreement->renewal === null)
        <x-crm.panel-action icon="restore" :label="__('investments_ui.actions.renew')" data-action="renew" wire-action="renew"
                            :confirm-title="__('investments_ui.actions.renew_title', ['number' => $agreement->number])" :confirm-body="__('investments_ui.actions.renew_body', ['date' => $agreement->ends_on?->copy()->addDay()->translatedFormat('j M Y')])" :confirm-busy="$busy" />
    @endif
@endcan

@can('amendEndDate', $agreement)
    <div class="rounded-[11px] border border-line px-3 py-2.5" data-amend>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.actions.new_end') }}
            <input type="date" wire:model="newEndsOn" min="{{ today()->addDay()->toDateString() }}" class="mt-1 block min-h-11 w-full rounded-[9px] border border-line px-3 text-base sm:min-h-9 sm:text-[13px]" @error('ends_on') aria-invalid="true" @enderror>
        </label>
        @error('ends_on')<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
        <x-crm.panel-action :label="__('investments_ui.actions.amend')" class="mt-2" data-action="amend-end" wire-action="amendEndDate"
                            :confirm-title="__('investments_ui.actions.amend')" :confirm-body="__('investments_ui.actions.amend_body')" confirm-reason="required" :confirm-reason-label="$reasonLabel" :confirm-busy="$busy" />
    </div>
@endcan
@can('endEarly', $agreement)
    <x-crm.panel-action icon="ban" :label="__('investments_ui.actions.end_early')" data-action="end-early" wire-action="endEarly"
                        :confirm-title="__('investments_ui.actions.end_early')" :confirm-body="__('investments_ui.actions.end_early_body')" confirm-reason="required" :confirm-reason-label="$reasonLabel" :confirm-busy="$busy" />
@endcan
@can('cancel', $agreement)
    @if ($cancelRefusal)
        <x-crm.panel-action variant="danger" icon="close" :label="__('investments_ui.actions.cancel')" disabled data-action="cancel" :hint="$cancelRefusal" />
    @else
        <x-crm.panel-action variant="danger" icon="close" :label="__('investments_ui.actions.cancel')" data-action="cancel" wire-action="cancelAgreement"
                            :confirm-title="__('investments_ui.actions.cancel_title', ['number' => $agreement->number])" :confirm-body="__('investments_ui.actions.cancel_body')" confirm-reason="required" :confirm-reason-label="$reasonLabel" :confirm-busy="$busy" />
    @endif
@endcan

@can('manageScan', $agreement)
    <form wire:submit="saveScan" class="rounded-[11px] border border-line px-3 py-2.5" data-scan-form>
        <label class="text-[13px] font-semibold">{{ __('investments_ui.actions.scan') }}
            <input type="file" wire:model="scan" accept="application/pdf,image/jpeg,image/png" class="mt-1 block w-full text-[13px]">
        </label>
        @error('scan')<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
        @error('file')<p class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
        <div class="mt-2 flex flex-wrap gap-2">
            <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" data-action="save-scan">{{ __('investments_ui.actions.upload') }}</button>
            @if ($scanFile)
                <button type="button" x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('investments_ui.actions.remove_file')) }}, body: {{ \Illuminate\Support\Js::from($scanFile->original_name) }}, tone: 'danger', confirm: {{ \Illuminate\Support\Js::from(__('investments_ui.actions.remove_file')) }}, action: () => $wire.removeScan() })"
                        class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-3 text-sm font-semibold text-red-600 hover:bg-bad-bg sm:min-h-9 sm:text-[13px]" data-action="remove-scan">{{ __('investments_ui.actions.remove_file') }}</button>
            @endif
        </div>
    </form>
@endcan
