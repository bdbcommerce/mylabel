<?php

/*
| Mijoz uchun hisob-faktura hujjati (CRM dan chop etish va PDF, S11), har doim hisob-faktura (buyurtma) tilida.
*/

return [

    'title' => 'TOʻLOV UCHUN HISOB № :number, :date',
    'due' => 'Toʻlov muddati: :date',
    'basis' => 'Asos',
    'order_line' => 'Buyurtma № :number',
    'delivery_line' => 'Yetkazish № :number, :date',
    'services_line' => 'Xizmatlar: buyurtma :number',
    'columns' => [
        'price' => 'Narx, QQS bilan',
        'vat_rate' => 'QQS stavkasi',
        'vat' => 'QQS summasi',
        'sum' => 'Summa, QQS bilan',
    ],
    'total_excl' => 'Jami, QQSsiz',
    'total' => 'Toʻlovga jami',
    'director' => 'Rahbar',
    'accountant' => 'Bosh hisobchi',
    'watermark_cancelled' => 'BEKOR QILINGAN',

];
