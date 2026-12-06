<?php

namespace Database\Seeders;

use App\Enums\PageStatus;
use App\Models\Page;
use App\Models\PageTranslation;
use App\Services\Website\RichText;
use Illuminate\Database\Seeder;

/**
 * The fixed shop pages in uz / ru / en (S6; user 2026-12-06, every environment): About us, Delivery, Contacts, Career,
 * Warranty and service, Privacy policy, each with title, text, SEO title (≤ 70) and SEO description (≤ 300). Plain,
 * factual texts: no promised days, prices or warranty months.
 *
 * Idempotent and never overwrites staff work: a missing page is created (its status only then: About, Delivery,
 * Contacts and Career published; Warranty and Privacy hidden), a missing language is added, and on an existing
 * language only the empty fields are filled. Bodies go through RichText like a CRM save.
 */
class WebsitePageSeeder extends Seeder
{
    /**
     * Status given to a page when its row is created.
     *
     * @var array<string, PageStatus>
     */
    public const STATUSES = [
        'about' => PageStatus::Published,
        'delivery' => PageStatus::Published,
        'contacts' => PageStatus::Published,
        'career' => PageStatus::Published,
        'warranty' => PageStatus::Hidden,
        'privacy' => PageStatus::Hidden,
    ];

    private const PHONE = '<a href="tel:+998951412040">+998 95 141 20 40</a>';

    private const EMAIL = '<a href="mailto:info@mylabel.uz">info@mylabel.uz</a>';

