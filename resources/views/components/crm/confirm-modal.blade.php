{{--
    The one confirmation dialog of the CRM (user, 2026-10-18: no browser confirm()/alert()). One instance lives in
    layouts/crm.blade.php; anything opens it through the Alpine store:

        $store.confirm.ask({
            title, body,                 // question naming the object; one or two plain sentences
            confirm, busy,               // the verb ("Reject offer") and its busy form ("Rejecting…")
            cancel,                      // optional label of the cancel button ("Keep editing"; default "Cancel")
            tone: 'primary' | 'danger',
            reason: null | 'required' | 'optional', reasonLabel,   // adds a textarea
            summary: [[label, value], …],                          // counts / totals
            warningTitle, warnings: [string, …],                   // an amber box (e.g. short lines); never blocks
            options: [{ value, label, hint, badge }], optionsLabel, choice,   // a radio list (e.g. the recipient)
            selects: [{ name, label, hint, value, fillsReason, options: [{ value, label, fill }] }],   // dropdowns → input.selects[name];
                                                                   // fillsReason: picking an option puts its fill in the reason
                                                                   // field unless staff edited it
            reasonValue, reasonError,                             // the reason field's starting text; its "required" message
            tick: { label, error },                               // a required tick → input.ticked
            preview: { label, text, fromReason, button },         // the message the person will get (fromReason: the reason field)
            inputs: [{ name, label, value, type, hint, required, requiredError, maxlength, inputmode, showFor }],   // text / date / time
                                                                   // fields → input.inputs[name] (S14: recipient, date…); showFor: shown
                                                                   // (and required) only while that option is the choice
            selects[].required, selects[].requiredError            // a select that must not stay on its empty ('') option
            selects[].options[].disabled                           // an option shown but not pickable (its label says why)
            focusConfirm,                                          // a result dialog: focus the confirm button (no field)
            focusChoice,                                           // open with focus on the picked radio (the first required field)
            checks: [{ value, label }], checksLabel, checked,       // boxes (checked = ticked at start) → input.checks (ticked values)
            note,                                                  // a quiet line under the options
            action: ({ reason, choice, selects, checks }) => $wire.method(…),
            onCancel: () => …,                                     // e.g. put a select back
        })

    The action's promise decides what happens: a string = an error shown in the dialog (it stays open), false = stay
    open, anything else = close. The confirm button is busy (aria-busy, both buttons disabled) while it runs.
    Esc, the overlay, ✕ and Cancel cancel. Focus opens on the field, else on Cancel; it is trapped, the page is
    inert and does not scroll, and focus returns to the trigger. Below 640px it is a bottom sheet. It stacks above
    the document drawer and the quick view; Esc closes only the dialog. x-crm.panel-action builds the call.
--}}
<div x-data x-cloak x-show="$store.confirm.open" class="crm-confirm fixed inset-0 z-[80] flex items-end justify-center sm:items-center sm:p-4"
     x-on:keydown.escape.stop.prevent="$store.confirm.cancel()"
     x-on:keydown.escape.window="if ($store.confirm.open) { $event.stopImmediatePropagation(); $store.confirm.cancel(); }" data-confirm-modal>
    <div class="absolute inset-0 bg-ink/45" x-on:click="$store.confirm.cancel()" aria-hidden="true"></div>

    <form class="relative flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl sm:max-w-[460px] sm:rounded-2xl"
          role="dialog" aria-modal="true" aria-labelledby="crm-confirm-title" aria-describedby="crm-confirm-body"
          x-trap.inert.noscroll.noautofocus.noreturn="$store.confirm.open" x-on:submit.prevent="$store.confirm.confirm()" novalidate>
        <div class="flex items-start gap-2 px-5 pt-4">
            <h2 id="crm-confirm-title" class="min-w-0 flex-1 pt-1.5 text-[17px] leading-snug font-bold break-words" x-text="$store.confirm.title"></h2>
            <button type="button" x-on:click="$store.confirm.cancel()" :disabled="$store.confirm.busy"
                    class="-mr-2 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-9"
                    aria-label="{{ __('crm.confirm.close') }}">
                <x-crm.icon name="close" :size="18" />
            </button>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto px-5 pt-2 pb-4 text-sm sm:text-[13.5px]">
            <p id="crm-confirm-body" class="text-ink-soft" x-show="$store.confirm.body" x-text="$store.confirm.body"></p>

            <template x-if="$store.confirm.summary.length">
                <dl class="mt-3 grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 rounded-[11px] bg-canvas px-3.5 py-3">
                    <template x-for="(row, index) in $store.confirm.summary" :key="index">
                        <div class="contents">
                            <dt class="text-ink-soft" x-text="row[0]"></dt>
                            <dd class="text-right font-semibold tabular-nums" x-text="row[1]"></dd>
                        </div>
                    </template>
                </dl>
            </template>

            <template x-if="$store.confirm.warnings.length || $store.confirm.warningTitle">
                <div class="mt-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3.5 py-3 text-warn-fg" data-confirm-warnings>
                    <p class="font-semibold" x-show="$store.confirm.warningTitle" x-text="$store.confirm.warningTitle"></p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5" x-show="$store.confirm.warnings.length">
                        <template x-for="(warning, index) in $store.confirm.warnings" :key="index">
                            <li x-text="warning"></li>
                        </template>
                    </ul>
                </div>
            </template>

            <template x-if="$store.confirm.options">
                <fieldset class="mt-3">
                    <legend class="mb-1.5 text-sm font-semibold sm:text-[13px]" x-text="$store.confirm.optionsLabel"></legend>
                    <div class="flex flex-col gap-1.5">
                        <template x-for="option in $store.confirm.options" :key="option.value">
                            <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                <input type="radio" name="crm-confirm-choice" class="mt-1 accent-primary" :value="option.value" x-model="$store.confirm.choice"
                                       :data-confirm-field="$store.confirm.focusChoice && String(option.value) === String($store.confirm.choice) ? '' : null">
                                <span class="min-w-0 flex-1">
                                    <span class="flex flex-wrap items-center gap-1.5 font-semibold">
                                        <span x-text="option.label"></span>
                                        <template x-if="option.badge"><span class="rounded-full bg-muted-bg px-2 py-px text-[11px] font-bold text-muted-fg" x-text="option.badge"></span></template>
                                    </span>
                                    <span class="block text-[12.5px] text-ink-soft" x-show="option.hint" x-text="option.hint"></span>
                                </span>
                            </label>
                        </template>
                    </div>
                </fieldset>
            </template>

            <template x-for="(select, index) in $store.confirm.selects" :key="select.name">
                <div class="mt-3">
                    <label :for="'crm-confirm-select-' + index" class="mb-1 block text-sm font-semibold sm:text-[13px]"><span x-text="select.label"></span><span x-show="select.required" aria-hidden="true"> *</span></label>
                    <select :id="'crm-confirm-select-' + index" x-model="select.value" :data-confirm-select="select.name" x-on:change="select.error = ''; $store.confirm.selectChanged(select)"
                            :aria-required="select.required ? 'true' : null" :aria-invalid="select.error ? 'true' : null" :aria-describedby="'crm-confirm-select-error-' + index"
                            class="min-h-11 w-full cursor-pointer rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-10 sm:text-[13px]">
                        <template x-for="option in select.options" :key="option.value">
                            <option :value="option.value" x-text="option.label" :selected="option.value === select.value" :disabled="option.disabled ?? false"></option>
                        </template>
                    </select>
                    <p class="mt-1 text-[12.5px] text-ink-soft" x-show="select.hint" x-text="select.hint"></p>
                    <p :id="'crm-confirm-select-error-' + index" class="mt-1 text-[12.5px] font-semibold text-bad-fg" x-show="select.error" x-text="select.error" role="alert"></p>
                </div>
            </template>

            <template x-for="(field, index) in $store.confirm.inputs" :key="field.name">
                <div class="mt-3" x-show="$store.confirm.inputShown(field)">
                    <label :for="'crm-confirm-input-' + index" class="mb-1 block text-sm font-semibold sm:text-[13px]"><span x-text="field.label"></span><span x-show="field.required" aria-hidden="true"> *</span></label>
                    <input :id="'crm-confirm-input-' + index" :type="field.type ?? 'text'" x-model="field.value" :data-confirm-input="field.name" :maxlength="field.maxlength ?? 255"
                           :aria-invalid="field.error ? 'true' : null" :aria-describedby="'crm-confirm-input-error-' + index" :inputmode="field.inputmode ?? null"
                           :aria-required="field.required ? 'true' : null" x-on:input="field.error = ''"
                           :data-confirm-field="field.required && ! field.showFor && index === 0 && ! $store.confirm.focusChoice ? '' : null"
                           class="min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-10 sm:text-[13px]">
                    <p class="mt-1 text-[12.5px] text-ink-soft" x-show="field.hint" x-text="field.hint"></p>
                    <p :id="'crm-confirm-input-error-' + index" class="mt-1 text-[12.5px] font-semibold text-bad-fg" x-show="field.error" x-text="field.error" role="alert"></p>
                </div>
            </template>

            <template x-if="$store.confirm.checks">
                <fieldset class="mt-3">
                    <legend class="mb-1.5 text-sm font-semibold sm:text-[13px]" x-text="$store.confirm.checksLabel"></legend>
                    <div class="flex flex-col gap-1.5">
                        <template x-for="check in $store.confirm.checks" :key="check.value">
                            <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-[11px] border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                <input type="checkbox" class="size-4 accent-primary" :value="check.value" x-model="$store.confirm.checked" data-confirm-check>
                                <span class="font-semibold" x-text="check.label"></span>
                            </label>
                        </template>
                    </div>
                </fieldset>
            </template>

            <p class="mt-3 text-[12.5px] text-ink-soft" x-show="$store.confirm.note" x-text="$store.confirm.note"></p>

            <template x-if="$store.confirm.reason">
                <div class="mt-3">
                    <label for="crm-confirm-reason" class="mb-1 block text-sm font-semibold sm:text-[13px]" x-text="$store.confirm.reasonLabel"></label>
                    <textarea id="crm-confirm-reason" rows="3" maxlength="1000" x-model="$store.confirm.reasonValue" data-confirm-field
                              :aria-invalid="$store.confirm.fieldError ? 'true' : null" aria-describedby="crm-confirm-reason-error"
                              class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:text-[13px]"></textarea>
                    <p id="crm-confirm-reason-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" x-show="$store.confirm.fieldError" x-text="$store.confirm.fieldError" role="alert"></p>
                </div>
            </template>

            <template x-if="$store.confirm.tick">
                <div class="mt-3">
                    <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-warn-fg has-[:checked]:border-primary has-[:checked]:bg-primary-light has-[:checked]:text-ink">
                        <input type="checkbox" class="mt-0.5 size-4 accent-primary" x-model="$store.confirm.ticked" data-confirm-tick
                               :aria-invalid="$store.confirm.tickError ? 'true' : null" aria-describedby="crm-confirm-tick-error">
                        <span class="font-semibold" x-text="$store.confirm.tick.label"></span>
                    </label>
                    <p id="crm-confirm-tick-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg" x-show="$store.confirm.tickError" x-text="$store.confirm.tickError" role="alert"></p>
                </div>
            </template>

            <template x-if="$store.confirm.preview">
                <div class="mt-3" data-confirm-preview>
                    <div class="mb-1 text-[12.5px] font-semibold text-ink-soft" x-text="$store.confirm.preview.label"></div>
                    <div class="rounded-[11px] border-l-4 border-primary bg-canvas px-3 py-2 text-sm break-words whitespace-pre-line sm:text-[13px]"
                         x-text="$store.confirm.preview.fromReason ? ($store.confirm.reasonValue.trim() || '—') : $store.confirm.preview.text"></div>
                    <template x-if="$store.confirm.preview.button">
                        <div class="mt-1 rounded-lg border border-line bg-white px-3 py-1.5 text-center text-[13px] font-semibold text-primary" x-text="$store.confirm.preview.button"></div>
                    </template>
                </div>
            </template>

            <p class="mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-bad-fg" x-show="$store.confirm.error" x-text="$store.confirm.error" role="alert" tabindex="-1" data-confirm-error></p>
        </div>

        <div class="grid grid-cols-1 gap-2 border-t border-line px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:flex sm:justify-end">
            <button type="button" x-on:click="$store.confirm.cancel()" :disabled="$store.confirm.busy" data-confirm-cancel
                    class="order-2 min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-60 sm:order-1 sm:min-h-10 sm:text-[13px]">
                <span x-text="$store.confirm.cancelLabel">{{ __('crm.confirm.cancel') }}</span>
            </button>
            <button type="submit" :disabled="$store.confirm.busy" :aria-busy="$store.confirm.busy ? 'true' : null"
                    :class="$store.confirm.tone === 'danger' ? 'bg-red-600 hover:bg-red-700' : 'bg-primary hover:bg-primary-dark'"
                    class="order-1 min-h-11 cursor-pointer rounded-[9px] px-4 text-[15px] font-semibold text-white disabled:opacity-70 sm:order-2 sm:min-h-10 sm:text-[13px]"
                    x-text="$store.confirm.busy ? $store.confirm.busyLabel : $store.confirm.confirmLabel"></button>
        </div>
    </form>
