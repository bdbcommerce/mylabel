{{-- Login-page language switch (UZ / RU / EN). Signed-in users set their language in My Profile. --}}
<nav {{ $attributes->merge(['class' => 'inline-flex flex-none items-center gap-0.5 rounded-[11px] border border-line bg-white p-0.5 sm:h-9 sm:rounded-[9px]']) }}
     aria-label="{{ __('crm.topbar.switch_language') }}">
    @foreach (config('crm.locales') as $locale)
        <a href="{{ route('locale', $locale) }}" lang="{{ $locale }}" title="{{ config('crm.locale_names.'.$locale) }}"
           @if (app()->getLocale() === $locale) aria-current="true" @endif
           @class([
               'inline-flex h-11 min-w-11 items-center justify-center rounded-[9px] px-3 text-sm font-bold tracking-wide sm:h-full sm:min-w-0 sm:rounded-[7px] sm:px-2.5 sm:text-[12.5px]',
               'bg-primary text-white' => app()->getLocale() === $locale,
               'text-ink-soft hover:bg-muted-bg' => app()->getLocale() !== $locale,
           ])>{{ strtoupper($locale) }}</a>
    @endforeach
</nav>
