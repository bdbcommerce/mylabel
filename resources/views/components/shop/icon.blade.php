@props(['name', 'class' => 'ic'])
{{-- A symbol of x-shop.icon-sprite; decorative (the action next to it always has a text label). --}}
<svg {{ $attributes->merge(['class' => $class]) }} aria-hidden="true" focusable="false"><use href="#i-{{ $name }}"/></svg>
