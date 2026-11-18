{{--
    History (spec §7): newest first, 30 at a time with "Show older"; chips All · Terms and risk · Contacts · Status.
    Each row: what changed (old struck, new bold), who (or 1C sync / System), Tashkent date and time, the reason.
--}}
@php($entries = $this->history)
@php($more = $entries->count() > $historyLimit)
@php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($fieldValue = function (?string $field, ?string $value) {
    if ($value === null) {
        return '—';
    }

    return match ($field) {
        'credit_limit' => number_format((float) $value, 0, ',', ' ').' '.__('crm.documents.currency'),
        'payment_terms_days' => trans_choice('companies.terms.days', (int) $value, ['count' => (int) $value]),
        'contract_type' => \App\Enums\ContractType::tryFrom($value)?->label() ?? $value,
        'is_client', 'is_supplier', 'is_investor' => $value === '1' ? __('companies.history.on') : __('companies.history.off'),
        'types' => collect(explode(',', $value))->map(fn ($t) => \App\Enums\CompanyType::tryFrom($t)?->label() ?? $t)->implode(', '),
        default => $value,
    };
})
<section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="hs-title" data-history-tab>
    <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
        <h2 id="hs-title" class="text-[15px] font-bold">{{ __('companies.tabs.history') }}</h2>
        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('companies.history.hint') }}</p>
    </div>
    <div class="flex flex-wrap gap-2 border-b border-line px-4 py-3 sm:px-4.5" role="group" aria-label="{{ __('companies.list.show') }}">
        @foreach (\App\Livewire\Crm\Clients\Show::HISTORY_FILTERS as $chip)
            <button type="button" wire:click="setHistoryFilter('{{ $chip }}')" class="{{ $chipClass($historyFilter === $chip) }}" aria-pressed="{{ $historyFilter === $chip ? 'true' : 'false' }}" data-history-chip="{{ $chip }}">{{ __('companies.history.chips.'.$chip) }}</button>
        @endforeach
    </div>
    @if ($entries->isEmpty())
        <p class="px-4 py-6 text-sm text-ink-soft sm:px-4.5">{{ __('companies.history.empty') }}</p>
    @else
        <ol class="divide-y divide-line">
            @foreach ($entries->take($historyLimit) as $entry)
                @php($meta = $entry->meta ?? [])
                <li wire:key="h-{{ $entry->id }}" class="px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" data-history-entry="{{ $entry->event?->value ?? 'status' }}">
                    <div class="flex flex-wrap items-baseline gap-x-2">
                        @if ($entry->event === \App\Enums\DocumentHistoryEvent::FieldChanged)
                            <b>{{ __('companies.history.fields.'.($meta['field'] ?? 'other')) }}:</b>
                            <s class="text-ink-soft">{{ $fieldValue($meta['field'] ?? null, $meta['old'] ?? null) }}</s>
                            <span aria-hidden="true">→</span>
                            <b>{{ $fieldValue($meta['field'] ?? null, $meta['new'] ?? null) }}</b>
                        @elseif ($entry->event)
                            <b>{{ $entry->event->label() }}</b>
                            @if (! empty($meta['contact']))<span>{{ $meta['contact'] }}</span>@endif
                            @if (! empty($meta['new']))<span>→ <b>{{ $meta['new'] }}</b></span>@endif
                            @if (! empty($meta['new_default']))<span>· {{ __('companies.contacts.new_default') }}: <b>{{ $meta['new_default'] }}</b></span>@endif
                        @elseif ($entry->from_status === null)
                            <b>{{ __('companies.history.created') }}</b>
                        @else
                            <b>{{ __('companies.history.status', ['status' => __('companies.history.statuses.'.$entry->to_status)]) }}</b>
                        @endif
                    </div>
                    <div class="mt-0.5 text-ink-soft">
                        {{ match ($entry->source) {
                            \App\Enums\StatusChangeSource::OneC => __('companies.history.by_1c'),
                            default => $entry->user?->name ?? __('crm.documents.system'),
                        } }} · {{ $entry->created_at?->translatedFormat('j M Y, H:i') }}
                    </div>
                    @if (filled($entry->comment))
                        <div class="mt-1 break-words">{{ $entry->comment }}</div>
                    @endif
                </li>
            @endforeach
        </ol>
        @if ($more)
            <div class="border-t border-line px-4 py-2 sm:px-4.5">
                <button type="button" wire:click="showOlderHistory" class="inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('companies.history.older') }}</button>
            </div>
        @endif
    @endif
</section>
