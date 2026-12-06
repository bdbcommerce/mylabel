<?php

namespace Database\Seeders;

use App\Enums\AttributeType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OfferTemplate;
use App\Models\ProductAttribute;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\CompanyDetails;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The base data every environment gets (user 2026-12-05, production seeds base data only): the catalog structure
 * (59 categories with uz/ru/en names, icons, order, drawing setting and SEO title; the spec attributes and which
 * categories use them), the 30 brands, the number settings and one default offer template ("Standart tijorat
 * taklifi", uz/ru/en texts, no signatory name: the director from Settings → Company details is printed instead).
 *
 * Built without Faker or factories, so a server installed with `composer install --no-dev` can run it. Idempotent:
 * rows are found by slug / key / name and only missing ones are created; a value staff changed is never overwritten,
 * and a second run adds nothing. SampleDataSeeder (local / testing) builds its demo data on top of it.
 */
class BaseDataSeeder extends Seeder
{
    /**
     * Number settings (S12 purchasing, S13 supplier invoices, offers): key => value.
     *
     * @var array<string, int>
     */
    public const SETTINGS = [
        'purchase_orders.approval_threshold_uzs' => 50_000_000,
        'supplier_invoices.price_tolerance_pct' => 1,
        'supplier_invoices.qty_tolerance' => 0,
        'documents.default_vat_rate' => 12,
        'offers.default_validity_days' => 14,
        'offers.draft_archive_days' => 30,
        'offers.draft_delete_days' => 60,
    ];

    public const STANDARD_TEMPLATE = 'Standart tijorat taklifi';

    /**
     * Our legal entity (user 2026-12-06; the shop brand stays MyLabel). director_name stays empty: no director.
     *
     * @var array<string, string>
     */
    public const COMPANY_DETAILS = [
        'legal_name' => '"BDB COMMERCE AND SERVICE" MChJ',
        'address' => 'Toshkent sh., Mirzo Ulugʻbek tumani, Navnihol koʻchasi-3, 7-uy',
        'tax_id' => '309738079',
        'vat_code' => '303010196636',
        'oked' => '46900',
        'bank_name' => 'AJ «ANOR BANK»',
        'bank_account' => '20208000505552329001',
        'bank_mfo' => '01183',
        'phone' => '998951412040',
        'email' => 'info@mylabel.uz',
        'website' => 'mylabel.uz',
    ];

    /**
     * The standard offer template texts (uz / ru / en complete: title, payment terms and signatory position).
     *
     * @var array<string, array<string, string>>
     */
    public const STANDARD_TEXTS = [
        'uz' => [
            'title' => 'Tijorat taklifi',
            'intro' => 'Hurmatli hamkor! Soʻrovingizga javoban quyidagi tovarlar va xizmatlarni yetkazib berishni taklif qilamiz. Narxlar QQS bilan koʻrsatilgan.',
            'payment_terms' => '100% oldindan toʻlov, hisob-faktura sanasidan boshlab 5 bank kuni ichida.',
            'delivery' => 'Toʻlovdan keyin 3–5 ish kuni. Toshkent shahri boʻylab yetkazib berish bepul.',
            'warranty' => 'Skaner, TSD va printerlar uchun 12 oy; etiketka va ribbonlar uchun — sifat kafolati.',
            'footer' => 'Hamkorligingiz uchun rahmat!',
            'position' => 'Direktor',
        ],
        'ru' => [
            'title' => 'Коммерческое предложение',
            'intro' => 'Уважаемые партнёры! В ответ на ваш запрос предлагаем поставку следующих товаров и услуг. Цены указаны с учётом НДС.',
            'payment_terms' => '100% предоплата в течение 5 банковских дней с даты счёта-фактуры.',
            'delivery' => '3–5 рабочих дней после оплаты. Доставка по Ташкенту бесплатно.',
            'warranty' => '12 месяцев на сканеры, ТСД и принтеры; на этикетки и риббоны — гарантия качества.',
            'footer' => 'Благодарим за сотрудничество!',
            'position' => 'Директор',
        ],
        'en' => [
            'title' => 'Commercial offer',
            'intro' => 'Dear partner, in response to your request we are pleased to offer the following goods and services. Prices include VAT.',
            'payment_terms' => '100% prepayment within 5 banking days of the invoice date.',
            'delivery' => '3–5 working days after payment. Free delivery within Tashkent.',
            'warranty' => '12 months for scanners, mobile computers and printers; labels and ribbons carry a quality guarantee.',
            'footer' => 'Thank you for your business!',
            'position' => 'Director',
        ],
    ];

    /**
     * Brands: slug => [name, country of origin for its products (ISO alpha-2)].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const BRANDS = [
        'zebra' => ['Zebra', 'CN'], 'honeywell' => ['Honeywell', 'CN'], 'datalogic' => ['Datalogic', 'VN'],
        'sato' => ['Sato', 'MY'], 'citizen' => ['Citizen', 'JP'], 'urovo' => ['Urovo', 'CN'], 'meferi' => ['Meferi', 'CN'],
        'tsc' => ['TSC', 'TW'], 'godex' => ['Godex', 'TW'], 'xprinter' => ['Xprinter', 'CN'], 'argox' => ['Argox', 'TW'],
        'cas' => ['CAS', 'KR'], 'sunmi' => ['Sunmi', 'CN'], 'posiflex' => ['Posiflex', 'TW'], 'seagull' => ['Seagull', 'US'],
        'mylabel' => ['MyLabel', 'UZ'],
        // 2026-10-29: servers, PCs, banknote counters, bill validators.
        'dell' => ['Dell', 'CN'], 'hpe' => ['HPE', 'CN'], 'hp' => ['HP', 'CN'], 'lenovo' => ['Lenovo', 'CN'],
        'supermicro' => ['Supermicro', 'TW'], 'magner' => ['Magner', 'RU'], 'dors' => ['DORS', 'RU'],
        'cassida' => ['Cassida', 'CN'], 'glory' => ['Glory', 'JP'], 'cashcode' => ['CashCode', 'CA'],
        'jcm' => ['JCM', 'JP'], 'ict' => ['ICT', 'TW'], 'itl' => ['ITL', 'GB'], 'nri' => ['NRI', 'DE'],
    ];

    /**
     * Auto-ID taxonomy (user, 2026-10-24/25; restructured 2026-10-29): slug => [uz name, parent slug, storefront icon,
     * sort, ru name, en name]. The uz name is `name`; ru/en go to name_translations. "Chek printerlari" is a top-level
     * group holding receipt printers and receipt paper, as in the approved mockup.
     *
     * @var array<string, array{0: string, 1: ?string, 2: string, 3: int, 4: string, 5: string}>
     */
    public const CATEGORIES = [
        'scanners' => ['Shtrix-kod skanerlari', null, 'scan', 10, 'Сканеры штрихкода', 'Barcode scanners'],
        'handheld-scanners' => ['Qoʻl skanerlari', 'scanners', 'scan', 1, 'Ручные сканеры', 'Handheld scanners'],
        'wireless-scanners' => ['Simsiz skanerlar', 'scanners', 'scan', 2, 'Беспроводные сканеры', 'Wireless scanners'],
        'desktop-scanners' => ['Stol skanerlari', 'scanners', 'scan', 3, 'Настольные сканеры', 'Desktop scanners'],
        'ring-scanners' => ['Halqa skanerlar', 'scanners', 'scan', 4, 'Сканеры-кольца', 'Ring scanners'],
        'tsd' => ['TSD (maʼlumot yigʻish terminallari)', null, 'tsd', 20, 'ТСД (терминалы сбора данных)', 'Mobile computers (TSD)'],
        'touch-tsd' => ['Sensorli TSD', 'tsd', 'tsd', 1, 'Сенсорные ТСД', 'Touch mobile computers'],
        'keypad-tsd' => ['Klaviaturali TSD', 'tsd', 'tsd', 2, 'ТСД с клавиатурой', 'Keypad mobile computers'],
        'label-printers' => ['Etiketka printerlari', null, 'lprinter', 30, 'Принтеры этикеток', 'Label printers'],
        'desktop-label-printers' => ['Stol printerlari', 'label-printers', 'lprinter', 1, 'Настольные принтеры', 'Desktop printers'],
        'industrial-label-printers' => ['Sanoat printerlari', 'label-printers', 'lprinter', 2, 'Промышленные принтеры', 'Industrial printers'],
        'mobile-label-printers' => ['Mobil printerlar', 'label-printers', 'lprinter', 3, 'Мобильные принтеры', 'Mobile printers'],
        'labels-ribbons' => ['Etiketka va ribbonlar', null, 'label', 40, 'Этикетки и риббоны', 'Labels and ribbons'],
        'thermal-labels' => ['Termoetiketkalar', 'labels-ribbons', 'label', 1, 'Термоэтикетки', 'Direct thermal labels'],
        'thermal-transfer-labels' => ['Termotransfer etiketkalar', 'labels-ribbons', 'label', 2, 'Термотрансферные этикетки', 'Thermal transfer labels'],
        'polypropylene-labels' => ['Polipropilen etiketkalar', 'labels-ribbons', 'label', 3, 'Полипропиленовые этикетки', 'Polypropylene labels'],
        'ribbons' => ['Ribbonlar', 'labels-ribbons', 'ribbon', 4, 'Риббоны', 'Ribbons'],
        'receipt' => ['Chek printerlari', null, 'receipt', 45, 'Чековые принтеры', 'Receipt printers'],
        'receipt-printers' => ['Printerlar', 'receipt', 'receipt', 1, 'Принтеры чеков', 'Printers'],
        'receipt-paper' => ['Chek lentasi', 'receipt', 'receipt', 2, 'Чековая лента', 'Receipt paper'],
        'scales' => ['Etiketka tarozilari', null, 'scale', 50, 'Весы с печатью этикеток', 'Label scales'],
        'label-printing-scales' => ['Etiketka chop etadigan tarozilar', 'scales', 'scale', 1, 'Весы с печатью этикеток', 'Label printing scales'],
        'retail-scales' => ['Oddiy savdo tarozilari', 'scales', 'scale', 2, 'Торговые весы', 'Retail scales'],
        'pos' => ['POS-kompyuterlar va monobloklar', null, 'pos', 60, 'POS-компьютеры и моноблоки', 'POS computers and all-in-ones'],
        'pos-monoblocks' => ['POS-monobloklar', 'pos', 'pos', 1, 'POS-моноблоки', 'POS all-in-ones'],
        'mobile-pos' => ['Mobil POS-terminallar', 'pos', 'pos', 2, 'Мобильные POS-терминалы', 'Mobile POS terminals'],
        'pos-peripherals' => ['POS periferiya', null, 'drawer', 70, 'POS-периферия', 'POS peripherals'],
        'cash-drawers' => ['Pul qutilari', 'pos-peripherals', 'drawer', 1, 'Денежные ящики', 'Cash drawers'],
        'customer-displays' => ['Xaridor displeylari', 'pos-peripherals', 'drawer', 2, 'Дисплеи покупателя', 'Customer displays'],
        'stands-cables' => ['Stendlar va kabellar', 'pos-peripherals', 'drawer', 3, 'Подставки и кабели', 'Stands and cables'],
        'kiosks' => ['Self-servis kiosklar', null, 'kiosk', 72, 'Киоски самообслуживания', 'Self-service kiosks'],
        'self-checkouts' => ['Self-checkout kassalar', 'kiosks', 'kiosk', 1, 'Кассы самообслуживания', 'Self-checkouts'],
        'order-kiosks' => ['Info va buyurtma kiosklari', 'kiosks', 'kiosk', 2, 'Информационные киоски и киоски заказа', 'Info and ordering kiosks'],
        'payment-kiosks' => ['Toʻlov terminallari', 'kiosks', 'kiosk', 3, 'Платёжные терминалы', 'Payment kiosks'],
        'counters' => ['Pul sanash mashinalari', null, 'counter', 74, 'Счётчики банкнот', 'Banknote counters'],
        'banknote-counters' => ['Pul sanagichlar', 'counters', 'counter', 1, 'Счётчики банкнот', 'Banknote counters'],
        'banknote-sorters' => ['Saralagichlar va qiymat sanagichlar', 'counters', 'counter', 2, 'Сортировщики и счётчики номинала', 'Sorters and value counters'],
        'validators' => ['Kupyura qabul qilgichlar', null, 'validator', 76, 'Купюроприёмники', 'Bill validators'],
        'bill-validators' => ['Kupyura validatorlari', 'validators', 'validator', 1, 'Купюроприёмники', 'Bill validators'],
        'coin-acceptors' => ['Tanga qabul qilgichlar', 'validators', 'validator', 2, 'Монетоприёмники', 'Coin acceptors'],
        'servers' => ['Serverlar', null, 'server', 78, 'Серверы', 'Servers'],
        'rack-servers' => ['Rack serverlar', 'servers', 'server', 1, 'Стоечные серверы', 'Rack servers'],
        'tower-servers' => ['Tower serverlar', 'servers', 'server', 2, 'Серверы Tower', 'Tower servers'],
        'pcs' => ['Kompyuterlar va ishchi stansiyalar', null, 'pc', 80, 'Компьютеры и рабочие станции', 'PCs and workstations'],
        'office-pcs' => ['Ofis kompyuterlari', 'pcs', 'pc', 1, 'Офисные компьютеры', 'Office PCs'],
        'workstations' => ['Ishchi stansiyalar', 'pcs', 'pc', 2, 'Рабочие станции', 'Workstations'],
        'mini-pcs' => ['Mini PC va monobloklar', 'pcs', 'pc', 3, 'Мини-ПК и моноблоки', 'Mini PCs and all-in-ones'],
        'saas' => ['SaaS: bulutli serverlar', null, 'cloud', 82, 'SaaS: облачные серверы', 'SaaS: cloud servers'],
        'cloud-servers' => ['Bulutli serverlar (VPS)', 'saas', 'cloud', 1, 'Облачные серверы (VPS)', 'Cloud servers (VPS)'],
        'one-c-hosting' => ['1C hosting', 'saas', 'cloud', 2, 'Хостинг 1С', '1C hosting'],
        'cloud-backup' => ['Zaxira nusxa (backup)', 'saas', 'cloud', 3, 'Резервное копирование', 'Cloud backup'],
        'spare-parts' => ['Ehtiyot qismlar va aksessuarlar', null, 'parts', 90, 'Запчасти и аксессуары', 'Spare parts and accessories'],
        'printheads' => ['Printheadlar', 'spare-parts', 'parts', 1, 'Печатающие головки', 'Printheads'],
        'platen-rollers' => ['Platen roller (val)', 'spare-parts', 'parts', 2, 'Прижимные валы', 'Platen rollers'],
        'batteries' => ['Akkumulyatorlar', 'spare-parts', 'parts', 3, 'Аккумуляторы', 'Batteries'],
        'cradles-holsters' => ['Kredl va koburalar', 'spare-parts', 'parts', 4, 'Подставки и кобуры', 'Cradles and holsters'],
        'software-service' => ['Dasturlar va servis', null, 'software', 100, 'Программы и сервис', 'Software and services'],
        'label-software' => ['Etiketka dizayni dasturlari', 'software-service', 'software', 1, 'Программы для дизайна этикеток', 'Label design software'],
        'services' => ['Servis xizmatlari', 'software-service', 'tools', 2, 'Сервисные услуги', 'Services'],
    ];

    /**
     * Spec attribute definitions: key => [type, unit, labels [uz, ru, en], options [code => [uz, ru, en]] or null,
     * spec_field or null]. spec_field attributes read the typed label printer / label / ribbon specs.
     *
     * @var array<string, array{0: AttributeType, 1: ?string, 2: list<string>, 3: ?array<string, list<string>>, 4: ?string}>
     */
    public const ATTRIBUTES = [
        'scan_type' => [AttributeType::Select, null, ['Oʻqish turi', 'Тип считывания', 'Scan type'], ['1d' => ['1D', '1D', '1D'], '2d' => ['2D', '2D', '2D']], null],
        'connection' => [AttributeType::Select, null, ['Ulanish', 'Подключение', 'Connection'], ['wired' => ['Simli', 'Проводной', 'Wired'], 'wireless' => ['Simsiz', 'Беспроводной', 'Wireless']], null],
        'form_factor' => [AttributeType::Select, null, ['Shakli', 'Форм-фактор', 'Form factor'], ['handheld' => ['Qoʻl', 'Ручной', 'Handheld'], 'desktop' => ['Stol', 'Настольный', 'Desktop'], 'ring' => ['Halqa', 'Кольцевой', 'Ring']], null],
        'ip_rating' => [AttributeType::Select, null, ['Himoya darajasi', 'Степень защиты', 'Ingress protection'], ['ip40' => ['IP40', 'IP40', 'IP40'], 'ip42' => ['IP42', 'IP42', 'IP42'], 'ip52' => ['IP52', 'IP52', 'IP52'], 'ip64' => ['IP64', 'IP64', 'IP64'], 'ip65' => ['IP65', 'IP65', 'IP65'], 'ip67' => ['IP67', 'IP67', 'IP67']], null],
        'os' => [AttributeType::Select, null, ['Operatsion tizim', 'Операционная система', 'Operating system'], ['android_9' => ['Android 9', 'Android 9', 'Android 9'], 'android_10' => ['Android 10', 'Android 10', 'Android 10'], 'android_11' => ['Android 11', 'Android 11', 'Android 11'], 'android_12' => ['Android 12', 'Android 12', 'Android 12'], 'windows_10_iot' => ['Windows 10 IoT', 'Windows 10 IoT', 'Windows 10 IoT']], null],
        'screen_inch' => [AttributeType::Number, 'inch', ['Ekran', 'Экран', 'Screen'], null, null],
        'scan_engine' => [AttributeType::Text, null, ['Skaner moduli', 'Сканирующий модуль', 'Scan engine'], null, null],
        'input' => [AttributeType::Select, null, ['Kiritish', 'Ввод', 'Input'], ['touch' => ['Sensorli', 'Сенсорный', 'Touch'], 'keypad' => ['Klaviatura', 'Клавиатура', 'Keypad']], null],
        'battery_mah' => [AttributeType::Number, 'mah', ['Batareya', 'Аккумулятор', 'Battery'], null, null],
        'print_method' => [AttributeType::Select, null, ['Chop etish usuli', 'Способ печати', 'Print method'], ['direct_thermal' => ['Termo', 'Термо', 'Direct thermal'], 'thermal_transfer' => ['Termotransfer', 'Термотрансфер', 'Thermal transfer']], 'printer.print_method'],
        'dpi' => [AttributeType::Number, 'dpi', ['Ruxsat', 'Разрешение', 'Resolution'], null, 'printer.dpi'],
        'print_width' => [AttributeType::Number, 'mm', ['Maks. chop etish kengligi', 'Макс. ширина печати', 'Max print width'], null, 'printer.max_print_width_mm'],
        'printer_class' => [AttributeType::Select, null, ['Turi', 'Класс', 'Class'], ['desktop' => ['Stol', 'Настольный', 'Desktop'], 'industrial' => ['Sanoat', 'Промышленный', 'Industrial'], 'mobile' => ['Mobil', 'Мобильный', 'Mobile']], null],
        'interfaces' => [AttributeType::Multiselect, null, ['Interfeyslar', 'Интерфейсы', 'Interfaces'], ['usb' => ['USB', 'USB', 'USB'], 'ethernet' => ['Ethernet', 'Ethernet', 'Ethernet'], 'bluetooth' => ['Bluetooth', 'Bluetooth', 'Bluetooth'], 'wifi' => ['Wi-Fi', 'Wi-Fi', 'Wi-Fi'], 'rs232' => ['RS-232', 'RS-232', 'RS-232'], 'rj11' => ['RJ-11', 'RJ-11', 'RJ-11']], null],
        'label_width' => [AttributeType::Number, 'mm', ['Etiketka kengligi', 'Ширина этикетки', 'Label width'], null, 'label.width_mm'],
        'label_height' => [AttributeType::Number, 'mm', ['Etiketka balandligi', 'Высота этикетки', 'Label height'], null, 'label.height_mm'],
        'label_columns' => [AttributeType::Number, null, ['Ustunlar', 'Рядов (колонок)', 'Columns across'], null, 'label.columns'],
        'roll_width' => [AttributeType::Number, 'mm', ['Rulon kengligi', 'Ширина рулона', 'Roll width'], null, 'label.roll_width_mm'],
        'label_material' => [AttributeType::Select, null, ['Material', 'Материал', 'Material'], ['thermal' => ['Termo', 'Термо', 'Direct thermal'], 'thermal_transfer_paper' => ['Termotransfer (qogʻoz)', 'Термотрансфер (бумага)', 'Thermal transfer (paper)'], 'polypropylene' => ['Polipropilen', 'Полипропилен', 'Polypropylene']], 'label.material'],
        'label_core' => [AttributeType::Number, 'mm', ['Vtulka', 'Втулка', 'Core'], null, 'label.core_mm'],
        'labels_per_roll' => [AttributeType::Number, null, ['Rulonda', 'В рулоне', 'Labels per roll'], null, 'label.labels_per_roll'],
        'ribbon_type' => [AttributeType::Select, null, ['Ribbon turi', 'Тип риббона', 'Ribbon type'], ['wax' => ['Wax', 'Wax', 'Wax'], 'wax_resin' => ['Wax-resin', 'Wax-resin', 'Wax-resin'], 'resin' => ['Resin', 'Resin', 'Resin']], 'ribbon.type'],
        'ribbon_width' => [AttributeType::Number, 'mm', ['Kengligi', 'Ширина', 'Width'], null, 'ribbon.width_mm'],
        'ribbon_length' => [AttributeType::Number, 'm', ['Uzunligi', 'Длина', 'Length'], null, 'ribbon.length_m'],
        'ribbon_winding' => [AttributeType::Select, null, ['Oʻralish (IN/OUT)', 'Намотка (IN/OUT)', 'Winding (IN/OUT)'], ['in' => ['IN', 'IN', 'IN'], 'out' => ['OUT', 'OUT', 'OUT']], 'ribbon.winding'],
        'paper_width' => [AttributeType::Select, null, ['Chek kengligi', 'Ширина чека', 'Paper width'], ['58' => ['58 mm', '58 мм', '58 mm'], '80' => ['80 mm', '80 мм', '80 mm']], null],
        // S11b receipt-roll spec (receipt_roll_specs), attached to Chek lentasi.
        'receipt_paper_width' => [AttributeType::Number, 'mm', ['Qogʻoz eni', 'Ширина бумаги', 'Paper width'], null, 'receipt.paper_width_mm'],
        'receipt_length' => [AttributeType::Number, 'm', ['Rulon uzunligi', 'Длина рулона', 'Roll length'], null, 'receipt.length_m'],
        'receipt_core' => [AttributeType::Number, 'mm', ['Vtulka', 'Втулка', 'Core'], null, 'receipt.core_mm'],
        'receipt_diameter' => [AttributeType::Number, 'mm', ['Rulon diametri', 'Диаметр рулона', 'Roll diameter'], null, 'receipt.outer_diameter_mm'],
        'receipt_paper_type' => [AttributeType::Select, null, ['Qogʻoz turi', 'Тип бумаги', 'Paper type'], ['thermal' => ['Termo', 'Термо', 'Thermal'], 'offset' => ['Oddiy (ofset)', 'Обычная (офсет)', 'Plain (offset)']], 'receipt.paper_type'],
        'cutter' => [AttributeType::Boolean, null, ['Avtokesgich', 'Автоотрезчик', 'Auto cutter'], null, null],
        'print_speed' => [AttributeType::Number, 'mm_s', ['Tezlik', 'Скорость', 'Speed'], null, null],
        'max_weight' => [AttributeType::Number, 'kg', ['Maks. ogʻirlik', 'Макс. вес', 'Max weight'], null, null],
        'prints_labels' => [AttributeType::Boolean, null, ['Etiketka chop etadi', 'Печатает этикетки', 'Prints labels'], null, null],
        'pos_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['monoblock' => ['Monoblok', 'Моноблок', 'All-in-one'], 'mobile_terminal' => ['Mobil terminal', 'Мобильный терминал', 'Mobile terminal']], null],
        'peripheral_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['cash_drawer' => ['Pul qutisi', 'Денежный ящик', 'Cash drawer'], 'customer_display' => ['Xaridor displeyi', 'Дисплей покупателя', 'Customer display'], 'stand' => ['Stend', 'Подставка', 'Stand'], 'cable' => ['Kabel', 'Кабель', 'Cable']], null],
        'part_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['printhead' => ['Printhead', 'Печатающая головка', 'Printhead'], 'platen_roller' => ['Platen roller', 'Прижимной вал', 'Platen roller'], 'battery' => ['Akkumulyator', 'Аккумулятор', 'Battery'], 'cradle' => ['Kredl', 'Подставка-зарядка', 'Cradle'], 'holster' => ['Kobura', 'Кобура', 'Holster']], null],
        'software_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['license' => ['Litsenziya', 'Лицензия', 'License'], 'service' => ['Xizmat', 'Услуга', 'Service']], null],
        // 2026-10-29 categories: kiosks, banknote counters, bill validators, servers, PCs, SaaS.
        'kiosk_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['self_checkout' => ['Self-checkout', 'Касса самообслуживания', 'Self-checkout'], 'order_kiosk' => ['Info / buyurtma', 'Инфо / заказ', 'Info / ordering'], 'payment_kiosk' => ['Toʻlov terminali', 'Платёжный терминал', 'Payment kiosk']], null],
        'payment_methods' => [AttributeType::Multiselect, null, ['Toʻlov qabul qilish', 'Приём оплаты', 'Accepts payment'], ['cash' => ['Naqd', 'Наличные', 'Cash'], 'card' => ['Karta', 'Карта', 'Card'], 'qr' => ['QR', 'QR', 'QR']], null],
        'counter_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['counter' => ['Sanagich', 'Счётчик', 'Counter'], 'value_sorter' => ['Saralagich / qiymat', 'Сортировщик / номинал', 'Sorter / value counter']], null],
        'count_speed' => [AttributeType::Number, 'notes_min', ['Sanash tezligi', 'Скорость пересчёта', 'Counting speed'], null, null],
        'detection' => [AttributeType::Multiselect, null, ['Qalbakilikni aniqlash', 'Детекция подлинности', 'Counterfeit detection'], ['uv' => ['UV', 'UV', 'UV'], 'mg' => ['MG', 'MG', 'MG'], 'ir' => ['IR', 'IR', 'IR'], 'cis' => ['CIS', 'CIS', 'CIS']], null],
        'value_counting' => [AttributeType::Boolean, null, ['Qiymat boʻyicha sanash', 'Пересчёт по номиналу', 'Value counting'], null, null],
        'validator_type' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['bill' => ['Kupyura validatori', 'Купюроприёмник', 'Bill validator'], 'coin' => ['Tanga qabul qilgich', 'Монетоприёмник', 'Coin acceptor']], null],
        'cassette_capacity' => [AttributeType::Number, 'notes', ['Kassetaga sigʻimi', 'Ёмкость кассеты', 'Cassette capacity'], null, null],
        'validator_protocols' => [AttributeType::Multiselect, null, ['Interfeys', 'Интерфейс', 'Interface'], ['ccnet' => ['CCNET', 'CCNET', 'CCNET'], 'id003' => ['ID-003', 'ID-003', 'ID-003'], 'cctalk' => ['ccTalk', 'ccTalk', 'ccTalk'], 'ssp' => ['SSP', 'SSP', 'SSP'], 'mdb' => ['MDB', 'MDB', 'MDB'], 'pulse' => ['Pulse', 'Pulse', 'Pulse'], 'rs232' => ['RS-232', 'RS-232', 'RS-232'], 'usb' => ['USB', 'USB', 'USB']], null],
        'currencies' => [AttributeType::Multiselect, null, ['Valyuta', 'Валюта', 'Currency'], ['uzs' => ['UZS', 'UZS', 'UZS'], 'usd' => ['USD', 'USD', 'USD'], 'eur' => ['EUR', 'EUR', 'EUR'], 'rub' => ['RUB', 'RUB', 'RUB']], null],
        'server_form_factor' => [AttributeType::Select, null, ['Form-faktor', 'Форм-фактор', 'Form factor'], ['rack_1u' => ['Rack 1U', 'Стойка 1U', 'Rack 1U'], 'rack_2u' => ['Rack 2U', 'Стойка 2U', 'Rack 2U'], 'tower' => ['Tower', 'Tower', 'Tower']], null],
        'cpu_sockets' => [AttributeType::Number, null, ['Protsessor soketlari', 'Процессорных сокетов', 'CPU sockets'], null, null],
        'cpu' => [AttributeType::Text, null, ['Protsessor', 'Процессор', 'Processor'], null, null],
        'max_ram_gb' => [AttributeType::Number, 'gb', ['Maks. RAM', 'Макс. ОЗУ', 'Max RAM'], null, null],
        'drive_bays' => [AttributeType::Number, null, ['Disk joylari', 'Отсеков для дисков', 'Drive bays'], null, null],
        'pc_class' => [AttributeType::Select, null, ['Turi', 'Тип', 'Type'], ['office' => ['Ofis', 'Офисный', 'Office'], 'workstation' => ['Ishchi stansiya', 'Рабочая станция', 'Workstation'], 'mini' => ['Mini PC / monoblok', 'Мини-ПК / моноблок', 'Mini PC / all-in-one']], null],
        'ram_gb' => [AttributeType::Number, 'gb', ['RAM', 'ОЗУ', 'RAM'], null, null],
        'storage' => [AttributeType::Text, null, ['Disk', 'Накопитель', 'Storage'], null, null],
        'pc_form' => [AttributeType::Select, null, ['Korpus', 'Корпус', 'Case'], ['sff' => ['SFF (kichik korpus)', 'SFF (компактный)', 'SFF (small form factor)'], 'tower' => ['Tower', 'Tower', 'Tower'], 'mini' => ['Mini PC', 'Мини-ПК', 'Mini PC'], 'aio' => ['Monoblok', 'Моноблок', 'All-in-one']], null],
        'saas_service' => [AttributeType::Select, null, ['Xizmat turi', 'Тип услуги', 'Service'], ['vps' => ['VPS', 'VPS', 'VPS'], 'one_c_hosting' => ['1C hosting', 'Хостинг 1С', '1C hosting'], 'backup' => ['Backup', 'Бэкап', 'Backup']], null],
        'datacenter' => [AttributeType::Text, null, ['Data-markaz', 'Дата-центр', 'Data centre'], null, null],
    ];

    /**
     * Attributes per category, in display order: key => filterable. Sub-categories inherit their parent's.
     *
     * @var array<string, array<string, bool>>
     */
    public const CATEGORY_ATTRIBUTES = [
        'scanners' => ['scan_type' => true, 'connection' => true, 'form_factor' => true, 'ip_rating' => true, 'interfaces' => false],
        'tsd' => ['os' => true, 'screen_inch' => true, 'scan_engine' => false, 'input' => true, 'ip_rating' => true, 'battery_mah' => false],
        'label-printers' => ['print_method' => true, 'dpi' => true, 'print_width' => true, 'printer_class' => true, 'interfaces' => true],
        'thermal-labels' => ['label_width' => true, 'label_height' => true, 'label_columns' => true, 'roll_width' => false, 'label_material' => true, 'label_core' => true, 'labels_per_roll' => true],
        'thermal-transfer-labels' => ['label_width' => true, 'label_height' => true, 'label_columns' => true, 'roll_width' => false, 'label_material' => true, 'label_core' => true, 'labels_per_roll' => true],
        'polypropylene-labels' => ['label_width' => true, 'label_height' => true, 'label_columns' => true, 'roll_width' => false, 'label_material' => true, 'label_core' => true, 'labels_per_roll' => true],
        'ribbons' => ['ribbon_type' => true, 'ribbon_width' => true, 'ribbon_length' => true, 'ribbon_winding' => true],
        // Paper width: printers use the 58/80 select; receipt rolls their own spec field (one width per product, S11b).
        'receipt-printers' => ['paper_width' => true, 'interfaces' => true, 'cutter' => true, 'print_speed' => false],
        'receipt-paper' => ['receipt_paper_width' => true, 'receipt_length' => true, 'receipt_core' => false, 'receipt_diameter' => false, 'receipt_paper_type' => false],
        'scales' => ['max_weight' => true, 'prints_labels' => true, 'interfaces' => false],
        'pos' => ['pos_type' => true, 'screen_inch' => true, 'os' => true],
        'pos-peripherals' => ['peripheral_type' => true, 'interfaces' => false],
        'spare-parts' => ['part_type' => true],
        'software-service' => ['software_type' => true],
        'kiosks' => ['kiosk_type' => true, 'screen_inch' => true, 'payment_methods' => true, 'os' => false],
        'counters' => ['counter_type' => true, 'count_speed' => true, 'detection' => true, 'value_counting' => true],
        'validators' => ['validator_type' => true, 'cassette_capacity' => true, 'validator_protocols' => true, 'currencies' => true],
        'servers' => ['server_form_factor' => true, 'cpu_sockets' => true, 'cpu' => false, 'max_ram_gb' => true, 'drive_bays' => true],
        'pcs' => ['pc_class' => true, 'cpu' => true, 'ram_gb' => true, 'storage' => true, 'pc_form' => true],
        'saas' => ['saas_service' => true, 'datacenter' => false],
    ];

    /**
     * Categories whose products get auto-drawn images (S11b Q13); their sub-categories inherit. Others stay unset (off).
     *
     * @var list<string>
     */
    public const DRAWING_CATEGORIES = ['labels-ribbons', 'receipt-paper'];

    public function run(): void
    {
        $admin = User::query()->role('admin')->orderBy('id')->first();

        DB::transaction(function () use ($admin): void {
            $this->seedBrands();
            $this->seedCategories();
            $this->seedSettings($admin);
            $this->seedOfferTemplate($admin);
            $this->seedCompanyDetails($admin);
        });
    }

    /**
     * Fills the empty fields of Settings → Company details (CompanyDetails::save, its keys): a value staff typed is never
     * overwritten. No director (user 2026-12-06): the documents then print no director name.
     */
    private function seedCompanyDetails(?User $admin): void
    {
        // The seeders run without model events: the lookup cache is cleared by hand, before reading and after saving.
        Cache::forget(Setting::cacheKey(CompanyDetails::SETTING_KEY));
        $current = CompanyDetails::current()->values;
        $merged = collect(CompanyDetails::FIELDS)->keys()
            ->mapWithKeys(fn (string $field): array => [$field => filled($current[$field] ?? null) ? $current[$field] : (self::COMPANY_DETAILS[$field] ?? null)])
            ->all();

        if ($merged != collect(CompanyDetails::FIELDS)->keys()->mapWithKeys(fn (string $field): array => [$field => filled($current[$field] ?? null) ? $current[$field] : null])->all()) {
            CompanyDetails::save($merged, $admin);
            Cache::forget(Setting::cacheKey(CompanyDetails::SETTING_KEY));
        }
    }

    private function seedBrands(): void
    {
        foreach (self::BRANDS as $slug => [$name]) {
            Brand::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
        }
    }

    private function seedCategories(): void
    {
        $categories = [];

        foreach (self::CATEGORIES as $slug => [$name, $parentSlug, $icon, $sort, $nameRu, $nameEn]) {
            $categories[$slug] = Category::query()->firstOrCreate(['slug' => $slug], [
                'parent_id' => $parentSlug !== null ? $categories[$parentSlug]->id : null,
                'name' => $name, 'name_translations' => ['uz' => $name, 'ru' => $nameRu, 'en' => $nameEn], 'icon' => $icon, 'sort' => $sort, 'is_active' => true,
                'draw_images' => in_array($slug, self::DRAWING_CATEGORIES, true) ? true : null,
                'seo_title' => "{$name} — Toshkentda sotib olish",
            ]);
        }

        $locales = ['uz', 'ru', 'en'];
        $attributes = [];

        foreach (self::ATTRIBUTES as $key => [$type, $unit, $labels, $options, $specField]) {
            $attributes[$key] = ProductAttribute::query()->firstOrCreate(['key' => $key], [
                'type' => $type,
                'unit' => $unit,
                'labels' => array_combine($locales, $labels),
                'options' => $options === null ? null : collect($options)
                    ->map(fn (array $optionLabels, string|int $value): array => ['value' => (string) $value, 'labels' => array_combine($locales, $optionLabels)])
                    ->values()->all(),
                'spec_field' => $specField,
            ]);
        }

        // A link staff removed or re-ordered is left as it is once the category has any links.
        foreach (self::CATEGORY_ATTRIBUTES as $categorySlug => $keys) {
            $category = $categories[$categorySlug];

            if ($category->specAttributes()->exists()) {
                continue;
            }

            $sort = 0;
            foreach ($keys as $key => $isFilterable) {
                $category->specAttributes()->attach($attributes[$key]->id, ['is_filterable' => $isFilterable, 'sort' => $sort += 10]);
            }
        }
    }

    private function seedSettings(?User $admin): void
    {
        foreach (self::SETTINGS as $key => $value) {
            $setting = Setting::query()->firstOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $admin?->id]);

            if ($setting->wasRecentlyCreated) {
                // The seeders run without model events, so the lookup cache is cleared here.
                Cache::forget(Setting::cacheKey($key));
            }
        }
    }

    private function seedOfferTemplate(?User $admin): void
    {
        // Any template (renamed, hidden or deleted included) means the admin owns them now: nothing is added.
        if (OfferTemplate::withTrashed()->exists()) {
            return;
        }

        OfferTemplate::query()->create([
            'name' => self::STANDARD_TEMPLATE, 'accent_color' => '#1E3A8A', 'signatory_name' => null,
            'texts' => self::STANDARD_TEXTS, 'columns' => OfferTemplate::COLUMNS,
            'is_default' => true, 'is_active' => true, 'sort_order' => 1,
            'created_by' => $admin?->id, 'updated_by' => $admin?->id,
        ]);
    }
}
