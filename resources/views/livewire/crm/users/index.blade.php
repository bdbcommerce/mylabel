<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.users') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.users') }}</h1>
        </div>
    </div>

    <div class="overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="flex min-h-11 w-full items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft sm:min-h-0 sm:w-auto sm:max-w-xs sm:min-w-40 sm:flex-1 sm:py-[7px]">
                <x-crm.icon name="search" :size="14" />
                <input wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('crm.users.search') }}"
                       aria-label="{{ __('crm.users.search') }}" class="w-full border-none bg-transparent py-2 text-base text-ink outline-none sm:py-0 sm:text-[13px]">
            </div>

            {{-- Phones: one dropdown instead of a wrapping row of chips. --}}
            <select wire:model.live="role" aria-label="{{ __('crm.columns.roles') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                @foreach (collect([''])->merge($this->roles) as $roleOption)
                    <option value="{{ $roleOption }}" wire:key="role-option-{{ $roleOption ?: 'all' }}">
                        {{ $roleOption === '' ? __('crm.users.all_roles') : __("crm.roles.{$roleOption}") }}
                    </option>
                @endforeach
            </select>

            <div class="hidden sm:contents">
                @foreach (collect([''])->merge($this->roles) as $roleOption)
                    <button type="button" wire:click="filterByRole('{{ $roleOption }}')" wire:key="role-chip-{{ $roleOption ?: 'all' }}"
                            @class([
                                'inline-flex cursor-pointer items-center rounded-full border px-3 py-1.5 text-[12.5px] font-semibold',
                                'border-primary bg-primary-light text-primary-dark' => $role === $roleOption,
                                'border-line bg-white text-ink-soft hover:bg-muted-bg' => $role !== $roleOption,
                            ])>
                        {{ $roleOption === '' ? __('crm.users.all_roles') : __("crm.roles.{$roleOption}") }}
                    </button>
                @endforeach
            </div>
        </div>

        @if ($this->users->isEmpty())
            <x-crm.empty-state icon="users" />
        @else
            {{-- Phones: stacked cards; the whole card opens the user. --}}
            <ul class="divide-y divide-line sm:hidden">
                @foreach ($this->users as $user)
                    <li wire:key="user-card-{{ $user->id }}">
                        <a href="{{ route('crm.users.show', $user) }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg">
                            <div class="min-w-0 flex-1">
                                <div class="text-[15px] font-semibold text-primary">{{ $user->name }}</div>
                                <div class="mt-0.5 text-sm break-all text-ink-soft">{{ $user->email }}</div>
                                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                    @forelse ($user->roles as $userRole)
                                        <x-crm.badge tone="info" wire:key="user-card-{{ $user->id }}-role-{{ $userRole->id }}">{{ __("crm.roles.{$userRole->name}") }}</x-crm.badge>
                                    @empty
                                        <x-crm.badge tone="bad">{{ __('crm.roles.none') }}</x-crm.badge>
                                    @endforelse
                                    <span class="text-xs text-ink-soft">{{ $user->created_at?->translatedFormat('j M Y') }}</span>
                                </div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto sm:block">
                <table class="w-full min-w-[560px] border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['name', 'email', 'roles', 'created'] as $column)
                                <th class="border-b border-line px-4.5 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">
                                    {{ __("crm.columns.{$column}") }}
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->users as $user)
                            <tr wire:key="user-{{ $user->id }}" class="border-b border-line last:border-b-0">
                                <td class="px-4.5 py-3 font-semibold whitespace-nowrap">
                                    <a href="{{ route('crm.users.show', $user) }}" class="text-primary hover:underline">{{ $user->name }}</a>
                                </td>
                                <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $user->email }}</td>
                                <td class="px-4.5 py-3 whitespace-nowrap">
                                    <div class="flex flex-wrap gap-1.5">
                                        @forelse ($user->roles as $userRole)
                                            <x-crm.badge tone="info" wire:key="user-{{ $user->id }}-role-{{ $userRole->id }}">{{ __("crm.roles.{$userRole->name}") }}</x-crm.badge>
                                        @empty
                                            <x-crm.badge tone="bad">{{ __('crm.roles.none') }}</x-crm.badge>
                                        @endforelse
                                    </div>
                                </td>
                                <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $user->created_at?->translatedFormat('j M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->users->firstItem() ?? 0, 'to' => $this->users->lastItem() ?? 0, 'total' => $this->users->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->users->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->users->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
