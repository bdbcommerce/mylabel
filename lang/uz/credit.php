<?php

/*
| Buyurtmani qabul qilishdagi kredit bloki (S11 C qism): kredit yuklamasi jadvali, blok qutisi, «Baribir qabul qilish»,
| «Moliyadan tasdiq soʻrash», kompaniya moliya qatori va Telegram xabarlari.
*/

return [

    'table' => [
        'owed' => 'Toʻlanmagan hisob-fakturalar',
        'owed_sub' => 'Taqdim etilgan va qisman toʻlanganlarning qoldigʻi',
        'unbilled' => 'Hisob-fakturasiz buyurtmalar',
        'unbilled_sub' => 'Qabul qilingan / yetkazilgan, hali hisob-faktura qilinmagan qismi',
        'this_order' => 'Shu buyurtma',
        'credit' => 'Taqsimlanmagan qoldiq',
        'credit_sub' => 'Hisob-fakturaga taqsimlanmagan toʻlovlar, soʻralgan qaytarishlarsiz',
        'exposure' => 'Kredit yuklamasi',
        'limit' => 'Kredit limiti',
        'no_limit' => 'belgilanmagan',
        'over_by' => 'Limitdan oshadi',
        'overdue' => 'Muddati oʻtgan',
        'headroom' => 'Boʻsh limit',
    ],

    'block' => [
        'title' => 'Qabul qilish bloklangan',
        'over_limit' => 'Kredit limiti :amount soʻmga oshadi (:exposure / :limit).',
        'no_credit' => 'Mijozga kredit berilmaydi (limit 0): oldindan toʻlov buyurtmani qoplashi kerak, :amount soʻm yetmaydi.',
        'overdue' => 'Muddati oʻtgan hisob-faktura: :invoice · :days · :amount soʻm.',
        'overdue_count' => ':count ta muddati oʻtgan hisob-faktura',
        'breakdown' => 'Hisob-kitob',
        'accept_hint' => 'Kredit bloki — Tafsilotlar',
    ],

    'ask' => [
        'action' => 'Moliyadan tasdiq soʻrash…',
        'title' => 'Moliyadan tasdiq soʻralsinmi?',
        'body' => '{0} Telegramga ulangan moliya yoki admin yoʻq. Soʻrov baribir qayd etiladi va buyurtmalar roʻyxatidagi «Kredit tasdigʻi soʻralgan» filtrida koʻrinadi.|[1,*] Moliya va admin xodimlariga (:count kishi) Telegram orqali buyurtma havolasi bilan xabar yuboriladi.',
        'comment' => 'Izoh (ixtiyoriy)',
        'confirm' => 'Soʻrov yuborish',
        'cooldown' => '30 daqiqada bir marta soʻrash mumkin.',
        'hint' => 'Moliya yoki admin «Baribir qabul qilish» bilan tasdiqlaydi.',
        'sent' => '{0} Soʻrov qayd etildi (Telegramga ulangan xodim yoʻq).|[1,*] Soʻrov :count kishiga yuborildi.',
        'asked' => 'Soʻraldi :time · qayta soʻrash :next dan',
        'already' => 'Allaqachon :time da soʻralgan. Qayta soʻrash :next dan mumkin.',
        'by' => ':name :time da soʻradi',
        'nobody' => 'Telegramga ulangan moliya yoki admin yoʻq: soʻrov buyurtmalar roʻyxatidagi «Kredit tasdigʻi soʻralgan» filtrida koʻrinadi.',
    ],

    'override' => [
        'action' => 'Baribir qabul qilish…',
        'title' => ':number kredit blokiga qaramay qabul qilinsinmi?',
        'body' => 'Faqat kredit tekshiruvi oʻtkazib yuboriladi: zaxira va mijoz holati odatdagidek tekshiriladi.',
        'reason' => 'Sabab',
        'confirm' => 'Baribir qabul qilish',
        'note' => 'Sabab buyurtma tarixida saqlanadi va buyurtma «Limitdan oshib qabul qilingan» filtrida koʻrinadi.',
        'sole_admin' => 'Siz bu buyurtmani yaratgansiz va yagona adminsiz: tasdiq «oʻzi tasdiqladi» deb qayd etiladi.',
        'd4' => 'Siz bu buyurtmaning menejeri / yaratuvchisisiz: kredit blokini boshqa moliya xodimi yoki admin chetlab oʻtadi.',
        'hint' => 'Faqat kredit tekshiruvi oʻtkazib yuboriladi. Sabab majburiy.',
        'flash' => 'Buyurtma kredit blokiga qaramay qabul qilindi.',
        'badge' => 'Limitdan oshib qabul qilingan',
        'self' => 'oʻzi tasdiqladi (yagona admin)',
    ],

    'errors' => [
        'blocked' => 'Mijozning krediti sababli qabul qilish bloklangan. Moliyadan tasdiq soʻrang.',
        'changed' => 'Mijozning kredit holati oʻzgardi. Yangi raqamlarni tekshiring.',
        'no_longer_blocked' => 'Endi blok yoʻq — oddiy qabul qilish mumkin.',
        'not_blocked' => 'Bu buyurtma bloklanmagan: odatdagidek qabul qilish mumkin.',
    ],

    'list' => [
        'asked' => 'Kredit tasdigʻi soʻralgan',
        'over_credit' => 'Limitdan oshib qabul qilingan',
    ],

    'strip' => [
        'ok' => 'Yangi buyurtmalar qabul qilinadi',
        'blocked' => 'Yangi buyurtma qabul qilinmaydi',
        'reason_overdue' => 'muddati oʻtgan hisob-faktura (:count ta, :days)',
        'reason_limit' => 'limit oshgan',
        'no_limit' => 'Limit belgilanmagan · faqat muddati oʻtgan hisob-fakturalar tekshiriladi',
        'open_finance' => 'Moliya →',
        'owed' => 'Qarz',
        'of_which_overdue' => 'shundan muddati oʻtgan :amount',
        'unbilled' => 'Hisob-fakturasiz',
        'credit' => 'Taqsimlanmagan qoldiq',
        'exposure' => 'Kredit yuklamasi',
        'limit_line' => 'limit :limit · :state',
        'free' => 'boʻsh :amount',
        'over' => ':amount oshgan',
    ],

    'terms_checked' => 'qabul qilishda tekshiriladi',

    'telegram' => [
        'title' => 'Kredit tasdigʻi soʻraldi',
        'order' => 'Buyurtma: :number',
        'client' => 'Mijoz: :name',
        'total' => 'Buyurtma summasi: :amount soʻm',
        'exposure' => 'Kredit yuklamasi: :amount / limit :limit soʻm',
        'exposure_over' => 'Kredit yuklamasi: :amount / limit :limit soʻm (:over oshadi)',
        'exposure_no_limit' => 'Kredit yuklamasi: :amount soʻm · Limit: belgilanmagan',
        'overdue' => 'Muddati oʻtgan: :list',
        'overdue_item' => ':number — :amount soʻm, :days kun',
        'more' => 'va yana :count ta',
        'requested_by' => 'Soʻradi: :name',
        'comment' => 'Izoh: :text',
        'open' => 'Buyurtmani ochish',
        'overridden' => ':number qabul qilindi: :name kredit blokini chetlab oʻtdi (:client).',
    ],

];
