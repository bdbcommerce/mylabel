{{-- The registration this company came from (built 2026-10-23, Telegram Mini App / website). --}}
@if ($registration = $this->registration)
    @php($checkedAt = data_get($registration->stir_lookup, 'checked_at'))
    <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="registration-card-title" data-registration-card>
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
            <div class="min-w-0 flex-1">
                <h2 id="registration-card-title" class="text-[15px] font-bold">{{ __('crm.company_card.registration_title') }}</h2>
                <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('crm.company_card.registration_hint') }}</p>
            </div>
            <x-crm.badge :tone="$registration->status->tone()">{{ $registration->status->label() }}</x-crm.badge>
        </div>
        <dl class="grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 px-4 py-4 text-sm sm:px-4.5">
            <dt class="text-ink-soft">{{ __('crm.company_card.submitted_by') }}</dt>
            <dd class="min-w-0 break-words">{{ $registration->full_name }} · {{ $registration->created_at?->translatedFormat('j M Y, H:i') }}</dd>
            <dt class="text-ink-soft">{{ __('crm.registrations.stir') }}</dt>
            <dd class="flex flex-wrap items-center gap-1.5"><span class="font-mono">{{ $registration->tax_id }}</span>@include('livewire.crm.registrations.partials.stir-badge', ['registration' => $registration])@if ($checkedAt)<span class="text-xs text-ink-soft">{{ \Illuminate\Support\Carbon::parse($checkedAt)->translatedFormat('j M Y, H:i') }}</span>@endif</dd>
            <dt class="text-ink-soft">{{ __('crm.company_card.decision') }}</dt>
            <dd class="min-w-0 break-words" data-decision>
                @if ($registration->isPending())
                    <span class="text-ink-soft">{{ __('crm.company_card.not_decided') }}</span>
                @else
                    {{ __('crm.registrations.decided', ['status' => $registration->status->label(), 'name' => $registration->reviewer?->name ?? '—', 'date' => $registration->reviewed_at?->translatedFormat('j M Y, H:i') ?? '—']) }}
                    @if ($registration->rejection_reason)<div class="mt-1 text-ink-soft">{{ $registration->rejection_reason }}</div>@endif
                    @if ($registration->stir_confirmed_at)<div class="mt-1 text-ink-soft">{{ __('crm.registrations.stir_confirmed', ['name' => $registration->stirConfirmer?->name ?? '—', 'date' => $registration->stir_confirmed_at->translatedFormat('j M Y, H:i')]) }}</div>@endif
                @endif
            </dd>
        </dl>
        @can('registrations.view')
            <div class="border-t border-line px-4 py-2 sm:px-4.5">
                <a href="{{ route('crm.registrations', ['registration' => $registration->id]) }}" class="inline-flex min-h-11 items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-open-registration>{{ __('crm.company_card.open_registration') }}</a>
            </div>
        @endcan
    </section>
@endif
