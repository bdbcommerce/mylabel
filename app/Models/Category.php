<?php

namespace App\Models;

use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * CRM-owned catalog taxonomy node (parent/child via parent_id); 1C product groups map onto it. The storefront menu
 * shows active top-level categories with their active children. Spec attributes are attached per category and
 * inherited by its sub-categories (effectiveSpecAttributes()). The shop shows displayName() (name_translations per
 * locale, falling back to name).
 */
#[Fillable([
    'parent_id', 'name', 'name_translations', 'slug', 'description', 'icon', 'sort', 'is_active', 'draw_images', 'seo_title', 'seo_description',
    'seo_keywords', 'external_1c_id',
])]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'draw_images' => 'boolean',
            'name_translations' => 'array',
        ];
    }

    /**
     * The shop display name in $locale (default: the current one): its translation, else `name` (user, 2026-10-29:
     * category names are translated, product names stay as 1C sends them).
     */
    public function displayName(?string $locale = null): string
    {
        return self::translatedName($this->name, $this->name_translations, $locale);
    }

    /**
     * The display name from raw values (the cached Katalog tree keeps them as plain arrays).
     *
     * @param  array<string, string|null>|null  $translations
     */
    public static function translatedName(string $name, ?array $translations, ?string $locale = null): string
    {
        $translated = $translations[$locale ?? app()->getLocale()] ?? null;

        return is_string($translated) && trim($translated) !== '' ? $translated : $name;
    }

    /**
     * @param  Builder<Category>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @param  Builder<Category>  $query
     */
    #[Scope]
    protected function topLevel(Builder $query): void
    {
        $query->whereNull('parent_id');
    }

    /**
     * @param  Builder<Category>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('name');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Spec attributes attached to this category itself, in display order.
     *
     * @return BelongsToMany<ProductAttribute, $this, CategoryProductAttribute>
     */
    public function specAttributes(): BelongsToMany
    {
        return $this->belongsToMany(ProductAttribute::class, 'category_product_attribute')
            ->using(CategoryProductAttribute::class)
            ->withPivot(['id', 'is_filterable', 'sort'])
            ->withTimestamps()
            ->orderByPivot('sort');
    }

    /**
     * Whether products here get auto-drawn images (S11b): its own setting, else its parent's, else off (two levels).
     */
    public function drawsImages(): bool
    {
        return $this->draw_images ?? $this->parent?->draw_images ?? false;
    }

    /**
     * Where the effective drawing setting comes from: 'own', 'parent', or 'default' (nothing set = off).
     */
    public function drawImagesSource(): string
    {
        return match (true) {
            $this->draw_images !== null => 'own',
            $this->parent?->draw_images !== null && $this->parent !== null => 'parent',
            default => 'default',
        };
    }

    /**
     * This category and its ancestors, nearest first.
     *
     * @return list<Category>
     */
    public function lineage(): array
    {
        $lineage = [];
        $seen = [];

        for ($category = $this; $category !== null && ! isset($seen[$category->id]); $category = $category->parent) {
            $seen[$category->id] = true;
            $lineage[] = $category;
        }

        return $lineage;
    }

    /**
     * Spec attributes that apply to this category: its own plus every ancestor's. When both attach the same
     * attribute, the nearest category's settings (filterable, sort) win. Ordered by sort.
     *
     * @return Collection<int, ProductAttribute>
     */
    public function effectiveSpecAttributes(): Collection
    {
        $attributes = new Collection;

        foreach ($this->lineage() as $category) {
            foreach ($category->specAttributes as $attribute) {
                if (! $attributes->contains('id', $attribute->id)) {
                    $attributes->push($attribute);
                }
            }
        }

        return $attributes->sortBy(fn (ProductAttribute $attribute): int => (int) $attribute->pivot->sort)->values();
    }
}
