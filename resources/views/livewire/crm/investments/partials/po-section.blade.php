{{--
    The PO's "Investitsiya" panel section (S12b spec §3.7, G10): admin / finance only. Editable while no receipt of the PO
    was approved and the agreement is active; locked = a read-only row with the receipt that locked it; the select lists
    active agreements only.
--}}
@php($tagged = $po->investment_agreement_id ? \App\Models\InvestmentAgreement::query()->with('company:id,legal_name,short_name')->find($po->investment_agreement_id) : null)
@php($lockedBy = \App\Models\GoodsReceipt::query()->where('purchase_order_id', $po->id)->whereNotNull('approved_at')->oldest('approved_at')->first())
@php($canManage = auth()->user()->can('investments.manage'))
@php($active = $canManage && ! $lockedBy && ! $tagged ? \App\Models\InvestmentAgreement::query()->where('status', \App\Enums\InvestmentAgreementStatus::Active)->with('company:id,legal_name,short_name')->orderBy('number')->get() : collect())
<x-crm.panel-section name="po-investment" :title="__('investments_ui.po.title')">
    <div class="px-4 pb-4 text-sm sm:px-4.5" data-po-investment>
        @if ($tagged)
            <div class="flex flex-wrap items-center gap-2">
                <x-crm.badge tone="investment">{{ $tagged->number }}</x-crm.badge>
                <span>{{ $tagged->company?->displayName() }}</span>
                @if ($lockedBy)<x-crm.icon name="lock" :size="13" class="text-ink-soft" />@endif
            </div>
            @if ($lockedBy)
                <p class="mt-1 text-[12.5px] text-ink-soft" data-po-locked>{{ __('investments_ui.po.locked', ['receipt' => $lockedBy->number, 'date' => $lockedBy->approved_at->translatedFormat('j M')]) }}</p>
            @elseif ($canManage)
                @if (! $tagged->isActive())<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('investments_ui.po.not_active') }}</p>@endif
                @if ($tagged->isActive())
                    <button type="button" data-action="untag-po" class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-3 text-sm font-semibold text-red-600 hover:bg-bad-bg sm:min-h-9 sm:text-[13px]"
                            x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('investments_ui.po.untag')) }}, body: {{ \Illuminate\Support\Js::from($tagged->number) }}, tone: 'danger', confirm: {{ \Illuminate\Support\Js::from(__('investments_ui.po.untag')) }}, action: () => $wire.untagFromAgreement() })">{{ __('investments_ui.po.untag') }}</button>
                @endif
            @endif
        @elseif ($lockedBy)
            <p class="text-ink-soft" data-po-locked>{{ __('investments_ui.po.locked_untagged', ['receipt' => $lockedBy->number]) }}</p>
        @elseif ($canManage && $active->isNotEmpty())
            @php($options = $active->map(fn ($agreement) => ['value' => $agreement->id, 'label' => $agreement->number.' · '.$agreement->company?->displayName().' · '.__('investments_ui.next.until', ['date' => $agreement->ends_on?->translatedFormat('j M')])])->values())
            <button type="button" data-action="tag-po" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]"
                    x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('investments_ui.po.tag')) }}, body: {{ \Illuminate\Support\Js::from(__('investments_ui.po.tag_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('investments_ui.po.tag')) }}, selects: [{ name: 'agreement', label: {{ \Illuminate\Support\Js::from(__('investments_ui.fields.agreement')) }}, value: {{ \Illuminate\Support\Js::from($options->first()['value']) }}, options: {{ \Illuminate\Support\Js::from($options) }} }], action: (input) => $wire.tagToAgreement(input.selects.agreement) })">{{ __('investments_ui.po.tag') }}</button>
        @else
            <p class="text-ink-soft">{{ __('investments_ui.po.none') }}</p>
        @endif
    </div>
</x-crm.panel-section>
