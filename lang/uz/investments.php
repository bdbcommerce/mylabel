<?php

return [
    'investor' => 'Investor',

    'payout_types' => [
        'profit_share' => 'Foyda ulushi',
        'principal_return' => 'Asosiy summani qaytarish',
        'rollover' => 'Keyingi shartnomaga oʻtkazish',
    ],

    'principal_terms' => [
        'return_at_end' => 'Muddat oxirida qaytariladi',
        'roll_over' => 'Keyingi shartnomaga oʻtkaziladi',
    ],

    'carry_kinds' => [
        'unsold' => 'Sotilmagan tovar',
        'pending_sale' => 'Toʻlanmagan sotuv',
        'adjustment' => 'Tuzatish',
    ],

    'carry_statuses' => [
        'open' => 'Ochiq',
        'recognised' => 'Hisobga olingan',
        'taken_over' => 'Kompaniya oʻz zimmasiga oldi',
        'written_off' => 'Hisobdan chiqarilgan',
    ],

    'writeoff_reasons' => [
        'dead_stock' => 'Sotilmaydigan qoldiq',
        'bad_debt' => 'Undirib boʻlmaydigan qarz',
        'damaged' => 'Shikastlangan',
        'agreed_takeover' => 'Investor bilan kelishib olindi',
        'other' => 'Boshqa',
    ],

    'settlement_kinds' => [
        'period' => 'Davr hisob-kitobi',
        'run_off' => 'Qoldiq sotuvi hisob-kitobi',
    ],

    'line_kinds' => ['sale' => 'Sotuv', 'writeoff' => 'Hisobdan chiqarish', 'recovery' => 'Undirilgan qarz', 'adjustment' => 'Tuzatish'],

    'contributions' => [
        'cancelled_in_1c' => '1C da toʻlov bekor qilindi',
        'refused' => [
            'not_incoming' => 'Faqat kirim toʻlovini hissa sifatida bogʻlash mumkin.',
            'not_confirmed' => 'Toʻlov 1C da tasdiqlanmagan.',
            'foreign' => 'Faqat soʻmdagi toʻlovlar (U5).',
            'other_company' => 'Toʻlovchi bu shartnomaning investori emas.',
            'already_linked' => 'Bu toʻlov allaqachon :number shartnomasiga bogʻlangan.',
            'allocated' => 'Toʻlov hisob-fakturalarga taqsimlangan: avval taqsimotni olib tashlang.',
            'held_by_refund' => 'Toʻlovning bir qismini qaytarish soʻrovi band qilgan (mavjud qoldiq: :amount soʻm).',
            'rollover' => 'Oʻtkazilgan summani ajratib boʻlmaydi.',
        ],
    ],

    'settlements' => [
        'moved_to' => 'Qoldiq :number ga oʻtkazildi',
        'reopened' => 'Hisob-kitob qayta ochildi',
        'errors' => [
            'not_approved' => 'Hisob-kitob hali tasdiqlanmagan.',
            'not_latest' => 'Faqat zanjirdagi oxirgi tasdiqlangan hisob-kitobni qayta ochish mumkin.',
            'paid_out' => 'Bu hisob-kitob boʻyicha toʻlov soʻralgan yoki toʻlangan: qayta ochib boʻlmaydi.',
            'carry_used' => 'Keyingi davrga oʻtgan qoldiq allaqachon ishlatilgan: qayta ochib boʻlmaydi.',
            'open_settlement' => 'Tasdiqlanmagan hisob-kitob bor: avval uni yakunlang.',
            'skip_has_sales' => 'Bu chorakda tan olinadigan sotuvlar yoki hisobdan chiqarishlar bor: hisob-kitob qiling.',
            'no_renewal' => 'Qoldiqni oʻtkazish uchun yangilangan kelishuv kerak.',
            'earlier_open' => 'Avval :number dagi hisob-kitob tasdiqlanishi kerak.',
            'own_confirmation' => 'Oʻzingiz yakunlagan hisob-kitobni tasdiqlay olmaysiz: boshqa admin tasdiqlaydi.',
        ],
    ],

    'writeoffs' => [
        'errors' => [
            'reason' => 'Sababni tanlang.',
            'already_proposed' => 'Bu qoldiq uchun taklif allaqachon kutilmoqda.',
            'not_open' => 'Qoldiq endi ochiq emas.',
            'own_proposal' => 'Oʻzingiz taklif qilgan hisobdan chiqarishni tasdiqlay olmaysiz.',
        ],
    ],

    'payouts' => [
        'errors' => [
            'type' => 'Toʻlov turini tanlang.',
            'tax' => 'Soliq summasi butun son va toʻlov summasidan oshmasin.',
            'over_cap' => 'Summa mavjud qoldiqdan oshdi: :amount.',
            'account' => 'Investorning oʻz bank hisobini tanlang.',
            'not_approved' => 'Toʻlov tasdiqlanmagan.',
            'payment_not_outgoing' => 'Faqat tasdiqlangan chiqim toʻlovini bogʻlash mumkin.',
            'payment_used' => 'Bu 1C toʻlovi allaqachon boshqa hujjatga bogʻlangan.',
            'own_request' => 'Oʻzingiz soʻragan toʻlovni tasdiqlay olmaysiz: boshqa admin tasdiqlaydi.',
        ],
    ],
    'errors' => [
        'gone' => 'Shartnoma topilmadi: sahifani yangilang.',
        'not_an_investor' => 'Kompaniya tasdiqlangan investor emas yoki arxivlangan.',
        'investor_blocked' => 'Investor bloklangan: yangi shartnoma tuzib boʻlmaydi.',
        'own_agreement' => 'Oʻzingiz tuzgan yoki yuborgan shartnomani faollashtira olmaysiz: boshqa administrator faollashtiradi.',
        'period_over' => 'Shartnoma muddati allaqachon tugagan.',
        'required' => 'Toʻldirilishi shart.',
        'date' => 'Sanani YYYY-MM-DD koʻrinishida kiriting.',
        'ends_before_starts' => 'Tugash sanasi boshlanish sanasidan oldin boʻlmasin.',
        'ends_on_too_early' => 'Tugash sanasi bugundan va boshlanish sanasidan oldin boʻlmasin.',
        'ends_on_overlaps_renewal' => 'Tugash sanasi :number yangilanish davriga kirib ketadi.',
        'signed_on_future' => 'Imzolangan sana kelajakda boʻlmasin.',
        'profit_share_pct' => 'Ulush 0,01 dan 100 % gacha, koʻpi bilan 2 kasr xonasi.',
        'amount' => 'Butun summa kiriting (faqat raqamlar).',
        'language' => 'Notoʻgʻri til.',
        'contact' => 'Kontakt shu kompaniyaga tegishli boʻlishi kerak.',
        'principal_terms' => 'Notoʻgʻri shart.',
        'too_long' => 'Koʻpi bilan :max belgi.',
        'reason_required' => 'Sababni yozing.',
        'dates_required' => 'Avval shartnoma muddatini kiriting.',
        'already_renewed' => 'Bu shartnoma allaqachon :number bilan yangilangan.',
        'cancel_has_contributions' => 'Hissa kelib tushgan: shartnomani bekor qilib boʻlmaydi.',
        'cancel_has_carry_in' => 'Oldingi shartnomadan tovar oʻtkazilgan: bekor qilib boʻlmaydi.',
        'cancel_has_receipts' => ':po buyurtmasi boʻyicha :receipt tovar kirimi bor: bekor qilib boʻlmaydi.',
        'delete_has_contributions' => 'Avval bogʻlangan hissalarni ajrating.',
        'scan_type' => 'Faqat PDF, JPG yoki PNG fayl.',
        'scan_size' => 'Fayl :mb MB dan katta boʻlmasin.',
        'flag_has_agreements' => 'Ochiq investitsiya shartnomasi bor: investor belgisini olib tashlab boʻlmaydi.',
        'po_in_other_agreement' => 'Bu buyurtma allaqachon :number shartnomasida.',
        'po_cancelled' => 'Bekor qilingan buyurtmani qoʻshib boʻlmaydi.',
        'po_receipt_approved' => ':number boʻyicha tovar kirimi tasdiqlangan: bogʻlanishni oʻzgartirib boʻlmaydi.',
    ],
];
