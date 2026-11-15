<?php

/*
| The customer-facing commercial offer (public link page, print and PDF). Always rendered in the offer's own
| language (offers.language), never the viewer's. Template texts come from Settings → Offer templates.
| Dates are lowercase ("2026-yil 15-oktabr", OfferDocument::sentenceDate) and suffixes attach to them: ":dategacha", ":dateda".
*/

return [

    'default_title' => 'Tijorat taklifi',
    'date_format' => 'Y-\y\i\l j-F',
    'number' => '№',
    'dated' => ':date',
    'valid_until' => 'Amal qilish muddati',
    'supplier' => 'Yetkazib beruvchi',
    'buyer' => 'Xaridor',
    'tin' => 'STIR',
    'vat_code' => 'QQS toʻlovchi kodi',
    'bank' => 'Bank',
    'account' => 'H/r',
    'mfo' => 'MFO',
    'oked' => 'IFUT',
    'contact' => 'Masʼul shaxs',
    'tel' => 'Tel.',
    'columns' => [
        'n' => '№',
        'image' => 'Rasm',
        'sku' => 'Artikul',
        'name' => 'Nomi',
        'unit' => 'Oʻlch.',
        'qty' => 'Soni',
        'price_excl' => 'Narxi (QQSsiz), soʻm',
        'price' => 'Narxi (QQS bilan), soʻm',
        'discount' => 'Chegirma',
        'sum_excl' => 'Summa (QQSsiz), soʻm',
        'sum' => 'Summa (QQS bilan), soʻm',
        'vat' => 'shundan QQS',
    ],
    'compact' => [
        'name' => 'Nomi',
        'qty' => 'Soni',
        'price' => 'Narxi',
        'discount' => 'Cheg.',
        'sum' => 'Summa',
        'caption' => 'Narxlar QQS bilan, soʻmda',
        'caption_excl' => 'Narxlar QQSsiz, soʻmda',
        'caption_price_excl' => 'Narxi QQSsiz, summa QQS bilan, soʻmda',
        'caption_sum_excl' => 'Narxi QQS bilan, summa QQSsiz, soʻmda',
        'show_details' => 'Toʻliq nomi va artikulini koʻrsatish',
    ],
    'gross' => 'Chegirmasiz summa',
    'discount' => 'Chegirma',
    'total' => 'Jami',
    'vat_line' => 'shundan QQS :rate%',
    'currency' => 'soʻm',
    'terms' => [
        'payment_terms' => 'Toʻlov shartlari',
        'delivery' => 'Yetkazib berish muddati',
        'warranty' => 'Kafolat',
    ],
    'manager' => 'Sizning menejeringiz',
    'page' => ':page-bet / :pages',
    'watermark' => [
        'draft' => 'QORALAMA',
        'rejected' => 'RAD ETILGAN',
        'expired' => 'MUDDATI OʻTGAN',
    ],
    'units' => [
        'pcs' => 'dona',
        'pack' => 'pachka',
        'box' => 'quti',
        'set' => 'toʻplam',
        'roll' => 'rulon',
        'hour' => 'soat',
        'kg' => 'kg',
        'm' => 'm',
        'l' => 'l',
    ],

    'page_ui' => [
        'prepared_for' => ':client uchun tayyorlangan',
        'summary' => 'Taklif boʻyicha jami',
        'items' => 'Mahsulotlar soni',
        'days_left' => '{0} bugun oxirgi kun|[1,*] yana :count kun',
        'payment' => 'Toʻlov',
        'accept' => 'Taklifni qabul qilish',
        'accept_short' => 'Qabul qilish',
        'pdf' => 'PDF yuklab olish',
        'pdf_short' => 'PDF',
        'print' => 'Chop etish',
        'no_payment_here' => 'Bu sahifada toʻlov qilinmaydi. Qabul qilganingizdan keyin menejer siz bilan bogʻlanib, buyurtma va hisob-fakturani rasmiylashtiradi.',
        'manager' => 'Sizning menejeringiz',
        'call' => 'Qoʻngʻiroq qilish',
        'call_short' => 'Qoʻngʻiroq',
        'personal_link' => 'Taklif oluvchi uchun shaxsiy havola. Uni uchinchi shaxslarga yubormang.',
        'products' => 'Mahsulotlar (:count)',
        'staff_banner' => 'Siz sahifani mijoz koʻzi bilan koʻryapsiz. Taklifni faqat mijoz qabul qila oladi; CRMda «Buyurtma yaratish»dan foydalaning.',
    ],

    'accept' => [
        'title' => '№ :number taklifni qabul qilish',
        'intro' => 'Taklifni kim qabul qilayotganini koʻrsating. Menejer buyurtmani rasmiylashtirish uchun qoʻngʻiroq qiladi.',
        'total' => 'Taklif boʻyicha jami · :count ta mahsulot',
        'name' => 'Ismingiz',
        'phone' => 'Telefon',
        'phone_hint' => 'Masalan, +998 90 123 45 67',
        'agree' => '«Tasdiqlash va qabul qilish» tugmasini bosib, siz ushbu taklifning narxlari va shartlariga rozilik bildirasiz.',
        'cancel' => 'Bekor qilish',
        'confirm' => 'Tasdiqlash va qabul qilish',
        'confirming' => 'Qabul qilinmoqda…',
        'errors' => [
            'name' => 'Ismingizni kiriting (2–100 belgi, harflar bilan).',
            'phone' => 'Raqamni toʻliq kiriting: +998 XX XXX XX XX.',
        ],
    ],

    'success' => [
        'title' => '№ :number taklif qabul qilindi',
        'body' => 'Rahmat, :name! Tasdiqlashingizni :date, soat :time da oldik.',
        'manager' => 'Menejeringiz ish vaqtida siz bilan bogʻlanadi:',
    ],

    'notice' => [
        'accepted_title' => 'Bu taklif qabul qilingan',
        'accepted_body' => 'Tijorat taklifi № :number :dateda qabul qilindi. Buyurtma boʻyicha savollar boʻlsa, menejeringizga murojaat qiling.',
        'expired_title' => 'Taklifning amal qilish muddati tugagan',
        'expired_body' => 'Tijorat taklifi № :number :dategacha amal qilgan. Narxlar va mavjudlik oʻzgargan boʻlishi mumkin — menejer siz uchun yangi taklif tayyorlaydi.',
        'closed_title' => 'Bu taklif endi mavjud emas',
        'closed_body' => 'Tijorat taklifi № :number :dateda yopildi. Mahsulotlar hali kerak boʻlsa, menejer yangi taklif tayyorlaydi.',
        'closed_body_no_date' => 'Tijorat taklifi № :number endi onlayn mavjud emas. Mahsulotlar hali kerak boʻlsa, menejer yangi taklif tayyorlaydi.',
    ],

    'not_found' => [
        'title' => 'Sahifa topilmadi',
        'body' => 'Bu havola ishlamaydi: unda xato boʻlishi yoki u endi amal qilmasligi mumkin. Menejeringizdan yangi havola soʻrang.',
    ],

    'og' => [
        'description' => ':client uchun · :count ta mahsulot · :dategacha amal qiladi. Koʻrish, PDF yuklab olish yoki qabul qilish uchun oching.',
        'closed' => 'Tijorat taklifi № :number · endi amal qilmaydi',
    ],

];
