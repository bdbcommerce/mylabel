@php
    $account = $conversation->account;
    $name = $account?->displayName() ?? (string) $conversation->chat_id;
    $link = $account?->user_id !== null ? 'client' : ($account?->lead_id !== null ? 'lead' : 'unknown');
    $linkTone = ['client' => 'ok', 'lead' => 'info', 'unknown' => 'muted'][$link];
@endphp

<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.telegram') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('telegram.crm.conversations.title') }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ $name }}</span>
    </nav>

    <x-crm.document-page storage-key="crm-telegram-panel-open">
        <x-slot:title>{{ $name }}</x-slot:title>

        <x-slot:badges>
            <x-crm.badge tone="muted">{{ $conversation->source->label() }}</x-crm.badge>
            <x-crm.badge :tone="$linkTone">{{ __("telegram.crm.conversations.link.{$link}") }}</x-crm.badge>
        </x-slot:badges>

        <x-slot:actions>
            @if ($account?->lead && $account->lead->isVisibleTo(auth()->user()))
                <x-crm.panel-action :href="route('crm.leads.show', $account->lead)" icon="leads" variant="primary"
                                    :label="__('telegram.crm.conversations.open_lead')" data-open-lead />
            @endif
            @if ($account?->username)
                <x-crm.panel-action :href="'https://t.me/'.$account->username" target="_blank" rel="noopener noreferrer" icon="external"
                                    :label="__('telegram.crm.conversations.open_in_telegram')" data-open-in-telegram />
            @elseif (! $account?->lead)
                <p class="text-sm text-ink-soft">{{ __('telegram.crm.conversations.read_only') }}</p>
            @endif
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="telegram-details" :title="__('telegram.crm.conversations.details')">
                @include('livewire.crm.telegram.partials.person-details', ['account' => $account, 'fallbackId' => $conversation->chat_id])
                <dl class="grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 px-4 pb-4 text-sm sm:px-4.5">
                    @if ($conversation->businessConnection)
                        <dt class="text-ink-soft">{{ __('telegram.crm.conversations.main_account') }}</dt>
                        <dd class="min-w-0 break-words">{{ $conversation->businessConnection->owner_name ?? '—' }}</dd>
                    @endif

                    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.first_message') }}</dt>
                    <dd>{{ $conversation->created_at?->translatedFormat('j M Y, H:i') }}</dd>

                    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.last_activity') }}</dt>
                    <dd>{{ $conversation->last_message_at?->translatedFormat('j M Y, H:i') ?? '—' }}</dd>
                </dl>
            </x-crm.panel-section>
        </x-slot:sections>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="conversation-heading">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 id="conversation-heading" class="text-[15px] font-bold">{{ __('telegram.crm.conversations.conversation') }}</h2>
                <span class="text-sm text-ink-soft">{{ trans_choice('telegram.crm.conversations.messages_count', $conversation->messages_count, ['count' => $conversation->messages_count]) }}</span>
            </div>

            <livewire:crm.telegram.conversation-log :conversation-ids="[$conversation->id]" :account-id="$conversation->telegram_account_id" :key="'log-'.$conversation->id" />
        </section>
    </x-crm.document-page>
</div>
