{{-- Service center (App\Livewire\Shop\ServicePage; mockup section 9): hero, what we do, how a repair goes, and the
     repair request form (#repair-form) beside the contact cards. Errors: linked summary that takes focus; after
     sending, the thank-you box takes focus. --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@php($prefix = 'rp')
<div x-data
     x-on:shop-form-errors.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-errors')?.focus())"
     x-on:shop-form-sent.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-done')?.focus())">
    <section class="dark hero-dark" aria-labelledby="shop-service-title">
        <div class="wrap">
            <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
                <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
                <span aria-hidden="true">/</span><span aria-current="page">{{ __('shop.nav.service') }}</span>
            </nav>
            <div class="eyebrow">{{ __('shop.nav.service') }}</div>
            <h1 id="shop-service-title" tabindex="-1">{{ __('forms.service.title') }}</h1>
            <p class="lead">{{ __('forms.service.lead') }}</p>
            <div class="hero-btns">
                <a class="btn btn-primary btn-lg" href="#repair-form">{{ __('forms.service.to_form') }}</a>
                <a class="btn btn-on-dark btn-lg" href="tel:+{{ $storefront->phoneDigits() }}"><x-shop.icon name="phone" />{{ $storefront->phoneDisplay() }}</a>
            </div>
        </div>
    </section>

    <section class="section on-bg" aria-labelledby="shop-service-what">
        <div class="wrap">
            <h2 id="shop-service-what" class="sr-only">{{ __('forms.service.what') }}</h2>
            <div class="svc-big">
                @foreach (['repair' => 'tools', 'head' => 'lprinter', 'setup' => 'link'] as $key => $icon)
                    <div class="item">
                        <span class="ic-wrap"><x-shop.icon :name="$icon" /></span>
                        <h3 class="text-xl">{{ __("forms.service.cards.{$key}.title") }}</h3>
                        <ul>
                            @foreach (__("forms.service.cards.{$key}.points") as $point)
                                <li>{{ $point }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            <h2 class="mt-10">{{ __('forms.service.flow_title') }}</h2>
            <ol class="flow">
                @foreach (__('forms.service.flow') as $index => $step)
                    <li><span class="n" aria-hidden="true">{{ $index + 1 }}</span><div><strong>{{ $step['title'] }}</strong><span>{{ $step['text'] }}</span></div></li>
                @endforeach
            </ol>
        </div>
    </section>

    <section class="section on-bg pt-0" id="repair-form" aria-labelledby="shop-repair-title">
        <div class="wrap two-col">
            <div class="form-card" data-shop-repair-form>
                <h2 id="shop-repair-title">{{ __('forms.service.form_title') }}</h2>
                @if ($sent)
                    <div class="success-box" id="{{ $prefix }}-done" tabindex="-1" data-shop-form-done>
                        <div class="tick"><x-shop.icon name="check" /></div>
                        <h3>{{ __('forms.service.done_title') }}</h3>
                        <p>{{ __('forms.service.done_text') }}</p>
                        <a class="btn btn-secondary" href="{{ route('shop.home') }}">{{ __('shop.sent_page.home') }}</a>
                    </div>
                @else
                    <form wire:submit="submit" novalidate>
                        @include('livewire.shop.partials.form-errors', ['fields' => ['device_model', 'serial', 'fault', 'name', 'phone', 'consent']])
                        <div class="grid-2">
                            @include('livewire.shop.partials.form-field', ['field' => 'device_model', 'label' => __('forms.service.device_model'), 'attrs' => 'maxlength="120" placeholder="'.e(__('forms.service.device_model_placeholder')).'"'])
                            @include('livewire.shop.partials.form-field', ['field' => 'serial', 'label' => __('forms.service.serial'), 'optional' => true, 'hint' => __('forms.service.serial_hint'), 'attrs' => 'maxlength="60" autocapitalize="characters" autocomplete="off"'])
                        </div>
                        @include('livewire.shop.partials.form-field', ['field' => 'fault', 'type' => 'textarea', 'label' => __('forms.service.fault'), 'hint' => __('forms.service.fault_hint'), 'attrs' => 'maxlength="2000"'])
                        @include('livewire.shop.partials.form-contact')
                        @include('livewire.shop.partials.form-consent')
                        <div class="mt-4">@include('livewire.shop.partials.form-submit', ['label' => __('forms.service.submit')])</div>
                    </form>
                @endif
            </div>
            <div class="side-info">
                <div class="info-card"><h3>{{ __('forms.service.warranty_title') }}</h3><p>{{ __('forms.service.warranty_text') }}</p></div>
                <div class="info-card">
                    <h3>{{ __('forms.service.contact_title') }}</h3>
                    <p>@if ($storefront->company()->get('address')){{ $storefront->company()->get('address') }}<br>@endif{{ __('shop.hours') }}</p>
                    <a class="btn btn-ghost" href="tel:+{{ $storefront->phoneDigits() }}"><x-shop.icon name="phone" />{{ $storefront->phoneDisplay() }}</a>
                </div>
            </div>
        </div>
    </section>
</div>
