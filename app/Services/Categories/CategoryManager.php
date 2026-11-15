<?php

namespace App\Services\Categories;

use App\Models\Category;
use App\Services\Products\Drawings\ProductDrawings;
use App\Services\Search\SearchTerm;
use App\Services\Shop\Slug;
use App\Services\Shop\Storefront;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRM Categories screen (Storefront Phase 2a, user 2026-10-29): the category tree in shop order, saving a category
 * with its spec attributes, earlier/later ordering among siblings and the delete rules.
 *
 * The shop has two levels (Katalog groups and their sub-categories; a category page lists its own products plus its
 * direct sub-categories'), so a parent must be a top-level category, and a category with sub-categories stays
 * top-level. That also rules out cycles. Every change forgets the shop's Katalog menu cache for all locales.
 */
class CategoryManager
{
    /** Sort values are rewritten as 10, 20, 30… among siblings when the order changes. */
    private const SORT_STEP = 10;

    /**
     * Top-level categories in shop order, each with its sub-categories (`children`) in shop order. Every node carries
     * products_count (its own products, not deleted, any status); a group also subcategory_products_count. With a search term (3+ characters; uz/ru/en names
     * and slug, apostrophe and ё variants), a group stays when it or one of its sub-categories matches; a matching
     * group keeps all its sub-categories, otherwise only the matching ones.
     *
     * @return Collection<int, Category>
     */
    public function tree(string $search = ''): Collection
    {
        $categories = Category::query()->ordered()->withCount('products')->get();
        $childrenOf = $categories->whereNotNull('parent_id')->groupBy('parent_id');
        $searching = SearchTerm::isLongEnough($search);

        $tree = new Collection;

        foreach ($categories->whereNull('parent_id') as $group) {
            $children = new Collection(($childrenOf[$group->id] ?? collect())->values()->all());
            $group->setAttribute('subcategory_products_count', (int) $children->sum('products_count'));

            if ($searching && ! self::matches($group, $search)) {
                $children = $children->filter(fn (Category $child): bool => self::matches($child, $search))->values();

                if ($children->isEmpty()) {
                    continue;
                }
            }

            $group->setRelation('children', $children);
            $tree->push($group);
        }

        return $tree;
    }

    /**
     * Whether the category's uz/ru/en name or slug contains the term (case-insensitive, any apostrophe for oʻ/gʻ,
     * ё = е).
     */
    public static function matches(Category $category, string $term): bool
    {
        $haystack = self::normalise(implode(' ', [$category->name, $category->slug, ...array_values(array_filter((array) $category->name_translations, 'is_string'))]));

        return str_contains($haystack, self::normalise(SearchTerm::clean($term)));
    }

    private static function normalise(string $text): string
    {
        return str_replace(['ʻ', '‘', '’', '`', 'ʼ', 'ё'], ["'", "'", "'", "'", "'", 'е'], mb_strtolower($text));
    }

    /**
     * Categories $category may be placed under: top-level categories other than itself. None when it has
     * sub-categories (it would become a third level).
     *
     * @return Collection<int, Category>
     */
    public function allowedParents(?Category $category): Collection
    {
        if ($category?->exists && $category->children()->exists()) {
            return new Collection;
        }

        return Category::query()
            ->topLevel()
            ->ordered()
            ->when($category?->exists, fn ($query) => $query->whereKeyNot($category->id))
            ->get();
    }

    /**
     * Why $parentId can't be $category's parent (translated), or null when it can.
     */
    public function parentProblem(?Category $category, ?int $parentId): ?string
    {
        if ($parentId === null) {
            return null;
        }

        if ($category?->exists && $parentId === $category->id) {
            return __('categories.errors.parent_self');
        }

        $parent = Category::find($parentId);

        if ($parent === null) {
            return __('categories.errors.parent_missing');
        }

        if ($parent->parent_id !== null) {
            return __('categories.errors.parent_too_deep');
        }

        if ($category?->exists && $category->children()->exists()) {
            return __('categories.errors.has_children_parent');
        }

        return null;
    }

    /**
     * The slug a name gives: lower-case ASCII words joined by "-" (see Slug::from: oʻ/gʻ lose the apostrophe, "×" becomes "x").
     */
    public static function slugFrom(string $name): string
    {
        return Slug::from($name);
    }

    /**
     * Save $category from the CRM form and set its spec attributes in the given order. $data holds the validated
     * fields; `name_translations` is {uz, ru, en} (blanks dropped) and `name` is the uz one. A new category, or one
     * moved to another parent, goes to the end of its new siblings.
     *
     * @param  array{name_translations: array<string, string|null>, slug: string, icon: string|null, parent_id: int|null, is_active: bool, draw_images?: bool|null, description: string|null, seo_title: string|null, seo_description: string|null, seo_keywords: string|null}  $data
     * @param  list<array{id: int, filterable: bool}>  $attributes
     */
    public function save(Category $category, array $data, array $attributes): Category
    {
        if (($problem = $this->parentProblem($category, $data['parent_id'])) !== null) {
            throw ValidationException::withMessages(['parentId' => $problem]);
        }

        $translations = array_filter(
            array_map(fn (?string $name): ?string => filled($name) ? trim($name) : null, $data['name_translations']),
            fn (?string $name): bool => $name !== null,
        );

        $drawingChanged = false;

        DB::transaction(function () use ($category, $data, $attributes, $translations, &$drawingChanged): void {
            $parentChanged = ! $category->exists || $category->parent_id !== $data['parent_id'];

            if (array_key_exists('draw_images', $data)) {
                $category->draw_images = $data['draw_images'];
            }

            $drawingChanged = $category->exists && ($parentChanged || $category->isDirty('draw_images'));

            $category->fill([
                'name' => $translations['uz'],
                'name_translations' => $translations,
                'slug' => $data['slug'],
                'icon' => $data['icon'] ?: null,
                'parent_id' => $data['parent_id'],
                'is_active' => $data['is_active'],
                'description' => $data['description'] ?: null,
                'seo_title' => $data['seo_title'] ?: null,
                'seo_description' => $data['seo_description'] ?: null,
                'seo_keywords' => $data['seo_keywords'] ?: null,
            ]);

            if ($parentChanged) {
                $category->sort = (int) Category::query()
                    ->where('parent_id', $data['parent_id'])
                    ->when($category->exists, fn ($query) => $query->whereKeyNot($category->id))
                    ->max('sort') + self::SORT_STEP;
            }

            $category->save();

            $category->specAttributes()->sync(collect($attributes)->values()->mapWithKeys(fn (array $attribute, int $index): array => [
                $attribute['id'] => ['is_filterable' => $attribute['filterable'], 'sort' => ($index + 1) * self::SORT_STEP],
            ])->all());
        });

        Storefront::forgetCatalogMenu();

        if ($drawingChanged) {
            // S11b: products here and in inheriting sub-categories get their drawings (re)drawn or removed.
            app(ProductDrawings::class)->queueCategory($category->fresh());
        }

        return $category;
    }

    /**
     * Move $category one place earlier (-1) or later (+1) among its siblings. The siblings are renumbered 10, 20, 30…
     * in the new order. False when it is already first / last.
     */
    public function move(Category $category, int $direction): bool
    {
        $moved = DB::transaction(function () use ($category, $direction): bool {
            $siblings = Category::query()->where('parent_id', $category->parent_id)->ordered()->lockForUpdate()->get()->values();
            $index = $siblings->search(fn (Category $sibling): bool => $sibling->id === $category->id);
            $target = $index === false ? false : $index + ($direction < 0 ? -1 : 1);

            if ($index === false || $target < 0 || $target >= $siblings->count()) {
                return false;
            }

            $order = $siblings->all();
            [$order[$index], $order[$target]] = [$order[$target], $order[$index]];

            foreach (array_values($order) as $position => $sibling) {
                $sort = ($position + 1) * self::SORT_STEP;

                if ($sibling->sort !== $sort) {
                    $sibling->sort = $sort;
                    $sibling->saveQuietly();
                }
            }

            return true;
        });

        if ($moved) {
            Storefront::forgetCatalogMenu();
        }

        return $moved;
    }

    /**
     * Why $category can't be deleted (translated, possibly several), or an empty list when it can: it has products
     * (not deleted, any status) or sub-categories.
     *
     * @return list<string>
     */
    public function deleteBlockers(Category $category): array
    {
        $blockers = [];

        if (($products = $category->products()->count()) > 0) {
            $blockers[] = trans_choice('categories.delete.has_products', $products, ['count' => $products]);
        }

        if (($children = $category->children()->count()) > 0) {
            $blockers[] = trans_choice('categories.delete.has_children', $children, ['count' => $children]);
        }

        return $blockers;
    }

    /**
     * The full "Can't be deleted: it has 3 products. It has 1 sub-category." text for deleteBlockers(), shown on the page and in
     * the confirm dialog when a delete is refused after it opened.
     *
     * @param  list<string>  $blockers
     */
    public static function refusal(array $blockers): string
    {
        $sentences = array_map(
            fn (string $blocker, int $index): string => $index === 0 ? $blocker : mb_strtoupper(mb_substr($blocker, 0, 1)).mb_substr($blocker, 1),
            $blockers,
            array_keys($blockers),
        );

        return trim(__('categories.delete.blocked').' '.implode(' ', $sentences));
    }

    /**
     * Delete $category (its spec attribute links go with it). Refused while deleteBlockers() lists anything.
     */
    public function delete(Category $category): void
    {
        DB::transaction(function () use ($category): void {
            $category = Category::query()->lockForUpdate()->findOrFail($category->id);

            if (($blockers = $this->deleteBlockers($category)) !== []) {
                throw ValidationException::withMessages(['delete' => self::refusal($blockers)]);
            }

            $category->delete();
        });

        Storefront::forgetCatalogMenu();
    }
}
