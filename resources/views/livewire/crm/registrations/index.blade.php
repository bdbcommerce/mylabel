{{-- Refreshes every 30 s while visible, so decisions made by others show up (list and quick view). --}}
<div wire:poll.30s.visible>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }} / {{ __('crm.nav.registrations') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.registrations') }}</h1>
        <p class="mt-1 text-sm text-ink-soft">{{ __('crm.registrations.intro') }}</p>
    </div>

    @if ($notice && ! $this->selectedRegistration)
        <div role="status" class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" data-notice>{{ $notice }}</div>
    @endif

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center gap-1 rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($chips = [['pending', __('crm.registrations.chips.pending')], ['approved', __('crm.registrations.chips.approved')], ['rejected', __('crm.registrations.chips.rejected')], ['', __('crm.registrations.all')]])
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5">
            <select wire:model.live="status" aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                @foreach ($chips as [$value, $label])
                    <option value="{{ $value }}" wire:key="status-option-{{ $value ?: 'all' }}">{{ $label }}@if ($value === 'pending') ({{ $this->pendingCount }})@endif</option>
                @endforeach
            </select>
            <div class="hidden flex-wrap gap-2 sm:flex">
                @foreach ($chips as [$value, $label])
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}"
                            class="{{ $chipClass($status === $value) }}" aria-pressed="{{ $status === $value ? 'true' : 'false' }}">
                        {{ $label }}
                        @if ($value === 'pending' && $this->pendingCount)
                            <span class="rounded-full bg-warn-bg px-1.5 text-[11px] text-warn-fg tabular-nums" data-pending-count>{{ $this->pendingCount }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
        </div>

        @if ($this->registrations->isEmpty())
            <x-crm.empty-state icon="customers" :title="__('crm.registrations.empty_title')" :hint="__('crm.registrations.empty_hint')" />
        @else
            {{-- Below 48rem: cards; the whole card opens the quick view. --}}
            <ul class="divide-y divide-line @3xl:hidden">
                @foreach ($this->registrations as $registration)
                    <li wire:key="registration-card-{{ $registration->id }}">
                        <a href="{{ route('crm.registrations', array_filter(['status' => $status === 'pending' ? null : $status, 'registration' => $registration->id])) }}"
                           x-on:click.prevent="$wire.openRegistration({{ $registration->id }})" data-registration-link="{{ $registration->id }}"
                           @class(['flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg', 'border-l-4 border-primary bg-primary-light/60' => $selected === (string) $registration->id])>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="truncate text-[15px] font-semibold text-primary">{{ $registration->full_name }}</span>
                                    <x-crm.badge :tone="$registration->status->tone()">{{ $registration->status->label() }}</x-crm.badge>
                                </div>
                                <div class="mt-0.5 truncate text-sm">{{ $registration->company?->legal_name ?? $registration->company_name ?? '—' }} <span class="font-mono text-xs text-ink-soft">{{ $registration->tax_id }}</span></div>
                                <div class="mt-1 truncate text-[13px] text-ink-soft">@include('livewire.crm.registrations.partials.case', ['registration' => $registration])</div>
                                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                    @include('livewire.crm.registrations.partials.stir-badge', ['registration' => $registration])
                                    @foreach ($registration->types() as $type)
                                        <x-crm.badge tone="info" wire:key="card-{{ $registration->id }}-type-{{ $type->value }}">{{ $type->label() }}</x-crm.badge>
                                    @endforeach
                                    @if ($registration->wants_dealer_prices)<x-crm.badge tone="warn" data-wants-dealer>{{ __('crm.registrations.wants_dealer') }}</x-crm.badge>@endif
                                    <span class="text-xs text-ink-soft">{{ $registration->created_at?->translatedFormat('j M, H:i') }}</span>
                                </div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="relative hidden overflow-x-auto @3xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['submitted', 'person', 'company', 'types', 'case', 'status'] as $column)
                                <th class="border-b border-line px-4.5 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __("crm.registrations.columns.{$column}") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->registrations as $registration)
                            <tr wire:key="registration-{{ $registration->id }}" x-on:click="if (! $event.target.closest('a, button')) { $wire.openRegistration({{ $registration->id }}) }"
                                @class(['cursor-pointer border-b border-line last:border-b-0 hover:bg-canvas', 'bg-primary-light/60 shadow-[inset_4px_0_0_var(--color-primary)]' => $selected === (string) $registration->id])>
                                <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $registration->created_at?->translatedFormat('j M Y, H:i') }}</td>
                                <td class="px-4.5 py-3">
                                    <a href="{{ route('crm.registrations', array_filter(['status' => $status === 'pending' ? null : $status, 'registration' => $registration->id])) }}"
                                       x-on:click.prevent="$wire.openRegistration({{ $registration->id }})" data-registration-link="{{ $registration->id }}" class="font-semibold text-primary hover:underline">{{ $registration->full_name }}</a>
                                    <div class="text-xs text-ink-soft tabular-nums">
                                        {{ $registration->user?->phone ? '+'.$registration->user->phone : '' }}
                                        @if ($registration->telegramAccount?->username) · {{ '@'.$registration->telegramAccount->username }} @endif
                                        @if ($registration->telegramAccount?->language_code) · {{ $registration->telegramAccount->language_code }} @endif
                                    </div>
                                </td>
                                <td class="max-w-64 px-4.5 py-3">
                                    <div class="truncate">{{ $registration->company?->legal_name ?? $registration->company_name ?? '—' }}</div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5"><span class="font-mono text-xs">{{ $registration->tax_id }}</span>@include('livewire.crm.registrations.partials.stir-badge', ['registration' => $registration])</div>
                                </td>
                                <td class="px-4.5 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($registration->types() as $type)
                                            <x-crm.badge tone="info" wire:key="row-{{ $registration->id }}-type-{{ $type->value }}">{{ $type->label() }}</x-crm.badge>
                                        @endforeach
                                        @if ($registration->wants_dealer_prices)<x-crm.badge tone="warn" data-wants-dealer>{{ __('crm.registrations.wants_dealer') }}</x-crm.badge>@endif
                                    </div>
                                </td>
                                <td class="max-w-56 truncate px-4.5 py-3">@include('livewire.crm.registrations.partials.case', ['registration' => $registration])</td>
                                <td class="px-4.5 py-3"><x-crm.badge :tone="$registration->status->tone()">{{ $registration->status->label() }}</x-crm.badge></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="border-t border-line px-3 py-3 sm:px-4.5">{{ $this->registrations->links() }}</div>
        @endif
    </div>

    @if ($registration = $this->selectedRegistration)
        @include('livewire.crm.registrations.partials.quick-view', ['registration' => $registration])
    @endif
</div>
