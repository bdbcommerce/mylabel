<?php

namespace App\Enums;

use App\Services\OneC\ContractSync;
use App\Services\OneC\DeliverySync;
use App\Services\OneC\GoodsReceiptSync;
use App\Services\OneC\Handlers;
use App\Services\OneC\InvoiceSync;
use App\Services\OneC\OfferSync;
use App\Services\OneC\OneCClient;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\OneC\RefundSync;
use App\Services\OneC\ServicePartsSync;
use App\Services\OneC\SupplierInvoiceSync;

/**
 * One line of the 1C sync page: a data type, its direction, its endpoint in config/one_c.php, the handler that
 * runs it and its schedule. The schedule lives here (code), not in settings (user, 2026-10-19).
 */
enum OneCSyncType: string
{
    case PriceTypes = 'price_types';
    case Warehouses = 'warehouses';
    case Products = 'products';
    case Prices = 'prices';
    case Stock = 'stock';
    case Companies = 'companies';
    case CompanyCreate = 'company_create';
    case Orders = 'orders';
    case Offers = 'offers';
    case SalesContracts = 'sales_contracts';
    case Deliveries = 'deliveries';
    case ClientInvoices = 'client_invoices';
    case Refunds = 'refunds';
    case PurchaseOrders = 'purchase_orders';
    case GoodsReceipts = 'goods_receipts';
    case SupplierInvoices = 'supplier_invoices';
    case ServiceParts = 'service_parts';
    case Payments = 'payments';

    public function label(): string
    {
        return __("crm.sync.types.{$this->value}.label");
    }

    public function hint(): string
    {
        return __("crm.sync.types.{$this->value}.hint");
    }

    public function direction(): IntegrationDirection
    {
        return match ($this) {
            self::CompanyCreate, self::Orders, self::Offers, self::SalesContracts, self::Deliveries, self::ClientInvoices, self::Refunds, self::PurchaseOrders, self::GoodsReceipts, self::SupplierInvoices, self::ServiceParts => IntegrationDirection::Outbound,
            default => IntegrationDirection::Inbound,
        };
    }

    /**
     * The integration_logs.operation of a run of this type.
     */
    public function operation(): string
    {
        return "sync.{$this->value}";
    }

    /**
     * Whether a scheduled run has anything to do. Offers: only while an unsynced offer is due, so an idle minute
     * writes no log row.
     */
    public function hasWork(): bool
    {
        return match ($this) {
            self::Offers => OfferSync::hasDue(),
            self::SalesContracts => ContractSync::hasDue(),
            self::Deliveries => DeliverySync::hasDue(),
            self::ClientInvoices => InvoiceSync::hasDue(),
            self::Refunds => RefundSync::hasDue(),
            self::PurchaseOrders => PurchaseOrderSync::hasDue(),
            self::GoodsReceipts => GoodsReceiptSync::hasDue(),
            self::SupplierInvoices => SupplierInvoiceSync::hasDue(),
            self::ServiceParts => ServicePartsSync::hasDue(),
            default => true,
        };
    }

    /**
     * The integration_logs.operation whose latest row the sync page shows: each offer push is logged on its own
     * ("offers.push"); every other type shows its last run.
     */
    public function displayOperation(): string
    {
        return match ($this) {
            self::Offers => 'offers.push',
            self::SalesContracts => 'sales_contracts.push',
            self::Deliveries => 'deliveries.push',
            self::ClientInvoices => 'client_invoices.push',
            self::Refunds => 'refunds.push',
            self::PurchaseOrders => 'purchase_orders.push',
            self::GoodsReceipts => 'goods_receipts.push',
            self::SupplierInvoices => 'supplier_invoices.push',
            self::ServiceParts => 'service_parts.push',
            default => $this->operation(),
        };
    }

    /**
     * The endpoint definition from config/one_c.php.
     *
     * @return array<string, mixed>
     */
    public function endpoint(): array
    {
        return (array) config("one_c.endpoints.{$this->value}", []);
    }

    /**
     * Whether the connection (.env) and this type's endpoint (method + path) are both filled in.
     */
    public function isConfigured(): bool
    {
        $endpoint = $this->endpoint();

        return OneCClient::isConfigured() && filled($endpoint['method'] ?? null) && filled($endpoint['path'] ?? null);
    }

    /**
     * @return class-string<Handlers\SyncHandler>
     */
    public function handler(): string
    {
        return match ($this) {
            self::PriceTypes => Handlers\PriceTypesImporter::class,
            self::Warehouses => Handlers\WarehousesImporter::class,
            self::Products => Handlers\ProductsImporter::class,
            self::Prices => Handlers\PricesImporter::class,
            self::Stock => Handlers\StockImporter::class,
            self::Companies => Handlers\CompaniesImporter::class,
            self::CompanyCreate => Handlers\CompanyCreatePusher::class,
            self::Orders => Handlers\OrdersPusher::class,
            self::Offers => Handlers\OffersPusher::class,
            self::SalesContracts => Handlers\SalesContractsPusher::class,
            self::Deliveries => Handlers\DeliveriesPusher::class,
            self::ClientInvoices => Handlers\ClientInvoicesPusher::class,
            self::Refunds => Handlers\RefundsPusher::class,
            self::PurchaseOrders => Handlers\PurchaseOrdersPusher::class,
            self::GoodsReceipts => Handlers\GoodsReceiptsPusher::class,
            self::SupplierInvoices => Handlers\SupplierInvoicesPusher::class,
            self::ServiceParts => Handlers\ServicePartsPusher::class,
            self::Payments => Handlers\PaymentsImporter::class,
        };
    }

    /**
     * Cron expression of the scheduled run (routes/console.php), or null when it only runs on demand / per record.
     * Reference data daily, stock every 15 min, prices hourly, products/companies/payments every 30 min,
     * outbound documents every 5 min (picks up what failed or changed since its last push), offers every minute but only
     * while an unsynced offer's back-off has passed (hasWork()); contracts, shipments (deliveries), client invoices, refunds and
     * purchase orders (S12) supplier invoices (S13) and service parts (S14) the same way.
     */
    public function schedule(): ?string
    {
        return match ($this) {
            self::PriceTypes => '10 6 * * *',
            self::Warehouses => '15 6 * * *',
            self::Products, self::Companies, self::Payments => '*/30 * * * *',
            self::Prices => '5 * * * *',
            self::Stock => '*/15 * * * *',
            self::Orders => '*/5 * * * *',
            self::Offers, self::SalesContracts, self::Deliveries, self::ClientInvoices, self::Refunds, self::PurchaseOrders, self::GoodsReceipts, self::SupplierInvoices, self::ServiceParts => '* * * * *',
            self::CompanyCreate => null,
        };
    }
}
