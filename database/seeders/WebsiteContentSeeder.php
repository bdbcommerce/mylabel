<?php

namespace Database\Seeders;

use App\Enums\CaseIndustry;
use App\Enums\PageStatus;
use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Models\Banner;
use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Demo content for the CRM Website group (S6), seeded in every environment (user 2026-12-05 kept it in production):
 * 6 home slides (3 live, 1 scheduled, 1 off, 1 ended; one without a phone image and one with Uzbek text only) with
 * plain GD placeholder pictures (a 1×1 PNG when GD is missing), and 9 posts (news, articles, client cases; drafts, one
 * scheduled, ru/en partly translated). About and Delivery get published with Russian texts. No Faker.
 * A no-op once any slide or post exists. Pictures get fixed names, so a reseed overwrites its own files (the public
 * disk is shared by every local database, nothing is deleted).
 */
class WebsiteContentSeeder extends Seeder
{
    public function run(): void
    {
        if (Banner::query()->exists() || Post::query()->exists()) {
            return;
        }

        $admin = User::query()->role('admin')->orderBy('id')->first();

        $this->seedBanners($admin);
        $this->seedPosts($admin);
        $this->publishPages($admin);
    }

    private function seedBanners(?User $admin): void
    {
        $slides = [
            ['title' => ['uz' => 'Termoetiketkalar har qanday oʻlchamda', 'ru' => 'Термоэтикетки любого размера', 'en' => 'Thermal labels in any size'],
                'text' => ['uz' => 'Ombordan 1 kunda yoki buyurtma asosida 5 kunda.', 'ru' => 'Со склада за 1 день или под заказ за 5 дней.', 'en' => 'From stock in 1 day or made to order in 5 days.'],
                'button' => ['uz' => 'Katalogga', 'ru' => 'В каталог', 'en' => 'To the catalog'], 'link' => '/catalog/labels-ribbons', 'phone' => true, 'colour' => [0xF2, 0x6B, 0x1D]],
            ['title' => ['uz' => 'Zebra ZD421 — yangi partiya', 'ru' => 'Zebra ZD421 — новая партия'],
                'text' => ['uz' => 'Kafolat 24 oy, oʻrnatish bepul.', 'ru' => 'Гарантия 24 месяца, установка бесплатно.'],
                'button' => ['uz' => 'Batafsil', 'ru' => 'Подробнее'], 'link' => '/catalog/label-printers', 'phone' => true, 'colour' => [0x23, 0x26, 0x2B]],
            ['title' => ['uz' => 'Bulutli 1C server oyiga 590 000 soʻmdan', 'ru' => 'Облачный сервер для 1С от 590 000 сум в месяц', 'en' => '1C cloud server from 590,000 UZS a month'],
                'text' => ['uz' => 'Zaxira nusxalari va texnik yordam bilan.', 'ru' => 'С резервными копиями и техподдержкой.', 'en' => 'With backups and support.'],
                'button' => ['uz' => 'Hisoblash', 'ru' => 'Рассчитать', 'en' => 'Calculate'], 'link' => '/catalog/saas', 'phone' => false, 'colour' => [0x25, 0x63, 0xEB]],
            ['title' => ['uz' => 'Bahorgi aksiya: skanerlar 10% arzon'],
                'text' => ['uz' => 'Faqat 1–15 mart kunlari.'],
                'button' => ['uz' => 'Koʻrish'], 'link' => '/catalog/scanners', 'phone' => true, 'colour' => [0x15, 0x80, 0x3D], 'starts' => 6],
            ['title' => ['uz' => 'Yangi yil bayrami bilan!', 'ru' => 'С Новым годом!'],
                'text' => [], 'button' => [], 'link' => null, 'phone' => true, 'colour' => [0xB4, 0x23, 0x18], 'off' => true],
            ['title' => ['uz' => 'Kuzgi chegirmalar', 'ru' => 'Осенние скидки'],
                'text' => ['uz' => 'Ribbonlarga 15% chegirma.', 'ru' => 'Скидка 15% на риббоны.'],
                'button' => ['uz' => 'Ribbonlar', 'ru' => 'Риббоны'], 'link' => '/catalog/ribbons', 'phone' => true, 'colour' => [0x5B, 0x5F, 0x66], 'ended' => true],
        ];

        $position = 0;

        foreach ($slides as $index => $slide) {
            $isOn = ! ($slide['off'] ?? false) && ! ($slide['ended'] ?? false);

            $banner = Banner::query()->create([
                'title' => $slide['title'],
                'text' => $slide['text'],
                'button_text' => $slide['button'],
                'link' => $slide['link'],
                'desktop_image' => '',
                'is_enabled' => ! ($slide['off'] ?? false),
                'starts_on' => isset($slide['starts']) ? today()->addDays($slide['starts']) : (($slide['ended'] ?? false) ? today()->subDays(40) : null),
                'ends_on' => ($slide['ended'] ?? false) ? today()->subDays(3) : (isset($slide['starts']) ? today()->addDays($slide['starts'] + 14) : null),
                'position' => $isOn ? ++$position : 0,
                'created_by' => $admin?->id,
                'updated_by' => $admin?->id,
            ]);

            $banner->update([
                'desktop_image' => $this->picture(Banner::directory($banner->id).'/seed-desktop.png', 2400, 800, $slide['colour'], $index),
                'phone_image' => $slide['phone'] ? $this->picture(Banner::directory($banner->id).'/seed-phone.png', 1200, 900, $slide['colour'], $index) : null,
            ]);
        }
    }

