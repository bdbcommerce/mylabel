<?php

/*
| Saytdan soʻrovlar (S4, Phase 3a): Soʻrov roʻyxati, "Soʻrov tafsilotlari" → qoralama taklif va CRM koʻrinishi.
*/
return [
    'quote_list' => [
        'unknown_product' => 'Endi mavjud boʻlmagan mahsulot',
        'errors' => [
            'product_unavailable' => 'Bu mahsulot endi mavjud emas.',
            'qty' => 'Miqdorni :min dan :max gacha kiriting.',
            'full' => 'Roʻyxatingizda allaqachon :max ta mahsulot bor. Avval shu soʻrovni yuboring yoki biror narsani olib tashlang.',
            'saas_qty' => 'Server muddati uning konfiguratsiyasining bir qismi: uni kalkulyatorda tanlang.',
            'line_gone' => 'Bu mahsulot endi roʻyxatingizda yoʻq.',
        ],
    ],

    'request' => [
        'fields' => [
            'name' => 'ismingiz',
            'phone' => 'telefon raqami',
            'company_name' => 'kompaniya nomi',
            'stir' => 'STIR',
            'delivery' => 'yetkazib berish',
            'region' => 'viloyat',
            'address' => 'manzil',
            'contact_preference' => 'bogʻlanish usuli',
            'note' => 'izoh',
            'consent' => 'rozilik',
        ],
        'errors' => [
            'empty' => 'Roʻyxatingiz boʻsh. Avval mahsulot qoʻshing.',
            'all_dropped' => 'Bu mahsulotlar endi mavjud emas, yuboradigan narsa qolmadi: :names.',
            'phone' => 'Telefon raqamini +998 va 9 ta raqam koʻrinishida kiriting.',
            'stir' => 'STIR 9 ta raqamdan (kompaniya) yoki 14 ta raqamdan (yakka tadbirkor) iborat. Boʻsh qoldirishingiz mumkin.',
            'consent' => 'Maʼlumotlaringizni qayta ishlashga rozilik bering.',
            'throttled' => 'Soʻrovlar juda koʻp. :minutes daqiqadan keyin qayta urinib koʻring yoki bizga qoʻngʻiroq qiling.',
        ],
        'unnamed_company' => ':name (saytdan)',
        'note' => [
            'channel' => 'Saytdan soʻrov · IP :ip · til: :language',
            'staff_phone' => ':phone raqami xodim akkauntiga tegishli: bu soʻrovga biriktirilmadi.',
            'stir_shared' => 'Bu STIR :count ta kompaniyaga tegishli: eng eskisi tanlandi.',
            'pending_contact' => ':name (:phone, raqam tasdiqlanmagan) hali bu mijozning tasdiqlangan kontakti emas.',
            'typed_company' => 'Saytda yozilgan kompaniya nomi: :name.',
            'typed_stir' => 'Saytda yozilgan STIR: :stir.',
        ],
    ],

    'delivery' => [
        'address' => 'Manzilga yetkazib berish',
        'pickup' => 'Ombordan olib ketish',
        'agree' => 'Menejer bilan kelishish',
    ],

    'contact_preference' => [
        'phone' => 'Telefon qoʻngʻirogʻi',
        'telegram' => 'Telegram',
    ],

    'regions' => [
        'tashkent_city' => 'Toshkent shahri',
        'tashkent' => 'Toshkent viloyati',
        'andijan' => 'Andijon viloyati',
        'bukhara' => 'Buxoro viloyati',
        'fergana' => 'Fargʻona viloyati',
        'jizzakh' => 'Jizzax viloyati',
        'kashkadarya' => 'Qashqadaryo viloyati',
        'khorezm' => 'Xorazm viloyati',
        'namangan' => 'Namangan viloyati',
        'navoiy' => 'Navoiy viloyati',
        'samarkand' => 'Samarqand viloyati',
        'surkhandarya' => 'Surxondaryo viloyati',
        'syrdarya' => 'Sirdaryo viloyati',
        'karakalpakstan' => 'Qoraqalpogʻiston Respublikasi',
    ],

    'telegram' => [
        'new_request' => "🛒 Saytdan yangi soʻrov <b>:offer</b>\n\nMijoz: :company (:status)\nKimdan: :name, :phone\nBogʻlanish: :contact\nYetkazib berish: :delivery\nQatorlar: :lines · taxminan :total\n\nNarxlarni tekshiring va taklifni yuboring:\n:url",
        'unverified' => 'yangi, hali tasdiqlanmagan',
        'known_client' => 'mavjud mijoz',
    ],

    'crm' => [
        'registration_source' => [
            'mini_app' => 'Mini App',
            'website' => 'Sayt',
        ],
        'sync_awaiting_client' => 'Mijoz tasdiqlanishi kutilmoqda',
        'sync_awaiting_company' => 'Mijoz 1Cda yaratilishi kutilmoqda',
        'merged_into' => 'Mavjud :company kompaniyasiga tegishli.',
        'history' => [
            'rejected_client' => 'Mijoz tasdiqlanmadi (roʻyxatdan oʻtish rad etildi).',
        ],
        'errors' => [
            'stir_required' => 'Tasdiqlashdan oldin kompaniya STIRini kiriting.',
            'stir_taken' => 'Bu STIR :company kompaniyasiga tegishli. Buning oʻrniga "Mavjud kompaniyaga tegishli" amalidan foydalaning.',
            'merge_not_new' => 'Faqat yangi kompaniya yaratgan soʻrovni boshqa kompaniyaga koʻchirish mumkin.',
            'merge_target' => 'Tasdiqlangan, faol mijozni tanlang.',
            'verify_first' => 'Avval mijozni tasdiqlang: uning roʻyxatdan oʻtishini tasdiqlang.',
            'client_locked' => 'Bu soʻrovning mijozi faqat roʻyxatdan oʻtish orqali oʻzgaradi.',
            'nothing_to_confirm' => 'Bu shaxs allaqachon mijozning kontakti.',
        ],
        'offer' => [
            'source' => 'Manba',
            'from_website' => 'Saytdan',
            'unassigned_hint' => 'Menejeri yoʻq saytdan soʻrovlar',
            'requester' => 'Yuboruvchi',
            'phone_unverified' => 'tasdiqlanmagan',
            'contact_preference' => 'Bogʻlanish',
            'delivery' => 'Yetkazib berish',
            'customer_notes' => 'Mijoz izohi',
            'price_needed' => 'Narx kerak',
            'client_locked' => 'Mijoz hali tasdiqlanmagan: u faqat roʻyxatdan oʻtish orqali oʻzgaradi.',
            'unverified_title' => 'Mijoz hali tasdiqlanmagan',
            'open_registration' => 'Roʻyxatdan oʻtishni ochish',
            'pending_contact' => ':name (:phone) bu soʻrovni yubordi, lekin hali tasdiqlangan kontakt emas, shuning uchun taklifni ola olmaydi.',
            'confirm_contact' => 'Kontakt sifatida tasdiqlash',
            'confirm_contact_title' => ':name kontakt sifatida tasdiqlansinmi?',
            'confirm_contact_body' => 'U :company kontaktiga aylanadi va takliflarni oladi. Uning telefon raqami saytda yozilgan va tasdiqlanmagan.',
            'contact_confirmed' => ':name endi mijozning kontakti.',
        ],
        'registration' => [
            'call_client' => 'Mijozga qoʻngʻiroq qiling: :phone (Telegram yoʻq, hech narsa avtomatik yuborilmaydi).',
            'enter_stir' => 'Kompaniya STIRi (mijozdan soʻrang)',
            'change_stir' => 'STIRni tuzatish',
            'save_stir' => 'Saqlash',
            'stir_saved' => 'STIR saqlandi.',
            'drafts' => 'Saytdan soʻrovlar',
            'no_drafts' => 'Ochiq saytdan soʻrovlar yoʻq.',
            'merge_title' => 'Mavjud kompaniyaga tegishli',
            'merge_hint' => 'Agar bu aslida mavjud mijoz boʻlsa, soʻrovlar va shaxsni unga koʻchiring. Yangi kompaniya oʻchiriladi.',
            'merge_search' => 'Mijoz nomi yoki STIR',
            'merge_none' => 'Tasdiqlangan mijoz topilmadi.',
            'merge_confirm_title' => ':company ga koʻchirilsinmi?',
            'merge_confirm_body' => 'Saytdan soʻrovlar va shaxs :company ga koʻchadi; shaxs uning kontaktiga aylanadi. Bu roʻyxatdan oʻtish takror sifatida yopiladi.',
            'merge_confirm' => 'Koʻchirish',
            'merged' => ':company ga koʻchirildi.',
        ],
    ],
];
