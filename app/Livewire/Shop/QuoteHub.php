<?php

namespace App\Livewire\Shop;

use App\Models\Product;
use App\Services\Shop\QuoteList;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "Add to quote" for every shop page (S4, user 2026-10-31), rendered once by layouts.shop: buttons on product cards,
 * the product page, its phone price bar and the SaaS calculator send the browser event shop-quote-add (product, qty)
 * or shop-quote-add-saas (product, configuration values, months) through Livewire.dispatch(); this component stores
 * the line in the visitor's Quote List (App\Services\Shop\QuoteList, server session) and answers with the browser
 * event shop-quote-updated: { ok, count, ids, message, added } (resources/js/shop.js, Alpine store "quote"), which
 * updates the header counter, the phone Quote List bar and the "In your list" states and shows the toast with a link
 * to the list. It never re-renders.
 */
class QuoteHub extends Component
{
    #[On('shop-quote-add')]
    public function add(QuoteList $quoteList, int $productId, int $qty = 1): void
    {
        $this->skipRender();
        $wasListed = $quoteList->contains($productId);

        try {
            $quoteList->add($productId, $qty);
        } catch (ValidationException $exception) {
            $this->answer($quoteList, false, collect($exception->errors())->flatten()->first());

            return;
        }

        $name = (string) Product::whereKey($productId)->value('name');

        $this->answer($quoteList, true, $wasListed
            ? __('shop.quote_add.raised', ['name' => $name])
            : __('shop.quote_add.added', ['name' => $name]), $productId);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[On('shop-quote-add-saas')]
    public function addSaas(QuoteList $quoteList, int $productId, array $values = [], int $months = 1): void
    {
        $this->skipRender();
        $before = $quoteList->count();

        try {
            $quoteList->addSaas($productId, $values, $months);
        } catch (ValidationException $exception) {
            $this->answer($quoteList, false, collect($exception->errors())->flatten()->first());

            return;
        }

        $name = (string) Product::whereKey($productId)->value('name');

        $this->answer($quoteList, true, $quoteList->count() > $before
            ? __('shop.quote_add.added', ['name' => $name])
            : __('shop.quote_add.saas_same', ['name' => $name]), $productId);
    }

    public function render(QuoteList $quoteList): View
    {
        return view('livewire.shop.quote-hub', ['count' => $quoteList->count()]);
    }

    private function answer(QuoteList $quoteList, bool $ok, ?string $message, ?int $productId = null): void
    {
        $this->dispatch('shop-quote-updated',
            ok: $ok,
            count: $quoteList->count(),
            ids: $quoteList->productIds(),
            message: (string) $message,
            added: $productId,
        );
    }
}
