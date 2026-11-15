@php
    $isOutgoing = $message->direction === \App\Enums\TelegramMessageDirection::Out;
    $sender = match (true) {
        ! $isOutgoing => $message->sender_name ?? $personName,
        $message->sent_by_bot && $message->source === \App\Enums\TelegramSource::MainProfile => __('telegram.crm.conversations.sent_automatically'),
        $message->sent_by_bot => __('telegram.crm.conversations.sent_by_bot'),
        default => __('telegram.crm.conversations.sent_by_company'),
    };
    $meta = $message->meta ?? [];
    $type = $message->type;
    $isSticker = $type === \App\Enums\TelegramMessageType::Sticker;
    $canOpen = $message->hasFile() && ! $isSticker;
    $isTooBig = $canOpen && $message->file_size !== null && $message->file_size > \App\Services\Telegram\BotApi::MAX_DOWNLOAD_BYTES;
    $isDeleted = $message->deleted_in_telegram_at !== null;
    $hasAttachment = $message->hasFile() || in_array($type, [\App\Enums\TelegramMessageType::Location, \App\Enums\TelegramMessageType::Contact, \App\Enums\TelegramMessageType::Sticker, \App\Enums\TelegramMessageType::Other], true);
    $fileLabel = $message->file_name ?? $type->label();
    $buttonClass = 'inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold text-primary hover:bg-muted-bg disabled:cursor-wait disabled:opacity-70 sm:min-h-8';
@endphp

<li wire:key="message-{{ $message->id }}" data-message="{{ $message->id }}" data-direction="{{ $message->direction->value }}"
    @class(['flex', 'justify-end' => $isOutgoing, 'justify-start' => ! $isOutgoing])>
    <div @class([
        'max-w-[85%] rounded-[12px] border px-3.5 py-2.5 text-[15px] sm:max-w-[70%] sm:text-sm',
        'border-primary/20 bg-primary-light text-ink' => $isOutgoing && ! $isDeleted,
        'border-line bg-white text-ink' => ! $isOutgoing && ! $isDeleted,
        'border-dashed border-line bg-white/60 text-ink-soft' => $isDeleted,
    ])>
        <span class="sr-only">{{ $sender }}:</span>

        @if ($hasAttachment)
            <div class="mb-1.5 rounded-[9px] border border-line bg-white px-3 py-2" data-attachment="{{ $type->value }}"
                 @if ($canOpen && ! $isTooBig && ! $isDeleted) x-data="crmTelegramFile(@js(route('crm.telegram.files.status', $message)), @js(__('telegram.crm.conversations.file_unreachable')))" @endif>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="min-w-0 flex-1">
                        <div class="text-[13px] font-semibold">
                            @if ($type === \App\Enums\TelegramMessageType::Other && ! $message->hasFile())
                                {{ __('telegram.crm.conversations.unsupported', ['kind' => $meta['kind'] ?? '?']) }}
                            @else
                                {{ $type->label() }}
                                @if ($isSticker && filled($meta['emoji'] ?? null)) {{ $meta['emoji'] }} @endif
                            @endif
                        </div>
                        @if ($message->file_name)
                            <div class="truncate text-[13px]" title="{{ $message->file_name }}">{{ $message->file_name }}</div>
                        @endif
                        @if ($type === \App\Enums\TelegramMessageType::Contact)
                            <div class="text-[13px]">{{ trim(($meta['first_name'] ?? '').' '.($meta['last_name'] ?? '')) }} <span class="tabular-nums">{{ $meta['phone_number'] ?? '' }}</span></div>
                        @endif
                        @if (! $isSticker && ($message->file_size || isset($meta['duration'])))
                            <div class="text-xs text-ink-soft tabular-nums">
                                {{ collect([$message->file_size ? \Illuminate\Support\Number::fileSize($message->file_size) : null, isset($meta['duration']) ? __('telegram.crm.conversations.duration', ['seconds' => $meta['duration']]) : null])->filter()->implode(' · ') }}
                            </div>
                        @endif
                    </div>

                    @if ($canOpen && ! $isDeleted)
                        @if ($isTooBig)
                            @if ($telegramUrl)
                                <a href="{{ $telegramUrl }}" target="_blank" rel="noopener noreferrer" class="{{ $buttonClass }}" data-open-in-telegram-file>
                                    <x-crm.icon name="external" :size="14" /> {{ __('telegram.crm.conversations.open_in_telegram_short') }}
                                </a>
                            @endif
                        @else
                            <button type="button" x-on:click="open()" x-bind:disabled="state === 'opening'" data-open-file
                                    aria-label="{{ __('telegram.crm.conversations.open_file') }}: {{ $fileLabel }}" class="{{ $buttonClass }}">
                                <x-crm.icon name="download" :size="14" />
                                <span x-text="state === 'opening' ? @js(__('telegram.crm.conversations.opening')) : @js(__('telegram.crm.conversations.open_file'))">{{ __('telegram.crm.conversations.open_file') }}</span>
                            </button>
                        @endif
                    @elseif ($type === \App\Enums\TelegramMessageType::Location && isset($meta['latitude'], $meta['longitude']))
                        <a href="https://www.openstreetmap.org/?mlat={{ $meta['latitude'] }}&mlon={{ $meta['longitude'] }}#map=16/{{ $meta['latitude'] }}/{{ $meta['longitude'] }}"
                           target="_blank" rel="noopener noreferrer" class="{{ $buttonClass }}">
                            <x-crm.icon name="external" :size="14" /> {{ __('telegram.crm.conversations.open_map') }}
                        </a>
                    @endif
                </div>

                @if ($isTooBig && ! $isDeleted)
                    <p class="mt-1 text-xs text-warn-fg" data-file-too-big>{{ __('telegram.crm.conversations.file_too_big') }}</p>
                @elseif ($canOpen && ! $isDeleted)
                    <p class="mt-1 text-xs" role="status" data-file-state
                       x-show="state !== 'idle'" x-cloak
                       x-bind:class="state === 'error' ? 'font-semibold text-bad-fg' : 'text-ink-soft'"
                       x-text="state === 'error' ? message : (state === 'opened' ? @js(__('telegram.crm.conversations.file_opened')) : @js(__('telegram.crm.conversations.opening')))"></p>
                @endif
            </div>
        @endif

        @if (filled($message->text))
            <div class="break-words whitespace-pre-line">{{ $message->text }}</div>
        @endif

        <div class="mt-1 flex flex-wrap items-center gap-x-2 text-xs text-ink-soft">
            <time datetime="{{ $message->sent_at?->toIso8601String() }}" class="tabular-nums">{{ $message->sent_at?->format('H:i') }}</time>
            <span class="rounded-full bg-muted-bg px-1.5 py-px text-[11px] font-semibold text-muted-fg" data-channel>{{ $message->source->label() }}</span>
            <span>{{ $sender }}</span>
            @if ($message->edited_at)
                <span>· {{ __('telegram.crm.conversations.edited') }}</span>
            @endif
            @if ($isDeleted)
                <span class="font-semibold" data-deleted>· {{ __('telegram.crm.conversations.deleted') }}</span>
            @endif
        </div>
    </div>
</li>
