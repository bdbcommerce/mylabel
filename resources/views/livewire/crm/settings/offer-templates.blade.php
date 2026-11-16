<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.settings.nav.offer_templates') }}</h1>
        </div>
        <a href="{{ route('crm.settings.offer-templates.create') }}"
           class="inline-flex min-h-11 w-full items-center justify-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-0 sm:w-auto sm:py-2 sm:text-[13px]">
            + {{ __('crm.settings.templates.new') }}
        </a>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav', ['activePage' => 'offer_templates'])

        <div class="flex min-w-0 flex-col gap-4">
            <p class="text-sm text-ink-soft">{{ __('crm.settings.templates.intro') }}</p>
            @if ($notice)
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
            @endif
            @if (session('status'))
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
            @endif

            <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
                @if ($this->templates->isEmpty())
                    <x-crm.empty-state icon="settings" :title="__('crm.settings.templates.empty')" hint="" />
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($this->templates as $template)
                            @php($inUse = $template->offers_count > 0)
                            <li wire:key="template-{{ $template->id }}" class="flex flex-col gap-3 px-4 py-3.5 @2xl:flex-row @2xl:items-center sm:px-4.5" data-template-row>
                                <div class="flex min-w-0 flex-1 items-start gap-3">
                                    <span class="mt-0.5 size-6 flex-none rounded-md border border-line" style="background: {{ $template->accent() }}" title="{{ __('crm.settings.templates.accent') }} {{ $template->accent() }}"></span>
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-semibold break-words">{{ $template->name }}</span>
                                            @if ($template->is_default)<x-crm.badge tone="info">{{ __('crm.settings.templates.default') }}</x-crm.badge>@endif
                                            @unless ($template->is_active)<x-crm.badge tone="muted">{{ __('crm.settings.templates.hidden') }}</x-crm.badge>@endunless
                                        </div>
                                        <div class="mt-1.5 flex flex-wrap gap-1.5" aria-label="{{ __('crm.settings.templates.languages') }}">
                                            @foreach (config('crm.locales') as $locale)
                                                @php($filled = $template->filledRequiredCount($locale))
                                                @php($code = strtoupper($locale))
                                                @if ($filled === 3)
                                                    <span class="rounded-full bg-ok-bg px-2 py-0.5 text-[11.5px] font-bold text-ok-fg" title="{{ __('crm.settings.templates.lang_complete', ['lang' => $code]) }}">{{ $code }} ✓</span>
                                                @elseif ($template->isLanguageEmpty($locale))
                                                    <span class="rounded-full bg-muted-bg px-2 py-0.5 text-[11.5px] font-bold text-muted-fg line-through" title="{{ __('crm.settings.templates.lang_empty', ['lang' => $code]) }}">{{ $code }}</span>
                                                @else
                                                    <span class="rounded-full bg-warn-bg px-2 py-0.5 text-[11.5px] font-bold text-warn-fg" title="{{ __('crm.settings.templates.lang_partial', ['lang' => $code, 'filled' => $filled]) }}">{{ $code }} {{ $filled }}/3</span>
                                                @endif
                                            @endforeach
                                        </div>
                                        <div class="mt-1 text-[12.5px] text-ink-soft">
                                            {{ __('crm.settings.templates.usage_value', ['offers' => $template->offers_count, 'sent' => $template->sent_offers_count]) }}
                                            · {{ __('crm.settings.templates.updated') }} {{ $template->updated_at?->translatedFormat('j M Y') }}
                                        </div>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2" x-data="{ menu: false }" x-on:keydown.escape.stop="menu = false" x-on:click.outside="menu = false">
                                    <a href="{{ route('crm.settings.offer-templates.edit', $template) }}" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg @2xl:flex-none sm:min-h-9 sm:text-[13px]">{{ __('crm.settings.templates.edit') }}</a>
                                    <div class="relative">
                                        <button type="button" x-on:click="menu = ! menu" x-bind:aria-expanded="menu.toString()" aria-expanded="false" aria-haspopup="true"
                                                aria-label="{{ __('crm.settings.templates.more', ['name' => $template->name]) }}"
                                                class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg sm:size-9">
                                            <x-crm.icon name="more" :size="16" />
                                        </button>
                                        <div x-show="menu" x-cloak class="absolute right-0 z-20 mt-1 w-60 overflow-hidden rounded-[11px] border border-line bg-white py-1 shadow-lg" role="menu">
                                            <button type="button" role="menuitem" wire:click="duplicate({{ $template->id }})" x-on:click="menu = false" class="block min-h-11 w-full px-3 text-left text-sm hover:bg-muted-bg sm:min-h-9">{{ __('crm.settings.templates.duplicate') }}</button>
                                            @unless ($template->is_default)
                                                <button type="button" role="menuitem" wire:click="makeDefault({{ $template->id }})" x-on:click="menu = false" class="block min-h-11 w-full px-3 text-left text-sm hover:bg-muted-bg sm:min-h-9">{{ __('crm.settings.templates.make_default') }}</button>
                                            @endunless
                                            <button type="button" role="menuitem" wire:click="setActive({{ $template->id }}, {{ $template->is_active ? 'false' : 'true' }})" x-on:click="menu = false" class="block min-h-11 w-full px-3 text-left text-sm hover:bg-muted-bg sm:min-h-9">
                                                {{ $template->is_active ? __('crm.settings.templates.hide') : __('crm.settings.templates.show') }}
                                            </button>
                                            @if ($inUse)
                                                <button type="button" role="menuitem" disabled aria-disabled="true" class="block w-full cursor-not-allowed px-3 py-2 text-left text-sm text-ink-soft opacity-70">
                                                    {{ __('crm.settings.templates.delete') }}<span class="block text-[12px]">{{ __('crm.settings.templates.delete_disabled') }}</span>
                                                </button>
                                            @else
                                                <button type="button" role="menuitem" class="block min-h-11 w-full px-3 text-left text-sm text-red-600 hover:bg-bad-bg sm:min-h-9"
                                                        x-on:click="menu = false; $store.confirm.ask({ title: @js(__('crm.settings.templates.confirm.delete_title', ['name' => $template->name])), body: @js(__('crm.settings.templates.confirm.delete_body')), confirm: @js(__('crm.settings.templates.confirm.delete_confirm')), tone: 'danger', action: () => $wire.delete({{ $template->id }}) })">
                                                    {{ __('crm.settings.templates.delete') }}
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>
