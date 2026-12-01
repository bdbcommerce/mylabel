{{--
    Tender files (spec screen 8, D32): the browser sends picked files one at a time ($wire.$upload, then
    storeUploadedFile()), so each gets its own progress and its own error row; the good ones are saved, error rows stay
    until dismissed (kept by Alpine, wire:ignore), and a polite live region sums up the batch. 20 / 20 → the button is
    disabled with "Fayl chegarasi: 20 ta". Download for everyone who opens the tender (TenderFileController); delete by
    editors while open, on a final tender by an admin with a reason.
--}}
@php($S = \App\Enums\TenderStatus::class)
@php($D = \App\Livewire\Crm\Tenders\TenderDialogs::class)
@php($V = \App\Services\Tenders\TenderView::class)
@php($canUpload = $editor && ! $tender->isFinal())
@php($canDeleteFinal = $tender->isFinal() && auth()->user()->can('deleteFinalFile', $tender))
@php($full = $this->files->count() >= $maxFiles)
@php($extension = fn ($file) => strtoupper(mb_substr((string) pathinfo((string) $file->original_name, PATHINFO_EXTENSION), 0, 4)) ?: 'FILE')
<section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="tender-files-title" data-files-card
         x-data="{
             max: {{ $maxFiles }},
             maxBytes: {{ $maxKb * 1024 }},
             rows: [],
             busy: false,
             summary: '',
             dragging: false,
             texts: {{ \Illuminate\Support\Js::from([
                 'tooMany' => __('tenders_ui.files.too_many', ['left' => '__LEFT__']),
                 'tooBig' => __('tenders.errors.file_size', ['mb' => (int) round($maxKb / 1024)]),
                 'failed' => __('tenders_ui.files.failed'),
                 'summary' => __('tenders_ui.files.summary', ['ok' => '__OK__', 'failed' => '__FAILED__']),
                 'summaryOk' => __('tenders_ui.files.summary_ok', ['ok' => '__OK__']),
                 'uploading' => __('tenders_ui.files.uploading', ['pct' => '__PCT__']),
             ]) }},
             saved() { return Number(this.$root.dataset.count); },
             size(bytes) { return bytes >= 1048576 ? (Math.round(bytes / 104857.6) / 10).toString().replace('.', ',') + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB'; },
             pick(list) {
                 const files = [...list];
                 if (! files.length || this.busy) { return; }
                 this.clearErrors();
                 const left = Math.max(0, this.max - this.saved());
                 const queue = [];
                 files.forEach((file, index) => {
                     const row = { key: Date.now() + '-' + index, name: file.name, size: this.size(file.size), pct: 0, error: '', uploading: false };
                     if (index >= left) { row.error = this.texts.tooMany.replace('__LEFT__', left); }
                     else if (file.size > this.maxBytes) { row.error = this.size(file.size) + ' — ' + this.texts.tooBig; }
                     else { row.uploading = true; queue.push([row, file]); }
                     this.rows.push(row);
                 });
                 this.run(queue, files.length);
             },
             async run(queue, total) {
                 this.busy = true;
                 let ok = 0;
                 for (const [row, file] of queue) {
                     const target = this.rows.find((item) => item.key === row.key);
                     if (! target || target.stopped) { this.rows = this.rows.filter((item) => item.key !== row.key); continue; }
                     const error = await new Promise((resolve) => {
                         $wire.$upload('newFile', file,
                             () => $wire.storeUploadedFile().then((message) => resolve(message || null), () => resolve(this.texts.failed)),
                             () => resolve(this.texts.failed),
                             (event) => { if (target) { target.pct = event.detail.progress; } },
                             () => resolve(this.texts.failed));
                     });
                     if (target) {
                         target.uploading = false;
                         if (target.stopped) { this.rows = this.rows.filter((item) => item.key !== row.key); } else if (error) { target.error = error; } else { this.rows = this.rows.filter((item) => item.key !== row.key); ok++; }
                     }
                 }
                 this.busy = false;
                 const failed = this.rows.filter((item) => item.error).length;
                 this.summary = failed > 0 ? this.texts.summary.replace('__OK__', ok).replace('__FAILED__', failed) : this.texts.summaryOk.replace('__OK__', ok);
                 $wire.filesUploaded(ok);
                 this.$refs.input && (this.$refs.input.value = '');
             },
             stop() { this.rows.forEach((item) => { if (item.uploading) { item.stopped = true; } }); $wire.$cancelUpload('newFile'); },
             {{-- QA nit: old error rows go on the next upload or any tender command (tender-files-reset). --}}
             clearErrors() { this.rows = this.rows.filter((item) => ! item.error); this.summary = ''; },
             dismiss(key) { this.rows = this.rows.filter((item) => item.key !== key); },
         }"
         x-on:tender-files-reset.window="clearErrors()"
         data-count="{{ $this->files->count() }}">
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
        <h2 id="tender-files-title" class="text-[15px] font-bold">{{ __('tenders_ui.files.title') }}</h2>
        <span class="text-[12.5px] text-ink-soft tabular-nums" data-files-count>{{ $this->files->count() }} / {{ $maxFiles }}</span>
        @if ($canUpload)
            <div class="ml-auto flex flex-col items-end">
                <input type="file" multiple x-ref="input" class="sr-only" id="tender-file-input" tabindex="-1" aria-hidden="true"
                       accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.zip" x-on:change="pick($event.target.files)" data-files-input>
                @if ($full)
                    <button type="button" aria-disabled="true" aria-describedby="tender-files-full" data-action="upload-file"
                            class="inline-flex min-h-11 cursor-not-allowed items-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold opacity-60 sm:min-h-8 sm:text-[13px]">{{ __('tenders_ui.files.upload') }}</button>
                    <span id="tender-files-full" class="mt-1 text-[12px] text-ink-soft">{{ __('tenders_ui.files.limit', ['max' => $maxFiles]) }}</span>
                @else
                    <button type="button" x-on:click="$refs.input.click()" x-bind:disabled="busy" data-action="upload-file"
                            class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-60 sm:min-h-8 sm:text-[13px]">
                        <span class="sm:hidden">{{ __('tenders_ui.files.upload_short') }}</span><span class="max-sm:hidden">{{ __('tenders_ui.files.upload') }}</span>
                    </button>
                @endif
            </div>
        @endif
    </div>

    <p class="sr-only" role="status" aria-live="polite" x-text="summary" data-files-live></p>

    @if ($canUpload && ! $full)
        <div class="hidden px-4 pt-3 sm:block sm:px-4.5">
            <div x-on:dragover.prevent="dragging = true" x-on:dragleave.prevent="dragging = false" x-on:drop.prevent="dragging = false; pick($event.dataTransfer.files)"
                 x-bind:class="dragging ? 'border-primary bg-primary-light' : 'border-line bg-canvas'"
                 class="rounded-[11px] border-2 border-dashed px-4 py-4 text-center text-[13px] text-ink-soft" data-dropzone>
                <p class="font-semibold text-ink">{{ __('tenders_ui.files.dropzone') }}</p>
                <p class="mt-0.5">{{ __('tenders_ui.files.types') }}</p>
            </div>
        </div>
    @endif

    <div wire:ignore>
        <template x-if="rows.some((row) => row.error)">
            <p class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] font-semibold text-bad-fg sm:mx-4.5" role="alert"
               x-text="{{ \Illuminate\Support\Js::from(__('tenders_ui.files.some_failed')) }}" data-files-failed></p>
        </template>
        <ul class="divide-y divide-line" x-show="rows.length" x-cloak>
            <template x-for="row in rows" :key="row.key">
                <li class="flex items-center gap-3 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" :data-upload-row="row.error ? 'error' : 'uploading'">
                    <span class="flex size-9 flex-none items-center justify-center rounded-lg text-[11px] font-bold" :class="row.error ? 'bg-bad-bg text-bad-fg' : 'bg-muted-bg text-ink-soft'" aria-hidden="true" x-text="row.error ? '!' : '…'"></span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold" x-text="row.name" :title="row.name"></p>
                        <p x-show="row.error" class="text-bad-fg" x-text="row.error"></p>
                        <template x-if="! row.error">
                            <div>
                                <p class="text-ink-soft"><span x-text="row.size"></span> · <span x-text="texts.uploading.replace('__PCT__', row.pct)"></span></p>
                                <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-muted-bg"><div class="h-full bg-primary transition-all" :style="'width:' + row.pct + '%'"></div></div>
                            </div>
                        </template>
                    </div>
                    <template x-if="row.uploading">
                        <button type="button" x-on:click="stop()" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-2 text-[13px] font-semibold text-ink-soft hover:bg-muted-bg sm:min-h-8">{{ __('tenders_ui.files.stop') }}</button>
                    </template>
                    <template x-if="row.error">
                        <button type="button" x-on:click="dismiss(row.key)" class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-8"
                                :aria-label="{{ \Illuminate\Support\Js::from(__('tenders_ui.files.dismiss', ['name' => '__NAME__'])) }}.replace('__NAME__', row.name)"><x-crm.icon name="close" :size="15" /></button>
                    </template>
                </li>
            </template>
        </ul>
    </div>

    @if ($this->files->isEmpty())
        <p class="px-4 py-4 text-[13px] text-ink-soft sm:px-4.5" data-files-empty>{{ __('tenders_ui.files.empty') }}</p>
    @else
        <ul class="divide-y divide-line" x-data="{ all: false }" data-files-list>
            @foreach ($this->files as $file)
                <li wire:key="tender-file-{{ $file->id }}" class="flex items-center gap-3 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" @if ($loop->index >= 5) x-show="all" x-cloak @endif data-file-row="{{ $file->id }}">
                    <span class="flex size-9 flex-none items-center justify-center rounded-lg bg-primary-light text-[10.5px] font-bold text-primary-dark" aria-hidden="true">{{ $extension($file) }}</span>
                    <div class="min-w-0 flex-1">
                        <a href="{{ route('crm.tenders.files.show', [$tender, $file]) }}" class="block truncate font-semibold hover:text-primary hover:underline" title="{{ $file->original_name }}" data-guard-skip download>{{ $file->original_name }}</a>
                        <p class="text-ink-soft">{{ $V::fileSize((int) $file->size) }} · <span class="max-sm:hidden">{{ $file->uploader?->name ?? '—' }} · </span>{{ $V::moment($file->created_at, ! $file->created_at?->isCurrentYear()) }}</p>
                    </div>
                    <a href="{{ route('crm.tenders.files.show', [$tender, $file]) }}" download class="hidden min-h-8 items-center rounded-[9px] px-2 text-[13px] font-semibold text-primary hover:bg-muted-bg sm:inline-flex">{{ __('tenders_ui.files.download') }}</a>
                    @if (($canUpload) || $canDeleteFinal)
                        <x-crm.row-menu :label="__('tenders_ui.files.actions', ['name' => $file->original_name])">
                            <x-crm.row-menu-item x-on:click="window.location.assign({{ \Illuminate\Support\Js::from(route('crm.tenders.files.show', [$tender, $file])) }})">{{ __('tenders_ui.files.download') }}</x-crm.row-menu-item>
                            <x-crm.row-menu-item danger x-on:click="{{ $D::deleteFile($tender, $file) }}" data-action="delete-file">{{ __('tenders_ui.files.delete') }}</x-crm.row-menu-item>
                        </x-crm.row-menu>
                    @else
                        <a href="{{ route('crm.tenders.files.show', [$tender, $file]) }}" download class="inline-flex size-11 items-center justify-center rounded-[9px] border border-line text-ink-soft sm:hidden" aria-label="{{ __('tenders_ui.files.download') }}: {{ $file->original_name }}"><x-crm.icon name="download" :size="16" /></a>
                    @endif
                </li>
            @endforeach
            @if ($this->files->count() > 5)
                <li class="px-4 py-2 text-center sm:px-4.5" x-show="! all">
                    <button type="button" x-on:click="all = true" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-3 text-[13px] font-semibold text-primary hover:bg-muted-bg sm:min-h-8">{{ __('tenders_ui.files.show_more', ['n' => $this->files->count() - 5]) }}</button>
                </li>
            @endif
        </ul>
    @endif

    @if ($tender->isFinal())
        <p class="border-t border-line px-4 py-3 text-[12.5px] text-ink-soft sm:px-4.5" data-files-final>{{ __('tenders_ui.files.final_ro') }}</p>
    @endif
</section>