    private function seedPosts(?User $admin): void
    {
        $posts = [
            [PostType::News, 'zebra-zd421t-yangi-partiyasi-omborda', PostStatus::Published, 2, ['uz', 'ru'],
                ['uz' => 'Zebra ZD421t yangi partiyasi omborda', 'ru' => 'Новая партия Zebra ZD421t на складе', 'en' => 'New batch of Zebra ZD421t in stock'],
                ['uz' => '<p>Omborimizga Zebra ZD421t termotransfer printerlarining yangi partiyasi keldi. Printerlar 203 va 300 dpi variantlarida mavjud.</p><p>Buyurtma bergan kuni yetkazamiz.</p>', 'ru' => '<p>На склад поступила новая партия термотрансферных принтеров Zebra ZD421t, в вариантах 203 и 300 dpi.</p><p>Доставим в день заказа.</p>'],
                null],
            [PostType::News, 'ish-vaqti-bayram-kunlarida', PostStatus::Published, 12, ['uz'],
                ['uz' => 'Bayram kunlaridagi ish vaqti'],
                ['uz' => '<p>8–10 dekabr kunlari ofis va ombor qisqartirilgan tartibda ishlaydi: 10:00 dan 16:00 gacha.</p>'],
                null],
            [PostType::News, 'yangi-filial-samarqandda', PostStatus::Published, 3, ['uz', 'ru'],
                ['uz' => 'Samarqandda yangi filial ochiladi', 'ru' => 'Открываем филиал в Самарканде'],
                ['uz' => '<p>Dekabr oyida Samarqandda filialimiz ochiladi: koʻrgazma zali va servis markazi.</p>', 'ru' => '<p>В декабре откроется филиал в Самарканде: шоурум и сервисный центр.</p>'],
                null, 'scheduled'],
            [PostType::Article, 'termoetiketka-yoki-termotransfer', PostStatus::Published, 20, ['uz', 'ru', 'en'],
                ['uz' => 'Termo yoki termotransfer: qaysi etiketka kerak?', 'ru' => 'Термо или термотрансфер: какая этикетка нужна?', 'en' => 'Direct thermal or thermal transfer: which label do you need?'],
                ['uz' => '<p>Etiketka tanlashda avvalo u qancha vaqt saqlanishi kerakligini aniqlang.</p><h2>Termoetiketka</h2><p>Ribbon kerak emas, lekin yorugʻlik va issiqlikda tez xiralashadi. Tarozi va logistika uchun mos.</p><h2>Termotransfer</h2><ul><li>Ribbon bilan bosiladi;</li><li>yillar davomida saqlanadi;</li><li>ombor va ishlab chiqarish uchun mos.</li></ul><blockquote><p>Shubha boʻlsa, menejerimizdan namunalar soʻrang.</p></blockquote>',
                    'ru' => '<p>Выбирая этикетку, сначала решите, сколько она должна храниться.</p><h2>Термоэтикетка</h2><p>Не нужен риббон, но быстро выцветает на свету и в тепле.</p><h2>Термотрансфер</h2><ul><li>печатается с риббоном;</li><li>хранится годами.</li></ul>',
                    'en' => '<p>When choosing a label, first decide how long it has to last.</p><h2>Direct thermal</h2><p>No ribbon needed, but it fades in light and heat.</p><h2>Thermal transfer</h2><ul><li>printed with a ribbon;</li><li>lasts for years.</li></ul>'],
                null],
            [PostType::Article, 'ribbon-qanday-tanlanadi', PostStatus::Draft, 0, ['uz'],
                ['uz' => 'Ribbonni qanday tanlash kerak', 'ru' => 'Как выбрать риббон'],
                ['uz' => '<p>Wax, wax-resin va resin ribbonlar farqi haqida.</p>'],
                null],
            [PostType::Case, 'logistika-ombori-tsd', PostStatus::Published, 30, ['uz', 'ru'],
                ['uz' => 'Logistika ombori: 24 ta TSD va yorliqlash', 'ru' => 'Логистический склад: 24 ТСД и маркировка'],
                ['uz' => '<p>Mijoz omborida qabul qilish va terish jarayonlarini avtomatlashtirdik: 24 ta maʼlumot yigʻish terminali va 6 ta etiketka printeri.</p><p>Natijada terish vaqti 40% ga qisqardi.</p>', 'ru' => '<p>Автоматизировали приёмку и отбор на складе клиента: 24 терминала сбора данных и 6 принтеров этикеток.</p>'],
                ['Logistika MChJ', CaseIndustry::Warehouse]],
            [PostType::Case, 'dorixona-tarmogi-kassalar', PostStatus::Published, 45, ['uz'],
                ['uz' => 'Dorixonalar tarmogʻi: 18 ta kassa joyi'],
                ['uz' => '<p>18 ta dorixonada POS-terminallar, chek printerlari va skanerlar oʻrnatildi, 1C bilan bogʻlandi.</p>'],
                [null, CaseIndustry::Pharmacy]],
            [PostType::Case, 'supermarket-tarozilar', PostStatus::Draft, 0, ['uz'],
                ['uz' => 'Supermarket: etiketka bosuvchi tarozilar'],
                ['uz' => '<p>Loyiha tavsifi tayyorlanmoqda.</p>'],
                ['Market Plus', CaseIndustry::Retail]],
            [PostType::News, 'narxlar-yangilandi', PostStatus::Published, 60, ['uz', 'ru', 'en'],
                ['uz' => 'Ribbon narxlari yangilandi', 'ru' => 'Обновлены цены на риббоны', 'en' => 'Ribbon prices updated'],
                ['uz' => '<p>1-noyabrdan ribbon narxlari yangilandi. Yangi narxlar katalogda.</p>', 'ru' => '<p>С 1 ноября обновлены цены на риббоны.</p>', 'en' => '<p>Ribbon prices are updated from 1 November.</p>'],
                null],
        ];

        foreach ($posts as $index => [$type, $slug, $status, $daysAgo, $complete, $titles, $bodies, $case]) {
            $scheduled = ($posts[$index][8] ?? null) === 'scheduled';
            $publishedAt = $status === PostStatus::Published ? ($scheduled ? now()->addDays($daysAgo)->setTime(9, 0) : now()->subDays($daysAgo)->setTime(10, 30)) : null;

            $post = Post::query()->create([
                'type' => $type,
                'slug' => $slug,
                'status' => $status,
                'published_at' => $publishedAt,
                'first_published_at' => $publishedAt !== null ? min($publishedAt, now()) : null,
                'client_name' => $case[0] ?? null,
                'industry' => $case[1] ?? null,
                'created_by' => $admin?->id,
                'updated_by' => $admin?->id,
            ]);

            foreach ($titles as $locale => $title) {
                $post->translations()->create([
                    'locale' => $locale,
                    'title' => $title,
                    'body' => in_array($locale, $complete, true) ? ($bodies[$locale] ?? null) : null,
                ]);
            }

            if ($index < 3 || $type === PostType::Case) {
                $post->update(['cover_image' => $this->picture(Post::directory($post->id).'/seed-cover.png', 1600, 900, [0x23, 0x26, 0x2B], $index)]);
            }
        }
    }

