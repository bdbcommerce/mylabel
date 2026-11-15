@php
    $account = $this->account;
    $personName = $account?->displayName() ?? '—';
    $dividerId = $this->dividerMessageId;
    $telegramUrl = $account?->username ? 'https://t.me/'.$account->username : null;
@endphp

<div x-data="{
         async earlier() {
             const before = document.documentElement.scrollHeight;
             await $wire.showEarlier();
             this.$nextTick(() => window.scrollBy(0, document.documentElement.scrollHeight - before));
         },
     }"
     x-init="$nextTick(() => {
         const divider = $el.querySelector('[data-new-divider]');
         const target = divider ?? [...$el.querySelectorAll('[data-message]')].pop();
         target?.scrollIntoView({ block: divider ? 'start' : 'end' });
     })"
     wire:poll.30s.visible="refreshLog"
     data-conversation-log>
    <div class="bg-canvas px-3 py-4 sm:px-4.5" role="log" aria-live="polite" aria-label="{{ __('telegram.crm.conversations.conversation') }}">
        @if ($this->hasEarlier)
            <div class="mb-4 text-center">
                <button type="button" x-on:click="earlier()" wire:loading.attr="disabled" data-show-earlier
                        class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg disabled:opacity-60 sm:min-h-9 sm:text-[13px]">
                    {{ __('telegram.crm.conversations.show_earlier') }}
                </button>
            </div>
        @endif

        @forelse ($this->entries->groupBy(fn (array $entry) => $entry['at']?->toDateString()) as $day => $dayEntries)
            <h3 class="my-3 text-center text-xs font-semibold text-ink-soft" wire:key="day-{{ $day }}">
                {{ $dayEntries->first()['at']?->translatedFormat('j F Y') }}
            </h3>
            <ol class="flex flex-col gap-2.5">
                @foreach ($dayEntries as $entry)
                    @if ($entry['kind'] === 'event')
                        <li wire:key="{{ $entry['key'] }}" class="flex justify-center" data-system-event>
                            <span class="max-w-[90%] rounded-full border border-line bg-white px-3 py-1 text-center text-xs text-ink-soft">
                                <span @class(['mr-1 inline-block size-2 rounded-full align-middle', 'bg-green-600' => $entry['tone'] === 'ok', 'bg-red-500' => $entry['tone'] === 'bad', 'bg-amber-500' => $entry['tone'] === 'warn', 'bg-slate-300' => ! in_array($entry['tone'], ['ok', 'bad', 'warn'], true)]) aria-hidden="true"></span>
                                {{ $entry['text'] }} · <time class="tabular-nums" datetime="{{ $entry['at']?->toIso8601String() }}">{{ $entry['at']?->format('H:i') }}</time>
                            </span>
                        </li>
                    @else
                        @if ($entry['message']->id === $dividerId)
                            <li wire:key="new-divider" class="my-1 flex items-center gap-3 text-xs font-semibold text-primary" data-new-divider>
                                <span class="h-px flex-1 bg-primary/40" aria-hidden="true"></span>
                                <span>{{ __('telegram.crm.conversations.new_messages') }}</span>
                                <span class="h-px flex-1 bg-primary/40" aria-hidden="true"></span>
                            </li>
                        @endif
                        @include('livewire.crm.telegram.partials.message', ['message' => $entry['message'], 'personName' => $personName, 'telegramUrl' => $telegramUrl])
                    @endif
                @endforeach
            </ol>
        @empty
            <p class="py-8 text-center text-sm text-ink-soft">{{ __('telegram.crm.conversations.no_messages') }}</p>
        @endforelse
    </div>

    <div class="flex flex-wrap items-center gap-3 border-t border-line px-4 py-3 text-sm text-ink-soft sm:px-4.5" data-read-only>
        <span>{{ __('telegram.crm.conversations.read_only') }}</span>
        @if ($telegramUrl)
            <a href="{{ $telegramUrl }}" target="_blank" rel="noopener noreferrer"
               class="ml-auto inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 font-semibold text-ink hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                <x-crm.icon name="external" :size="14" /> {{ __('telegram.crm.conversations.open_in_telegram') }}
            </a>
        @elseif ($account?->phone)
            <span class="ml-auto tabular-nums">+{{ $account->phone }}</span>
        @endif
    </div>
</div>
