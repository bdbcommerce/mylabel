<?php

/**
 * Uzbek (Latin) validation messages for the rules the CRM uses (plus Livewire's upload rules). Any
 * key missing here falls back to lang/en/validation.php (APP_FALLBACK_LOCALE).
 */
return [

    'accepted' => ':Attribute qabul qilinishi kerak.',
    'after' => ':Attribute maydoni :date sanasidan keyingi sana boʻlishi kerak.',
    'after_or_equal' => ':Attribute maydoni :date sanasidan oldin boʻlmasligi kerak.',
    'array' => ':Attribute maydoni roʻyxat boʻlishi kerak.',
    'before' => ':Attribute maydoni :date sanasidan oldingi sana boʻlishi kerak.',
    'between' => [
        'numeric' => ':Attribute maydoni :min va :max oraligʻida boʻlishi kerak.',
        'string' => ':Attribute maydoni :min dan :max gacha belgidan iborat boʻlishi kerak.',
    ],
    'boolean' => ':Attribute maydoni «ha» yoki «yoʻq» boʻlishi kerak.',
    'confirmed' => ':Attribute maydoni tasdiqlash bilan mos kelmadi.',
    'date' => ':Attribute maydonida toʻgʻri sana boʻlishi kerak.',
    'decimal' => ':Attribute maydonida verguldan keyin :decimal ta raqam boʻlishi kerak.',
    'digits' => ':Attribute maydoni :digits ta raqamdan iborat boʻlishi kerak.',
    'digits_between' => ':Attribute maydoni :min dan :max gacha raqamdan iborat boʻlishi kerak.',
    'distinct' => ':Attribute maydonida takrorlangan qiymat bor.',
    'email' => ':Attribute maydonida toʻgʻri elektron pochta manzili boʻlishi kerak.',
    'enum' => 'Tanlangan :attribute qiymati notoʻgʻri.',
    'exists' => 'Tanlangan :attribute qiymati notoʻgʻri.',
    'file' => ':Attribute fayl boʻlishi kerak.',
    'gt' => [
        'numeric' => ':Attribute maydoni :value dan katta boʻlishi kerak.',
    ],
    'gte' => [
        'numeric' => ':Attribute maydoni kamida :value boʻlishi kerak.',
    ],
    'image' => '«:attribute» fayli rasm boʻlishi kerak.',
    'in' => 'Tanlangan :attribute qiymati notoʻgʻri.',
    'integer' => ':Attribute maydoni butun son boʻlishi kerak.',
    'lt' => [
        'numeric' => ':Attribute maydoni :value dan kichik boʻlishi kerak.',
    ],
    'lte' => [
        'numeric' => ':Attribute maydoni :value dan oshmasligi kerak.',
    ],
    'max' => [
        'array' => ':Attribute maydonida :max tadan ortiq element boʻlmasligi kerak.',
        'file' => '«:attribute» fayli :max KB dan oshmasligi kerak.',
        'numeric' => ':Attribute maydoni :max dan oshmasligi kerak.',
        'string' => ':Attribute maydoni :max belgidan oshmasligi kerak.',
    ],
    'mimes' => '«:attribute» fayli quyidagi turlardan biri boʻlishi kerak: :values.',
    'mimetypes' => '«:attribute» fayli quyidagi turlardan biri boʻlishi kerak: :values.',
    'min' => [
        'array' => ':Attribute maydonida kamida :min ta element boʻlishi kerak.',
        'file' => '«:attribute» fayli kamida :min KB boʻlishi kerak.',
        'numeric' => ':Attribute maydoni kamida :min boʻlishi kerak.',
        'string' => ':Attribute maydoni kamida :min belgidan iborat boʻlishi kerak.',
    ],
    'numeric' => ':Attribute maydoni son boʻlishi kerak.',
    'regex' => ':Attribute maydoni notoʻgʻri formatda.',
    'required' => ':Attribute maydonini toʻldirish majburiy.',
    'required_without' => ':Attribute maydonini toʻldirish majburiy.',
    'size' => [
        'array' => ':Attribute maydonida :size ta element boʻlishi kerak.',
        'file' => '«:attribute» fayli :size KB boʻlishi kerak.',
        'numeric' => ':Attribute maydoni :size ga teng boʻlishi kerak.',
        'string' => ':Attribute maydoni :size ta belgidan iborat boʻlishi kerak.',
    ],
    'string' => ':Attribute maydoni matn boʻlishi kerak.',
    'unique' => 'Bunday :attribute allaqachon mavjud.',
    'uploaded' => '«:attribute» faylini yuklab boʻlmadi. Qaytadan urinib koʻring.',
    'url' => ':Attribute maydonida toʻgʻri havola boʻlishi kerak.',

    'attributes' => [
        'code' => 'Kod',
        'email' => 'Elektron pochta',
        'locale' => 'Til',
        'logo' => 'Logotip',
        'password' => 'Parol',
        'phone' => 'Telefon',
        'previewImage' => 'Havola koʻrinishi uchun rasm',
        'signature' => 'Imzo',
        'stamp' => 'Muhr',
    ],

];
