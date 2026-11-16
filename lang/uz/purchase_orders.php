<?php

return [

    'errors' => [
        'gone' => 'Bu taʼminotchi buyurtmasi endi mavjud emas. Sahifani yangilang.',
        'delete_submitted' => 'Faqat hali tasdiqlashga yuborilmagan qoralamani oʻchirish mumkin. Buyurtmani bekor qiling.',
        'no_lines' => 'Yuborishdan oldin kamida bitta mahsulot qoʻshing.',
        'price_required' => ':line-qator: xarid narxini kiriting (0 dan katta).',
        'product_gone' => ':line-qator (:name): mahsulot katalogda yoki 1C da endi yoʻq. Qatorni olib tashlang.',
        'own_po' => 'Bu buyurtmani siz yaratgansiz yoki yuborgansiz, shuning uchun uni boshqa admin tasdiqlashi kerak.',
        'has_receipts' => 'Bu buyurtma boʻyicha tovar allaqachon qabul qilingan, uni qoralamaga qaytarib boʻlmaydi. Qoldiqni yoping yoki yangi buyurtma yarating.',
        'draft_receipt' => 'Bu buyurtmada tovar qabuli qoralamasi bor. Avval uni oʻtkazing yoki bekor qiling.',
        'nothing_received' => 'Hali hech narsa qabul qilinmagan. Buyurtmani bekor qiling.',
        'cancel_received' => 'Bu buyurtma boʻyicha tovar allaqachon qabul qilingan. «Qoldiqni yopish»dan foydalaning.',
        'not_supplier' => 'Taʼminotchi deb belgilangan kompaniyani tanlang.',
        'supplier_archived' => 'Bu taʼminotchi arxivda.',
        'supplier_pending' => 'Bu taʼminotchi hali tasdiqlanishini kutmoqda.',
        'supplier_blocked' => 'Taʼminotchi bloklangan: yangi buyurtma, yuborish va tasdiqlash mumkin emas.',
        'product_unavailable' => 'Bu mahsulot arxivda yoki endi mavjud emas.',
        'product_service' => '«:name» — xizmat. Taʼminotchi buyurtmasida faqat tovarlar boʻladi.',
        'product_not_in_1c' => '«:name» hali 1C da yoʻq, shuning uchun uni taʼminotchidan buyurtma qilib boʻlmaydi.',
        'line_twice' => '«:name» buyurtmada ikki marta bor. Bitta qatorni qoldirib, miqdorini oʻzgartiring.',
        'bad_qty' => ':line-qator: 0 dan katta miqdor kiriting.',
        'whole_qty' => ':line-qator: «:unit» faqat butun sonlarda hisoblanadi.',
        'line_too_large' => ':line-qator: summa juda katta.',
        'bad_price' => ':line-qator: narxni musbat butun soʻmda kiriting.',
        'whole_price' => ':line-qator: narxlar butun soʻmda, tiyinsiz.',
        'bad_vat' => ':line-qator: QQS 0 dan 100% gacha boʻlishi kerak.',
        'currency' => 'Hozircha taʼminotchi buyurtmalari faqat soʻmda (UZS).',
        'language' => 'Oʻzbek, rus yoki ingliz tilini tanlang.',
        'bad_date' => 'Toʻgʻri sanani kiriting.',
    ],

    'settings' => [
        'title' => 'Taʼminotchi buyurtmalarini tasdiqlash',
        'intro' => 'Summasi (QQS bilan) shu chegaradan yuqori boʻlgan taʼminotchi buyurtmalari admin tasdigʻini kutadi; chegarada va undan past boʻlsa, avtomatik tasdiqlanadi.',
        'label' => 'Tasdiqlash chegarasi, soʻm',
        'hint' => 'Butun soʻm. Boʻsh — har bir buyurtma tasdiqlanadi. 0 — ham har bir buyurtma.',
        'empty' => 'Belgilanmagan: har bir taʼminotchi buyurtmasi tasdiqlanadi.',
        'invalid' => 'Butun soʻm kiriting (0 yoki undan koʻp) yoki maydonni boʻsh qoldiring.',
    ],

    'telegram' => [
        'open' => 'Buyurtmani ochish',
        'approval_title' => '🛒 Taʼminotchi buyurtmasi tasdigʻingizni kutmoqda',
        'number' => 'Raqam: :number',
        'supplier' => 'Taʼminotchi: :name',
        'total' => 'Jami QQS bilan: :amount',
        'submitted_by' => 'Yuborgan: :name',
        'approved' => '✅ <b>:number</b> taʼminotchi buyurtmasi (:supplier) tasdiqlandi: :name.',
        'returned' => "↩️ <b>:number</b> taʼminotchi buyurtmasi (:supplier) qoralamaga qaytarildi: :name.\n\nIzoh: :comment",
    ],
];
