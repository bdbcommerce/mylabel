<?php

namespace Database\Seeders;

use App\Enums\AddressType;
use App\Enums\AllocationSource;
use App\Enums\AttachmentKind;
use App\Enums\AttributeType;
use App\Enums\ClientInvoiceStatus;
use App\Enums\CompanyStatus;
use App\Enums\CompanyType;
use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\ContractType;
use App\Enums\DeliveryMethod;
use App\Enums\DeliveryShortReason;
use App\Enums\DeliveryStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentManualTask;
use App\Enums\EquipmentOrigin;
use App\Enums\EquipmentStatus;
use App\Enums\ExpenseAllocationMethod;
use App\Enums\GoodsReceiptExpenseType;
use App\Enums\GoodsReceiptRejectReason;
use App\Enums\GoodsReceiptStatus;
use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\KpiCode;
use App\Enums\LabelMaterial;
use App\Enums\LeadKind;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\MatchState;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PaperType;
use App\Enums\PaymentDirection;
use App\Enums\PaymentMethod;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\PriceSource;
use App\Enums\PrintMethod;
use App\Enums\ProductBadge;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Enums\ReservationStatus;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use App\Enums\SerialConflictKind;
use App\Enums\ServiceApprovalMethod;
use App\Enums\ServiceBilling;
use App\Enums\ServiceItemKind;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Enums\StatusChangeSource;
use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Enums\TaskStatus;
use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramMessageType;
use App\Enums\TelegramSource;
use App\Enums\TenderLostReason;
use App\Enums\TenderStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DocumentSequence;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptItem;
use App\Models\IntegrationLog;
use App\Models\LabelSpec;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductCompatibility;
use App\Models\PurchaseOrder;
use App\Models\Refund;
use App\Models\SalesContract;
use App\Models\ServiceTicket;
use App\Models\Setting;
use App\Models\StockReservation;
use App\Models\SupplierInvoice;
use App\Models\SupplierProductAlias;
use App\Models\SyncCursor;
use App\Models\Task;
use App\Models\TelegramAccount;
use App\Models\TelegramBusinessConnection;
use App\Models\TelegramConversation;
use App\Models\TelegramConversationRead;
use App\Models\TelegramMessage;
use App\Models\Tender;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Documents\ContractNumberFormat;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\OfferPublicLink;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\ReceiptExpenseAllocator;
use App\Services\Documents\SalesContracts;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiReconciler;
use App\Services\Kpi\KpiScoring;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\PaymentAllocations;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\SaasPricing;
use App\Services\Pricing\StockAvailability;
use App\Services\ServiceTickets\ServiceSettings;
use App\Services\ServiceTickets\ServiceTicketLines;
use App\Services\Settings\CompanyDetails;
use App\Services\Shop\Slug;
use BackedEnum;
use Carbon\CarbonInterface;
use Database\Factories\OfferTemplateFactory;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Local-only demo data for MyLabel, a Tashkent Auto-ID / retail automation
 * reseller: ~110 catalog products in a two-level category tree with uz/ru/en
 * names (barcode scanners, TSD, label printers, own-brand labels and ribbons,
 * receipt printers and paper, label scales, POS and peripherals, kiosks,
 * banknote counters, bill validators, servers, PCs, SaaS, spare parts,
 * software and services) with per-customer-type prices, 1C stock and the
 * CRM-owned specs (spec attributes per category, label printer / label /
 * ribbon specs, compatibility list), 25 client companies
 * across Uzbekistan plus suppliers, contacts, leads, tenders, tasks, price
 * agreements, ~40 offers and ~50 orders in every status (some orders from
 * accepted offers, some direct, some with backorder lines), and the curated
 * downstream chain (partial deliveries, client invoices and payments,
 * purchase orders incl. one USD import, goods receipts, supplier invoices,
 * equipment serials, service tickets).
 *
 * Every amount goes through DocumentTotals (VAT-inclusive, whole sum).
 * Offer/order numbers are issued by DocumentSequence in document-date order.
 * Randomness is seeded, so every run produces the same demo data.
 *
 * Needs RolePermissionSeeder and DevStaffSeeder first. Skips itself when
 * companies already exist, so it is safe to re-run.
 */
class SampleDataSeeder extends Seeder
{
    /**
     * Extra sales managers (beyond DevStaffSeeder's sales-manager@example.com) so client ownership can be spread.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const EXTRA_SALES_MANAGERS = [
        'sm2' => ['sales-manager-2@example.com', 'Dilnoza Hamidova'],
        'sm3' => ['sales-manager-3@example.com', 'Sherzod Qosimov'],
    ];

    /**
     * Customer types (user, 2026-10-17): one fixed price per product per type, no quantity tiers.
     * code => [name, is default, factor applied to the 1C base price].
     *
     * @var array<string, array{0: string, 1: bool, 2: float}>
     */
    private const PRICE_TYPES = [
        'client' => ['Mijoz', true, 1.00],
        'integrator' => ['Dasturiy integrator', false, 0.95],
        'dealer' => ['Diler', false, 0.90],
    ];

    /**
     * Brands: slug => [name, country of origin for its products (ISO alpha-2)].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const BRANDS = [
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
    private const CATEGORIES = [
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
     * Catalog (the approved storefront mockup's products): sku => [name, brand slug, category slug, kind,
     * base price UZS (VAT-inclusive, the Client price), warranty months, on hand (null = not stocked)].
     *
     * @var array<string, array{0: string, 1: ?string, 2: string, 3: ProductKind, 4: int, 5: ?int, 6: ?int}>
     */
    private const PRODUCTS = [
        // Scanners
        '1470G2D-2USB-1-R' => ['Honeywell Voyager 1470g', 'honeywell', 'handheld-scanners', ProductKind::Equipment, 1_350_000, 12, 24],
        'QD2590-BKK1S' => ['Datalogic QuickScan QD2590', 'datalogic', 'handheld-scanners', ProductKind::Equipment, 1_590_000, 12, 12],
        'DS2278-SR7U2100PRW' => ['Zebra DS2278', 'zebra', 'wireless-scanners', ProductKind::Equipment, 3_450_000, 12, 8],
        '7190G-2USBX-0' => ['Honeywell Orbit 7190g', 'honeywell', 'desktop-scanners', ProductKind::Equipment, 2_250_000, 12, 0],
        'RS51B0-TBSNWR' => ['Zebra RS5100 halqa skaner', 'zebra', 'ring-scanners', ProductKind::Equipment, 6_900_000, 12, 2],
        'GBT4500-BK-BTK1' => ['Datalogic Gryphon GBT4500', 'datalogic', 'wireless-scanners', ProductKind::Equipment, 4_200_000, 12, 5],
        // TSD
        'DT50-SH' => ['Urovo DT50', 'urovo', 'touch-tsd', ProductKind::Equipment, 4_900_000, 12, 10],
        'ME40K-2D' => ['Meferi ME40K', 'meferi', 'keypad-tsd', ProductKind::Equipment, 5_600_000, 12, 6],
        'TC210K-01A222-A6' => ['Zebra TC21', 'zebra', 'touch-tsd', ProductKind::Equipment, 7_800_000, 12, 4],
        'MC330X-GJ3EG4RW' => ['Zebra MC3300x', 'zebra', 'keypad-tsd', ProductKind::Equipment, 14_500_000, 12, 0],
        'RT40-S' => ['Urovo RT40', 'urovo', 'touch-tsd', ProductKind::Equipment, 6_200_000, 12, 3],
        // Label printers
        'ZD4A042-30EM00EZ' => ['Zebra ZD421t', 'zebra', 'desktop-label-printers', ProductKind::Equipment, 6_450_000, 12, 6],
        '99-065A101-00LF00' => ['TSC TE200', 'tsc', 'desktop-label-printers', ProductKind::Equipment, 2_750_000, 12, 3],
        '011-G50A02-000' => ['Godex G500', 'godex', 'desktop-label-printers', ProductKind::Equipment, 3_100_000, 12, 7],
        '011-G53A02-000' => ['Godex G530', 'godex', 'desktop-label-printers', ProductKind::Equipment, 3_650_000, 12, 4],
        'XP-365B-U' => ['Xprinter XP-365B', 'xprinter', 'desktop-label-printers', ProductKind::Equipment, 1_150_000, 12, 15],
        'ZT41142-T0E0000Z' => ['Zebra ZT411, 203 dpi', 'zebra', 'industrial-label-printers', ProductKind::Equipment, 22_500_000, 12, 0],
        'ZT41146-T0E0000Z' => ['Zebra ZT411, 600 dpi', 'zebra', 'industrial-label-printers', ProductKind::Equipment, 31_500_000, 12, 0],
        'CLS621IINEBXX' => ['Citizen CL-S621II', 'citizen', 'desktop-label-printers', ProductKind::Equipment, 4_800_000, 12, 3],
        'WWCLP2001' => ['Sato CL4NX Plus, 305 dpi', 'sato', 'industrial-label-printers', ProductKind::Equipment, 29_000_000, 12, 0],
        'ZQ52-AUE0000-00' => ['Zebra ZQ521 mobil printer', 'zebra', 'mobile-label-printers', ProductKind::Equipment, 9_800_000, 12, 1],
        '99-C2102-000' => ['Argox CP-2140EX', 'argox', 'desktop-label-printers', ProductKind::Equipment, 2_600_000, 12, 0],
        // Labels (own brand)
        'ML-TE-5840-700' => ['Termoetiketka 58×40 mm, 700 dona, vtulka 40 mm', 'mylabel', 'thermal-labels', ProductKind::Consumable, 32_000, null, 480],
        'ML-TE-4325-2000' => ['Termoetiketka 43×25 mm, 2000 dona, vtulka 40 mm', 'mylabel', 'thermal-labels', ProductKind::Consumable, 38_000, null, 260],
        'ML-TE-3020-2000' => ['Termoetiketka 30×20 mm, 2000 dona, vtulka 25 mm', 'mylabel', 'thermal-labels', ProductKind::Consumable, 29_000, null, 300],
        'ML-TE-100150-500' => ['Termoetiketka 100×150 mm, 500 dona, vtulka 40 mm', 'mylabel', 'thermal-labels', ProductKind::Consumable, 58_000, null, 220],
        'ML-TT-5840-2000' => ['Termotransfer etiketka 58×40 mm, qogʻoz, 2000 dona, vtulka 40 mm', 'mylabel', 'thermal-transfer-labels', ProductKind::Consumable, 64_000, null, 150],
        'ML-PP-10050-1000' => ['Polipropilen etiketka 100×50 mm, oq, 1000 dona, vtulka 76 mm', 'mylabel', 'polypropylene-labels', ProductKind::Consumable, 145_000, null, 0],
        'ML-TE-5830-1000' => ['Termoetiketka 58×30 mm, 1000 dona, vtulka 40 mm', 'mylabel', 'thermal-labels', ProductKind::Consumable, 30_000, null, 340],
        'ML-TE-3020-3X' => ['Termoetiketka 30×20 mm, 3 ustun (rulon 97 mm), 6000 dona, vtulka 40 mm', 'mylabel', 'thermal-labels', ProductKind::Consumable, 69_000, null, 90],
        'ML-TT-100150-1000' => ['Termotransfer etiketka 100×150 mm, qogʻoz, 1000 dona, vtulka 76 mm', 'mylabel', 'thermal-transfer-labels', ProductKind::Consumable, 125_000, null, 60],
        // Ribbons (own brand)
        'ML-RW-110300-O' => ['Ribbon wax 110 mm × 300 m, OUT', 'mylabel', 'ribbons', ProductKind::Consumable, 95_000, null, 320],
        'ML-RW-57300-O' => ['Ribbon wax 57 mm × 300 m, OUT', 'mylabel', 'ribbons', ProductKind::Consumable, 52_000, null, 180],
        'ML-RWR-110300-O' => ['Ribbon wax-resin 110 mm × 300 m, OUT', 'mylabel', 'ribbons', ProductKind::Consumable, 165_000, null, 90],
        'ML-RR-110300-O' => ['Ribbon resin 110 mm × 300 m, OUT', 'mylabel', 'ribbons', ProductKind::Consumable, 260_000, null, 0],
        'ML-RW-110450-O' => ['Ribbon wax 110 mm × 450 m, OUT, vtulka 25,4 mm', 'mylabel', 'ribbons', ProductKind::Consumable, 135_000, null, 70],
        'ML-RW-110300-I' => ['Ribbon wax 110 mm × 300 m, IN', 'mylabel', 'ribbons', ProductKind::Consumable, 95_000, null, 110],
        'ML-RWR-110360-O' => ['Ribbon wax-resin 110 mm × 360 m, OUT, vtulka 25,4 mm', 'mylabel', 'ribbons', ProductKind::Consumable, 185_000, null, 0],
        // Receipt printers and receipt paper
        'CTS310IIXEBX' => ['Citizen CT-S310II', 'citizen', 'receipt-printers', ProductKind::Equipment, 2_450_000, 12, 9],
        'XP-58IIH-U' => ['Xprinter XP-58IIH', 'xprinter', 'receipt-printers', ProductKind::Equipment, 420_000, 12, 30],
        'XP-T80Q-UL' => ['Xprinter XP-T80Q', 'xprinter', 'receipt-printers', ProductKind::Equipment, 890_000, 12, 14],
        'ML-RP-5830' => ['Chek lentasi 57 mm × 30 m, termo', 'mylabel', 'receipt-paper', ProductKind::Consumable, 3_500, null, 4_000],
        'ML-RP-8080' => ['Chek lentasi 80 mm × 80 m, termo', 'mylabel', 'receipt-paper', ProductKind::Consumable, 9_500, null, 2_500],
        // Scales
        'CL5000J-15IB' => ['CAS CL5000J-15IB', 'cas', 'label-printing-scales', ProductKind::Equipment, 9_800_000, 12, 3],
        'CL5000J-30IS' => ['CAS CL5000J-30IS', 'cas', 'label-printing-scales', ProductKind::Equipment, 10_400_000, 12, 0],
        'ERPLUS-15' => ['CAS ER Plus 15 kg', 'cas', 'retail-scales', ProductKind::Equipment, 1_850_000, 12, 11],
        // POS
        'T2S-156' => ['Sunmi T2s POS-monoblok, 15.6"', 'sunmi', 'pos-monoblocks', ProductKind::Equipment, 7_900_000, 12, 4],
        'V2S-PRT' => ['Sunmi V2s mobil POS-terminal', 'sunmi', 'mobile-pos', ProductKind::Equipment, 3_400_000, 12, 0],
        // POS peripherals
        'CR-4000' => ['Pul qutisi Posiflex CR-4000, 5 kupyura / 8 tanga', 'posiflex', 'cash-drawers', ProductKind::Equipment, 950_000, 12, 8],
        'PD-2800UE' => ['Xaridor displeyi Posiflex PD-2800', 'posiflex', 'customer-displays', ProductKind::Equipment, 1_250_000, 12, 0],
        'STND-15R03-000' => ['Skaner stendi Honeywell (Voyager 1470g uchun)', 'honeywell', 'stands-cables', ProductKind::SparePart, 260_000, 3, 20],
        'CBL-500-300-S00' => ['USB kabel Honeywell, 3 m (Voyager uchun)', 'honeywell', 'stands-cables', ProductKind::SparePart, 180_000, 3, 35],
        // Spare parts and accessories
        'ML-PH-ZD421-203' => ['Printhead Zebra ZD421t, 203 dpi', 'zebra', 'printheads', ProductKind::SparePart, 2_350_000, 3, 2],
        'ML-PR-ZD421' => ['Platen roller (val) Zebra ZD421t / ZD420t', 'zebra', 'platen-rollers', ProductKind::SparePart, 390_000, 3, 9],
        'ML-PH-TE200' => ['Printhead TSC TE200 / TE210, 203 dpi', 'tsc', 'printheads', ProductKind::SparePart, 1_150_000, 3, 5],
        'ML-PR-TE200' => ['Platen roller (val) TSC TE200 / TE210', 'tsc', 'platen-rollers', ProductKind::SparePart, 210_000, 3, 12],
        'ML-PH-ZT411-203' => ['Printhead Zebra ZT411, 203 dpi', 'zebra', 'printheads', ProductKind::SparePart, 4_900_000, 3, 0],
        'ML-PH-G500' => ['Printhead Godex G500, 203 dpi', 'godex', 'printheads', ProductKind::SparePart, 1_050_000, 3, 4],
        'BTRY-TC2Y-1XMA1-01' => ['Akkumulyator Zebra TC21 / TC26, 3 100 mAh', 'zebra', 'batteries', ProductKind::SparePart, 690_000, 3, 10],
        'CRD-TC2Y-BS1CO-01' => ['Kredl Zebra TC21 / TC26, 1 slot (zaryadlash)', 'zebra', 'cradles-holsters', ProductKind::SparePart, 1_450_000, 3, 0],
        'ML-HL-DT50' => ['Kobura Urovo DT50 uchun', 'urovo', 'cradles-holsters', ProductKind::SparePart, 150_000, null, 25],
        'ML-BT-DT50' => ['Akkumulyator Urovo DT50, 4 500 mAh', 'urovo', 'batteries', ProductKind::SparePart, 420_000, 3, 14],
        'BTRY-DS22EAB0E-00' => ['Akkumulyator Zebra DS2278', 'zebra', 'batteries', ProductKind::SparePart, 520_000, 3, 7],
        // Software and services
        'BTP-1' => ['BarTender Professional, 1 printer litsenziyasi', 'seagull', 'label-software', ProductKind::Service, 3_900_000, null, null],
        'P1109127' => ['ZebraDesigner 3 Professional', 'zebra', 'label-software', ProductKind::Service, 1_650_000, null, null],
        'ML-SRV-MARK-1' => ['«Asl belgisi» markirovkasini 1C bilan sozlash (1 ish joyi)', 'mylabel', 'services', ProductKind::Service, 1_200_000, null, null],
        'SRV-DIAG' => ['Diagnostika', null, 'services', ProductKind::Service, 150_000, null, null],
        'SRV-LABOUR' => ['Taʼmirlash ishi (1 soat)', null, 'services', ProductKind::Service, 250_000, null, null],
        'SRV-VISIT' => ['Mutaxassisning joyiga chiqishi (Toshkent)', null, 'services', ProductKind::Service, 200_000, null, null],
        'SRV-PRESALE' => ['Sotuvdan oldingi test va sozlash', null, 'services', ProductKind::Service, 100_000, null, null],
        'SRV-INSTALL' => ['Uskunani oʻrnatish va 1C bilan ulash', null, 'services', ProductKind::Service, 350_000, null, null],
        'SRV-MAINT' => ['Yillik texnik xizmat (1 qurilma)', null, 'services', ProductKind::Service, 1_200_000, null, null],
        // 2026-10-29 categories (approved mockup screens 12a–12f, 13a). Not used by the random sales documents
        // (DOCUMENT_CATEGORIES_EXCLUDED), so the demo offers/orders stay as they were.
        // Self-service kiosks
        'K2-24-ORD' => ['Sunmi K2 buyurtma kioski, 24"', 'sunmi', 'order-kiosks', ProductKind::Equipment, 36_500_000, 12, 1],
        'K2MINI-156' => ['Sunmi K2 MINI buyurtma kioski, 15.6"', 'sunmi', 'order-kiosks', ProductKind::Equipment, 18_900_000, 12, 0],
        'KS-7215-SC' => ['Posiflex KS-7215 self-checkout kassa, 15.6"', 'posiflex', 'self-checkouts', ProductKind::Equipment, 42_000_000, 12, null],
        'ML-KSK-PT19' => ['Toʻlov terminali PT-19, 19", kupyura validatori bilan', null, 'payment-kiosks', ProductKind::Equipment, 33_800_000, 12, null],
        // Banknote counters
        'MAG-35-2003' => ['Magner 35-2003 UV/MG', 'magner', 'banknote-counters', ProductKind::Equipment, 2_650_000, 12, 6],
        'DORS-750M1' => ['DORS 750 M1', 'dors', 'banknote-counters', ProductKind::Equipment, 3_900_000, 12, 4],
        'CAS-6650-UVMG' => ['Cassida 6650 UV/MG', 'cassida', 'banknote-counters', ProductKind::Equipment, 2_300_000, 12, 8],
        'MAG-175F' => ['Magner 175F qiymat sanagich', 'magner', 'banknote-sorters', ProductKind::Equipment, 24_500_000, 12, 0],
        'DORS-800M1' => ['DORS 800 M1 qiymat sanagich', 'dors', 'banknote-sorters', ProductKind::Equipment, 15_900_000, 12, null],
        'CAS-ZEUS' => ['Cassida Zeus qiymat sanagich', 'cassida', 'banknote-sorters', ProductKind::Equipment, 13_800_000, 12, 2],
        'GLR-USF51' => ['Glory USF-51 saralagich, 2+1 choʻntak', 'glory', 'banknote-sorters', ProductKind::Equipment, 78_000_000, 12, null],
        // Bill validators and coin acceptors
        'CC-SM-1000' => ['CashCode SM, 1 000 kupyura', 'cashcode', 'bill-validators', ProductKind::Equipment, 2_950_000, 12, 12],
        'JCM-IVZ-1000' => ['JCM iVIZION, 1 000 kupyura', 'jcm', 'bill-validators', ProductKind::Equipment, 7_400_000, 12, 0],
        'ICT-A7-600' => ['ICT A7, 600 kupyura', 'ict', 'bill-validators', ProductKind::Equipment, 2_200_000, 12, 7],
        'ITL-NV9-600' => ['ITL NV9 USB+, 600 kupyura', 'itl', 'bill-validators', ProductKind::Equipment, 3_600_000, 12, 3],
        'NRI-G13MFT' => ['NRI G-13.mft tanga qabul qilgich', 'nri', 'coin-acceptors', ProductKind::Equipment, 1_950_000, 12, null],
        // Servers
        'PER250-E2334-16-2T' => ['Dell PowerEdge R250', 'dell', 'rack-servers', ProductKind::Equipment, 24_900_000, 36, 0],
        'PER660XS-4410Y-64' => ['Dell PowerEdge R660xs', 'dell', 'rack-servers', ProductKind::Equipment, 96_500_000, 36, null],
        'SYS-110P-WTR' => ['Supermicro SuperServer SYS-110P-WTR', 'supermicro', 'rack-servers', ProductKind::Equipment, 54_000_000, 36, null],
        'P52560-421' => ['HPE ProLiant DL380 Gen11', 'hpe', 'rack-servers', ProductKind::Equipment, 148_000_000, 36, null],
        '7D76A01KEA' => ['Lenovo ThinkSystem SR650 V3', 'lenovo', 'rack-servers', ProductKind::Equipment, 139_000_000, 36, null],
        'PET150-E2314-16-1T' => ['Dell PowerEdge T150', 'dell', 'tower-servers', ProductKind::Equipment, 19_900_000, 36, 2],
        'P65093-421' => ['HPE ProLiant ML30 Gen11', 'hpe', 'tower-servers', ProductKind::Equipment, 22_400_000, 36, 1],
        // PCs and workstations
        'N010O7010SFF' => ['Dell OptiPlex 7010 SFF', 'dell', 'office-pcs', ProductKind::Equipment, 10_900_000, 36, 9],
        '6D3A3EA' => ['HP Pro Tower 290 G9', 'hp', 'office-pcs', ProductKind::Equipment, 6_450_000, 12, 14],
        '12DT0033RU' => ['Lenovo ThinkCentre M70s Gen 4', 'lenovo', 'office-pcs', ProductKind::Equipment, 9_200_000, 36, 5],
        '210-BCUQ-I7' => ['Dell Precision 3660 Tower', 'dell', 'workstations', ProductKind::Equipment, 25_800_000, 36, 0],
        '5F0E2EA' => ['HP Z2 G9 Tower', 'hp', 'workstations', ProductKind::Equipment, 27_400_000, 36, null],
        '30GS0043RU' => ['Lenovo ThinkStation P3 Tower', 'lenovo', 'workstations', ProductKind::Equipment, 39_500_000, 36, null],
        '12E3004BRU' => ['Lenovo ThinkCentre M70q Gen 4 Tiny', 'lenovo', 'mini-pcs', ProductKind::Equipment, 8_700_000, 36, 6],
        'N003O7410AIO' => ['Dell OptiPlex 7410 All-in-One, 23.8"', 'dell', 'mini-pcs', ProductKind::Equipment, 14_300_000, 36, 3],
        '6D3B6EA' => ['HP ProOne 440 G9 All-in-One, 23.8"', 'hp', 'mini-pcs', ProductKind::Equipment, 11_600_000, 12, 0],
        // SaaS: plain monthly products for now (the SaaS calculator is Phase 2c); the price is the entry configuration.
        'SAAS-VPS' => ['Bulutli server (VPS), 2 vCPU / 4 GB RAM / 80 GB SSD, 1 oy', null, 'cloud-servers', ProductKind::Service, 290_000, null, null],
        'SAAS-1C' => ['1C hosting (1C:Enterprise bulutda), 5 foydalanuvchi, 1 oy', null, 'one-c-hosting', ProductKind::Service, 590_000, null, null],
        'SAAS-BKP' => ['Bulutli zaxira nusxa (Backup), 200 GB, 1 oy', null, 'cloud-backup', ProductKind::Service, 180_000, null, null],
    ];

    /**
     * Categories whose products the random demo offers/orders never pick (2026-10-29 additions), so adding them didn't
     * change the seeded sales documents.
     *
     * @var list<string>
     */
    private const DOCUMENT_CATEGORIES_EXCLUDED = [
        'self-checkouts', 'order-kiosks', 'payment-kiosks', 'banknote-counters', 'banknote-sorters', 'bill-validators',
        'coin-acceptors', 'rack-servers', 'tower-servers', 'office-pcs', 'workstations', 'mini-pcs', 'cloud-servers',
        'one-c-hosting', 'cloud-backup',
    ];

    /**
     * SaaS calculator rates (S3, the mockup's PRICING_VPS / PRICING_1C / PRICING_BACKUP with ru/en labels): monthly
     * whole UZS incl. VAT. The shop "from" price (default configuration, 1 month) is cached in saas_from_price:
     * VPS 286 000, 1C hosting 590 000, Backup 180 000.
     *
     * @var array<string, array<string, mixed>>
     */
    private const SAAS_PRICING = [
        'SAAS-VPS' => [
            'resources' => [
                ['key' => 'vcpu', 'type' => 'range', 'label' => ['uz' => 'vCPU', 'ru' => 'vCPU', 'en' => 'vCPU'],
                    'hint' => ['uz' => 'Protsessor yadrolari. Sayt va kichik 1C uchun 2-4 yadro yetadi.', 'ru' => 'Ядра процессора. Для сайта и небольшой 1С хватит 2-4 ядер.', 'en' => 'Processor cores. 2-4 cores are enough for a website or a small 1C database.'],
                    'unit' => 'core', 'price' => 45_000, 'min' => 1, 'max' => 32, 'step' => 1, 'default' => 2],
                ['key' => 'ram', 'type' => 'range', 'label' => ['uz' => 'RAM', 'ru' => 'ОЗУ', 'en' => 'RAM'],
                    'hint' => ['uz' => 'Operativ xotira. 1C uchun har 10 foydalanuvchiga taxminan 8 GB.', 'ru' => 'Оперативная память. Для 1С примерно 8 ГБ на каждые 10 пользователей.', 'en' => 'Memory. For 1C, about 8 GB per 10 users.'],
                    'unit' => 'GB', 'price' => 25_000, 'min' => 2, 'max' => 128, 'step' => 2, 'default' => 4],
                ['key' => 'ssd', 'type' => 'range', 'label' => ['uz' => 'SSD', 'ru' => 'SSD', 'en' => 'SSD'],
                    'hint' => ['uz' => 'Disk hajmi: tizim, bazalar va fayllar uchun.', 'ru' => 'Объём диска: для системы, баз и файлов.', 'en' => 'Disk space for the system, databases and files.'],
                    'unit' => 'GB', 'price' => 1_200, 'min' => 40, 'max' => 2_000, 'step' => 20, 'default' => 80],
                ['key' => 'backup', 'type' => 'toggle', 'label' => ['uz' => 'Backup', 'ru' => 'Бэкап', 'en' => 'Backup'],
                    'hint' => ['uz' => 'Har kuni zaxira nusxa, 7 kun saqlanadi.', 'ru' => 'Ежедневная резервная копия, хранится 7 дней.', 'en' => 'Daily backup, kept for 7 days.'],
                    'price' => 60_000, 'default' => false],
                ['key' => 'os', 'type' => 'select', 'label' => ['uz' => 'Operatsion tizim', 'ru' => 'Операционная система', 'en' => 'Operating system'],
                    'options' => [
                        ['code' => 'linux', 'label' => ['uz' => 'Linux', 'ru' => 'Linux', 'en' => 'Linux'], 'price' => 0],
                        ['code' => 'win', 'label' => ['uz' => 'Windows Server', 'ru' => 'Windows Server', 'en' => 'Windows Server'], 'price' => 180_000],
                    ],
                    'default' => 'linux'],
            ],
            'periods' => [['months' => 1, 'discount' => 0], ['months' => 6, 'discount' => 5], ['months' => 12, 'discount' => 10]],
            'presets' => [
                ['key' => 'office', 'label' => ['uz' => 'Kichik ofis', 'ru' => 'Небольшой офис', 'en' => 'Small office'],
                    'values' => ['vcpu' => 2, 'ram' => 4, 'ssd' => 80, 'backup' => true, 'os' => 'linux']],
                ['key' => 'one_c_10', 'label' => ['uz' => '1C 10 foydalanuvchi', 'ru' => '1С на 10 пользователей', 'en' => '1C for 10 users'],
                    'values' => ['vcpu' => 4, 'ram' => 16, 'ssd' => 200, 'backup' => true, 'os' => 'win']],
                ['key' => 'web', 'label' => ['uz' => 'Web sayt', 'ru' => 'Веб-сайт', 'en' => 'Website'],
                    'values' => ['vcpu' => 2, 'ram' => 4, 'ssd' => 60, 'backup' => false, 'os' => 'linux']],
            ],
        ],
        'SAAS-1C' => [
            'resources' => [
                ['key' => 'users', 'type' => 'range', 'label' => ['uz' => 'Foydalanuvchilar', 'ru' => 'Пользователи', 'en' => 'Users'],
                    'hint' => ['uz' => 'Bir vaqtda 1C bilan ishlaydigan xodimlar soni.', 'ru' => 'Сколько сотрудников работают в 1С одновременно.', 'en' => 'How many staff work in 1C at the same time.'],
                    'unit' => 'user', 'price' => 95_000, 'min' => 1, 'max' => 100, 'step' => 1, 'default' => 5],
                ['key' => 'bases', 'type' => 'range', 'label' => ['uz' => '1C bazalari', 'ru' => 'Базы 1С', 'en' => '1C databases'],
                    'unit' => 'db', 'price' => 35_000, 'min' => 1, 'max' => 20, 'step' => 1, 'default' => 1],
                ['key' => 'disk', 'type' => 'range', 'label' => ['uz' => 'Disk', 'ru' => 'Диск', 'en' => 'Disk'],
                    'unit' => 'GB', 'price' => 1_500, 'min' => 10, 'max' => 500, 'step' => 10, 'default' => 20],
                ['key' => 'backup', 'type' => 'toggle', 'label' => ['uz' => 'Backup', 'ru' => 'Бэкап', 'en' => 'Backup'],
                    'hint' => ['uz' => 'Bazalarning kunlik zaxira nusxasi, 14 kun saqlanadi.', 'ru' => 'Ежедневная копия баз, хранится 14 дней.', 'en' => 'Daily database backup, kept for 14 days.'],
                    'price' => 50_000, 'default' => true],
            ],
            'periods' => [['months' => 1, 'discount' => 0], ['months' => 6, 'discount' => 5], ['months' => 12, 'discount' => 10]],
            'presets' => [],
        ],
        'SAAS-BKP' => [
            'resources' => [
                ['key' => 'storage', 'type' => 'range', 'label' => ['uz' => 'Zaxira hajmi', 'ru' => 'Объём', 'en' => 'Storage'],
                    'unit' => 'GB', 'price' => 900, 'min' => 50, 'max' => 5_000, 'step' => 50, 'default' => 200],
                ['key' => 'retention', 'type' => 'select', 'label' => ['uz' => 'Saqlash muddati', 'ru' => 'Срок хранения', 'en' => 'Retention'],
                    'options' => [
                        ['code' => '7d', 'label' => ['uz' => '7 kun', 'ru' => '7 дней', 'en' => '7 days'], 'price' => 0],
                        ['code' => '30d', 'label' => ['uz' => '30 kun', 'ru' => '30 дней', 'en' => '30 days'], 'price' => 40_000],
                        ['code' => '90d', 'label' => ['uz' => '90 kun', 'ru' => '90 дней', 'en' => '90 days'], 'price' => 90_000],
                    ],
                    'default' => '7d'],
            ],
            'periods' => [['months' => 1, 'discount' => 0], ['months' => 12, 'discount' => 10]],
            'presets' => [],
        ],
    ];

