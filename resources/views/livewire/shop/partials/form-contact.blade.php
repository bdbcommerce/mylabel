{{-- Name + phone of a shop lead form (S5). $prefix; optional $autofocus (the modal's first field). --}}
<div class="grid-2">
    @include('livewire.shop.partials.form-field', ['field' => 'name', 'label' => __('shop.request_page.name'), 'attrs' => 'autocomplete="name" maxlength="120"', 'autofocus' => $autofocus ?? false])
    @include('livewire.shop.partials.form-field', ['field' => 'phone', 'type' => 'tel', 'label' => __('shop.request_page.phone'), 'hint' => __('forms.phone_hint'), 'attrs' => 'autocomplete="tel" inputmode="tel" maxlength="20" placeholder="+998 90 123 45 67"'])
</div>
