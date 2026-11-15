{{-- One action in x-crm.row-menu. danger = red text (e.g. Detach…). Every other attribute goes on the button. --}}
@props(['danger' => false])

<button type="button" role="menuitem" tabindex="-1"
        {{ $attributes->class(['flex min-h-11 w-full cursor-pointer items-center px-3 text-left text-[15px] hover:bg-muted-bg focus:bg-muted-bg focus:outline-none sm:min-h-9 sm:text-[13px]', 'text-red-600' => $danger]) }}>
    {{ $slot }}
</button>
