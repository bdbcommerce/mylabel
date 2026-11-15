<?php

namespace App\Livewire\Crm\Products;

use App\Enums\ImageSource;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Products\ProductImages;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Product photos (2026-10-29; until a full CRM product page exists), products.manage. Without a product
 * (crm.products.photos, linked from the products list) it is a product picker (name, SKU or barcode, the SearchTerm
 * rules). With one (crm.products.images): upload several (jpg/png/webp, up to 5 MB each), reorder, set the main one,
 * alt text, delete (confirm). Auto-drawn images (S11b) are listed read-only below the uploads (an auto id is a 404 here). Photos are CRM-owned; the 1C sync never touches them. The storefront reads them.
 */
#[Layout('layouts::crm')]
class Images extends Component
{
    use WithFileUploads;

    #[Locked]
    public ?int $productId = null;

    public string $productSearch = '';

    /**
     * @var list<TemporaryUploadedFile>
     */
    public array $photos = [];

    /**
     * Alt texts being edited, by image id.
     *
     * @var array<int, string>
     */
    public array $alts = [];

    public ?string $saved = null;

    public function mount(?Product $product = null): void
    {
        $this->authorize('products.manage');

        if ($product?->exists) {
            $this->productId = $product->id;
            $this->fillAlts();
        }
    }

    #[Computed]
    public function product(): ?Product
    {
        return $this->productId === null ? null : Product::with(['brand:id,name'])->findOrFail($this->productId);
    }

    /**
     * Picker results: products (any status, not deleted) by SKU, name or barcode; from 3 characters, at most 20.
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        if ($this->productId !== null || ! SearchTerm::isLongEnough($this->productSearch)) {
            return new Collection;
        }

        $query = Product::query()->withCount(['images' => fn (Builder $query) => $query->where('source', ImageSource::Upload->value)]);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
            SearchTerm::like($query, 'barcode', $term, or: true);
        });

        return $query->orderBy('name')->limit(SearchTerm::LIMIT)->get();
    }

    /**
     * @return Collection<int, ProductImage>
     */
    #[Computed]
    public function images(): Collection
    {
        return ProductImage::query()->where('product_id', $this->productId)->where('source', ImageSource::Upload->value)->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * The auto-drawn images (S11b), shown read-only: they change only with the category setting, the product tick and
     * the specs.
     *
     * @return Collection<int, ProductImage>
     */
    #[Computed]
    public function autoImages(): Collection
    {
        return ProductImage::query()->where('product_id', $this->productId)->where('source', ImageSource::Auto->value)->orderBy('sort_order')->get();
    }

    private function fillAlts(): void
    {
        $this->alts = $this->images->mapWithKeys(fn (ProductImage $image): array => [$image->id => (string) $image->alt])->all();
    }

    public function savePhotos(ProductImages $images): void
    {
        $this->authorize('products.manage');
        abort_if($this->productId === null, 404);

        $this->validate([
            'photos' => ['required', 'array', 'min:1', 'max:20'],
            'photos.*' => ['image', 'mimes:'.implode(',', ProductImages::MIMES), 'max:'.ProductImages::MAX_KILOBYTES],
        ], attributes: ['photos' => __('products.images.photos'), 'photos.*' => __('products.images.photo')]);

        foreach ($this->photos as $photo) {
            $images->upload($this->product, $photo);
        }

        $count = count($this->photos);
        $this->photos = [];
        $this->dispatch('product-photos-saved');
        $this->refresh(trans_choice('products.images.uploaded', $count, ['count' => $count]));
    }

    public function setMain(int $imageId, ProductImages $images): void
    {
        $images->setMain($this->image($imageId));
        $this->refresh(__('products.images.main_set'));
    }

    public function move(int $imageId, int $direction, ProductImages $images): void
    {
        $images->move($this->image($imageId), $direction);
        $this->refresh(null);
    }

    public function saveAlt(int $imageId, ProductImages $images): void
    {
        $image = $this->image($imageId);
        $this->validate(["alts.{$imageId}" => ['nullable', 'string', 'max:255']], attributes: ["alts.{$imageId}" => __('products.images.alt')]);
        $images->updateAlt($image, $this->alts[$imageId] ?? null);
        $this->refresh(__('products.images.alt_saved'));
    }

    public function delete(int $imageId, ProductImages $images): void
    {
        $images->delete($this->image($imageId));
        $this->refresh(__('products.images.deleted'));
    }

    /**
     * An image of this product (any other id is a 404), after re-checking the permission.
     */
    private function image(int $imageId): ProductImage
    {
        $this->authorize('products.manage');

        $image = ProductImage::query()->where('product_id', $this->productId)->where('source', ImageSource::Upload->value)->find($imageId);
        abort_if($image === null, 404);

        return $image;
    }

    private function refresh(?string $message): void
    {
        unset($this->images, $this->autoImages);
        $this->fillAlts();
        $this->saved = $message;
    }

    public function render(): View
    {
        $title = __('products.images.title');

        return view('livewire.crm.products.images')->title($this->product ? "{$title} · {$this->product->name}" : $title);
    }
}
