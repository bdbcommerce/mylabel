{{-- A category's icon (shop sprite), name in the viewer's language, slug and missing translations. --}}
{{-- uz is never missing: `name` is the uz name (the CRM form keeps them equal). --}}
@php($missing = collect($locales)->reject(fn (string $locale): bool => $locale === 'uz' || filled($category->name_translations[$locale] ?? null))->values())
<div @class(['flex min-w-0 items-center gap-3', 'pl-6 sm:pl-8' => $isChild])>
    @if ($isChild)
        <span class="-ml-5 flex-none text-ink-soft sm:-ml-6" aria-hidden="true">↳</span>
    @endif
    <span @class(['flex size-9 flex-none items-center justify-center rounded-lg', 'bg-primary-light text-primary-dark' => $category->icon, 'bg-muted-bg text-ink-soft' => ! $category->icon]) data-icon="{{ $category->icon }}">
        @if ($category->icon)
            <x-shop.icon :name="$category->icon" class="size-5 fill-none stroke-current stroke-[1.8] [stroke-linecap:round] [stroke-linejoin:round]" />
        @else
            <span aria-hidden="true">–</span>
        @endif
    </span>
    <span class="min-w-0">
        <span @class(['block break-words', 'font-semibold' => ! $isChild, 'font-medium' => $isChild]) data-name>{{ $category->displayName() }}</span>
        <span class="block font-mono text-xs break-all text-ink-soft">{{ $category->slug }}</span>
        @if ($missing->isNotEmpty())
            <span class="mt-0.5 inline-block" data-missing-translations="{{ $missing->implode(',') }}">
                <x-crm.badge tone="warn">{{ __('categories.list.missing_translation', ['locales' => $missing->map(fn ($locale) => strtoupper($locale))->implode(', ')]) }}</x-crm.badge>
            </span>
        @endif
    </span>
</div>
