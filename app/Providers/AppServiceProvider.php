<?php

namespace App\Providers;

use App\Enums\ProductStatus;
use App\Http\Controllers\PublicOfferController;
use App\Http\Middleware\SetShopLocale;
use App\Models;
use App\Models\User;
use App\Services\Documents\OfferPublicLink;
use App\Services\Pricing\PriceResolver;
use App\Services\Products\Drawings\ResvgRasterizer;
use App\Services\Products\Drawings\SvgRasterizer;
use App\Services\ServiceTickets\PartsWanted;
use App\Services\Shop\Catalog;
use App\Services\Shop\ConsumablesFinder;
use App\Services\Shop\ProductSpecs;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\ShopSearch;
use App\Services\Shop\Storefront;
use App\Services\Stir\NotConfiguredStirLookup;
use App\Services\Stir\StirLookup;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /**
         * One resolver per request / queued job, so its agreement and price caches are shared by every caller
         * (Form search, re-pricing, SalesLineBuilder) instead of being reloaded per app() call.
         */
        $this->app->scoped(PriceResolver::class);

        /**
         * The storefront shell's data (theme, catalog menu, contacts), shared by the layout and its components.
         */
        $this->app->scoped(Storefront::class);

        /**
         * Storefront catalog query and spec formatting: per-request memos (shop price type, warehouse, attributes per
         * category) shared by a page and its product cards.
         */
        $this->app->scoped(Catalog::class);
        $this->app->scoped(ProductSpecs::class);
        $this->app->scoped(ShopSearch::class);
        $this->app->scoped(ConsumablesFinder::class);

        /**
         * STIR lookup for the Mini App registration: the external API is still to come (STIR_LOOKUP_DRIVER). Add its
         * implementation as a match arm here once the user provides it.
         */
        $this->app->bind(StirLookup::class, fn (): StirLookup => match (config('services.stir.driver')) {
            default => new NotConfiguredStirLookup,
        });

        /**
         * SVG → PNG for the auto-drawn product images (S11b): the resvg CLI; tests bind FakeSvgRasterizer.
         */
        $this->app->bind(SvgRasterizer::class, fn (): SvgRasterizer => ResvgRasterizer::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /**
         * Livewire's temporary upload limit (default 12 MB) must admit the largest file any screen takes: tender
         * documents are ≤ 20 MB (S15, config crm.tenders.files.max_kb). Each screen still validates its own size.
         */
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.max(12288, (int) config('crm.tenders.files.max_kb', 20480))]]);

        /**
         * Polymorphic *_type columns (document_status_history, attachments,
         * tasks, stock_reservations, payment_allocations, Spatie roles,
         * Sanctum tokens) store these stable aliases instead of PHP class
         * names, so renaming a model never needs a data rewrite. Enforced:
         * an unmapped model used in a morph relation throws.
         */
        Relation::enforceMorphMap([
            'user' => User::class,
            'company' => Models\Company::class,
            'company_address' => Models\CompanyAddress::class,
            'company_bank_account' => Models\CompanyBankAccount::class,
            'company_user' => Models\CompanyUser::class,
            'price_type' => Models\PriceType::class,
            'brand' => Models\Brand::class,
            'category' => Models\Category::class,
            'product' => Models\Product::class,
            'product_compatibility' => Models\ProductCompatibility::class,
            'product_price' => Models\ProductPrice::class,
            'product_attribute' => Models\ProductAttribute::class,
            'category_product_attribute' => Models\CategoryProductAttribute::class,
            'product_attribute_value' => Models\ProductAttributeValue::class,
            'label_printer_spec' => Models\LabelPrinterSpec::class,
            'label_spec' => Models\LabelSpec::class,
            'ribbon_spec' => Models\RibbonSpec::class,
            'receipt_roll_spec' => Models\ReceiptRollSpec::class,
            'product_image' => Models\ProductImage::class,
            'banner' => Models\Banner::class,
            'post' => Models\Post::class,
            'post_translation' => Models\PostTranslation::class,
            'page' => Models\Page::class,
            'page_translation' => Models\PageTranslation::class,
            'warehouse' => Models\Warehouse::class,
            'stock_balance' => Models\StockBalance::class,
            'stock_reservation' => Models\StockReservation::class,
            'lead' => Models\Lead::class,
            'tender' => Models\Tender::class,
            'price_agreement' => Models\PriceAgreement::class,
            'price_agreement_item' => Models\PriceAgreementItem::class,
            'offer' => Models\Offer::class,
            'offer_item' => Models\OfferItem::class,
            'offer_template' => Models\OfferTemplate::class,
            'order' => Models\Order::class,
            'order_item' => Models\OrderItem::class,
            'sales_contract' => Models\SalesContract::class,
            'delivery' => Models\Delivery::class,
            'delivery_item' => Models\DeliveryItem::class,
            'delivery_item_serial' => Models\DeliveryItemSerial::class,
            'purchase_order' => Models\PurchaseOrder::class,
            'purchase_order_item' => Models\PurchaseOrderItem::class,
            'goods_receipt' => Models\GoodsReceipt::class,
            'goods_receipt_item' => Models\GoodsReceiptItem::class,
            'goods_receipt_expense' => Models\GoodsReceiptExpense::class,
            'goods_receipt_expense_allocation' => Models\GoodsReceiptExpenseAllocation::class,
            'equipment' => Models\Equipment::class,
            'service_ticket' => Models\ServiceTicket::class,
            'service_ticket_item' => Models\ServiceTicketItem::class,
            'client_invoice' => Models\ClientInvoice::class,
            'client_invoice_item' => Models\ClientInvoiceItem::class,
            'supplier_invoice' => Models\SupplierInvoice::class,
            'supplier_invoice_item' => Models\SupplierInvoiceItem::class,
            'supplier_invoice_file' => Models\SupplierInvoiceFile::class,
            'supplier_product_alias' => Models\SupplierProductAlias::class,
            'payment' => Models\Payment::class,
            'payment_allocation' => Models\PaymentAllocation::class,
            'refund' => Models\Refund::class,
            'e_document' => Models\EDocument::class,
            'investment_agreement' => Models\InvestmentAgreement::class,
            'investment_contribution' => Models\InvestmentContribution::class,
            'investment_settlement' => Models\InvestmentSettlement::class,
            'investment_settlement_line' => Models\InvestmentSettlementLine::class,
            'investment_carry_item' => Models\InvestmentCarryItem::class,
            'investment_carry_writeoff' => Models\InvestmentCarryWriteoff::class,
            'investment_payout' => Models\InvestmentPayout::class,
            'document_status_history' => Models\DocumentStatusHistory::class,
            'document_sequence' => Models\DocumentSequence::class,
            'attachment' => Models\Attachment::class,
            'task' => Models\Task::class,
            'integration_log' => Models\IntegrationLog::class,
            'sync_cursor' => Models\SyncCursor::class,
            'setting' => Models\Setting::class,
            'company_registration' => Models\CompanyRegistration::class,
            'telegram_business_connection' => Models\TelegramBusinessConnection::class,
            'telegram_account' => Models\TelegramAccount::class,
            'telegram_conversation' => Models\TelegramConversation::class,
            'telegram_message' => Models\TelegramMessage::class,
            'telegram_conversation_read' => Models\TelegramConversationRead::class,
            'kpi_source' => Models\KpiSource::class,
            'kpi_entry' => Models\KpiEntry::class,
            'kpi_month' => Models\KpiMonth::class,
            'kpi_plan' => Models\KpiPlan::class,
            'kpi_plan_change' => Models\KpiPlanChange::class,
            'kpi_export_log' => Models\KpiExportLog::class,
        ]);

        /**
         * CRM sections that have no permission in RolePermissionSeeder yet
         * (see config/crm.php) fail closed to admins until one is agreed.
         */
        Gate::define('admin-only', fn (User $user): bool => $user->hasRole('admin'));

        /**
         * S14 "Servis uchun qismlar" (C19): the page for purchase-orders.manage or service-tickets.view; the sidebar
         * item only for those who act on it (purchase managers, technical service, admin).
         */
        Gate::define('service-parts.view', fn (User $user): bool => PartsWanted::canView($user));
        Gate::define('service-parts.nav', fn (User $user): bool => $user->can('purchase-orders.manage') || $user->can('service-tickets.assign'));

        /**
         * The storefront's cached Katalog menu is rebuilt after a category or brand change (product counts follow
         * on the cache lifetime instead, so a 1C product sync doesn't clear it once per row).
         */
        foreach ([Models\Category::class, Models\Brand::class] as $menuModel) {
            $menuModel::saved(fn () => Storefront::forgetCatalogMenu());
            $menuModel::deleted(fn () => Storefront::forgetCatalogMenu());
        }

        /**
         * A CRM change that moves a product in or out of the menu's counts (status, category, brand; an active product
         * created, deleted or restored) rebuilds it too. The 1C sync writes none of these columns on update and creates
         * new SKUs as drafts, so it still doesn't clear the cache once per row.
         */
        Models\Product::created(fn (Models\Product $product) => $product->status === ProductStatus::Active ? Storefront::forgetCatalogMenu() : null);
        Models\Product::updated(fn (Models\Product $product) => $product->wasChanged(['status', 'category_id', 'brand_id']) ? Storefront::forgetCatalogMenu() : null);
        Models\Product::deleted(fn (Models\Product $product) => $product->status === ProductStatus::Active ? Storefront::forgetCatalogMenu() : null);
        Models\Product::restored(fn (Models\Product $product) => $product->status === ProductStatus::Active ? Storefront::forgetCatalogMenu() : null);

        $this->configureCustomerLinkRateLimits();
        $this->configureTelegramRateLimits();
        $this->configureShop();

        /**
         * Every App::setLocale() (SetLocale middleware on page loads and
         * Livewire updates, the Telegram bot handler) fires LocaleUpdated.
         * Carbon's own listener runs first; this one then swaps in the
         * date-specific locale, e.g. Latin `uz_Latn` for `uz`.
         */
        $this->applyDateLocale($this->app->getLocale());
        Event::listen(LocaleUpdated::class, fn (LocaleUpdated $event) => $this->applyDateLocale($event->locale));
    }

    /**
     * Offer customer link (addendum A4.3): views and PDFs per IP (link-preview bots are not counted), accepting
     * per IP and per link code.
     */
    private function configureCustomerLinkRateLimits(): void
    {
        RateLimiter::for('offer-view', fn (Request $request) => PublicOfferController::isPreviewBot($request->userAgent())
            ? Limit::none()
            : Limit::perMinute(30)->by($request->ip()));

        RateLimiter::for('offer-pdf', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('offer-accept', fn (Request $request) => [
            Limit::perMinutes(10, 5)->by('ip:'.$request->ip()),
            Limit::perMinutes(10, 5)->by('code:'.(OfferPublicLink::codeFrom((string) $request->route('link')) ?? 'malformed')),
        ]);
    }

    /**
     * Per-language shop URLs (ShopLocale): route('shop.*') builds the current language's URL (the routes themselves
     * are named "{locale}.shop.*"), and a Livewire update keeps the language of the page it came from. Search
     * suggestions are rate limited per IP.
     */
    private function configureShop(): void
    {
        URL::resolveMissingNamedRoutesUsing(fn (string $name, mixed $parameters, bool $absolute): ?string => ShopLocale::resolve($name, $parameters, $absolute));

        Livewire::addPersistentMiddleware([SetShopLocale::class]);

        RateLimiter::for('shop-search', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
    }

    /**
     * Mini App API: per verified Telegram user (VerifyTelegramInitData runs first), else per IP. Form submits and STIR
     * lookups are tighter. Staff file downloads from Telegram: per staff user.
     */
    private function configureTelegramRateLimits(): void
    {
        $telegramKey = fn (Request $request): string => 'tg:'.($request->attributes->get('telegram_user')['id'] ?? 'ip:'.$request->ip());

        RateLimiter::for('mini-app', fn (Request $request) => Limit::perMinute(60)->by($telegramKey($request)));
        RateLimiter::for('mini-app-submit', fn (Request $request) => Limit::perMinutes(10, 5)->by($telegramKey($request)));
        RateLimiter::for('mini-app-stir', fn (Request $request) => Limit::perMinute(20)->by($telegramKey($request)));
        RateLimiter::for('telegram-file', fn (Request $request) => Limit::perMinute(30)->by('user:'.($request->user()?->id ?? $request->ip())));
    }

    private function applyDateLocale(string $appLocale): void
    {
        $dateLocale = config("crm.date_locales.{$appLocale}");

        if ($dateLocale === null) {
            return;
        }

        Carbon::setLocale($dateLocale);
        CarbonImmutable::setLocale($dateLocale);
        Date::setLocale($dateLocale);
    }
}
