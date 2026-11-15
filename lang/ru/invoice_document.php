<?php

/*
| Счёт на оплату для клиента (печать и PDF из CRM, S11), всегда на языке счёта (заказа).
*/

return [

    'title' => 'СЧЁТ НА ОПЛАТУ № :number от :date',
    'due' => 'Оплатить до: :date',
    'basis' => 'Основание',
    'order_line' => 'Заказ № :number',
    'delivery_line' => 'Доставка № :number от :date',
    'services_line' => 'Услуги: заказ :number',
    'columns' => [
        'price' => 'Цена с НДС',
        'vat_rate' => 'Ставка НДС',
        'vat' => 'Сумма НДС',
        'sum' => 'Сумма с НДС',
    ],
    'total_excl' => 'Итого без НДС',
    'total' => 'Всего к оплате',
    'director' => 'Руководитель',
    'accountant' => 'Главный бухгалтер',
    'watermark_cancelled' => 'ОТМЕНЁН',

];
