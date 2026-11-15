<?php

namespace App\Services\Products;

use App\Enums\ProductBadge;
use App\Enums\ProductStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductCompatibility;
use App\Models\ReceiptRollSpec;
use App\Models\RibbonSpec;
use App\Models\User;
use App\Services\Products\Drawings\ProductDrawings;
use App\Services\Website\RichText;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Saving a product from the CRM (S7, user 2026-11-04): only Product::CRM_OWNED_COLUMNS are ever written (anything
 * else, above all a 1C-owned column, is refused before the save), the per-language texts (description sanitized
 * through RichText), the category spec values, the typed label printer / label / ribbon / receipt-roll specs and the compatibility
 * list, in one transaction. Also the list's bulk edit (category / brand / status / badge), checked row by row.
 *
 * An active product needs the uz texts in Product::PUBLISH_REQUIRED_TEXTS (publishProblems()). A save that changes a
 * drawing input queues the auto-drawn images (S11b, ProductDrawings::queue()).
 */
class ProductEditor
{
    /** @var list<string> */
    public const BULK_FIELDS = ['category', 'brand', 'status', 'badge'];

    /** Most products one bulk edit may touch (the list shows 25 per page). */
    public const BULK_LIMIT = 100;

    /** @var array<string, class-string<LabelPrinterSpec|LabelSpec|RibbonSpec|ReceiptRollSpec>> */
    public const TYPED_SPECS = [
        'printer' => LabelPrinterSpec::class,
        'label' => LabelSpec::class,
        'ribbon' => RibbonSpec::class,
        'receipt' => ReceiptRollSpec::class,
    ];

    /**
     * @param  array<string, mixed>  $columns  CRM-owned columns (texts excluded: $texts)
     * @param  array<string, array<string, string|null>>  $texts  locale => field => value (Product::TRANSLATABLE_TEXTS)
     * @param  array<string, string|int|float|bool|list<string>|null>  $specValues  attribute key => value (Product::syncSpecValues)
     * @param  array<string, array<string, mixed>|null>  $typedSpecs  printer|label|ribbon|receipt => column values, null = remove; a missing key is left alone
     * @param  list<array{product_id?: int, model_name?: string}>|null  $compatibility  the whole list, null = left alone
     */
    public function save(Product $product, array $columns, array $texts, array $specValues = [], array $typedSpecs = [], ?array $compatibility = null): void
    {
        // Texts come only through $texts; anything outside the CRM-owned columns (1C-owned above all) is refused.
        $refused = [
            ...array_diff(array_keys($columns), Product::CRM_OWNED_COLUMNS),
            ...array_intersect(array_keys($columns), [...Product::TRANSLATABLE_TEXTS, 'translations']),
        ];

        if ($refused !== []) {
            throw new InvalidArgumentException('The CRM product editor may not write these columns: '.implode(', ', $refused).'.');
        }

        foreach ($texts as $locale => $fields) {
            if (array_key_exists('description', $fields)) {
                $texts[$locale]['description'] = app(RichText::class)->sanitize($fields['description']);
            }
        }

        DB::transaction(function () use ($product, $columns, $texts, $specValues, $typedSpecs, $compatibility): void {
            $product->fill($columns);

            if ($texts !== []) {
                $product->fillTexts($texts);
            }

            $this->refuseOneCChanges($product);
            $product->save();

            if ($specValues !== []) {
                $product->syncSpecValues($specValues);
            }

            foreach ($typedSpecs as $type => $values) {
                $this->saveTypedSpec($product, $type, $values);
            }

            if ($compatibility !== null) {
                $this->syncCompatibility($product, $compatibility);
            }
        });

        $this->queueDrawings($product);
    }

    /**
     * Redraw the auto images (S11b) when a drawing input changed: specs, colours, category, the "Don't draw" tick.
     */
    private function queueDrawings(Product $product): void
    {
        $fresh = Product::withTrashed()->find($product->id);

        if ($fresh !== null) {
            app(ProductDrawings::class)->queue($fresh);
        }
    }

    /**
     * Why $product can't be active as it stands (empty when it can, or isn't active): it needs its uz texts in
     * Product::PUBLISH_REQUIRED_TEXTS ("uz required to publish", user 2026-11-04).
     *
     * @return array<string, string> field => message
     */
    public function publishProblems(Product $product): array
    {
        if ($product->status !== ProductStatus::Active) {
            return [];
        }

        $problems = [];

        foreach (Product::PUBLISH_REQUIRED_TEXTS as $field) {
            if (! filled($product->getAttribute($field))) {
                $problems[$field] = __('products.errors.publish_text', ['field' => __("products.fields.{$field}")]);
            }
        }

        return $problems;
    }

