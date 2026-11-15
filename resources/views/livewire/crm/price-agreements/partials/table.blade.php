{{--
    Agreements table (list page and the card's tab): Number · Client · Status (+ Ends in N days) · Valid · Lines ·
    >20% below · Manager · Updated. Cards below 56rem. $flagged: counts per id (optional).
--}}
@php($flagged = $flagged ?? [])
<div class="@container">
    <ul class="divide-y divide-line @4xl:hidden">
        @foreach ($agreements as $agreement)
            <li wire:key="pa-card-{{ $agreement->id }}" class="px-3 py-3.5 sm:px-4.5" data-agreement-row="{{ $agreement->id }}">
                <div class="flex items-center justify-between gap-2">
                    <a href="{{ route('crm.price-agreements.show', $agreement) }}" class="inline-flex min-h-11 items-center font-mono text-[15px] font-semibold text-primary hover:underline" data-card-link>{{ $agreement->number }}</a>
                    @include('livewire.crm.price-agreements.partials.state-badges', ['agreement' => $agreement])
                </div>
                @if ($showClient)<div class="mt-0.5 truncate text-sm">{{ $agreement->company?->displayName() }}</div>@endif
                <div class="mt-1 text-[13px] text-ink-soft">{{ $agreement->valid_from->translatedFormat('j M Y') }} – {{ $agreement->valid_to->translatedFormat('j M Y') }} · {{ trans_choice('agreements.lines_count', $agreement->items_count, ['count' => $agreement->items_count]) }}@if (($flagged[$agreement->id] ?? 0) > 0) · <span class="font-semibold text-warn-fg">{{ __('agreements.below_count', ['count' => $flagged[$agreement->id]]) }}</span>@endif</div>
            </li>
        @endforeach
    </ul>
    <div class="hidden overflow-x-auto @4xl:block">
        <table class="w-full border-collapse text-[13px]">
            <thead>
                <tr>
                    @foreach (array_filter(['number' => true, 'client' => $showClient, 'status' => true, 'valid' => true, 'lines' => true, 'below' => $flagged !== [], 'manager' => true, 'updated' => true]) as $column => $_)
                        <th class="border-b border-line px-4.5 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="pa-col-{{ $column }}">{{ __('agreements.columns.'.$column) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($agreements as $agreement)
                    <tr wire:key="pa-{{ $agreement->id }}" class="border-b border-line last:border-b-0 hover:bg-canvas" data-agreement-row="{{ $agreement->id }}">
                        <td class="px-4.5 py-3 font-mono font-semibold whitespace-nowrap"><a href="{{ route('crm.price-agreements.show', $agreement) }}" class="text-primary hover:underline">{{ $agreement->number }}</a></td>
                        @if ($showClient)<td class="max-w-64 truncate px-4.5 py-3">{{ $agreement->company?->displayName() ?? '—' }}</td>@endif
                        <td class="px-4.5 py-3 whitespace-nowrap">@include('livewire.crm.price-agreements.partials.state-badges', ['agreement' => $agreement])</td>
                        <td class="px-4.5 py-3 whitespace-nowrap">{{ $agreement->valid_from->translatedFormat('j M Y') }} – {{ $agreement->valid_to->translatedFormat('j M Y') }}</td>
                        <td class="px-4.5 py-3 tabular-nums">{{ $agreement->items_count }}</td>
                        @if ($flagged !== [])
                            <td class="px-4.5 py-3 tabular-nums">@if (($flagged[$agreement->id] ?? 0) > 0)<x-crm.badge tone="warn">{{ $flagged[$agreement->id] }}</x-crm.badge>@else<span class="text-ink-soft">0</span>@endif</td>
                        @endif
                        <td class="max-w-48 truncate px-4.5 py-3 text-ink-soft">{{ $agreement->manager?->name ?? '—' }}</td>
                        <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $agreement->updated_at?->translatedFormat('j M Y') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
