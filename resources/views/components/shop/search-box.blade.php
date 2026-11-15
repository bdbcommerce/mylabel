@props([
    'id',
    'models' => false,
    'action' => null,
    'name' => 'q',
    'value' => null,
    'label' => __('shop.search'),
    'placeholder' => __('shop.search_placeholder'),
    'button' => null,
    'describedby' => null,
])
{{-- Search box with suggestions (Alpine shopSearch, resources/js/shop.js): an ARIA 1.2 combobox. From 3 characters it
     asks shop.search.suggest (debounced) and lists models, categories and products; ↑/↓ move, Enter opens the
     highlighted suggestion (or submits the form: the results page), Esc closes. Without JavaScript it is a plain GET
     form. models: suggest printer models only (the consumables finder), the item opens the finder. --}}
@php
    $listId = $id.'-list';
    $value ??= (\App\Services\Shop\ShopLocale::baseName(request()->route()?->getName()) === 'shop.search' && is_string(request()->query('q'))) ? request()->query('q') : '';
    $config = [
        'url' => route('shop.search.suggest'),
        'models' => (bool) $models,
        'min' => \App\Services\Search\SearchTerm::MIN_LENGTH,
        'listId' => $listId,
        'types' => ['model' => __('shop.search_page.model_hint'), 'category' => __('shop.search_page.category_hint')],
        // Plural forms by CLDR category with a :count placeholder (shop.js pluralLabel, Intl.PluralRules).
        'countLabels' => __('shop.search_page.suggestions_count'),
    ];
@endphp
<div {{ $attributes->class(['search-box', 'search-box-models' => $models]) }} x-data="shopSearch(@js($config))" @click.outside="close()" @focusout="onFocusOut($event)">
    <form class="search" role="search" action="{{ $action ?? route('shop.search') }}" method="get" @submit="onSubmit($event)">
        <label for="{{ $id }}" class="sr-only">{{ $label }}</label>
        <input id="{{ $id }}" type="search" name="{{ $name }}" value="{{ $value }}" placeholder="{{ $placeholder }}" autocomplete="off" maxlength="100"
               role="combobox" aria-autocomplete="list" aria-expanded="false" :aria-expanded="isOpen() ? 'true' : 'false'" aria-controls="{{ $listId }}"
               :aria-activedescendant="activeId()" @if ($describedby) aria-describedby="{{ $describedby }}" @endif
               x-ref="input" @input="onInput()" @keydown="onKeydown($event)" @focus="onFocus()">
        @if ($button)
            <button type="submit" class="btn btn-primary search-submit">{{ $button }}</button>
        @else
            <button type="submit" aria-label="{{ __('shop.search') }}"><x-shop.icon name="search" /></button>
        @endif
    </form>
    <div class="suggest" x-show="isOpen()" x-cloak>
        <ul id="{{ $listId }}" role="listbox" aria-label="{{ __('shop.search_page.suggestions') }}">
            <template x-for="(item, index) in items" :key="index + item.url">
                <li role="option" :id="optionId(index)" :aria-selected="index === active ? 'true' : 'false'" :class="index === active && 'is-active'"
                    @mousedown.prevent="go(index)" @mousemove="active = index">
                    <span class="sg-label" x-text="item.label"></span>
                    <span class="sg-detail" x-text="item.detail"></span>
                </li>
            </template>
        </ul>
    </div>
    <span class="sr-only" aria-live="polite" x-text="status"></span>
</div>