    /**
     * Set one field on several products. The field and value are validated once; then every row is re-checked: the
     * user's products.manage permission, the product still there, and (status → active) publishProblems(). Rows
     * that fail are skipped with the reason; the rest are saved one by one (model events keep the shop menu fresh).
     *
     * @param  list<int|string>  $productIds
     * @return array{updated: int, skipped: list<array{sku: string, reason: string}>}
     */
    public function bulkUpdate(User $user, array $productIds, string $field, ?string $value): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));

        if ($productIds === [] || count($productIds) > self::BULK_LIMIT) {
            throw ValidationException::withMessages(['bulk' => __('products.bulk.errors.count', ['max' => self::BULK_LIMIT])]);
        }

        [$column, $newValue] = $this->bulkTarget($field, $value);
        $result = ['updated' => 0, 'skipped' => []];

        foreach (Product::query()->whereKey($productIds)->orderBy('name')->get() as $product) {
            if (! $user->can('products.manage')) {
                $result['skipped'][] = ['sku' => $product->sku, 'reason' => __('products.bulk.errors.not_allowed')];

                continue;
            }

            $product->setAttribute($column, $newValue);

            if (($problems = $this->publishProblems($product)) !== [] && $product->isDirty('status')) {
                $result['skipped'][] = ['sku' => $product->sku, 'reason' => implode(' ', $problems)];

                continue;
            }

            $this->refuseOneCChanges($product);
            $product->save();
            $result['updated']++;

            if ($column === 'category_id') {
                $this->queueDrawings($product);
            }
        }

        return $result;
    }

    /**
     * The column and value a bulk edit writes; an unknown field or value is a validation error.
     *
     * @return array{0: string, 1: int|string|ProductStatus|ProductBadge|null}
     */
    private function bulkTarget(string $field, ?string $value): array
    {
        $value = trim((string) $value);
        $invalid = fn () => ValidationException::withMessages(['bulkValue' => __('products.bulk.errors.value')]);

        return match ($field) {
            'category' => ['category_id', ctype_digit($value) && Category::whereKey((int) $value)->exists() ? (int) $value : throw $invalid()],
            'brand' => ['brand_id', match (true) {
                $value === '' => null,
                ctype_digit($value) && Brand::whereKey((int) $value)->exists() => (int) $value,
                default => throw $invalid(),
            }],
            'status' => ['status', ProductStatus::tryFrom($value) ?? throw $invalid()],
            'badge' => ['badge', $value === '' ? null : (ProductBadge::tryFrom($value) ?? throw $invalid())],
            default => throw ValidationException::withMessages(['bulkField' => __('products.bulk.errors.field')]),
        };
    }

    /**
     * @param  array<string, mixed>|null  $values
     */
    private function saveTypedSpec(Product $product, string $type, ?array $values): void
    {
        $model = self::TYPED_SPECS[$type] ?? throw new InvalidArgumentException("Unknown spec type [{$type}].");
        $existing = $model::query()->where('product_id', $product->id)->first();

        if ($values === null) {
            $existing?->delete();

            return;
        }

        $spec = $existing ?? new $model(['product_id' => $product->id]);
        $spec->fill($values);
        $spec->save();
    }

    /**
     * Replace the compatibility list: products we sell (by id) and free-text models (one per normalised key).
     *
     * @param  list<array{product_id?: int, model_name?: string}>  $rows
     */
    private function syncCompatibility(Product $product, array $rows): void
    {
        $productIds = [];
        $models = [];

        foreach ($rows as $row) {
            if (isset($row['product_id'])) {
                if ((int) $row['product_id'] !== $product->id) {
                    $productIds[(int) $row['product_id']] = true;
                }
            } elseif (($key = ProductCompatibility::modelKey((string) ($row['model_name'] ?? ''))) !== '') {
                $models[$key] ??= trim((string) $row['model_name']);
            }
        }

        $current = $product->compatibilities()->get();

        foreach ($current as $existing) {
            if ($existing->compatible_product_id !== null && isset($productIds[$existing->compatible_product_id])) {
                unset($productIds[$existing->compatible_product_id]);
            } elseif ($existing->compatible_product_id === null && ($models[(string) $existing->model_key] ?? null) === $existing->model_name) {
                unset($models[(string) $existing->model_key]);
            } else {
                $existing->delete();
            }
        }

        foreach (array_keys($productIds) as $productId) {
            $product->compatibilities()->create(['compatible_product_id' => $productId]);
        }

        foreach ($models as $name) {
            $product->compatibilities()->create(['model_name' => $name]);
        }
    }

    private function refuseOneCChanges(Product $product): void
    {
        $changed = array_intersect(array_keys($product->getDirty()), Product::ONE_C_OWNED_COLUMNS);

        if ($product->exists && $changed !== []) {
            throw new InvalidArgumentException('1C owns these product columns: '.implode(', ', $changed).'.');
        }
    }
}
