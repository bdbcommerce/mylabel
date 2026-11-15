{{-- The Telegram person's details for a document panel: $account (TelegramAccount|null), $fallbackId. --}}
@php
    $phone = $account?->phone ?? $account?->user?->phone;
    $lead = $account?->lead;
    $registration = $account?->registrations()->with('company')->latest('id')->first();
@endphp
<dl class="grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 px-4 pb-4 text-sm sm:px-4.5">
    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.name') }}</dt>
    <dd class="min-w-0 break-words">{{ $account?->displayName() ?? '—' }}</dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.username') }}</dt>
    <dd class="min-w-0 break-words">{{ $account?->username ? '@'.$account->username : '—' }}</dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.phone') }}</dt>
    <dd class="tabular-nums">
        @if ($phone)
            <a href="tel:+{{ $phone }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-phone-link>+{{ $phone }}</a>
            @if ($account?->phone_verified_at)
                <span class="text-xs text-ink-soft">({{ __('telegram.crm.conversations.phone_verified') }})</span>
            @endif
        @else
            —
        @endif
    </dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.language') }}</dt>
    <dd>{{ $account?->language_code ?? '—' }}</dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.telegram_id') }}</dt>
    <dd class="font-mono text-[13px]">{{ $account?->telegram_user_id ?? $fallbackId }}</dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.crm_user') }}</dt>
    <dd class="min-w-0 break-words" data-crm-user>{{ $account?->user?->name ?? '—' }}</dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.lead') }}</dt>
    <dd class="min-w-0 break-words" data-lead>
        @if ($lead)
            @if ($lead->isVisibleTo(auth()->user()))
                <a href="{{ route('crm.leads.show', $lead) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0" data-lead-link>{{ $lead->name }}</a>
            @else
                {{ $lead->name }}
            @endif
            <x-crm.badge :tone="$lead->status->tone()">{{ $lead->status->label() }}</x-crm.badge>
        @else
            —
        @endif
    </dd>

    <dt class="text-ink-soft">{{ __('telegram.crm.conversations.registration') }}</dt>
    <dd class="min-w-0 break-words" data-registration>
        @if ($registration)
            <x-crm.badge :tone="$registration->status->tone()">{{ $registration->status->label() }}</x-crm.badge>
            @can('registrations.view')
                <a href="{{ route('crm.registrations', ['registration' => $registration->id]) }}" class="inline-flex min-h-11 items-center text-primary hover:underline sm:min-h-0" data-registration-link>
                    {{ $registration->company?->legal_name ?? $registration->company_name ?? $registration->tax_id }}
                </a>
            @else
                {{ $registration->company?->legal_name ?? $registration->company_name ?? $registration->tax_id }}
            @endcan
        @else
            —
        @endif
    </dd>
</dl>
