{{--
    Page editor (S6): the post editor without type, cover, publish date or summary. Published / Hidden; fixed address
    (lock). Contacts: an info line that the Company details show above the text (link for settings.manage).
--}}
@php
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $cardBody = 'flex flex-col gap-4 px-4 py-4 sm:px-4.5';
    $locales = config('crm.locales');
    $errorTabs = $this->errorTabs();
    $js = fn ($value) => \Illuminate\Support\Js::from($value);
@endphp
<div data-guard-scope x-data="{ tab: 'uz' }" x-on:crm-website-tab.window="tab = $event.detail.locale"
     @if ($canManage) x-on:keydown.ctrl.s.window.prevent="$wire.save()" x-on:keydown.meta.s.window.prevent="$wire.save()" @endif>
    @if ($canManage)
        <x-crm.unsaved-guard :dirty="$dirty" track-input :title="__('cms.leave.title')" :body="__('cms.leave.body')" :confirm="__('cms.leave.discard')" :cancel="__('cms.leave.keep')" />
    @endif

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.website') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.website.pages') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.website-pages') }}</a>
    </nav>
    <h1 class="text-[22px] font-bold">{{ $page->name() }}</h1>
    @unless ($canManage)
        <p class="mt-1 text-[13px] text-ink-soft" data-view-only>{{ __('cms.view_only') }}</p>
    @endunless

    <p class="sr-only" role="status" data-saved-live>{{ $saved }}</p>
    @if ($saved)
        <div class="mt-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
    @endif

    @if ($conflict)
        <div class="mt-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-conflict>
            <p>{{ __('cms.conflict.body', ['name' => $conflict['name'], 'time' => $conflict['at'], 'what' => __('cms.conflict.page')]) }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <button type="button" wire:click="reloadTheirs" x-on:click="window.crmLeaving = true" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold sm:min-h-9 sm:text-[13px]">{{ __('cms.conflict.reload') }}</button>
                <button type="button" data-action="save-anyway"
                        x-on:click="$store.confirm.ask({ title: {{ $js(__('cms.conflict.confirm_title')) }}, body: {{ $js(__('cms.conflict.confirm_body', ['name' => $conflict['name']])) }}, confirm: {{ $js(__('cms.conflict.save_mine')) }}, tone: 'danger', action: () => $wire.saveAnyway() })"
                        class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold sm:min-h-9 sm:text-[13px]">{{ __('cms.conflict.save_mine') }}</button>
            </div>
        </div>
    @endif

    @include('livewire.crm.website.partials.error-summary', ['idPrefix' => 'page', 'errorTabs' => $errorTabs])

    @if ($page->key === \App\Models\Page::CONTACTS)
        <p class="mt-4 rounded-[11px] bg-info-bg px-4 py-3 text-[13px] text-info-fg" data-contacts-info>
            {{ __('cms.pages.contacts_info') }}
            @if ($canSeeSettings)
                <a href="{{ route('crm.settings') }}" class="font-semibold underline">{{ __('cms.pages.contacts_link') }}</a>
            @endif
        </p>
    @endif

    <form wire:submit="save" novalidate class="mt-4 grid items-start gap-4 min-[1100px]:grid-cols-[minmax(0,1fr)_360px]">
        <section class="{{ $cardClass }}" aria-label="{{ __('cms.editor.content') }}">
            @include('livewire.crm.website.partials.language-tabs', ['idPrefix' => 'page', 'states' => collect($locales)->mapWithKeys(fn ($locale) => [$locale => $this->languageState($locale)])->all(), 'errorTabs' => $errorTabs])
            @foreach ($locales as $locale)
                @include('livewire.crm.website.partials.text-panel', ['idPrefix' => 'page', 'locale' => $locale, 'withSummary' => false, 'imagesEnabled' => true, 'imagesHint' => null])
            @endforeach
        </section>

        <div class="flex min-w-0 flex-col gap-4">
            <section class="{{ $cardClass }}" aria-labelledby="page-publishing-title">
                <div class="{{ $cardHead }}"><h2 id="page-publishing-title" class="text-[15px] font-bold">{{ __('cms.posts.form.publishing') }}</h2></div>
                <div class="{{ $cardBody }}">
                    <fieldset>
                        <legend class="mb-1 block text-sm font-semibold sm:text-[13px]">{{ __('cms.posts.fields.status') }}</legend>
                        <div class="grid grid-cols-2 gap-1 rounded-[11px] border border-line p-1">
                            @foreach (['published', 'hidden'] as $statusValue)
                                <label class="flex min-h-11 cursor-pointer items-center justify-center rounded-lg text-sm font-semibold has-[:checked]:bg-primary-light has-[:checked]:text-primary-dark has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary sm:min-h-9 sm:text-[13px]">
                                    <input type="radio" wire:model.live="status" value="{{ $statusValue }}" @disabled(! $canManage) class="sr-only" data-status="{{ $statusValue }}">
                                    {{ __("cms.pages.statuses.{$statusValue}") }}
                                </label>
                            @endforeach
                        </div>
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('cms.pages.status_hint') }}</p>
                    </fieldset>
                    <div>
                        <span class="mb-1 flex items-center gap-1 text-sm font-semibold sm:text-[13px]"><x-crm.icon name="lock" :size="13" /> {{ __('cms.pages.address') }}</span>
                        <ul class="flex flex-col gap-1 text-[12.5px]" data-urls>
                            @foreach ($locales as $locale)
                                <li wire:key="url-{{ $locale }}" class="font-mono break-all">{{ $page->shopPath($locale) }}@if ($this->languageState($locale) !== 'complete')<span class="font-sans text-ink-soft"> · {{ __('cms.posts.form.url_hidden') }}</span>@endif</li>
                            @endforeach
                        </ul>
                    </div>
                    <p class="text-[12.5px] text-ink-soft">{{ __('cms.pages.updated', ['date' => $page->updated_at?->translatedFormat('j M Y, H:i'), 'name' => $page->updater?->name ?? '—']) }}</p>
                </div>
            </section>
        </div>

        @if ($canManage)
            <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur min-[1100px]:col-span-2">
                <p class="w-full text-[12.5px] sm:order-last sm:w-auto" role="status">
                    @if ($dirty)
                        <span class="font-semibold text-warn-fg" data-dirty>{{ __('cms.unsaved') }}</span>
                    @elseif ($saved)
                        <span class="text-ok-fg">{{ __('cms.saved_at', ['time' => now()->format('H:i')]) }}</span>
                    @endif
                </p>
                <button type="submit" wire:loading.attr="disabled" wire:target="save" data-action="save"
                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]">
                    <x-crm.icon name="save" :size="15" /> {{ __('cms.save') }}
                </button>
                <a href="{{ route('crm.website.pages') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('cms.cancel') }}</a>
            </div>
        @endif
    </form>
</div>
