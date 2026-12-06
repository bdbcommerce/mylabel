<?php

namespace App\Models;

use App\Enums\AttributeType;
use App\Enums\DrawingStatus;
use App\Enums\ImageSource;
use App\Enums\ProductBadge;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Services\Products\ProductImages;
use App\Services\Search\SearchTerm;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;

/**
 * Catalog item. 1C owns sku/name/unit/prices/barcode (incl. EAN)/dimensions; the CRM owns taxonomy, SEO, status and
 * country_of_origin. Stock lives in stock_balances. Catalog specs are CRM-owned rows in their own tables, which the
 * 1C sync never touches: spec values (product_attribute_values), the typed label printer / label / ribbon specs,
 * and the compatibility list (product_compatibility).
 */
#[Fillable([
    'external_1c_id', 'sku', 'name', 'unit', 'base_price', 'compare_at_price', 'vat_rate', 'supplier_ref',
    'barcode', 'weight', 'length', 'width', 'height', 'slug', 'category_id', 'brand_id', 'kind',
    'is_serialized', 'warranty_months', 'min_order_qty', 'pack_qty', 'country_of_origin', 'status', 'badge', 'description',
    'seo_title', 'seo_description', 'seo_keywords', 'translations', 'canonical_url', 'og_image', 'robots_meta', 'structured_data',
    'saas_pricing', 'saas_from_price', 'draw_images_off', 'drawing_status', 'drawing_hash', 'drawing_error',
    'drawing_updated_at', 'source_system', 'synced_at', 'class_code', 'package_code', 'acc_code', 'acc_name', 'short_name',
    'main_supplier_external_id', 'main_supplier_id', 'missing_since', 'status_before_missing',
])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Columns 1C owns. The inbound product sync upserts by `external_1c_id`
     * (falling back to `sku`) and may update only these columns plus
     * SYNC_BOOKKEEPING_COLUMNS. CRM screens treat them as read-only.
     *
     * @var list<string>
     */
    public const ONE_C_OWNED_COLUMNS = [
        'external_1c_id', 'sku', 'name', 'unit', 'base_price', 'compare_at_price', 'vat_rate', 'supplier_ref',
        'barcode', 'weight', 'length', 'width', 'height',
        // S16 (crm/item): classifier, package and accountant codes, short name, the main supplier (raw 1C id + the
        // company it resolves to).
        'class_code', 'package_code', 'acc_code', 'acc_name', 'short_name', 'main_supplier_external_id', 'main_supplier_id',
    ];

    /**
     * Columns the CRM owns. The 1C sync never writes them on update; on the
     * first insert of a new SKU it only seeds `slug` (from the name) and the
     * column defaults.
     *
     * @var list<string>
     */
    public const CRM_OWNED_COLUMNS = [
        'slug', 'category_id', 'brand_id', 'kind', 'is_serialized', 'warranty_months', 'min_order_qty', 'pack_qty',
        'country_of_origin', 'status', 'badge', 'description', 'seo_title', 'seo_description', 'seo_keywords', 'translations',
        'canonical_url', 'og_image', 'robots_meta', 'structured_data', 'saas_pricing', 'saas_from_price',
        'draw_images_off', ...self::DRAWING_STATE_COLUMNS,
    ];

    /**
     * The auto-drawn images' state (S11b, CRM-owned bookkeeping): written only by App\Services\Products\Drawings\ProductDrawings
     * and the DrawProductImages job, never by the CRM form or the 1C sync.
     *
     * @var list<string>
     */
    public const DRAWING_STATE_COLUMNS = ['drawing_status', 'drawing_hash', 'drawing_error', 'drawing_updated_at'];

    /**
     * Written by the sync alongside ONE_C_OWNED_COLUMNS.
     *
     * @var list<string>
     */
    public const SYNC_BOOKKEEPING_COLUMNS = ['source_system', 'synced_at', 'missing_since', 'status_before_missing'];

    /**
     * Texts kept per language (S7, user 2026-11-04): uz in the column itself, ru/en in `translations`; a language
     * without its own text shows the uz one. description is sanitized HTML (App\Services\Website\RichText).
     *
     * @var list<string>
     */
    public const TRANSLATABLE_TEXTS = ['description', 'seo_title', 'seo_description', 'seo_keywords'];

    /**
     * The uz texts a product needs before it can be active (shown in the shop). A developer choice, see
     * ProductEditor::publishProblems().
     *
     * @var list<string>
     */
    public const PUBLISH_REQUIRED_TEXTS = ['seo_title'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'weight' => 'decimal:3',
            'length' => 'decimal:2',
            'width' => 'decimal:2',
            'height' => 'decimal:2',
            'is_serialized' => 'boolean',
            'min_order_qty' => 'decimal:3',
            'pack_qty' => 'decimal:3',
            'structured_data' => 'array',
            'translations' => 'array',
            'saas_pricing' => 'array',
            'saas_from_price' => 'integer',
            'draw_images_off' => 'boolean',
            'drawing_status' => DrawingStatus::class,
            'drawing_updated_at' => 'datetime',
            'synced_at' => 'datetime',
            'missing_since' => 'datetime',
            'kind' => ProductKind::class,
            'status' => ProductStatus::class,
            'badge' => ProductBadge::class,
        ];
    }

    /**
     * A product deleted for good takes its photo files with it (the rows go by the FK cascade; soft deletes keep both).
     */
    protected static function booted(): void
    {
        static::forceDeleted(fn (Product $product) => ProductImages::deleteProductDirectory($product->id));
    }

    /**
     * Whether new sales lines may use this product: active and not deleted. A line already holding a
     * product that isn't (archived, back to draft, soft-deleted) keeps its quoted price and is flagged.
     */
    public function isQuotable(): bool
    {
        return $this->status === ProductStatus::Active && ! $this->trashed();
    }

    /**
     * Why a line's product can no longer be quoted, for the flag shown on the line: 'deleted' (soft-deleted,
     * or gone entirely when $product is null), 'archived' (not active), or null when it still can be.
     */
    public static function unavailableReason(?self $product): ?string
    {
        return match (true) {
            $product === null, $product->trashed() => 'deleted',
            ! $product->isQuotable() => 'archived',
            default => null,
        };
    }

    /**
     * A per-language text (TRANSLATABLE_TEXTS) in $locale (default: the current one): its own value, else the uz one
     * when $fallback. Null when there is none.
     */
    public function text(string $field, ?string $locale = null, bool $fallback = true): ?string
    {
        if (! in_array($field, self::TRANSLATABLE_TEXTS, true)) {
            throw new InvalidArgumentException("[{$field}] is not a translatable product text.");
        }

        $locale ??= app()->getLocale();
        $default = (string) config('crm.default_locale');
        $own = $locale === $default ? $this->getAttribute($field) : ($this->translations[$locale][$field] ?? null);

        if (filled($own)) {
            return (string) $own;
        }

        return $fallback && $locale !== $default && filled($this->getAttribute($field)) ? (string) $this->getAttribute($field) : null;
    }

    /**
     * Set every per-language text: locale => field => value. uz goes to the columns, the others to `translations`
     * (blank values are dropped, so a language without a text falls back to uz).
     *
     * @param  array<string, array<string, string|null>>  $texts
     */
    public function fillTexts(array $texts): void
    {
        $default = (string) config('crm.default_locale');
        $translations = [];

        foreach (config('crm.locales') as $locale) {
            foreach (self::TRANSLATABLE_TEXTS as $field) {
                $value = trim((string) ($texts[$locale][$field] ?? ''));

                if ($locale === $default) {
                    $this->setAttribute($field, $value !== '' ? $value : null);
                } elseif ($value !== '') {
                    $translations[$locale][$field] = $value;
                }
            }
        }

        $this->translations = $translations !== [] ? $translations : null;
    }

    /**
     * How complete a language's texts are, for the UZ / RU / EN chips: uz is complete with every text filled; ru/en are
     * complete when they have their own version of every text the uz side has, missing when they have none.
     *
     * @return 'complete'|'partial'|'missing'
     */
    public function textState(string $locale): string
    {
        $default = (string) config('crm.default_locale');
        $expected = $locale === $default
            ? self::TRANSLATABLE_TEXTS
            : array_values(array_filter(self::TRANSLATABLE_TEXTS, fn (string $field): bool => filled($this->getAttribute($field))));
        $own = array_values(array_filter($expected, fn (string $field): bool => $this->text($field, $locale, false) !== null));

        return match (true) {
            $own === [] => $expected === [] && $locale !== $default ? 'complete' : 'missing',
            count($own) === count($expected) => 'complete',
            default => 'partial',
        };
    }

    /**
     * The products list search for one spelling of the term (name, SKU, barcode), shared with the top-bar search (S9)
     * so both always match the same products. Callers OR it over SearchTerm::variants().
     *
     * @param  Builder<Product>  $query
     */
    public function scopeListSearch(Builder $query, string $term): void
    {
        $query->where(function (Builder $query) use ($term): void {
            SearchTerm::like($query, 'name', $term);
            SearchTerm::like($query, 'sku', $term, or: true);
            SearchTerm::like($query, 'barcode', $term, or: true);
        });
    }

    /**
     * Products where ru or en lacks its own version of a text the uz side has.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeMissingTranslation(Builder $query): void
    {
        $default = (string) config('crm.default_locale');

        $query->where(function (Builder $query) use ($default): void {
            foreach (config('crm.locales') as $locale) {
                if ($locale === $default) {
                    continue;
                }

                foreach (self::TRANSLATABLE_TEXTS as $field) {
                    $query->orWhere(fn (Builder $query) => $query
                        ->whereNotNull($field)->where($field, '!=', '')
                        ->whereNull("translations->{$locale}->{$field}"));
                }
            }
        });
    }

    /**
     * The translated name of a unit code (pcs, pack, ...); an unknown code is shown as is.
     */
    public static function unitLabel(?string $unit): string
    {
        if ($unit === null || $unit === '') {
            return '';
        }

        return trans()->has("crm.units.{$unit}") ? __("crm.units.{$unit}") : $unit;
    }

    /**
     * The main supplier 1C names for the product (S16, display only; null until its company is imported).
     *
     * @return BelongsTo<Company, $this>
     */
    public function mainSupplier(): BelongsTo
    {
        // Archived companies included: the product card says "archived" instead of "not matched" (S16 QA).
        return $this->belongsTo(Company::class, 'main_supplier_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return HasMany<ProductPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    /**
     * @return HasMany<StockBalance, $this>
     */
    public function stockBalances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /**
     * @return HasMany<StockReservation, $this>
     */
    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    /**
     * Generic spec values (filters, product page). Multiselect attributes have one row per value.
     *
     * @return HasMany<ProductAttributeValue, $this>
     */
    public function specValues(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class);
    }

    /**
     * Every image, main first, then uploaded photos in their order, then the auto drawings (front, side, "3D") (S11b;
     * CRM-owned, public disk).
     *
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)
            ->orderByDesc('is_main')
            ->orderByRaw("case when source = '".ImageSource::Upload->value."' then 0 else 1 end")
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Photos staff uploaded, in their order.
     *
     * @return HasMany<ProductImage, $this>
     */
    public function uploadedImages(): HasMany
    {
        return $this->hasMany(ProductImage::class)->where('source', ImageSource::Upload->value)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The auto-drawn images (front, side, "3D").
     *
     * @return HasMany<ProductImage, $this>
     */
    public function autoImages(): HasMany
    {
        return $this->hasMany(ProductImage::class)->where('source', ImageSource::Auto->value)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasOne<LabelPrinterSpec, $this>
     */
    public function labelPrinterSpec(): HasOne
    {
        return $this->hasOne(LabelPrinterSpec::class);
    }

    /**
     * @return HasOne<LabelSpec, $this>
     */
    public function labelSpec(): HasOne
    {
        return $this->hasOne(LabelSpec::class);
    }

    /**
     * @return HasOne<RibbonSpec, $this>
     */
    public function ribbonSpec(): HasOne
    {
        return $this->hasOne(RibbonSpec::class);
    }

    /**
     * @return HasOne<ReceiptRollSpec, $this>
     */
    public function receiptRollSpec(): HasOne
    {
        return $this->hasOne(ReceiptRollSpec::class);
    }

    /**
     * Replace this product's values of the given attributes: key => value (a list for multiselect, a bool for
     * boolean, a number for number, an option code for select). A null value removes it. Unknown keys, invalid
     * option codes and spec_field attributes (stored in the typed spec tables) are refused.
     *
     * @param  array<string, string|int|float|bool|list<string>|null>  $values
     */
    public function syncSpecValues(array $values): void
    {
        $attributes = ProductAttribute::query()->whereIn('key', array_keys($values))->get()->keyBy('key');

        $rows = [];
        foreach ($values as $key => $value) {
            $attribute = $attributes->get($key) ?? throw new InvalidArgumentException("Unknown spec attribute [{$key}].");

            if ($attribute->isSpecField()) {
                throw new InvalidArgumentException("Spec attribute [{$key}] is stored in {$attribute->spec_field}.");
            }

            foreach ($value === null ? [] : (is_array($value) ? $value : [$value]) as $single) {
                if ($attribute->type->hasOptions() && ! in_array((string) $single, $attribute->optionValues(), true)) {
                    throw new InvalidArgumentException("[{$single}] is not an option of spec attribute [{$key}].");
                }

                $rows[] = [
                    'product_attribute_id' => $attribute->id,
                    'value_text' => $attribute->type->storesNumber() ? null : (string) $single,
                    'value_number' => match ($attribute->type) {
                        AttributeType::Boolean => $single ? 1 : 0,
                        AttributeType::Number => (float) $single,
                        default => null,
                    },
                ];
            }
        }

        $this->specValues()->whereIn('product_attribute_id', $attributes->pluck('id'))->delete();
        $this->specValues()->createMany($rows);
    }

    /**
     * Compatibility rows of this part or accessory: devices we sell and free-text models we don't.
     *
     * @return HasMany<ProductCompatibility, $this>
     */
    public function compatibilities(): HasMany
    {
        return $this->hasMany(ProductCompatibility::class);
    }

    /**
     * Products we sell that this consumable or spare part fits (models we don't sell: compatibilities()).
     *
     * @return BelongsToMany<Product, $this>
     */
    public function compatibleModels(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_compatibility', 'product_id', 'compatible_product_id')
            ->withTimestamps();
    }

    /**
     * Consumables and spare parts that fit this device model.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function compatibleSupplies(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_compatibility', 'compatible_product_id', 'product_id')
            ->withTimestamps();
    }

    /**
     * @return HasMany<PriceAgreementItem, $this>
     */
    public function priceAgreementItems(): HasMany
    {
        return $this->hasMany(PriceAgreementItem::class);
    }

    /**
     * @return HasMany<OfferItem, $this>
     */
    public function offerItems(): HasMany
    {
        return $this->hasMany(OfferItem::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function purchaseOrderItems(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * @return HasMany<Equipment, $this>
     */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }
}
