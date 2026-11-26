<?php

/*
| Mijozlarga hisob-fakturalar (S11 A qism): roʻyxat, hisob-faktura sahifasi, buyurtma va yetkazish panellari.
*/

return [

    'draft_label' => 'Qoralama',
    'overdue_badge' => 'Muddati oʻtgan · :days',
    'overdue_short' => 'Muddati oʻtgan',
    'bar_label' => 'Hisob-faktura qoralamasi buyruqlari',
    'notes_hint' => 'Ichki: hech qachon chop etilmaydi va 1C ga yuborilmaydi.',

    'basis' => [
        'services' => 'Xizmatlar',
        'service_ticket' => 'Servis arizasi',
    ],

    'due' => [
        'on_invoice_date' => 'Hisob-faktura kuni',
        'days' => ':count kun',
        'overdue_days' => ':count kun oʻtgan',
        'recomputed_hint' => 'Oʻzgartirmasangiz, taqdim etish kuniga qayta hisoblanadi.',
        'basis' => [
            'order' => 'Buyurtma shartlari: :days',
            'company' => 'Mijoz shartlari: :days',
            'manual' => 'Qoʻlda tanlangan sana',
        ],
    ],

    'fields' => [
        'client' => 'Mijoz',
        'tax_id' => 'STIR',
        'order' => 'Buyurtma',
        'basis' => 'Asos',
        'completed' => 'Yakunlangan: :date',
        'issued' => 'Taqdim etilgan',
        'due_date' => 'Toʻlov muddati',
        'due_short' => 'muddat :date',
        'total' => 'Jami',
        'paid' => 'Toʻlangan',
        'remaining' => 'Qoldiq',
        'cancel_reason' => 'Bekor qilish sababi',
    ],

    'sections' => [
        'details' => 'Rekvizitlar',
        'due' => 'Toʻlov muddati',
        'payment' => 'Toʻlov',
        'bank' => 'Bank rekvizitlari',
        'notes' => 'Ichki izoh',
    ],

    'payment' => [
        'none' => 'Hali toʻlov taqsimlanmagan.',
        'payment' => 'Toʻlov',
        'removed' => 'olib tashlangan',
        'credit_hint' => 'Mijozda :amount soʻm taqsimlanmagan qoldiq bor (:payment).',
    ],

    'lines' => [
        'product' => 'Mahsulot',
        'qty' => 'Miqdor',
        'price' => 'Narx (QQS bilan)',
        'vat' => 'QQS',
        'vat_short' => 'QQS :rate%',
        'amount' => 'Jami',
        'services' => 'Xizmatlar',
        'tick_label' => 'Hisob-fakturaga qoʻshish: :name',
        'tick_hint' => 'Belgilanmagan xizmatlar keyingi yetkazish hisob-fakturasiga qoʻshilishi mumkin.',
        'locked_chip' => 'Oxirgi yetkazish',
        'locked_hint' => 'Bu yetkazish buyurtmani yakunlaydi: hisob-fakturasiz qolgan xizmatlar shu yerga qoʻshiladi va olib tashlanmaydi.',
        'locked_services_invoice' => 'Xizmatlar hisob-fakturasi: hisob-fakturasiz qolgan barcha xizmat qatorlari kiradi.',
    ],

    'actions' => [
        'create' => 'Hisob-faktura yaratish',
        'remaining_services' => 'Qolgan xizmatlar uchun hisob-faktura',
        'issue' => 'Taqdim etish…',
        'issue_hint' => 'Raqam taqdim etilganda beriladi',
        'save' => 'Saqlash',
        'delete' => 'Qoralamani oʻchirish…',
        'cancel' => 'Hisob-fakturani bekor qilish…',
        'edit_draft' => 'Qoralamani tahrirlash',
        'open' => 'Ochish',
    ],

    'issue' => [
        'title' => 'Hisob-faktura taqdim etilsinmi?',
        'body' => 'Raqam beriladi va 1C ga yuboriladi. Keyin qatorlar va muddat oʻzgarmaydi.',
        'confirm' => 'Taqdim etish',
        'lines' => 'Qatorlar',
        'blocked_note' => 'Mijoz bloklangan — hisob-faktura baribir taqdim etiladi (bu yangi sotuv emas).',
        'zero_note' => 'Jami 0 soʻm — darhol «Toʻlangan» boʻladi.',
        'services_added' => 'Buyurtma yakunlandi: hisob-fakturasiz :count ta xizmat qatori qoʻshiladi.',
        'changed' => 'Hisob-faktura oʻzgardi: yangi raqamlarni tekshiring.',
        'flash' => ':number taqdim etildi',
    ],

    'delete' => [
        'title' => 'Qoralama oʻchirilsinmi?',
        'body_delivery' => ':delivery yana hisob-faktura qilinishi mumkin boʻladi.',
        'body_services' => 'Xizmat qatorlari yana hisob-faktura qilinishi mumkin boʻladi.',
        'confirm' => 'Oʻchirish',
        'flash' => 'Hisob-faktura qoralamasi oʻchirildi.',
    ],

    'cancel' => [
        'title' => ':number bekor qilinsinmi?',
        'body' => ':basis va xizmat qatorlari boʻshatiladi. Qayta hisob-faktura yangi raqam oladi.',
        'reason' => 'Sabab',
        'confirm' => 'Hisob-fakturani bekor qilish',
        'remove_hint' => 'Toʻlov sahifasida ⋮ → Taqsimotni olib tashlash.',
        'flash' => 'Hisob-faktura bekor qilindi.',
        'flash_1c' => 'Hisob-faktura bekor qilindi. 1C da qoʻlda bekor qiling.',
    ],

    'guard' => [
        'title' => 'Saqlanmagan oʻzgarishlar',
        'body' => 'Muddat, xizmatlar yoki izohdagi oʻzgarishlar saqlanmagan.',
        'confirm' => 'Oʻzgarishlarni bekor qilish',
    ],

    'flash' => [
        'created' => 'Hisob-faktura qoralamasi yaratildi.',
        'saved' => 'Qoralama saqlandi.',
    ],

    'errors' => [
        'gone' => 'Bu hisob-faktura endi mavjud emas.',
        'delivery_not_completed' => 'Yetkazish hali yakunlanmagan.',
        'nothing_accepted' => 'Hech narsa qabul qilinmagan — hisob-faktura kerak emas.',
        'delivery_billed' => ':delivery allaqachon :number da.',
        'services_already_billed' => 'Xizmatlar allaqachon :number da.',
        'no_services_to_bill' => 'Hisob-faktura qilinadigan xizmat qatori yoʻq.',
        'due_date_required' => 'Toʻlov muddatini kiriting.',
        'due_before_today' => 'Muddat bugundan oldin boʻlishi mumkin emas.',
        'service_taken' => 'Bu xizmat qatori boshqa hisob-fakturada. Sahifani yangilang.',
        'no_lines' => 'Hisob-fakturada qator yoʻq.',
        'save_first' => 'Avval xatolarni tuzating va saqlang.',
        'cancel_has_allocations' => 'Avval toʻlov taqsimotlarini olib tashlang: :payments.',
        'due_passed_pick_again' => 'Qoʻlda tanlangan muddat (:date) oʻtib ketgan. Yangi sanani tanlang va saqlang.',
    ],

    'one_c' => [
        'awaiting_delivery' => 'Yetkazish 1C da kutilmoqda',
        'not_sent_draft' => 'Taqdim etilgach 1C ga yuboriladi.',
        'not_sent' => 'Yuborilmagan',
        'cancel_by_hand_title' => '1C da qoʻlda bekor qiling.',
        'cancel_by_hand_body' => '1C dagi :number hisob-fakturasini bekor qiling: CRM bekor qilishni 1C ga yubormaydi.',
        'cancel_by_hand_note' => '1C da qoʻlda bekor qiling: CRM bekor qilishni 1C ga yubormaydi.',
    ],

    'list' => [
        'title' => 'Mijozlarga hisob-fakturalar',
        'search' => 'Raqam, 1C raqami, mijoz, STIR, buyurtma, yetkazish',
        'all' => 'Hammasi',
        'empty_title' => 'Hali hisob-fakturalar yoʻq',
        'empty_hint' => 'Hisob-faktura yakunlangan yetkazishdan yoki bajarilgan xizmat buyurtmasidan yaratiladi.',
        'no_match' => 'Hech narsa topilmadi',
        'clear_filters' => 'Filtrlarni tozalash',
        'quick_view_label' => 'Hisob-faktura',
    ],

    'filters' => [
        'to_bill' => 'Hisob-faktura kutilmoqda',
        'overdue' => 'Muddati oʻtgan',
        '1c_problem' => '1C muammosi',
        '1c_waiting' => '1C kutilmoqda',
        'e_rejected' => 'E-hujjat rad etilgan',
    ],

    'columns' => [
        'number' => 'Raqam',
        'client' => 'Mijoz',
        'basis' => 'Buyurtma / asos',
        'due' => 'Muddat',
        'total' => 'Jami',
        'remaining' => 'Qoldiq',
        'status' => 'Holat',
        'one_c' => '1C',
    ],

    'queue' => [
        'empty' => 'Hisob-faktura kutayotgan narsa yoʻq.',
        'service_only' => 'Xizmat buyurtmasi',
        'remaining' => 'Qolgan xizmatlar',
        'estimate_short' => 'Taxminan',
        'lines' => ':count qator',
        'kinds' => [
            'delivery' => 'Yetkazish',
            'service_only' => 'Xizmat buyurtmasi',
            'remaining' => 'Qolgan xizmatlar',
            'service_ticket' => 'Servis arizasi',
        ],
        'columns' => [
            'basis' => 'Asos',
            'client' => 'Mijoz',
            'order' => 'Buyurtma',
            'completed' => 'Yakunlangan',
            'estimate' => 'Taxminiy summa',
            'action' => '',
        ],
    ],

    'order' => [
        'section' => 'Hisob-fakturalar',
        'total' => 'Buyurtma jami',
        'invoiced' => 'Hisob-faktura qilingan (:count ta)',
        'paid' => 'Toʻlangan',
        'unbilled' => 'Hisob-fakturasiz',
        'accepted_lines' => ':count qator qabul qilindi',
        'none_yet' => 'Hisob-faktura hali yoʻq',
        'pending' => 'Yakunlangach hisob-faktura qilish mumkin',
        'nothing_accepted' => 'Hech narsa qabul qilinmagan — hisob-faktura kerak emas',
        'service_unbilled' => 'Hisob-fakturasiz',
        'services_locked_next' => 'Buyurtmani yakunlaydigan yetkazish hisob-fakturasiga avtomatik qoʻshiladi.',
        'service_only_wait' => 'Bajarildi deb belgilangach hisob-faktura yaratish mumkin',
        'outside_crm' => 'S10 dan oldin yetkazilgan: hisob-faktura CRMdan tashqarida (1C da).',
    ],

    'delivery' => [
        'section' => 'Hisob-faktura',
        'none' => 'Hali yoʻq',
    ],

];
