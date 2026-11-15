{{--
    role=alert error summary of the Website editors (S6): each message links to its field; a field in another language
    tab switches the Alpine `tab` first. Field ids are {idPrefix}-{error key with dots as hyphens}.
--}}
@if ($errors->any())
    <div class="mt-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-error-summary>
        <p class="font-semibold">{{ __('cms.fix_errors') }}</p>
        <ul class="mt-1 list-disc pl-5">
            @foreach ($errors->getMessages() as $key => $messages)
                @php($fieldId = $idPrefix.'-'.str_replace('.', '-', $key))
                <li wire:key="summary-{{ $key }}">
                    <a href="#{{ $fieldId }}" class="underline"
                       x-on:click.prevent="@if (isset($errorTabs[$key])) tab = '{{ $errorTabs[$key] }}'; @endif $nextTick(() => document.getElementById('{{ $fieldId }}')?.focus())">{{ $messages[0] }}</a>
                </li>
            @endforeach
        </ul>
    </div>
@endif
