    @if ($canManagePartnerApi)
        @php($partnerTokenState = $partnerFeed?->hasToken() ? 'active' : ($partnerFeed?->token_revoked_at ? 'revoked' : 'none'))
        <section class="mt-4 max-w-[760px] overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="partner-api-card-title" data-partner-api-card>
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
                <div class="min-w-0 flex-1">
                    <h2 id="partner-api-card-title" class="text-[15px] font-bold">{{ __('partner_api.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('partner_api.card_hint') }}</p>
                </div>
                <x-crm.badge :tone="['active' => 'ok', 'revoked' => 'warn', 'none' => 'muted'][$partnerTokenState]">{{ __('partner_api.token.state.'.$partnerTokenState) }}</x-crm.badge>
            </div>
            <dl class="grid grid-cols-[minmax(0,40%)_1fr] gap-x-3 gap-y-2 px-4 py-4 text-sm sm:px-4.5">
                <dt class="text-ink-soft">{{ __('partner_api.products.title') }}</dt>
                <dd>{{ $partnerFeed?->feed_products_count ?? 0 }}</dd>
                <dt class="text-ink-soft">{{ __('partner_api.file.generated_at') }}</dt>
                <dd data-partner-generated-at>{{ $partnerFeed?->generated_at ? __('partner_api.card_generated', ['date' => $partnerFeed->generated_at->translatedFormat('j M Y, H:i'), 'count' => $partnerFeed->product_count]) : __('partner_api.file.never') }}</dd>
                <dt class="text-ink-soft">{{ __('partner_api.file.last_used') }}</dt>
                <dd>{{ $partnerFeed?->token_last_used_at?->translatedFormat('j M Y, H:i') ?? __('partner_api.file.never') }}</dd>
            </dl>
            <div class="border-t border-line px-4 py-2 sm:px-4.5">
                <a href="{{ route('crm.clients.partner-api', $company) }}" class="inline-flex min-h-11 items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-open-partner-api>{{ __('partner_api.open') }}</a>
            </div>
        </section>
    @endif

