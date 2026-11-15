<?php

namespace App\Livewire\Crm\Categories;

use App\Enums\ImageSource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Services\Categories\CategoryManager;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Create / edit a category (Storefront Phase 2a, user 2026-10-29), categories.manage (admin only). Names in uz
 * (required; also `name`, the fallback and 1C mapping name), ru and en; slug (unique, generated from the uz name until
 * edited by hand, a warning when an existing one changes); a shop sprite icon; the parent (a top-level category, see
 * CategoryManager); shop visibility; description and SEO fields; the spec attributes the category uses, in order, with
 * their "filter in the catalog" flag. Delete (confirm) only without products or sub-categories. S11b: the drawn-images
 * setting (on / off / same as the parent); turning it off for products that have drawings asks first.
 */
#[Layout('layouts::crm')]
class Form extends Component
{
    #[Locked]
    public ?int $categoryId = null;

    /** The slug as saved (empty for a new category): the "breaks shared links" warning compares with it. */
    #[Locked]
    public string $savedSlug = '';

    public string $nameUz = '';

    public string $nameRu = '';

    public string $nameEn = '';

    public string $slug = '';

    /** Set once staff type in the slug field: from then on the uz name no longer regenerates it. */
    public bool $slugTouched = false;

    public string $icon = '';

    /** Parent category id, '' for a top-level category. */
    public string $parentId = '';

    public bool $isActive = true;

    /** S11b auto-drawn images: '1' on, '0' off, '' same as the parent (a top-level '' = off). */
    public string $drawImages = '';

    public string $description = '';

    public string $seoTitle = '';

    public string $seoDescription = '';

    public string $seoKeywords = '';

    /**
     * The category's own spec attributes, in display order.
     *
     * @var list<array{id: int, filterable: bool}>
     */
    public array $specs = [];

    /** The attribute picked in the "Add attribute" select. */
    public string $specToAdd = '';

    public ?string $saved = null;

    public function mount(?Category $category = null): void
    {
        $this->authorize('categories.manage');

        if ($category?->exists) {
            $this->categoryId = $category->id;
            $this->savedSlug = $category->slug;
            $this->nameUz = (string) ($category->name_translations['uz'] ?? $category->name);
            $this->nameRu = (string) ($category->name_translations['ru'] ?? '');
            $this->nameEn = (string) ($category->name_translations['en'] ?? '');
            $this->slug = $category->slug;
            $this->slugTouched = true;
            $this->icon = (string) $category->icon;
            $this->parentId = (string) $category->parent_id;
            $this->isActive = $category->is_active;
            $this->drawImages = $category->draw_images === null ? '' : ($category->draw_images ? '1' : '0');
            $this->description = (string) $category->description;
            $this->seoTitle = (string) $category->seo_title;
            $this->seoDescription = (string) $category->seo_description;
            $this->seoKeywords = (string) $category->seo_keywords;
            $this->specs = $category->specAttributes->map(fn (ProductAttribute $attribute): array => [
                'id' => $attribute->id,
                'filterable' => (bool) $attribute->pivot->is_filterable,
            ])->values()->all();
        } elseif (is_numeric($parent = request()->query('parent'))) {
            $this->parentId = (string) (int) $parent;
        }

        $this->normaliseDrawImages();
        $this->saved = session('categories.notice');
    }

    public function updatedParentId(): void
    {
        $this->normaliseDrawImages();
    }

    /**
     * A top-level category has no "same as the parent": its unset setting shows (and saves) as off.
     */
    private function normaliseDrawImages(): void
    {
        if ($this->parentId === '' && $this->drawImages === '') {
            $this->drawImages = '0';
        }
    }

    #[Computed]
    public function category(): ?Category
    {
        return $this->categoryId === null ? null : Category::findOrFail($this->categoryId);
    }

    public function updatedNameUz(): void
    {
        if (! $this->slugTouched) {
            $this->slug = CategoryManager::slugFrom($this->nameUz);
        }
    }

