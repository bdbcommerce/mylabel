{{-- Export of a closed KPI month (S15a spec screen 7, K18). Previews show the first 5 rows of each file. --}}
@php($fmt = \App\Services\Kpi\KpiScreens::class)
@php($label = $month !== '' ? $fmt::monthLabel($month) : '')
<div>
    <div class="mb-4">
        <nav class="text-[13px] text-ink-soft" aria-label="{{ __('kpi_ui.team.breadcrumb') }}"><a href="{{ route('crm.kpi.team', $month !== '' ? ['month' => $month] : []) }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.kpi') }} · {{ __('kpi_ui.sections.team') }}</a> ›</nav>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('kpi_ui.export.title') }}@if ($label) · {{ $label }}@endif</h1>
    </div>

    @include('livewire.crm.kpi.partials.sections', ['current' => 'export'])

    @if ($closedMonths !== [])
        <div class="mb-4 flex flex-wrap items-center gap-2">
            <label for="kpi-export-month" class="text-[13px] font-semibold text-ink-soft">{{ __('kpi_ui.picker.month') }}</label>
            <select id="kpi-export-month" wire:model.live="month" class="min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base font-semibold sm:min-h-9 sm:text-[13px]">
                @unless (in_array($month, $closedMonths, true))<option value="{{ $month }}">{{ $label ?: '—' }}</option>@endunless
                @foreach ($closedMonths as $period)
                    <option value="{{ $period }}" wire:key="export-month-{{ $period }}">{{ $fmt::monthLabel($period) }}</option>
                @endforeach
            </select>
        </div>
    @endif

    @if (! $closed)
        <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-[13px] text-warn-fg" role="status" data-export-refused>
            <b>{{ __('kpi_ui.export.closed_only') }}</b>
            @if ($label) {{ __('kpi_ui.export.open_month', ['month' => $label]) }} @endif
            <a href="{{ route('crm.kpi.close') }}" class="font-semibold underline">{{ __('kpi_ui.sections.close') }}</a>
        </div>
    @else
        <div class="@container">
            <div class="grid gap-4 @[56rem]:grid-cols-[minmax(0,1fr)_360px] @[56rem]:items-start">
                <div class="flex min-w-0 flex-col gap-4">
                    @foreach (['summary' => $summary, 'entries' => $entries] as $file => $rows)
                        <section class="min-w-0 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="kpi-export-{{ $file }}" data-export-file="{{ $file }}">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-3">
                                <h2 id="kpi-export-{{ $file }}" class="text-[16px] font-bold">{{ __("kpi_ui.export.{$file}") }}</h2>
                                <span class="text-[12.5px] text-ink-soft">{{ __("kpi_ui.export.{$file}_sub") }} · {{ trans_choice('kpi_ui.export.rows', max(0, count($rows) - 1), ['n' => max(0, count($rows) - 1)]) }}</span>
                                <a href="{{ route('crm.kpi.export.download', ['month' => $month, 'file' => $file]) }}" class="inline-flex min-h-11 w-full items-center justify-center rounded-[9px] bg-primary px-4 text-[14px] font-semibold text-white hover:bg-primary-dark sm:ml-auto sm:min-h-9 sm:w-auto sm:text-[13px]" data-export-download="{{ $file }}">{{ __('kpi_ui.export.download') }}</a>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full border-collapse text-[12.5px]">
                                    <caption class="sr-only">{{ __('kpi_ui.export.preview_caption', ['file' => __("kpi_ui.export.{$file}")]) }}</caption>
                                    @if ($rows !== [])
                                        <thead><tr>@foreach ($rows[0] as $heading)<th scope="col" class="border-b border-line px-3 py-2 text-left font-semibold whitespace-nowrap text-ink-soft">{{ $heading }}</th>@endforeach</tr></thead>
                                        <tbody>
                                            @foreach (array_slice($rows, 1, 5) as $index => $row)
                                                <tr class="border-b border-line last:border-b-0" wire:key="export-{{ $file }}-{{ $index }}">@foreach ($row as $cell)<td class="px-3 py-2 whitespace-nowrap">{{ $cell }}</td>@endforeach</tr>
                                            @endforeach
                                        </tbody>
                                    @endif
                                </table>
                            </div>
                        </section>
                    @endforeach
                </div>
                <aside class="rounded-[14px] border border-line bg-white" aria-labelledby="kpi-export-about">
                    <h2 id="kpi-export-about" class="border-b border-line px-4 py-3 text-[16px] font-bold">{{ __('kpi_ui.export.about') }}</h2>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 px-4 py-4 text-[13px]">
                        <dt class="text-ink-soft">{{ __('kpi_ui.picker.month') }}</dt><dd><b>{{ $label }}</b> · {{ __('kpi_ui.export.closed_on', ['date' => $record->closed_at->timezone(config('app.timezone'))->format('d.m.Y')]) }}</dd>
                        <dt class="text-ink-soft">{{ __('kpi_ui.export.format') }}</dt><dd>{{ __('kpi_ui.export.format_value') }}</dd>
                        <dt class="text-ink-soft">{{ __('kpi_ui.export.files') }}</dt><dd class="font-mono text-[12px] break-all">{{ \App\Http\Controllers\Crm\KpiExportController::filename($month, 'summary') }}<br>{{ \App\Http\Controllers\Crm\KpiExportController::filename($month, 'entries') }}</dd>
                        <dt class="text-ink-soft">{{ __('kpi_ui.export.language') }}</dt><dd>{{ config('crm.locale_names.'.app()->getLocale()) }}</dd>
                        <dt class="text-ink-soft">{{ __('kpi_ui.export.last') }}</dt><dd data-export-last>@if ($last){{ $last->created_at->timezone(config('app.timezone'))->format('d.m.Y H:i') }} · {{ $last->user?->name ?? '—' }}@else{{ __('kpi_ui.export.never') }}@endif</dd>
                    </dl>
                    <p class="mx-4 mb-4 rounded-[11px] bg-muted-bg px-3 py-2 text-[12.5px] text-ink-soft">{{ __('kpi_ui.export.bonus_note') }}</p>
                </aside>
            </div>
        </div>
    @endif
</div>
