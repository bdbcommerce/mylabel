<?php

return [
    'title' => 'Hamkor API',
    'intro' => ':company uchun narx fayli: quyida tanlangan mahsulotlar shu hamkor narxlarida (narx turi: :type; amaldagi narx kelishuvi ustun), omborda bor yoki buyurtma asosida, xususiyatlar va rasmlar. Hamkor uni oʻz tokeni bilan yuklab oladi.',
    'card_hint' => 'Hamkor narx fayli uchun token va mahsulotlar roʻyxati.',
    'card_generated' => ':date · :count ta mahsulot',
    'open' => 'Hamkor API ni ochish',
    'suspended' => 'Kompaniya bloklangan, tasdiqlanmagan yoki xaridor emas: bu oʻzgarmaguncha uning tokeni «kirish toʻxtatilgan» javobini oladi.',
    'saved' => 'Saqlandi. Fayl :count ta mahsulot bilan yaratildi.',
    'rebuilt' => 'Fayl :count ta mahsulot bilan qayta yaratildi.',

    'file' => [
        'title' => 'Narx fayli',
        'hint' => 'Saqlanganda, «Hozir qayta yaratish» tugmasi bilan va har kuni soat 06:00 da yaratiladi.',
        'generated_at' => 'Oxirgi yaratilgan',
        'products' => 'Fayldagi mahsulotlar',
        'skipped' => 'Kirmadi',
        'skipped_count' => ':count ta mahsulotning narxi yoʻq',
        'last_used' => 'Oxirgi yuklab olish',
        'never' => 'Hech qachon',
        'rebuild' => 'Hozir qayta yaratish',
        'rebuilding' => 'Qayta yaratilmoqda…',
        'rebuild_title' => 'Narx fayli hozir qayta yaratilsinmi?',
        'rebuild_body' => 'Saqlangan mahsulotlar roʻyxati bugungi narx va qoldiqlar bilan ishlatiladi. Saqlanmagan oʻzgarishlar kirmaydi.',
    ],

    'token' => [
        'title' => 'API token',
        'hint' => 'Har bir kompaniyaga bitta token. Biz faqat uning izini saqlaymiz, shuning uchun u bir marta koʻrsatiladi.',
        'state' => [
            'active' => 'Faol',
            'revoked' => 'Bekor qilingan',
            'none' => 'Token yoʻq',
        ],
        'meta' => 'Oxiri …:hint · :date da :name yaratgan',
        'revoked_at' => ':date da bekor qilingan. Kirishni qaytarish uchun yangi token yarating.',
        'shown_once' => 'Tokenni hozir nusxalab, hamkorga xavfsiz yoʻl bilan bering. U boshqa koʻrsatilmaydi.',
        'done' => 'Tayyor, nusxaladim',
        'create' => 'Token yaratish',
        'create_title' => 'API token yaratilsinmi?',
        'create_body' => 'Token bir marta koʻrsatiladi. Uni bilgan har kim shu hamkor narxlarini yuklab olishi mumkin.',
        'regenerate' => 'Qayta yaratish',
        'regenerate_title' => 'Token qayta yaratilsinmi?',
        'regenerate_body' => 'Joriy token darhol ishlamay qoladi. Hamkorga yangisi kerak boʻladi.',
        'revoke' => 'Bekor qilish',
        'revoke_title' => 'Token bekor qilinsinmi?',
        'revoke_body' => 'Hamkor darhol kirish huquqini yoʻqotadi. Keyinroq yangi token yaratish mumkin.',
    ],

    'endpoint' => [
        'label' => 'Manzil (GET)',
        'hint' => 'Sarlavha: Authorization: Bearer <token>. Daqiqasiga koʻpi bilan 1 ta soʻrov.',
    ],

    'products' => [
        'title' => 'Mahsulotlar',
        'hint' => 'Mahsulotlarni bittadan qoʻshing. Arxivlangan yoki oʻchirilganlar roʻyxatda qoladi, lekin faylga kirmaydi.',
        'add' => 'Mahsulot qoʻshish',
        'search_placeholder' => 'Nomi, artikuli yoki shtrix-kodi',
        'on_list' => 'Roʻyxatda',
        'empty' => 'Hozircha mahsulot yoʻq. Qoʻshish uchun yuqoridan toping.',
        'unavailable' => [
            'archived' => 'Faol emas: kirmaydi',
            'deleted' => 'Endi mavjud emas: kirmaydi',
        ],
        'no_price' => 'Narxi yoʻq: kirmaydi',
        'images' => '{0} Rasm qoʻshish|[1,*] :count ta rasm',
        'remove' => ':name ni olib tashlash',
        'unsaved' => 'Saqlanmagan oʻzgarishlar bor',
        'save' => 'Saqlash va yaratish',
    ],

    'errors' => [
        'product_unavailable' => 'Bu mahsulot faol emas, uni qoʻshib boʻlmaydi.',
        'save_first' => 'Avval mahsulotlar roʻyxatini saqlang.',
        'no_token' => 'Faol token yoʻq.',
    ],
];
