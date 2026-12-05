<?php

use App\Http\Controllers\Crm\DeliveryDocumentController;
use App\Http\Controllers\Crm\DeliveryPhotoController;
use App\Http\Controllers\Crm\DevRoleSwitchController;
use App\Http\Controllers\Crm\InvestmentFileController;
use App\Http\Controllers\Crm\InvoiceDocumentController;
use App\Http\Controllers\Crm\KpiExportController;
use App\Http\Controllers\Crm\LogoutController;
use App\Http\Controllers\Crm\OfferDocumentController;
use App\Http\Controllers\Crm\OrderDocumentController;
use App\Http\Controllers\Crm\PurchaseOrderDocumentController;
use App\Http\Controllers\Crm\ServiceTicketDocumentController;
use App\Http\Controllers\Crm\SupplierInvoiceFileController;
use App\Http\Controllers\Crm\TelegramFileController;
use App\Http\Controllers\Crm\TenderFileController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\PublicOfferController;
use App\Http\Controllers\Shop\SearchSuggestController;
use App\Http\Middleware\BlockOfferEnumeration;
use App\Http\Middleware\FlattenShopQuery;
use App\Http\Middleware\NoIndexHeader;
use App\Http\Middleware\PublicOfferHeaders;
use App\Livewire\Crm\Auth\Login;
use App\Livewire\Crm\Categories\Form as CategoryForm;
use App\Livewire\Crm\Categories\Index as CategoriesIndex;
use App\Livewire\Crm\Clients\Create as ClientCreate;
use App\Livewire\Crm\Clients\Index as ClientsIndex;
use App\Livewire\Crm\Clients\Show as ClientCard;
use App\Livewire\Crm\Dashboard;
use App\Livewire\Crm\Deliveries\Complete as DeliveryComplete;
use App\Livewire\Crm\Deliveries\Form as DeliveryForm;
use App\Livewire\Crm\Deliveries\Index as DeliveriesIndex;
use App\Livewire\Crm\Deliveries\Show as DeliveryShow;
use App\Livewire\Crm\EDocuments\Index as EDocumentsIndex;
use App\Livewire\Crm\EDocuments\Show as EDocumentShow;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Livewire\Crm\Investments\CarryItems as InvestmentCarryItems;
use App\Livewire\Crm\Investments\Index as InvestmentsIndex;
use App\Livewire\Crm\Investments\Payouts as InvestmentPayouts;
use App\Livewire\Crm\Investments\Settlement as InvestmentSettlementPage;
use App\Livewire\Crm\Investments\Show as InvestmentShow;
use App\Livewire\Crm\Invoices\Index as InvoicesIndex;
use App\Livewire\Crm\Invoices\Show as InvoiceShow;
use App\Livewire\Crm\Kpi\Close as KpiClose;
use App\Livewire\Crm\Kpi\Export as KpiExportPage;
use App\Livewire\Crm\Kpi\Mine as KpiMine;
use App\Livewire\Crm\Kpi\Person as KpiPerson;
use App\Livewire\Crm\Kpi\Plans as KpiPlans;
use App\Livewire\Crm\Kpi\Team as KpiTeam;
use App\Livewire\Crm\Leads\Index as LeadsIndex;
use App\Livewire\Crm\Leads\Show as LeadShow;
use App\Livewire\Crm\Offers\Create as OfferCreate;
use App\Livewire\Crm\Offers\Form as OfferForm;
use App\Livewire\Crm\Offers\Index as OffersIndex;
use App\Livewire\Crm\Offers\Show as OffersShow;
use App\Livewire\Crm\Orders\Create as OrderCreate;
use App\Livewire\Crm\Orders\Form as OrderForm;
use App\Livewire\Crm\Orders\Index as OrdersIndex;
use App\Livewire\Crm\Orders\Reduce as OrderReduce;
use App\Livewire\Crm\Orders\Show as OrdersShow;
use App\Livewire\Crm\Payments\Index as PaymentsIndex;
use App\Livewire\Crm\Payments\Show as PaymentShow;
use App\Livewire\Crm\PriceAgreements\Index as PriceAgreementsIndex;
use App\Livewire\Crm\PriceAgreements\Show as PriceAgreementShow;
use App\Livewire\Crm\Products\Form as ProductForm;
use App\Livewire\Crm\Products\Images as ProductImages;
use App\Livewire\Crm\Products\Index as ProductsIndex;
use App\Livewire\Crm\Products\SaasPricing as ProductSaasPricing;
use App\Livewire\Crm\Profile;
use App\Livewire\Crm\Purchasing\GoodsReceipts\Index as GoodsReceiptsIndex;
use App\Livewire\Crm\Purchasing\GoodsReceipts\Show as GoodsReceiptShow;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Create as PurchaseOrderCreate;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Form as PurchaseOrderForm;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Index as PurchaseOrdersIndex;
use App\Livewire\Crm\Purchasing\PurchaseOrders\Show as PurchaseOrderShow;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Dictionary as SupplierInvoiceDictionary;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Index as SupplierInvoicesIndex;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Show as SupplierInvoiceShow;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Unmatched as SupplierInvoiceUnmatched;
use App\Livewire\Crm\Refunds\Index as RefundsIndex;
use App\Livewire\Crm\Refunds\Show as RefundShow;
use App\Livewire\Crm\Registrations\Index as RegistrationsIndex;
use App\Livewire\Crm\SectionIndex;
use App\Livewire\Crm\Service\Equipment\Index as EquipmentIndex;
use App\Livewire\Crm\Service\Equipment\Show as EquipmentShow;
use App\Livewire\Crm\Service\PartsWanted as ServicePartsWanted;
use App\Livewire\Crm\Service\Tickets\Create as ServiceTicketCreate;
use App\Livewire\Crm\Service\Tickets\Index as ServiceTicketsIndex;
use App\Livewire\Crm\Service\Tickets\Show as ServiceTicketShow;
use App\Livewire\Crm\Settings\CompanyDetails as SettingsCompanyDetails;
use App\Livewire\Crm\Settings\Contracts as SettingsContracts;
use App\Livewire\Crm\Settings\Drawings as SettingsDrawings;
use App\Livewire\Crm\Settings\OfferTemplateEditor as SettingsOfferTemplateEditor;
use App\Livewire\Crm\Settings\OfferTemplates as SettingsOfferTemplates;
use App\Livewire\Crm\Settings\Purchasing as SettingsPurchasing;
use App\Livewire\Crm\Settings\Service as SettingsService;
use App\Livewire\Crm\Settings\Stock as SettingsStock;
use App\Livewire\Crm\Tasks\Index as TasksIndex;
use App\Livewire\Crm\Telegram\Index as TelegramIndex;
use App\Livewire\Crm\Telegram\Show as TelegramShow;
use App\Livewire\Crm\Tenders\Form as TenderForm;
use App\Livewire\Crm\Tenders\Index as TendersIndex;
use App\Livewire\Crm\Tenders\Show as TenderShow;
use App\Livewire\Crm\Users\Index as UsersIndex;
use App\Livewire\Crm\Users\Show as UsersShow;
use App\Livewire\Crm\Website\Appearance as WebsiteAppearance;
use App\Livewire\Crm\Website\Banners\Form as WebsiteBannerForm;
use App\Livewire\Crm\Website\Banners\Index as WebsiteBannersIndex;
use App\Livewire\Crm\Website\Pages\Form as WebsitePageForm;
use App\Livewire\Crm\Website\Pages\Index as WebsitePagesIndex;
use App\Livewire\Crm\Website\Posts\Form as WebsitePostForm;
use App\Livewire\Crm\Website\Posts\Index as WebsitePostsIndex;
use App\Livewire\Shop\Brand as ShopBrand;
use App\Livewire\Shop\Category as ShopCategory;
use App\Livewire\Shop\Compare as ShopCompare;
use App\Livewire\Shop\CustomLabelPage as ShopCustomLabel;
use App\Livewire\Shop\Finder as ShopFinder;
use App\Livewire\Shop\Home as ShopHome;
use App\Livewire\Shop\InfoPage as ShopInfoPage;
use App\Livewire\Shop\PostList as ShopPostList;
use App\Livewire\Shop\PostPage as ShopPostPage;
use App\Livewire\Shop\Product as ShopProduct;
use App\Livewire\Shop\Quote as ShopQuote;
use App\Livewire\Shop\RequestDetails as ShopRequestDetails;
use App\Livewire\Shop\RequestSent as ShopRequestSent;
use App\Livewire\Shop\Search as ShopSearch;
use App\Livewire\Shop\ServicePage as ShopService;
use App\Models\Page;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Public storefront (/, App\Livewire\Shop\*): no login. Its own layout and asset bundle (layouts.shop, shop.css,
 * shop.js), separate from /crm. Language: the URL (user, 2026-10-30): uz at /, ru at /ru/…, en at /en/…. Each route
 * below is registered once per language as "{locale}.shop.*"; route('shop.*') gives the current language's URL
 * (App\Services\Shop\ShopLocale).
 */
