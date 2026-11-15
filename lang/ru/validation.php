<?php

/**
 * Russian validation messages for the rules the CRM uses (plus Livewire's upload rules). Any key
 * missing here falls back to lang/en/validation.php (APP_FALLBACK_LOCALE).
 */
return [

    'accepted' => 'Необходимо принять :attribute.',
    'after' => 'Поле :attribute должно быть датой после :date.',
    'after_or_equal' => 'Поле :attribute должно быть датой не раньше :date.',
    'array' => 'Поле :attribute должно быть списком.',
    'before' => 'Поле :attribute должно быть датой до :date.',
    'between' => [
        'numeric' => 'Поле :attribute должно быть от :min до :max.',
        'string' => 'Поле :attribute должно содержать от :min до :max символов.',
    ],
    'boolean' => 'Поле :attribute должно быть «да» или «нет».',
    'confirmed' => 'Поле :attribute не совпадает с подтверждением.',
    'date' => 'Поле :attribute должно быть корректной датой.',
    'decimal' => 'Поле :attribute должно содержать :decimal знаков после запятой.',
    'digits' => 'Поле :attribute должно содержать :digits цифр.',
    'digits_between' => 'Поле :attribute должно содержать от :min до :max цифр.',
    'distinct' => 'Поле :attribute содержит повторяющееся значение.',
    'email' => 'Поле :attribute должно содержать корректный адрес эл. почты.',
    'enum' => 'Выбранное значение поля :attribute недопустимо.',
    'exists' => 'Выбранное значение поля :attribute недопустимо.',
    'file' => 'Поле :attribute должно быть файлом.',
    'gt' => [
        'numeric' => 'Поле :attribute должно быть больше :value.',
    ],
    'gte' => [
        'numeric' => 'Поле :attribute должно быть не меньше :value.',
    ],
    'image' => 'Файл «:attribute» должен быть изображением.',
    'in' => 'Выбранное значение поля :attribute недопустимо.',
    'integer' => 'Поле :attribute должно быть целым числом.',
    'lt' => [
        'numeric' => 'Поле :attribute должно быть меньше :value.',
    ],
    'lte' => [
        'numeric' => 'Поле :attribute должно быть не больше :value.',
    ],
    'max' => [
        'array' => 'Поле :attribute не должно содержать больше :max элементов.',
        'file' => 'Файл «:attribute» не должен быть больше :max КБ.',
        'numeric' => 'Поле :attribute не должно быть больше :max.',
        'string' => 'Поле :attribute не должно превышать :max символов.',
    ],
    'mimes' => 'Файл «:attribute» должен быть одного из типов: :values.',
    'mimetypes' => 'Файл «:attribute» должен быть одного из типов: :values.',
    'min' => [
        'array' => 'Поле :attribute должно содержать не меньше :min элементов.',
        'file' => 'Файл «:attribute» должен быть не меньше :min КБ.',
        'numeric' => 'Поле :attribute должно быть не меньше :min.',
        'string' => 'Поле :attribute должно содержать не меньше :min символов.',
    ],
    'numeric' => 'Поле :attribute должно быть числом.',
    'regex' => 'Поле :attribute имеет неверный формат.',
    'required' => 'Поле :attribute обязательно для заполнения.',
    'required_without' => 'Поле :attribute обязательно для заполнения.',
    'size' => [
        'array' => 'Поле :attribute должно содержать :size элементов.',
        'file' => 'Файл «:attribute» должен быть размером :size КБ.',
        'numeric' => 'Поле :attribute должно быть равно :size.',
        'string' => 'Поле :attribute должно содержать :size символов.',
    ],
    'string' => 'Поле :attribute должно быть строкой.',
    'unique' => 'Такое значение поля :attribute уже существует.',
    'uploaded' => 'Не удалось загрузить файл «:attribute». Попробуйте ещё раз.',
    'url' => 'Поле :attribute должно быть корректной ссылкой.',

    'attributes' => [
        'code' => 'Код',
        'email' => 'Эл. почта',
        'locale' => 'Язык',
        'logo' => 'Логотип',
        'password' => 'Пароль',
        'phone' => 'Телефон',
        'previewImage' => 'Картинка для превью ссылки',
        'signature' => 'Подпись',
        'stamp' => 'Печать',
    ],

];
