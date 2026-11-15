<?php

namespace Database\Seeders;

use App\Enums\PageStatus;
use App\Models\Page;
use Illuminate\Database\Seeder;

/**
 * The fixed shop pages (S6, user 2026-11-04; runs in every environment): About us, Delivery, Contacts, Warranty and
 * service, Privacy policy. Placeholder uz texts, hidden until staff publish them; Contacts is published at once (its
 * phone, address and hours come from Settings → Company details, so it is never empty). Idempotent: an existing page
 * and its texts are never touched.
 */
class WebsitePageSeeder extends Seeder
{
    /**
     * @var array<string, array{status: PageStatus, title: string, body: string}>
     */
    private const PAGES = [
        'about' => [
            'status' => PageStatus::Hidden,
            'title' => 'Biz haqimizda',
            'body' => '<p>MyLabel — Oʻzbekistondagi biznes uchun avtomatik identifikatsiya va savdoni avtomatlashtirish uskunalari yetkazib beruvchisi: etiketka va chek printerlari, etiketkalar, ribbonlar, skanerlar, POS-terminallar va tarozilar.</p><p>Biz uskunani tanlashga yordam beramiz, oʻrnatamiz va xizmat koʻrsatamiz.</p>',
        ],
        'delivery' => [
            'status' => PageStatus::Hidden,
            'title' => 'Yetkazib berish',
            'body' => '<p>Toshkent boʻylab buyurtmalarni 1–2 ish kunida yetkazamiz. Viloyatlarga — transport kompaniyalari orqali.</p><h2>Olib ketish</h2><p>Buyurtmani omborimizdan oʻzingiz olib ketishingiz mumkin.</p>',
        ],
        'contacts' => [
            'status' => PageStatus::Published,
            'title' => 'Kontaktlar',
            'body' => '<p>Savollaringiz boʻlsa, qoʻngʻiroq qiling yoki Telegram orqali yozing — menejerimiz ish vaqtida javob beradi.</p>',
        ],
        'warranty' => [
            'status' => PageStatus::Hidden,
            'title' => 'Kafolat va servis',
            'body' => '<p>Barcha uskunalarga ishlab chiqaruvchining kafolati beriladi. Servis markazimiz printerlar va skanerlarni taʼmirlaydi.</p>',
        ],
        'privacy' => [
            'status' => PageStatus::Hidden,
            'title' => 'Maxfiylik siyosati',
            'body' => '<p>Saytdagi shakllar orqali yuborgan maʼlumotlaringizdan faqat soʻrovingizga javob berish uchun foydalanamiz va ularni uchinchi shaxslarga bermaymiz.</p>',
        ],
    ];

    public function run(): void
    {
        foreach (self::PAGES as $key => $definition) {
            $page = Page::query()->firstOrCreate(['key' => $key], ['status' => $definition['status']]);

            if ($page->wasRecentlyCreated) {
                $page->translations()->create(['locale' => 'uz', 'title' => $definition['title'], 'body' => $definition['body']]);
            }
        }
    }
}