ShopLocale::routes(function () {
    Route::livewire('/', ShopHome::class)->name('shop.home');
    Route::livewire('catalog/{category:slug}', ShopCategory::class)->name('shop.category');
    Route::livewire('product/{product:slug}', ShopProduct::class)->name('shop.product');
    // Brand page (S11c): every listed product of one brand, a link staff can share.
    Route::livewire('brand/{brand:slug}', ShopBrand::class)->name('shop.brand');

    /** Search: the results page (noindex) and the header's suggestions (JSON). */
    Route::livewire('search', ShopSearch::class)->name('shop.search');
    // Suggestions start no session (no cookie for anonymous typing) and carry noindex on every response, 429 included.
    // JSON, never redirected: a list-shaped ?q[] just gives no items.
    Route::get('search/suggest', SearchSuggestController::class)
        ->middleware([NoIndexHeader::class, 'throttle:shop-search'])
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, FlattenShopQuery::class])
        ->name('shop.search.suggest');

    /** Consumables finder: by printer model (?model=), labels and ribbons by size; every state is in the URL. */
    Route::livewire('find', ShopFinder::class)->defaults('mode', ShopFinder::MODE_MODEL)->name('shop.find');
    Route::livewire('find/labels', ShopFinder::class)->defaults('mode', ShopFinder::MODE_LABELS)->name('shop.find.labels');
    Route::livewire('find/ribbons', ShopFinder::class)->defaults('mode', ShopFinder::MODE_RIBBONS)->name('shop.find.ribbons');

    /** Compare (?ids=1,2,3; up to 4 products of one category; noindex). */
    Route::livewire('compare', ShopCompare::class)->name('shop.compare');

    /**
     * Quote List → Request details → Sent (S4): the visitor's list (server session, QuoteList), the form that turns it
     * into a numbered draft offer (QuoteRequest) and the confirmation with the real number. Never indexed.
     */
    Route::livewire('quote', ShopQuote::class)->middleware(NoIndexHeader::class)->name('shop.quote');
    Route::livewire('quote/request', ShopRequestDetails::class)->middleware(NoIndexHeader::class)->name('shop.quote.request');
    Route::livewire('quote/sent', ShopRequestSent::class)->middleware(NoIndexHeader::class)->name('shop.quote.sent');

    /** Lead forms (S5): the service center with the repair request, custom label printing with the label widget. */
    Route::livewire('service', ShopService::class)->name('shop.service');
    Route::livewire('custom', ShopCustomLabel::class)->name('shop.custom');

    /**
     * Website content (S6 pass 2, CRM → Website): news + articles and client cases (lists and posts; a post exists
     * in a language only when it is complete there) and the 5 fixed pages (published + complete, else 404).
     */
    Route::livewire('news', ShopPostList::class)->defaults('segment', 'news')->name('shop.news');
    Route::livewire('news/{slug}', ShopPostPage::class)->defaults('segment', 'news')->where('slug', '[a-z0-9-]+')->name('shop.news.show');
    Route::livewire('cases', ShopPostList::class)->defaults('segment', 'cases')->name('shop.cases');
    Route::livewire('cases/{slug}', ShopPostPage::class)->defaults('segment', 'cases')->where('slug', '[a-z0-9-]+')->name('shop.cases.show');
    Route::livewire('{page}', ShopInfoPage::class)->whereIn('page', Page::KEYS)->name('shop.page');
});

