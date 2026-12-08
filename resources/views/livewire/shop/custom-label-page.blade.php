{{-- Custom label printing (App\Livewire\Shop\CustomLabelPage; mockup section 9b): the label widget (variant "form",
     its fields copied to this component) + quantity, company, comment and the contact fields. Errors: linked summary
     that takes focus (size errors link to the widget's fields and show inline there; the widget is re-created with the
     server's messages); after sending, the thank-you box takes focus. --}}
@php
    $prefix = 'cl';
    $widgetFields = ['roll_width' => 'roll', 'label_height' => 'height', 'columns' => 'columns', 'core' => 'core'];
    $serverErrors = collect($widgetFields)->filter(fn ($key, $field) => $errors->has($field))->mapWithKeys(fn ($key, $field) => [$key => $errors->first($field)])->all();
    $number = fn (string $value): ?float => is_numeric($normalized = str_replace(',', '.', trim($value))) ? (float) $normalized : null;
@endphp
<div class="wrap pb-14" x-data
     x-on:shop-form-errors.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-errors')?.focus())"
     x-on:shop-form-sent.window="$event.detail.form === '{{ $prefix }}' && $nextTick(() => document.getElementById('{{ $prefix }}-done')?.focus())">
    <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
        <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
        <span aria-hidden="true">/</span><span aria-current="page">{{ __('forms.custom.crumb') }}</span>
    </nav>
    <div class="page-head">
        <h1 id="shop-custom-title" tabindex="-1">{{ __('forms.custom.title') }}</h1>
        <p class="muted max-w-[760px]">{{ __('forms.custom.lead') }}</p>
    </div>

    <div class="two-col">
        <div class="form-card" data-shop-custom-form>
            <h2>{{ __('forms.custom.form_title') }}</h2>
            @if ($sent)
                <div class="success-box" id="{{ $prefix }}-done" tabindex="-1" data-shop-form-done>
                    <div class="tick"><x-shop.icon name="check" /></div>
                    <h3>{{ __('forms.custom.done_title') }}</h3>
                    <p>{{ __('forms.custom.done_text') }}</p>
                    <a class="btn btn-secondary" href="{{ route('shop.home') }}">{{ __('shop.sent_page.home') }}</a>
                </div>
            @else
                <form wire:submit="submit" novalidate>
                    @include('livewire.shop.partials.form-errors', ['fields' => ['roll', 'height', 'columns', 'core', 'material', 'quantity', 'company', 'comment', 'name', 'phone', 'consent'], 'aliases' => $widgetFields])
                    <fieldset class="q-fieldset">
                        <legend class="legend">{{ __('forms.custom.size') }}</legend>
                        <div wire:key="cl-widget-{{ md5(json_encode($serverErrors)) }}">
                            <x-shop.label-widget variant="form" :id="$prefix" :cores="$cores" :server-errors="$serverErrors"
                                                 :values="['roll' => $number($roll_width), 'height' => $number($label_height), 'columns' => max(1, (int) $columns), 'core' => $number($core), 'material' => $material]" />
                        </div>
                    </fieldset>
                    <div class="grid-2">
                        @include('livewire.shop.partials.form-field', ['field' => 'quantity', 'label' => __('forms.custom.quantity'), 'optional' => true, 'hint' => __('forms.custom.quantity_hint'), 'attrs' => 'maxlength="60" inputmode="numeric" placeholder="10 000"'])
                        @include('livewire.shop.partials.form-field', ['field' => 'company', 'label' => __('shop.request_page.company_name'), 'optional' => true, 'attrs' => 'autocomplete="organization" maxlength="255"'])
                    </div>
                    @include('livewire.shop.partials.form-field', ['field' => 'comment', 'type' => 'textarea', 'label' => __('forms.custom.comment'), 'optional' => true, 'hint' => __('forms.custom.comment_hint'), 'attrs' => 'maxlength="2000"'])
                    @include('livewire.shop.partials.form-contact')
                    @include('livewire.shop.partials.form-consent')
                    <div class="mt-4">@include('livewire.shop.partials.form-submit', ['label' => __('forms.custom.submit')])</div>
                </form>
            @endif
        </div>
        <div class="side-info">
            <div class="info-card">
                <h3>{{ __('forms.custom.how_title') }}</h3>
                <ol>
                    @foreach (__('forms.custom.how') as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ol>
            </div>
            <div class="info-card">
                <h3>{{ __('forms.custom.stock_title') }}</h3>
                <p>{{ __('forms.custom.stock_text') }}</p>
                <a class="link-ui" href="{{ route('shop.find.labels') }}">{{ __('shop.label_widget.find') }}</a>
            </div>
        </div>
    </div>
</div>