    public function updatedSlug(): void
    {
        $this->slugTouched = true;
        $this->slug = trim($this->slug);
    }

    public function addSpec(): void
    {
        $id = (int) $this->specToAdd;

        if ($id > 0 && ProductAttribute::whereKey($id)->exists() && ! collect($this->specs)->contains('id', $id)) {
            $this->specs[] = ['id' => $id, 'filterable' => true];
        }

        $this->specToAdd = '';
    }

    public function removeSpec(int $index): void
    {
        unset($this->specs[$index]);
        $this->specs = array_values($this->specs);
    }

    /**
     * Move the attribute at $index one place earlier (-1) or later (+1).
     */
    public function moveSpec(int $index, int $direction): void
    {
        $target = $index + ($direction < 0 ? -1 : 1);

        if (isset($this->specs[$index], $this->specs[$target])) {
            [$this->specs[$index], $this->specs[$target]] = [$this->specs[$target], $this->specs[$index]];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'nameUz' => ['required', 'string', 'max:255'],
            'nameRu' => ['nullable', 'string', 'max:255'],
            'nameEn' => ['nullable', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories', 'slug')->ignore($this->categoryId)],
            'icon' => ['nullable', 'string', Rule::in(config('shop.category_icons'))],
            'parentId' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                if (($problem = app(CategoryManager::class)->parentProblem($this->category, (int) $value)) !== null) {
                    $fail($problem);
                }
            }],
            'isActive' => ['boolean'],
            'drawImages' => ['nullable', Rule::in(['', '0', '1'])],
            'description' => ['nullable', 'string', 'max:5000'],
            'seoTitle' => ['nullable', 'string', 'max:255'],
            'seoDescription' => ['nullable', 'string', 'max:500'],
            'seoKeywords' => ['nullable', 'string', 'max:500'],
            'specs' => ['array'],
            'specs.*.id' => ['required', 'integer', 'distinct', 'exists:product_attributes,id'],
            'specs.*.filterable' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'nameUz' => __('categories.fields.name_uz'),
            'nameRu' => __('categories.fields.name_ru'),
            'nameEn' => __('categories.fields.name_en'),
            'slug' => __('categories.fields.slug'),
            'icon' => __('categories.fields.icon'),
            'parentId' => __('categories.fields.parent'),
            'description' => __('categories.fields.description'),
            'seoTitle' => __('categories.fields.seo_title'),
            'seoDescription' => __('categories.fields.seo_description'),
            'seoKeywords' => __('categories.fields.seo_keywords'),
            'specs.*.id' => __('categories.fields.specs'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'slug.regex' => __('categories.errors.slug_format'),
        ];
    }

    /**
     * Save. Turning drawn images off for products that have them returns a confirm first (the confirmed call saves).
     *
     * @return array{confirm: bool, title: string, body: string}|null
     */
    public function save(bool $confirmed = false): ?array
    {
        $this->authorize('categories.manage');
        $this->saved = null;

        $this->slug = trim($this->slug);
        $this->validate();

        if (! $confirmed && ($losing = $this->productsLosingDrawings()) > 0) {
            return [
                'confirm' => true,
                'title' => __('products.drawings.category.confirm_title'),
                'body' => __('products.drawings.category.confirm_body', ['count' => $losing]),
            ];
        }

        $category = $this->category ?? new Category;
        $isNew = ! $category->exists;

        app(CategoryManager::class)->save($category, [
            'name_translations' => ['uz' => $this->nameUz, 'ru' => $this->nameRu, 'en' => $this->nameEn],
            'slug' => $this->slug,
            'icon' => $this->icon !== '' ? $this->icon : null,
            'parent_id' => $this->parentId !== '' ? (int) $this->parentId : null,
            'is_active' => $this->isActive,
            'draw_images' => $this->drawImages === '' ? null : $this->drawImages === '1',
            'description' => trim($this->description),
            'seo_title' => trim($this->seoTitle),
            'seo_description' => trim($this->seoDescription),
            'seo_keywords' => trim($this->seoKeywords),
        ], array_map(fn (array $spec): array => ['id' => (int) $spec['id'], 'filterable' => (bool) $spec['filterable']], $this->specs));

        if ($isNew) {
            session()->flash('categories.notice', __('categories.form.created', ['name' => $category->displayName()]));
            $this->redirectRoute('crm.categories.edit', $category, navigate: false);

            return null;
        }

        $this->savedSlug = $category->slug;
        unset($this->category);
        $this->saved = __('categories.form.saved');

        return null;
    }

