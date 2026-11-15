@props(['icon' => 'products', 'title' => null, 'hint' => null])

<div {{ $attributes->merge(['class' => 'flex flex-col items-center justify-center px-5 py-12 text-center text-ink-soft']) }}>
    <x-crm.icon :name="$icon" :size="40" class="mb-2.5 opacity-35" stroke-width="1.5" />
    <div class="mb-1 text-sm font-semibold text-ink">{{ $title ?? __('crm.empty.title') }}</div>
    <div class="max-w-xs text-[13px]">{{ $hint ?? __('crm.empty.hint') }}</div>
</div>
