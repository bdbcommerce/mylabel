<?php

namespace App\Livewire\Crm\Website\Pages;

use App\Models\Page;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Pages list (S6): the fixed set (About us, Delivery, Contacts, Warranty and service, Privacy policy) in footer order,
 * with address, status, languages and last update. No New page and no Delete. website.view.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    public function mount(): void
    {
        $this->authorize('website.view');
    }

    public function render(): View
    {
        $pages = Page::query()->with('translations', 'updater')->whereIn('key', Page::KEYS)->get()->keyBy('key');

        /** @var Collection<int, Page> $ordered */
        $ordered = collect(Page::KEYS)->map(fn (string $key): ?Page => $pages->get($key))->filter()->values();

        return view('livewire.crm.website.pages.index', [
            'pages' => $ordered,
        ])->title(__('crm.nav.website-pages'));
    }
}
