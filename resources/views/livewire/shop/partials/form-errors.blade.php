{{-- Linked error summary of a shop lead form (S5, as Request details): role=alert, takes focus on "shop-form-errors"
     (the form's x-data), each message links to its field. $prefix: the form's id prefix; $fields: field names that have
     an input "{prefix}-{field}"; optional $aliases: error key => that field name (the label widget's inputs). --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@if ($errors->any())
    <div class="err-summary" id="{{ $prefix }}-errors" role="alert" tabindex="-1" aria-labelledby="{{ $prefix }}-errors-title" data-shop-form-errors>
        <h2 id="{{ $prefix }}-errors-title">{{ __('shop.request_page.errors_title') }}</h2>
        <ul>
            @foreach ($errors->getMessages() as $field => $messages)
                @php($anchor = $aliases[$field] ?? $field)
                @if (in_array($anchor, $fields, true))
                    <li><a href="#{{ $prefix }}-{{ $anchor }}">{{ $messages[0] }}</a></li>
                @elseif ($field === 'throttle')
                    <li><span>{{ $messages[0] }}</span> <a href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a></li>
                @elseif ($field === 'quote_list')
                    <li><a href="{{ route('shop.quote') }}">{{ $messages[0] }}</a></li>
                @else
                    <li><span>{{ $messages[0] }}</span></li>
                @endif
            @endforeach
        </ul>
    </div>
@endif
