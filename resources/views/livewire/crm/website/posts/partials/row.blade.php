@php
    $statusKey = $post->displayStatus();
    $title = $post->displayTitle();
    $states = $post->languageStates();
    $published = $post->published_at
        ? ($statusKey === 'scheduled' ? $post->published_at->translatedFormat('j M Y, H:i') : $post->published_at->translatedFormat('j M Y'))
        : '—';
    $updated = $post->updated_at?->translatedFormat('j M Y').($post->updater ? ' · '.$post->updater->name : '');
@endphp
@if ($layout === 'card')
    <li wire:key="post-card-{{ $post->id }}" class="flex gap-3 px-3 py-3 sm:px-4.5" data-post="{{ $post->id }}">
        <span class="h-12 w-[4.25rem] flex-none overflow-hidden rounded-lg border border-line bg-muted-bg">
            @if ($post->coverUrl())<img src="{{ $post->coverUrl() }}" alt="" class="size-full object-cover" loading="lazy">@endif
        </span>
        <div class="min-w-0 flex-1">
            <a href="{{ route('crm.website.posts.edit', $post) }}" class="inline-flex min-h-11 items-center text-[15px] font-semibold break-words text-primary hover:underline sm:min-h-0 sm:text-sm">{{ $title }}</a>
            <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[12.5px] text-ink-soft">
                <x-crm.badge :tone="\App\Enums\PostStatus::displayTone($statusKey)">{{ \App\Enums\PostStatus::displayLabel($statusKey) }}</x-crm.badge>
                <span>{{ $post->type->label() }}</span>
                <span>· {{ $published }}</span>
            </div>
            <x-crm.lang-chips class="mt-1.5" :states="$states" />
        </div>
    </li>
@else
    <tr wire:key="post-row-{{ $post->id }}" class="border-b border-line last:border-b-0 hover:bg-canvas" data-post="{{ $post->id }}">
        <td class="px-3 py-2.5">
            <div class="flex items-center gap-3">
                <span class="h-10 w-14 flex-none overflow-hidden rounded-md border border-line bg-muted-bg">
                    @if ($post->coverUrl())<img src="{{ $post->coverUrl() }}" alt="" class="size-full object-cover" loading="lazy">@endif
                </span>
                <span class="min-w-0">
                    <a href="{{ route('crm.website.posts.edit', $post) }}" class="block font-semibold break-words text-primary hover:underline">{{ $title }}</a>
                    <span class="block font-mono text-xs text-ink-soft">{{ $post->slug }}</span>
                </span>
            </div>
        </td>
        <td class="px-3 py-2.5 whitespace-nowrap">{{ $post->type->label() }}</td>
        <td class="px-3 py-2.5"><x-crm.lang-chips :states="$states" /></td>
        <td class="px-3 py-2.5"><x-crm.badge :tone="\App\Enums\PostStatus::displayTone($statusKey)">{{ \App\Enums\PostStatus::displayLabel($statusKey) }}</x-crm.badge></td>
        <td class="px-3 py-2.5 whitespace-nowrap tabular-nums">{{ $published }}</td>
        <td class="px-3 py-2.5 text-ink-soft">{{ $updated }}</td>
    </tr>
@endif
