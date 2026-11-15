{{-- The customer link section of the offer panel (full page, quick view and the draft editor). --}}
@php($quick = $quick ?? false)
@php($linkState = $offer->linkState())
@php($linkTone = ['none' => 'muted', 'waiting' => 'info', 'live' => 'ok', 'off' => 'warn', 'closed' => 'muted'][$linkState])
@php($canManageLink = auth()->user()->can('manageLink', $offer))

<x-crm.panel-section name="link" :title="__('crm.offer_ui.link.title')" data-link-state="{{ $linkState }}">
    <x-slot:badge><x-crm.badge :tone="$linkTone">{{ __("crm.offer_ui.link.state.{$linkState}") }}</x-crm.badge></x-slot:badge>
    <div class="flex flex-col gap-3 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
        @if ($offer->public_code === null)
            <p class="text-ink-soft">{{ __('crm.offer_ui.link.none_hint') }}</p>
            @if ($canManageLink)
                <button type="button" x-on:click="$wire.setLinkPublic(true)" data-action="generate-link"
                        class="inline-flex min-h-11 cursor-pointer items-center justify-center gap-2 self-start rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">
                    <x-crm.icon name="link" :size="15" /> {{ __('crm.offer_ui.link.generate') }}
                </button>
            @endif
        @else
            @if ($canManageLink)
                <label class="flex min-h-11 cursor-pointer items-center gap-2.5 sm:min-h-0">
                    <input type="checkbox" class="size-4 accent-primary" @checked($offer->is_public) x-on:change="$wire.setLinkPublic($event.target.checked)" data-link-public>
                    <span class="font-semibold">{{ __('crm.offer_ui.link.public') }}</span>
                </label>
                <p class="-mt-2 text-[12.5px] text-ink-soft">{{ __('crm.offer_ui.link.public_hint') }}</p>
            @endif
            @if ($linkState === 'waiting')
                <p class="text-ink-soft">{{ __('crm.offer_ui.link.draft_hint') }}</p>
            @elseif ($linkState === 'closed')
                <p class="text-ink-soft">{{ __('crm.offer_ui.link.closed_hint') }}</p>
            @endif
            @if ($offer->is_public)
                {{-- "Copied" only when the browser confirmed it; otherwise the link stays selected with "Press Ctrl+C" (plain http). --}}
                <div x-data="{ result: '', async copy() { const copied = await window.crmCopyText(this.$refs.url.value, this.$refs.url); this.$refs.url.select(); this.result = copied ? 'copied' : 'manual'; if (copied) { setTimeout(() => this.result = '', 3000); } } }">
                    <label for="offer-link-url-{{ $quick ? 'q' : 'p' }}" class="mb-1 block text-[12.5px] font-semibold text-ink-soft">{{ __('crm.offer_ui.link.url') }}</label>
                    <div class="flex gap-2">
                        <input id="offer-link-url-{{ $quick ? 'q' : 'p' }}" x-ref="url" type="text" readonly value="{{ $offer->publicUrl() }}"
                               class="min-h-11 min-w-0 flex-1 rounded-lg border border-line bg-canvas px-2.5 font-mono text-base text-ink-soft outline-none focus:border-primary sm:min-h-9 sm:text-[12px]" x-on:focus="$el.select()">
                        <button type="button" x-on:click="copy()" data-action="copy-link"
                                class="inline-flex min-h-11 flex-none cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9">
                            <x-crm.icon name="copy" :size="15" />
                            <span x-text="result === 'copied' ? @js(__('crm.offer_ui.link.copied')) : @js(__('crm.offer_ui.link.copy'))">{{ __('crm.offer_ui.link.copy') }}</span>
                        </button>
                    </div>
                    <p x-show="result === 'manual'" x-cloak class="mt-1 text-[12.5px] font-semibold text-ink" data-copy-manual>{{ __('crm.offer_ui.link.copy_manual_short') }}</p>
                    <p class="sr-only" role="status" x-text="result === 'copied' ? @js(__('crm.offer_ui.link.copied')) : (result === 'manual' ? @js(__('crm.offer_ui.link.copy_manual_short')) : '')"></p>
                </div>
            @endif
            @if ($canManageLink)
                <button type="button" data-action="regenerate-link"
                        x-on:click="$store.confirm.ask({ title: @js(__('crm.offer_ui.confirm.regenerate_title', ['number' => $offer->number])), body: @js(__('crm.offer_ui.confirm.regenerate_body')), confirm: @js(__('crm.offer_ui.confirm.regenerate_confirm')), tone: 'danger', action: () => $wire.regenerateLink() })"
                        class="inline-flex min-h-11 cursor-pointer items-center self-start text-[12.5px] font-semibold text-ink-soft underline hover:text-ink sm:min-h-0">
                    {{ __('crm.offer_ui.link.regenerate') }}
                </button>
            @endif
        @endif
    </div>
</x-crm.panel-section>
