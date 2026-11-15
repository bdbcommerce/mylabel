@php
    $account = $conversation->account;
    $link = $account?->user_id !== null ? 'client' : ($account?->lead_id !== null ? 'lead' : 'unknown');
    $linkTone = ['client' => 'ok', 'lead' => 'info', 'unknown' => 'muted'][$link];
    $preview = filled($conversation->last_message_text)
        ? \Illuminate\Support\Str::limit($conversation->last_message_text, 90)
        : (\App\Enums\TelegramMessageType::tryFrom((string) $conversation->last_message_type)?->label() ?? '—');
    $url = route('crm.telegram.show', $conversation);
    $name = $account?->displayName() ?? (string) $conversation->chat_id;
    $unreadCount = (int) ($conversation->unread_count ?? 0);
    $unreadLabel = trans_choice('telegram.crm.conversations.unread_count', $unreadCount, ['count' => $unreadCount]);
@endphp

@if ($layout === 'card')
    <li wire:key="conversation-card-{{ $conversation->id }}">
        <a href="{{ $url }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg" data-conversation-link="{{ $conversation->id }}">
            <div class="min-w-0 flex-1">
                <div class="flex items-center justify-between gap-2">
                    <span class="flex min-w-0 items-center gap-1.5">
                        @if ($unreadCount)<span class="size-2 flex-none rounded-full bg-primary" aria-hidden="true"></span>@endif
                        <span @class(['truncate text-[15px] text-primary', 'font-bold' => $unreadCount, 'font-semibold' => ! $unreadCount])>{{ $name }}</span>
                    </span>
                    <span class="flex-none text-xs text-ink-soft">{{ $conversation->last_message_at?->translatedFormat('j M, H:i') }}</span>
                </div>
                <div @class(['mt-0.5 truncate text-sm text-ink', 'font-semibold' => $unreadCount])>{{ $preview }}</div>
                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                    <x-crm.badge tone="muted">{{ $conversation->source->label() }}</x-crm.badge>
                    <x-crm.badge :tone="$linkTone">{{ __("telegram.crm.conversations.link.{$link}") }}</x-crm.badge>
                    <span class="text-xs text-ink-soft">{{ trans_choice('telegram.crm.conversations.messages_count', $conversation->messages_count, ['count' => $conversation->messages_count]) }}</span>
                    @if ($unreadCount)
                        <span class="rounded-full bg-primary px-2 py-px text-xs font-bold text-white tabular-nums" data-unread-count="{{ $unreadCount }}" title="{{ $unreadLabel }}">{{ $unreadCount }}<span class="sr-only"> {{ $unreadLabel }}</span></span>
                    @endif
                </div>
            </div>
            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
        </a>
    </li>
@else
    <tr wire:key="conversation-{{ $conversation->id }}" class="border-b border-line last:border-b-0 hover:bg-canvas">
        <td class="px-4.5 py-3">
            <a href="{{ $url }}" @class(['text-primary hover:underline', 'font-bold' => $unreadCount, 'font-semibold' => ! $unreadCount]) data-conversation-link="{{ $conversation->id }}">@if ($unreadCount)<span class="mr-1.5 inline-block size-2 rounded-full bg-primary align-middle" aria-hidden="true"></span>@endif{{ $name }}</a>
            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                @if ($account?->username)
                    <span class="text-xs text-ink-soft">{{ '@'.$account->username }}</span>
                @endif
                <x-crm.badge :tone="$linkTone">{{ __("telegram.crm.conversations.link.{$link}") }}</x-crm.badge>
            </div>
        </td>
        <td class="px-4.5 py-3 whitespace-nowrap"><x-crm.badge tone="muted">{{ $conversation->source->label() }}</x-crm.badge></td>
        <td class="max-w-96 truncate px-4.5 py-3 text-ink-soft">{{ $preview }}</td>
        <td class="px-4.5 py-3 text-right tabular-nums">
            {{ $conversation->messages_count }}
            @if ($unreadCount)
                <span class="ml-1 rounded-full bg-primary px-2 py-px text-xs font-bold text-white" data-unread-count="{{ $unreadCount }}" title="{{ $unreadLabel }}">{{ $unreadCount }}<span class="sr-only"> {{ $unreadLabel }}</span></span>
            @endif
        </td>
        <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $conversation->last_message_at?->translatedFormat('j M Y, H:i') }}</td>
    </tr>
@endif