/**
 * The offer's customer link: /offer/{OFFER-NUMBER}-{16-char code}. No login; only the code is checked
 * (PublicOfferController). Short own session (PublicOfferSession), no-index/no-store/no-frame headers on every
 * response (429s included), rate limits per IP (and per code for accepting), and an IP collecting 20 not-found
 * responses in an hour is blocked from /offer/* for the rest of that hour (BlockOfferEnumeration).
 */
Route::prefix('offer')->middleware([PublicOfferHeaders::class, BlockOfferEnumeration::class])->group(function () {
    Route::get('{link}', [PublicOfferController::class, 'show'])->middleware('throttle:offer-view')->where('link', '[^/]+')->name('offers.public');
    Route::get('{link}/pdf', [PublicOfferController::class, 'pdf'])->middleware('throttle:offer-pdf')->where('link', '[^/]+')->name('offers.public.pdf');
    Route::post('{link}/accept', [PublicOfferController::class, 'accept'])->middleware('throttle:offer-accept')->where('link', '[^/]+')->name('offers.public.accept');
});

/**
 * Telegram Mini App shell (placeholder until the designed Mini App replaces it). The page itself is public; all data
 * comes from /api/mini-app/*, which verifies Telegram's signed initData on every request.
 */
Route::view('mini-app', 'mini-app.placeholder')->name('mini-app');

Route::get('locale/{locale}', LocaleController::class)
    ->whereIn('locale', config('crm.locales'))
    ->name('locale');

