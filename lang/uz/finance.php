<?php

/*
| Mijoz kartasidagi Moliya boʻlimi (S11 B qism): kredit yuklamasi (koʻrish uchun), hisob-fakturalar, toʻlovlar, qaytarishlar.
*/

return [

    'exposure' => [
        'title' => 'Kredit yuklamasi',
        'owed' => 'Qarz (taqdim etilgan, toʻlanmagan)',
        'of_which_overdue' => 'shundan muddati oʻtgan :amount',
        'unbilled' => 'Hisob-fakturasiz',
        'credit' => 'Taqsimlanmagan qoldiq',
        'exposure' => 'Kredit yuklamasi',
        'limit' => 'Kredit limiti',
        'headroom' => 'Boʻsh limit',
        'over_by' => 'Limitdan oshgan',
        'terms' => 'Toʻlov muddati',
        'no_limit_note' => 'Kredit limiti yoʻq: summa cheklanmaydi, lekin muddati oʻtgan hisob-faktura baribir hisobga olinadi.',
        'edit_terms' => 'Limit va muddatni oʻzgartirish',
    ],

    'overdue' => [
        'title' => 'Muddati oʻtgan hisob-fakturalar',
        'none' => 'Muddati oʻtgan yoʻq.',
    ],

    'open' => [
        'title' => 'Ochiq hisob-fakturalar',
        'all' => 'Barcha hisob-fakturalar →',
        'of' => ':total dan',
        'none' => 'Ochiq hisob-faktura yoʻq.',
    ],

    'unbilled' => [
        'title' => 'Hisob-fakturasiz buyurtmalar',
        'none' => 'Hammasi hisob-faktura qilingan.',
    ],

    'payments' => [
        'title' => 'Taqsimlanmagan toʻlovlar',
        'none' => 'Taqsimlanmagan toʻlov yoʻq.',
    ],

    'refunds' => [
        'none' => 'Qaytarishlar yoʻq.',
    ],

];
