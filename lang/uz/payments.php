<?php

/*
| Toʻlovlar (S11 B qism): faqat 1C dan; roʻyxat, toʻlov sahifasi, taqsimlash.
*/

return [

    'negative' => 'manfiy',

    'direction' => [
        'incoming' => 'Kirim',
        'outgoing' => 'Chiqim',
    ],

    'list' => [
        'title' => 'Toʻlovlar',
        'search' => 'Raqam, 1C raqami, bank hujjati, toʻlovchi, STIR, maqsad, hisob-faktura',
        'all' => 'Hammasi',
        'direction' => 'Yoʻnalish',
        'all_directions' => 'Hammasi',
        'empty_title' => '1C dan hali toʻlov kelmagan',
        'empty_hint' => 'Toʻlovlar har 30 daqiqada 1C dan olinadi.',
        'to_sync' => '1C sinxronlashni ochish',
        'queue_empty' => 'Navbat boʻsh: barcha toʻlovlar taqsimlangan',
    ],

    'filters' => [
        'queue' => 'Navbat',
        'unallocated' => 'Taqsimlanmagan',
        'unknown' => 'Nomaʼlum toʻlovchi',
        'review' => 'Tekshirish kerak',
        'unlinked' => 'Bogʻlanmagan chiqim',
        'investor' => 'Investor toʻlovimi?',
    ],

    'columns' => [
        'number' => 'Raqam',
        'date' => 'Sana',
        'payer' => 'Toʻlovchi',
        'amount' => 'Summa',
        'unallocated' => 'Taqsimlanmagan',
        'status' => 'Holat',
        'flags' => 'Belgilar',
    ],

    'fields' => [
        'direction' => 'Yoʻnalish',
        'purpose' => 'Toʻlov maqsadi',
        'reference' => 'Toʻlov topshiriqnomasi',
        'amount' => 'Summa',
        'allocated' => 'Taqsimlangan',
        'unallocated' => 'Taqsimlanmagan',
        'unallocated_here' => 'Bu toʻlovdan taqsimlanmagan',
        'company_credit' => 'Kompaniya qoldigʻi',
    ],

    'sections' => [
        'details' => '1C maʼlumotlari',
        'amounts' => 'Summalar',
    ],

    'alerts' => [
        'unknown' => 'Toʻlovchi CRMda topilmadi: :name, STIR :tax_id. Har bir sinxronlashda qayta tekshiriladi (oxirgi: :time).',
        'search_stir' => 'Mijozlarda STIR boʻyicha qidirish',
        'create_company' => 'Shu STIR bilan kompaniya yaratish',
        'cancelled' => '1C da bekor qilingan: taqsimotlar olib tashlandi, hisob-fakturalar oldingi holatiga qaytdi. Boshqa hech narsa avtomatik bekor qilinmaydi.',
        'amount_changed' => '1C da summa oʻzgardi: sigʻishi uchun eng yangi taqsimotlar olib tashlandi. Tarixni koʻring.',
        'payer_changed' => 'Toʻlovchi 1C da oʻzgardi: barcha taqsimotlar olib tashlandi.',
        'other_company' => 'Toʻlovda boshqa kompaniyaning hisob-fakturasi koʻrsatilgan: hech narsa taqsimlanmadi. Toʻlovchini 1C da tuzating yoki qoʻlda taqsimlang.',
        'negative' => 'Kompaniya qoldigʻi manfiy: taqsimotlarni olib tashlang yoki 1C da hal qiling.',
        'foreign' => ':currency toʻlov: UZS hisob-fakturalarga taqsimlanmaydi va qoldiqqa kirmaydi. 1C da hal qiling.',
        'outgoing_refund' => 'Chiqim toʻlovi · :number qaytarishni yopdi.',
        'outgoing_unlinked' => 'Qaytarishga bogʻlanmagan chiqim: kredit qoldigʻiga taʼsir qilmaydi.',
    ],

    'allocations' => [
        'title' => 'Taqsimotlar',
        'none' => 'Hali hech narsa taqsimlanmagan.',
        'show_removed' => 'Olib tashlanganlarni koʻrsatish',
        'removed_by' => ':name olib tashladi: :reason',
        'menu' => 'Taqsimot amallari',
    ],

    'allocate' => [
        'title' => 'Taqsimlash',
        'subtitle' => 'ochiq hisob-fakturalar, eng eski muddat birinchi',
        'due' => 'muddat :date',
        'amount_label' => 'Taqsimlash summasi, :number',
        'fill' => 'Qoldiqni toʻldirish',
        'oldest_first' => 'Eng eski muddatdan',
        'footer' => 'Taqsimlanadi :amount / :of soʻm',
        'action' => 'Taqsimlash…',
        'fully' => 'Bu toʻlov toʻliq taqsimlangan.',
        'held' => 'Bu pulni kompaniyaning qaytarishi band qilgan: taqsimlanadigan narsa qolmadi.',
        'no_open' => 'Kompaniyada taqsimlanadigan taqdim etilgan hisob-faktura yoʻq.',
        'confirm_title' => ':number taqsimlansinmi?',
        'confirm_body' => 'Har bir hisob-fakturaning yangi toʻlangan summasi va holati:',
        'confirm' => 'Taqsimlash',
        'new_state' => ':paid / :total → :status',
        'left' => 'Taqsimlanmay qoladi',
        'changed' => 'Toʻlov yoki hisob-faktura oʻzgardi: yangi raqamlarni tekshiring.',
        'flash' => 'Toʻlov taqsimlandi.',
        'refused' => [
            'outgoing' => 'Chiqim toʻlovlari hisob-fakturalarga taqsimlanmaydi.',
            'unknown' => 'Toʻlovchi aniqlanguncha taqsimlab boʻlmaydi.',
            'pending' => '1C da hali oʻtkazilmagan: tasdiqlangach taqsimlash mumkin.',
            'cancelled' => '1C da bekor qilingan: taqsimlab boʻlmaydi.',
            'foreign' => 'Xorijiy valyutadagi toʻlov taqsimlanmaydi.',
            'investment' => 'Bu toʻlov investitsiya hissasi: hisob-fakturalarga taqsimlanmaydi.',
            'investor_payment' => '“Investor toʻlovimi?” belgisi bor: avval hissa sifatida bogʻlang yoki koʻrib chiqilgan deb belgilang.',
        ],
        'errors' => [
            'nothing' => 'Kamida bitta hisob-faktura uchun summa kiriting.',
            'invalid' => 'Butun summani soʻmda, minus belgisiz kiriting.',
            'row_over' => 'Qoldiqdan koʻp (:amount)',
            'fix_rows' => 'Qizil bilan belgilangan summalarni tuzating.',
            'over_payment' => 'Toʻlovda buncha qolmagan: :amount soʻm.',
            'over_invoice' => ':number da faqat :amount soʻm qoldi.',
            'other_company' => 'Faqat toʻlovchi kompaniyaning hisob-fakturalari toʻlanadi.',
            'not_open' => ':number endi toʻlov uchun ochiq emas.',
            'already_removed' => 'Bu taqsimot allaqachon olib tashlangan.',
        ],
    ],

    'remove' => [
        'action' => 'Taqsimotni olib tashlash…',
        'title' => ':number taqsimoti olib tashlansinmi?',
        'body' => 'Hisob-faktura holati qayta hisoblanadi, pul kompaniya qoldigʻiga qaytadi. Qator tarixda qoladi.',
        'confirm' => 'Olib tashlash',
        'flash' => 'Taqsimot olib tashlandi.',
    ],

    'removed' => [
        'cancelled' => 'Toʻlov 1C da bekor qilindi',
        'amount_changed' => 'Summa 1C da kamaytirildi',
        'payer_changed' => 'Toʻlovchi 1C da oʻzgardi',
    ],

    'review' => [
        'action' => 'Koʻrib chiqildi',
        'title' => 'Koʻrib chiqildi deb belgilansinmi?',
        'body' => '«:flag» belgisi navbatdan chiqadi. Bu tarixga yoziladi.',
        'flash' => 'Koʻrib chiqildi deb belgilandi.',
        'nothing' => 'Koʻrib chiqiladigan narsa yoʻq.',
    ],

    'errors' => [
        'gone' => 'Bu toʻlov endi mavjud emas.',
        'unknown_status' => 'Nomaʼlum toʻlov holati ":status"',
    ],

];
