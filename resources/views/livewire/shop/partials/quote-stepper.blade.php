{{-- Quote flow steps (mockup .stepper): 1 List → 2 Details → 3 Sent. $step = the current one (aria-current="step");
     earlier steps show a tick and say "done" to screen readers. --}}
<ol class="stepper" aria-label="{{ __('shop.quote_flow.steps') }}">
    @foreach (['list', 'details', 'sent'] as $index => $name)
        @php($number = $index + 1)
        <li @class(['done' => $number < $step]) @if ($number === $step) aria-current="step" @endif>
            @if ($number < $step)
                <span class="n" aria-hidden="true">✓</span>{{ __("shop.quote_flow.{$name}") }}<span class="sr-only"> ({{ __('shop.quote_flow.done') }})</span>
            @else
                <span class="n" aria-hidden="true">{{ $number }}</span>{{ __("shop.quote_flow.{$name}") }}
            @endif
        </li>
    @endforeach
</ol>
