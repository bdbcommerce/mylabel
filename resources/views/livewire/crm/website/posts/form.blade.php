{{--
    Post editor (S6): content per language on the left (title, summary, text in Tiptap, SEO), publishing on the right
    (type, Draft/Published, date + time, cover, client case details, web address), Delete in its own card. The main
    button follows the status (Save draft / Publish / Schedule / Save changes / Unpublish…); Ctrl/⌘+S runs it.
    Without website.manage the form is read-only.
--}}
@php
    $inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:min-h-9 sm:text-[13px]';
    $areaClass = 'w-full rounded-lg border border-line bg-white px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 disabled:bg-muted-bg sm:text-[13px]';
    $labelClass = 'mb-1 block text-sm font-semibold sm:text-[13px]';
    $hintClass = 'mt-1 text-[12.5px] text-ink-soft';
    $errorClass = 'mt-1 text-[12.5px] font-semibold text-bad-fg';
    $cardClass = 'overflow-hidden rounded-[14px] border border-line bg-white';
    $cardHead = 'border-b border-line px-4 py-3.5 sm:px-4.5';
    $cardBody = 'flex flex-col gap-4 px-4 py-4 sm:px-4.5';
    $locales = config('crm.locales');
    $errorTabs = $this->errorTabs();
    $title = $post?->displayTitle() ?: __('cms.posts.new_title');
    $isCase = $type === 'case';
    $js = fn ($value) => \Illuminate\Support\Js::from($value);
    $unpublishCall = '$store.confirm.ask({ title: '.$js(__('cms.posts.unpublish.title', ['title' => $title])).', body: '.$js(__('cms.posts.unpublish.body')).', confirm: '.$js(__('cms.posts.unpublish.button')).', busy: '.$js(__('cms.posts.unpublish.busy')).', action: () => $wire.save() })';
    $deleteCall = $post ? '$store.confirm.ask({ title: '.$js(__('cms.posts.delete.title', ['title' => $title])).', body: '.$js(__('cms.posts.delete.body').($post->displayStatus() !== 'draft' ? ' '.__('cms.posts.delete.published') : '')).', confirm: '.$js(__('cms.posts.delete.button')).', busy: '.$js(__('cms.posts.delete.busy')).', tone: \'danger\', action: () => { window.crmLeaving = true; return $wire.delete(); } })' : '';
