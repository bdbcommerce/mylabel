{{--
    New offer steps (user, 2026-10-20): ① Offer header — ② Lines. $step = 1 | 2. On step 2, step 1 shows ✓ as done
    and is not a link: after creating, the header is edited in the panel, never by going back.
--}}
<ol aria-label="{{ __('crm.offer_editor.steps_label') }}" class="mb-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm font-semibold sm:text-[13px]" data-stepper>
    <li class="flex items-center gap-2" @if ($step === 1) aria-current="step" @endif>
        @if ($step === 2)
            <span class="flex size-6 flex-none items-center justify-center rounded-full bg-ok-bg text-ok-fg" aria-hidden="true"><x-crm.icon name="check" :size="13" /></span>
            <span class="text-ink-soft">{{ __('crm.offer_editor.step_header') }}<span class="sr-only"> {{ __('crm.offer_editor.step_done') }}</span></span>
        @else
            <span class="flex size-6 flex-none items-center justify-center rounded-full bg-primary text-xs text-white" aria-hidden="true">1</span>
            <span>{{ __('crm.offer_editor.step_header') }}</span>
        @endif
    </li>
    <li class="h-px w-6 flex-none bg-line sm:w-10" aria-hidden="true"></li>
    <li class="flex items-center gap-2" @if ($step === 2) aria-current="step" @endif>
        <span @class(['flex size-6 flex-none items-center justify-center rounded-full text-xs', 'bg-primary text-white' => $step === 2, 'border border-line bg-white text-ink-soft' => $step !== 2]) aria-hidden="true">2</span>
        <span @class(['text-ink-soft' => $step !== 2])>{{ __('crm.offer_editor.step_lines') }}@if ($step === 1)<span class="sr-only"> {{ __('crm.offer_editor.step_later') }}</span>@endif</span>
    </li>
</ol>
