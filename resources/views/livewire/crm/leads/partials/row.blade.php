@php
    $account = $lead->telegramAccount;
    $unread = (int) ($telegram['unread'] ?? 0);
    $unreadLabel = trans_choice('telegram.crm.conversations.unread_count', $unread, ['count' => $unread]);
    $preview = $telegram === null ? null : (filled($telegram['text']) ? \Illuminate\Support\Str::limit($telegram['text'], 80) : (\App\Enums\TelegramMessageType::tryFrom((string) $telegram['type'])?->label() ?? '—'));
    $channel = $telegram !== null ? \App\Enums\TelegramSource::tryFrom((string) $telegram['source'])?->label() : null;
    // Shop form leads (S5): the visitor's text as the preview, the form kind as the channel.
    if ($telegram === null && $lead->kind !== null) {
        $preview = \Illuminate\Support\Str::limit($lead->requestSummary() ?? $lead->kind->label(), 80);
        $channel = $lead->kind->label();
    }
    $contact = $account?->username ? '@'.$account->username : ($account?->phone ? '+'.$account->phone : ($lead->contact_phone ? '+'.$lead->contact_phone : null));
    $activity = $lead->last_activity_at !== null ? \Illuminate\Support\Carbon::parse($lead->last_activity_at) : $lead->created_at;
    $canTake = $canManage && $lead->manager_id === null && $lead->isOpen();
    $url = route('crm.leads.show', $lead);
    $takeButton = 'inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-primary bg-white px-3 text-[13px] font-semibold text-primary hover:bg-primary-light sm:min-h-8';
@endphp

@if ($layout === 'card')
    <li wire:key="lead-card-{{ $lead->id }}" class="flex items-start gap-3 px-3 py-3.5">
        <a href="{{ $url }}" class="min-w-0 flex-1" data-lead-link="{{ $lead->id }}">
            <div class="flex items-center justify-between gap-2">
                <span class="flex min-w-0 items-center gap-1.5">
                    @if ($unread)<span class="size-2 flex-none rounded-full bg-primary" aria-hidden="true"></span>@endif
                    <span @class(['truncate text-[15px] text-primary', 'font-bold' => $unread, 'font-semibold' => ! $unread])>{{ $lead->name }}</span>
                </span>
                <span class="flex-none text-xs text-ink-soft">{{ $activity?->translatedFormat('j M, H:i') }}</span>
            </div>
            @if ($preview)
                <div @class(['mt-0.5 truncate text-sm', 'font-semibold' => $unread])>{{ $preview }}</div>
            @endif
            <div class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                <x-crm.badge :tone="$lead->status->tone()">{{ $lead->status->label() }}</x-crm.badge>
                @if ($channel)<x-crm.badge tone="muted">{{ $channel }}</x-crm.badge>@endif
                @if ($unread)<span class="rounded-full bg-primary px-2 py-px font-bold text-white" data-unread-count="{{ $unread }}">{{ $unread }}<span class="sr-only"> {{ $unreadLabel }}</span></span>@endif
                @if ($lead->manager)
                    <span class="text-ink-soft">{{ $lead->manager->name }}</span>
                @else
                    <span class="font-semibold text-warn-fg" data-unassigned>{{ __('leads.unassigned') }}</span>
                @endif
                @if ($contact)<span class="text-ink-soft">{{ $contact }}</span>@endif
            </div>
        </a>
        @if ($canTake)
            <button type="button" wire:click="take({{ $lead->id }})" wire:loading.attr="disabled" class="{{ $takeButton }}" data-action="take-lead" data-lead="{{ $lead->id }}">{{ __('leads.actions.take') }}</button>
        @endif
    </li>
@else
    <tr wire:key="lead-{{ $lead->id }}" class="border-b border-line last:border-b-0 hover:bg-canvas">
        {{-- Widths sit on inner blocks: a table cell ignores max-width, so long names or messages would widen the table. --}}
        <td class="px-3 py-3"><div class="w-44 @6xl:w-56">
            <a href="{{ $url }}" @class(['block truncate text-primary hover:underline', 'font-bold' => $unread, 'font-semibold' => ! $unread]) data-lead-link="{{ $lead->id }}">
                @if ($unread)<span class="mr-1.5 inline-block size-2 rounded-full bg-primary align-middle" aria-hidden="true"></span>@endif{{ $lead->name }}
            </a>
            <div class="truncate text-xs text-ink-soft">
                {{ collect([$contact, $account?->language_code ? mb_strtoupper($account->language_code) : null, $lead->source->label()])->filter()->implode(' · ') }}
            </div>
        </div></td>
        <td class="px-3 py-3"><div class="w-52 @6xl:w-72">
            @if ($preview)
                <div @class(['truncate', 'font-semibold' => $unread])>{{ $preview }}</div>
                <div class="mt-0.5 flex items-center gap-1.5">
                    @if ($channel)<x-crm.badge tone="muted">{{ $channel }}</x-crm.badge>@endif
                    @if ($unread)<span class="rounded-full bg-primary px-2 py-px text-xs font-bold text-white" data-unread-count="{{ $unread }}">{{ $unread }}<span class="sr-only"> {{ $unreadLabel }}</span></span>@endif
                </div>
            @else
                <span class="text-ink-soft">—</span>
            @endif
        </div></td>
        <td class="px-3 py-3 whitespace-nowrap"><x-crm.badge :tone="$lead->status->tone()">{{ $lead->status->label() }}</x-crm.badge></td>
        <td class="px-3 py-3"><div class="w-28 truncate">
            @if ($lead->manager){{ $lead->manager->name }}@else<span class="font-semibold text-warn-fg" data-unassigned>{{ __('leads.unassigned') }}</span>@endif
        </div></td>
        <td class="px-3 py-3 whitespace-nowrap text-ink-soft">{{ $activity?->translatedFormat('j M, H:i') }}</td>
        <td class="px-3 py-3 text-right">
            @if ($canTake)
                <button type="button" wire:click="take({{ $lead->id }})" wire:loading.attr="disabled" class="{{ $takeButton }}" data-action="take-lead" data-lead="{{ $lead->id }}">{{ __('leads.actions.take') }}</button>
            @endif
        </td>
    </tr>
@endif
