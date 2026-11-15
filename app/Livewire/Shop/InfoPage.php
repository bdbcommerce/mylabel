<?php

namespace App\Livewire\Shop;

use App\Livewire\Shop\Concerns\WebsiteSeo;
use App\Models\Page;
use App\Services\Website\RichText;
use App\Services\Website\ShopPages;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A fixed information page on the shop (S6 pass 2): /about, /delivery, /contacts, /warranty, /privacy per language.
 * Hidden, or not complete in the visitor's language → 404. Contacts shows the phone, address and hours from Settings
 * → Company details above its text.
 */
#[Layout('layouts::shop')]
class InfoPage extends Component
{
    use WebsiteSeo;

    #[Locked]
    public string $key;

    public function mount(string $page): void
    {
        $found = app(ShopPages::class)->find($page, app()->getLocale());
        abort_if($found === null, 404);

        $this->key = $page;

        // QA D3: a language without this page gets that language's home from the switch and the bar.
        $this->fallBackForMissingLocales($found, 'shop.home');
    }

    public function render(ShopPages $pages): View
    {
        $page = $pages->find($this->key, app()->getLocale());
        abort_if($page === null, 404);
        $text = $page->translation(app()->getLocale());

        return view('livewire.shop.info-page', [
            'page' => $page,
            'text' => $text,
            'isContacts' => $page->key === Page::CONTACTS,
        ])->title(filled($text->seo_title) ? $text->seo_title : $text->title)
            ->layoutData(['seo' => [
                'description' => filled($text->seo_description) ? $text->seo_description : RichText::excerpt($text->body, 160),
                'canonical' => route('shop.page', $page->key),
                'robots' => 'index, follow',
                'locales' => $this->completeLocales($page),
            ]]);
    }
}