    /**
     * Shop badges (CRM-owned `badge`) on a few visible products across the catalog, until staff set them in S7.
     *
     * @var array<string, ProductBadge>
     */
    private const BADGES = [
        'ML-TE-5840-700' => ProductBadge::Hit,
        'ML-TE-4325-2000' => ProductBadge::Hit,
        'ML-RW-110300-O' => ProductBadge::Hit,
        'XP-365B-U' => ProductBadge::Hit,
        '1470G2D-2USB-1-R' => ProductBadge::Hit,
        'ML-TE-3020-3X' => ProductBadge::New,
        'ML-RWR-110360-O' => ProductBadge::New,
        'RT40-S' => ProductBadge::New,
        'T2S-156' => ProductBadge::New,
        'ZD4A042-30EM00EZ' => ProductBadge::Recommended,
        'ML-TT-100150-1000' => ProductBadge::Recommended,
        'CTS310IIXEBX' => ProductBadge::Recommended,
        'DS2278-SR7U2100PRW' => ProductBadge::Recommended,
    ];

    /**
     * Shop descriptions (CRM-owned `description`) for a few products, from the approved mockup.
     *
     * @var array<string, string>
     */
    private const DESCRIPTIONS = [
        '1470G2D-2USB-1-R' => 'Ishonchli 2D qoʻl skaneri: qogʻoz va ekrandagi shtrix-kodlarni, «Asl belgisi» DataMatrix kodlarini oʻqiydi. Kassa va kichik ombor uchun.',
        'CL5000J-15IB' => 'Doʻkon va supermarketlar uchun etiketka chop etadigan tarozi: ogʻirlik, narx va shtrix-kodli yorliq. Termoetiketka 58×40 mm bilan ishlaydi.',
        'KS-7215-SC' => 'Xaridor tovarni oʻzi skanerlaydi va karta yoki QR orqali toʻlaydi. Supermarket va dorixonalar uchun. Kassa dasturi va 1C bilan ulashni loyiha boʻyicha qilamiz.',
        'MAG-35-2003' => 'Kassa va bank boʻlimlari uchun ishonchli pul sanagich: kupyuralar sonini sanaydi, UV va magnit belgilar boʻyicha qalbakisini aniqlaydi.',
        'CC-SM-1000' => 'Toʻlov terminallari va vending uchun kupyura qabul qilgich. UZS kupyuralariga sozlangan holda beramiz; kioskka ulashda yordam beramiz.',
        'PER250-E2334-16-2T' => 'Kichik ofis uchun 1U server: 1C fayl bazasi, ombor dasturi va fayl serveri. OS va 1C serverini oʻrnatib, zaxira nusxani sozlab beramiz.',
        'P52560-421' => 'Oʻrta va katta korxona uchun 2U server: 1C:Enterprise mijoz-server, virtualizatsiya, maʼlumotlar bazalari. Ikkita quvvat bloki va RAID.',
        'N010O7010SFF' => 'Buxgalteriya va kassa uchun kichik ofis kompyuteri. Windows, 1C va printerlarni oʻrnatib beramiz.',
        'SAAS-VPS' => 'Ijaraga bulutli server: protsessor, xotira va diskni oʻzingiz tanlaysiz, narx oylik. 1C, sayt, CRM yoki ombor dasturi uchun. Serverni sozlab, maʼlumotlaringizni koʻchirib beramiz.',
        'SAAS-1C' => '1C bazangiz bizning serverda ishlaydi: xodimlar istalgan joydan ulanadi, zaxira nusxa har kuni. 1C litsenziyalari alohida hisoblanadi.',
        'SAAS-BKP' => 'Serverlar, 1C bazalari va fayllarning zaxira nusxasi bulutda. Hajm va saqlash muddatini tanlaysiz.',
    ];

    /**
     * Units that differ from the kind default (pcs, or hour for services).
     *
     * @var array<string, string>
     */
    private const UNIT_OVERRIDES = [
        'BTP-1' => 'pcs', 'P1109127' => 'pcs', 'ML-SRV-MARK-1' => 'pcs', 'SRV-MAINT' => 'pcs', 'SRV-INSTALL' => 'pcs',
        'SAAS-VPS' => 'month', 'SAAS-1C' => 'month', 'SAAS-BKP' => 'month',
    ];

    /**
     * Consumables sold by the roll in boxes: category => [min order qty, pack qty].
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const ROLL_PACKS = [
        'thermal-labels' => [10, 10], 'thermal-transfer-labels' => [10, 10], 'polypropylene-labels' => [10, 10],
        'ribbons' => [10, 10], 'receipt-paper' => [50, 50],
    ];

    /**
     * Spec attribute definitions: key => [type, unit, labels [uz, ru, en], options [code => [uz, ru, en]] or null,
     * spec_field or null]. spec_field attributes read the typed label printer / label / ribbon specs.
     *
     * @var array<string, array{0: AttributeType, 1: ?string, 2: list<string>, 3: ?array<string, list<string>>, 4: ?string}>
     */
    private const ATTRIBUTES = [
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
    private const CATEGORY_ATTRIBUTES = [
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
     * Generic spec values (product_attribute_values): sku => [attribute key => value].
     *
     * @var array<string, array<string, string|int|float|bool|list<string>>>
     */
    private const SPEC_VALUES = [
        '1470G2D-2USB-1-R' => ['scan_type' => '2d', 'connection' => 'wired', 'form_factor' => 'handheld', 'ip_rating' => 'ip42', 'interfaces' => ['usb']],
        'QD2590-BKK1S' => ['scan_type' => '2d', 'connection' => 'wired', 'form_factor' => 'handheld', 'ip_rating' => 'ip52', 'interfaces' => ['usb']],
        'DS2278-SR7U2100PRW' => ['scan_type' => '2d', 'connection' => 'wireless', 'form_factor' => 'handheld', 'ip_rating' => 'ip42', 'interfaces' => ['bluetooth', 'usb']],
        '7190G-2USBX-0' => ['scan_type' => '2d', 'connection' => 'wired', 'form_factor' => 'desktop', 'ip_rating' => 'ip40', 'interfaces' => ['usb']],
        'RS51B0-TBSNWR' => ['scan_type' => '2d', 'connection' => 'wireless', 'form_factor' => 'ring', 'ip_rating' => 'ip65', 'interfaces' => ['bluetooth']],
        'GBT4500-BK-BTK1' => ['scan_type' => '2d', 'connection' => 'wireless', 'form_factor' => 'handheld', 'ip_rating' => 'ip52', 'interfaces' => ['bluetooth', 'usb']],
        'DT50-SH' => ['os' => 'android_11', 'screen_inch' => 5, 'scan_engine' => 'Urovo 2D', 'input' => 'touch', 'ip_rating' => 'ip65', 'battery_mah' => 4500],
        'ME40K-2D' => ['os' => 'android_11', 'screen_inch' => 4, 'scan_engine' => 'Honeywell 2D', 'input' => 'keypad', 'ip_rating' => 'ip67', 'battery_mah' => 5000],
        'TC210K-01A222-A6' => ['os' => 'android_11', 'screen_inch' => 5, 'scan_engine' => 'Zebra SE4710', 'input' => 'touch', 'ip_rating' => 'ip67', 'battery_mah' => 3100],
        'MC330X-GJ3EG4RW' => ['os' => 'android_10', 'screen_inch' => 4, 'scan_engine' => 'Zebra SE4770', 'input' => 'keypad', 'ip_rating' => 'ip64', 'battery_mah' => 7000],
        'RT40-S' => ['os' => 'android_12', 'screen_inch' => 5.5, 'scan_engine' => 'Urovo 2D', 'input' => 'touch', 'ip_rating' => 'ip67', 'battery_mah' => 4500],
        'ZD4A042-30EM00EZ' => ['printer_class' => 'desktop', 'interfaces' => ['usb', 'ethernet']],
        '99-065A101-00LF00' => ['printer_class' => 'desktop', 'interfaces' => ['usb']],
        '011-G50A02-000' => ['printer_class' => 'desktop', 'interfaces' => ['usb', 'ethernet', 'rs232']],
        '011-G53A02-000' => ['printer_class' => 'desktop', 'interfaces' => ['usb', 'ethernet', 'rs232']],
        'XP-365B-U' => ['printer_class' => 'desktop', 'interfaces' => ['usb']],
        'ZT41142-T0E0000Z' => ['printer_class' => 'industrial', 'interfaces' => ['usb', 'ethernet', 'bluetooth', 'rs232']],
        'ZT41146-T0E0000Z' => ['printer_class' => 'industrial', 'interfaces' => ['usb', 'ethernet', 'bluetooth', 'rs232']],
        'CLS621IINEBXX' => ['printer_class' => 'desktop', 'interfaces' => ['usb', 'ethernet', 'rs232']],
        'WWCLP2001' => ['printer_class' => 'industrial', 'interfaces' => ['usb', 'ethernet', 'bluetooth', 'rs232']],
        'ZQ52-AUE0000-00' => ['printer_class' => 'mobile', 'interfaces' => ['bluetooth', 'wifi', 'usb']],
        '99-C2102-000' => ['printer_class' => 'desktop', 'interfaces' => ['usb', 'rs232']],
        'CTS310IIXEBX' => ['paper_width' => '80', 'interfaces' => ['usb', 'rs232'], 'cutter' => true, 'print_speed' => 160],
        'XP-58IIH-U' => ['paper_width' => '58', 'interfaces' => ['usb'], 'cutter' => false, 'print_speed' => 90],
        'XP-T80Q-UL' => ['paper_width' => '80', 'interfaces' => ['usb', 'ethernet'], 'cutter' => true, 'print_speed' => 200],
        'CL5000J-15IB' => ['max_weight' => 15, 'prints_labels' => true, 'interfaces' => ['ethernet', 'rs232']],
        'CL5000J-30IS' => ['max_weight' => 30, 'prints_labels' => true, 'interfaces' => ['ethernet', 'rs232']],
        'ERPLUS-15' => ['max_weight' => 15, 'prints_labels' => false, 'interfaces' => ['rs232']],
        'T2S-156' => ['pos_type' => 'monoblock', 'screen_inch' => 15.6, 'os' => 'android_9'],
        'V2S-PRT' => ['pos_type' => 'mobile_terminal', 'screen_inch' => 5.5, 'os' => 'android_11'],
        'CR-4000' => ['peripheral_type' => 'cash_drawer', 'interfaces' => ['rj11']],
        'PD-2800UE' => ['peripheral_type' => 'customer_display', 'interfaces' => ['usb']],
        'STND-15R03-000' => ['peripheral_type' => 'stand'],
        'CBL-500-300-S00' => ['peripheral_type' => 'cable', 'interfaces' => ['usb']],
        'ML-PH-ZD421-203' => ['part_type' => 'printhead'],
        'ML-PR-ZD421' => ['part_type' => 'platen_roller'],
        'ML-PH-TE200' => ['part_type' => 'printhead'],
        'ML-PR-TE200' => ['part_type' => 'platen_roller'],
        'ML-PH-ZT411-203' => ['part_type' => 'printhead'],
        'ML-PH-G500' => ['part_type' => 'printhead'],
        'BTRY-TC2Y-1XMA1-01' => ['part_type' => 'battery'],
        'CRD-TC2Y-BS1CO-01' => ['part_type' => 'cradle'],
        'ML-HL-DT50' => ['part_type' => 'holster'],
        'ML-BT-DT50' => ['part_type' => 'battery'],
        'BTRY-DS22EAB0E-00' => ['part_type' => 'battery'],
        'K2-24-ORD' => ['kiosk_type' => 'order_kiosk', 'screen_inch' => 24, 'payment_methods' => ['card', 'qr'], 'os' => 'android_11'],
        'K2MINI-156' => ['kiosk_type' => 'order_kiosk', 'screen_inch' => 15.6, 'payment_methods' => ['card', 'qr'], 'os' => 'android_11'],
        'KS-7215-SC' => ['kiosk_type' => 'self_checkout', 'screen_inch' => 15.6, 'payment_methods' => ['card', 'qr'], 'os' => 'windows_10_iot'],
        'ML-KSK-PT19' => ['kiosk_type' => 'payment_kiosk', 'screen_inch' => 19, 'payment_methods' => ['cash', 'card', 'qr'], 'os' => 'windows_10_iot'],
        'MAG-35-2003' => ['counter_type' => 'counter', 'count_speed' => 1500, 'detection' => ['uv', 'mg'], 'value_counting' => false],
        'DORS-750M1' => ['counter_type' => 'counter', 'count_speed' => 1500, 'detection' => ['uv', 'mg', 'ir'], 'value_counting' => false],
        'CAS-6650-UVMG' => ['counter_type' => 'counter', 'count_speed' => 1500, 'detection' => ['uv', 'mg'], 'value_counting' => false],
        'MAG-175F' => ['counter_type' => 'value_sorter', 'count_speed' => 1200, 'detection' => ['uv', 'mg', 'ir', 'cis'], 'value_counting' => true],
        'DORS-800M1' => ['counter_type' => 'value_sorter', 'count_speed' => 1000, 'detection' => ['uv', 'mg', 'ir', 'cis'], 'value_counting' => true],
        'CAS-ZEUS' => ['counter_type' => 'value_sorter', 'count_speed' => 1000, 'detection' => ['uv', 'mg', 'ir', 'cis'], 'value_counting' => true],
        'GLR-USF51' => ['counter_type' => 'value_sorter', 'count_speed' => 1000, 'detection' => ['uv', 'mg', 'ir', 'cis'], 'value_counting' => true],
        'CC-SM-1000' => ['validator_type' => 'bill', 'cassette_capacity' => 1000, 'validator_protocols' => ['ccnet', 'rs232'], 'currencies' => ['uzs']],
        'JCM-IVZ-1000' => ['validator_type' => 'bill', 'cassette_capacity' => 1000, 'validator_protocols' => ['id003', 'usb'], 'currencies' => ['uzs', 'usd']],
        'ICT-A7-600' => ['validator_type' => 'bill', 'cassette_capacity' => 600, 'validator_protocols' => ['rs232', 'mdb', 'pulse'], 'currencies' => ['uzs']],
        'ITL-NV9-600' => ['validator_type' => 'bill', 'cassette_capacity' => 600, 'validator_protocols' => ['cctalk', 'ssp', 'usb'], 'currencies' => ['uzs']],
        'NRI-G13MFT' => ['validator_type' => 'coin', 'validator_protocols' => ['cctalk', 'pulse'], 'currencies' => ['uzs']],
        'PER250-E2334-16-2T' => ['server_form_factor' => 'rack_1u', 'cpu_sockets' => 1, 'cpu' => 'Intel Xeon E-2334', 'max_ram_gb' => 128, 'drive_bays' => 4],
        'PER660XS-4410Y-64' => ['server_form_factor' => 'rack_1u', 'cpu_sockets' => 2, 'cpu' => 'Intel Xeon Silver 4410Y', 'max_ram_gb' => 1024, 'drive_bays' => 10],
        'SYS-110P-WTR' => ['server_form_factor' => 'rack_1u', 'cpu_sockets' => 1, 'cpu' => 'Intel Xeon Silver 4314', 'max_ram_gb' => 2048, 'drive_bays' => 10],
        'P52560-421' => ['server_form_factor' => 'rack_2u', 'cpu_sockets' => 2, 'cpu' => 'Intel Xeon Silver 4416+', 'max_ram_gb' => 8192, 'drive_bays' => 8],
        '7D76A01KEA' => ['server_form_factor' => 'rack_2u', 'cpu_sockets' => 2, 'cpu' => 'Intel Xeon Silver 4410Y', 'max_ram_gb' => 8192, 'drive_bays' => 12],
        'PET150-E2314-16-1T' => ['server_form_factor' => 'tower', 'cpu_sockets' => 1, 'cpu' => 'Intel Xeon E-2314', 'max_ram_gb' => 128, 'drive_bays' => 4],
        'P65093-421' => ['server_form_factor' => 'tower', 'cpu_sockets' => 1, 'cpu' => 'Intel Xeon E-2434', 'max_ram_gb' => 128, 'drive_bays' => 4],
        'N010O7010SFF' => ['pc_class' => 'office', 'cpu' => 'Intel Core i5-13500', 'ram_gb' => 16, 'storage' => '512 GB SSD', 'pc_form' => 'sff'],
        '6D3A3EA' => ['pc_class' => 'office', 'cpu' => 'Intel Core i3-12100', 'ram_gb' => 8, 'storage' => '256 GB SSD', 'pc_form' => 'tower'],
        '12DT0033RU' => ['pc_class' => 'office', 'cpu' => 'Intel Core i5-13400', 'ram_gb' => 8, 'storage' => '512 GB SSD', 'pc_form' => 'sff'],
        '210-BCUQ-I7' => ['pc_class' => 'workstation', 'cpu' => 'Intel Core i7-13700', 'ram_gb' => 32, 'storage' => '1 TB SSD', 'pc_form' => 'tower'],
        '5F0E2EA' => ['pc_class' => 'workstation', 'cpu' => 'Intel Core i7-13700', 'ram_gb' => 32, 'storage' => '1 TB SSD', 'pc_form' => 'tower'],
        '30GS0043RU' => ['pc_class' => 'workstation', 'cpu' => 'Intel Core i9-13900', 'ram_gb' => 64, 'storage' => '2 TB SSD', 'pc_form' => 'tower'],
        '12E3004BRU' => ['pc_class' => 'mini', 'cpu' => 'Intel Core i5-13400T', 'ram_gb' => 16, 'storage' => '512 GB SSD', 'pc_form' => 'mini'],
        'N003O7410AIO' => ['pc_class' => 'mini', 'cpu' => 'Intel Core i5-13500T', 'ram_gb' => 16, 'storage' => '512 GB SSD', 'pc_form' => 'aio'],
        '6D3B6EA' => ['pc_class' => 'mini', 'cpu' => 'Intel Core i5-12500T', 'ram_gb' => 8, 'storage' => '512 GB SSD', 'pc_form' => 'aio'],
        'SAAS-VPS' => ['saas_service' => 'vps', 'datacenter' => 'Toshkent'],
        'SAAS-1C' => ['saas_service' => 'one_c_hosting', 'datacenter' => 'Toshkent'],
        'SAAS-BKP' => ['saas_service' => 'backup', 'datacenter' => 'Toshkent'],
        'BTP-1' => ['software_type' => 'license'],
        'P1109127' => ['software_type' => 'license'],
        'ML-SRV-MARK-1' => ['software_type' => 'service'],
    ];

    /**
     * Label printer media limits: sku => [print method, dpi, max print width, max media (roll) width, accepted cores,
     * max roll diameter, ribbon max width, ribbon max length, ribbon core, ribbon windings] (mm / m; ribbon = null
     * for direct thermal printers).
     *
     * @var array<string, array{0: PrintMethod, 1: int, 2: float, 3: float, 4: list<float>, 5: float, 6: ?float, 7: ?float, 8: ?float, 9: ?list<string>}>
     */
    private const PRINTER_SPECS = [
        'ZD4A042-30EM00EZ' => [PrintMethod::ThermalTransfer, 203, 104, 118, [25, 40], 127, 110, 300, 12.7, ['out']],
        '99-065A101-00LF00' => [PrintMethod::ThermalTransfer, 203, 108, 112, [25, 40], 127, 110, 300, 12.7, ['out']],
        '011-G50A02-000' => [PrintMethod::ThermalTransfer, 203, 108, 118, [25, 40], 127, 110, 300, 12.7, ['in', 'out']],
        '011-G53A02-000' => [PrintMethod::ThermalTransfer, 300, 105, 118, [25, 40], 127, 110, 300, 12.7, ['in', 'out']],
        'XP-365B-U' => [PrintMethod::DirectThermal, 203, 80, 82, [25, 40], 127, null, null, null, null],
        'ZT41142-T0E0000Z' => [PrintMethod::ThermalTransfer, 203, 104, 114, [76], 203, 110, 450, 25.4, ['out']],
        'ZT41146-T0E0000Z' => [PrintMethod::ThermalTransfer, 600, 104, 114, [76], 203, 110, 450, 25.4, ['out']],
        'CLS621IINEBXX' => [PrintMethod::ThermalTransfer, 203, 104, 118, [25, 40, 76], 200, 110, 360, 25.4, ['in', 'out']],
        'WWCLP2001' => [PrintMethod::ThermalTransfer, 305, 104, 128, [76], 220, 110, 600, 25.4, ['in', 'out']],
        'ZQ52-AUE0000-00' => [PrintMethod::DirectThermal, 203, 104, 115, [19], 66, null, null, null, null],
        '99-C2102-000' => [PrintMethod::ThermalTransfer, 203, 104, 110, [25, 40], 127, 110, 300, 12.7, ['out']],
    ];

    /**
     * Label rolls: sku => [label width, height, columns across, material, core, labels per roll, roll diameter].
     * The roll width follows from the geometry (LabelSpec::rollWidthFor): 58 mm one across → 61 mm, 30 mm three
     * across → 97 mm.
     *
     * @var array<string, array{0: float, 1: float, 2: int, 3: LabelMaterial, 4: float, 5: int, 6: float}>
     */
    private const LABEL_SPECS = [
        'ML-TE-5840-700' => [58, 40, 1, LabelMaterial::Thermal, 40, 700, 90],
        'ML-TE-4325-2000' => [43, 25, 1, LabelMaterial::Thermal, 40, 2000, 110],
        'ML-TE-3020-2000' => [30, 20, 1, LabelMaterial::Thermal, 25, 2000, 90],
        'ML-TE-100150-500' => [100, 150, 1, LabelMaterial::Thermal, 40, 500, 125],
        'ML-TT-5840-2000' => [58, 40, 1, LabelMaterial::ThermalTransferPaper, 40, 2000, 120],
        'ML-PP-10050-1000' => [100, 50, 1, LabelMaterial::Polypropylene, 76, 1000, 180],
        'ML-TE-5830-1000' => [58, 30, 1, LabelMaterial::Thermal, 40, 1000, 95],
        'ML-TE-3020-3X' => [30, 20, 3, LabelMaterial::Thermal, 40, 6000, 110],
        'ML-TT-100150-1000' => [100, 150, 1, LabelMaterial::ThermalTransferPaper, 76, 1000, 200],
    ];

    /**
     * Ribbons: sku => [type, width mm, length m, core mm, winding].
     *
     * @var array<string, array{0: RibbonType, 1: float, 2: float, 3: float, 4: RibbonWinding}>
     */
    private const RIBBON_SPECS = [
        'ML-RW-110300-O' => [RibbonType::Wax, 110, 300, 12.7, RibbonWinding::Out],
        'ML-RW-57300-O' => [RibbonType::Wax, 57, 300, 12.7, RibbonWinding::Out],
        'ML-RWR-110300-O' => [RibbonType::WaxResin, 110, 300, 12.7, RibbonWinding::Out],
        'ML-RR-110300-O' => [RibbonType::Resin, 110, 300, 12.7, RibbonWinding::Out],
        'ML-RW-110450-O' => [RibbonType::Wax, 110, 450, 25.4, RibbonWinding::Out],
        'ML-RW-110300-I' => [RibbonType::Wax, 110, 300, 12.7, RibbonWinding::In],
        'ML-RWR-110360-O' => [RibbonType::WaxResin, 110, 360, 25.4, RibbonWinding::Out],
    ];

    /**
     * Receipt-paper rolls (S11b): sku => [paper width mm, core inner mm or null (coreless), length m, outer diameter mm or
     * null, paper type]. Width and length from the product names; the 12 mm core is a demo value (names don't say).
     *
     * @var array<string, array{0: float, 1: ?float, 2: ?float, 3: ?float, 4: PaperType}>
     */
    private const RECEIPT_SPECS = [
        'ML-RP-5830' => [57, 12, 30, null, PaperType::Thermal],
        'ML-RP-8080' => [80, 12, 80, null, PaperType::Thermal],
    ];

    /**
     * Categories whose products get auto-drawn images (S11b Q13); their sub-categories inherit. Others stay unset (off).
     *
     * @var list<string>
     */
    private const DRAWING_CATEGORIES = ['labels-ribbons', 'receipt-paper'];

    /**
     * Explicit compatibility of parts and accessories: sku => devices it fits. An entry that is a catalog SKU links
     * that product; anything else is the name of a model we don't sell. Labels and ribbons are matched by their
     * specs instead (LabelSpec / RibbonSpec::fitsPrinter()).
     *
     * @var array<string, list<string>>
     */
    private const COMPATIBILITY = [
        'CR-4000' => ['CTS310IIXEBX', 'XP-T80Q-UL', 'T2S-156'],
        'STND-15R03-000' => ['1470G2D-2USB-1-R'],
        'CBL-500-300-S00' => ['1470G2D-2USB-1-R', '7190G-2USBX-0'],
        'ML-PH-ZD421-203' => ['ZD4A042-30EM00EZ', 'Zebra ZD421d', 'Zebra ZD420t'],
        'ML-PR-ZD421' => ['ZD4A042-30EM00EZ', 'Zebra ZD421d', 'Zebra ZD420t'],
        'ML-PH-TE200' => ['99-065A101-00LF00', 'TSC TE210'],
        'ML-PR-TE200' => ['99-065A101-00LF00', 'TSC TE210'],
        'ML-PH-ZT411-203' => ['ZT41142-T0E0000Z', 'Zebra ZT410'],
        'ML-PH-G500' => ['011-G50A02-000', 'Godex EZ1100 Plus'],
        'BTRY-TC2Y-1XMA1-01' => ['TC210K-01A222-A6', 'Zebra TC26'],
        'CRD-TC2Y-BS1CO-01' => ['TC210K-01A222-A6', 'Zebra TC26'],
        'ML-HL-DT50' => ['DT50-SH'],
        'ML-BT-DT50' => ['DT50-SH'],
        'BTRY-DS22EAB0E-00' => ['DS2278-SR7U2100PRW'],
        'CC-SM-1000' => ['ML-KSK-PT19', 'CashCode MSM'],
        'ICT-A7-600' => ['ML-KSK-PT19'],
    ];

    /**
     * key => [legal name, short name, STIR, is client, is supplier, price type, payment terms, credit limit,
     *         manager (sm1/sm2/sm3/null), status, city, district/region, street, phone area code].
     *
     * @var array<string, array{0: string, 1: string, 2: ?string, 3: bool, 4: bool, 5: ?string, 6: ?int, 7: ?int, 8: ?string, 9: CompanyStatus, 10: string, 11: ?string, 12: string, 13: string}>
     */
    private const COMPANIES = [
        'tos' => ['Toshkent Ofis Servis MChJ', 'Toshkent Ofis Servis', '305123456', true, false, 'integrator', 14, 150_000_000, 'sm1', CompanyStatus::Active, 'Toshkent', 'Yunusobod tumani', 'Amir Temur shoh koʻchasi, 107B-uy', '71'],
        'ybm' => ['Yunusobod Biznes Markazi MChJ', 'Yunusobod Biznes Markazi', '306234567', true, false, 'client', null, null, 'sm1', CompanyStatus::Active, 'Toshkent', 'Yunusobod tumani', 'Bogʻishamol koʻchasi, 21-uy', '71'],
        'ctk' => ['Chilonzor Tibbiyot Klinikasi MChJ', 'Chilonzor Klinikasi', '307345678', true, false, 'client', 7, null, 'sm2', CompanyStatus::Active, 'Toshkent', 'Chilonzor tumani', 'Bunyodkor shoh koʻchasi, 42-uy', '71'],
        'mlg' => ['Mirobod Logistika AJ', 'Mirobod Logistika', '308456789', true, false, 'dealer', 30, 300_000_000, 'sm1', CompanyStatus::Active, 'Toshkent', 'Mirobod tumani', 'Shota Rustaveli koʻchasi, 12-uy', '71'],
        'sqi' => ['Sergeli Qurilish Invest MChJ', 'Sergeli Qurilish', '309567890', true, false, 'client', null, null, 'sm3', CompanyStatus::Active, 'Toshkent', 'Sergeli tumani', 'Yangi Sergeli koʻchasi, 5-uy', '71'],
        'ess' => ['Eski Shahar Savdo XK', 'Eski Shahar Savdo', '310678901', true, false, 'client', null, null, null, CompanyStatus::Blocked, 'Toshkent', 'Shayxontohur tumani', 'Navoiy koʻchasi, 30-uy', '71'],
        'txd' => ['Texno Distribyutsiya MChJ', 'Texno Distribyutsiya', '302678901', true, true, 'dealer', 10, 100_000_000, 'sm2', CompanyStatus::Active, 'Toshkent', 'Yakkasaroy tumani', 'Bobur koʻchasi, 18-uy', '71'],
        'hms' => ['Hamkor Sugʻurta AJ', 'Hamkor Sugʻurta', '311789012', true, false, 'integrator', 14, 80_000_000, 'sm1', CompanyStatus::Active, 'Toshkent', 'Mirobod tumani', 'Afrosiyob koʻchasi, 9-uy', '71'],
        'ofp' => ['Ofis Plus Savdo MChJ', 'Ofis Plus', '312890123', true, false, 'dealer', 21, 200_000_000, 'sm2', CompanyStatus::Active, 'Toshkent', 'Olmazor tumani', 'Qorasaroy koʻchasi, 44-uy', '71'],
        'ita' => ['IT Akademiya Taʼlim MChJ', 'IT Akademiya', '313901234', true, false, 'integrator', 7, null, 'sm1', CompanyStatus::Active, 'Toshkent', 'Mirzo Ulugʻbek tumani', 'Buyuk Ipak Yoʻli koʻchasi, 163-uy', '71'],
        'dpx' => ['Dori-Darmon Plus XK', 'Dori-Darmon Plus', '314012345', true, false, 'client', null, null, null, CompanyStatus::Active, 'Toshkent', 'Olmazor tumani', 'Sagʻbon koʻchasi, 3-uy', '71'],
        'uzt' => ['Uzbek Textile Group AJ', 'Uzbek Textile Group', '315123456', true, false, 'integrator', 30, 120_000_000, 'sm3', CompanyStatus::Active, 'Toshkent', 'Bektemir tumani', 'Husayn Boyqaro koʻchasi, 61-uy', '71'],
        'yuk' => ['Yuksalish Xususiy Maktabi XK', 'Yuksalish Maktabi', '316234567', true, false, 'client', null, null, 'sm1', CompanyStatus::Active, 'Toshkent', 'Yashnobod tumani', 'Maxtumquli koʻchasi, 25-uy', '71'],
        'sam' => ['Samarqand Ipak Yoʻli Mehmonxonasi MChJ', 'Ipak Yoʻli Mehmonxonasi', '317345678', true, false, 'client', 7, null, 'sm2', CompanyStatus::Active, 'Samarqand', 'Samarqand viloyati', 'Registon koʻchasi, 15-uy', '66'],
        'smt' => ['Samarqand Medtex AJ', 'Samarqand Medtex', '318456789', true, false, 'integrator', 14, 60_000_000, 'sm2', CompanyStatus::Active, 'Samarqand', 'Samarqand viloyati', 'Mirzo Ulugʻbek koʻchasi, 72-uy', '66'],
        'bxk' => ['Buxoro Paxta Klaster MChJ', 'Buxoro Paxta Klaster', '319567890', true, false, 'dealer', 30, 150_000_000, 'sm3', CompanyStatus::Active, 'Buxoro', 'Buxoro viloyati', 'Mustaqillik koʻchasi, 40-uy', '65'],
        'nam' => ['Namangan Elektr Tarmoqlari AJ', 'Namangan Elektr Tarmoqlari', '320678901', true, false, 'client', 10, null, 'sm3', CompanyStatus::Active, 'Namangan', 'Namangan viloyati', 'Navoiy koʻchasi, 2-uy', '69'],
        'and' => ['Andijon Avto Ehtiyot XK', 'Andijon Avto Ehtiyot', '321789012', true, false, 'client', null, null, null, CompanyStatus::Active, 'Andijon', 'Andijon viloyati', 'Bobur shoh koʻchasi, 56-uy', '74'],
        'frg' => ['Fargʻona Neft Servis MChJ', 'Fargʻona Neft Servis', '322890123', true, false, 'integrator', 14, 90_000_000, 'sm1', CompanyStatus::Active, 'Fargʻona', 'Fargʻona viloyati', 'Al-Fargʻoniy koʻchasi, 11-uy', '73'],
        'qrs' => ['Qarshi Don Mahsulotlari AJ', 'Qarshi Don Mahsulotlari', '323901234', true, false, 'client', null, null, null, CompanyStatus::Active, 'Qarshi', 'Qashqadaryo viloyati', 'Islom Karimov koʻchasi, 8-uy', '75'],
        'nuk' => ['Nukus Taʼlim Markazi MChJ', 'Nukus Taʼlim Markazi', '324012345', true, false, 'client', null, null, 'sm2', CompanyStatus::Active, 'Nukus', 'Qoraqalpogʻiston Respublikasi', 'Doʻstlik guzari, 14-uy', '61'],
        'urg' => ['Urganch Turizm Servis XK', 'Urganch Turizm Servis', '325123456', true, false, 'client', null, null, null, CompanyStatus::Active, 'Urganch', 'Xorazm viloyati', 'Al-Xorazmiy koʻchasi, 27-uy', '62'],
        'jzx' => ['Jizzax Qurilish Materiallari MChJ', 'Jizzax Qurilish Materiallari', '326234567', true, false, 'dealer', 21, 70_000_000, 'sm3', CompanyStatus::Active, 'Jizzax', 'Jizzax viloyati', 'Sharof Rashidov koʻchasi, 90-uy', '72'],
        'gul' => ['Guliston Agro Invest MChJ', 'Guliston Agro Invest', '327345678', true, false, 'client', null, null, 'sm2', CompanyStatus::Active, 'Guliston', 'Sirdaryo viloyati', 'Oʻzbekiston koʻchasi, 33-uy', '67'],
        'ter' => ['Termiz Savdo Markazi MChJ', 'Termiz Savdo Markazi', '328456789', true, false, 'integrator', null, null, null, CompanyStatus::Active, 'Termiz', 'Surxondaryo viloyati', 'At-Termiziy koʻchasi, 5-uy', '76'],
        'oti' => ['Skaner Texnika Import MChJ', 'Skaner Texnika Import', '303789012', false, true, null, null, null, null, CompanyStatus::Active, 'Toshkent', 'Mirzo Ulugʻbek tumani', 'Mustaqillik shoh koʻchasi, 88-uy', '71'],
        'pqs' => ['Etiketka Xomashyo Ulgurji MChJ', 'Etiketka Xomashyo Ulgurji', '304890123', false, true, null, null, null, null, CompanyStatus::Active, 'Toshkent', 'Uchtepa tumani', 'Farhod koʻchasi, 7-uy', '71'],
        'gos' => ['Gulf Barcode Supplies FZE', 'Gulf Barcode Supplies', null, false, true, null, null, null, null, CompanyStatus::Active, 'Dubai', null, 'Jebel Ali Free Zone, Dubai, UAE', '971'],
    ];

    /**
     * login => [name, role, memberships: [[company key, position, is primary, can order]]]. Exactly one primary each.
     *
     * @var array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: bool, 3: bool}>}>
     */
    private const CONTACTS = [
        'aziz.karimov' => ['Aziz Karimov', 'customer', [['tos', 'Taʼminot boʻyicha menejer', true, true], ['mlg', 'Xolding taʼminot boʻlimi', false, true]]],
        'nodira.rahimova' => ['Nodira Rahimova', 'customer', [['tos', 'Bosh hisobchi', true, false]]],
        'jasur.yusupov' => ['Jasur Yusupov', 'customer', [['ybm', 'Ofis menejeri', true, true]]],
        'malika.tursunova' => ['Malika Tursunova', 'customer', [['ctk', 'Xoʻjalik boʻlimi boshligʻi', true, true]]],
        'bekzod.saidov' => ['Bekzod Saidov', 'customer', [['mlg', 'IT boʻlimi boshligʻi', true, true]]],
        'otabek.xolmatov' => ['Otabek Xolmatov', 'customer', [['sqi', 'Direktor oʻrinbosari', true, true]]],
        'ravshan.olimov' => ['Ravshan Olimov', 'customer', [['ess', 'Direktor', true, true]]],
        'sanjar.mirzayev' => ['Sanjar Mirzayev', 'customer', [['hms', 'Maʼmuriy-xoʻjalik boʻlimi boshligʻi', true, true]]],
        'kamola.yoqubova' => ['Kamola Yoqubova', 'customer', [['ofp', 'Xarid boʻyicha menejer', true, true]]],
        'bobur.hasanov' => ['Bobur Hasanov', 'customer', [['ofp', 'Direktor', true, true]]],
        'laylo.sobirova' => ['Laylo Sobirova', 'customer', [['ita', 'IT infratuzilma muhandisi', true, true]]],
        'ulugbek.tojiyev' => ['Ulugʻbek Tojiyev', 'customer', [['dpx', 'Direktor', true, true]]],
        'farrux.raximov' => ['Farrux Raximov', 'customer', [['uzt', 'Taʼminot boʻlimi boshligʻi', true, true]]],
        'zilola.nurmatova' => ['Zilola Nurmatova', 'customer', [['uzt', 'Bosh hisobchi', true, false], ['yuk', 'Hisobchi (autsorsing)', false, false]]],
        'shoira.ahmedova' => ['Shoira Ahmedova', 'customer', [['yuk', 'Direktor oʻrinbosari', true, true]]],
        'javlon.qurbonov' => ['Javlon Qurbonov', 'customer', [['sam', 'Maʼmuriyat menejeri', true, true]]],
        'dildora.ergasheva' => ['Dildora Ergasheva', 'customer', [['smt', 'Xarid boʻyicha mutaxassis', true, true]]],
        'akmal.jumayev' => ['Akmal Jumayev', 'customer', [['bxk', 'IT boʻlimi boshligʻi', true, true]]],
        'mansur.oripov' => ['Mansur Oripov', 'customer', [['nam', 'Taʼminot boʻlimi muhandisi', true, true]]],
        'doniyor.usmonov' => ['Doniyor Usmonov', 'customer', [['and', 'Rahbar', true, true]]],
        'nilufar.ganiyeva' => ['Nilufar Gʻaniyeva', 'customer', [['frg', 'Ofis menejeri', true, true]]],
        'eldor.bozorov' => ['Eldor Bozorov', 'customer', [['qrs', 'Bosh muhandis', true, true]]],
        'aygul.kurbanbayeva' => ['Aygul Kurbanbayeva', 'customer', [['nuk', 'Direktor', true, true]]],
        'sherali.matyoqubov' => ['Sherali Matyoqubov', 'customer', [['urg', 'Menejer', true, true]]],
        'komil.xudoyberdiyev' => ['Komil Xudoyberdiyev', 'customer', [['jzx', 'Taʼminot boʻyicha menejer', true, true]]],
        'muxlisa.tursunboyeva' => ['Muxlisa Tursunboyeva', 'customer', [['gul', 'Hisobchi', true, true]]],
        'behruz.choriyev' => ['Behruz Choriyev', 'customer', [['ter', 'Direktor', true, true]]],
        'rustam.abdullayev' => ['Rustam Abdullayev', 'supplier', [['txd', 'Savdo boʻlimi menejeri', true, true]]],
        'shahlo.ismoilova' => ['Shahlo Ismoilova', 'supplier', [['oti', 'Mijozlar bilan ishlash menejeri', true, true]]],
        'olim.nazarov' => ['Olim Nazarov', 'supplier', [['pqs', 'Savdo menejeri', true, true]]],
        'ahmed.rahman' => ['Ahmed Rahman', 'supplier', [['gos', 'Export sales manager', true, true]]],
    ];

    /**
     * Bulk offers per final status (on top of the curated ones).
     *
     * @var array<string, int>
     */
    private const BULK_OFFERS = ['draft' => 5, 'sent' => 7, 'accepted' => 10, 'rejected' => 5, 'expired' => 6];

    /**
     * Bulk direct orders per final status (on top of the curated ones and the orders from bulk accepted offers).
     *
     * @var array<string, int>
     */
    private const BULK_DIRECT_ORDERS = ['new' => 8, 'accepted' => 9, 'delivered' => 12, 'cancelled' => 6];

    /**
     * @var list<string>
     */
    private const REJECT_REASONS = [
        'Narx raqobatchinikidan yuqori.',
        'Mijoz byudjeti keyingi chorakka koʻchirildi.',
        'Mijoz boshqa model tanladi.',
        'Yetkazib berish muddati mos kelmadi.',
    ];

    /**
     * @var list<string>
     */
    private const CANCEL_REASONS = [
        'Mijoz buyurtmani bekor qildi: byudjet qisqartirildi.',
        'Mijoz xatolik bilan ikki marta buyurtma berdi.',
        'Toʻlov muddati oʻtdi, mijoz javob bermadi.',
        'Mijoz boshqa yetkazib beruvchini tanladi.',
    ];

    /**
     * @var array<string, User>
     */
    private array $staff = [];

    /**
     * @var array<string, User> sm1/sm2/sm3
     */
    private array $salesManagers = [];

    /**
     * @var array<int, User>
     */
    private array $usersById = [];

    private ?User $admin = null;

    private Warehouse $warehouse;

    /**
     * @var array<string, PriceType>
     */
    private array $priceTypes = [];

    /**
     * @var array<string, Product>
     */
    private array $products = [];

    /**
     * @var array<int, float> product id => on hand (1C)
     */
    private array $onHand = [];

    /**
     * @var array<string, Company>
     */
    private array $companies = [];

    /**
     * @var array<string, User>
     */
    private array $contacts = [];

    /**
     * @var array<string, list<User>> company key => contacts (primary-company contacts first)
     */
    private array $companyContacts = [];

    /**
     * @var array<string, PriceAgreement>
     */
    private array $priceAgreements = [];

    /**
     * @var array<string, list<array{0: string, 1: int, 2: ?int}>> agreement key => [sku, price, min qty]
     */
    private array $agreementItems = [];

    /**
     * @var array<string, Offer>
     */
    private array $offers = [];

    /**
     * @var array<string, Order>
     */
    private array $orders = [];

    /**
     * Bulk orders and their timeline, replayed to derive reservations and backorders.
     *
     * @var list<array{order: Order, accepted_at: ?CarbonInterface, closed_at: ?CarbonInterface}>
     */
    private array $salesTimelines = [];

    /**
     * @var array<string, ServiceTicket>
     */
    private array $serviceTickets = [];

    /**
     * Offer templates by key: standard (default, uz/ru/en), dealer (tenders; en incomplete), service (uz only).
     *
     * @var array<string, OfferTemplate>
     */
    private array $templates = [];

    public function run(): void
    {
        if (Company::query()->exists()) {
            $this->command?->warn('SampleDataSeeder skipped: companies already exist.');

            return;
        }

        fake()->seed(20261017);

        DB::transaction(function (): void {
            $this->loadStaff();
            $this->seedSettings();
            $this->seedCatalog();
            $this->seedCompanies();
            $this->seedLeads();
            $this->seedPriceAgreements();
            $this->seedOffers();
            $this->seedTenders();
            $this->seedOrdersAndDeliveries();
            $this->seedSalesVolume();
            $this->seedProcurement();
            $this->seedServiceTickets();
            $this->seedBillingOrders();
            $this->numberSalesDocumentsChronologically();
            $this->seedSalesContracts();
            // After numbering and contracts: invoices go through InvoiceWorkflow, which snapshots both.
            $this->seedInvoicesAndPayments();
            $this->seedKpi();
            $this->seedTasks();
            $this->seedTelegram();
            $this->seedIntegration();
        });
    }

    private function loadStaff(): void
    {
        foreach (['sales-manager', 'operator', 'finance', 'delivery', 'technical-service', 'purchase-manager'] as $role) {
            $this->staff[$role] = User::where('email', "{$role}@example.com")->firstOrFail();
        }

        $this->salesManagers['sm1'] = $this->staff['sales-manager'];
        foreach (self::EXTRA_SALES_MANAGERS as $key => [$email, $name]) {
            $this->salesManagers[$key] = User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'password' => SeedCredentials::hash(), 'email_verified_at' => now()],
            )->syncRoles(['sales-manager']);
        }

        $this->admin = User::role('admin')->first();

        foreach ([...array_values($this->staff), ...array_values($this->salesManagers), $this->admin] as $user) {
            if ($user !== null) {
                $this->usersById[$user->id] = $user;
            }
        }
    }

