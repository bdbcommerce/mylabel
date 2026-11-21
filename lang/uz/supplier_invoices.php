<?php

return [

    'parse_state' => [
        'queued' => 'Oʻqish navbatida',
        'parsing' => 'Oʻqilmoqda',
        'parsed' => 'Oʻqildi',
        'failed' => 'Oʻqib boʻlmadi',
    ],

    'line_type' => [
        'goods' => 'Tovar',
        'expense' => 'Xarajat',
    ],

    'reject_reasons' => [
        'duplicate' => 'Takroriy hisob-faktura',
        'not_an_invoice' => 'Hisob-faktura emas',
        'wrong_supplier' => 'Boshqa yetkazib beruvchi',
        'not_ordered' => 'Buyurtma qilinmagan',
        'price' => 'Narx notoʻgʻri',
        'other' => 'Boshqa',
    ],

    'match_state' => [
        'unmatched' => 'Bogʻlanmagan',
        'matched' => 'Mos',
        'price_below' => 'Arzonroq (izoh)',
        'qty_mismatch' => 'Miqdor farqi',
        'price_mismatch' => 'Narx farqi',
        'vat_mismatch' => 'QQS farqi',
        'expense_mismatch' => 'Xarajat mos emas',
    ],

    'checks' => [
        'parse_failed' => 'Hujjatni avtomatik oʻqib boʻlmadi',
        'unknown_supplier' => 'Yetkazib beruvchi aniqlanmadi (STIR: :tax_id)',
        'supplier_not_supplier' => ':supplier yetkazib beruvchi sifatida belgilanmagan',
        'missing_number' => 'Hisob-faktura raqami yoʻq',
        'missing_date' => 'Hisob-faktura sanasi yoʻq',
        'no_lines' => 'Qatorlar yoʻq',
        'foreign_currency' => 'Valyuta (:currency) hali qoʻllab-quvvatlanmaydi',
        'duplicate' => ':number hisob-fakturasining takrori',
        'totals_mismatch' => 'Qatorlar jami (:lines) hujjatdagi jami (:total) bilan mos emas',
        'line_unlinked' => ':line-qator buyurtma qatoriga bogʻlanmagan',
        'product_unknown' => ':line-qator mahsuloti tasdiqlanmagan',
        'wrong_supplier_po' => ':line-qator boshqa yetkazib beruvchining buyurtmasiga (:po) bogʻlangan',
        'po_not_open' => ':line-qator: :po buyurtmasi holati ":status"',
        'prepayment' => 'Oldindan toʻlov: faqat admin tasdiqlaydi',
        'bank_missing' => 'Bank hisob raqami hujjatdan oʻqilmadi',
        'qty_over_received' => ':line-qator: hisobda :qty, qabul qilingan va hisoblanmagan :open',
        'qty_over_ordered' => ':line-qator: hisobda :qty, buyurtmada qolgan :open',
        'price_above' => ':line-qator: narx buyurtmadan :pct qimmat (kutilgan :expected)',
        'vat_rate' => ':line-qator: QQS :rate, buyurtmada :po_rate',
        'vat_amount' => ':line-qator: QQS summasi :vat, hisoblangan :expected',
        'expense_unmatched' => ':line-qator: kirimdagi xarajatga mos emas',
        'bank_mismatch' => 'Hujjatdagi bank hisobi yetkazib beruvchi kartasida yoʻq',
        'price_below' => ':line-qator: narx buyurtmadan :pct arzon',
        'product_unlinked' => ':line-qator mahsulotga bogʻlanmagan',
        'edited_by_person' => 'Hujjatdan oʻqilgan qiymatlar qoʻlda oʻzgartirilgan: moliya tasdiqlaydi',
        'price_far_below' => ':line-qator: narx buyurtmadan :pct arzon: moliya tasdiqlaydi',
    ],

    'payments' => [
        'refused' => [
            'incoming' => 'Kiruvchi toʻlov yetkazib beruvchi hisob-fakturasini yopa olmaydi.',
            'linked' => 'Bu toʻlov qaytarish yoki investorga toʻlovga bogʻlangan.',
        ],
    ],

    'errors' => [
        'gone' => 'Hisob-faktura topilmadi.',
        'not_a_supplier' => 'Bu kompaniya yetkazib beruvchi emas.',
        'currency' => 'Valyuta kodi 3 ta lotin harfi boʻlishi kerak.',
        'line_type' => ':line-qator turi notoʻgʻri.',
        'po_line_gone' => ':line-qator: buyurtma qatori topilmadi.',
        'expense_gone' => ':line-qator: kirim xarajati topilmadi.',
        'product_gone' => ':line-qator: mahsulot topilmadi.',
        'qty' => ':line-qator: miqdor notoʻgʻri.',
        'vat_rate' => ':line-qator: QQS stavkasi notoʻgʻri.',
        'name' => ':line-qator: nomi kiritilmagan.',
        'amount' => 'Summa butun soʻmda boʻlishi kerak.',
        'date' => 'Sana notoʻgʻri.',
        'reason_required' => 'Sababni tanlang.',
        'exceptions_comment_required' => 'Farqlar bor: tasdiqlovchiga izoh yozing.',
        'blocked' => 'Tasdiqlab boʻlmaydi: :checks.',
        'not_clean' => 'Farqlar bor, faqat admin "Baribir tasdiqlash" mumkin: :checks.',
        'nothing_to_override' => 'Farq yoʻq: oddiy tasdiqlang.',
        'own_invoice' => 'Oʻzingiz kiritgan yoki solishtirgan hisob-fakturani tasdiqlay olmaysiz.',
        'reopen_in_1c' => '1C da bor: rad eting va 1C da qoʻlda bekor qiling.',
        'has_allocations' => 'Avval toʻlov taqsimotlarini olib tashlang: :payments.',
        'po_invoiced' => 'Buyurtma :number hisob-fakturasida bor: avval uni rad eting yoki qayta oching.',
        'link_expense' => 'Xarajat qatori mahsulotga bogʻlanmaydi.',
        'bank_confirmation_required' => 'Bank hisobi kartadagidan farq qiladi: yetkazib beruvchiga qoʻngʻiroq qilib hisob raqamni tasdiqlaganingizni belgilang.',
    ],

];
