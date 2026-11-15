<?php

/*
|--------------------------------------------------------------------------
| Public storefront (/)
|--------------------------------------------------------------------------
|
| Shop strings are in lang/{locale}/shop.php. Everything the CRM will manage later (Phase 4 "Website" group:
| theme, banners, pages) is read from settings with these values as the fallback.
|
*/

return [

    /*
    | Theme presets: each is a [data-theme] block of CSS custom properties in resources/css/shop.css. The active one
    | is the `shop.theme` setting (Setting::lookup); an unknown or missing value falls back to the default.
    */
    'themes' => ['mylabel', 'charcoal', 'slate'],

    'default_theme' => 'mylabel',

    /*
    | A few tokens of each theme (copied from resources/css/shop.css) for the CRM's small drawings: the Appearance
    | theme cards and the slide preview (S6). The shop itself reads only shop.css.
    */
    'theme_previews' => [
        'mylabel' => ['bg' => '#F6F5F2', 'surface' => '#FFFFFF', 'text' => '#23262B', 'text_2' => '#4A4E55', 'border' => '#DDDAD3', 'accent' => '#F26B1D', 'on_accent' => '#23262B', 'dark' => '#23262B', 'on_dark' => '#FFFFFF', 'on_dark_2' => '#C9CCD1', 'link' => '#C2500F', 'ph' => '#F1EEE8', 'badge_bg' => '#23262B', 'badge_fg' => '#FFFFFF'],
        'charcoal' => ['bg' => '#17191C', 'surface' => '#23262B', 'text' => '#F4F2EE', 'text_2' => '#C9CCD1', 'border' => '#3A3E45', 'accent' => '#F26B1D', 'on_accent' => '#17191C', 'dark' => '#0E1012', 'on_dark' => '#FFFFFF', 'on_dark_2' => '#C9CCD1', 'link' => '#FF9A5C', 'ph' => '#2C3036', 'badge_bg' => '#F4F2EE', 'badge_fg' => '#17191C'],
        'slate' => ['bg' => '#F3F5F8', 'surface' => '#FFFFFF', 'text' => '#1E2430', 'text_2' => '#485263', 'border' => '#D5DAE1', 'accent' => '#2563EB', 'on_accent' => '#FFFFFF', 'dark' => '#1E2430', 'on_dark' => '#FFFFFF', 'on_dark_2' => '#C7CEDA', 'link' => '#1D4ED8', 'ph' => '#EAEEF3', 'badge_bg' => '#1E2430', 'badge_fg' => '#FFFFFF'],
    ],

    /*
    | The language of the CRM's single-language category SEO fields (seo_title / seo_description / seo_keywords).
    | Category pages use them only in this locale; ru/en pages use the translated name instead. A fixed value, not
    | config('app.locale'), which App::setLocale() overwrites on every request.
    */
    'seo_content_locale' => 'uz',

    /*
    | Product JSON-LD (user, 2026-10-30): the Offer carries the Client price incl. VAT, valid for this many days from
    | today (app timezone, Asia/Tashkent). Products with no price get no Offer.
    */
    'json_ld_price_valid_days' => 30,

    'theme_setting' => 'shop.theme',

    /*
    | Shop phone when Settings → Company details has none (digits, as stored there).
    */
    'fallback_phone' => '998712000000',

    /*
    | Katalog mega menu (App\Services\Shop\Storefront::catalogMenu()). The whole tree is cached for this many
    | seconds; category and brand saves clear it at once, product counts may lag by up to this long.
    | menu_brand_limit: how many brands (most active products first) a group's panel lists.
    | menu_promos: top-level category slug => promo key; the card's text is lang shop.mega.promos.{key}. The
    | custom-label page doesn't exist yet, so its card is a placeholder link (no href) until it is built.
    */
    'menu_cache_seconds' => 300,

    /*
    | Icons a category may use (categories.icon; picked on the CRM Categories screen): the product-type symbols of
    | the shop icon sprite (resources/views/components/shop/icon-sprite.blade.php, "i-" + name). UI symbols (menu,
    | close, arrows…) are left out.
    */
    'category_icons' => [
        'scan', 'tsd', 'lprinter', 'label', 'ribbon', 'receipt', 'scale', 'pos', 'drawer', 'kiosk', 'counter',
        'validator', 'server', 'pc', 'cloud', 'software', 'barcode', 'parts', 'tools', 'calc', 'box', 'shield',
        'truck', 'link', 'briefcase', 'handshake',
    ],

    'menu_brand_limit' => 6,

    'menu_promos' => [
        'labels-ribbons' => 'custom_labels',
    ],

    /*
    | Label roll geometry (user, 2026-10-25; the mockup's values). A typed label "width" on the shop forms is the
    | total roll (liner) width, split equally between N columns across:
    | label width = (roll width - 2 x side_margin - (N - 1) x gap_across) / N. Used by App\Models\LabelSpec.
    */
    'label_geometry' => [
        'gap_across_mm' => 2,
        'side_margin_mm' => 1.5,
        'row_gap_mm' => 3,
        'min_label_width_mm' => 10,
        'min_columns' => 1,
        'max_columns' => 6,
    ],

    /*
    | SaaS calculator units (S3, App\Services\Pricing\SaasPricing): the unit a range resource is counted in. `label`
    | per language; ru/en may hold plural forms split by "|" (ru one|few|many, en one|other, Laravel's choice rules).
    | `summary` says how the configuration text names the value: label = "2 vCPU" (number + resource name),
    | unit = "5 foydalanuvchi" (number + unit), unit_label = "4 GB RAM" (number + unit + resource name).
    */
    /*
    | The SaaS product of the home banner's compact calculator and of the top-level SaaS category strip (S3,
    | App\Services\Shop\SaasShowcase). The banner hides when this product isn't visible, has no calculator or has no
    | preset that fits its rates.
    */
    'saas_banner_sku' => 'SAAS-VPS',

    /*
    | "Subscribe on Telegram" (S5, user 2026-11-04): the shop's Telegram news channel (https://t.me/…). Empty hides the
    | newsletter block and the footer link. Email signup is parked.
    */
    'telegram_channel_url' => env('SHOP_TELEGRAM_CHANNEL_URL'),

    'saas_units' => [
        'core' => ['label' => ['uz' => 'yadro', 'ru' => 'ядро|ядра|ядер', 'en' => 'core|cores'], 'summary' => 'label'],
        'GB' => ['label' => ['uz' => 'GB', 'ru' => 'ГБ', 'en' => 'GB'], 'summary' => 'unit_label'],
        'user' => ['label' => ['uz' => 'foydalanuvchi', 'ru' => 'пользователь|пользователя|пользователей', 'en' => 'user|users'], 'summary' => 'unit'],
        'db' => ['label' => ['uz' => 'baza', 'ru' => 'база|базы|баз', 'en' => 'database|databases'], 'summary' => 'unit'],
        'pcs' => ['label' => ['uz' => 'dona', 'ru' => 'шт.', 'en' => 'pcs'], 'summary' => 'unit_label'],
    ],

];