</div>

<script>
    document.addEventListener('alpine:init', () => {
        Alpine.store('confirm', {
            open: false,
            title: '',
            body: '',
            confirmLabel: '',
            busyLabel: '',
            cancelLabel: @js(__('crm.confirm.cancel')),
            tone: 'primary',
            reason: null,
            reasonLabel: '',
            reasonValue: '',
            summary: [],
            warningTitle: '',
            warnings: [],
            options: null,
            selects: [],
            inputs: [],
            checks: null,
            checksLabel: '',
            checked: [],
            tick: null,
            ticked: false,
            tickError: '',
            preview: null,
            lastFill: '',
            reasonError: '',
            optionsLabel: '',
            choice: null,
            focusChoice: false,
            note: '',
            error: '',
            fieldError: '',
            busy: false,
            trigger: null,
            triggerAction: null,
            action: null,
            onCancel: null,

            ask(config) {
                this.title = config.title ?? '';
                this.body = config.body ?? '';
                this.confirmLabel = config.confirm ?? @js(__('crm.confirm.confirm'));
                this.busyLabel = config.busy ?? @js(__('crm.confirm.working'));
                this.cancelLabel = config.cancel ?? @js(__('crm.confirm.cancel'));
                this.tone = config.tone ?? 'primary';
                this.reason = config.reason ?? null;
                this.reasonLabel = config.reasonLabel ?? @js(__('crm.confirm.reason'));
                this.reasonValue = config.reasonValue ?? '';
                this.reasonError = config.reasonError ?? '';
                this.lastFill = this.reasonValue;
                this.summary = config.summary ?? [];
                this.warningTitle = config.warningTitle ?? '';
                this.warnings = config.warnings ?? [];
                this.options = config.options && config.options.length ? config.options : null;
                this.optionsLabel = config.optionsLabel ?? '';
                this.choice = config.choice ?? (this.options ? this.options[0].value : null);
                this.focusChoice = !! (config.focusChoice && this.options);
                this.selects = (config.selects ?? []).map((select) => Object.assign({}, select, { value: select.value ?? (select.options[0]?.value ?? ''), error: '' }));
                this.inputs = (config.inputs ?? []).map((field) => Object.assign({}, field, { value: field.value ?? '', error: '' }));
                this.checks = config.checks && config.checks.length ? config.checks : null;
                this.checksLabel = config.checksLabel ?? '';
                this.checked = config.checked ?? [];
                this.tick = config.tick ?? null;
                this.ticked = false;
                this.tickError = '';
                this.preview = config.preview ?? null;
                this.note = config.note ?? '';
                this.error = '';
                this.fieldError = '';
                this.busy = false;
                this.action = config.action ?? null;
                this.onCancel = config.onCancel ?? null;
                {{-- The trigger is passed in when the button may have lost focus before ask() (disabled while a
                     Livewire call ran first, e.g. Accept's preview); its data-action finds it again after a re-render. --}}
                const trigger = config.trigger ?? document.activeElement;
                this.trigger = trigger && trigger !== document.body ? trigger : null;
                this.triggerAction = this.trigger?.dataset?.action ?? null;
                this.open = true;
                {{-- The trap doesn't autofocus (it would pick ✕): the field, else Cancel / "Keep editing". Opened from
                     inside another trap (document drawer, quick view) that trap pulls focus back until ours is active,
                     so keep trying until focus is really inside. The outer quick view's .inert hid this dialog from
                     screen readers (aria-hidden on its siblings): undo that for the dialog. --}}
                const modal = document.querySelector('[data-confirm-modal]');
                modal?.removeAttribute('aria-hidden');
                {{-- focusConfirm: a result dialog whose next step is the confirm button (S15 "Won · Open order"). --}}
                const focusConfirm = !! config.focusConfirm;
                this.focusWhenAllowed(() => this.open ? (modal?.querySelector('[data-confirm-field]') ?? (focusConfirm ? modal?.querySelector('button[type=submit]') : null) ?? modal?.querySelector('[data-confirm-cancel]')) : null);
            },

            cancel() {
                if (this.busy) { return; }
                const onCancel = this.onCancel;
                this.close();
                if (onCancel) { onCancel(); }
            },

            close() {
                this.open = false;
                const trigger = this.trigger;
                const triggerAction = this.triggerAction;
                this.trigger = null;
                this.triggerAction = null;
                {{-- Two frames: Alpine hides the dialog and Livewire may still be morphing; a trigger replaced by the
                     morph is found again by its data-action. A disabled one gets focus once it is enabled again. --}}
                {{-- An outer trap that resumes may move focus to its own first element; keep returning to the trigger
                     (re-found if a morph replaced it, waited for while it is still disabled) until it holds. --}}
                this.focusWhenAllowed(() => {
                    if (this.open) { return null; }
                    let target = trigger && document.contains(trigger) ? trigger : null;
                    if (! target && triggerAction) {
                        target = [...document.querySelectorAll('[data-action]')].find((element) => element.dataset.action === triggerAction && element.offsetParent !== null) ?? null;
                    }
                    return target && ! target.disabled ? target : null;
                }, 5000);
            },

            inputShown(field) {
                return ! field.showFor || String(this.choice) === String(field.showFor);
            },

            {{-- A dropdown with fillsReason puts the picked option's text in the reason field, unless staff edited it. --}}
            selectChanged(select) {
                if (! select.fillsReason) { return; }
                const fill = select.options.find((option) => option.value === select.value)?.fill ?? '';
                if (this.reasonValue.trim() === '' || this.reasonValue === this.lastFill) {
                    this.reasonValue = fill;
                }
                this.lastFill = fill;
            },

            {{-- Focus resolve()'s element and check it stayed there, retrying for up to maxWait ms: focus traps
                 (ours activates 15 ms after opening, the outer one resumes on close) can take focus back. --}}
            focusWhenAllowed(resolve, maxWait = 800) {
                const started = Date.now();
                let held = 0;
                const attempt = () => {
                    const target = resolve();
                    if (target) {
                        if (document.activeElement !== target) { target.focus({ preventScroll: true }); held = 0; }
                        else { held++; }
                        if (held >= 3) { return; }
                    }
                    if (Date.now() - started < maxWait) { setTimeout(attempt, 25); }
                };
                requestAnimationFrame(attempt);
            },

            async confirm() {
                if (this.busy) { return; }
                this.error = '';
                this.fieldError = '';
                this.tickError = '';
                if (this.reason === 'required' && this.reasonValue.trim() === '') {
                    this.fieldError = this.reasonError || @js(__('crm.confirm.reason_required'));
                    document.getElementById('crm-confirm-reason')?.focus();
                    return;
                }
                const emptySelect = this.selects.find((select) => select.required && String(select.value ?? '') === '');
                this.selects.forEach((select) => { select.error = ''; });
                if (emptySelect) {
                    emptySelect.error = emptySelect.requiredError ?? @js(__('crm.confirm.choice_required'));
                    document.querySelector('[data-confirm-select="' + emptySelect.name + '"]')?.focus();
                    return;
                }
                const missing = this.inputs.find((field) => field.required && this.inputShown(field) && String(field.value).trim() === '');
                this.inputs.forEach((field) => { field.error = ''; });
                if (missing) {
                    missing.error = missing.requiredError ?? @js(__('crm.confirm.field_required'));
                    document.querySelector('[data-confirm-input="' + missing.name + '"]')?.focus();
                    return;
                }
                if (this.tick && ! this.ticked) {
                    this.tickError = this.tick.error ?? @js(__('crm.confirm.tick_required'));
                    document.querySelector('[data-confirm-tick]')?.focus();
                    return;
                }
                this.busy = true;
                try {
                    const result = this.action ? await this.action({ reason: this.reasonValue.trim(), choice: this.choice, selects: Object.fromEntries(this.selects.map((select) => [select.name, select.value])), inputs: Object.fromEntries(this.inputs.map((field) => [field.name, String(field.value).trim()])), checks: [...this.checked], ticked: this.ticked }) : null;
                    this.busy = false;
                    if (typeof result === 'string' && result !== '') { this.error = result; return; }
                    if (result === false) { return; }
                    this.close();
                } catch (exception) {
                    this.busy = false;
                    this.error = @js(__('crm.confirm.failed'));
                }
            },
        });
    });

    {{-- Copying the customer link (the crm-copy event): x-crm.copy-toast. --}}
</script>
