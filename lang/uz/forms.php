<?php

/*
| Doʻkon formalari (S5): «Tijoriy taklif olish» va «Qoʻngʻiroq buyurtma qilish» oynalari, taʼmirlash arizasi bilan
| servis sahifasi, buyurtma asosida etiketka chop etish, «Diler boʻlish», Telegram kanal bloki va xodimlarga Telegram
| xabari.
*/

return [
    'close_dialog' => 'Oynani yopish',
    'phone_hint' => '+998 va 9 ta raqam. Menejer shu raqam orqali bogʻlanadi.',

    'fields' => [
        'name' => 'Ismingiz',
        'phone' => 'Telefon raqami',
        'consent' => 'Rozilik',
        'need' => 'Nima kerak',
        'company' => 'Kompaniya nomi',
        'stir' => 'STIR',
        'comment' => 'Izoh',
        'device_model' => 'Brend va model',
        'serial' => 'Seriya raqami',
        'fault' => 'Nosozlik yoki vazifa',
        'roll_width' => 'Rulon kengligi',
        'label_height' => 'Etiketka balandligi',
        'columns' => 'Qatordagi etiketkalar',
        'core' => 'Vtulka',
        'material' => 'Material',
        'quantity' => 'Miqdor',
    ],

    'errors' => [
        'columns' => 'Qatordagi etiketkalar: :min dan :max gacha.',
        'core' => 'Vtulka: :min dan :max mm gacha boʻlgan son.',
    ],

    'offer' => [
        'title' => 'Tijoriy taklif olish',
        'intro' => 'Nima kerakligini yozing — menejer narxlarni hisoblab, tijoriy taklif yuboradi. Toʻlov olinmaydi.',
        'need' => 'Nima kerak?',
        'need_hint' => 'Masalan: 3 ta etiketka printeri, 5 ta shtrix-kod skaneri va oyiga 100 rulon 58×40 etiketka.',
        'include' => 'Taklif roʻyxatimdagi mahsulotlarni ham qoʻshish',
        'submit' => 'Taklif soʻrash',
        'done_title' => 'Soʻrovingiz qabul qilindi',
        'done_text' => 'Menejer ish vaqtida bogʻlanadi va tijoriy taklif yuboradi.',
        'prefill_model' => ':model uchun etiketka / qism',
    ],

    'callback' => [
        'title' => 'Qoʻngʻiroq buyurtma qilish',
        'intro' => 'Raqamingizni qoldiring — menejer oʻzi qoʻngʻiroq qiladi.',
        'comment' => 'Qaysi masala boʻyicha?',
        'submit' => 'Qoʻngʻiroqni kutaman',
        'hours' => 'Ish vaqti: :hours',
        'done_title' => 'Rahmat! Qoʻngʻiroq qilamiz',
        'done_text' => 'Menejer ish vaqtida qoʻngʻiroq qiladi.',
    ],

    'service' => [
        'title' => 'Skaner, TSD va printerlar servisi',
        'meta' => 'Shtrix-kod skanerlari, TSD, etiketka va chek printerlari, tarozilarni taʼmirlash; printhead almashtirish; 1C bilan sozlash.',
        'lead' => 'Shtrix-kod skanerlari, TSD, etiketka va chek printerlari, etiketka tarozilarini taʼmirlaymiz. Printhead almashtiramiz, uskunani 1C va «Asl belgisi» bilan sozlaymiz. Zebra, Honeywell, Datalogic, TSC, Godex, Citizen, Urovo va boshqalar.',
        'to_form' => 'Taʼmirlashga ariza',
        'what' => 'Nima qilamiz',
        'cards' => [
            'repair' => ['title' => 'Taʼmirlash', 'points' => ['Skanerlar va TSD: ekran, batareya, skaner moduli', 'Etiketka va chek printerlari, tarozilar', 'Narx avval siz bilan kelishiladi']],
            'head' => ['title' => 'Printhead va val almashtirish', 'points' => ['Original va mos printheadlar omborda', 'Platen roller (val) almashtirish', 'Kalibrlash va sinov chop etish']],
            'setup' => ['title' => 'Sozlash va integratsiya', 'points' => ['TSDni 1C ombor dasturi bilan ulash', 'Etiketka shablonlari (BarTender, ZebraDesigner)', '«Asl belgisi» markirovkasini joriy etish']],
        ],
        'flow_title' => 'Taʼmir qanday oʻtadi',
        'flow' => [
            ['title' => 'Qabul', 'text' => 'Model, seriya raqami va nosozlik yoziladi'],
            ['title' => 'Diagnostika', 'text' => 'Sababini topamiz, kafolatni tekshiramiz'],
            ['title' => 'Narxni kelishish', 'text' => 'Siz tasdiqlamaguningizcha ish boshlanmaydi'],
            ['title' => 'Taʼmirlash', 'text' => 'Kerak boʻlsa, qism ombordan olinadi'],
            ['title' => 'Qaytarish', 'text' => 'Sinovdan oʻtgan qurilmani topshiramiz'],
        ],
        'form_title' => 'Taʼmirlashga ariza',
        'device_model' => 'Brend va model',
        'device_model_placeholder' => 'Masalan: Zebra ZD421t',
        'serial' => 'Seriya raqami',
        'serial_hint' => 'Qurilmaning pastki yoki orqa qismidagi yorliqda (S/N). Kafolatni shu raqam boʻyicha tekshiramiz.',
        'fault' => 'Nosozlik yoki vazifa tavsifi',
        'fault_hint' => 'Masalan: etiketka xira yoki chiziqli chiqadi, skaner kodni oʻqimayapti, TSD 1C bilan ulanmayapti.',
        'submit' => 'Arizani yuborish',
        'done_title' => 'Ariza qabul qilindi',
        'done_text' => 'Servis menejeri ish vaqtida siz bilan bogʻlanadi.',
        'warranty_title' => 'Kafolat',
        'warranty_text' => 'Bizdan olingan qurilmalar kafolatini seriya raqami boʻyicha tekshiramiz. Kafolat boʻlmasa, taʼmir narxini oldin aytamiz.',
        'contact_title' => 'Servis markazi',
    ],

    'custom' => [
        'title' => 'Buyurtma asosida etiketka chop etish',
        'crumb' => 'Buyurtma asosida etiketka',
        'meta' => 'Logotip, matn, shtrix-kod yoki QR kodli etiketkalar — siz aytgan oʻlcham va materialda. Menejer maket va narxni yuboradi.',
        'lead' => 'Logotip, matn, shtrix-kod yoki QR kodli etiketkalar — siz aytgan oʻlcham va materialda. Soʻrov qoldiring: menejer maket va narxni yuboradi. Toʻlov hozir olinmaydi.',
        'form_title' => 'Etiketka soʻrovi',
        'size' => 'Oʻlcham va joylashuv, mm',
        'quantity' => 'Miqdor, dona',
        'quantity_hint' => 'Taxminan boʻlsa ham yozing.',
        'comment' => 'Izoh',
        'comment_hint' => 'Masalan: muzlatkichda saqlanadi, har bir etiketkada shtrix-kod boʻlsin, maket hali yoʻq.',
        'submit' => 'Soʻrovni yuborish',
        'done_title' => 'Soʻrov qabul qilindi',
        'done_text' => 'Menejer maket va narxni yuboradi.',
        'how_title' => 'Qanday ishlaydi',
        'how' => ['Soʻrov qoldirasiz', 'Menejer maket va narxni yuboradi', 'Maketni tasdiqlaysiz', 'Chop etamiz va yetkazamiz'],
        'stock_title' => 'Tayyor oʻlcham kerakmi?',
        'stock_text' => 'Mashhur oʻlchamlar omborda bor — darhol taklifga qoʻshish mumkin.',
    ],

    'dealer' => [
        'tag' => 'Hamkorlik dasturi',
        'title' => 'Diler yoki dasturiy integrator boʻling',
        'points' => ['Diler va Integrator narxlari tijoriy takliflarda', 'Shaxsiy menejer va loyihalarga texnik yordam', 'Roʻyxatdan oʻtish Telegram bot orqali, 3 daqiqa'],
        'button' => 'Telegramda hamkor boʻlish',
        // Bot sozlanmagan boʻlsa tugma qayta qoʻngʻiroq shaklini ochadi (S5 QA): Telegram tilga olinmaydi.
        'points_callback' => ['Diler va Integrator narxlari tijoriy takliflarda', 'Shaxsiy menejer va loyihalarga texnik yordam', 'Raqamingizni qoldiring — menejer qoʻngʻiroq qiladi'],
        'button_callback' => 'Hamkor boʻlish',
        'partner_link' => 'Hamkor boʻlish',
        'opens_telegram' => '(Telegram ochiladi)',
        'prefill' => 'Diler / integrator narxlarini olmoqchiman.',
    ],

    'newsletter' => [
        'title' => 'Yangi mahsulotlar va markirovka yangiliklari haqida birinchi boʻlib biling',
        'text' => 'Telegram kanalimizga obuna boʻling.',
        'button' => 'Telegramda obuna boʻlish',
        'footer_link' => 'Telegram kanal',
    ],

    'telegram' => [
        'new_lead' => "🔔 Saytdan yangi ariza: <b>:kind</b>\n\nKimdan: :name, :phone\n:client\n\n:text\n\nCRMda oling:\n:url",
        'known_client' => 'Maʼlum mijoz: :company',
        'new_contact' => 'Maʼlum mijoz emas',
    ],
];