    private function seedSettings(): void
    {
        $settings = [
            'purchase_orders.approval_threshold_uzs' => 50_000_000,
            'supplier_invoices.price_tolerance_pct' => 1,
            'supplier_invoices.qty_tolerance' => 0,
            'documents.default_vat_rate' => 12,
            'offers.default_validity_days' => 14,
            'offers.draft_archive_days' => 30,
            'offers.draft_delete_days' => 60,
            // S14 R8 (Settings → Xizmat): texts printed on the intake receipt; the diagnosis product is set after the
            // catalog. Which unit conditions get a pre-sale test is config crm.service.pre_sale_testing_required_for.
            ServiceSettings::FEE_TEXT => [
                'uz' => 'Mijoz taʼmirdan voz kechsa, diagnostika haqi 150 000 soʻm (QQS bilan) olinadi.',
                'ru' => 'При отказе от ремонта взимается плата за диагностику 150 000 сум (с НДС).',
                'en' => 'If the repair is declined, a diagnosis fee of 150 000 UZS (incl. VAT) is charged.',
            ],
            ServiceSettings::STORAGE_TEXT => [
                'uz' => 'Tayyor uskuna 30 kun ichida olib ketilishi kerak; keyin saqlash pullik.',
                'ru' => 'Готовое оборудование нужно забрать в течение 30 дней; затем хранение платное.',
                'en' => 'Ready equipment must be collected within 30 days; storage is charged after that.',
            ],
        ];

        foreach ($settings as $key => $value) {
            Setting::create(['key' => $key, 'value' => $value, 'updated_by' => $this->admin?->id]);
        }

        // Our legal entity, shown on every offer document and customer link.
        CompanyDetails::save([
            'legal_name' => '"MYLABEL TRADE" MChJ',
            'address' => 'Toshkent sh., Chilonzor tumani, Bunyodkor koʻchasi, 12-uy',
            'tax_id' => '305987654',
            'vat_code' => '326050012345',
            'oked' => '46510',
            'director_name' => 'Rustam Aliyev',
            'bank_name' => '"Kapitalbank" ATB',
            'bank_account' => '20208000905123456001',
            'bank_mfo' => '01158',
            'phone' => '998712004545',
            'email' => 'sales@mylabel.uz',
            'website' => 'mylabel.uz',
        ], $this->admin);

        // Work phones shown to clients as the manager's contact; one manager has none (falls back to the company phone).
        foreach ([[$this->salesManagers['sm1'], '998901234567'], [$this->salesManagers['sm2'], '998935551122'], [$this->staff['operator'], '998712004546']] as [$user, $phone]) {
            $user->forceFill(['work_phone' => $phone])->save();
        }

        $texts = OfferTemplateFactory::STANDARD_TEXTS;
        $this->templates['standard'] = OfferTemplate::create([
            'name' => 'Standart tijorat taklifi', 'accent_color' => '#1E3A8A', 'signatory_name' => 'Rustam Aliyev',
            'texts' => $texts, 'columns' => OfferTemplate::COLUMNS, 'is_default' => true, 'is_active' => true, 'sort_order' => 1,
            'created_by' => $this->admin?->id, 'updated_by' => $this->admin?->id,
        ]);

        $dealerTexts = $texts;
        $dealerTexts['uz']['title'] = 'Diler va tender uchun tijorat taklifi';
        $dealerTexts['uz']['payment_terms'] = '50% oldindan toʻlov, qolgan 50% — yetkazib berilgandan keyin 10 bank kuni ichida.';
        $dealerTexts['ru']['title'] = 'Коммерческое предложение для дилеров и тендеров';
        $dealerTexts['ru']['payment_terms'] = '50% предоплата, оставшиеся 50% — в течение 10 банковских дней после поставки.';
        $dealerTexts['en'] = ['title' => 'Dealer and tender offer', 'intro' => 'Prices are valid for the quantities listed.', 'payment_terms' => '', 'delivery' => '', 'warranty' => '', 'footer' => '', 'position' => 'Director'];
        $this->templates['dealer'] = OfferTemplate::create([
            'name' => 'Diler / tender', 'accent_color' => '#0F766E', 'signatory_name' => 'Rustam Aliyev',
            'texts' => $dealerTexts, 'columns' => [...OfferTemplate::COLUMNS, 'vat' => true], 'is_default' => false, 'is_active' => true, 'sort_order' => 2,
            'created_by' => $this->admin?->id, 'updated_by' => $this->admin?->id,
        ]);

        $this->templates['service'] = OfferTemplate::create([
            'name' => 'Servis xizmatlari', 'accent_color' => '#B45309', 'signatory_name' => 'Rustam Aliyev',
            'texts' => ['uz' => [
                'title' => 'Servis xizmatlari boʻyicha taklif',
                'intro' => 'Printer va skanerlarga texnik xizmat koʻrsatish boʻyicha taklifimiz.',
                'payment_terms' => 'Ish bajarilgandan keyin 5 bank kuni ichida toʻlov.',
                'delivery' => '', 'warranty' => 'Bajarilgan ishlarga 3 oy kafolat.', 'footer' => '', 'position' => 'Servis boʻlimi boshligʻi',
            ]],
            'columns' => [...OfferTemplate::COLUMNS, 'sku' => false], 'is_default' => false, 'is_active' => true, 'sort_order' => 3,
            'created_by' => $this->admin?->id, 'updated_by' => $this->admin?->id,
        ]);
    }

    /**
     * The fixed contact role a free-text position most likely means.
     */
    private static function contactRoleFor(string $position): ContactRole
    {
        $position = mb_strtolower($position);

        return match (true) {
            str_contains($position, 'direktor') || str_contains($position, 'rahbar') => ContactRole::Owner,
            str_contains($position, 'hisobchi') => ContactRole::Accountant,
            str_contains($position, 'it ') || str_starts_with($position, 'it') || str_contains($position, 'muhandis') => ContactRole::It,
            str_contains($position, 'taʼminot') || str_contains($position, 'xarid') => ContactRole::Supply,
            default => ContactRole::Other,
        };
    }

