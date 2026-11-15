<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ isset($title) ? $title.' — ' : '' }}{{ __('crm.brand') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-canvas font-sans text-ink antialiased">
    <div class="flex min-h-dvh flex-col items-center justify-center pt-[max(2rem,env(safe-area-inset-top))] pr-[max(1rem,env(safe-area-inset-right))] pb-[max(2rem,env(safe-area-inset-bottom))] pl-[max(1rem,env(safe-area-inset-left))] sm:py-10">
        <div class="mb-6 flex w-full max-w-sm flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2.5 text-[15px] font-bold">
                <span class="flex size-[30px] items-center justify-center rounded-[9px] bg-linear-135 from-primary to-violet-500 text-sm font-extrabold text-white">RC</span>
                <span>{{ __('crm.brand') }}</span>
            </div>
            <x-crm.lang-toggle />
        </div>

        {{ $slot }}
    </div>
</body>
</html>
