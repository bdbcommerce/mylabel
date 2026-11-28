<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        @if ($isCourier)
            <a href="{{ route('crm.deliveries') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">← {{ __('deliveries.ui.courier_title') }}</a>
        @else
            <a href="{{ route('crm.deliveries') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('deliveries.ui.list_title') }}</a>
            <span aria-hidden="true">/</span>
            @if ($delivery->order && auth()->user()->can('view', $delivery->order))
                <a href="{{ route('crm.orders.show', $delivery->order) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">{{ $delivery->order->number }}</a>
                <span aria-hidden="true">/</span>
            @endif
            <span class="font-mono">{{ $delivery->number }}</span>
        @endif
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    <x-crm.document-page storage-key="crm-delivery-panel-open">
        <x-slot:title><span class="font-mono">{{ $delivery->number }}</span></x-slot:title>

        <x-slot:badges>
            @include('livewire.crm.deliveries.partials.badges', ['delivery' => $delivery, 'courier' => $isCourier])
        </x-slot:badges>
        {{-- Review m2: a courier has the chip in the summary card below 1100px (screen 14), so the bar copy hides there. --}}
        <x-slot:barExtra><x-crm.tasks-count :record="$delivery" :class="$isCourier && $delivery->method !== \App\Enums\DeliveryMethod::Pickup ? 'max-[1099px]:hidden' : ''" /></x-slot:barExtra>

        <x-slot:total>
            <span class="text-[13px] font-semibold" data-bar-summary>{{ trans_choice('deliveries.ui.lines_count', $delivery->items->count(), ['count' => $delivery->items->count()]) }} · {{ ($delivery->delivered_at ?? $delivery->planned_at)?->translatedFormat('j M') ?? '—' }}</span>
        </x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.deliveries.partials.actions', ['delivery' => $delivery, 'quick' => false])
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.deliveries.partials.sections', ['delivery' => $delivery, 'quick' => false, 'courier' => $isCourier])

            @can('addPhotos', $delivery)
                @if ($delivery->attachments->where('kind', \App\Enums\AttachmentKind::SignedDeliveryNote)->count() < (int) config('crm.delivery_photos.max'))
                    <x-crm.panel-section name="delivery-add-photos" :title="__('deliveries.ui.photos.add_title')">
                        <form wire:submit="savePhotos" class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-add-photos>
                            <label for="delivery-new-photos" class="mb-1.5 block text-ink-soft">{{ __('deliveries.ui.photos.hint') }}</label>
                            <input id="delivery-new-photos" type="file" multiple accept="image/jpeg,image/png,image/webp" wire:model="newPhotos" class="block w-full text-base sm:text-[13px]">
                            @error('newPhotos')<p class="mt-1.5 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror
                            <button type="submit" class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg sm:min-h-9" wire:loading.attr="disabled">{{ __('deliveries.ui.photos.save') }}</button>
                        </form>
                    </x-crm.panel-section>
                @endif
            @endcan
        </x-slot:sections>

        @if ($isCourier && $delivery->status !== \App\Enums\DeliveryStatus::Pending && ! $delivery->isCompleted())
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-courier-cancelled>{{ __('deliveries.ui.courier.cancelled_notice') }}</div>
        @endif

        @if ($isCourier && $delivery->method !== \App\Enums\DeliveryMethod::Pickup)
            <section class="rounded-[14px] border border-line bg-white p-4 text-sm min-[1100px]:hidden" data-courier-summary>
                <p class="font-semibold">{{ $delivery->company?->displayName() }}</p>
                <p class="mt-1 break-words">{{ $delivery->address_text }}</p>
                <div class="mt-2 flex flex-wrap gap-2">@include('livewire.crm.deliveries.partials.contact-links', ['delivery' => $delivery])</div>
                @if ($delivery->courier_instructions)<p class="mt-2 rounded-[9px] border border-amber-200 bg-warn-bg px-3 py-2 text-[13px] text-warn-fg">{{ $delivery->courier_instructions }}</p>@endif
                {{-- S15 screen 14: the courier's "+ Vazifa" (assignee pre-filled with the delivery's creator, D26) and the count. --}}
                @can('create', \App\Models\Task::class)
                    <div class="mt-3 flex flex-wrap gap-2" data-courier-tasks>
                        <button type="button" x-on:click="$dispatch('crm-task-new')" class="inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg" data-add-task>{{ __('tasks_ui.new') }}</button>
                        <x-crm.tasks-count :record="$delivery" />
                    </div>
                @endcan
            </section>
        @endif

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2>
                @if (! $isCourier && $delivery->order && auth()->user()->can('view', $delivery->order))
                    <a href="{{ route('crm.orders.show', $delivery->order) }}" class="inline-flex min-h-11 items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('deliveries.ui.fields.order') }}: {{ $delivery->order->number }}</a>
                @endif
            </div>
            @include('livewire.crm.deliveries.partials.lines', ['delivery' => $delivery])
        </section>

        @can('complete', $delivery)
            <div class="sticky bottom-0 z-20 -mx-4 mt-2 flex items-center justify-between gap-3 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-complete-bar>
                <span class="text-[13px] text-ink-soft">{{ $delivery->courierLacksAccess() ? __('deliveries.ui.courier_no_access') : $delivery->status->label() }} · {{ $delivery->planned_at?->translatedFormat('j M') ?? '—' }}</span>
                <a href="{{ route('crm.deliveries.complete', $delivery) }}" class="inline-flex min-h-11 items-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:text-[13px]">
                    <x-crm.icon name="check" :size="15" /> {{ __('deliveries.ui.actions.complete') }}
                </a>
            </div>
        @endcan
    </x-crm.document-page>
</div>