    private function publishPages(?User $admin): void
    {
        $russian = [
            'about' => ['О компании', '<p>MyLabel — поставщик оборудования для автоматической идентификации и автоматизации торговли в Узбекистане.</p>'],
            'delivery' => ['Доставка', '<p>По Ташкенту доставляем за 1–2 рабочих дня, в регионы — транспортными компаниями.</p>'],
            'contacts' => ['Контакты', '<p>Звоните или пишите в Telegram — менеджер ответит в рабочее время.</p>'],
        ];

        foreach ($russian as $key => [$title, $body]) {
            $page = Page::query()->where('key', $key)->first();

            if ($page === null || $page->translations()->where('locale', 'ru')->exists()) {
                continue;
            }

            $page->translations()->create(['locale' => 'ru', 'title' => $title, 'body' => $body]);
            $page->update(['status' => PageStatus::Published, 'updated_by' => $admin?->id]);
        }
    }

    /**
     * A 1×1 background-coloured PNG, written when GD is missing (a production server may not have it): the slide and
     * cover paths then point to a real file instead of a broken image, and the seed never stops half-way.
     */
    private const FALLBACK_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12P49vUTAAXCAt4BguTzAAAAAElFTkSuQmCC';

    /**
     * A plain placeholder picture (no text in it: the shop draws the title), stored on the public disk under $path.
     *
     * @param  array{int, int, int}  $colour
     */
    private function picture(string $path, int $width, int $height, array $colour, int $seed): string
    {
        if (! self::hasGd()) {
            Storage::disk('public')->put($path, (string) base64_decode(self::FALLBACK_PNG));

            return $path;
        }

        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 0xF6, 0xF5, 0xF2));
        $block = imagecolorallocate($image, ...$colour);
        imagefilledrectangle($image, (int) ($width * 0.5), (int) ($height * (0.15 + ($seed % 3) * 0.05)), (int) ($width * 0.92), (int) ($height * 0.85), $block);
        imagefilledellipse($image, (int) ($width * 0.3), (int) ($height * 0.5), (int) ($height * 0.5), (int) ($height * 0.5), imagecolorallocate($image, 0xDD, 0xDA, 0xD3));

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        Storage::disk('public')->put($path, $png);

        return $path;
    }

    /**
     * Whether GD can draw the pictures (a seam for the test that simulates a server without it).
     */
    public static function hasGd(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor') && ! app()->bound('seeding.without_gd');
    }
}
