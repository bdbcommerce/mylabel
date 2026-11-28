{{--
    The tender's commands (spec §3, primary first). Only editors (admin, or a sales manager with the tender in scope)
    get commands; blocked ones stay focusable with their reason (aria-disabled + aria-describedby, D12), one reason
    at a time. Every command is re-checked on the server under the tender → offer lock.
--}}
@php($S = \App\Enums\TenderStatus::class)
@php($O = \App\Enums\OfferStatus::class)
@php($D = \App\Livewire\Crm\Tenders\TenderDialogs::class)
@php($addTask = auth()->user()->can('create', \App\Models\Task::class))

@if ($next)
    <div class="rounded-[11px] border border-primary/20 bg-primary-light px-3 py-2.5 text-[13px] text-primary-dark" data-next-step>
        <span class="block font-bold">{{ __('tenders_ui.page.next') }}</span> {{ $next }}
    </div>
@endif

@if ($editor)
    @if ($tender->status === $S::Preparing)
        @if ($refusals['submit'] !== null)
            <x-crm.panel-action variant="primary" :label="__('tenders_ui.commands.submit')" data-action="submit" aria-disabled="true" aria-describedby="why-submit" :hint="$refusals['submit']" hint-id="why-submit" />
        @elseif ($offer->status === $O::Draft && $refusals['send'] !== null)
            <x-crm.panel-action variant="primary" :label="__('tenders_ui.commands.submit')" data-action="submit" aria-disabled="true" aria-describedby="why-submit" :hint="$refusals['send']" hint-id="why-submit" />
            @if ($offerOpen)<a href="{{ route('crm.offers.show', $offer) }}" class="-mt-1 inline-flex min-h-11 items-center px-1 text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('tenders_ui.offer.open') }}</a>@endif
        @else
            <x-crm.panel-action variant="primary" :label="__('tenders_ui.commands.submit')" data-action="submit" x-on:click="{{ $D::submit($tender, $offer, $stamp) }}" />
        @endif
        <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
            <x-crm.panel-action icon="edit" :label="__('tenders_ui.commands.edit')" :href="route('crm.tenders.edit', $tender)" data-action="edit" />
            @if ($addTask)<x-crm.panel-action :label="__('tenders_ui.commands.add_task')" x-on:click="$dispatch('crm-task-new')" data-action="add-task" />@endif
        </div>
        <x-crm.panel-action :label="__('tenders_ui.commands.won')" data-action="won" aria-disabled="true" aria-describedby="why-won" :hint="$refusals['won']" hint-id="why-won" />
        @if ($refusals['close'] !== null)
            <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.lost')" data-action="lost" aria-disabled="true" aria-describedby="why-close" />
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.cancel')" data-action="cancel" aria-disabled="true" aria-describedby="why-close" />
            </div>
            <p id="why-close" class="-mt-1 px-1 text-[12.5px] text-ink-soft">{{ $refusals['close'] }}</p>
        @else
            <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.lost')" data-action="lost" x-on:click="{{ $D::lost($tender, $offer, $stamp) }}" />
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.cancel')" data-action="cancel" x-on:click="{{ $D::cancel($tender, $offer, $stamp) }}" />
            </div>
        @endif
    @elseif ($tender->status === $S::Submitted)
        @if ($refusals['won'] !== null)
            <x-crm.panel-action variant="primary" :label="__('tenders_ui.commands.won')" data-action="won" aria-disabled="true" aria-describedby="why-won" :hint="$refusals['won']" hint-id="why-won" />
            @if ($offerOpen && $offer->status === $O::Draft)<a href="{{ route('crm.offers.show', $offer) }}" class="-mt-1 inline-flex min-h-11 items-center px-1 text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('tenders_ui.offer.open') }}</a>@endif
        @else
            <x-crm.panel-action variant="primary" :label="__('tenders_ui.commands.won')" data-action="won" x-on:click="{{ $D::won($tender, $offer, $liveOrder, $stamp) }}" />
        @endif
        @if ($refusals['close'] !== null)
            <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.lost')" data-action="lost" aria-disabled="true" aria-describedby="why-close" />
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.cancel')" data-action="cancel" aria-disabled="true" aria-describedby="why-close" />
            </div>
            <p id="why-close" class="-mt-1 px-1 text-[12.5px] text-ink-soft">{{ $refusals['close'] }}</p>
        @else
            <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.lost')" data-action="lost" x-on:click="{{ $D::lost($tender, $offer, $stamp) }}" />
                <x-crm.panel-action variant="danger" :label="__('tenders_ui.commands.cancel')" data-action="cancel" x-on:click="{{ $D::cancel($tender, $offer, $stamp) }}" />
            </div>
        @endif
        <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
            <x-crm.panel-action :label="__('tenders_ui.commands.back')" data-action="back" x-on:click="{{ $D::back($tender, $stamp) }}" />
            @if ($addTask)<x-crm.panel-action :label="__('tenders_ui.commands.add_task')" x-on:click="$dispatch('crm-task-new')" data-action="add-task" />@endif
        </div>
        <x-crm.panel-action icon="edit" :label="__('tenders_ui.commands.edit')" :href="route('crm.tenders.edit', $tender)" data-action="edit" />
    @else
        @if ($tender->status === $S::Won && $order)
            @if (auth()->user()->can('view', $order))
                <x-crm.panel-action variant="primary" icon="orders" :label="__('tenders_ui.page.open_order', ['order' => $order->number])" :href="route('crm.orders.show', $order)" data-action="open-order" />
            @else
                <p class="rounded-[11px] border border-line bg-canvas px-3 py-2.5 text-[13px]">{{ __('tenders_ui.offer.order', ['order' => $order->number]) }}</p>
            @endif
        @endif
        @can('reopen', $tender)
            @if (in_array($tender->status, [$S::Lost, $S::Cancelled], true))
                <x-crm.panel-action :label="__('tenders_ui.commands.reopen')" data-action="reopen" x-on:click="{{ $D::reopen($tender, $offer, $stamp) }}" />
            @endif
        @endcan
        <div class="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
            <x-crm.panel-action icon="edit" :label="__('tenders_ui.commands.edit')" :href="route('crm.tenders.edit', $tender)" data-action="edit" />
            @if ($addTask)<x-crm.panel-action :label="__('tenders_ui.commands.add_task')" x-on:click="$dispatch('crm-task-new')" data-action="add-task" />@endif
        </div>
        @if ($tender->status === $S::Won)
            <p class="-mt-1 px-1 text-[12.5px] text-ink-soft">{{ __('tenders_ui.page.final_hint') }}</p>
        @endif
    @endif
@else
    {{-- Viewers without tenders.manage (none today) still get the order link and "+ Vazifa". --}}
    @if ($tender->status === $S::Won && $order && auth()->user()->can('view', $order))
        <x-crm.panel-action variant="primary" icon="orders" :label="__('tenders_ui.page.open_order', ['order' => $order->number])" :href="route('crm.orders.show', $order)" data-action="open-order" />
    @endif
    @if ($addTask)<x-crm.panel-action :label="__('tenders_ui.commands.add_task')" x-on:click="$dispatch('crm-task-new')" data-action="add-task" />@endif
@endif