    private function seedCatalog(): void
    {
        foreach (self::PRICE_TYPES as $code => [$name, $isDefault]) {
            $this->priceTypes[$code] = PriceType::create([
                'code' => $code, 'name' => $name, 'is_default' => $isDefault, 'external_1c_id' => (string) Str::uuid(),
            ]);
        }

        $brands = collect(self::BRANDS)->map(fn (array $brand, string $slug): Brand => Brand::create(['name' => $brand[0], 'slug' => $slug]));

        $categories = [];
        foreach (self::CATEGORIES as $slug => [$name, $parentSlug, $icon, $sort, $nameRu, $nameEn]) {
            $categories[$slug] = Category::create([
                'parent_id' => $parentSlug !== null ? $categories[$parentSlug]->id : null,
                'name' => $name, 'name_translations' => ['uz' => $name, 'ru' => $nameRu, 'en' => $nameEn], 'slug' => $slug, 'icon' => $icon, 'sort' => $sort, 'is_active' => true,
                'draw_images' => in_array($slug, self::DRAWING_CATEGORIES, true) ? true : null,
                'seo_title' => "{$name} — Toshkentda sotib olish",
            ]);
        }

        $this->seedSpecAttributes($categories);

        $this->warehouse = Warehouse::create([
            'code' => 'TSH-01',
            'name' => 'Asosiy ombor (Toshkent)',
            'address' => 'Toshkent sh., Sergeli tumani, Yangi Sergeli koʻchasi, 12-uy',
            'is_active' => true,
            'external_1c_id' => (string) Str::uuid(),
        ]);
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id, 'updated_by' => $this->admin?->id]);

        foreach (self::PRODUCTS as $sku => [$name, $brand, $category, $kind, $basePrice, $warrantyMonths, $onHand]) {
            [$minOrderQty, $packQty] = self::ROLL_PACKS[$category] ?? [1, 1];

            $product = Product::create([
                'external_1c_id' => (string) Str::uuid(),
                'sku' => $sku,
                'name' => $name,
                'unit' => self::UNIT_OVERRIDES[$sku] ?? match (true) {
                    isset(self::ROLL_PACKS[$category]) => 'roll',
                    $kind === ProductKind::Service => 'hour',
                    default => 'pcs',
                },
                'base_price' => DocumentTotals::wholeSum($basePrice),
                'vat_rate' => 12,
                'slug' => Slug::from($name),
                'category_id' => $categories[$category]->id,
                'brand_id' => $brand !== null ? $brands[$brand]->id : null,
                'kind' => $kind,
                // Devices are serialized and carry a warranty; labels, ribbons and paper are roll consumables.
                'is_serialized' => $kind === ProductKind::Equipment,
                'warranty_months' => $warrantyMonths,
                'min_order_qty' => $minOrderQty,
                'pack_qty' => $packQty,
                'country_of_origin' => $brand !== null ? self::BRANDS[$brand][1] : null,
                'status' => ProductStatus::Active,
                'badge' => self::BADGES[$sku] ?? null,
                'description' => self::DESCRIPTIONS[$sku] ?? null,
                'saas_pricing' => self::SAAS_PRICING[$sku] ?? null,
                'saas_from_price' => isset(self::SAAS_PRICING[$sku]) ? SaasCalculator::fromPriceFor(SaasPricing::fromArray(self::SAAS_PRICING[$sku])) : null,
                'seo_title' => "{$name} — narxi va xususiyatlari",
                // ru/en SEO titles (S7); the few uz descriptions stay untranslated, so "Missing translation" has examples.
                'translations' => ['ru' => ['seo_title' => "{$name} — цена и характеристики"], 'en' => ['seo_title' => "{$name} — price and specifications"]],
                'source_system' => '1c',
                'synced_at' => now()->subHour(),
            ]);
            $this->products[$sku] = $product;

            foreach (self::PRICE_TYPES as $code => [, , $factor]) {
                $product->prices()->create([
                    'price_type_id' => $this->priceTypes[$code]->id,
                    // Cheap rolls round to 100 sum, everything else to 1 000 sum.
                    'price' => DocumentTotals::wholeSum(round($basePrice * $factor, $basePrice < 100_000 ? -2 : -3)),
                    'synced_at' => now()->subHour(),
                ]);
            }

            if ($onHand !== null) {
                $product->stockBalances()->create([
                    'warehouse_id' => $this->warehouse->id, 'on_hand' => $onHand, 'synced_at' => now()->subMinutes(15),
                ]);
            }
            $this->onHand[$product->id] = (float) ($onHand ?? 0);
        }

        $this->seedSpecs();
    }

    /**
     * Spec attribute definitions and which categories use them (CRM-owned).
     *
     * @param  array<string, Category>  $categories
     */
    private function seedSpecAttributes(array $categories): void
    {
        $locales = ['uz', 'ru', 'en'];
        $attributes = [];

        foreach (self::ATTRIBUTES as $key => [$type, $unit, $labels, $options, $specField]) {
            $attributes[$key] = ProductAttribute::create([
                'key' => $key,
                'type' => $type,
                'unit' => $unit,
                'labels' => array_combine($locales, $labels),
                'options' => $options === null ? null : collect($options)
                    ->map(fn (array $optionLabels, string|int $value): array => ['value' => (string) $value, 'labels' => array_combine($locales, $optionLabels)])
                    ->values()->all(),
                'spec_field' => $specField,
            ]);
        }

        foreach (self::CATEGORY_ATTRIBUTES as $categorySlug => $keys) {
            $sort = 0;
            foreach ($keys as $key => $isFilterable) {
                $categories[$categorySlug]->specAttributes()->attach($attributes[$key]->id, ['is_filterable' => $isFilterable, 'sort' => $sort += 10]);
            }
        }
    }

    /**
     * Spec values, the typed label printer / label / ribbon specs and the compatibility list (all CRM-owned).
     */
    private function seedSpecs(): void
    {
        foreach (self::SPEC_VALUES as $sku => $values) {
            $this->products[$sku]->syncSpecValues($values);
        }

        foreach (self::PRINTER_SPECS as $sku => [$method, $dpi, $printWidth, $mediaWidth, $cores, $maxRoll, $ribbonWidth, $ribbonLength, $ribbonCore, $windings]) {
            $this->products[$sku]->labelPrinterSpec()->create([
                'print_method' => $method, 'dpi' => $dpi, 'max_print_width_mm' => $printWidth, 'max_media_width_mm' => $mediaWidth,
                'accepted_core_mm' => $cores, 'max_roll_diameter_mm' => $maxRoll, 'ribbon_max_width_mm' => $ribbonWidth,
                'ribbon_max_length_m' => $ribbonLength, 'ribbon_core_mm' => $ribbonCore, 'ribbon_windings' => $windings,
            ]);
        }

        foreach (self::LABEL_SPECS as $sku => [$width, $height, $columns, $material, $core, $perRoll, $rollDiameter]) {
            $this->products[$sku]->labelSpec()->create([
                'roll_width_mm' => LabelSpec::rollWidthFor($width, $columns), 'columns' => $columns, 'width_mm' => $width,
                'height_mm' => $height, 'material' => $material, 'core_mm' => $core, 'labels_per_roll' => $perRoll,
                'roll_diameter_mm' => $rollDiameter,
            ]);
        }

        foreach (self::RIBBON_SPECS as $sku => [$type, $width, $length, $core, $winding]) {
            $this->products[$sku]->ribbonSpec()->create([
                'type' => $type, 'width_mm' => $width, 'length_m' => $length, 'core_mm' => $core, 'winding' => $winding,
            ]);
        }

        foreach (self::RECEIPT_SPECS as $sku => [$width, $core, $length, $diameter, $paper]) {
            $this->products[$sku]->receiptRollSpec()->create([
                'paper_width_mm' => $width, 'core_mm' => $core, 'length_m' => $length, 'outer_diameter_mm' => $diameter, 'paper_type' => $paper,
            ]);
        }

        foreach (self::COMPATIBILITY as $partSku => $fits) {
            foreach ($fits as $fit) {
                // DatabaseSeeder runs without model events, so model_key is set here rather than by the saving hook.
                $this->products[$partSku]->compatibilities()->forceCreate(isset($this->products[$fit])
                    ? ['compatible_product_id' => $this->products[$fit]->id]
                    : ['model_name' => $fit, 'model_key' => ProductCompatibility::modelKey($fit)]);
            }
        }
    }

    private function seedCompanies(): void
    {
        foreach (self::COMPANIES as $key => [$legalName, $shortName, $taxId, $isClient, $isSupplier, $priceType, $terms, $creditLimit, $managerKey, $status, $city, $region, $street, $areaCode]) {
            $isDomestic = $key !== 'gos';

            $company = Company::create([
                'legal_name' => $legalName,
                'short_name' => $shortName,
                'tax_id' => $taxId,
                'is_client' => $isClient,
                'is_supplier' => $isSupplier,
                'price_type_id' => $priceType !== null ? $this->priceTypes[$priceType]->id : null,
                'payment_terms_days' => $terms,
                'credit_limit' => $creditLimit,
                'manager_id' => $managerKey !== null ? $this->salesManagers[$managerKey]->id : null,
                'status' => $status,
                'email' => 'info@'.Str::slug($shortName).'.example',
                'phone' => $isDomestic ? '998'.$areaCode.fake()->numerify('#######') : '97148800000',
                'notes' => $status === CompanyStatus::Blocked ? 'Muddati oʻtgan qarzdorlik sababli bloklangan.' : null,
                // Regular clients with a credit line sign one contract a year; the others one per order.
                'contract_type' => $isClient ? ($creditLimit !== null ? ContractType::Annual : ContractType::PerOrder) : null,
                'external_1c_id' => (string) Str::uuid(),
                // S8: a foreign supplier has no STIR; country + its registration number identify it.
                'is_foreign' => ! $isDomestic,
                'country' => $isDomestic ? null : 'AE',
                'foreign_registration_no' => $isDomestic ? null : 'JAFZA-'.fake()->numerify('######'),
                'blocked_at' => $status === CompanyStatus::Blocked ? now()->subDays(12) : null,
                'blocked_by' => $status === CompanyStatus::Blocked ? $this->admin?->id : null,
                'block_reason' => $status === CompanyStatus::Blocked ? 'Muddati oʻtgan qarzdorlik sababli bloklangan.' : null,
            ]);

            $address = $isDomestic ? "{$city} sh., {$region}, {$street}" : $street;
            $company->addresses()->create([
                'type' => AddressType::Legal,
                'address' => $address,
                'city' => $city,
                'region' => $region,
                'postal_code' => $isDomestic ? ($city === 'Toshkent' ? '100' : '1'.fake()->numerify('#')).fake()->numerify('###') : null,
                'is_default' => ! $isClient,
            ]);

            if ($isClient) {
                $company->addresses()->create([
                    'type' => AddressType::Delivery,
                    'address' => "{$address} (ombor kirish eshigi)",
                    'city' => $city,
                    'region' => $region,
                    'contact_name' => 'Qabul qiluvchi xodim',
                    'contact_phone' => '9989'.fake()->numerify('0#######'),
                    'is_default' => true,
                ]);
            }

            $company->bankAccounts()->create($isDomestic
                ? ['bank_name' => fake()->randomElement(['Kapitalbank ATB', 'Hamkorbank ATB', 'Ipoteka-bank ATIB', 'Asakabank AJ', 'Oʻzsanoatqurilishbank ATB']), 'mfo' => fake()->numerify('00###'), 'account_number' => '20208000'.fake()->numerify('############'), 'currency' => 'UZS', 'is_default' => true]
                : ['bank_name' => 'Emirates NBD', 'swift' => 'EBILAEAD', 'account_number' => 'AE070331234567890123456', 'currency' => 'USD', 'is_default' => true]);

            $this->companies[$key] = $company;
            $this->companyContacts[$key] = [];
        }

        // SEED_PASSWORD outside local / testing (user 2026-11-29).
        $password = SeedCredentials::hash();

        foreach (self::CONTACTS as $login => [$name, $role, $memberships]) {
            $user = User::create(['name' => $name, 'email' => "{$login}@example.com", 'password' => $password]);
            $user->forceFill([
                'phone' => $login === 'ahmed.rahman' ? '971501234567' : '9989'.fake()->unique()->numerify('########'),
                'locale' => $login === 'ahmed.rahman' ? 'en' : fake()->randomElement(['uz', 'uz', 'ru']),
                'email_verified_at' => now(),
            ])->save();
            $user->assignRole($role);

            foreach ($memberships as [$companyKey, $position, $isPrimary, $canOrder]) {
                $user->companies()->attach($this->companies[$companyKey]->id, [
                    'contact_role' => self::contactRoleFor($position)->value, 'position' => $position, 'is_primary' => $isPrimary, 'can_order' => $canOrder,
                ]);

                if ($canOrder) {
                    $this->companyContacts[$companyKey][] = $user;
                }
            }

            $this->contacts[$login] = $user;
        }

        // One default contact for offers per company: the first contact who may order.
        foreach ($this->companyContacts as $companyKey => $contacts) {
            if ($contacts !== []) {
                $this->companies[$companyKey]->forceFill(['default_contact_user_id' => $contacts[0]->id])->save();
            }
        }
    }

    private function seedLeads(): void
    {
        $leads = [
            ['Dilshod Nazarov', 'Olmazor Savdo MChJ', LeadSource::Site, [LeadStatus::New], null, 'sm1', null],
            ['Gulnora Qodirova', 'Bektemir Sanoat AJ', LeadSource::Telegram, [LeadStatus::New, LeadStatus::InProgress], null, 'sm1', null],
            ['Sardor Ergashev', 'Uchtepa Agro XK', LeadSource::Phone, [LeadStatus::New, LeadStatus::InProgress, LeadStatus::Lost], null, 'sm1', 'Narx raqobatchinikidan yuqori deb topildi.'],
            ['Bekzod Saidov', 'Mirobod Logistika AJ', LeadSource::Referral, [LeadStatus::New, LeadStatus::InProgress, LeadStatus::Converted], 'mlg', 'sm1', null],
            ['Feruza Aliyeva', null, LeadSource::Tender, [LeadStatus::New], null, 'sm1', null],
            ['Islom Rajabov', 'Navoiy Kon Texnika MChJ', LeadSource::Site, [LeadStatus::New], null, null, 'Saytdan: 10 ta TSD narxini soʻradi.'],
            ['Madina Qobilova', 'Qoʻqon Bosmaxonasi XK', LeadSource::Telegram, [LeadStatus::New], null, null, null],
            ['Timur Ibragimov', 'Chirchiq Kimyo AJ', LeadSource::Email, [LeadStatus::New, LeadStatus::InProgress], null, 'sm2', null],
            ['Gavhar Yoʻldosheva', 'Samarqand Medtex AJ', LeadSource::Phone, [LeadStatus::New, LeadStatus::InProgress, LeadStatus::Converted], 'smt', 'sm2', null],
            ['Azamat Sultonov', 'Olmaliq Metall Servis MChJ', LeadSource::Referral, [LeadStatus::New, LeadStatus::InProgress], null, 'sm3', null],
            ['Nargiza Fayziyeva', 'Buxoro Paxta Klaster MChJ', LeadSource::Site, [LeadStatus::New, LeadStatus::InProgress, LeadStatus::Converted], 'bxk', 'sm3', null],
            ['Rustam Haydarov', 'Denov Savdo XK', LeadSource::Phone, [LeadStatus::New, LeadStatus::Lost], null, 'sm3', 'Mijoz ehtiyoji yoʻq: skanerlar ijaraga olingan.'],
        ];

        foreach ($leads as $index => [$name, $companyName, $source, $statuses, $companyKey, $managerKey, $notes]) {
            $manager = $managerKey !== null ? $this->salesManagers[$managerKey] : null;
            $lead = Lead::create([
                'name' => $name,
                'company_name' => $companyName,
                'contact_phone' => '9989'.fake()->numerify('########'),
                'contact_email' => Str::slug($name, '.').'@example.com',
                'source' => $source,
                'status' => end($statuses),
                'manager_id' => $manager?->id,
                'company_id' => $companyKey !== null ? $this->companies[$companyKey]->id : null,
                'notes' => $notes,
            ]);
            $this->recordHistory($lead, $statuses, $manager, now()->subDays(5 + 4 * $index));
        }

        // Shop form leads (S5): unassigned, the visitor's answers in details; the repair request came from a known
        // client's contact phone (matched, not converted).
        $knownCompany = $this->companies['tos'] ?? null;
        $knownContact = $knownCompany?->contacts()->whereNotNull('phone')->first();
        $formLeads = [
            ['Kamola Ergasheva', 'Yunusobod Market MChJ', '998901112233', LeadKind::OfferRequest, ['need' => '5 ta Honeywell 1470g skaner va 2 ta chek printeri, Toshkentga yetkazib berish bilan', 'company' => 'Yunusobod Market MChJ', 'page' => '/', 'language' => 'uz'], null, null, 3],
            ['Игорь Ким', 'Chilonzor Pharm', '998935554433', LeadKind::CustomLabel, ['roll_width' => '61', 'label_width' => '58', 'label_height' => '40', 'columns' => '1', 'core' => '40', 'material' => 'polypropylene', 'quantity' => '20 000', 'company' => 'Chilonzor Pharm', 'comment' => 'Логотип и штрихкод, хранение в холодильнике', 'page' => '/ru/custom', 'language' => 'ru'], null, null, 8],
            [$knownContact?->name ?? 'Botir Rasulov', $knownCompany?->legal_name, $knownContact?->phone ?? '998977778899', LeadKind::Repair, ['device_model' => 'Zebra ZD421t', 'serial' => 'D4J214501', 'fault' => 'Etiketka xira va chiziqli chiqadi', 'page' => '/service', 'language' => 'uz'], $knownCompany, $knownContact, 20],
            ['Nodir Qosimov', null, '998946667788', LeadKind::Callback, ['comment' => 'TSDni 1C bilan ulash boʻyicha maslahat', 'page' => '/catalog/scanners', 'language' => 'uz'], null, null, 45],
        ];

        foreach ($formLeads as [$name, $companyName, $phone, $kind, $details, $matchedCompany, $matchedUser, $minutesAgo]) {
            $lead = Lead::create([
                'name' => $name,
                'company_name' => $companyName,
                'contact_phone' => $phone,
                'source' => LeadSource::Site,
                'status' => LeadStatus::New,
                'kind' => $kind,
                'details' => $details,
                'matched_company_id' => $matchedCompany?->id,
                'matched_user_id' => $matchedUser?->id,
            ]);
            $this->recordHistory($lead, [LeadStatus::New], null, now()->subMinutes($minutesAgo), StatusChangeSource::Storefront);
        }
    }

    private function seedPriceAgreements(): void
    {
        $agreements = [
            'tos-2026' => ['tos', [PriceAgreementStatus::Draft, PriceAgreementStatus::Active], now()->subMonths(6)->startOfMonth(), now()->addMonths(6)->endOfMonth(), [
                ['ML-RW-110300-O', 85_000, 10], ['ML-TE-5840-700', 29_000, null], ['ZD4A042-30EM00EZ', 6_150_000, null],
            ]],
            'hms-2026' => ['hms', [PriceAgreementStatus::Draft, PriceAgreementStatus::Active], now()->subMonths(4)->startOfMonth(), now()->addMonths(8)->endOfMonth(), [
                ['ML-RP-5830', 3_100, 50], ['1470G2D-2USB-1-R', 1_250_000, null], ['XP-58IIH-U', 390_000, null],
            ]],
            'ofp-2026' => ['ofp', [PriceAgreementStatus::Draft, PriceAgreementStatus::Active], now()->subDays(100), now()->addDays(265), [
                ['ML-RW-57300-O', 46_000, null], ['011-G53A02-000', 3_250_000, null], ['DT50-SH', 4_400_000, null], ['ML-TE-3020-2000', 25_000, 50],
            ]],
            'ybm-2025' => ['ybm', [PriceAgreementStatus::Draft, PriceAgreementStatus::Active, PriceAgreementStatus::Expired], now()->subYear()->startOfYear(), now()->subYear()->endOfYear(), [
                ['ML-RP-8080', 8_000, 50],
            ]],
            'mlg-draft' => ['mlg', [PriceAgreementStatus::Draft], now()->addMonth()->startOfMonth(), now()->addYear()->endOfYear(), [
                ['ML-TE-5840-700', 28_000, 20], ['99-065A101-00LF00', 2_550_000, null],
            ]],
            // S8: an agreement ending within the 14-day reminder window.
            'ctk-ending' => ['ctk', [PriceAgreementStatus::Draft, PriceAgreementStatus::Active], today()->subMonths(11), today()->addDays(10), [
                ['ML-RW-57300-O', 47_500, null], ['XP-58IIH-U', 395_000, null],
            ]],
        ];

        foreach ($agreements as $key => [$companyKey, $statuses, $validFrom, $validTo, $items]) {
            $company = $this->companies[$companyKey];
            $isApproved = in_array(PriceAgreementStatus::Active, $statuses, true);
            $agreement = PriceAgreement::factory()->create([
                'status' => end($statuses),
                'company_id' => $company->id,
                'manager_id' => $company->manager_id,
                'created_by' => $company->manager_id ?? $this->staff['sales-manager']->id,
                'approved_by' => $isApproved ? $this->admin?->id : null,
                'approved_at' => $isApproved ? $validFrom : null,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
            ]);

            foreach ($items as $index => [$sku, $price]) {
                $agreement->items()->create([
                    'line_no' => $index + 1, 'product_id' => $this->products[$sku]->id, 'price' => DocumentTotals::wholeSum($price),
                ]);
            }

            $this->recordHistory($agreement, $statuses, $this->usersById[$company->manager_id] ?? $this->staff['sales-manager'], $validFrom->copy()->subDays(5));

            $this->priceAgreements[$key] = $agreement;
            $this->agreementItems[$key] = $items;
        }

        // S8: the draft waits for an admin's activation (sidebar badge, Waiting chip).
        $waiting = $this->priceAgreements['mlg-draft'];
        $waiting->forceFill(['submitted_at' => now()->subDay(), 'submitted_by' => $waiting->created_by])->save();
        $waiting->statusHistory()->create([
            'from_status' => 'draft', 'to_status' => 'draft', 'event' => DocumentHistoryEvent::Submitted, 'user_id' => $waiting->created_by,
            'source' => StatusChangeSource::User, 'created_at' => now()->subDay(),
        ]);
    }

    /**
     * Curated offers the rest of the chain (orders A/E, tender, tasks) refers to.
     */
    private function seedOffers(): void
    {
        $sm = $this->salesManagers;

        $offers = [
            'draft' => ['sqi', OfferStatus::Draft, OfferSource::Crm, $sm['sm3'], 'otabek.xolmatov', 2, [['XP-365B-U', 4], ['ML-TE-4325-2000', 10]]],
            // Created by sm1 for a client managed by sm2: visible to both.
            'sent' => ['ctk', OfferStatus::Sent, OfferSource::Crm, $sm['sm1'], 'malika.tursunova', 4, [['1470G2D-2USB-1-R', 2], ['QD2590-BKK1S', 1]]],
            'accepted' => ['tos', OfferStatus::Accepted, OfferSource::Crm, $sm['sm1'], 'aziz.karimov', 24, [['ZD4A042-30EM00EZ', 3], ['ML-RW-110300-O', 20]]],
            'rejected' => ['ybm', OfferStatus::Rejected, OfferSource::Crm, $sm['sm1'], 'jasur.yusupov', 30, [
                ['RS51B0-TBSNWR', 2, 6_560_000, ['discount_pct' => 5]],
            ]],
            'expired' => ['sqi', OfferStatus::Expired, OfferSource::Crm, $sm['sm3'], 'otabek.xolmatov', 40, [['99-065A101-00LF00', 1]]],
            'storefront' => ['ybm', OfferStatus::Sent, OfferSource::Website, $this->contacts['jasur.yusupov'], 'jasur.yusupov', 1, [
                ['CTS310IIXEBX', 2], ['ML-RP-8080', 50],
            ]],
            'tender' => ['mlg', OfferStatus::Accepted, OfferSource::Crm, $sm['sm1'], 'bekzod.saidov', 35, [['ZT41142-T0E0000Z', 2], ['ML-TE-5840-700', 10]]],
        ];

        foreach ($offers as $key => [$companyKey, $status, $source, $creator, $contact, $daysAgo, $lines]) {
            $this->offers[$key] = $this->createOffer($companyKey, $status, $source, $creator, $this->contacts[$contact], $this->dayAt($daysAgo, 10), $lines, [
                'notes' => $source === OfferSource::Website ? 'Saytdan soʻrov: yetkazib berish ertalab, soat 10:00 gacha.' : null,
                'reject_comment' => $status === OfferStatus::Rejected ? 'Mijoz chegirmani yetarli deb hisoblamadi.' : null,
                'template' => $key === 'tender' ? 'dealer' : 'standard',
            ]);
        }
    }

    private function seedTenders(): void
    {
        // S15: a draft offer linked while preparing (deadline in 2 days: due soon, the 3-day reminder already sent), one
        // overdue preparing tender, a won one (accepted offer → order E), two lost (reason + winner), one cancelled.
        $tenders = [
            ['ctk', 'Klinika uchun 2D skanerlar xaridi', [TenderStatus::Preparing], now()->addDays(12), 40_000_000, null, []],
            ['sqi', 'Ombor uchun etiketka printerlari va etiketkalar', [TenderStatus::Preparing], now()->addDays(2)->setTime(15, 0), 55_000_000, 'draft', ['reminded_3d_at' => now()->subHours(20)]],
            ['mlg', 'Logistika markazi uchun sanoat printerlari', [TenderStatus::Preparing, TenderStatus::Submitted, TenderStatus::Won], now()->subDays(36), 30_000_000, 'tender', ['portal_contract_ref' => 'UZEX-2026-'.fake()->numerify('#####')]],
            ['ybm', 'Termoetiketkalar yetkazib berish (yillik)', [TenderStatus::Preparing, TenderStatus::Submitted, TenderStatus::Lost], now()->subDays(25), 18_000_000, null, [
                'lost_reason' => TenderLostReason::Price, 'winner_name' => 'Etiketka Servis MChJ', 'winner_price' => 16_400_000,
            ]],
            ['nam', 'Hududiy boʻlimlar uchun TSD', [TenderStatus::Preparing, TenderStatus::Submitted], now()->addDays(9), 95_000_000, null, []],
            ['bxk', 'Etiketka va ribbonlar (yillik shartnoma)', [TenderStatus::Preparing], now()->subHours(5), 48_000_000, null, [
                'reminded_3d_at' => now()->subDays(3), 'reminded_1d_at' => now()->subDay(), 'reminded_3h_at' => now()->subHours(8),
            ]],
            ['smt', 'Laboratoriya uchun etiketka printerlari', [TenderStatus::Preparing, TenderStatus::Cancelled], now()->subDays(15), 22_000_000, null, ['cancel_reason' => 'Buyurtmachi lotni bekor qildi.']],
            ['uzt', 'Ishlab chiqarish uchun sanoat printerlari va ribbonlar', [TenderStatus::Preparing, TenderStatus::Submitted, TenderStatus::Lost], now()->subDays(50), 70_000_000, null, [
                'lost_reason' => TenderLostReason::Specs,
            ]],
        ];

        foreach ($tenders as $index => [$companyKey, $title, $statuses, $deadline, $amount, $offerKey, $extra]) {
            $company = $this->companies[$companyKey];
            $manager = $this->usersById[$company->manager_id] ?? $this->staff['sales-manager'];
            $tender = Tender::create([
                'company_id' => $company->id,
                'title' => $title,
                'platform' => 'xarid.uzex.uz',
                'external_ref' => fake()->numerify('2610#####'),
                'deadline_at' => $deadline,
                'amount' => $amount,
                'manager_id' => $manager->id,
                'created_by' => $manager->id,
                'offer_id' => $offerKey !== null ? $this->offers[$offerKey]->id : null,
                'status' => end($statuses),
                ...$extra,
            ]);
            $this->recordHistory($tender, $statuses, $manager, now()->subDays(60 - 3 * $index));
        }
    }

    private function seedOrdersAndDeliveries(): void
    {
        $operator = $this->staff['operator'];
        $courier = $this->staff['delivery'];

        // A: from the accepted offer, under the price agreement; partly delivered (S10): a full delivery, a partial one
        // (one ribbon box damaged, back in open) and a pending courier delivery for the rest. Order stays accepted 1/2.
        $orderA = $this->createOrderFromOffer($this->offers['accepted'], OrderStatus::Accepted, ['sync_state' => SyncState::Synced]);
        [$printerLine, $tonerLine] = $orderA->items->all();
        $this->delivery($orderA, [DeliveryStatus::Pending, DeliveryStatus::Delivered], now()->subDays(6), [[$printerLine, 2, 2], [$tonerLine, 10, 10]], [
            'courier' => $courier, 'courier_instructions' => 'Qabulxonaga topshiring, 2-qavat. Kelishdan oldin qoʻngʻiroq qiling.',
        ]);
        $this->delivery($orderA, [DeliveryStatus::Pending, DeliveryStatus::Partial], now()->subDays(2), [[$printerLine, 1, 1], [$tonerLine, 9, 8]], [
            'courier' => $courier, 'reason' => [DeliveryShortReason::Damaged, 'Bitta ribbon qutisi shikastlangan, mijoz qabul qilmadi.'],
        ]);
        $this->delivery($orderA, [DeliveryStatus::Pending], now()->addDay()->setTime(10, 0), [[$tonerLine, 2, null]], ['courier' => $courier]);
        $this->reserve($tonerLine, 2, ReservationStatus::Active);

        // B: direct order (no offer), fully delivered in one pickup at the desk.
        $orderB = $this->createDirectOrder('ybm', $this->salesManagers['sm1'], OrderStatus::Delivered, $this->dayAt(21, 11), [['99-065A101-00LF00', 1], ['ML-TE-5840-700', 10]], [
            'sync_state' => SyncState::Synced, 'final_at' => now()->subDays(9)->addHours(4),
        ]);
        // Picked up in two trips on the same day (the printer, then the labels): two deliveries, two invoices, one
        // payment covering both (S11).
        [$printerLineB, $labelsLineB] = $orderB->items->all();
        $this->delivery($orderB, [DeliveryStatus::Pending, DeliveryStatus::Delivered], now()->subDays(9)->setTime(10, 0), [[$printerLineB, (float) $printerLineB->qty, (float) $printerLineB->qty]], [
            'method' => DeliveryMethod::Pickup, 'power_of_attorney_no' => '47/2026',
        ]);
        $this->delivery($orderB, [DeliveryStatus::Pending, DeliveryStatus::Delivered], now()->subDays(9)->setTime(14, 0), [[$labelsLineB, (float) $labelsLineB->qty, (float) $labelsLineB->qty]], [
            'method' => DeliveryMethod::Pickup, 'power_of_attorney_no' => '47/2026',
        ]);

        // C: new direct order, nothing reserved yet.
        $this->createDirectOrder('ctk', $this->salesManagers['sm2'], OrderStatus::New, now()->subDay(), [['1470G2D-2USB-1-R', 1], ['QD2590-BKK1S', 1]]);

        // D: cancelled after acceptance, its planned delivery cancelled and reservation released.
        $orderD = $this->createDirectOrder('sqi', $this->salesManagers['sm3'], OrderStatus::Cancelled, $this->dayAt(10, 9), [['011-G53A02-000', 2]], [
            'sync_state' => SyncState::Synced, 'cancel_after_accept' => true, 'final_at' => now()->subHours(20),
            'cancel_comment' => 'Mijoz buyurtmani bekor qildi: byudjet qisqartirildi.',
        ]);
        $this->delivery($orderD, [DeliveryStatus::Pending, DeliveryStatus::Cancelled], now()->subDays(1), [[$orderD->items->first(), 2, null]], ['courier' => $courier]);
        $this->reserve($orderD->items->first(), 2, ReservationStatus::Released);

        // E: from the won tender's offer; the industrial printer line is a backorder (no stock), reserved in full and bought back-to-back.
        $orderE = $this->createOrderFromOffer($this->offers['tender'], OrderStatus::Accepted, ['sync_state' => SyncState::Failed]);
        $mfpLineE = $orderE->items->firstWhere('sku', 'ZT41142-T0E0000Z');
        $mfpLineE->update(['is_backorder' => true]);
        $this->reserve($mfpLineE, 2, ReservationStatus::Active);
        $tonerLineE = $orderE->items->firstWhere('sku', 'ML-TE-5840-700');
        // Handed to a transport company (the regions); the courier takes it to the carrier's office.
        $this->delivery($orderE, [DeliveryStatus::Pending], now()->addDay(), [[$tonerLineE, 10, null]], [
            'courier' => $courier, 'method' => DeliveryMethod::TransportCompany, 'carrier_name' => 'Fargo Express', 'tracking_no' => null,
        ]);
        $this->reserve($tonerLineE, 10, ReservationStatus::Active);

        foreach ([$orderA, $orderB, $orderD, $orderE] as $order) {
            $order->update(['assigned_user_id' => $operator->id]);
        }

        $this->orders = ['A' => $orderA, 'B' => $orderB, 'D' => $orderD, 'E' => $orderE];
    }

    /**
     * Bulk offers and orders over the last ~90 days, so every list, filter and status has rows for every role.
     */
    private function seedSalesVolume(): void
    {
        $activeClients = collect($this->companies)
            ->filter(fn (Company $company): bool => $company->is_client && $company->status === CompanyStatus::Active)
            ->keys()
            ->all();

        $clientCycle = fn (int $index): string => $activeClients[($index * 7 + 3) % count($activeClients)];
        $index = 0;
        $acceptedOffers = [];

        foreach (self::BULK_OFFERS as $statusValue => $count) {
            $status = OfferStatus::from($statusValue);

            for ($i = 0; $i < $count; $i++, $index++) {
                $companyKey = $clientCycle($index);
                $company = $this->companies[$companyKey];
                $isStorefront = $company->manager_id !== null && in_array($status, [OfferStatus::Sent, OfferStatus::Accepted], true) && $i % 3 === 1;
                $contact = $this->companyContacts[$companyKey][0] ?? null;

                $daysAgo = match ($status) {
                    OfferStatus::Draft => fake()->numberBetween(0, 12),
                    // One sent offer is past valid_until but not yet expired by the daily job (overdue badge).
                    OfferStatus::Sent => $i === $count - 1 ? 15 : fake()->numberBetween(1, 13),
                    OfferStatus::Accepted, OfferStatus::Rejected => fake()->numberBetween(5, 85),
                    OfferStatus::Expired => fake()->numberBetween(16, 88),
                };

                $offer = $this->createOffer(
                    $companyKey,
                    $status,
                    $isStorefront ? OfferSource::Website : OfferSource::Crm,
                    $isStorefront && $contact !== null ? $contact : $this->pickCreator($company, $index),
                    $contact,
                    $this->dayAt($daysAgo),
                    $this->randomLines($company, $this->dayAt($daysAgo)),
                    [
                        'notes' => $isStorefront ? 'Saytdan soʻrov.' : null,
                        'reject_comment' => $status === OfferStatus::Rejected ? fake()->randomElement(self::REJECT_REASONS) : null,
                        // Some clients accept through the customer link; one sent offer has its link switched off.
                        'by_customer' => $status === OfferStatus::Accepted && ! $isStorefront && $i % 3 === 0 && $contact !== null,
                        'link_off' => $status === OfferStatus::Sent && $i === 1,
                    ],
                );

                if ($status === OfferStatus::Accepted) {
                    $acceptedOffers[] = $offer;
                }
            }
        }

        // Every accepted offer becomes exactly one order; its status follows how long ago it was accepted.
        foreach ($acceptedOffers as $offer) {
            $acceptedAt = $offer->statusHistory()->where('to_status', OfferStatus::Accepted->value)->value('created_at');
            $age = now()->diffInDays($acceptedAt, true);
            $status = match (true) {
                $age < 2 => OrderStatus::New,
                $age < 10 => fake()->randomElement([OrderStatus::Accepted, OrderStatus::Accepted, OrderStatus::Accepted, OrderStatus::New, OrderStatus::Cancelled]),
                default => fake()->randomElement([OrderStatus::Delivered, OrderStatus::Delivered, OrderStatus::Delivered, OrderStatus::Delivered, OrderStatus::Accepted, OrderStatus::Cancelled]),
            };

            $this->createOrderFromOffer($offer, $status, ['bulk' => true]);
        }

        // Old drafts the nightly offers:prune-drafts job already archived (untouched for 30+ days, not yet 60).
        foreach ([34, 47] as $daysAgo) {
            $companyKey = $clientCycle($index++);
            $company = $this->companies[$companyKey];
            $createdAt = $this->dayAt($daysAgo);
            $offer = $this->createOffer($companyKey, OfferStatus::Draft, OfferSource::Crm, $this->pickCreator($company, $index), $this->companyContacts[$companyKey][0] ?? null, $createdAt, $this->randomLines($company, $createdAt));
            $archivedAt = $createdAt->copy()->addDays(OfferWorkflow::draftArchiveDays() + 1)->setTime(0, 15);

            $offer->timestamps = false;
            $offer->forceFill(['archived_at' => $archivedAt])->save();
            $offer->statusHistory()->forceCreate([
                'from_status' => OfferStatus::Draft->value,
                'to_status' => OfferStatus::Draft->value,
                'event' => DocumentHistoryEvent::Archived,
                'source' => StatusChangeSource::System,
                'created_at' => $archivedAt,
            ]);
        }

        foreach (self::BULK_DIRECT_ORDERS as $statusValue => $count) {
            $status = OrderStatus::from($statusValue);

            for ($i = 0; $i < $count; $i++, $index++) {
                $companyKey = $clientCycle($index);
                $company = $this->companies[$companyKey];
                $createdAt = $this->dayAt(match ($status) {
                    OrderStatus::New => fake()->numberBetween(0, 6),
                    OrderStatus::Accepted => fake()->numberBetween(2, 30),
                    OrderStatus::Delivered => fake()->numberBetween(10, 88),
                    OrderStatus::Cancelled => fake()->numberBetween(3, 88),
                });

                $lines = $this->randomLines($company, $createdAt);
                if ($status !== OrderStatus::New && $i < 2) {
                    // Guarantee demo backorders: a product with no stock at all.
                    $lines[] = [fake()->randomElement(['ZT41142-T0E0000Z', 'WWCLP2001', 'ML-RR-110300-O', 'ML-PP-10050-1000', 'ML-PH-ZT411-203']), 2];
                }

                $this->createDirectOrder($companyKey, $this->pickCreator($company, $index), $status, $createdAt, $lines, [
                    'bulk' => true,
                    'cancel_after_accept' => $status === OrderStatus::Cancelled && $i % 2 === 0,
                ]);
            }
        }

        $this->replayReservations();
    }

    private function seedProcurement(): void
    {
        $purchaser = $this->staff['purchase-manager'];

        // PO1: local distributor, above the approval threshold, fully received, invoiced and paid.
        $po1 = $this->purchaseOrder('txd', [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, PurchaseOrderStatus::Received], [
            ['ZD4A042-30EM00EZ', 5, 5_600_000], ['ML-RW-110300-O', 400, 70_000],
        ], approvedByAdmin: true);
        // First entered with the wrong waybill: approved, then cancelled by the admin (its expense kept as cancelled).
        $wrongReceipt = $this->goodsReceipt($po1, [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Posted, GoodsReceiptStatus::Cancelled], now()->subDays(16), [[1, 400, 0]]);
        $this->receiptExpense($wrongReceipt, ['type' => GoodsReceiptExpenseType::Insurance, 'provider_name' => '"Kafolat" sugʻurta kompaniyasi', 'amount' => 150_000, 'vat_rate' => 0, 'allocation_method' => ExpenseAllocationMethod::Value, 'document_number' => 'POL-2026-1180'])
            ->update(['cancelled_at' => $wrongReceipt->cancelled_at]);
        $receipt1 = $this->goodsReceipt($po1, [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Posted], now()->subDays(14), [[0, 5, 0], [1, 400, 0]]);
        $this->registerSerials($receipt1, 'ZD4A042-30EM00EZ', ['VNB3K10231', 'VNB3K10232', 'VNB3K10233', 'VNB3K10234', 'VNB3K10235']);
        // Freight split by weight (1C sends the weights) and unloading split by hand (S12 Q16).
        $this->products['ZD4A042-30EM00EZ']->update(['weight' => 2.3]);
        $this->products['ML-RW-110300-O']->update(['weight' => 0.35]);
        $this->receiptExpense($receipt1->fresh(), ['type' => GoodsReceiptExpenseType::Delivery, 'provider_company_id' => $this->carrier()->id, 'amount' => 448_000, 'vat_rate' => 12, 'allocation_method' => ExpenseAllocationMethod::Weight, 'document_number' => 'TTN-26-0912']);
        $this->receiptExpense($receipt1->fresh(), ['type' => GoodsReceiptExpenseType::Other, 'type_text' => 'Tushirish va omborga joylash', 'provider_name' => 'Yukchilar brigadasi', 'amount' => 300_000, 'vat_rate' => 0, 'allocation_method' => ExpenseAllocationMethod::Manual,
            'manual_shares' => [$po1->items[0]->id => 100_000, $po1->items[1]->id => 200_000]]);
        $invoice1 = $this->supplierInvoice($po1, [SupplierInvoiceStatus::New, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::Paid], '1452', SupplierInvoiceSource::Manual, [
            [0, 5, 5_600_000, MatchState::Matched], [1, 400, 70_000, MatchState::Matched],
        ]);
        $this->outgoingPayment($invoice1, (float) $invoice1->total);

        // PO2: import from Dubai, partially received, invoiced at 0% VAT (import VAT is paid at customs), 50% prepaid.
        // In sums like every PO in S12 (user, 2026-11-16, D1: foreign-currency POs come in a later session).
        $po2 = $this->purchaseOrder('gos', [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived], [
            ['99-065A101-00LF00', 4, 2_403_500, ['vat_rate' => 0]], ['ML-TE-5840-700', 2000, 24_035, ['vat_rate' => 0]],
        ], approvedByAdmin: true);
        $receipt2 = $this->goodsReceipt($po2, [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Posted], now()->subDays(8), [[0, 2, 0], [1, 2000, 0]]);
        $this->registerSerials($receipt2, '99-065A101-00LF00', ['LVX4Z00871', 'LVX4Z00872'], 24);
        // The import's landed costs (S12 Q15–Q16): customs duty at 0% VAT split by value, freight by a carrier split by qty.
        $this->receiptExpense($receipt2, ['type' => GoodsReceiptExpenseType::CustomsDuty, 'provider_name' => 'Toshkent-Tovar bojxona posti', 'amount' => 3_460_000, 'vat_rate' => 0, 'allocation_method' => ExpenseAllocationMethod::Value, 'document_number' => 'GTD-26001-0457']);
        $this->receiptExpense($receipt2, ['type' => GoodsReceiptExpenseType::Delivery, 'provider_company_id' => $this->carrier()->id, 'amount' => 2_240_000, 'vat_rate' => 12, 'allocation_method' => ExpenseAllocationMethod::Qty, 'document_number' => 'CMR-88412']);
        $invoice2 = $this->supplierInvoice($po2, [SupplierInvoiceStatus::New, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::PartiallyPaid], 'GOS-INV-26-0198', SupplierInvoiceSource::Manual, [
            [0, 2, 2_403_500, MatchState::Matched, ['vat_rate' => 0]], [1, 2000, 24_035, MatchState::Matched, ['vat_rate' => 0]],
        ]);
        $this->outgoingPayment($invoice2, DocumentTotals::wholeSum((float) $invoice2->total / 2));

        // PO3: above threshold, waiting for admin approval; the industrial printer is bought for order E (back-to-back).
        $backorderLine = $this->orders['E']->items->firstWhere('sku', 'ZT41142-T0E0000Z');
        $this->purchaseOrder('oti', [PurchaseOrderStatus::Draft, PurchaseOrderStatus::PendingApproval], [
            ['ZT41142-T0E0000Z', 2, 19_500_000, ['order_item_id' => $backorderLine->id]], ['RS51B0-TBSNWR', 4, 5_900_000],
        ]);

        // PO4 draft, PO5 cancelled.
        $this->purchaseOrder('oti', [PurchaseOrderStatus::Draft], [['ML-PR-ZD421', 10, 300_000]]);
        $this->purchaseOrder('txd', [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Cancelled], [['CTS310IIXEBX', 5, 2_050_000]]);

        // PO6: below threshold (auto-approved), sent; receipt still a draft with damaged units rejected; invoice price above tolerance.
        $po6 = $this->purchaseOrder('oti', [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent], [
            ['ML-TE-4325-2000', 50, 27_000], ['ML-PR-TE200', 20, 150_000],
        ]);
        $receipt6 = $this->goodsReceipt($po6, [GoodsReceiptStatus::Draft], now(), [[0, 48, 2, GoodsReceiptRejectReason::Damaged, 'Qadoq shikastlangan'], [1, 20, 0]]);
        $this->supplierInvoice($po6, [SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview], '0877', SupplierInvoiceSource::Manual, [
            [0, 50, 28_000, MatchState::PriceMismatch, ['match_issues' => [['code' => 'qty_over_received', 'line' => 1, 'qty' => '50', 'open' => '0'], ['code' => 'price_above', 'line' => 1, 'pct' => '+3.7%', 'expected' => '1 350 000']]]],
            [1, 20, 150_000, MatchState::QtyMismatch, ['match_issues' => [['code' => 'qty_over_received', 'line' => 2, 'qty' => '20', 'open' => '0']]]],
        ], reviewReasons: [
            ['code' => 'qty_over_received', 'line' => 1, 'qty' => '50', 'open' => '0'],
            ['code' => 'price_above', 'line' => 1, 'pct' => '+3.7%', 'expected' => '1 350 000'],
            ['code' => 'qty_over_received', 'line' => 2, 'qty' => '20', 'open' => '0'],
        ]);

        // PO7: receipt paper and labels from the media wholesaler, below threshold, sent.
        $po7 = $this->purchaseOrder('pqs', [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent], [
            ['ML-RP-5830', 400, 2_600], ['ML-PP-10050-1000', 60, 110_000],
        ]);
        // Counted and submitted: waiting for the admin's approval (S12 addendum §1).
        $this->goodsReceipt($po7, [GoodsReceiptStatus::Draft], now()->subHours(5), [[0, 400, 0], [1, 58, 2, GoodsReceiptRejectReason::NotOrdered]], waiting: true);
        // The wholesaler asked for 30% up front on the labels: marked as a prepayment, matched, waiting for an admin (U1).
        $prepaid = $this->supplierInvoice($po7, [SupplierInvoiceStatus::New, SupplierInvoiceStatus::Matched], 'AV-2026/114', SupplierInvoiceSource::Manual, [
            [1, 18, 110_000, MatchState::Matched],
        ], reviewReasons: [['code' => 'prepayment']]);
        $prepaid->forceFill([
            'is_prepayment' => true, 'prepayment_reason' => 'Yetkazib beruvchi etiketkalar uchun 30% oldindan toʻlov soʻradi',
            'prepayment_marked_by' => $purchaser->id, 'prepayment_marked_at' => now()->subDays(6),
        ])->save();

        // The matching dictionary (S13 "line linking"): how two suppliers write our products on their invoices.
        foreach ([
            [$po1->company_id, 'Риббон воск 110мм х 300м (OUT)', 'ML-RW-110300-O'],
            [$po1->company_id, 'Zebra ZD421 termotransfer printer 203dpi', 'ZD4A042-30EM00EZ'],
            [$po7->company_id, 'Chek lentasi 57x30 termo', 'ML-RP-5830'],
        ] as [$companyId, $text, $sku]) {
            SupplierProductAlias::create([
                'company_id' => $companyId, 'key' => SupplierProductAlias::keyFor($text), 'text' => $text,
                'product_id' => $this->products[$sku]->id, 'created_by' => $purchaser->id, 'updated_by' => $purchaser->id,
            ]);
        }

        // An OCR'd invoice photo from Telegram: supplier not identified yet, no PO matched.
        $ocrInvoice = SupplierInvoice::factory()->create([
            'status' => SupplierInvoiceStatus::New,
            'company_id' => null,
            'manager_id' => null,
            'created_by' => null,
            'source' => SupplierInvoiceSource::TelegramOcr,
            'supplier_number' => '311',
            'ocr_payload' => ['raw_text' => "HISOB-FAKTURA № 311\nРиббон wax 110 мм × 300 м — 10 шт × 72 000\nJami: 720 000 soʻm (QQS bilan)"],
            'ocr_confidence' => 62.5,
            'parse_state' => SupplierInvoiceParseState::Parsed,
            'parsed_at' => now()->subHours(2),
            'declared_total' => 720_000,
            'supplier_name_read' => '"Lenta Servis" MChJ',
            'supplier_tax_id' => '309112233',
            // Posted in the intake group (any member may post; this one is the purchase manager's linked Telegram).
            'telegram_sender_id' => 512_334_901,
            'telegram_sender_name' => $purchaser->name,
            'submitted_by' => $purchaser->id,
            'review_reasons' => [['code' => 'unknown_supplier', 'tax_id' => '309112233'], ['code' => 'line_unlinked', 'line' => 1], ['code' => 'bank_missing']],
        ]);
        $ocrLine = DocumentTotals::line(10, 72_000, 0, 12);
        $ocrInvoice->items()->forceCreate([
            'line_no' => 1, 'raw_description' => 'Риббон wax 110 мм × 300 м — 10 шт', 'name' => 'Риббон wax 110 мм × 300 м',
            'qty' => 10, 'unit_price' => 72_000, 'vat_rate' => 12, 'match_state' => MatchState::Unmatched,
        ] + $ocrLine);
        $ocrInvoice->update(DocumentTotals::header([$ocrLine]));
        // U7: the photo stays in the intake Telegram group; only its ids are kept.
        $ocrInvoice->files()->create([
            'page_no' => 1, 'telegram_chat_id' => -1002193344551, 'telegram_message_id' => 4182,
            'telegram_file_id' => 'AgACAgIAAxkBAAIQVmDemoInvoicePhoto311xYz0aBcDeFgHiJkLmNoPq', 'telegram_file_unique_id' => 'AQADdemo311',
            'mime' => 'image/jpeg', 'size' => 412_330,
        ]);
        $ocrInvoice->update(['status' => SupplierInvoiceStatus::NeedsReview]);
        $this->recordHistory($ocrInvoice, [SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview], null, now()->subHours(2), StatusChangeSource::Telegram);

        // Units sold via orders A and B (deliveries carry the serials).
        $soldUnits = Equipment::whereHas('product', fn ($query) => $query->where('sku', 'ZD4A042-30EM00EZ'))->orderBy('serial_number')->get();
        $printerDeliveryItems = DeliveryItem::whereHas('orderItem', fn ($query) => $query->where('sku', 'ZD4A042-30EM00EZ'))->with('delivery')->get();
        $unitIndex = 0;
        foreach ($printerDeliveryItems as $deliveryItem) {
            for ($unit = 0; $unit < (int) $deliveryItem->qty; $unit++) {
                $this->sellUnit($soldUnits[$unitIndex++], $deliveryItem);
            }
        }

        $labelPrinterDeliveryItem = DeliveryItem::whereHas('orderItem', fn ($query) => $query->where('sku', '99-065A101-00LF00'))->with('delivery')->first();
        $this->sellUnit(Equipment::where('serial_number', 'LVX4Z00872')->firstOrFail(), $labelPrinterDeliveryItem);
    }

    private function seedServiceTickets(): void
    {
        Setting::create(['key' => ServiceSettings::DIAGNOSIS_PRODUCT, 'value' => $this->products['SRV-DIAG']->id, 'updated_by' => $this->admin?->id]);
        $technician = $this->staff['technical-service'];
        $soldPrinter = Equipment::where('serial_number', 'VNB3K10231')->firstOrFail();
        $soldMfp = Equipment::where('serial_number', 'LVX4Z00872')->firstOrFail();

        $clientPrinter = Equipment::create([
            'model_text' => 'Zebra ZD420t', 'serial_number' => 'D4J182701145', 'serial_normalized' => Equipment::normalizeSerial('D4J182701145'), 'company_id' => $this->companies['ctk']->id,
            'condition' => EquipmentCondition::Used, 'status' => EquipmentStatus::ClientOwned, 'origin' => EquipmentOrigin::Manual, 'counter_reading' => 48_210,
        ]);
        $tradeInUnit = Equipment::create([
            'product_id' => $this->products['011-G50A02-000']->id, 'serial_number' => 'VCF8Y04410', 'serial_normalized' => Equipment::normalizeSerial('VCF8Y04410'),
            'condition' => EquipmentCondition::Refurbished, 'status' => EquipmentStatus::Reserved, 'origin' => EquipmentOrigin::Manual, 'counter_reading' => 23_540,
            'notes' => 'Trade-in orqali qabul qilingan; sotuvdan oldin test majburiy.',
        ]);
        $manualUnit = fn (string $model, string $serial, string $companyKey): Equipment => Equipment::create([
            'model_text' => $model, 'serial_number' => $serial, 'serial_normalized' => Equipment::normalizeSerial($serial),
            'company_id' => $this->companies[$companyKey]->id, 'condition' => EquipmentCondition::Used, 'status' => EquipmentStatus::ClientOwned,
            'origin' => EquipmentOrigin::Manual,
        ]);
        // Pre-sale units come from an approved receipt (R2): the trade-in unit is tied to a posted receipt line.
        $postedLine = GoodsReceiptItem::query()->whereHas('goodsReceipt', fn ($query) => $query->where('status', GoodsReceiptStatus::Posted))->orderBy('id')->first();
        $tradeInUnit->update(['origin' => EquipmentOrigin::Receipt, 'goods_receipt_item_id' => $postedLine?->id]);
        // R12: a used unit that failed its pre-sale test, held until technical service decides; and a unit returned to
        // stock by a client (R3) whose 1C return is still to be done by hand.
        $failedUnit = Equipment::create([
            'product_id' => $this->products['99-065A101-00LF00']->id, 'serial_number' => '99J1810455', 'serial_normalized' => Equipment::normalizeSerial('99J1810455'),
            'condition' => EquipmentCondition::Used, 'status' => EquipmentStatus::Reserved, 'origin' => EquipmentOrigin::Manual,
            'test_failed_at' => now()->subDay(), 'notes' => 'Bosma kallagida 30 % nuqta yoʻq.',
        ]);
        Equipment::create([
            'product_id' => $this->products['XP-365B-U']->id, 'serial_number' => 'XP365B220917', 'serial_normalized' => Equipment::normalizeSerial('XP365B220917'),
            'condition' => EquipmentCondition::Used, 'status' => EquipmentStatus::InStock, 'origin' => EquipmentOrigin::Manual,
            'stock_returns' => 1, 'returned_to_stock_at' => now()->subDays(4), 'manual_1c_reminder' => EquipmentManualTask::ReturnToStock,
        ]);

        // QA m2: the awaiting_parts demo ticket needs more printheads than are free, so its line is really short (the
        // parts list and the purchase manager's badge show it).
        $printheadFree = (float) (app(StockAvailability::class)->forProducts([$this->products['ML-PH-TE200']->id])[$this->products['ML-PH-TE200']->id] ?? 0);
        $shortQty = max(1, (int) floor($printheadFree) + 1);

        $tickets = [
            'warranty' => [ServiceTicketType::Repair, 'tos', $soldPrinter, ServiceBilling::Warranty, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::InProgress, ServiceTicketStatus::Ready, ServiceTicketStatus::Closed], ServiceResolution::Repaired,
                'Chop etish xira, etiketkada oq chiziqlar', 'Printhead nosoz, kafolat boʻyicha almashtirildi', [
                    ['ML-PH-ZD421-203', 1, null, ['kind' => ServiceItemKind::Part, 'is_billable' => false, 'written_off_at' => now()->subDays(1)]],
                    ['SRV-LABOUR', 1, null, ['kind' => ServiceItemKind::Labour, 'is_billable' => false]],
                ]],
            'estimate' => [ServiceTicketType::Repair, 'ctk', $clientPrinter, ServiceBilling::Paid, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::AwaitingApproval], null,
                'Etiketkani tortmayapti', 'Platen roller (val) yeyilgan', [
                    ['ML-PR-ZD421', 1, null, ['kind' => ServiceItemKind::Part]],
                    ['SRV-LABOUR', 1, null, ['kind' => ServiceItemKind::Labour]],
                ]],
            'on_site' => [ServiceTicketType::OnSite, 'tos', null, ServiceBilling::Paid, [ServiceTicketStatus::New, ServiceTicketStatus::InProgress, ServiceTicketStatus::Ready, ServiceTicketStatus::Closed], ServiceResolution::Repaired,
                'Yangi etiketka printerlari va TSD ni tarmoqqa va 1C ga ulash', null, [
                    ['SRV-VISIT', 1, null, ['kind' => ServiceItemKind::Labour]],
                    ['SRV-LABOUR', 2, null, ['kind' => ServiceItemKind::Labour]],
                ]],
            'pre_sale' => [ServiceTicketType::PreSale, null, $tradeInUnit, ServiceBilling::Internal, [ServiceTicketStatus::New, ServiceTicketStatus::InProgress], null,
                null, 'Printhead resursi 15%, almashtirish kerak', [
                    ['SRV-PRESALE', 1, null, ['kind' => ServiceItemKind::Labour, 'is_billable' => false]],
                    ['ML-PH-G500', 1, null, ['kind' => ServiceItemKind::Part, 'is_billable' => false]],
                ]],
            // Part B demo (QA m3): one ticket per remaining status, an override and a ready paid repair to invoice.
            'new' => [ServiceTicketType::Repair, 'sam', $manualUnit('Godex G500', 'GDX-G500-7781', 'sam'), ServiceBilling::Paid, [ServiceTicketStatus::New], null,
                'Yoqilmayapti, quvvat chirogʻi oʻchgan', null, []],
            'diagnosing' => [ServiceTicketType::Repair, 'mlg', $manualUnit('Zebra ZD220', 'ZD220-55120', 'mlg'), ServiceBilling::Warranty, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing], null,
                'Etiketkani qiyshiq tortadi', null, [
                    ['SRV-DIAG', 1, null, ['kind' => ServiceItemKind::Labour, 'is_billable' => false]],
                ]],
            'ready' => [ServiceTicketType::Repair, 'sqi', $manualUnit('Xprinter XP-T80Q', 'XPT80Q-90012', 'sqi'), ServiceBilling::Paid, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::AwaitingApproval, ServiceTicketStatus::InProgress, ServiceTicketStatus::Ready], ServiceResolution::Repaired,
                'Chekni kesmayapti', 'Pichoq mexanizmi tozalandi va sozlandi', [
                    ['SRV-DIAG', 1, null, ['kind' => ServiceItemKind::Labour]],
                    ['SRV-LABOUR', 1, null, ['kind' => ServiceItemKind::Labour]],
                ]],
            'cancelled' => [ServiceTicketType::Repair, 'ctk', $manualUnit('Datalogic QD2430', 'QD2430-11873', 'ctk'), ServiceBilling::Paid, [ServiceTicketStatus::New, ServiceTicketStatus::Cancelled], null,
                'Skaner oʻqimayapti', null, []],
            'pre_sale_failed' => [ServiceTicketType::PreSale, null, $failedUnit, ServiceBilling::Internal, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::Ready, ServiceTicketStatus::Closed], ServiceResolution::NotRepairable,
                null, 'Bosma kallagida 30 % nuqta yoʻq, tarmoq porti ishlamaydi.', [
                    ['SRV-PRESALE', 1, null, ['kind' => ServiceItemKind::Labour, 'is_billable' => false]],
                ]],
            'parts' => [ServiceTicketType::Repair, 'ybm', $soldMfp, ServiceBilling::Paid, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::AwaitingApproval, ServiceTicketStatus::AwaitingParts], null,
                'Etiketkada uzilgan chiziqlar, shtrix-kod oʻqilmayapti', 'Printhead eskirgan', [
                    ['ML-PH-TE200', $shortQty, null, ['kind' => ServiceItemKind::Part]],
                    ['SRV-DIAG', 1, null, ['kind' => ServiceItemKind::Labour]],
                ]],
        ];

        foreach ($tickets as $key => [$type, $companyKey, $equipment, $billing, $statuses, $resolution, $fault, $diagnosis, $lines]) {
            $company = $companyKey !== null ? $this->companies[$companyKey] : null;
            $isClosed = end($statuses) === ServiceTicketStatus::Closed;
            $needsEstimate = $billing === ServiceBilling::Paid;
            // Paid work past the client's decision has an approved estimate (QA M1: only approved totals are billed).
            $estimateApproved = $needsEstimate && array_intersect(
                array_map(fn (ServiceTicketStatus $status): string => $status->value, $statuses),
                [ServiceTicketStatus::AwaitingParts->value, ServiceTicketStatus::InProgress->value, ServiceTicketStatus::Ready->value, ServiceTicketStatus::Closed->value],
            ) !== [];
            $isOverride = $key === 'diagnosing';
            $contact = $company?->contacts()->orderBy('users.id')->first();
            $siteAddress = $type === ServiceTicketType::OnSite ? $company->addresses()->where('type', AddressType::Delivery)->first() : null;
            $hasParts = collect($lines)->contains(fn (array $line): bool => ($line[3]['kind'] ?? null) === ServiceItemKind::Part);

            $ticket = ServiceTicket::factory()->create([
                'status' => end($statuses),
                'type' => $type,
                'company_id' => $company?->id,
                'manager_id' => $company?->manager_id,
                'created_by' => $type === ServiceTicketType::PreSale ? null : $this->staff['operator']->id,
                'equipment_id' => $equipment?->id,
                'technician_id' => $technician->id,
                'contact_id' => $contact?->id,
                'language' => $contact?->preferredLocale() ?? 'uz',
                'reported_fault' => $fault,
                'accessories' => $type === ServiceTicketType::Repair ? 'Quvvat bloki, USB kabel' : null,
                'intake_condition' => $type === ServiceTicketType::Repair ? 'Korpusda mayda tirnalishlar' : null,
                'diagnosis' => $diagnosis,
                'billing' => $billing,
                // The override example (R11): the rule said paid, the technician made it warranty; not reviewed yet.
                'billing_at_intake' => $isOverride ? ServiceBilling::Paid : $billing,
                'warranty_override_reason' => $isOverride ? 'Sotuvchi kafolat taloni: 24 oy (mahsulot kartasida 12 oy)' : null,
                'overridden_at' => $isOverride ? now()->subDays(4) : null,
                'cancelled_at' => end($statuses) === ServiceTicketStatus::Cancelled ? now()->subDays(4) : null,
                'source_goods_receipt_id' => $type === ServiceTicketType::PreSale && $equipment === $tradeInUnit ? $postedLine?->goods_receipt_id : null,
                'warranty_until_at_intake' => $equipment?->warranty_until,
                'scheduled_at' => $type === ServiceTicketType::OnSite ? now()->subDays(3)->setTime(10, 0) : null,
                'site_address_id' => $siteAddress?->id,
                'site_address_text' => $siteAddress?->address,
                // S15a QA nit: every ticket that reached ready has its completion time (a ready one too).
                'completed_at' => in_array(ServiceTicketStatus::Ready, $statuses, true) ? now()->subDays(1) : null,
                'handed_over_at' => $isClosed && $type === ServiceTicketType::Repair ? now()->subHours(20) : null,
                'handed_over_to' => $isClosed && $type === ServiceTicketType::Repair ? $contact?->name : null,
                'handed_over_by' => $isClosed && $type === ServiceTicketType::Repair ? $this->staff['operator']->id : null,
                'closed_at' => $isClosed ? now()->subHours(20) : null,
                'resolution' => $resolution,
                'estimate_sent_at' => $needsEstimate && in_array(ServiceTicketStatus::AwaitingApproval, $statuses, true) ? now()->subDays(3) : null,
                'estimate_approved_at' => $estimateApproved ? now()->subDays(2) : null,
                'estimate_approved_by_contact_id' => $estimateApproved ? $contact?->id : null,
                'estimate_approval_method' => $estimateApproved ? ServiceApprovalMethod::Phone : null,
                'estimate_approved_recorded_by' => $estimateApproved ? $this->staff['operator']->id : null,
                // Closed with parts: the 1C parts document is waiting (1C isn't live).
                'sync_state' => $isClosed && $hasParts ? SyncState::Pending : null,
            ]);

            $this->addLines($ticket, 'items', $lines);
            if ($needsEstimate) {
                $ticket->update(['estimate_total' => $ticket->total, 'approved_total' => $estimateApproved ? $ticket->total : null]);
            }

            foreach ($ticket->items()->where('kind', ServiceItemKind::Part)->get() as $part) {
                $this->reserve($part, (float) $part->qty, $isClosed ? ReservationStatus::Consumed : ReservationStatus::Active);
            }

            // The pre-sale hold: one unit of the tested product, reserved for the ticket (review §1.3).
            if ($type === ServiceTicketType::PreSale && $equipment?->status === EquipmentStatus::Reserved) {
                StockReservation::forceCreate([
                    'product_id' => $equipment->product_id, 'warehouse_id' => $this->warehouse->id, 'qty' => 1,
                    'reservable_type' => $ticket->getMorphClass(), 'reservable_id' => $ticket->id,
                    'status' => ReservationStatus::Active, 'created_by' => null,
                ]);
            }

            if ($key === 'estimate') {
                $ticket->attachments()->create([
                    'disk' => 'local', 'path' => "service-tickets/{$ticket->id}/intake.jpg", 'original_name' => 'qabul-qilish.jpg',
                    'mime' => 'image/jpeg', 'size' => 288_410, 'kind' => AttachmentKind::IntakePhoto, 'uploaded_by' => $this->staff['operator']->id,
                ]);
            }

            if (end($statuses) === ServiceTicketStatus::AwaitingParts) {
                app(ServiceTicketLines::class)->refreshShortness($ticket);
                $ticket->items()->whereNotNull('short_since')->update(['short_since' => now()->subDays(3)]);
            }

            $this->recordHistory($ticket, $statuses, $technician, now()->subDays(5));

            // S15a: the "work done" row is the completion the KPI ticket mix counts, so it matches completed_at (and the
            // close row closed_at) on every ticket that got there; both stay after the earlier steps (QA nit: SRV-…01 / 09).
            foreach ([ServiceTicketStatus::Ready->value => $ticket->completed_at, ServiceTicketStatus::Closed->value => $ticket->closed_at] as $status => $at) {
                if ($at !== null) {
                    $ticket->statusHistory()->where('to_status', $status)->update(['created_at' => $at]);
                }
            }

            $this->serviceTickets[$key] = $ticket;
        }

        // A serial conflict (review §2): a delivery to another client recorded the serial of a unit already sold to SQI.
        $conflictItem = DeliveryItem::query()->whereKey($soldPrinter->delivery_item_id)->with('delivery')->first();

        if ($conflictItem !== null) {
            $conflictUnit = Equipment::create([
                'product_id' => $soldPrinter->product_id, 'serial_number' => 'G23K0441', 'serial_normalized' => Equipment::normalizeSerial('G23K0441'),
                'company_id' => $this->companies['sqi']->id, 'condition' => EquipmentCondition::New, 'status' => EquipmentStatus::Sold,
                'origin' => EquipmentOrigin::Manual, 'sold_at' => now()->subYear(), 'warranty_until' => today()->subDay()->toDateString(),
                'serial_conflict_kind' => SerialConflictKind::OtherOwner, 'serial_conflict_delivery_item_id' => $conflictItem->id, 'serial_conflict_at' => now()->subDays(2),
            ]);
            $conflictItem->serials()->forceCreate(['product_id' => $soldPrinter->product_id, 'serial' => 'G23K0441', 'serial_normalized' => 'g23k0441', 'cycle' => 0]);
            $conflictUnit->statusHistory()->forceCreate([
                'from_status' => EquipmentStatus::Sold->value, 'to_status' => EquipmentStatus::Sold->value, 'event' => DocumentHistoryEvent::SerialConflict,
                'source' => StatusChangeSource::System, 'comment' => $conflictItem->delivery?->number, 'meta' => ['kind' => 'other_owner'], 'created_at' => now()->subDays(2),
            ]);
        }
    }

    /**
     * Orders that exist for billing (S11): F a delivered mixed order (goods + installation) with one delivery,
     * G a delivered mixed order shipped in two deliveries, H a completed service-only order (Mark as completed).
     */
    private function seedBillingOrders(): void
    {
        $courier = $this->staff['delivery'];

        $orderF = $this->createDirectOrder('mlg', $this->salesManagers['sm2'], OrderStatus::Delivered, $this->dayAt(26, 10), [['ML-TE-5840-700', 20], ['SRV-INSTALL', 1]], [
            'sync_state' => SyncState::Synced, 'final_at' => now()->subDays(22)->setTime(16, 0),
        ]);
        $orderF->update(['payment_terms_days' => 5]);
        $this->delivery($orderF, [DeliveryStatus::Pending, DeliveryStatus::Delivered], now()->subDays(22)->setTime(11, 0), [[$orderF->items->firstWhere('sku', 'ML-TE-5840-700'), 20, 20]], ['courier' => $courier]);

        $orderG = $this->createDirectOrder('sam', $this->salesManagers['sm1'], OrderStatus::Delivered, $this->dayAt(14, 9), [['99-065A101-00LF00', 2], ['ML-TE-5840-700', 10], ['SRV-INSTALL', 2]], [
            'sync_state' => SyncState::Synced, 'final_at' => now()->subDays(3)->setTime(15, 0),
        ]);
        $printerG = $orderG->items->firstWhere('sku', '99-065A101-00LF00');
        $tonerG = $orderG->items->firstWhere('sku', 'ML-TE-5840-700');
        $this->delivery($orderG, [DeliveryStatus::Pending, DeliveryStatus::Delivered], now()->subDays(11)->setTime(10, 0), [[$printerG, 1, 1], [$tonerG, 10, 10]], ['courier' => $courier]);
        $this->delivery($orderG, [DeliveryStatus::Pending, DeliveryStatus::Delivered], now()->subDays(3)->setTime(11, 0), [[$printerG, 1, 1]], ['courier' => $courier]);

        $orderH = $this->createDirectOrder('smt', $this->salesManagers['sm3'], OrderStatus::Delivered, $this->dayAt(9, 14), [['SRV-MAINT', 2], ['SRV-VISIT', 1]], [
            'sync_state' => SyncState::Synced, 'final_at' => now()->subDays(4)->setTime(17, 0),
        ]);

        foreach ([$orderF, $orderG, $orderH] as $order) {
            $order->update(['assigned_user_id' => $this->staff['operator']->id]);
        }

        // S11 Part C credit-block demos (flags and history in seedCreditBlockStates()): K = Mirobod Logistika (overdue
        // F2, no limit) with an open "Ask finance" request; L = Hamkor Sugʻurta over its limit; M = Jizzax accepted over
        // the block by finance.
        $orderK = $this->createDirectOrder('mlg', $this->salesManagers['sm1'], OrderStatus::New, $this->dayAt(1, 11), [['ML-TE-5840-700', 30]]);
        $orderL = $this->createDirectOrder('hms', $this->salesManagers['sm1'], OrderStatus::New, $this->dayAt(0, 9), [['99-065A101-00LF00', 4]]);
        $orderM = $this->createDirectOrder('jzx', $this->salesManagers['sm3'], OrderStatus::Accepted, $this->dayAt(6, 10), [['ML-TE-5840-700', 15]], ['sync_state' => SyncState::Synced]);
        $this->reserve($orderM->items()->first(), 15, ReservationStatus::Active, $this->dayAt(6, 10));

        $this->orders += ['F' => $orderF->fresh('items'), 'G' => $orderG->fresh('items'), 'H' => $orderH->fresh('items'), 'K' => $orderK, 'L' => $orderL, 'M' => $orderM];
    }

    /**
     * Client invoices through InvoiceWorkflow (then back-dated), payments, allocations and refunds (S11):
     *  - A (tos): delivery 1 issued and part-paid; delivery 2 still to bill (queue); a pending delivery.
     *  - B (ybm): its pickup delivery issued and paid.
     *  - F (mlg): a cancelled invoice (wrong terms) re-billed as an overdue one with the installation service.
     *  - G (sam): delivery 1 issued (services unticked) and paid with an overpayment (credit); delivery 2 a draft that
     *    completes the order, so the installation is locked onto it (D3).
     *  - H (smt): a completed service-only order still to bill (queue).
     *  - an unknown payer (D6), a pending advance, a cancelled cash payment; refunds requested / paid / cancelled.
     */
    private function seedInvoicesAndPayments(): void
    {
        $finance = $this->staff['finance'];
        $orderA = $this->orders['A']->fresh();
        $orderB = $this->orders['B']->fresh();
        $orderF = $this->orders['F']->fresh();
        $orderG = $this->orders['G']->fresh();
        $deliveryOf = fn (Order $order, int $index): Delivery => $order->deliveries()->completed()->orderBy('delivered_at')->get()[$index];

        $invoiceF1 = $this->seedInvoice($deliveryOf($orderF, 0), now()->subDays(21)->setTime(10, 0));
        $this->seedInvoiceCancel($invoiceF1, now()->subDays(21)->setTime(15, 0), 'Toʻlov muddati notoʻgʻri koʻrsatildi, qayta taqdim etiladi.');
        $invoiceF2 = $this->seedInvoice($deliveryOf($orderF, 0), now()->subDays(20)->setTime(9, 30));
        $invoiceG1 = $this->seedInvoice($deliveryOf($orderG, 0), now()->subDays(10)->setTime(11, 0), services: []);
        $invoiceB = $this->seedInvoice($deliveryOf($orderB, 0), now()->subDays(8)->setTime(12, 0));
        $invoiceB2 = $this->seedInvoice($deliveryOf($orderB, 1), now()->subDays(8)->setTime(12, 30));
        $invoiceA = $this->seedInvoice($deliveryOf($orderA, 0), now()->subDays(5)->setTime(10, 0));
        $this->seedInvoice($deliveryOf($orderG, 1), now()->subDays(2)->setTime(16, 0), draft: true);

        // S14 Q7: the closed paid on-site visit is invoiced from the ticket (no order); the ready paid repair waits in
        // "To be invoiced".
        $workflow = app(InvoiceWorkflow::class);
        $ticketAt = now()->subDays(1)->setTime(14, 0);
        $ticketInvoice = $workflow->issue($workflow->createForServiceTicket($this->serviceTickets['on_site'], $finance), $finance);
        DB::table('client_invoices')->where('id', $ticketInvoice->id)->update([
            'created_at' => $ticketAt->copy()->subHour(), 'updated_at' => $ticketAt, 'issued_at' => $ticketAt,
            'due_date' => InvoiceBilling::dueDate(null, $this->companies['tos'], $ticketAt)['date']->toDateString(),
        ]);
        $this->backdateHistory($ticketInvoice, $ticketAt->copy()->subHour(), $ticketAt);
        // Toshkent Ofis Servis paid half of invoice A (applied by finance); YBM one transfer for both pickup invoices.
        $partOfA = DocumentTotals::wholeSum((float) $invoiceA->total * 0.5);
        $this->incomingPayment($this->companies['tos'], [PaymentStatus::Pending, PaymentStatus::Confirmed], [[$invoiceA, $partOfA, AllocationSource::Manual]], at: now()->subDays(1));
        $this->incomingPayment($this->companies['ybm'], [PaymentStatus::Pending, PaymentStatus::Confirmed], [[$invoiceB, (float) $invoiceB->total, AllocationSource::Auto], [$invoiceB2, (float) $invoiceB2->total, AllocationSource::Auto]], at: now()->subDays(6));
        // SAMARQAND paid invoice G1 plus 1 500 000 too much: unallocated credit, partly refunded below.
        $overpaid = $this->incomingPayment($this->companies['sam'], [PaymentStatus::Pending, PaymentStatus::Confirmed], [[$invoiceG1, (float) $invoiceG1->total, AllocationSource::Auto]], (float) $invoiceG1->total + 1_500_000, at: now()->subDays(7));
        $this->incomingPayment($this->companies['mlg'], [PaymentStatus::Pending], [], 10_000_000, at: now()->subDays(2));
        $this->incomingPayment($this->companies['sqi'], [PaymentStatus::Pending, PaymentStatus::Cancelled], [], 4_500_000, PaymentMethod::Cash, at: now()->subDays(12));

        // A payment matched to the overdue invoice F2, then deleted in 1C: allocation removed (kept as history), F2 back
        // to issued, the payment flagged "Cancelled in 1C" for finance (review §2.2).
        $cancelledIn1c = $this->incomingPayment($this->companies['mlg'], [PaymentStatus::Pending, PaymentStatus::Confirmed], [[$invoiceF2, 2_000_000, AllocationSource::Auto]], 2_000_000, at: now()->subDays(4));
        $cancelledIn1c->forceFill(['status' => PaymentStatus::Cancelled, 'review_flag' => PaymentReviewFlag::CancelledInOneC])->save();
        $cancelledIn1c->statusHistory()->forceCreate([
            'from_status' => PaymentStatus::Confirmed->value, 'to_status' => PaymentStatus::Cancelled->value,
            'source' => StatusChangeSource::OneC, 'created_at' => now()->subDays(3),
        ]);
        app(PaymentAllocations::class)->removeForOneC($cancelledIn1c, $cancelledIn1c->allocations()->active()->get(), __('payments.removed.cancelled', [], 'uz'));

        // D6: a payer 1C knows but the CRM doesn't (no company yet); re-resolved by STIR on every run.
        $unknown = Payment::factory()->create([
            'status' => PaymentStatus::Confirmed,
            'company_id' => null,
            'manager_id' => null,
            'payer_tax_id' => '309887120',
            'payer_name' => '«ZARAFSHON LOGISTIK» MChJ',
            'payer_checked_at' => now()->subMinutes(40),
            'amount' => 2_400_000,
            'unallocated_amount' => 2_400_000,
            'paid_at' => now()->subDay(),
            'document_date' => now()->subDay()->toDateString(),
            'purpose' => 'Oldindan toʻlov, yetkazish uchun. QQS bilan.',
            'review_flag' => PaymentReviewFlag::UnknownCompany,
            'sync_state' => SyncState::Synced,
            'external_1c_id' => (string) Str::uuid(),
            'external_1c_number' => 'ПП-'.fake()->unique()->numerify('000###'),
        ]);
        $this->recordHistory($unknown, [PaymentStatus::Confirmed], null, now()->subDay(), StatusChangeSource::OneC);

        $this->seedRefunds($this->companies['sam'], $overpaid);
        $this->seedCreditBlockStates();
    }

    /**
     * S15a employee KPI, through the real code: the KPI start month = last month, the go-live backfill
     * (KpiReconciler::all(), the same evaluator as live payments) over the paid orders and ticket invoices above,
     * demo plans for last and this month (sales managers, technicians, the company row), and last month closed by
     * finance (frozen snapshot). Runs only with the rest of this seeder (skipped once companies exist).
     */
    private function seedKpi(): void
    {
        if ($this->admin === null) {
            return;
        }

        $previous = KpiPeriods::previous(KpiPeriods::current());
        $current = KpiPeriods::current();
        KpiPeriods::setStartMonth($previous, $this->admin);
        app(KpiReconciler::class)->all();
        $this->seedKpiDemoSales();
        app(KpiReconciler::class)->dirty();

        $plans = app(KpiPlans::class);
        // QA 2026-12-02: plans are entered before either month starts (no reason needed, nothing shows as "changed
        // after the month started"), the way an admin sets them ahead; the clock goes back to where it was after.
        $reason = null;
        $clock = Carbon::getTestNow();
        // This month: sm1 above plan, sm2 below 70 % (from the real facts), sm3 a round plan.
        $facts = collect(app(KpiScoring::class)->compute($current)['people'])->keyBy('user_id');
        $factOf = fn (User $manager): float => (float) ($facts->get($manager->id)['kpis']['sales_revenue']['fact'] ?? 0);
        $targets = [
            'sm1' => max(1_000_000, DocumentTotals::wholeSum($factOf($this->salesManagers['sm1']) * 0.8)),
            'sm2' => max(1_000_000, DocumentTotals::wholeSum($factOf($this->salesManagers['sm2']) * 2)),
            'sm3' => 40_000_000,
        ];

        Carbon::setTestNow(KpiPeriods::start($previous)->subDay()->setTime(10, 0));

        try {
            foreach ([$previous, $current] as $period) {
                foreach ($this->salesManagers as $key => $manager) {
                    $target = $period === $current ? $targets[$key] : 50_000_000;
                    $plans->set($this->admin, $manager, KpiCode::SalesRevenue, $period, $target, $reason);
                    $plans->set($this->admin, $manager, KpiCode::NewPayingClients, $period, 2, $reason);
                }

                foreach (User::role('technical-service')->get() as $technician) {
                    $plans->set($this->admin, $technician, KpiCode::ServiceRevenue, $period, 5_000_000, $reason);
                }

                $plans->set($this->admin, null, KpiCode::CompanyRevenue, $period, 200_000_000, $reason);
            }
        } finally {
            Carbon::setTestNow($clock);
        }

        app(KpiMonthClose::class)->close($previous, $this->staff['finance']);
    }

    /**
     * Demo sales for the KPI screens, through the real workflows (order → delivery → invoice → payment), all dated now:
     *  - sm1: IT Akademiya (a new paying client) twice, the second paid in two parts, one part removed by finance and
     *    paid again (a minus and a repaid row), plus Yunusobod Biznes Markazi (already a paying client);
     *  - sm2: Chilonzor Klinikasi (a new paying client);
     *  - an order of the unassigned Dori-Darmon Plus with no manager (company total only, U9);
     *  - the on-site service ticket's invoice paid (the technician's service revenue row).
     */
    private function seedKpiDemoSales(): void
    {
        $sku = '99-065A101-00LF00';
        $sm1 = $this->salesManagers['sm1'];
        $sm2 = $this->salesManagers['sm2'];

        $this->kpiPay($this->kpiDeliveredInvoice('ita', $sm1, $sku, 3));
        $split = $this->kpiDeliveredInvoice('ita', $sm1, $sku, 2);
        $half = DocumentTotals::wholeSum((float) $split->total / 2);
        $this->kpiPay($split, $half);
        $wrong = $this->kpiPay($split->fresh(), (float) $split->fresh()->total - $half);
        app(KpiReconciler::class)->dirty();
        foreach ($wrong->allocations()->active()->get() as $allocation) {
            app(PaymentAllocations::class)->remove($allocation, $this->staff['finance'], 'Toʻlov boshqa hisob uchun edi, qayta taqsimlanadi.');
        }
        app(KpiReconciler::class)->dirty();
        $this->kpiPay($split->fresh());

        $this->kpiPay($this->kpiDeliveredInvoice('ybm', $sm1, $sku, 1));
        // A discounted line: S5 price discipline (information form) has something below list (S15a-2).
        $this->kpiPay($this->kpiDeliveredInvoice('ctk', $sm2, $sku, 2, discountPct: 8));
        $this->kpiPay($this->kpiDeliveredInvoice('dpx', $this->staff['operator'], $sku, 1, unassigned: true));

        // S15a-2 O4: a website request the operator sent within the working day (a draft until then).
        $requestAt = now()->subHours(2);
        $request = Offer::factory()->create([
            'source' => OfferSource::Website, 'status' => OfferStatus::Sent, 'company_id' => $this->companies['ybm']->id,
            'manager_id' => $this->companies['ybm']->manager_id, 'created_by' => null, 'created_at' => $requestAt, 'updated_at' => now()->subHour(),
        ]);
        $this->addLines($request, 'items', [['ML-TE-5840-700', 5]]);
        $this->writeHistory($request, [[OfferStatus::Draft, $requestAt, null, StatusChangeSource::Storefront], [OfferStatus::Sent, now()->subHour(), $this->staff['operator']]]);

        $ticketInvoice = ClientInvoice::query()->whereNull('order_id')->whereNotNull('service_ticket_id')
            ->where('status', ClientInvoiceStatus::Issued)->first();

        if ($ticketInvoice !== null) {
            $this->kpiPay($ticketInvoice);
        }
    }

    /**
     * A direct order of $qty × $sku for the client, accepted (finance accepts over the credit block if needed),
     * delivered in full by pickup and invoiced: the issued invoice.
     */
    private function kpiDeliveredInvoice(string $companyKey, User $creator, string $sku, int $qty, bool $unassigned = false, float $discountPct = 0): ClientInvoice
    {
        $orders = app(OrderWorkflow::class);
        $deliveries = app(DeliveryWorkflow::class);
        $operator = $this->staff['operator'];
        $finance = $this->staff['finance'];

        $order = $orders->createDirect($creator, ['company_id' => $this->companies[$companyKey]->id]);
        $order = $orders->update($order, $creator, ['contact_user_id' => $order->contact_user_id], [['product_id' => $this->products[$sku]->id, 'qty' => $qty, 'discount_pct' => $discountPct]]);

        if ($unassigned) {
            // As an order a customer accepted on an unassigned client's website offer: no manager, no staff creator (U9).
            $order->forceFill(['manager_id' => null, 'created_by' => null])->save();
        }

        try {
            $order = $orders->accept($order->fresh(), $operator);
        } catch (TransitionNotAllowed) {
            $order = $orders->acceptOverCredit($order->fresh(), $finance, 'Demo: mijoz toʻlovni tasdiqladi.');
        }

        $line = $order->items()->firstOrFail();
        $delivery = $deliveries->create($order->fresh(), $operator, ['lines' => [['order_item_id' => $line->id, 'qty' => $qty]], 'method' => 'pickup'])['delivery'];
        $delivery = $deliveries->complete($delivery, $operator, ['recipient_name' => 'Demo qabul qiluvchi', 'accepted' => [$delivery->items->sole()->id => $qty]]);

        $invoices = app(InvoiceWorkflow::class);

        return $invoices->issue($invoices->createForDelivery($delivery->fresh(), $finance), $finance)->fresh();
    }

    /**
     * A confirmed incoming 1C payment of the invoice's company, bank-dated now, allocated by finance.
     */
    private function kpiPay(ClientInvoice $invoice, ?float $amount = null): Payment
    {
        $amount ??= (float) $invoice->total - (float) $invoice->paid_total;
        $payment = Payment::factory()->confirmed()->create([
            'company_id' => $invoice->company_id,
            'manager_id' => Company::query()->whereKey($invoice->company_id)->value('manager_id'),
            'created_by' => null,
            'amount' => $amount,
            'unallocated_amount' => $amount,
            'paid_at' => now(),
            'document_date' => today()->toDateString(),
            'purpose' => "Hisob {$invoice->number} boʻyicha toʻlov",
            'auto_matched_at' => now(),
            'sync_state' => SyncState::Synced,
            'external_1c_id' => (string) Str::uuid(),
            'external_1c_number' => 'ПП-'.fake()->unique()->numerify('000###'),
        ]);

        app(PaymentAllocations::class)->allocate($payment, $this->staff['finance'], [$invoice->id => $amount]);

        return $payment->fresh();
    }

    /**
     * S11 Part C demo states (after the invoices, so the numbers are real):
     *  - Toshkent Ofis Servis: under its limit (new orders are accepted);
     *  - Hamkor Sugʻurta (order L): the limit lowered below exposure + order → blocked on amount;
     *  - Mirobod Logistika (order K): limit cleared, blocked only by the overdue invoice F2 (D2), with an open
     *    "Ask finance to approve" from its manager (finance's Orders badge, "Credit approval asked" chip);
     *  - Jizzax (order M): accepted over the block by finance with a reason ("Accepted over credit").
     */
    private function seedCreditBlockStates(): void
    {
        $history = app(StatusRecorder::class);
        $finance = $this->staff['finance'];

        $hamkor = $this->companies['hms']->fresh();
        $orderL = $this->orders['L']->fresh();
        $withOrder = CreditPosition::check($hamkor, $orderL)['exposure_with_order'];
        $hamkor->forceFill(['credit_limit' => max(1_000_000, floor($withOrder * 0.7 / 1_000_000) * 1_000_000)])->save();

        $mirobod = $this->companies['mlg']->fresh();
        $mirobod->forceFill(['credit_limit' => null])->save();
        $orderK = $this->orders['K']->fresh();
        $askedAt = now()->subMinutes(40);
        $orderK->forceFill(['credit_approval_requested_at' => $askedAt])->save();
        $request = $history->event($orderK, OrderStatus::New, DocumentHistoryEvent::CreditApprovalRequested, $this->salesManagers['sm1'], 'Mijoz F2 boʻyicha toʻlovni ertaga oʻtkazadi, yuk shoshilinch.', null, [
            ...CreditPosition::meta(CreditPosition::check($mirobod, $orderK)),
            'recipients' => 0,
        ]);
        $request->forceFill(['created_at' => $askedAt])->save();

        $jizzax = $this->companies['jzx']->fresh();
        $orderM = $this->orders['M']->fresh();
        $acceptedAt = $orderM->statusHistory()->where('to_status', OrderStatus::Accepted->value)->value('created_at') ?? now()->subDays(6);
        $reason = 'Direktor kafolat xati berdi, toʻlov 10 kun ichida.';
        $orderM->forceFill(['credit_override_by' => $finance->id, 'credit_override_at' => $acceptedAt])->save();
        $orderM->statusHistory()->where('to_status', OrderStatus::Accepted->value)->whereNull('event')->update(['comment' => $reason, 'user_id' => $finance->id]);
        $override = $history->event($orderM, OrderStatus::Accepted, DocumentHistoryEvent::CreditOverride, $finance, $reason, null, [
            'exposure' => (float) $orderM->total, 'limit' => (float) $jizzax->credit_limit, 'over_by' => null, 'overdue' => [],
        ]);
        $override->forceFill(['created_at' => $acceptedAt])->save();
    }

    /**
     * A delivery invoice made by finance through InvoiceWorkflow, then back-dated to $at (history, issue date, due date
     * from the order / company terms); synced to 1C unless a draft.
     *
     * @param  list<int>|null  $services  order_items.id to tick instead of the default
     */
    private function seedInvoice(Delivery $delivery, CarbonInterface $at, ?array $services = null, bool $draft = false): ClientInvoice
    {
        $workflow = app(InvoiceWorkflow::class);
        $finance = $this->staff['finance'];
        $invoice = $workflow->createForDelivery($delivery, $finance);

        if ($services !== null) {
            $workflow->updateDraft($invoice, $finance, ['services' => $services]);
        }

        if (! $draft) {
            $invoice = $workflow->issue($invoice, $finance);
        }

        $invoice->refresh()->load(['order', 'company']);
        $due = InvoiceBilling::dueDate($invoice->order, $invoice->company, $at);

        DB::table('client_invoices')->where('id', $invoice->id)->update([
            'created_at' => $at->copy()->subHours(2),
            'updated_at' => $at,
            'issued_at' => $draft ? null : $at,
            'due_date' => $due['date']->toDateString(),
            'sync_state' => $draft ? null : SyncState::Synced->value,
            'synced_at' => $draft ? null : $at->copy()->addMinutes(3),
            'sync_next_attempt_at' => null,
            'external_1c_id' => $draft ? null : (string) Str::uuid(),
            'external_1c_number' => $draft ? null : 'СЧ-'.fake()->unique()->numerify('000###'),
        ]);
        $this->backdateHistory($invoice, $at->copy()->subHours(2), $at);

        return $invoice->fresh();
    }

    private function seedInvoiceCancel(ClientInvoice $invoice, CarbonInterface $at, string $reason): void
    {
        app(InvoiceWorkflow::class)->cancel($invoice, $this->staff['finance'], $reason);
        DB::table('client_invoices')->where('id', $invoice->id)->update(['cancelled_at' => $at, 'updated_at' => $at]);
        DB::table('document_status_history')
            ->where('documentable_type', $invoice->getMorphClass())->where('documentable_id', $invoice->id)
            ->where('to_status', ClientInvoiceStatus::Cancelled->value)->update(['created_at' => $at]);
    }

    /**
     * The first history row of a document at $createdAt, the later ones at $at.
     */
    private function backdateHistory(Model $document, CarbonInterface $createdAt, CarbonInterface $at): void
    {
        $ids = DB::table('document_status_history')
            ->where('documentable_type', $document->getMorphClass())->where('documentable_id', $document->getKey())
            ->orderBy('id')->pluck('id');

        foreach ($ids as $index => $id) {
            DB::table('document_status_history')->where('id', $id)->update(['created_at' => $index === 0 ? $createdAt : $at]);
        }
    }

    /**
     * Refunds from SAMARQAND's 1 500 000 credit (S11 review §2.3): one paid by a 1C outgoing payment, one requested and
     * waiting for 1C, one cancelled. Held amounts: 300 000 paid + 500 000 requested ≤ 1 500 000.
     */
    private function seedRefunds(Company $company, Payment $creditPayment): void
    {
        $finance = $this->staff['finance'];
        $account = $company->bankAccounts()->orderByDesc('is_default')->first() ?? $company->bankAccounts()->create([
            'bank_name' => 'Asaka bank', 'mfo' => '00873', 'account_number' => '20208000900123456001', 'currency' => 'UZS', 'is_default' => true,
        ]);
        $snapshot = RefundFactory::snapshot($account->load('company'));
        $base = [
            'company_id' => $company->id, 'manager_id' => $company->manager_id, 'created_by' => $finance->id,
            'company_bank_account_id' => $account->id, 'bank_account_snapshot' => $snapshot,
        ];

        $outgoing = Payment::factory()->outgoing()->create([
            'status' => PaymentStatus::Confirmed, 'company_id' => $company->id, 'created_by' => null, 'amount' => 300_000,
            'unallocated_amount' => 0, 'paid_at' => now()->subDays(3), 'sync_state' => SyncState::Synced,
            'external_1c_id' => (string) Str::uuid(), 'external_1c_number' => 'ПП-'.fake()->unique()->numerify('000###'),
            'purpose' => 'Ortiqcha toʻlovni qaytarish',
        ]);
        $paid = Refund::factory()->create($base + [
            'status' => RefundStatus::Paid, 'amount' => 300_000, 'paid_amount' => 300_000, 'reason_code' => RefundReason::Overpayment,
            'payment_id' => $outgoing->id, 'paid_at' => now()->subDays(3), 'sync_state' => SyncState::Synced, 'synced_at' => now()->subDays(5),
            'external_1c_id' => (string) Str::uuid(), 'external_1c_number' => 'ЗВ-'.fake()->unique()->numerify('000###'),
        ]);
        $outgoing->update(['basis_external_id' => $paid->external_1c_id]);
        $this->recordHistory($paid, [RefundStatus::Requested, RefundStatus::Paid], $finance, now()->subDays(6));

        $requested = Refund::factory()->create($base + [
            'status' => RefundStatus::Requested, 'amount' => 500_000, 'reason_code' => RefundReason::Other,
            'reason_text' => 'Mijoz qoldiqni hisob raqamiga qaytarishni soʻradi.', 'sync_state' => SyncState::Pending, 'sync_next_attempt_at' => now(),
        ]);
        $this->recordHistory($requested, [RefundStatus::Requested], $finance, now()->subHours(5));

        $cancelled = Refund::factory()->create($base + [
            'status' => RefundStatus::Cancelled, 'amount' => 400_000, 'reason_code' => RefundReason::Overpayment,
            'cancelled_at' => now()->subDays(4), 'cancelled_by' => $this->admin?->id,
        ]);
        $this->recordHistory($cancelled, [RefundStatus::Requested, RefundStatus::Cancelled], $finance, now()->subDays(5));

        $creditPayment->touch();
    }

    private function seedTasks(): void
    {
        $sm = $this->salesManagers;
        $sentOffers = Offer::where('status', OfferStatus::Sent)->orderBy('created_at')->get();
        $newOrders = Order::where('status', OrderStatus::New)->orderBy('created_at')->get();
        $backorderedOrder = Order::where('status', OrderStatus::Accepted)->whereHas('items', fn ($query) => $query->where('is_backorder', true))->first();

        $tasks = [
            ['Taklifni mijoz bilan muhokama qilish', $sm['sm1'], $this->offers['sent'], TaskStatus::Open, now()->addDays(2)],
            // S15: tasks link only to lead / tender / company / offer / order / delivery / PO / service ticket.
            ['Qisman toʻlovni bank koʻchirmasi bilan solishtirish', $this->staff['finance'], ClientInvoice::where('status', ClientInvoiceStatus::PartiallyPaid)->first()?->order, TaskStatus::InProgress, now()->addDay()],
            ['Etiketkalarni yetkazib berishni rejalashtirish', $this->staff['operator'], $this->orders['E'], TaskStatus::Open, now()->addDay()],
            ['Narx farqini yetkazib beruvchi bilan aniqlashtirish', $this->staff['purchase-manager'], PurchaseOrder::query()->oldest('created_at')->first(), TaskStatus::Open, now()->addDays(3)],
            ['Mijozdan taʼmirlash smetasini tasdiqlatish', $this->staff['technical-service'], $this->serviceTickets['estimate'], TaskStatus::Open, now()->addDay()],
            ['Lidga qayta qoʻngʻiroq qilish', $sm['sm1'], Lead::where('status', LeadStatus::InProgress)->first(), TaskStatus::Done, now()->subDay()],
            ['Oylik hisobotni tayyorlash', $sm['sm1'], null, TaskStatus::Cancelled, now()->subDays(3)],
            ['Taklif boʻyicha mijozdan javob olish', $sm['sm2'], $sentOffers->get(1), TaskStatus::Open, now()->addDays(1)],
            ['Muddati oʻtgan taklifni yangilash', $sm['sm2'], $sentOffers->last(), TaskStatus::Open, now()->subDay()],
            ['Yangi buyurtmani tasdiqlash', $this->staff['operator'], $newOrders->first(), TaskStatus::Open, now()->addHours(6)],
            ['Buyurtma tarkibini mijoz bilan tekshirish', $sm['sm3'], $newOrders->get(1), TaskStatus::InProgress, now()->addDay()],
            ['Yetishmayotgan tovar uchun xarid soʻrovi', $this->staff['purchase-manager'], $backorderedOrder, TaskStatus::Open, now()->addDays(2)],
            ['Tender hujjatlarini tayyorlash', $sm['sm3'], Tender::where('status', TenderStatus::Preparing)->first(), TaskStatus::InProgress, now()->addDays(4)],
            ['Lid bilan uchrashuv belgilash', $sm['sm2'], Lead::where('manager_id', $sm['sm2']->id)->where('status', LeadStatus::InProgress)->first(), TaskStatus::Open, now()->addDays(2)],
            ['Yangi lidlarni menejerlarga taqsimlash', $this->admin ?? $sm['sm1'], null, TaskStatus::Open, now()->subDays(2)],
            ['Chorak savdo rejasini koʻrib chiqish', $sm['sm3'], null, TaskStatus::Done, now()->subDays(6)],
        ];

        // A courier's own note for the operator about a delivery assigned to them, and a self-assigned task.
        $courierDelivery = Delivery::query()->where('assigned_user_id', $this->staff['delivery']->id)->where('status', DeliveryStatus::Pending)->first();

        if ($courierDelivery !== null) {
            $tasks[] = ['Mijoz manzilda yoʻq — qayta kelishuv kerak', $this->staff['operator'], $courierDelivery, TaskStatus::Open, now()->addHours(3), $this->staff['delivery']];
        }

        $tasks[] = ['Tender hujjatlarini portalga yuklash', $sm['sm1'], null, TaskStatus::Open, now()->addHours(5), $sm['sm1']];

        $author = $this->admin ?? $this->staff['sales-manager'];

        foreach ($tasks as $task) {
            [$title, $assignee, $taskable, $status, $dueAt] = $task;
            $taskAuthor = $task[5] ?? $author;
            $created = Task::create([
                'title' => $title,
                'assignee_id' => $assignee->id,
                'author_id' => $taskAuthor->id,
                'due_at' => $dueAt,
                'taskable_type' => $taskable?->getMorphClass(),
                'taskable_id' => $taskable !== null ? (string) $taskable->getKey() : null,
                'status' => $status,
                'completed_at' => $status === TaskStatus::Done ? $dueAt->copy()->subHours(2) : null,
                'completed_by' => $status === TaskStatus::Done ? $assignee->id : null,
                'result_comment' => $status === TaskStatus::Done ? 'Bajarildi, mijoz bilan kelishildi.' : null,
                'cancel_reason' => $status === TaskStatus::Cancelled ? 'Hisobot shakli oʻzgardi, endi kerak emas.' : null,
                // Past dues were already reminded / reported (the markers keep the scheduler quiet on a fresh seed).
                'remind_sent_at' => $dueAt->lte(now()->addHour()) ? now() : null,
                'overdue_notified_at' => $dueAt->lt(now()) ? now() : null,
            ]);
            $this->recordHistory($created, match ($status) {
                TaskStatus::Open => [TaskStatus::Open],
                TaskStatus::InProgress => [TaskStatus::Open, TaskStatus::InProgress],
                TaskStatus::Done => [TaskStatus::Open, TaskStatus::InProgress, TaskStatus::Done],
                TaskStatus::Cancelled => [TaskStatus::Open, TaskStatus::Cancelled],
            }, $taskAuthor, $dueAt->copy()->subDays(3));
        }
    }

    /**
     * Telegram assistant demo (user, 2026-10-21): the main account's Business connection; unknown people who wrote to
     * it (a lead each, greeted once); a known client chatting with staff (no lead, no greeting); assistant-bot
     * onboarding chats; and Mini App registrations in every state: two new pending companies, one person joining an
     * existing client, one rejected, one approved. Files are Telegram file ids only.
     */
    private function seedTelegram(): void
    {
        $connection = TelegramBusinessConnection::create([
            'connection_id' => 'demo-'.Str::lower(Str::random(16)),
            'telegram_user_id' => 7000000001,
            'user_chat_id' => 7000000001,
            'owner_name' => 'MyLabel Savdo',
            'owner_username' => 'mylabel_uz',
            'can_reply' => true,
            'is_enabled' => true,
            'rights' => ['can_reply' => true, 'can_read_messages' => true],
            'connected_at' => now()->subDays(30),
        ]);

        $messageId = 5000;
        $say = function (TelegramConversation $conversation, CarbonInterface $at, TelegramMessageDirection $direction, array $attributes) use (&$messageId, $connection): void {
            $sender = $direction === TelegramMessageDirection::In
                ? $conversation->account
                : null;

            // Bot texts are sent with parse_mode HTML; Telegram hands back (and the recorder stores) the plain text.
            if (isset($attributes['text'])) {
                $attributes['text'] = html_entity_decode(strip_tags($attributes['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            TelegramMessage::create(array_merge([
                'telegram_conversation_id' => $conversation->id,
                'source' => $conversation->source,
                'direction' => $direction,
                'telegram_message_id' => ++$messageId,
                'business_connection_id' => $conversation->source === TelegramSource::MainProfile ? $connection->connection_id : null,
                'sender_telegram_id' => $sender?->telegram_user_id ?? ($conversation->source === TelegramSource::MainProfile ? $connection->telegram_user_id : null),
                'sender_name' => $sender?->displayName() ?? ($conversation->source === TelegramSource::MainProfile ? $connection->owner_name : 'MyLabel bot'),
                'type' => TelegramMessageType::Text,
                'sent_at' => $at,
            ], $attributes));

            $conversation->forceFill(['messages_count' => $conversation->messages_count + 1, 'last_message_at' => $at])->save();
        };

        $conversation = fn (TelegramSource $source, TelegramAccount $account): TelegramConversation => TelegramConversation::create([
            'source' => $source,
            'telegram_business_connection_id' => $source === TelegramSource::MainProfile ? $connection->id : null,
            'chat_id' => $account->telegram_user_id,
            'chat_key' => TelegramConversation::keyFor($source, $account->telegram_user_id, $source === TelegramSource::MainProfile ? $connection : null),
            'telegram_account_id' => $account->id,
        ]);

        $file = fn (string $prefix): array => ['file_id' => $prefix.Str::random(48), 'file_unique_id' => 'AgAD'.Str::random(12)];
        $greeting = fn (TelegramAccount $account): array => [
            'sent_by_bot' => true,
            'text' => __('telegram.assistant.greeting', ['name' => $account->first_name, 'link' => 'https://t.me/mylabel_assistant_bot?start=main'], $account->preferredLocale()),
        ];

        // Unknown people who wrote to the main account: a lead each, greeted once; staff answered on the main account.
        $prospects = [
            'farhod' => [6100000101, 'Farhod', 'Nazarov', 'farhod_n', 'uz', LeadStatus::InProgress, 'sm1', 50],
            'olga' => [6100000102, 'Ольга', 'Ким', 'olga_kim', 'ru', LeadStatus::New, null, 26],
            'ahmed' => [6100000103, 'Ahmed', null, 'ahmed_trade', 'en', LeadStatus::New, null, 5],
        ];
        $accounts = [];

        foreach ($prospects as $key => [$telegramId, $firstName, $lastName, $username, $language, $leadStatus, $managerKey, $hoursAgo]) {
            $account = TelegramAccount::create([
                'telegram_user_id' => $telegramId, 'first_name' => $firstName, 'last_name' => $lastName, 'username' => $username,
                'language_code' => $language, 'greeted_at' => now()->subHours($hoursAgo), 'last_seen_at' => now()->subHours($hoursAgo - 1),
            ]);
            $manager = $managerKey !== null ? $this->salesManagers[$managerKey] : null;
            $lead = Lead::create([
                'name' => $account->displayName(),
                'source' => LeadSource::TelegramMainProfile,
                'status' => $leadStatus,
                'manager_id' => $manager?->id,
                'notes' => __('telegram.crm.lead_note', ['username' => '@'.$username, 'id' => $telegramId], 'uz'),
            ]);
            $this->recordHistory($lead, $leadStatus === LeadStatus::New ? [LeadStatus::New] : [LeadStatus::New, $leadStatus], $manager, now()->subHours($hoursAgo), StatusChangeSource::Telegram);
            $account->forceFill(['lead_id' => $lead->id])->save();
            $accounts[$key] = $account;
        }

        $chat = $conversation(TelegramSource::MainProfile, $accounts['farhod']);
        $say($chat, now()->subHours(50), TelegramMessageDirection::In, ['text' => 'Assalomu alaykum! Zebra ZD421t printeringiz bormi?']);
        $say($chat, now()->subHours(50)->addSeconds(4), TelegramMessageDirection::Out, $greeting($accounts['farhod']));
        $say($chat, now()->subHours(49), TelegramMessageDirection::In, array_merge($file('AgACAgIAAxkBAAI'), ['type' => TelegramMessageType::Photo, 'text' => 'Mana shu model kerak', 'mime_type' => 'image/jpeg', 'file_size' => 184_512, 'meta' => ['width' => 1280, 'height' => 960]]));
        $say($chat, now()->subHours(48), TelegramMessageDirection::Out, ['text' => 'Ha, omborda 4 dona bor. Narxini yuboraymi?']);
        $say($chat, now()->subHours(47), TelegramMessageDirection::In, array_merge($file('AwACAgIAAxkBAAI'), ['type' => TelegramMessageType::Voice, 'mime_type' => 'audio/ogg', 'file_size' => 38_211, 'meta' => ['duration' => 14]]));

        $chat = $conversation(TelegramSource::MainProfile, $accounts['olga']);
        $say($chat, now()->subHours(26), TelegramMessageDirection::In, ['text' => 'Здравствуйте! Нужны термоэтикетки 58×40, 20 рулонов. Есть в наличии?']);
        $say($chat, now()->subHours(26)->addSeconds(3), TelegramMessageDirection::Out, $greeting($accounts['olga']));
        $say($chat, now()->subHours(25), TelegramMessageDirection::In, array_merge($file('BQACAgIAAxkBAAI'), ['type' => TelegramMessageType::Document, 'text' => 'Наша заявка', 'file_name' => 'zayavka-etiketki.xlsx', 'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'file_size' => 21_876]));

        $chat = $conversation(TelegramSource::MainProfile, $accounts['ahmed']);
        $say($chat, now()->subHours(5), TelegramMessageDirection::In, ['text' => 'Hi, do you deliver to Samarkand? We need 3 label printers for a new warehouse.']);
        $say($chat, now()->subHours(5)->addSeconds(5), TelegramMessageDirection::Out, $greeting($accounts['ahmed']));

        // A known client (Telegram linked): saved, never greeted, no lead.
        $knownContact = $this->contacts['aziz.karimov'];
        $knownContact->forceFill(['telegram_chat_id' => 6100000201, 'telegram_username' => 'aziz_karimov', 'telegram_linked_at' => now()->subDays(20)])->save();
        $known = TelegramAccount::create([
            'telegram_user_id' => 6100000201, 'first_name' => 'Aziz', 'last_name' => 'Karimov', 'username' => 'aziz_karimov',
            'language_code' => 'uz', 'user_id' => $knownContact->id, 'phone' => $knownContact->phone, 'phone_verified_at' => now()->subDays(20),
            'last_seen_at' => now()->subHours(3),
        ]);
        $chat = $conversation(TelegramSource::MainProfile, $known);
        $say($chat, now()->subHours(4), TelegramMessageDirection::In, ['text' => 'Salom! Bugun buyurtmamizni yetkazib bera olasizmi?']);
        $say($chat, now()->subHours(4)->addMinutes(6), TelegramMessageDirection::Out, ['text' => 'Assalomu alaykum, Aziz aka! Ha, soat 15:00 gacha yetkazamiz.']);
        $say($chat, now()->subHours(3), TelegramMessageDirection::In, ['type' => TelegramMessageType::Location, 'meta' => ['latitude' => 41.3385, 'longitude' => 69.3346]]);

        // Mini App registrations: [key, Telegram id, first, last, username, language, full name, STIR, company name, types, existing company key, status, hours ago, reason]
        $registrations = [
            ['sherzod', 6100000301, 'Sherzod', 'Qodirov', 'sherzod_q', 'uz', 'Sherzod Qodirov', '316200301', 'Qodirov Print MChJ', [CompanyType::Buyer], null, RegistrationStatus::Pending, 30, null],
            ['anvar', 6100000302, 'Anvar', 'Tojiyev', 'anvar_logistics', 'ru', 'Анвар Тожиев', '316200302', 'Anvar Trans Logistik MChJ', [CompanyType::Supplier, CompanyType::Transport], null, RegistrationStatus::Pending, 8, null],
            ['kamola', 6100000303, 'Kamola', 'Ergasheva', 'kamola_e', 'uz', 'Kamola Ergasheva', '306234567', null, [CompanyType::Buyer], 'ybm', RegistrationStatus::Pending, 3, null],
            ['test', 6100000304, 'Test', null, null, 'en', 'Test User', '316200304', 'Test Firma', [CompanyType::Other], null, RegistrationStatus::Rejected, 72, 'Kompaniya maʼlumotlari tasdiqlanmadi.'],
            ['nodira', 6100000305, 'Nodira', 'Hamidova', 'nodira_h', 'uz', 'Nodira Hamidova', '307345678', null, [CompanyType::Buyer], 'ctk', RegistrationStatus::Approved, 96, null],
        ];

        foreach ($registrations as [$key, $telegramId, $firstName, $lastName, $username, $language, $fullName, $stir, $companyName, $types, $existingKey, $status, $hoursAgo, $reason]) {
            $at = now()->subHours($hoursAgo);
            $phone = '9989'.fake()->unique()->numerify('########');
            $user = User::create(['name' => $fullName, 'password' => Hash::make(Str::password(40))]);
            $user->forceFill([
                'email' => null, 'phone' => $phone, 'telegram_chat_id' => $telegramId, 'telegram_username' => $username,
                'telegram_linked_at' => $at->copy()->subMinutes(10), 'locale' => $language, 'created_at' => $at->copy()->subMinutes(10),
            ])->save();
            $account = TelegramAccount::create([
                'telegram_user_id' => $telegramId, 'first_name' => $firstName, 'last_name' => $lastName, 'username' => $username,
                'language_code' => $language, 'phone' => $phone, 'phone_verified_at' => $at->copy()->subMinutes(10), 'user_id' => $user->id,
                'last_seen_at' => $at,
            ]);

            $reviewer = $status === RegistrationStatus::Pending ? null : $this->salesManagers['sm2'];
            $existing = $existingKey !== null ? $this->companies[$existingKey] : null;
            $company = $existing ?? Company::create([
                'legal_name' => $companyName,
                'tax_id' => $stir,
                'status' => CompanyStatus::Active,
                'phone' => $phone,
                'is_client' => in_array(CompanyType::Buyer, $types, true),
                'is_supplier' => in_array(CompanyType::Supplier, $types, true),
                'is_transport' => in_array(CompanyType::Transport, $types, true),
                'is_other' => in_array(CompanyType::Other, $types, true),
                'registration_status' => $status,
                'registration_reviewed_by' => $reviewer?->id,
                'registration_reviewed_at' => $reviewer !== null ? $at->copy()->addHours(5) : null,
            ]);

            if ($status !== RegistrationStatus::Rejected) {
                CompanyUser::create([
                    'company_id' => $company->id, 'user_id' => $user->id, 'contact_role' => ContactRole::Other,
                    'status' => $status === RegistrationStatus::Approved ? ContactStatus::Active : ContactStatus::Pending, 'can_order' => true,
                ]);
            }

            if ($status === RegistrationStatus::Approved) {
                $user->assignRole('customer');
            }

            $registration = CompanyRegistration::create([
                'user_id' => $user->id,
                'telegram_account_id' => $account->id,
                'company_id' => $company->id,
                'full_name' => $fullName,
                'tax_id' => $stir,
                'company_name' => $companyName,
                'company_types' => array_map(fn (CompanyType $type): string => $type->value, $types),
                'joined_existing_company' => $existing !== null,
                'status' => $status,
                'reviewed_by' => $reviewer?->id,
                'reviewed_at' => $reviewer !== null ? $at->copy()->addHours(5) : null,
                'rejection_reason' => $reason,
                'rejection_reason_code' => $reason !== null ? 'verify' : null,
                // Approved without a registry match: the reviewer ticked "I checked that this company exists".
                'stir_confirmed_by' => $status === RegistrationStatus::Approved && $key !== 'sherzod' ? $reviewer?->id : null,
                'stir_confirmed_at' => $status === RegistrationStatus::Approved && $key !== 'sherzod' ? $at->copy()->addHours(5) : null,
                // STIR check badges in the queue: a registry match, a miss, an outage, and "not configured".
                'stir_lookup' => match ($key) {
                    'sherzod' => ['status' => 'found', 'checked_at' => $at->toIso8601String(), 'stir' => $stir, 'legal_name' => 'QODIROV PRINT MCHJ', 'address' => 'Toshkent sh., Yashnobod t.'],
                    'anvar' => ['status' => 'not_found', 'checked_at' => $at->toIso8601String()],
                    'kamola' => ['status' => 'failed', 'checked_at' => $at->toIso8601String()],
                    default => ['status' => 'not_configured', 'checked_at' => $at->toIso8601String()],
                },
            ]);
            $registration->forceFill(['created_at' => $at, 'updated_at' => $reviewer !== null ? $at->copy()->addHours(5) : $at])->saveQuietly();
            $this->writeHistory($registration, array_values(array_filter([
                [RegistrationStatus::Pending, $at, $user, StatusChangeSource::Telegram],
                $reviewer !== null ? [$status, $at->copy()->addHours(5), $reviewer, StatusChangeSource::User, $reason] : null,
            ])));

            // The onboarding chat with the assistant bot.
            $chat = $conversation(TelegramSource::Bot, $account);
            $say($chat, $at->copy()->subMinutes(12), TelegramMessageDirection::In, ['text' => '/start main']);
            $say($chat, $at->copy()->subMinutes(12)->addSeconds(1), TelegramMessageDirection::Out, ['sent_by_bot' => true, 'text' => __('telegram.assistant.ask_contact', [], $language)]);
            $say($chat, $at->copy()->subMinutes(11), TelegramMessageDirection::In, ['type' => TelegramMessageType::Contact, 'meta' => ['phone_number' => '+'.$phone, 'first_name' => $firstName, 'user_id' => $telegramId]]);
            $say($chat, $at->copy()->subMinutes(11)->addSeconds(1), TelegramMessageDirection::Out, ['sent_by_bot' => true, 'text' => __('telegram.assistant.phone_verified', ['name' => $firstName], $language)]);
            $say($chat, $at->copy()->subMinutes(11)->addSeconds(2), TelegramMessageDirection::Out, ['sent_by_bot' => true, 'text' => __('telegram.assistant.open_registration', [], $language)]);

            if ($reviewer !== null) {
                $notice = $status === RegistrationStatus::Approved
                    ? __('telegram.assistant.approved', ['name' => $fullName, 'company' => $company->displayName()], $language)
                    : __('telegram.assistant.rejected', ['name' => $fullName, 'company' => $company->displayName()], $language);
                $say($chat, $at->copy()->addHours(5)->addSeconds(30), TelegramMessageDirection::Out, ['sent_by_bot' => true, 'text' => $notice]);
            }

            $accounts[$key] = $account;
        }

        // Sherzod first wrote to the main account: lead, greeting, then the bot and the registration above.
        $sherzod = $accounts['sherzod'];
        $lead = Lead::create([
            'name' => $sherzod->displayName(), 'company_name' => 'Qodirov Print MChJ', 'source' => LeadSource::TelegramMainProfile,
            'status' => LeadStatus::New, 'notes' => __('telegram.crm.lead_note', ['username' => '@sherzod_q', 'id' => $sherzod->telegram_user_id], 'uz'),
        ]);
        $this->recordHistory($lead, [LeadStatus::New], null, now()->subHours(31), StatusChangeSource::Telegram);
        $sherzod->forceFill(['lead_id' => $lead->id, 'greeted_at' => now()->subHours(31)])->save();
        $chat = $conversation(TelegramSource::MainProfile, $sherzod);
        $say($chat, now()->subHours(31), TelegramMessageDirection::In, ['text' => 'Salom, bosmaxonamiz uchun etiketka printeri kerak edi.']);
        $say($chat, now()->subHours(31)->addSeconds(4), TelegramMessageDirection::Out, $greeting($sherzod));

        // DatabaseSeeder runs without model events, so set what TelegramMessage::created keeps current.
        foreach (TelegramConversation::all() as $seededChat) {
            $seededChat->forceFill(['last_inbound_message_id' => $seededChat->messages()->where('direction', TelegramMessageDirection::In->value)->max('id')])->saveQuietly();
        }

        // Read markers (per staff user): the admin has read the older chats; newer messages stay unread for everyone.
        if ($this->admin !== null) {
            foreach (TelegramConversation::where('last_message_at', '<', now()->subHours(24))->get() as $readChat) {
                TelegramConversationRead::create([
                    'telegram_conversation_id' => $readChat->id,
                    'user_id' => $this->admin->id,
                    'last_read_message_id' => (int) $readChat->messages()->max('id'),
                    'read_at' => $readChat->last_message_at,
                ]);
            }
        }

        // Webhook log rows (inbound updates, summaries only) for the Integrations pages.
        foreach ([['business_message', 6100000101, 50 * 60], ['business_message', 6100000102, 26 * 60], ['message', 6100000301, 31 * 60], ['business_connection', 7000000001, 30 * 24 * 60]] as $index => [$type, $fromId, $minutesAgo]) {
            $log = IntegrationLog::factory()->create([
                'system' => IntegrationSystem::Telegram, 'direction' => IntegrationDirection::Inbound, 'operation' => "webhook.{$type}",
                'idempotency_key' => 'telegram:main:'.(880000 + $index), 'status' => IntegrationLogStatus::Success, 'attempts' => 1,
                'request' => ['bot' => 'main', 'update_id' => 880000 + $index, 'from_id' => $fromId], 'response' => null, 'error' => null,
                'started_at' => now()->subMinutes($minutesAgo), 'finished_at' => now()->subMinutes($minutesAgo),
            ]);
            $log->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->saveQuietly();
        }
    }

    /**
     * Demo 1C sync history for the Integrations → 1C sync page: a few runs per data type over the last two days
     * (scheduled and manual, successes, a run with record errors and failed runs), the per-type sync cursors,
     * and one OCR call. Cursors only move on successful runs, as SyncRunner does.
     */
    /**
     * Offers → 1C: every seeded offer was marked "waiting for 1C" by its model events. Most are synced with a
     * 1C id, the two most recently changed are still waiting, and one has failed for over a day (sync problem),
     * each with its offers.push log rows.
     */
    private function seedOfferSync(): void
    {
        $offers = Offer::withTrashed()->orderBy('updated_at')->get(['id', 'number', 'sync_version', 'updated_at']);
        $problem = $offers->first();
        $waiting = $offers->slice(-2);

        foreach ($offers as $index => $offer) {
            $isWaiting = $waiting->contains('id', $offer->id);
            $isProblem = $problem?->id === $offer->id;

            if ($isWaiting || $isProblem) {
                continue;
            }

            Offer::withTrashed()->whereKey($offer->id)->toBase()->update([
                'external_1c_id' => sprintf('1C-KP-%06d', 4100 + $index),
                'sync_state' => SyncState::Synced->value,
                'synced_version' => $offer->sync_version,
                'synced_at' => $offer->updated_at,
                'sync_pending_since' => null,
                'sync_next_attempt_at' => null,
            ]);

            IntegrationLog::factory()->create([
                'direction' => IntegrationDirection::Outbound, 'operation' => 'offers.push', 'entity_type' => 'offer', 'entity_id' => $offer->id,
                'idempotency_key' => "offer:{$offer->id}:v{$offer->sync_version}", 'trigger' => 'event',
                'request' => ['operation' => 'create', 'version' => $offer->sync_version], 'response' => ['external_1c_id' => sprintf('1C-KP-%06d', 4100 + $index)],
                'records_created' => 1, 'started_at' => $offer->updated_at, 'finished_at' => $offer->updated_at,
                'created_at' => $offer->updated_at, 'updated_at' => $offer->updated_at,
            ]);
        }

        if ($problem !== null) {
            Offer::withTrashed()->whereKey($problem->id)->toBase()->update([
                'sync_state' => SyncState::Failed->value,
                'sync_pending_since' => now()->subHours(30),
                'sync_attempts' => 27,
                'sync_next_attempt_at' => now()->addMinutes(40),
            ]);

            IntegrationLog::factory()->failed()->create([
                'operation' => 'offers.push', 'entity_type' => 'offer', 'entity_id' => $problem->id,
                'idempotency_key' => "offer:{$problem->id}:v{$problem->sync_version}", 'trigger' => 'schedule', 'attempts' => 27,
                'request' => ['operation' => 'create', 'version' => $problem->sync_version], 'http_status' => 422,
                'error' => '1C replied with an error (HTTP 422): Kontragent topilmadi (STIR)', 'started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(20),
            ]);
        }
    }

    private function seedIntegration(): void
    {
        $productCount = count(self::PRODUCTS);
        $stirCompany = Company::whereNotNull('tax_id')->orderBy('id')->first();

        // [type, minutes ago, trigger, status, created, updated, failed, error, http status]
        $runs = [
            ['price_types', 60 * 26, 'schedule', 'success', 3, 0, 0, null, null],
            ['price_types', 60 * 2, 'schedule', 'success', 0, 0, 0, null, null],
            ['warehouses', 60 * 26, 'schedule', 'success', 2, 0, 0, null, null],
            ['warehouses', 60 * 2, 'schedule', 'success', 0, 1, 0, null, null],
            ['products', 95, 'schedule', 'success', 2, 11, 0, null, null],
            ['products', 35, 'manual', 'success', 0, 4, 1, 'ML-TE-5840-X: field "sku" is missing', null],
            ['prices', 125, 'schedule', 'success', 0, $productCount, 0, null, null],
            ['prices', 65, 'schedule', 'success', 0, 18, 0, null, null],
            ['stock', 30, 'schedule', 'success', 0, 9, 0, null, null],
            ['stock', 15, 'schedule', 'failed', 0, 0, 0, '1C is unreachable: cURL error 28: Operation timed out after 30001 milliseconds', null],
            ['companies', 90, 'schedule', 'success', 1, 3, 0, null, null],
            ['companies', 60, 'schedule', 'success', 0, 0, 0, null, null],
            ['company_create', 240, 'manual', 'success', 1, 0, 0, null, null],
            ['orders', 20, 'schedule', 'success', 2, 1, 0, null, null],
            ['orders', 10, 'schedule', 'success', 0, 0, 1, 'ORD-2026-000041: 1C replied with an error (HTTP 422): Kontragent topilmadi', null],
            ['purchase_orders', 50, 'schedule', 'success', 1, 0, 0, null, null],
            ['goods_receipts', 50, 'schedule', 'failed', 0, 0, 0, '1C replied with an error (HTTP 503): Service Unavailable', 503],
            ['payments', 70, 'schedule', 'success', 4, 0, 0, null, null],
            ['payments', 40, 'schedule', 'success', 0, 1, 0, null, null],
        ];

        foreach ($runs as [$type, $minutesAgo, $trigger, $status, $created, $updated, $failed, $error, $httpStatus]) {
            $startedAt = now()->subMinutes($minutesAgo);
            $isSubject = $type === 'company_create' && $stirCompany !== null;

            $log = IntegrationLog::factory()->create([
                'system' => IntegrationSystem::OneC,
                'direction' => in_array($type, ['company_create', 'orders', 'purchase_orders', 'goods_receipts', 'supplier_invoices'], true) ? IntegrationDirection::Outbound : IntegrationDirection::Inbound,
                'operation' => "sync.{$type}",
                'entity_type' => $isSubject ? 'company' : null,
                'entity_id' => $isSubject ? (string) $stirCompany->id : null,
                'idempotency_key' => "1c:{$type}:".Str::ulid(),
                'status' => $status,
                'attempts' => 1,
                'http_status' => $httpStatus,
                'request' => [],
                'response' => null,
                'error' => $error,
                'trigger' => $trigger,
                'triggered_by' => $trigger === 'manual' ? $this->admin?->id : null,
                'started_at' => $startedAt,
                'finished_at' => $startedAt->copy()->addSeconds(random_int(2, 40)),
                'records_created' => $created,
                'records_updated' => $updated,
                'records_failed' => $failed,
            ]);
            $log->forceFill(['created_at' => $startedAt, 'updated_at' => $log->finished_at])->saveQuietly();

            $cursor = SyncCursor::firstOrNew(['system' => IntegrationSystem::OneC, 'entity' => $type]);
            $cursor->fill($status === 'success'
                ? ['cursor' => $startedAt->format('Y-m-d\TH:i:s'), 'last_synced_at' => $startedAt, 'last_error' => null]
                : ['last_error' => $error])->save();
        }

        $this->seedOfferSync();

        $ocrInvoice = SupplierInvoice::where('source', SupplierInvoiceSource::TelegramOcr)->first();

        IntegrationLog::factory()->create([
            'system' => IntegrationSystem::Ocr, 'direction' => IntegrationDirection::Outbound, 'operation' => 'supplier_invoices.parse',
            'entity_type' => $ocrInvoice->getMorphClass(), 'entity_id' => $ocrInvoice->id, 'idempotency_key' => "ocr:{$ocrInvoice->id}",
            'status' => IntegrationLogStatus::Success, 'response' => ['confidence' => 62.5],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Sales documents
    |--------------------------------------------------------------------------
    */

    /**
     * Create an offer with its lines and a status history that is consistent with its dates:
     * draft → sent → accepted/rejected by staff, sent → expired by the daily job the day after valid_until.
     *
     * @param  list<array{0: string, 1: int|float, 2?: int|float|null, 3?: array<string, mixed>}>  $lineSpecs
     * @param  array{notes?: ?string, reject_comment?: ?string, valid_days?: int}  $options
     */
    private function createOffer(string $companyKey, OfferStatus $status, OfferSource $source, User $creator, ?User $contact, CarbonInterface $createdAt, array $lineSpecs, array $options = []): Offer
    {
        $company = $this->companies[$companyKey];
        $validUntil = $createdAt->copy()->addDays($options['valid_days'] ?? 14)->startOfDay();
        $isStorefront = $source === OfferSource::Website;
        $staffActor = $this->isStaff($creator) ? $creator : $this->staff['operator'];

        $steps = $isStorefront
            ? [[OfferStatus::Sent, $createdAt, null, StatusChangeSource::Storefront]]
            : [[OfferStatus::Draft, $createdAt, $creator]];

        if ($status !== OfferStatus::Draft && ! $isStorefront) {
            $steps[] = [OfferStatus::Sent, $this->later($createdAt, 1, 20), $creator];
        }

        $sentAt = end($steps)[1];
        $decisionCeiling = $validUntil->copy()->endOfDay();
        $byCustomer = ($options['by_customer'] ?? false) && $contact !== null;
        match ($status) {
            OfferStatus::Accepted => $steps[] = $byCustomer
                ? [OfferStatus::Accepted, $this->later($sentAt, 20, 6 * 24, $decisionCeiling), null, StatusChangeSource::CustomerLink, null, [
                    'customer_name' => $contact->name,
                    'customer_phone' => $contact->phone ?? '998901112233',
                    'ip' => '213.230.'.fake()->numberBetween(64, 127).'.'.fake()->numberBetween(1, 254),
                    'user_agent' => fake()->randomElement(['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Mobile Safari/537.36', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36']),
                ]]
                : [OfferStatus::Accepted, $this->later($sentAt, 20, 6 * 24, $decisionCeiling), $staffActor],
            OfferStatus::Rejected => $steps[] = [OfferStatus::Rejected, $this->later($sentAt, 20, 7 * 24, $decisionCeiling), $staffActor, StatusChangeSource::User, $options['reject_comment'] ?? null],
            OfferStatus::Expired => $steps[] = [OfferStatus::Expired, $validUntil->copy()->addDay()->setTime(0, 5), null, StatusChangeSource::System],
            default => null,
        };

        $priceAgreement = $this->activeAgreement($company, $createdAt);

        $offer = Offer::factory()->create([
            'number' => $this->placeholderNumber(),
            'status' => $status,
            'company_id' => $company->id,
            'manager_id' => $company->manager_id ?? $creator->id,
            'created_by' => $creator->id,
            'contact_user_id' => $contact?->id,
            'price_agreement_id' => $priceAgreement !== null ? $this->priceAgreements[$priceAgreement]->id : null,
            'source' => $source,
            'price_type_id' => $company->price_type_id,
            'language' => in_array($contact?->locale, config('crm.locales'), true) ? $contact->locale : 'uz',
            'offer_template_id' => $this->templates[$options['template'] ?? 'standard']->id,
            // Every offer that went out has a customer link; a few are switched off (Public unticked).
            'public_code' => $status === OfferStatus::Draft ? null : OfferPublicLink::newCode(),
            'is_public' => $status !== OfferStatus::Draft && ! ($options['link_off'] ?? false),
            'valid_until' => $validUntil,
            'notes' => $options['notes'] ?? null,
            'created_at' => $createdAt,
            'updated_at' => end($steps)[1],
        ]);

        $this->addLines($offer, 'items', array_map(fn (array $line): array => $this->salesLine($company, $line, $createdAt), $lineSpecs));
        $this->writeHistory($offer, $steps);

        return $offer;
    }

    /**
     * The order an accepted offer turns into: same transaction as the acceptance, offer's manager and author,
     * lines copied as-is (prices are not re-resolved).
     *
     * @param  array{bulk?: bool, sync_state?: ?SyncState, cancel_after_accept?: bool}  $options
     */
    private function createOrderFromOffer(Offer $offer, OrderStatus $status, array $options = []): Order
    {
        $offer->loadMissing('items', 'company');
        $acceptance = $offer->statusHistory()->where('to_status', OfferStatus::Accepted->value)->firstOrFail();
        $acceptedBy = $this->usersById[$acceptance->user_id] ?? $this->staff['operator'];
        $creator = User::findOrFail($offer->created_by);
        $createdAt = $acceptance->created_at->copy()->addMinute();
        $company = $offer->company;

        $steps = $this->orderSteps($status, $createdAt, $acceptedBy, $options + ['cancel_after_accept' => fake()->boolean()]);

        $order = Order::factory()->fromOffer($offer)->create($this->orderAttributes($company, $status, $steps, $options) + [
            'created_by' => $creator->id,
            'manager_id' => $offer->manager_id,
            'price_agreement_id' => $offer->price_agreement_id,
            'price_type_id' => $offer->price_type_id,
            'language' => $offer->language,
            'notes' => $offer->notes,
        ]);

        $this->addLines($order, 'items', $offer->items->map(fn ($item): array => [
            $item->sku, (float) $item->qty, (float) $item->unit_price,
            // Copied lines keep the accepted price on save (S15, user 2026-11-27): marked by offer_unit_price.
            ['offer_item_id' => $item->id, 'offer_unit_price' => (float) $item->unit_price, 'price_source' => $item->price_source, 'discount_pct' => (float) $item->discount_pct, 'list_unit_price' => $item->list_unit_price],
        ])->all());
        $this->writeHistory($order, $steps);
        $this->trackTimeline($order, $steps, $options['bulk'] ?? false);

        // An offer the client accepted through the link: its order was created by the system, on that acceptance.
        if ($acceptance->source === StatusChangeSource::CustomerLink) {
            $order->statusHistory()->whereNull('from_status')->update([
                'user_id' => null,
                'source' => StatusChangeSource::CustomerLink->value,
                'comment' => $offer->number,
                'meta' => json_encode(['customer_name' => $acceptance->meta['customer_name'] ?? null, 'customer_phone' => $acceptance->meta['customer_phone'] ?? null]),
            ]);
        }

        return $order;
    }

    /**
     * @param  list<array{0: string, 1: int|float, 2?: int|float|null, 3?: array<string, mixed>}>  $lineSpecs
     * @param  array{bulk?: bool, sync_state?: ?SyncState, cancel_after_accept?: bool, final_at?: CarbonInterface, cancel_comment?: string}  $options
     */
    private function createDirectOrder(string $companyKey, User $creator, OrderStatus $status, CarbonInterface $createdAt, array $lineSpecs, array $options = []): Order
    {
        $company = $this->companies[$companyKey];
        $steps = $this->orderSteps($status, $createdAt, $creator, $options);
        $priceAgreement = $this->activeAgreement($company, $createdAt);

        $order = Order::factory()->create($this->orderAttributes($company, $status, $steps, $options) + [
            'company_id' => $company->id,
            'manager_id' => $company->manager_id ?? $creator->id,
            'created_by' => $creator->id,
            'contact_user_id' => ($this->companyContacts[$companyKey][0] ?? null)?->id,
            'price_agreement_id' => $priceAgreement !== null ? $this->priceAgreements[$priceAgreement]->id : null,
        ]);

        $this->addLines($order, 'items', array_map(fn (array $line): array => $this->salesLine($company, $line, $createdAt), $lineSpecs));
        $this->writeHistory($order, $steps);
        $this->trackTimeline($order, $steps, $options['bulk'] ?? false);

        return $order;
    }

    /**
     * @param  list<array{0: BackedEnum, 1: CarbonInterface, 2: ?User, 3?: StatusChangeSource, 4?: ?string}>  $steps
     * @param  array{sync_state?: ?SyncState}  $options
     * @return array<string, mixed>
     */
    private function orderAttributes(Company $company, OrderStatus $status, array $steps, array $options): array
    {
        $wasAccepted = collect($steps)->contains(fn (array $step): bool => $step[0] === OrderStatus::Accepted);
        $syncState = array_key_exists('sync_state', $options)
            ? $options['sync_state']
            : ($wasAccepted ? (fake()->boolean(90) ? SyncState::Synced : SyncState::Failed) : null);

        return [
            'number' => $this->placeholderNumber(),
            'status' => $status,
            'assigned_user_id' => $wasAccepted || fake()->boolean() ? $this->staff['operator']->id : null,
            'delivery_address_id' => $company->addresses()->where('type', AddressType::Delivery)->value('id'),
            'payment_terms_days' => $company->payment_terms_days,
            'price_type_id' => $company->price_type_id,
            'sync_state' => $syncState,
            'synced_at' => $syncState === SyncState::Synced ? end($steps)[1] : null,
            'external_1c_number' => $syncState === SyncState::Synced ? 'ЗК-'.fake()->unique()->numerify('000###') : null,
            'external_1c_id' => $syncState === SyncState::Synced ? (string) Str::uuid() : null,
            // The document language follows the client's first contact (createOrderFromOffer() keeps the offer's).
            'language' => in_array(($this->companyContacts[$this->companyKey($company)][0] ?? null)?->locale, ['uz', 'ru', 'en'], true)
                ? $this->companyContacts[$this->companyKey($company)][0]->locale
                : 'uz',
            'created_at' => $steps[0][1],
            'updated_at' => end($steps)[1],
        ];
    }

    /**
     * Status path for an order: new → accepted → delivered, or a cancel from new / from accepted (reason required).
     *
     * @param  array{cancel_after_accept?: bool, final_at?: CarbonInterface, cancel_comment?: string}  $options
     * @return list<array{0: OrderStatus, 1: CarbonInterface, 2: ?User, 3?: StatusChangeSource, 4?: ?string}>
     */
    private function orderSteps(OrderStatus $status, CarbonInterface $createdAt, User $firstActor, array $options): array
    {
        $path = match ($status) {
            OrderStatus::New => [OrderStatus::New],
            OrderStatus::Accepted => [OrderStatus::New, OrderStatus::Accepted],
            OrderStatus::Delivered => [OrderStatus::New, OrderStatus::Accepted, OrderStatus::Delivered],
            OrderStatus::Cancelled => ($options['cancel_after_accept'] ?? false)
                ? [OrderStatus::New, OrderStatus::Accepted, OrderStatus::Cancelled]
                : [OrderStatus::New, OrderStatus::Cancelled],
        };

        $staffActor = $this->isStaff($firstActor) ? $firstActor : $this->staff['operator'];
        $steps = [[OrderStatus::New, $createdAt, $firstActor]];
        $finalAt = $options['final_at'] ?? null;
        $count = count($path);

        for ($step = 1; $step < $count; $step++) {
            $previous = $steps[$step - 1][1];
            $at = $finalAt !== null
                ? $createdAt->copy()->addSeconds((int) ($createdAt->diffInSeconds($finalAt, true) * $step / ($count - 1)))
                : match ($path[$step]) {
                    OrderStatus::Accepted => $this->later($previous, 2, 48),
                    OrderStatus::Delivered => $this->later($previous, 24, 8 * 24),
                    default => $this->later($previous, 12, 5 * 24),
                };

            $steps[] = match ($path[$step]) {
                OrderStatus::Accepted => [OrderStatus::Accepted, $at, $staffActor],
                OrderStatus::Delivered => [OrderStatus::Delivered, $at, $this->staff['operator']],
                OrderStatus::Cancelled => [OrderStatus::Cancelled, $at, $staffActor, StatusChangeSource::User, $options['cancel_comment'] ?? fake()->randomElement(self::CANCEL_REASONS)],
                default => throw new \LogicException('Unexpected order step.'),
            };
        }

        return $steps;
    }

    /**
     * @param  list<array{0: BackedEnum, 1: CarbonInterface, 2: ?User}>  $steps
     */
    private function trackTimeline(Order $order, array $steps, bool $isBulk): void
    {
        if (! $isBulk) {
            return;
        }

        $acceptedAt = collect($steps)->first(fn (array $step): bool => $step[0] === OrderStatus::Accepted)[1] ?? null;
        $last = end($steps);

        $this->salesTimelines[] = [
            'order' => $order,
            'accepted_at' => $acceptedAt,
            'closed_at' => $acceptedAt !== null && in_array($last[0], [OrderStatus::Delivered, OrderStatus::Cancelled], true) ? $last[1] : null,
        ];
    }

    /**
     * Replay bulk order acceptances, deliveries and cancellations in time order: at acceptance every goods line
     * reserves its full qty and is flagged a backorder when (1C on hand − active reservations) can't cover it;
     * delivery consumes and cancellation releases the reservations.
     */
    private function replayReservations(): void
    {
        $reserved = StockReservation::where('status', ReservationStatus::Active)
            ->selectRaw('product_id, sum(qty) as qty')->groupBy('product_id')->pluck('qty', 'product_id')
            ->map(fn ($qty): float => (float) $qty)->all();

        $events = [];
        foreach ($this->salesTimelines as $index => $timeline) {
            if ($timeline['accepted_at'] !== null) {
                $events[] = [$timeline['accepted_at'], 'accept', $index];
            }
            if ($timeline['closed_at'] !== null) {
                $events[] = [$timeline['closed_at'], 'close', $index];
            }
        }
        usort($events, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $reservations = [];
        foreach ($events as [$at, $type, $index]) {
            $order = $this->salesTimelines[$index]['order'];

            if ($type === 'close') {
                foreach ($reservations[$index] ?? [] as [$line]) {
                    $reserved[$line->product_id] = ($reserved[$line->product_id] ?? 0) - (float) $line->qty;
                }

                continue;
            }

            foreach ($order->items->sortBy('line_no') as $line) {
                if ($line->product_id === null || $this->products[$line->sku]->kind === ProductKind::Service) {
                    continue;
                }

                $available = ($this->onHand[$line->product_id] ?? 0) - ($reserved[$line->product_id] ?? 0);
                if ($available < (float) $line->qty) {
                    $line->update(['is_backorder' => true]);
                }
                $reserved[$line->product_id] = ($reserved[$line->product_id] ?? 0) + (float) $line->qty;
                $reservations[$index][] = [$line, $at];
            }
        }

        foreach ($reservations as $index => $lines) {
            $status = match ($this->salesTimelines[$index]['order']->status) {
                OrderStatus::Delivered => ReservationStatus::Consumed,
                OrderStatus::Cancelled => ReservationStatus::Released,
                default => ReservationStatus::Active,
            };

            foreach ($lines as [$line, $at]) {
                $this->reserve($line, (float) $line->qty, $status, $at, $this->salesTimelines[$index]['closed_at']);
            }
        }
    }

    /**
     * Issue offer/order numbers in document-date order through DocumentSequence, as if they had been created live,
     * then label orders made from offers with the offer number.
     */
    private function numberSalesDocumentsChronologically(): void
    {
        foreach (['offer' => Offer::class, 'order' => Order::class] as $type => $class) {
            $table = (new $class)->getTable();
            $documents = $class::withTrashed()->orderBy('created_at')->orderBy('id')->get(['id', 'created_at']);

            DocumentSequence::where('document_type', $type)->delete();

            foreach ($documents as $document) {
                DB::table($table)->where('id', $document->id)->update(['number' => DocumentSequence::next($type, $document->created_at)]);
            }
        }

        foreach (Order::whereNotNull('offer_id')->with('offer:id,number')->get(['id', 'offer_id']) as $order) {
            $firstStep = DB::table('document_status_history')
                ->where('documentable_type', $order->getMorphClass())->where('documentable_id', $order->id)
                ->orderBy('created_at')->orderBy('id')->value('id');
            DB::table('document_status_history')->where('id', $firstStep)->update(['comment' => $order->offer->number]);
        }
    }

    /**
     * Who creates a bulk document: mostly the client's own manager, sometimes the operator, another sales manager
     * or the admin, so the "manager_id = me OR created_by = me" scope has cross-owned rows to show.
     */
    private function pickCreator(Company $company, int $index): User
    {
        $owner = $company->manager_id !== null ? $this->usersById[$company->manager_id] : null;

        return match (true) {
            $index % 6 === 3 => $this->staff['operator'],
            $index % 8 === 5 => fake()->randomElement(array_values(array_filter($this->salesManagers, fn (User $manager): bool => $manager->id !== $owner?->id))),
            $index % 11 === 7 && $this->admin !== null => $this->admin,
            $owner !== null => $owner,
            default => fake()->randomElement([$this->staff['operator'], ...array_values($this->salesManagers)]),
        };
    }

    /**
     * The SKUs random demo documents pick from: every product except DOCUMENT_CATEGORIES_EXCLUDED, in catalog order.
     *
     * @return list<string>
     */
    private static function documentSkus(): array
    {
        return array_keys(array_filter(self::PRODUCTS, fn (array $product): bool => ! in_array($product[2], self::DOCUMENT_CATEGORIES_EXCLUDED, true)));
    }

    /**
     * 1–4 realistic lines; clients with an active agreement usually get one of its products.
     *
     * @return list<array{0: string, 1: int|float, 2?: int|float|null, 3?: array<string, mixed>}>
     */
    private function randomLines(Company $company, CarbonInterface $at): array
    {
        $skus = fake()->randomElements(self::documentSkus(), fake()->numberBetween(1, 4));

        $agreementKey = $this->activeAgreement($company, $at);
        if ($agreementKey !== null && fake()->boolean(70)) {
            $skus[0] = fake()->randomElement($this->agreementItems[$agreementKey])[0];
        }

        $lines = [];
        foreach (array_values(array_unique($skus)) as $sku) {
            [, , $category, $kind] = self::PRODUCTS[$sku];
            // Rolls go in whole packs (labels and ribbons by 10, receipt paper by 50).
            $pack = self::ROLL_PACKS[$category][1] ?? null;
            $qty = match (true) {
                $pack !== null => $pack * fake()->numberBetween(1, $pack >= 50 ? 6 : 12),
                $kind === ProductKind::Equipment, $kind === ProductKind::SparePart => fake()->numberBetween(1, 3),
                default => fake()->numberBetween(1, 4),
            };

            $extra = fake()->boolean(10) ? ['discount_pct' => fake()->randomElement([3, 5])] : [];
            $lines[] = fake()->boolean(12)
                ? [$sku, $qty, round($this->resolvePrice($company, $sku, $qty, $at)[0] * 0.97, -3), $extra]
                : [$sku, $qty, null, $extra];
        }

        return $lines;
    }

    /**
     * Price precedence (user, 2026-10-17): manual > active price agreement > company's price type > 1C base price.
     *
     * @return array{0: float, 1: PriceSource}
     */
    private function resolvePrice(Company $company, string $sku, int|float $qty, CarbonInterface $at): array
    {
        $agreementKey = $this->activeAgreement($company, $at);
        if ($agreementKey !== null) {
            $match = collect($this->agreementItems[$agreementKey])
                ->filter(fn (array $item): bool => $item[0] === $sku && ($item[2] === null || $item[2] <= $qty))
                ->sortByDesc(fn (array $item): int => $item[2] ?? 0)
                ->first();

            if ($match !== null) {
                return [(float) $match[1], PriceSource::Agreement];
            }
        }

        $product = $this->products[$sku];
        $priceTypeId = $company->price_type_id ?? collect($this->priceTypes)->firstWhere('is_default', true)?->id;
        $typedPrice = $product->prices->firstWhere('price_type_id', $priceTypeId)?->price;

        return $typedPrice !== null
            ? [(float) $typedPrice, PriceSource::PriceType]
            : [(float) $product->base_price, PriceSource::Base];
    }

    /**
     * The company's active agreement on a date (latest valid_from wins), as a $this->priceAgreements key.
     */
    private function activeAgreement(Company $company, CarbonInterface $at): ?string
    {
        return collect($this->priceAgreements)
            ->filter(fn (PriceAgreement $agreement): bool => $agreement->company_id === $company->id
                && $agreement->status === PriceAgreementStatus::Active
                && $agreement->valid_from->lte($at)
                && ($agreement->valid_to === null || $agreement->valid_to->copy()->endOfDay()->gte($at)))
            ->sortByDesc(fn (PriceAgreement $agreement): int => $agreement->valid_from->getTimestamp())
            ->keys()
            ->first();
    }

    /**
     * Resolve a sales line's price: an explicit price is manual (unless a source is given), otherwise the precedence rules.
     *
     * @param  array{0: string, 1: int|float, 2?: int|float|null, 3?: array<string, mixed>}  $line
     * @return array{0: string, 1: int|float, 2: float, 3: array<string, mixed>}
     */
    private function salesLine(Company $company, array $line, CarbonInterface $at): array
    {
        $extra = $line[3] ?? [];

        // S15a-2: every line carries its list price (what the precedence rules give), also behind a manual price.
        [$price, $source] = $this->resolvePrice($company, $line[0], $line[1], $at);

        if (isset($line[2])) {
            return [$line[0], $line[1], (float) $line[2], $extra + ['price_source' => PriceSource::Manual, 'list_unit_price' => $price]];
        }

        return [$line[0], $line[1], $price, $extra + ['price_source' => $source, 'list_unit_price' => $price]];
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Create priced lines (with catalog snapshots) and store the document totals, all through DocumentTotals.
     * Non-billable lines (service tickets) are kept out of the totals.
     *
     * @param  list<array{0: string, 1: int|float, 2?: int|float|null, 3?: array<string, mixed>}>  $lines  [sku, qty, unit price (null = base price), extra columns]
     */
    private function addLines(Model $document, string $relation, array $lines): void
    {
        $billable = [];

        foreach (array_values($lines) as $index => $line) {
            $product = $this->products[$line[0]];
            $extra = $line[3] ?? [];
            $unitPrice = DocumentTotals::wholeSum($line[2] ?? $product->base_price);
            $vatRate = (float) ($extra['vat_rate'] ?? $product->vat_rate);
            $amounts = DocumentTotals::line($line[1], $unitPrice, $extra['discount_pct'] ?? 0, $vatRate);

            $document->{$relation}()->forceCreate(array_merge([
                'line_no' => $index + 1,
                'product_id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'unit' => $product->unit,
                'qty' => (float) $line[1],
                'unit_price' => $unitPrice,
                'vat_rate' => $vatRate,
            ], $amounts, $extra));

            if (($extra['is_billable'] ?? true) === true) {
                $billable[] = $amounts;
            }
        }

        $document->forceFill(DocumentTotals::header($billable));
        $document->timestamps = false;
        $document->save();
        $document->timestamps = true;
        $document->load($relation);
    }

    /**
     * Append status-history rows walking through $statuses 20 hours apart; the last one is the current status.
     *
     * @param  list<BackedEnum>  $statuses
     */
    private function recordHistory(Model $document, array $statuses, ?User $user, CarbonInterface $startedAt, StatusChangeSource $source = StatusChangeSource::User): void
    {
        $steps = [];
        foreach ($statuses as $step => $status) {
            $steps[] = [$status, $startedAt->copy()->addHours($step * 20), $user, $source];
        }

        $this->writeHistory($document, $steps);
    }

    /**
     * @param  list<array{0: BackedEnum, 1: CarbonInterface, 2: ?User, 3?: StatusChangeSource, 4?: ?string}>  $steps  [status, at, user, source, comment]
     */
    private function writeHistory(Model $document, array $steps): void
    {
        $from = null;

        foreach ($steps as $step) {
            [$status, $at, $user] = $step;
            $source = $step[3] ?? StatusChangeSource::User;

            $document->statusHistory()->forceCreate([
                'from_status' => $from,
                'to_status' => $status->value,
                'user_id' => $user?->id,
                'source' => $user === null && $source === StatusChangeSource::User ? StatusChangeSource::System : $source,
                'comment' => $step[4] ?? null,
                'meta' => $step[5] ?? null,
                'created_at' => $at,
            ]);
            $from = $status->value;
        }
    }

    /**
     * A working-hours moment $daysAgo days back, never in the future.
     */
    private function dayAt(int $daysAgo, ?int $hour = null): CarbonInterface
    {
        $at = now()->subDays($daysAgo)->setTime($hour ?? fake()->numberBetween(9, 17), fake()->numberBetween(0, 59));

        return $at->greaterThan(now()->subHours(3)) ? now()->subHours(fake()->numberBetween(3, 6)) : $at;
    }

    /**
     * A moment $minHours..$maxHours after $from, but never later than $ceiling (default: now).
     */
    private function later(CarbonInterface $from, int $minHours, int $maxHours, ?CarbonInterface $ceiling = null): CarbonInterface
    {
        $ceiling = ($ceiling === null || $ceiling->greaterThan(now()->subMinutes(30))) ? now()->subMinutes(30) : $ceiling;
        $at = $from->copy()->addMinutes(fake()->numberBetween($minHours * 60, $maxHours * 60));

        if ($at->greaterThan($ceiling)) {
            $at = $from->copy()->addSeconds(max(60, (int) ($from->diffInSeconds($ceiling, true) / 2)));
        }

        return $at;
    }

    /**
     * Sales contracts (user, 2026-10-21), issued in creation order like the real flow: an annual client's first order
     * of a year creates that year's contract and later orders reuse it; a per-order client gets one per order.
     * Numbers are global per year. The creation history row notes the contract; cancelled orders 1C already had note
     * the manual cancel in 1C. Most contracts are in 1C, the newest wait, one keeps failing.
     */
    private function seedSalesContracts(): void
    {
        Setting::create(['key' => ContractNumberFormat::SETTING_KEY, 'value' => ContractNumberFormat::DEFAULT, 'updated_by' => $this->admin?->id]);
        DocumentSequence::where('document_type', SalesContracts::SEQUENCE)->delete();

        $orders = Order::orderBy('created_at')->orderBy('id')->get(['id', 'company_id', 'created_by', 'created_at']);
        $companies = Company::withTrashed()->whereIn('id', $orders->pluck('company_id')->unique())->get()->keyBy('id');
        $annual = [];

        foreach ($orders as $order) {
            $company = $companies[$order->company_id];
            $date = $order->created_at->copy();
            $type = $company->contract_type ?? ContractType::PerOrder;
            $contract = $type === ContractType::Annual ? ($annual[$company->id][$date->year] ?? null) : null;
            $issued = $contract === null;

            if ($issued) {
                $seq = DocumentSequence::nextValue(SalesContracts::SEQUENCE, $date);
                $contract = SalesContract::create([
                    'company_id' => $company->id,
                    'type' => $type,
                    'year' => $date->year,
                    'seq' => $seq,
                    'number' => ContractNumberFormat::format(ContractNumberFormat::DEFAULT, $seq, $date->year),
                    'contract_date' => $date->toDateString(),
                    'created_by' => $order->created_by,
                ]);
                DB::table('sales_contracts')->where('id', $contract->id)->update(['created_at' => $date, 'updated_at' => $date]);

                if ($type === ContractType::Annual) {
                    $annual[$company->id][$date->year] = $contract;
                }
            }

            DB::table('orders')->where('id', $order->id)->update(['sales_contract_id' => $contract->id]);
            $this->mergeCreationMeta($order, ['contract' => $contract->number, 'contract_issued' => $issued]);
        }

        // 1C: everything synced except the three newest (waiting) and one that keeps failing (a sync problem).
        $contracts = SalesContract::orderByDesc('id')->get(['id', 'created_at']);
        foreach ($contracts as $index => $contract) {
            $values = match (true) {
                $index < 3 => ['sync_state' => SyncState::Pending->value, 'sync_pending_since' => $contract->created_at, 'sync_next_attempt_at' => now()],
                $index === 5 => ['sync_state' => SyncState::Failed->value, 'sync_pending_since' => $contract->created_at, 'sync_attempts' => 9, 'sync_next_attempt_at' => now()->addMinutes(40)],
                default => ['sync_state' => SyncState::Synced->value, 'synced_version' => 1, 'synced_at' => $contract->created_at->copy()->addMinutes(2), 'sync_pending_since' => null,
                    'external_1c_id' => (string) Str::uuid(), 'external_1c_number' => 'ДГ-'.str_pad((string) (900 + $contract->id), 6, '0', STR_PAD_LEFT)],
            };
            DB::table('sales_contracts')->where('id', $contract->id)->update($values);
        }

        // Cancelled orders that 1C already had: the cancellation isn't sent, staff cancel them in 1C by hand.
        foreach (Order::where('status', OrderStatus::Cancelled)->whereNotNull('external_1c_id')->get(['id', 'external_1c_number']) as $order) {
            $row = $order->statusHistory()->where('to_status', OrderStatus::Cancelled->value)->first();
            $row?->update(['meta' => [...($row->meta ?? []), 'cancel_in_1c' => true, 'external_1c_number' => $order->external_1c_number]]);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function mergeCreationMeta(Order $order, array $meta): void
    {
        $row = $order->statusHistory()->whereNull('from_status')->orderBy('created_at')->orderBy('id')->first();
        $row?->update(['meta' => [...($row->meta ?? []), ...$meta]]);
    }

    private function companyKey(Company $company): ?string
    {
        foreach ($this->companies as $key => $candidate) {
            if ($candidate->id === $company->id) {
                return $key;
            }
        }

        return null;
    }

    private function placeholderNumber(): string
    {
        return 'TMP-'.Str::ulid();
    }

    private function isStaff(User $user): bool
    {
        return isset($this->usersById[$user->id]);
    }

    private function reserve(Model $line, float $qty, ReservationStatus $status, ?CarbonInterface $at = null, ?CarbonInterface $closedAt = null): StockReservation
    {
        return StockReservation::forceCreate([
            'product_id' => $line->product_id,
            'warehouse_id' => $this->warehouse->id,
            'qty' => $qty,
            'reservable_type' => $line->getMorphClass(),
            'reservable_id' => (string) $line->getKey(),
            'status' => $status,
            'created_by' => $this->staff['operator']->id,
            'created_at' => $at ?? now(),
            'updated_at' => $closedAt ?? $at ?? now(),
        ]);
    }

    /**
     * A delivery written as DeliveryWorkflow would have left it (S10): address snapshot, completion data, F12 amounts
     * and one consumed reservation row per accepted line (linked), 1C state synced when the order is in 1C.
     *
     * @param  list<DeliveryStatus>  $statuses
     * @param  list<array{0: OrderItem, 1: float|int, 2: float|int|null}>  $lines  [order line, qty shipped, qty accepted]
     * @param  array{method?: DeliveryMethod, courier?: ?User, reason?: array{0: DeliveryShortReason, 1: ?string}, courier_instructions?: ?string, carrier_name?: ?string, tracking_no?: ?string, power_of_attorney_no?: ?string}  $options
     */
    private function delivery(Order $order, array $statuses, CarbonInterface $date, array $lines, array $options = []): Delivery
    {
        $status = end($statuses);
        $isDone = in_array($status, [DeliveryStatus::Delivered, DeliveryStatus::Partial], true);
        $method = $options['method'] ?? DeliveryMethod::Courier;
        $address = $method->needsAddress() ? $order->deliveryAddress : null;
        $contact = $order->contact;
        $completedAt = $date->copy()->addHours(3);

        $delivery = Delivery::factory()->create([
            'status' => $status,
            'order_id' => $order->id,
            'company_id' => $order->company_id,
            'manager_id' => $order->manager_id,
            'created_by' => $this->staff['operator']->id,
            'warehouse_id' => $this->warehouse->id,
            'assigned_user_id' => $method === DeliveryMethod::Pickup ? null : ($options['courier'] ?? null)?->id,
            'method' => $method,
            'address_id' => $address?->id,
            'address_text' => $method->needsAddress() ? ($address?->address ?? 'Toshkent sh., Chilonzor tumani, Bunyodkor shoh koʻchasi 12') : null,
            'address_region' => $method->needsAddress() ? $address?->region : null,
            'contact_name' => $method->needsAddress() ? ($address?->contact_name ?: $contact?->name) : null,
            'contact_phone' => $method->needsAddress() ? ($address?->contact_phone ?: $contact?->phone) : null,
            'courier_instructions' => $options['courier_instructions'] ?? null,
            'planned_at' => $date,
            'delivered_at' => $isDone ? $completedAt : null,
            'completed_by' => $isDone ? ($method === DeliveryMethod::Pickup ? $this->staff['operator'] : $this->staff['delivery'])->id : null,
            'recipient_name' => $isDone ? ($method === DeliveryMethod::Pickup ? 'Sardor Rahimov' : ($contact?->name ?? 'Dilnoza Karimova')) : null,
            'power_of_attorney_no' => $options['power_of_attorney_no'] ?? null,
            'partial_reason_code' => $status === DeliveryStatus::Partial ? ($options['reason'][0] ?? DeliveryShortReason::Other) : null,
            'partial_reason_text' => $status === DeliveryStatus::Partial ? ($options['reason'][1] ?? null) : null,
            'carrier_name' => $method === DeliveryMethod::TransportCompany ? ($options['carrier_name'] ?? null) : null,
            'tracking_no' => $options['tracking_no'] ?? null,
            'cancelled_at' => $status === DeliveryStatus::Cancelled ? $date->copy()->addHours(20) : null,
            'notes' => null,
            'sync_state' => $isDone ? (filled($order->external_1c_id) ? SyncState::Synced : SyncState::Pending) : null,
            'synced_at' => $isDone && filled($order->external_1c_id) ? $completedAt->copy()->addMinutes(2) : null,
            'external_1c_id' => $isDone && filled($order->external_1c_id) ? (string) Str::uuid() : null,
            'external_1c_number' => $isDone && filled($order->external_1c_id) ? 'РТ-'.fake()->unique()->numerify('000###') : null,
        ]);

        foreach ($lines as $index => [$orderItem, $qty, $qtyAccepted]) {
            $amounts = ['line_total' => null, 'vat_amount' => null];
            $reservationId = null;

            if ($isDone) {
                $earlier = DeliveryItem::query()->where('order_item_id', $orderItem->id)->whereNotNull('qty_accepted')->get();
                $amounts = DocumentTotals::part($orderItem->only(['line_total', 'vat_amount', 'qty', 'unit_price', 'discount_pct', 'vat_rate']), (float) $qtyAccepted,
                    $earlier->sum(fn ($row): float => (float) $row->qty_accepted), $earlier->sum(fn ($row): float => (float) $row->line_total), $earlier->sum(fn ($row): float => (float) $row->vat_amount));
                $reservationId = (float) $qtyAccepted > 0 ? $this->reserve($orderItem, (float) $qtyAccepted, ReservationStatus::Consumed, $date->copy()->subDays(2), $completedAt)->id : null;
            }

            $delivery->items()->create([
                'line_no' => $index + 1, 'order_item_id' => $orderItem->id, 'qty' => $qty, 'qty_accepted' => $qtyAccepted,
                ...$amounts, 'reservation_id' => $reservationId,
            ]);
        }

        if ($isDone) {
            $delivery->attachments()->create([
                'disk' => 'local', 'path' => "deliveries/{$delivery->id}/signed.jpg", 'original_name' => 'yuk-xati-imzolangan.jpg',
                'mime' => 'image/jpeg', 'size' => 184_220, 'kind' => AttachmentKind::SignedDeliveryNote, 'uploaded_by' => $this->staff['delivery']->id,
            ]);
        }

        $this->recordHistory($delivery, $statuses, $method === DeliveryMethod::Pickup ? $this->staff['operator'] : $this->staff['delivery'], $date->copy()->subDay());

        return $delivery;
    }

    /**
     * A sample PO walked through $statuses with the workflow's fields and history (S12): submitted, approved by the
     * admin (above the threshold) or automatically, sent, cancelled; UZS only (D1); approved ones are already in 1C.
     *
     * @param  list<PurchaseOrderStatus>  $statuses
     * @param  list<array{0: string, 1: int|float, 2: int|float, 3?: array<string, mixed>}>  $lines
     */
    private function purchaseOrder(string $supplierKey, array $statuses, array $lines, bool $approvedByAdmin = false): PurchaseOrder
    {
        $purchaser = $this->staff['purchase-manager'];
        $supplier = $this->companies[$supplierKey];
        $startedAt = now()->subDays(20);
        $at = fn (PurchaseOrderStatus $status): CarbonInterface => $startedAt->copy()->addHours(array_search($status, $statuses, true) * 20);
        $has = fn (PurchaseOrderStatus $status): bool => in_array($status, $statuses, true);
        $isApproved = $has(PurchaseOrderStatus::Approved);
        $submitted = $has(PurchaseOrderStatus::PendingApproval) || $isApproved;
        $cancelled = end($statuses) === PurchaseOrderStatus::Cancelled;
        $inOneC = $isApproved && ! $cancelled;

        $purchaseOrder = PurchaseOrder::factory()->create([
            'status' => end($statuses),
            'company_id' => $supplier->id,
            'manager_id' => $purchaser->id,
            'created_by' => $purchaser->id,
            'warehouse_id' => $this->warehouse->id,
            'expected_at' => now()->addDays(7),
            'language' => $supplier->is_foreign ? 'ru' : 'uz',
            // Review m9: created when its history starts (before it was submitted).
            'created_at' => $startedAt,
            'updated_at' => $startedAt,
            'submitted_by' => $submitted ? $purchaser->id : null,
            'submitted_at' => $submitted ? $at($has(PurchaseOrderStatus::PendingApproval) ? PurchaseOrderStatus::PendingApproval : PurchaseOrderStatus::Approved) : null,
            'approved_by' => $isApproved && $approvedByAdmin ? $this->admin?->id : null,
            'approved_at' => $isApproved ? $at(PurchaseOrderStatus::Approved) : null,
            'sent_at' => $has(PurchaseOrderStatus::Sent) ? $at(PurchaseOrderStatus::Sent) : null,
            'cancelled_at' => $cancelled ? $at(PurchaseOrderStatus::Cancelled) : null,
            'cancelled_by' => $cancelled ? $purchaser->id : null,
            'supplier_ref' => $isApproved ? fake()->numerify('ZK-####') : null,
            'currency' => 'UZS',
            'exchange_rate' => null,
            'exchange_rate_date' => null,
            'notes' => $supplier->is_foreign ? 'Import: Jebel Ali → Toshkent, bojxona rasmiylashtiruvi broker orqali.' : null,
            'external_1c_id' => $inOneC ? (string) Str::uuid() : null,
            'external_1c_number' => $inOneC ? fake()->numerify('ZP-#####') : null,
            'sync_state' => $inOneC ? SyncState::Synced : null,
            'synced_at' => $inOneC ? $at(PurchaseOrderStatus::Approved)->copy()->addMinutes(5) : null,
            'sync_version' => $isApproved ? 1 : 0,
            'synced_version' => $inOneC ? 1 : null,
        ]);

        $this->addLines($purchaseOrder, 'items', $lines);

        $from = null;

        foreach ($statuses as $status) {
            [$user, $event, $comment] = match ($status) {
                PurchaseOrderStatus::PendingApproval => [$purchaser, DocumentHistoryEvent::SubmittedForApproval, null],
                PurchaseOrderStatus::Approved => $approvedByAdmin ? [$this->admin, DocumentHistoryEvent::Approved, null] : [$purchaser, DocumentHistoryEvent::AutoApproved, null],
                PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received => [null, null, null],
                PurchaseOrderStatus::Cancelled => [$purchaser, null, 'Taʼminotchi narxni oshirdi, boshqa taʼminotchidan olamiz.'],
                default => [$purchaser, null, null],
            };

            $purchaseOrder->statusHistory()->forceCreate([
                'from_status' => $from,
                'to_status' => $status->value,
                'event' => $event,
                'user_id' => $user?->id,
                'source' => $user === null ? StatusChangeSource::System : StatusChangeSource::User,
                'comment' => $comment,
                'created_at' => $at($status),
            ]);
            $from = $status->value;
        }

        return $purchaseOrder->load('items');
    }

    /**
     * A sample receipt (S12 addendum §1): counted by the purchase manager; posted ones were submitted and approved by
     * the admin and are in 1C; $waiting = submitted, not approved yet.
     *
     * @param  list<GoodsReceiptStatus>  $statuses
     * @param  list<array{0: int, 1: int|float, 2: int|float, 3?: ?GoodsReceiptRejectReason, 4?: ?string}>  $lines  [PO line index, accepted, rejected, reason, reason text]
     */
    private function goodsReceipt(PurchaseOrder $purchaseOrder, array $statuses, CarbonInterface $receivedAt, array $lines, bool $waiting = false): GoodsReceipt
    {
        $purchaser = $this->staff['purchase-manager'];
        $cancelled = end($statuses) === GoodsReceiptStatus::Cancelled;
        // A cancelled sample receipt was approved (and sent to 1C) before an admin cancelled it.
        $isPosted = end($statuses) === GoodsReceiptStatus::Posted || $cancelled;
        $submitted = $isPosted || $waiting;
        $cancelledAt = $receivedAt->copy()->addDay();
        $submittedAt = $receivedAt->copy()->addHour();
        $approvedAt = $receivedAt->copy()->addHours(3);

        $receipt = GoodsReceipt::factory()->create([
            'status' => end($statuses),
            'purchase_order_id' => $purchaseOrder->id,
            'company_id' => $purchaseOrder->company_id,
            'manager_id' => $purchaser->id,
            'created_by' => $purchaser->id,
            'warehouse_id' => $this->warehouse->id,
            'received_by' => $purchaser->id,
            'received_at' => $receivedAt,
            'submitted_by' => $submitted ? $purchaser->id : null,
            'submitted_at' => $submitted ? $submittedAt : null,
            'approved_by' => $isPosted ? $this->admin?->id : null,
            'approved_at' => $isPosted ? $approvedAt : null,
            'external_1c_id' => $isPosted ? (string) Str::uuid() : null,
            'external_1c_number' => $isPosted ? fake()->numerify('PT-#####') : null,
            'sync_state' => $isPosted ? SyncState::Synced : null,
            'synced_at' => $isPosted ? $approvedAt->copy()->addMinutes(2) : null,
            'cancelled_by' => $cancelled ? $this->admin?->id : null,
            'cancelled_at' => $cancelled ? $cancelledAt : null,
        ]);

        foreach ($lines as $index => $line) {
            [$poLineIndex, $qtyReceived, $qtyRejected] = $line;
            $poLine = $purchaseOrder->items[$poLineIndex];
            $receipt->items()->create([
                'line_no' => $poLine->line_no, 'purchase_order_item_id' => $poLine->id, 'product_id' => $poLine->product_id,
                'qty_received' => $qtyReceived, 'qty_rejected' => $qtyRejected,
                'reject_reason_code' => $line[3] ?? null, 'reject_reason_text' => $line[4] ?? null,
                'condition' => EquipmentCondition::New,
            ]);
        }

        $receipt->load('items');
        $history = [[null, GoodsReceiptStatus::Draft, $purchaser, null, $receivedAt->copy()->subHours(2)]];

        if ($submitted) {
            $history[] = [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Draft, $purchaser, DocumentHistoryEvent::SubmittedForApproval, $submittedAt];
        }

        if ($isPosted) {
            $history[] = [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Posted, $this->admin, DocumentHistoryEvent::Approved, $approvedAt];
        }

        if ($cancelled) {
            $history[] = [GoodsReceiptStatus::Posted, GoodsReceiptStatus::Cancelled, $this->admin, null, $cancelledAt, 'Yuk xati raqami notoʻgʻri kiritilgan, qayta kiritildi.'];
        }

        foreach ($history as $step) {
            [$from, $to, $user, $event, $at] = $step;
            $receipt->statusHistory()->forceCreate([
                'from_status' => $from?->value, 'to_status' => $to->value, 'event' => $event, 'user_id' => $user?->id,
                'source' => StatusChangeSource::User, 'comment' => $step[5] ?? null, 'created_at' => $at,
            ]);
        }

        if ($isPosted) {
            $purchaseOrder->statusHistory()->forceCreate([
                'from_status' => $purchaseOrder->status->value, 'to_status' => $purchaseOrder->status->value, 'event' => DocumentHistoryEvent::ReceiptPosted,
                'user_id' => $this->admin?->id, 'source' => StatusChangeSource::User, 'meta' => ['receipt' => $receipt->number], 'created_at' => $approvedAt,
            ]);
        }

        if ($cancelled) {
            $purchaseOrder->statusHistory()->forceCreate([
                'from_status' => $purchaseOrder->status->value, 'to_status' => $purchaseOrder->status->value, 'event' => DocumentHistoryEvent::ReceiptCancelled,
                'user_id' => $this->admin?->id, 'source' => StatusChangeSource::User, 'meta' => ['receipt' => $receipt->number], 'created_at' => $cancelledAt,
            ]);
        }

        return $receipt;
    }

    /**
     * Serials on a receipt line and, once posted, its equipment rows with the supplier's warranty (G23; never the
     * product's client warranty_months, C7).
     *
     * @param  list<string>  $serials
     */
    private function registerSerials(GoodsReceipt $receipt, string $sku, array $serials, ?int $supplierWarrantyMonths = 12): void
    {
        $receiptLine = $receipt->items->firstWhere('product_id', $this->products[$sku]->id);
        $receiptLine->update(['serials' => $serials, 'supplier_warranty_months' => $supplierWarrantyMonths]);

        if (! $receipt->isPosted()) {
            return;
        }

        foreach ($serials as $serial) {
            Equipment::create([
                'product_id' => $receiptLine->product_id,
                'serial_number' => $serial,
                'serial_normalized' => Equipment::normalizeSerial($serial),
                'goods_receipt_item_id' => $receiptLine->id,
                'condition' => EquipmentCondition::New,
                'status' => EquipmentStatus::InStock,
                'origin' => EquipmentOrigin::Receipt,
                'supplier_warranty_until' => $supplierWarrantyMonths === null ? null : $receipt->received_at->copy()->addMonths($supplierWarrantyMonths),
            ]);
        }
    }

    /**
     * An approved receipt's expense with its allocation, split the way the workflow does it, already in 1C.
     *
     * @param  array<string, mixed>  $values
     */
    private function receiptExpense(GoodsReceipt $receipt, array $values): GoodsReceiptExpense
    {
        $vat = DocumentTotals::line(1, $values['amount'], 0, $values['vat_rate'])['vat_amount'];
        $expense = $receipt->expenses()->create($values + [
            'vat_amount' => $vat,
            'document_date' => $receipt->received_at->copy()->subDay(),
            'created_by' => $this->admin?->id,
            'updated_by' => $this->admin?->id,
            'external_1c_id' => (string) Str::uuid(),
            'external_1c_number' => fake()->numerify('DR-#####'),
            'sync_state' => SyncState::Synced,
            'synced_at' => $receipt->synced_at,
        ]);

        $items = $receipt->items()->with(['purchaseOrderItem', 'product'])->get();

        foreach (app(ReceiptExpenseAllocator::class)->allocate($expense, $items) as $allocation) {
            $expense->allocations()->create(collect($allocation)->except('purchase_order_item_id')->all());
        }

        return $expense;
    }

    /**
     * An approved transport company that bills freight (expense provider, S12 addendum §5).
     */
    private function carrier(): Company
    {
        return Company::query()->firstOrCreate(['tax_id' => '309112233'], [
            'legal_name' => '"IPAK YOʻLI LOGISTIKA" MChJ', 'short_name' => 'Ipak Yoʻli Logistika', 'is_client' => false, 'is_supplier' => false,
            'is_transport' => true, 'status' => CompanyStatus::Active, 'registration_status' => RegistrationStatus::Approved,
            'external_1c_id' => (string) Str::uuid(), 'phone' => '998712001122',
        ]);
    }

    private function sellUnit(Equipment $unit, DeliveryItem $deliveryItem): void
    {
        $soldAt = ($deliveryItem->delivery->delivered_at ?? now())->copy()->startOfDay();

        // As EquipmentRegister::recordSale() (S14): sale date + the product's warranty months − 1 day.
        $unit->update([
            'company_id' => $deliveryItem->delivery->company_id,
            'delivery_item_id' => $deliveryItem->id,
            'status' => EquipmentStatus::Sold,
            'sold_at' => $soldAt,
            'warranty_until' => Equipment::warrantyEnd($unit->product, $soldAt)?->toDateString(),
        ]);
        // The delivery recorded the serial (S10), so the register and the delivery line agree (QA m3).
        $deliveryItem->serials()->forceCreate([
            'product_id' => $unit->product_id, 'serial' => $unit->serial_number, 'serial_normalized' => $unit->serial_normalized, 'cycle' => 0,
        ]);
        $unit->statusHistory()->forceCreate([
            'from_status' => EquipmentStatus::InStock->value, 'to_status' => EquipmentStatus::Sold->value, 'event' => DocumentHistoryEvent::UnitSold,
            'source' => StatusChangeSource::System, 'comment' => $deliveryItem->delivery->number, 'created_at' => $soldAt,
        ]);
    }

    /**
     * @param  list<SupplierInvoiceStatus>  $statuses
     * @param  list<array{0: int, 1: int|float, 2: int|float, 3: MatchState, 4?: array<string, mixed>}>  $lines  [PO line index, qty, unit price, match state, extra]
     */
    private function supplierInvoice(PurchaseOrder $purchaseOrder, array $statuses, string $supplierNumber, SupplierInvoiceSource $source, array $lines, ?array $reviewReasons = null): SupplierInvoice
    {
        $purchaser = $this->staff['purchase-manager'];
        $isApproved = in_array(SupplierInvoiceStatus::Approved, $statuses, true);

        $invoice = SupplierInvoice::factory()->create([
            'status' => end($statuses),
            'company_id' => $purchaseOrder->company_id,
            'created_by' => $purchaser->id,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_number' => $supplierNumber,
            'supplier_date' => now()->subDays(7),
            'source' => $source,
            'submitted_by' => $purchaser->id,
            'matched_by' => in_array(SupplierInvoiceStatus::Matched, $statuses, true) ? $purchaser->id : null,
            'matched_at' => in_array(SupplierInvoiceStatus::Matched, $statuses, true) ? now()->subDays(6) : null,
            'approved_by' => $isApproved ? $this->staff['finance']->id : null,
            'approved_at' => $isApproved ? now()->subDays(5) : null,
            'due_date' => now()->addDays(10),
            'currency' => 'UZS',
            'exchange_rate' => null,
            'review_reasons' => $reviewReasons,
            'sync_state' => $isApproved ? SyncState::Synced : null,
            'external_1c_id' => $isApproved ? 'demo-sinv-'.$supplierNumber : null,
            'synced_at' => $isApproved ? now()->subDays(5) : null,
        ]);

        $this->addLines($invoice, 'items', array_map(function (array $line) use ($purchaseOrder): array {
            $poLine = $purchaseOrder->items[$line[0]];

            return [$poLine->sku, $line[1], $line[2], ($line[4] ?? []) + [
                'purchase_order_item_id' => $poLine->id,
                'match_state' => $line[3],
            ]];
        }, $lines));

        $this->recordHistory($invoice, $statuses, $purchaser, now()->subDays(7));

        // S15a-2 F6: finance's approval of a matched invoice is its own history row (event approved, at approved_at).
        if ($isApproved) {
            $invoice->statusHistory()->where('from_status', SupplierInvoiceStatus::Matched->value)->where('to_status', SupplierInvoiceStatus::Approved->value)
                ->update(['user_id' => $this->staff['finance']->id, 'event' => DocumentHistoryEvent::Approved->value, 'created_at' => $invoice->approved_at]);
        }

        return $invoice;
    }

    private function outgoingPayment(SupplierInvoice $invoice, float $amount): void
    {
        $payment = Payment::factory()->outgoing()->create([
            'status' => PaymentStatus::Confirmed,
            'company_id' => $invoice->company_id,
            'created_by' => $this->staff['finance']->id,
            'amount' => $amount,
            'unallocated_amount' => 0,
            'currency' => 'UZS',
            'paid_at' => now()->subDays(4),
            // Matched on import by our SINV number in the purpose (S13 review §7).
            'purpose' => "Hisob-faktura № {$invoice->supplier_number} boʻyicha toʻlov ({$invoice->number})",
            'auto_matched_at' => now()->subDays(4),
            'sync_state' => SyncState::Synced,
        ]);
        $payment->supplierInvoices()->attach($invoice->id, ['amount' => $amount, 'source' => 'auto']);
        $invoice->forceFill(['paid_total' => $amount])->save();
        $this->recordHistory($payment, [PaymentStatus::Pending, PaymentStatus::Confirmed], $this->staff['finance'], now()->subDays(4));
    }

    /**
     * A 1C payment (from 1C only, S11) with its allocations (auto = matched on import, manual = by finance). Each
     * allocation raises the invoice's paid_total and moves it to partially_paid / paid with a history row, as the
     * allocation service will (Part B); the rest stays unallocated (credit).
     *
     * @param  list<PaymentStatus>  $statuses
     * @param  list<array{0: ClientInvoice, 1: float, 2: AllocationSource}>  $allocations
     */
    private function incomingPayment(Company $company, array $statuses, array $allocations, ?float $amount = null, PaymentMethod $method = PaymentMethod::Bank, ?CarbonInterface $at = null): Payment
    {
        $at ??= now()->subDays(3);
        $finance = $this->staff['finance'];
        $amount ??= array_sum(array_column($allocations, 1));
        $confirmed = end($statuses) === PaymentStatus::Confirmed;

        $payment = Payment::factory()->create([
            'status' => end($statuses),
            'direction' => PaymentDirection::Incoming,
            'method' => $method,
            'company_id' => $company->id,
            'manager_id' => $company->manager_id,
            'created_by' => null,
            'amount' => $amount,
            'unallocated_amount' => $amount - array_sum(array_column($allocations, 1)),
            'paid_at' => $at,
            'document_date' => $at->toDateString(),
            'purpose' => collect($allocations)->map(fn (array $allocation): string => 'Hisob '.$allocation[0]->number)->implode(', ') ?: 'Oldindan toʻlov',
            'auto_matched_at' => $confirmed ? $at->copy()->addMinutes(30) : null,
            'sync_state' => SyncState::Synced,
            'external_1c_id' => (string) Str::uuid(),
            'external_1c_number' => 'ПП-'.fake()->unique()->numerify('000###'),
        ]);
        $this->recordHistory($payment, $statuses, null, $at, StatusChangeSource::OneC);

        foreach ($allocations as [$invoice, $allocated, $source]) {
            $isAuto = $source === AllocationSource::Auto;
            $payment->allocations()->forceCreate([
                'allocatable_type' => $invoice->getMorphClass(),
                'allocatable_id' => $invoice->id,
                'amount' => $allocated,
                'source' => $source,
                'created_by' => $isAuto ? null : $finance->id,
                'created_at' => $at->copy()->addMinutes($isAuto ? 30 : 90),
                'updated_at' => $at->copy()->addMinutes($isAuto ? 30 : 90),
            ]);

            $paidTotal = (float) $invoice->paid_total + $allocated;
            $status = $paidTotal >= (float) $invoice->total ? ClientInvoiceStatus::Paid : ClientInvoiceStatus::PartiallyPaid;
            $invoice->statusHistory()->forceCreate([
                'from_status' => $invoice->status->value,
                'to_status' => $status->value,
                'user_id' => $isAuto ? null : $finance->id,
                'source' => $isAuto ? StatusChangeSource::OneC : StatusChangeSource::User,
                'meta' => ['payment' => $payment->number, 'amount' => $allocated],
                'created_at' => $at->copy()->addMinutes($isAuto ? 30 : 90),
            ]);
            $invoice->forceFill(['paid_total' => $paidTotal, 'status' => $status])->save();
        }

        return $payment;
    }
}
