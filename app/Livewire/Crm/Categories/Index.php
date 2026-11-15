<?php

namespace App\Livewire\Crm\Categories;

use App\Models\Category;
use App\Services\Categories\CategoryManager;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * CRM Categories list (Storefront Phase 2a, user 2026-10-29; replaces the generic placeholder): the two-level tree in
 * shop order with icon, uz/ru/en name, slug, product count and shop visibility; search from 3 characters; cards below
 * 56rem. categories.view to see; categories.manage (admin only) to add, edit and move categories earlier/later.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('categories.view');

        $this->notice = session('categories.notice');
    }

    /**
     * Move a category one place earlier (-1) or later (+1) among its siblings.
     */
    public function move(int $categoryId, int $direction): void
    {
        $this->authorize('categories.manage');

        $category = Category::findOrFail($categoryId);

        if (app(CategoryManager::class)->move($category, $direction)) {
            $this->notice = __('categories.list.moved', ['name' => $category->displayName()]);
        }

        unset($this->tree);
    }

    /**
     * @return Collection<int, Category>
     */
    #[Computed]
    public function tree(): Collection
    {
        return app(CategoryManager::class)->tree($this->search);
    }

    public function render(): View
    {
        return view('livewire.crm.categories.index', [
            'canManage' => auth()->user()->can('categories.manage'),
            'searching' => SearchTerm::isLongEnough($this->search),
            'searchTooShort' => filled(trim($this->search)) && ! SearchTerm::isLongEnough($this->search),
            'locales' => config('crm.locales'),
        ])->title(__('crm.nav.categories'));
    }
}
