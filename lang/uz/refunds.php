<?php

/*
| Qaytarishlar (S11 B qism): mijozning taqsimlanmagan qoldigʻidan pulni qaytarish.
*/

return [

    'list' => [
        'title' => 'Qaytarishlar',
        'search' => 'Raqam, mijoz, STIR, 1C raqami',
        'empty_title' => 'Hali qaytarishlar yoʻq',
        'empty_hint' => 'Qaytarish mijoz kartasidagi Moliya boʻlimidan, taqsimlanmagan qoldiqdan yaratiladi.',
    ],

    'columns' => [
        'number' => 'Raqam',
        'client' => 'Mijoz',
        'amount' => 'Summa',
        'account' => 'Bank hisobi',
        'reason' => 'Sabab',
        'creator' => 'Yaratdi',
        'status' => 'Holat',
        'one_c' => '1C',
    ],

    'fields' => [
        'amount' => 'Summa',
        'reason' => 'Sabab',
        'text' => 'Izoh',
        'account' => 'Bank hisobi',
        'cancelled' => 'Bekor qilingan',
    ],

    'create' => [
        'action' => 'Pulni qaytarish…',
        'title' => 'Mijozga pulni qaytarish',
        'max' => 'Koʻpi bilan :amount soʻm (taqsimlanmagan qoldiq)',
        'default' => 'asosiy',
        'no_account' => 'Mijozda bank hisobi yoʻq. Avval Umumiy boʻlimda qoʻshing.',
        'note' => 'Hisob rekvizitlari qaytarishga nusxa sifatida saqlanadi. 1C ga qaytarish soʻrovi yuboriladi; 1C chiqim toʻlovini oʻtkazganda «Toʻlangan» boʻladi.',
        'submit' => 'Qaytarish soʻrovini yaratish',
    ],

    'cancel' => [
        'action' => 'Qaytarishni bekor qilish…',
        'title' => ':number bekor qilinsinmi?',
        'body' => 'Summa mijoz qoldigʻiga qaytadi.',
        'confirm' => 'Qaytarishni bekor qilish',
        'flash' => 'Qaytarish bekor qilindi.',
        'flash_1c' => 'Qaytarish bekor qilindi. 1C dagi soʻrovni qoʻlda bekor qiling.',
    ],

    'movement' => [
        'title' => 'Qaytarish',
        'paid' => 'Toʻlandi :amount soʻm · :date',
        'snapshot' => 'Soʻrov paytidagi hisob nusxasi.',
        'outgoing' => '1C chiqim toʻlovi',
    ],

    'alerts' => [
        'cancel_in_1c' => '1C dagi :number soʻrovni qoʻlda bekor qiling: CRM bekor qilishni 1C ga yubormaydi.',
        'paid_after_cancel' => 'Bekor qilingandan keyin 1C toʻlovni oʻtkazdi — qaytarish «Toʻlangan» holatiga qaytarildi.',
        'paid_less' => '1C :paid toʻladi (soʻralgan :amount). :diff mijoz qoldigʻiga qaytdi.',
        'paid_more' => '1C :paid toʻladi (soʻralgan :amount): mijoz qoldigʻi manfiy boʻldi.',
    ],

    'flash' => [
        'created' => ':number yaratildi · 1C ga yuborilmoqda',
    ],

    'errors' => [
        'amount_required' => 'Summani kiriting',
        'reason_required' => 'Sababni tanlang.',
        'text_required' => 'Sababni yozing.',
        'over_credit' => 'Koʻpi bilan :amount soʻm',
        'credit_changed' => 'Qoldiq oʻzgardi: endi :amount soʻm',
        'account_required' => 'Bank hisobini tanlang.',
        'd5' => 'Bu hisobni siz :date kuni oʻzgartirgansiz (30 kun ichida) — qaytarishni boshqa moliya xodimi yoki admin yaratadi.',
    ],

];