    /**
     * How many products would lose their drawn images with the form's drawing setting and parent: products here and in
     * sub-categories that inherit, when the effective setting goes from on to off.
     */
    private function productsLosingDrawings(): int
    {
        $category = $this->category;

        if ($category === null) {
            return 0;
        }

        $parent = $this->parentId !== '' ? Category::find((int) $this->parentId) : null;
        $own = $this->drawImages === '' ? null : $this->drawImages === '1';
        $after = $own ?? $parent?->draw_images ?? false;

        if (! $category->drawsImages() || $after) {
            return 0;
        }

        $categoryIds = [$category->id, ...$category->children()->whereNull('draw_images')->pluck('id')->all()];

        return Product::query()->whereIn('category_id', $categoryIds)
            ->whereHas('images', fn ($query) => $query->where('source', ImageSource::Auto->value))
            ->count();
    }

    public function delete(): mixed
    {
        $this->authorize('categories.manage');

        $category = $this->category;

        if ($category === null) {
            return null;
        }

        try {
            app(CategoryManager::class)->delete($category);
        } catch (ValidationException $exception) {
            unset($this->category);

            return (string) collect($exception->errors())->flatten()->first();
        }

        session()->flash('categories.notice', __('categories.delete.done', ['name' => $category->displayName()]));
        $this->redirectRoute('crm.categories', navigate: false);

        return null;
    }

    /**
     * @return Collection<int, Category>
     */
    #[Computed]
    public function parents(): Collection
    {
        return app(CategoryManager::class)->allowedParents($this->category);
    }

    /**
     * Every spec attribute definition, by id, labels in the current locale.
     *
     * @return Collection<int, ProductAttribute>
     */
    #[Computed]
    public function attributeDefinitions(): Collection
    {
        return ProductAttribute::query()->get()->sortBy(fn (ProductAttribute $attribute): string => mb_strtolower($attribute->label()))->keyBy('id');
    }

    /**
     * Attributes the chosen parent passes down (its own; a sub-category gets them on top of its own).
     *
     * @return Collection<int, ProductAttribute>
     */
    #[Computed]
    public function inheritedSpecs(): Collection
    {
        $parent = $this->parentId !== '' ? Category::find((int) $this->parentId) : null;

        return $parent?->effectiveSpecAttributes() ?? new Collection;
    }

    public function render(): View
    {
        $category = $this->category;

        return view('livewire.crm.categories.form', [
            'category' => $category,
            'deleteBlockers' => $category !== null ? app(CategoryManager::class)->deleteBlockers($category) : [],
            'hasChildren' => $category !== null && $category->children()->exists(),
            'productCount' => $category?->products()->count() ?? 0,
            'icons' => config('shop.category_icons'),
            'slugChanged' => $this->savedSlug !== '' && trim($this->slug) !== $this->savedSlug,
            'parentDraws' => $this->parentId !== '' ? (bool) Category::find((int) $this->parentId)?->drawsImages() : null,
            'parentName' => $this->parentId !== '' ? Category::find((int) $this->parentId)?->displayName() : null,
        ])->title($category !== null ? $category->displayName() : __('categories.form.new_title'));
    }
}