Route::prefix('crm')->name('crm.')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::livewire('login', Login::class)->name('login');
    });

    Route::post('logout', LogoutController::class)->middleware('auth')->name('logout');

    /**
     * Staff only: customers and suppliers are users too, but their roles
     * never carry crm.access.
     */
    Route::middleware(['auth', 'can:crm.access'])->group(function () {
        Route::post('dev/role/{role}', DevRoleSwitchController::class)
            ->whereIn('role', config('crm.staff_roles'))
            ->name('dev.role');

        Route::livewire('/', Dashboard::class)->name('dashboard');
        Route::livewire('profile', Profile::class)->name('profile');

        Route::livewire('users', UsersIndex::class)
            ->middleware('can:users.manage')
            ->name('users');

        Route::livewire('users/{user}', UsersShow::class)
            ->middleware('can:users.manage')
            ->name('users.show');

        /**
         * Which offers a user sees is the Offer::visibleTo() scope, checked in
         * each component through OfferPolicy (out of scope = 404).
         */
        Route::livewire('offers', OffersIndex::class)
            ->middleware('can:offers.view')
            ->name('offers');

        Route::livewire('offers/create', OfferCreate::class)
            ->middleware('can:offers.manage')
            ->name('offers.create');

        Route::livewire('offers/{offer}', OffersShow::class)
            ->middleware('can:offers.view')
            ->name('offers.show');

        Route::get('offers/{offer}/print', [OfferDocumentController::class, 'print'])
            ->middleware('can:offers.view')
            ->name('offers.print');

        Route::get('offers/{offer}/pdf', [OfferDocumentController::class, 'pdf'])
            ->middleware('can:offers.view')
            ->name('offers.pdf');

        Route::livewire('offers/{offer}/edit', OfferForm::class)
            ->middleware('can:offers.manage')
            ->name('offers.edit');

        /**
         * Orders (user, 2026-10-21): which orders a user sees is Order::visibleTo(), checked in each component and
         * controller through OrderPolicy (out of scope = 404). A new order's page is its editor (orders.edit).
         */
        Route::livewire('orders', OrdersIndex::class)
            ->middleware('can:orders.view')
            ->name('orders');

        Route::livewire('orders/create', OrderCreate::class)
            ->middleware('can:orders.manage')
            ->name('orders.create');

        Route::livewire('orders/{order}', OrdersShow::class)
            ->middleware('can:orders.view')
            ->name('orders.show');

        Route::get('orders/{order}/print', [OrderDocumentController::class, 'print'])
            ->middleware('can:orders.view')
            ->name('orders.print');

        Route::get('orders/{order}/pdf', [OrderDocumentController::class, 'pdf'])
            ->middleware('can:orders.view')
            ->name('orders.pdf');

        Route::livewire('orders/{order}/edit', OrderForm::class)
            ->middleware('can:orders.manage')
            ->name('orders.edit');

        /**
         * Customers and suppliers (S8, user 2026-11-05): one list component in two modes; everyone with the view
         * permission sees every row. New company: customers.manage or suppliers.manage (purchase managers create
         * suppliers). The card opens with customers.view or suppliers.view (CompanyPolicy::view, archived included);
         * every action re-checks CompanyPolicy in the component and in App\Services\Companies\CompanyManager.
         */
        Route::livewire('customers', ClientsIndex::class)
            ->middleware('can:customers.view')
            ->defaults('mode', 'customers')
            ->name('customers');

        Route::livewire('suppliers', ClientsIndex::class)
            ->middleware('can:suppliers.view')
            ->defaults('mode', 'suppliers')
            ->name('suppliers');

        /**
         * Price agreements (S8): everyone with price-agreements.view sees all; drafts are made from the client card
         * ("New agreement", price-agreements.manage in the client's edit scope); activation is price-agreements.activate.
         */
        Route::livewire('price-agreements', PriceAgreementsIndex::class)
            ->middleware('can:price-agreements.view')
            ->name('price-agreements');

        Route::livewire('price-agreements/{agreement}', PriceAgreementShow::class)
            ->middleware('can:price-agreements.view')
            ->name('price-agreements.show');

        Route::livewire('clients/create', ClientCreate::class)
            ->middleware('can:create,App\Models\Company')
            ->name('clients.create');

        Route::livewire('clients/{company}', ClientCard::class)
            ->middleware('can:viewAny,App\Models\Company')
            ->whereNumber('company')
            ->withTrashed()
            ->name('clients.show');

        /**
         * Categories (Storefront Phase 2a, user 2026-10-29): the tree with categories.view; adding, editing, ordering
         * and deleting with categories.manage (admin only).
         */
        Route::livewire('categories', CategoriesIndex::class)
            ->middleware('can:categories.view')
            ->name('categories');

        Route::livewire('categories/create', CategoryForm::class)
            ->middleware('can:categories.manage')
            ->name('categories.create');

        Route::livewire('categories/{category}/edit', CategoryForm::class)
            ->middleware('can:categories.manage')
            ->whereNumber('category')
            ->name('categories.edit');

        /**
         * Products (S7, user 2026-11-04): the list and a product's page with products.view (read-only); editing, bulk
         * edit and photos need products.manage, re-checked in every action. Only CRM-owned columns are ever written.
         */
        Route::livewire('products', ProductsIndex::class)
            ->middleware('can:products.view')
            ->name('products');

        Route::livewire('products/{product}', ProductForm::class)
            ->middleware('can:products.view')
            ->whereNumber('product')
            ->name('products.show');

        /**
         * Product photos (2026-10-29; until a full product page exists): products.manage. products/photos picks the
         * product (linked from the products list), products/{product}/images manages its photos.
         */
        Route::livewire('products/photos', ProductImages::class)
            ->middleware('can:products.manage')
            ->name('products.photos');

        Route::livewire('products/{product}/images', ProductImages::class)
            ->middleware('can:products.manage')
            ->whereNumber('product')
            ->name('products.images');

        /**
         * SaaS calculator rates (S3, user 2026-10-31): admin only through the existing admin-only gate (no new
         * permission), re-checked in the component; products outside the SaaS category tree are a 404.
         */
        Route::livewire('products/{product}/saas-pricing', ProductSaasPricing::class)
            ->middleware('can:admin-only')
            ->whereNumber('product')
            ->name('products.saas-pricing');

        /**
         * Telegram Mini App registrations (user, 2026-10-21): admin and sales-manager review them
         * (registrations.view to see, registrations.approve to approve/reject, checked in the component and service).
         */
        Route::livewire('registrations', RegistrationsIndex::class)
            ->middleware('can:registrations.view')
            ->name('registrations');

        /**
         * Lead page (2026-10-23): Lead::visibleTo() decides (admin all, sales manager own + unassigned; else 404).
         */
        Route::livewire('leads', LeadsIndex::class)
            ->middleware('can:leads.view')
            ->name('leads');

        Route::livewire('leads/{lead}', LeadShow::class)
            ->middleware('can:leads.view')
            ->whereNumber('lead')
            ->name('leads.show');

        /**
         * Tenders (S15 Part B): admin and sales managers (Tender::visibleTo(); out of scope or without tenders.view = 404,
         * TenderPolicy). Creating / editing needs tenders.manage (403 for a viewer without it).
         */
        Route::livewire('tenders', TendersIndex::class)->name('tenders');
        Route::livewire('tenders/create', TenderForm::class)->name('tenders.create');
        Route::livewire('tenders/{tender}', TenderShow::class)->whereNumber('tender')->name('tenders.show');
        Route::livewire('tenders/{tender}/edit', TenderForm::class)->whereNumber('tender')->name('tenders.edit');

        /**
         * Tasks (S15 Part B): every staff role; the list shows the viewer's own (assignee or author, admin all), ?task=
         * opens the detail sheet (404 for anyone else).
         */
        Route::livewire('tasks', TasksIndex::class)->middleware('can:tasks.view')->name('tasks');

        /**
         * Employee KPI (S15a Part B, spec §1–§2): My KPI for every staff role (kpi.view); Team, drill-down and Plans for
         * admin + finance; Month close and Export for kpi.close. Each component re-checks its rule (403).
         */
        Route::middleware('can:kpi.view')->group(function () {
            Route::livewire('kpi', KpiMine::class)->name('kpi');
            Route::livewire('kpi/team', KpiTeam::class)->name('kpi.team');
            Route::livewire('kpi/team/unassigned', KpiPerson::class)->name('kpi.unassigned');
            Route::livewire('kpi/team/{user}', KpiPerson::class)->whereNumber('user')->name('kpi.person');
            Route::livewire('kpi/plans', KpiPlans::class)->name('kpi.plans');
            Route::livewire('kpi/close', KpiClose::class)->name('kpi.close');
            Route::livewire('kpi/export', KpiExportPage::class)->name('kpi.export');
            Route::get('kpi/export/{month}/{file}', KpiExportController::class)
                ->where('month', '\d{4}-(0[1-9]|1[0-2])')->whereIn('file', ['summary', 'entries'])->name('kpi.export.download');
        });

        /**
         * Telegram conversations, read-only (user, 2026-10-21): main account (Business) and assistant bot chats.
         */
        Route::livewire('telegram', TelegramIndex::class)
            ->middleware('can:telegram-conversations.view')
            ->name('telegram');

        Route::livewire('telegram/conversations/{conversation}', TelegramShow::class)
            ->middleware('can:telegram-conversations.view')
            ->name('telegram.show');

        /**
         * Deliveries (S10): deliveries.view opens the list (staff layout with deliveries.manage, else the courier
         * layout) and the pages; DeliveryPolicy decides each record (courier scope, out of scope = 404) and action.
         * New deliveries start from an order. Reduce / Close remaining of an accepted order: OrderPolicy::reduceLines.
         */
        Route::livewire('deliveries', DeliveriesIndex::class)
            ->middleware('can:deliveries.view')
            ->name('deliveries');

        Route::livewire('orders/{order}/deliveries/create', DeliveryForm::class)
            ->middleware('can:deliveries.manage')
            ->name('deliveries.create');

        Route::livewire('orders/{order}/reduce', OrderReduce::class)
            ->middleware('can:orders.manage')
            ->name('orders.reduce');

        Route::livewire('deliveries/{delivery}', DeliveryShow::class)
            ->middleware('can:deliveries.view')
            ->name('deliveries.show');

        Route::livewire('deliveries/{delivery}/edit', DeliveryForm::class)
            ->middleware('can:deliveries.manage')
            ->name('deliveries.edit');

        Route::livewire('deliveries/{delivery}/complete', DeliveryComplete::class)
            ->middleware('can:deliveries.view')
            ->name('deliveries.complete');

        Route::get('deliveries/{delivery}/print', [DeliveryDocumentController::class, 'print'])
            ->middleware('can:deliveries.view')
            ->name('deliveries.print');

        Route::get('deliveries/{delivery}/pdf', [DeliveryDocumentController::class, 'pdf'])
            ->middleware('can:deliveries.view')
            ->name('deliveries.pdf');

        /**
         * Purchasing (S12): purchase orders (purchase-orders.view; money and the supplier PDF only for D2 roles via
         * PurchaseOrderPolicy::viewMoney) and goods receipts (goods-receipts.view). A draft PO opens its editor for
         * purchase-orders.manage; a receipt has one page for every state (counting, approval with expenses, posted).
         */
        Route::livewire('purchase-orders', PurchaseOrdersIndex::class)->middleware('can:purchase-orders.view')->name('purchase-orders');
        Route::livewire('purchase-orders/create', PurchaseOrderCreate::class)->middleware('can:purchase-orders.manage')->name('purchase-orders.create');
        Route::livewire('purchase-orders/{purchaseOrder}', PurchaseOrderShow::class)->middleware('can:purchase-orders.view')->name('purchase-orders.show');
        Route::livewire('purchase-orders/{purchaseOrder}/edit', PurchaseOrderForm::class)->middleware('can:purchase-orders.manage')->name('purchase-orders.edit');
        Route::get('purchase-orders/{purchaseOrder}/print', [PurchaseOrderDocumentController::class, 'print'])->middleware('can:purchase-orders.view')->name('purchase-orders.print');
        Route::get('purchase-orders/{purchaseOrder}/pdf', [PurchaseOrderDocumentController::class, 'pdf'])->middleware('can:purchase-orders.view')->name('purchase-orders.pdf');
        Route::livewire('goods-receipts', GoodsReceiptsIndex::class)->middleware('can:goods-receipts.view')->name('goods-receipts');
        Route::livewire('goods-receipts/{receipt}', GoodsReceiptShow::class)->middleware('can:goods-receipts.view')->name('goods-receipts.show');
        Route::get('goods-receipts/{receipt}/print', [PurchaseOrderDocumentController::class, 'receivingSheet'])->middleware('can:goods-receipts.view')->name('goods-receipts.print');

        /**
         * Service (S14 Part B): tickets (service-tickets.view, own clients' for sales managers; ServiceTicketPolicy
         * 404s out of scope), the intake receipt / handover slip (?pdf=1 downloads), slip photos, the equipment
         * register (equipment.view; edits equipment.manage) and the parts list for service (C19). The list and the
         * ticket page have no route middleware: without service-tickets.view they answer 404 (spec §1 matrix).
         */
        Route::livewire('service-tickets', ServiceTicketsIndex::class)->name('service-tickets');
        Route::livewire('service-tickets/create', ServiceTicketCreate::class)->middleware('can:service-tickets.view')->name('service-tickets.create');
        Route::livewire('service-tickets/{ticket}', ServiceTicketShow::class)->name('service-tickets.show');
        Route::get('service-tickets/{ticket}/receipt', [ServiceTicketDocumentController::class, 'receipt'])->middleware('can:service-tickets.view')->name('service-tickets.receipt');
        Route::get('service-tickets/{ticket}/handover', [ServiceTicketDocumentController::class, 'handover'])->middleware('can:service-tickets.view')->name('service-tickets.handover');
        Route::get('service-tickets/{ticket}/photos/{attachment}', [ServiceTicketDocumentController::class, 'photo'])->middleware('can:service-tickets.view')->whereNumber('attachment')->name('service-tickets.photos.show');
        Route::livewire('equipment', EquipmentIndex::class)->middleware('can:equipment.view')->name('equipment');
        Route::livewire('equipment/{equipment}', EquipmentShow::class)->middleware('can:equipment.view')->whereNumber('equipment')->name('equipment.show');
        Route::livewire('service-parts', ServicePartsWanted::class)->middleware('can:service-parts.view')->name('service-parts');

        /**
         * Supplier invoices (S13 Part C): no route middleware on purpose, the components answer 404 by
         * SupplierInvoicePolicy (spec §1). Unmatched items + dictionary: SupplierProductAliasPolicy (403). The
         * invoice file is fetched from the intake group on demand (status first, then the stream; never kept).
         */
        Route::livewire('supplier-invoices', SupplierInvoicesIndex::class)->name('supplier-invoices');
        Route::livewire('supplier-invoices/unmatched', SupplierInvoiceUnmatched::class)->name('supplier-invoices.unmatched');
        Route::livewire('supplier-invoices/dictionary', SupplierInvoiceDictionary::class)->name('supplier-invoices.dictionary');
        Route::livewire('supplier-invoices/{invoice}', SupplierInvoiceShow::class)->whereUlid('invoice')->name('supplier-invoices.show');
        Route::get('supplier-invoices/{invoice}/files/{file}/status', [SupplierInvoiceFileController::class, 'status'])
            ->whereUlid('invoice')->whereNumber('file')->middleware('throttle:telegram-file')->name('supplier-invoices.files.status');
        Route::get('supplier-invoices/{invoice}/files/{file}', SupplierInvoiceFileController::class)
            ->whereUlid('invoice')->whereNumber('file')->middleware('throttle:telegram-file')->name('supplier-invoices.files.show');

        /**
         * A signed delivery-note photo (S10 F32), private disk; DeliveryPolicy::viewPhoto decides (uploading courier,
         * deliveries.manage).
         */
        Route::get('deliveries/{delivery}/photos/{attachment}', DeliveryPhotoController::class)
            ->middleware('can:deliveries.view')
            ->whereNumber('attachment')
            ->name('deliveries.photos.show');

        /**
         * S12b files (agreement scan, settlement source, write-off document), private disk; the document's policy
         * decides (404 without investments.view).
         */
        Route::get('investments/files/{attachment}', InvestmentFileController::class)
            ->whereNumber('attachment')
            ->name('investments.files.show');

        /**
         * S15 tender documents, private disk, always a download; the tender's view policy decides (404 out of scope or
         * without tenders.view).
         */
        Route::get('tenders/{tender}/files/{attachment}', TenderFileController::class)
            ->whereNumber(['tender', 'attachment'])
            ->name('tenders.files.show');

        /**
         * Client invoices (S11 Part A): client-invoices.view opens them; which ones is ClientInvoice::visibleTo()
         * (sales managers through the order scope; out of scope = 404, ClientInvoicePolicy). Creating, editing a
         * draft, issuing, deleting and cancelling need client-invoices.manage, checked in InvoiceWorkflow. Print / PDF
         * from issue on (no draft PDF).
         */
        Route::livewire('invoices', InvoicesIndex::class)
            ->middleware('can:client-invoices.view')
            ->name('invoices');

        Route::livewire('invoices/{invoice}', InvoiceShow::class)
            ->middleware('can:client-invoices.view')
            ->name('invoices.show');

        Route::get('invoices/{invoice}/print', [InvoiceDocumentController::class, 'print'])
            ->middleware('can:client-invoices.view')
            ->name('invoices.print');

        Route::get('invoices/{invoice}/pdf', [InvoiceDocumentController::class, 'pdf'])
            ->middleware('can:client-invoices.view')
            ->name('invoices.pdf');

        /**
         * Payments and refunds (S11 Part B): admin and finance only. Payments come from 1C (no create route);
         * allocating needs payments.manage, refunds are created from credit (Moliya tab, payment page) with
         * refunds.manage, all re-checked in App\Services\Payments.
         */
        Route::livewire('payments', PaymentsIndex::class)->middleware('can:payments.view')->name('payments');
        Route::livewire('payments/{payment}', PaymentShow::class)->middleware('can:payments.view')->name('payments.show');
        Route::livewire('refunds', RefundsIndex::class)->middleware('can:refunds.view')->name('refunds');
        Route::livewire('refunds/{refund}', RefundShow::class)->middleware('can:refunds.view')->name('refunds.show');

        /**
         * E-documents (S13b, read only): admin and finance (e-documents.view). Linking / unlinking by hand needs
         * e-documents.manage, re-checked in App\Services\EDocuments\EDocumentLinks.
         */
        Route::livewire('e-documents', EDocumentsIndex::class)->middleware('can:e-documents.view')->name('e-documents');
        Route::livewire('e-documents/{eDocument}', EDocumentShow::class)->middleware('can:e-documents.view')->name('e-documents.show');

        /**
         * Investments (S12b Part C, spec §3): admin and finance (investments.view). No route middleware on purpose:
         * every component answers 404 to anyone else (spec §1: never confirm a record exists). Every command is
         * re-checked by the S12b services and policies.
         */
        Route::livewire('investments', InvestmentsIndex::class)->name('investments');
        Route::livewire('investments/carry-items', InvestmentCarryItems::class)->name('investments.carry-items');
        Route::livewire('investments/payouts', InvestmentPayouts::class)->name('investments.payouts');
        Route::livewire('investments/{agreement}', InvestmentShow::class)->whereUlid('agreement')->name('investments.show');
        Route::livewire('investments/{agreement}/settlements/{settlement}', InvestmentSettlementPage::class)
            ->whereUlid('agreement')->whereNumber('settlement')->name('investments.settlements.show');

        /**
         * A stored Telegram message's file, fetched from Telegram on demand and streamed (never kept).
         */
        Route::get('telegram/messages/{message}/file', TelegramFileController::class)
            ->middleware(['can:telegram-conversations.view', 'throttle:telegram-file'])
            ->name('telegram.files.show');

        Route::get('telegram/messages/{message}/file/status', [TelegramFileController::class, 'status'])
            ->middleware(['can:telegram-conversations.view', 'throttle:telegram-file'])
            ->name('telegram.files.status');

        /**
         * Settings (settings.manage): company details and offer templates. crm.settings is the nav entry.
         */
        Route::middleware('can:settings.manage')->group(function () {
            Route::livewire('settings', SettingsCompanyDetails::class)->name('settings');
            Route::livewire('settings/offer-templates', SettingsOfferTemplates::class)->name('settings.offer-templates');
            Route::livewire('settings/offer-templates/create', SettingsOfferTemplateEditor::class)->name('settings.offer-templates.create');
            Route::livewire('settings/offer-templates/{template}/edit', SettingsOfferTemplateEditor::class)->name('settings.offer-templates.edit');
            Route::livewire('settings/contracts', SettingsContracts::class)->name('settings.contracts');
            Route::livewire('settings/drawings', SettingsDrawings::class)->name('settings.drawings');
            Route::livewire('settings/purchasing', SettingsPurchasing::class)->name('settings.purchasing');
            Route::livewire('settings/service', SettingsService::class)->name('settings.service');
            Route::livewire('settings/stock', SettingsStock::class)->name('settings.stock');
        });

        /**
         * Website (S6, user 2026-11-04): home slider, posts, fixed pages, shop theme. website.view opens every screen
         * (forms read-only); creating needs website.manage here, and every action re-checks it in the component.
         */
        Route::prefix('website')->name('website.')->middleware('can:website.view')->group(function () {
            Route::livewire('banners', WebsiteBannersIndex::class)->name('banners');
            Route::livewire('banners/create', WebsiteBannerForm::class)->middleware('can:website.manage')->name('banners.create');
            Route::livewire('banners/{banner}/edit', WebsiteBannerForm::class)->whereNumber('banner')->name('banners.edit');

            Route::livewire('posts', WebsitePostsIndex::class)->name('posts');
            Route::livewire('posts/create', WebsitePostForm::class)->middleware('can:website.manage')->name('posts.create');
            Route::livewire('posts/{post}/edit', WebsitePostForm::class)->whereNumber('post')->name('posts.edit');

            Route::livewire('pages', WebsitePagesIndex::class)->name('pages');
            Route::livewire('pages/{page:key}/edit', WebsitePageForm::class)->whereIn('page', Page::KEYS)->name('pages.edit');

            Route::livewire('appearance', WebsiteAppearance::class)->name('appearance');
        });

        /**
         * Integrations → 1C sync: viewing needs integrations.view; "Sync now" is admin-only inside the component.
         */
        Route::livewire('sync-1c', OneCSync::class)
            ->middleware('can:integrations.view')
            ->name('sync-1c');

        /**
         * Placeholder list pages for sections whose model isn't built yet.
         * Swap each one for its own component as the model lands.
         */
        foreach (config('crm.sections') as $section => $definition) {
            if (! isset($definition['columns']) || ($definition['soon'] ?? false)) {
                continue;
            }

            Route::livewire($section, SectionIndex::class)
                ->middleware("can:{$definition['ability']}")
                ->defaults('section', $section)
                ->name($section);
        }
    });
});
