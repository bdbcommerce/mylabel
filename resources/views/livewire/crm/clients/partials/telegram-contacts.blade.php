{{-- Contacts with a linked Telegram account (built 2026-10-23): status, last message, unread, conversation link. --}}
<section id="telegram-contacts" class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="telegram-contacts-title" data-telegram-contacts>
    <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
        <h2 id="telegram-contacts-title" class="text-[15px] font-bold">{{ __('crm.company_card.telegram_title') }}</h2>
        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('crm.company_card.telegram_hint') }}</p>
    </div>
    @if ($this->telegramContacts->isEmpty())
        <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('crm.company_card.telegram_none') }}</p>
    @else
        <ul class="divide-y divide-line">
            @foreach ($this->telegramContacts as $row)
                @php($account = $row['account'])
                <li wire:key="telegram-contact-{{ $account->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" data-telegram-contact="{{ $account->user_id }}">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-1.5">
                            @if ($row['unread'])<span class="size-2 rounded-full bg-primary" aria-hidden="true"></span>@endif
                            <span class="font-semibold">{{ $account->user?->name ?? $account->displayName() }}</span>
                            <x-crm.badge :tone="$row['link']->status === \App\Enums\ContactStatus::Active ? 'ok' : 'warn'">{{ __('crm.company_card.contact_status.'.$row['link']->status->value) }}</x-crm.badge>
                            @if ($row['unread'])<span class="rounded-full bg-primary px-2 py-px text-xs font-bold text-white" data-unread-count="{{ $row['unread'] }}">{{ $row['unread'] }}<span class="sr-only"> {{ trans_choice('telegram.crm.conversations.unread_count', $row['unread'], ['count' => $row['unread']]) }}</span></span>@endif
                        </div>
                        <div class="mt-0.5 text-xs text-ink-soft tabular-nums">
                            {{ collect([$account->phone ? '+'.$account->phone : null, $account->username ? '@'.$account->username : null, $account->language_code, $row['last'] ? __('crm.company_card.last_message', ['date' => \Illuminate\Support\Carbon::parse($row['last'])->translatedFormat('j M Y, H:i')]) : null])->filter()->implode(' · ') }}
                        </div>
                    </div>
                    @if ($row['conversation'] && auth()->user()->can('telegram-conversations.view'))
                        <a href="{{ route('crm.telegram.show', $row['conversation']) }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-3 font-semibold text-primary hover:bg-muted-bg sm:min-h-8" data-contact-conversation>{{ __('crm.company_card.conversation') }}</a>
                    @endif
                    @if ($account->username)
                        <a href="https://t.me/{{ $account->username }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-8">{{ __('telegram.crm.conversations.open_in_telegram_short') }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