    /**
     * key => locale => [title, seo_title, seo_description, body].
     *
     * @return array<string, array<string, array{0: string, 1: string, 2: string, 3: string}>>
     */
    public static function texts(): array
    {
        $phone = self::PHONE;
        $email = self::EMAIL;

        return [
            'about' => [
                'uz' => [
                    'Biz haqimizda',
                    'Biz haqimizda — Auto-ID va savdo uskunalari',
                    'MyLabel — “BDB COMMERCE AND SERVICE” MChJ doʻkoni, Toshkent: etiketka va chek printerlari, etiketkalar, ribbonlar, skanerlar, POS-uskunalar va tarozilar.',
                    '<p>MyLabel — Toshkentdagi “BDB COMMERCE AND SERVICE” MChJ kompaniyasining internet-doʻkoni.</p>'
                    .'<p>Biz avtomatik identifikatsiya va savdoni avtomatlashtirish uchun uskunalar hamda sarf materiallarini yetkazib beramiz:</p>'
                    .'<ul><li>etiketka va chek printerlari;</li><li>etiketkalar va ribbonlar, jumladan oʻzimizning MyLabel brendi ostida;</li><li>shtrix-kod skanerlari, POS-uskunalar va tarozilar;</li><li>dasturiy taʼminot va xizmatlar, serverlar va SaaS;</li><li>oʻz-oʻziga xizmat koʻrsatish kiosklari va banknot sanash mashinalari.</li></ul>'
                    .'<h2>Narxlar</h2><p>Saytdagi narxlar taxminiy. Aniq narx va shartlarni menejerimiz tijorat taklifida yuboradi.</p>',
                ],
                'ru' => [
                    'О компании',
                    'О компании — оборудование для автоидентификации',
                    'MyLabel — магазин ООО «BDB COMMERCE AND SERVICE» в Ташкенте: принтеры этикеток и чеков, этикетки, риббоны, сканеры, POS-оборудование, весы, программы и услуги.',
                    '<p>MyLabel — интернет-магазин компании ООО «BDB COMMERCE AND SERVICE», Ташкент.</p>'
                    .'<p>Мы поставляем оборудование и расходные материалы для автоматической идентификации и автоматизации торговли:</p>'
                    .'<ul><li>принтеры этикеток и чеков;</li><li>этикетки и риббоны, в том числе под собственной маркой MyLabel;</li><li>сканеры штрихкодов, POS-оборудование и весы;</li><li>программное обеспечение и услуги, серверы и SaaS;</li><li>киоски самообслуживания и счётчики банкнот.</li></ul>'
                    .'<h2>Цены</h2><p>Цены на сайте ориентировочные. Точную цену и условия менеджер пришлёт в коммерческом предложении.</p>',
                ],
                'en' => [
                    'About us',
                    'About us — Auto-ID and retail automation',
                    'MyLabel is the shop of "BDB COMMERCE AND SERVICE" LLC, Tashkent: label and receipt printers, labels, ribbons, scanners, POS equipment and scales.',
                    '<p>MyLabel is the online shop of "BDB COMMERCE AND SERVICE" LLC, Tashkent.</p>'
                    .'<p>We supply equipment and consumables for automatic identification and retail automation:</p>'
                    .'<ul><li>label and receipt printers;</li><li>labels and ribbons, including our own MyLabel brand;</li><li>barcode scanners, POS equipment and scales;</li><li>software and services, servers and SaaS;</li><li>self-service kiosks and banknote counters.</li></ul>'
                    .'<h2>Prices</h2><p>Prices on the site are estimates. Our manager sends the exact price and terms in a commercial offer.</p>',
                ],
            ],
            'delivery' => [
                'uz' => [
                    'Yetkazib berish',
                    'Yetkazib berish va olib ketish',
                    'Toshkent boʻylab kuryer, viloyatlarga transport kompaniyasi yoki manzilimizdan olib ketish. Narx va muddat menejer bilan kelishiladi.',
                    '<p>Buyurtmani qabul qilishning uchta usuli bor:</p>'
                    .'<ul><li><strong>Kuryer</strong> — Toshkent shahri boʻylab.</li><li><strong>Transport kompaniyasi</strong> — viloyatlarga.</li><li><strong>Olib ketish</strong> — manzilimizdan: Toshkent sh., Mirzo Ulugʻbek tumani, Navnihol koʻchasi-3, 7-uy.</li></ul>'
                    .'<p>Yetkazib berish narxi va muddati har bir buyurtma uchun menejer bilan kelishiladi va tijorat taklifida koʻrsatiladi.</p>'
                    ."<p>Savollar boʻlsa: {$phone}, {$email}.</p>",
                ],
                'ru' => [
                    'Доставка',
                    'Доставка и самовывоз',
                    'Курьер по Ташкенту, транспортная компания в регионы или самовывоз с нашего адреса. Стоимость и сроки согласуются с менеджером.',
                    '<p>Получить заказ можно тремя способами:</p>'
                    .'<ul><li><strong>Курьер</strong> — по Ташкенту.</li><li><strong>Транспортная компания</strong> — в регионы.</li><li><strong>Самовывоз</strong> — с нашего адреса: г. Ташкент, Мирзо-Улугбекский район, 3-я улица Навнихол, дом 7.</li></ul>'
                    .'<p>Стоимость и сроки доставки согласуются с менеджером для каждого заказа и указываются в коммерческом предложении.</p>'
                    ."<p>Вопросы: {$phone}, {$email}.</p>",
                ],
                'en' => [
                    'Delivery',
                    'Delivery and pickup',
                    'Courier within Tashkent, a transport company to the regions, or pickup from our address. Cost and timing are agreed with the manager.',
                    '<p>There are three ways to receive an order:</p>'
                    .'<ul><li><strong>Courier</strong> — within Tashkent.</li><li><strong>Transport company</strong> — to the regions.</li><li><strong>Pickup</strong> — from our address: 7, 3rd Navnihol Street, Mirzo Ulugbek district, Tashkent.</li></ul>'
                    .'<p>The delivery cost and timing are agreed with the manager for each order and stated in the commercial offer.</p>'
                    ."<p>Questions: {$phone}, {$email}.</p>",
                ],
            ],
            'contacts' => [
                'uz' => [
                    'Kontaktlar',
                    'Kontaktlar — telefon, e-pochta, manzil',
                    'MyLabel bilan bogʻlanish: telefon +998 95 141 20 40, info@mylabel.uz, Toshkent sh., Mirzo Ulugʻbek tumani, Navnihol koʻchasi-3, 7-uy.',
                    '<p>Qoʻngʻiroq qiling, yozing yoki ofisimizga keling — menejerimiz ish vaqtida javob beradi.</p>',
                ],
                'ru' => [
                    'Контакты',
                    'Контакты — телефон, почта, адрес',
                    'Связаться с MyLabel: телефон +998 95 141 20 40, info@mylabel.uz, г. Ташкент, Мирзо-Улугбекский район, 3-я улица Навнихол, дом 7.',
                    '<p>Позвоните, напишите или приходите к нам в офис — менеджер ответит в рабочее время.</p>',
                ],
                'en' => [
                    'Contacts',
                    'Contacts — phone, e-mail, address',
                    'Contact MyLabel: phone +998 95 141 20 40, info@mylabel.uz, 7, 3rd Navnihol Street, Mirzo Ulugbek district, Tashkent.',
                    '<p>Call us, write to us or visit our office — our manager replies during working hours.</p>',
                ],
            ],
            'career' => [
                'uz' => [
                    'Vakansiyalar',
                    'Vakansiyalar — biz bilan ishlash',
                    'MyLabel vaqti-vaqti bilan savdo, servis va ombor xodimlarini ishga oladi. Qisqa rezyume yoki xabaringizni info@mylabel.uz manziliga yuboring.',
                    '<p>Biz vaqti-vaqti bilan savdo, servis va ombor boʻyicha xodimlarni ishga olamiz.</p>'
                    ."<p>Biz bilan ishlashni istasangiz, qisqa rezyume yoki xabaringizni {$email} manziliga yuboring yoki {$phone} raqamiga qoʻngʻiroq qiling.</p>",
                ],
                'ru' => [
                    'Вакансии',
                    'Вакансии — работа у нас',
                    'MyLabel время от времени ищет сотрудников в продажи, сервис и на склад. Отправьте короткое резюме или сообщение на info@mylabel.uz.',
                    '<p>Время от времени мы ищем сотрудников в отдел продаж, в сервис и на склад.</p>'
                    ."<p>Если хотите работать с нами, отправьте короткое резюме или сообщение на {$email} или позвоните по номеру {$phone}.</p>",
                ],
                'en' => [
                    'Careers',
                    'Careers — working with us',
                    'From time to time MyLabel hires sales, service and warehouse staff. Send a short CV or a message to info@mylabel.uz.',
                    '<p>From time to time we hire people for sales, service and the warehouse.</p>'
                    ."<p>If you would like to work with us, send a short CV or a message to {$email} or call {$phone}.</p>",
                ],
            ],
            'warranty' => [
                'uz' => [
                    'Kafolat va servis',
                    'Kafolat va servis markazi',
                    'Uskunalarga ishlab chiqaruvchining kafolati beriladi. Servis markazimiz printerlar va skanerlarni taʼmirlaydi.',
                    '<p>Biz sotadigan uskunalarga ishlab chiqaruvchining kafolati beriladi. Kafolat shartlari har bir mahsulot uchun ishlab chiqaruvchi tomonidan belgilanadi.</p>'
                    .'<h2>Servis</h2><p>Servis markazimiz printerlar va skanerlarni taʼmirlaydi.</p>'
                    ."<p>Kafolat yoki taʼmir boʻyicha: {$phone}, {$email}.</p>",
                ],
                'ru' => [
                    'Гарантия и сервис',
                    'Гарантия и сервисный центр',
                    'На оборудование действует гарантия производителя. Наш сервисный центр ремонтирует принтеры и сканеры.',
                    '<p>На оборудование, которое мы продаём, действует гарантия производителя. Условия гарантии для каждого товара определяет производитель.</p>'
                    .'<h2>Сервис</h2><p>Наш сервисный центр ремонтирует принтеры и сканеры.</p>'
                    ."<p>По гарантии и ремонту: {$phone}, {$email}.</p>",
                ],
                'en' => [
                    'Warranty and service',
                    'Warranty and service centre',
                    'Equipment comes with the manufacturer’s warranty. Our service centre repairs printers and scanners.',
                    '<p>The equipment we sell comes with the manufacturer’s warranty. The manufacturer sets the warranty terms for each product.</p>'
                    .'<h2>Service</h2><p>Our service centre repairs printers and scanners.</p>'
                    ."<p>Warranty and repairs: {$phone}, {$email}.</p>",
                ],
            ],
            'privacy' => [
                'uz' => [
                    'Maxfiylik siyosati',
                    'Maxfiylik siyosati',
                    'Saytdagi shakllar orqali yuborilgan maʼlumotlardan faqat soʻrovingizga javob berish uchun foydalanamiz; ularni sotmaymiz va boshqalarga bermaymiz.',
                    '<p>Saytdagi shakllar orqali yuborgan maʼlumotlaringizdan (ism, telefon, kompaniya, xabar) faqat soʻrovingizga javob berish uchun foydalanamiz.</p>'
                    .'<p>Maʼlumotlar xodimlarimizga CRM tizimimiz va Telegram orqali yetib boradi. Biz ularni sotmaymiz va boshqalarga oʻz maqsadlari uchun bermaymiz.</p>'
                    ."<h2>Maʼlumotlarni oʻchirish</h2><p>Maʼlumotlaringizni oʻchirishni soʻrash uchun {$email} manziliga yozing.</p>",
                ],
                'ru' => [
                    'Политика конфиденциальности',
                    'Политика конфиденциальности',
                    'Данные из форм на сайте используются только для ответа на ваш запрос; мы не продаём их и не передаём другим.',
                    '<p>Данные, которые вы отправляете через формы на сайте (имя, телефон, компания, сообщение), мы используем только для ответа на ваш запрос.</p>'
                    .'<p>Данные попадают к нашим сотрудникам через нашу CRM и Telegram. Мы не продаём их и не передаём другим для их собственных целей.</p>'
                    ."<h2>Удаление данных</h2><p>Чтобы попросить удалить ваши данные, напишите на {$email}.</p>",
                ],
                'en' => [
                    'Privacy policy',
                    'Privacy policy',
                    'Data sent through the forms on this site is used only to answer your request; we do not sell it or hand it to others.',
                    '<p>We use the data you send through the forms on this site (name, phone, company, message) only to answer your request.</p>'
                    .'<p>The data reaches our staff through our CRM and Telegram. We do not sell it or hand it to others for their own purposes.</p>'
                    ."<h2>Deleting your data</h2><p>To ask us to delete your data, write to {$email}.</p>",
                ],
            ],
        ];
    }

    public function run(): void
    {
        $richText = app(RichText::class);

        foreach (self::texts() as $key => $languages) {
            $page = Page::query()->firstOrCreate(['key' => $key], ['status' => self::STATUSES[$key]]);

            foreach ($languages as $locale => [$title, $seoTitle, $seoDescription, $body]) {
                $values = ['title' => $title, 'body' => $richText->sanitize($body), 'seo_title' => $seoTitle, 'seo_description' => $seoDescription];
                $translation = $page->translations()->where('locale', $locale)->first();

                if ($translation === null) {
                    $page->translations()->create(['locale' => $locale, ...$values]);

                    continue;
                }

                $this->fillEmpty($translation, $values);
            }
        }
    }

    /**
     * @param  array<string, string>  $values
     */
    private function fillEmpty(PageTranslation $translation, array $values): void
    {
        foreach ($values as $field => $value) {
            $current = $field === 'body' ? (RichText::hasContent($translation->body) ? $translation->body : null) : $translation->getAttribute($field);

            if (blank($current)) {
                $translation->setAttribute($field, $value);
            }
        }

        if ($translation->isDirty()) {
            $translation->save();
        }
    }
}
