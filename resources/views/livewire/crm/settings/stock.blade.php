{{-- Settings → Warehouse: the default warehouse (stock.default_warehouse_id), active warehouses from 1C only. --}}
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.team') }} / {{ __('crm.nav.settings') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.settings.stock.page_title') }}</h1>
    </div>

    <div class="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)]">
        @include('livewire.crm.settings.partials.nav', ['activePage' => 'stock'])

        <form wire:submit="save" class="flex max-w-3xl flex-col gap-4" novalidate>
            <p class="sr-only" role="status">{{ $saved }}</p>
            @if ($saved)
                <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true">{{ $saved }}</div>
            @endif

            <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="stock-warehouse-title" data-stock-warehouse-card>
                <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
                    <h2 id="stock-warehouse-title" class="text-[15px] font-bold">{{ __('crm.settings.stock.title') }}</h2>
                    <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('crm.settings.stock.intro') }}</p>
                </div>
                <div class="px-4 py-4 sm:px-4.5">
                    @if ($warehouses->isEmpty())
                        <p class="rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-stock-no-warehouses>{{ __('crm.settings.stock.no_warehouses') }}</p>
                    @endif
                    <label for="stock-warehouse" @class(['mb-1 block text-sm font-semibold sm:text-[12.5px]', 'mt-3' => $warehouses->isEmpty()])>{{ __('crm.settings.stock.label') }}</label>
                    <select id="stock-warehouse" wire:model="warehouseId"
                            aria-describedby="stock-warehouse-hint{{ $errors->has('warehouseId') ? ' stock-warehouse-error' : '' }}" @if ($errors->has('warehouseId')) aria-invalid="true" @endif
                            class="min-h-11 w-full cursor-pointer rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:w-64 sm:text-[13px]" data-stock-warehouse-select>
                        <option value="">{{ __('crm.settings.stock.none') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->code }} · {{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                    <p id="stock-warehouse-hint" class="mt-1 text-[12.5px] text-ink-soft">{{ __('crm.settings.stock.hint') }}</p>
                    @error('warehouseId') <p id="stock-warehouse-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p> @enderror
                    @if ($isStale)
                        <p class="mt-2 rounded-lg bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg" data-stock-stale>{{ __('crm.settings.stock.stale') }}</p>
                    @endif
                </div>
            </section>

            <div>
                <button type="submit" wire:loading.attr="disabled" class="min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:opacity-60 sm:min-h-9 sm:text-[13px]" data-action="save">{{ __('crm.settings.save') }}</button>
            </div>
        </form>
    </div>
</div>