@endphp
<div data-guard-scope
     x-data="{
         tab: 'uz',
         uploading: false,
         main() {
             if (this.uploading) { return; }
             if (this.$refs.main?.dataset.mainAction === 'unpublish') { {{ $unpublishCall }}; } else { $wire.save(); }
         },
     }"
     x-on:crm-uploading="uploading = $event.detail.busy"
     x-on:crm-website-tab.window="tab = $event.detail.locale"
     @if ($canManage) x-on:keydown.ctrl.s.window.prevent="main()" x-on:keydown.meta.s.window.prevent="main()" @endif>
    @if ($canManage)
        <x-crm.unsaved-guard :dirty="$dirty" track-input :title="__('cms.leave.title')" :body="__('cms.leave.body')" :confirm="__('cms.leave.discard')" :cancel="__('cms.leave.keep')" />
    @endif

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.website') }}</span>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.website.posts') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.website-posts') }}</a>
    </nav>
    <h1 class="text-[22px] font-bold break-words">{{ $title }}</h1>
    @unless ($canManage)
        <p class="mt-1 text-[13px] text-ink-soft" data-view-only>{{ __('cms.view_only') }}</p>
    @endunless

    <p class="sr-only" role="status" data-saved-live>{{ $saved }}</p>
    @if ($saved)
        <div class="mt-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-saved>{{ $saved }}</div>
    @endif

    @if ($conflict)
        <div class="mt-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-conflict>
            <p>{{ __('cms.conflict.body', ['name' => $conflict['name'], 'time' => $conflict['at'], 'what' => __('cms.conflict.post')]) }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
                <button type="button" wire:click="reloadTheirs" x-on:click="window.crmLeaving = true" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold sm:min-h-9 sm:text-[13px]">{{ __('cms.conflict.reload') }}</button>
                <button type="button" data-action="save-anyway"
                        x-on:click="$store.confirm.ask({ title: {{ $js(__('cms.conflict.confirm_title')) }}, body: {{ $js(__('cms.conflict.confirm_body', ['name' => $conflict['name']])) }}, confirm: {{ $js(__('cms.conflict.save_mine')) }}, tone: 'danger', action: () => $wire.saveAnyway() })"
                        class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold sm:min-h-9 sm:text-[13px]">{{ __('cms.conflict.save_mine') }}</button>
            </div>
        </div>
    @endif

    @include('livewire.crm.website.partials.error-summary', ['idPrefix' => 'post', 'errorTabs' => $errorTabs])

    <form x-on:submit.prevent="main()" novalidate class="mt-4 grid items-start gap-4 min-[1100px]:grid-cols-[minmax(0,1fr)_360px]">
        {{-- Content --}}
        <section class="{{ $cardClass }}" aria-label="{{ __('cms.editor.content') }}">
            @include('livewire.crm.website.partials.language-tabs', ['idPrefix' => 'post', 'states' => collect($locales)->mapWithKeys(fn ($locale) => [$locale => $this->languageState($locale)])->all(), 'errorTabs' => $errorTabs])
            @foreach ($locales as $locale)
                @include('livewire.crm.website.partials.text-panel', ['idPrefix' => 'post', 'locale' => $locale, 'withSummary' => true, 'imagesEnabled' => $post !== null, 'imagesHint' => __('cms.editor.images_after_save')])
            @endforeach
        </section>

        {{-- Side --}}
        <div class="flex min-w-0 flex-col gap-4">
            <section class="{{ $cardClass }}" aria-labelledby="post-publishing-title">
                <div class="{{ $cardHead }}"><h2 id="post-publishing-title" class="text-[15px] font-bold">{{ __('cms.posts.form.publishing') }}</h2></div>
                <div class="{{ $cardBody }}">
                    <div>
                        <label for="post-type" class="{{ $labelClass }}">{{ __('cms.posts.fields.type') }}</label>
                        <select id="post-type" wire:model.live="type" @disabled(! $canManage) class="{{ $inputClass }} cursor-pointer">
                            @foreach ($types as $postType)
                                <option value="{{ $postType->value }}">{{ $postType->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <fieldset>
                        <legend class="{{ $labelClass }}">{{ __('cms.posts.fields.status') }}</legend>
                        <div class="grid grid-cols-2 gap-1 rounded-[11px] border border-line p-1">
                            @foreach (['draft', 'published'] as $statusValue)
                                <label class="flex min-h-11 cursor-pointer items-center justify-center rounded-lg text-sm font-semibold has-[:checked]:bg-primary-light has-[:checked]:text-primary-dark has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary sm:min-h-9 sm:text-[13px]">
                                    <input type="radio" wire:model.live="status" value="{{ $statusValue }}" @disabled(! $canManage) class="sr-only" data-status="{{ $statusValue }}">
                                    {{ __("cms.posts.statuses.{$statusValue}") }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div class="grid grid-cols-[1.3fr_1fr] gap-2">
                        <div>
                            <label for="post-publishDate" class="{{ $labelClass }}">{{ __('cms.posts.fields.publish_date') }}</label>
                            <input id="post-publishDate" type="date" wire:model.live="publishDate" @disabled(! $canManage) @error('publishDate') aria-invalid="true" @enderror class="{{ $inputClass }}">
                        </div>
                        <div>
                            <label for="post-publishTime" class="{{ $labelClass }}">{{ __('cms.posts.fields.publish_time') }}</label>
                            <input id="post-publishTime" type="time" wire:model.live="publishTime" @disabled(! $canManage) @error('publishTime') aria-invalid="true" @enderror class="{{ $inputClass }}">
                        </div>
                    </div>
                    <p class="-mt-2 text-[12.5px] text-ink-soft">{{ __('cms.posts.form.date_hint') }}</p>
                    @error('publishDate')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    @error('publishTime')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
                    @if ($status === 'published' && $publishMoment?->isFuture())
                        <p class="rounded-[11px] bg-info-bg px-3 py-2 text-[13px] text-info-fg" data-scheduled>{{ __('cms.posts.form.appears_on', ['date' => $publishMoment->translatedFormat('j M Y, H:i')]) }}</p>
                    @endif
                    <div>
                        <p class="text-[12.5px] font-semibold text-ink-soft">{{ __('cms.posts.form.visitors_see') }}</p>
                        <ul class="mt-1 flex flex-col gap-0.5 text-[13px]" data-visibility>
                            @foreach ($locales as $locale)
                                @php($complete = $this->languageState($locale) === 'complete')
                                <li wire:key="visibility-{{ $locale }}" data-visible="{{ $locale }}:{{ $complete ? 'yes' : 'no' }}">
                                    <span class="font-semibold">{{ config("crm.locale_names.{$locale}") }}:</span>
                                    {{ $complete ? __('cms.posts.form.shown') : __('cms.posts.form.hidden_not_translated') }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </section>

            <section class="{{ $cardClass }}" aria-labelledby="post-cover-title">
                <div class="{{ $cardHead }}">
                    <h2 id="post-cover-title" class="text-[15px] font-bold">{{ __('cms.posts.fields.cover') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('cms.posts.form.cover_hint') }}</p>
                </div>
                <div class="{{ $cardBody }}">
                    <x-crm.image-upload model="cover" id="post-cover" :label="__('cms.posts.fields.cover')" ratio="16/9" :editable="$canManage"
                                        :url="$cover?->isPreviewable() ? $cover->temporaryUrl() : ($removeCover ? null : $post?->coverUrl())"
                                        remove-model="removeCover" :can-remove="(bool) $post?->cover_image"
                                        :warning="$coverWarning ? __('cms.banners.form.too_small', ['size' => '1200 × 675']) : null" />
                </div>
            </section>

            @if ($isCase)
                <section class="{{ $cardClass }}" aria-labelledby="post-case-title" data-case-details>
                    <div class="{{ $cardHead }}"><h2 id="post-case-title" class="text-[15px] font-bold">{{ __('cms.posts.form.case_details') }}</h2></div>
                    <div class="{{ $cardBody }}">
                        <div>
                            <label for="post-clientName" class="{{ $labelClass }}">{{ __('cms.posts.fields.client_name') }}</label>
                            <input id="post-clientName" type="text" maxlength="120" wire:model.blur="clientName" @disabled(! $canManage) aria-describedby="post-clientName-hint" class="{{ $inputClass }}">
                            <p id="post-clientName-hint" class="{{ $hintClass }}">{{ __('cms.posts.form.client_name_hint') }}</p>
                            @error('clientName')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="post-industry" class="{{ $labelClass }}">{{ __('cms.posts.fields.industry') }}</label>
                            <select id="post-industry" wire:model.live="industry" @disabled(! $canManage) aria-describedby="post-industry-hint" class="{{ $inputClass }} cursor-pointer">
                                <option value="">—</option>
                                @foreach ($industries as $industryOption)
                                    <option value="{{ $industryOption->value }}">{{ $industryOption->label() }}</option>
                                @endforeach
                            </select>
                            <p id="post-industry-hint" class="{{ $hintClass }}">{{ __('cms.posts.form.industry_hint') }}</p>
                        </div>
                    </div>
                </section>
            @endif

            <section class="{{ $cardClass }}" aria-labelledby="post-address-title">
                <div class="{{ $cardHead }}"><h2 id="post-address-title" class="text-[15px] font-bold">{{ __('cms.posts.form.address') }}</h2></div>
                <div class="{{ $cardBody }}">
                    <div>
                        <label for="post-slug" class="{{ $labelClass }}">{{ __('cms.posts.fields.slug') }}</label>
                        <input id="post-slug" type="text" maxlength="255" wire:model.live.blur="slug" @disabled(! $canManage) autocapitalize="off" spellcheck="false"
                               placeholder="{{ __('cms.posts.form.slug_placeholder') }}"
                               aria-describedby="post-slug-hint @error('slug') post-slug-error @enderror" @error('slug') aria-invalid="true" @enderror class="{{ $inputClass }} font-mono">
                        <p id="post-slug-hint" class="{{ $hintClass }}">{{ __('cms.posts.form.slug_hint') }}</p>
                        @error('slug')<p id="post-slug-error" class="{{ $errorClass }}">{{ $message }}</p>@enderror
                        @if ($slugChanged)
                            <p class="mt-2 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" role="status" data-slug-warning>{{ __('cms.posts.form.slug_changed', ['old' => $savedSlug]) }}</p>
                        @endif
                    </div>
                    <ul class="flex flex-col gap-1 text-[12.5px]" data-urls>
                        @foreach ($locales as $locale)
                            <li wire:key="url-{{ $locale }}" class="break-all">
                                <span class="font-mono">{{ $previewPost->shopPath($locale) }}</span>
                                @if ($this->languageState($locale) !== 'complete')<span class="text-ink-soft"> · {{ __('cms.posts.form.url_hidden') }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>

            @if ($post && $canManage)
                <section class="{{ $cardClass }}" aria-labelledby="post-delete-title">
                    <div class="{{ $cardBody }}">
                        <h2 id="post-delete-title" class="text-[15px] font-bold">{{ __('cms.posts.delete.card_title') }}</h2>
                        <p class="text-[13px] text-ink-soft">{{ __('cms.posts.delete.card_hint') }}</p>
                        <button type="button" x-on:click="{{ $deleteCall }}" data-action="delete-post"
                                class="inline-flex min-h-11 w-fit cursor-pointer items-center gap-1.5 rounded-[9px] border border-red-200 bg-white px-3 text-[15px] font-semibold text-bad-fg hover:bg-bad-bg sm:min-h-9 sm:text-[13px]">
                            <x-crm.icon name="trash" :size="15" /> {{ __('cms.posts.delete.button') }}…
                        </button>
                    </div>
                </section>
            @endif
        </div>

        @if ($canManage)
            <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-2 border-t border-line bg-canvas/95 px-1 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur min-[1100px]:col-span-2">
                <p class="w-full text-[12.5px] sm:order-last sm:w-auto" role="status">
                    @if ($dirty)
                        <span class="font-semibold text-warn-fg" data-dirty>{{ __('cms.unsaved') }}</span>
                    @elseif ($saved)
                        <span class="text-ok-fg">{{ __('cms.saved_at', ['time' => now()->format('H:i')]) }}</span>
                    @endif
                    <span x-show="uploading" x-cloak class="text-ink-soft">{{ __('cms.upload.wait') }}</span>
                </p>
                <button type="button" x-ref="main" x-on:click="main()" data-main-action="{{ $mainAction }}" data-action="main" wire:loading.attr="disabled" wire:target="save" x-bind:disabled="uploading"
                        @class(['inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] px-4 text-[15px] font-semibold disabled:opacity-60 sm:min-h-9 sm:text-[13px]',
                            'border border-red-200 bg-white text-bad-fg hover:bg-bad-bg' => $mainAction === 'unpublish',
                            'bg-primary text-white hover:bg-primary-dark' => $mainAction !== 'unpublish'])>
                    <x-crm.icon name="save" :size="15" /> {{ __("cms.posts.actions.{$mainAction}") }}
                </button>
                <a href="{{ route('crm.website.posts') }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('cms.cancel') }}</a>
            </div>
        @endif
    </form>
</div>
