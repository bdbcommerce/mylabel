<?php

namespace App\Livewire\Shop;

use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteListSummary;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Quote List (/quote, step 1 of 3; mockup renderQuote / saasQuoteLine; S4, user 2026-10-31). Not a cart: no payment.
 * Lines from the visitor's session (App\Services\Shop\QuoteList): product lines with a quantity stepper (1–9,999,
 * the product's 1C unit), SaaS lines with their configuration and period (qty = months, changed in the calculator),
 * "price needed" lines for products without a Client price, remove, clear (confirm dialog), and the estimate: every
 * amount is the Client price incl. VAT and labelled an estimate. Products the shop no longer shows are dropped by
 * QuoteList::summary() and named once in a notice. Each change tells the header counter (browser event
 * shop-quote-updated). Never indexed.
 */
#[Layout('layouts::shop')]
class Quote extends Component
{
    /** @var array<string, int|string> line key => quantity typed in the stepper */
    public array $quantities = [];

    /** @var list<string> names of products dropped since the page opened */
    public array $dropped = [];

    /** A quantity problem: ['key' => line key, 'message' => text], or null. */
    public ?array $lineError = null;

    /** Polite status text (removed, cleared), read by screen readers. */
    public string $status = '';

    /**
     * Set by mount() and every action: render() then puts the stored quantities back into the steppers. A request
     * that only updates a stepper's typed value (wire:model) leaves it as typed.
     */
    private bool $resyncQuantities = false;

    public function mount(): void
    {
        $this->resyncQuantities = true;
    }

    public function increment(QuoteList $quoteList, string $key): void
    {
        $this->changeQty($quoteList, $key, min(QuoteList::MAX_QTY, (int) ($this->quantities[$key] ?? 0) + 1));
    }

    /**
     * One less; at 1 nothing changes (Remove takes a line off).
     */
    public function decrement(QuoteList $quoteList, string $key): void
    {
        $this->changeQty($quoteList, $key, max(QuoteList::MIN_QTY, (int) ($this->quantities[$key] ?? 0) - 1));
    }

    /**
     * The quantity typed into a stepper (wire:model, sent on change).
     */
    public function saveQty(QuoteList $quoteList, string $key): void
    {
        $typed = trim((string) ($this->quantities[$key] ?? ''));

        $this->changeQty($quoteList, $key, ctype_digit($typed) ? (int) $typed : 0);
    }

    public function remove(QuoteList $quoteList, string $key, string $name = ''): void
    {
        $quoteList->remove($key);
        $this->lineError = null;
        $this->resyncQuantities = true;
        $this->status = __('shop.quote_page.removed', ['name' => $name]);
        $this->notifyHeader($quoteList);
        $this->dispatch('shop-quote-focus-title');
    }

    public function clear(QuoteList $quoteList): void
    {
        $quoteList->clear();
        $this->lineError = null;
        $this->resyncQuantities = true;
        $this->status = __('shop.quote_page.cleared');
        $this->notifyHeader($quoteList);
        $this->dispatch('shop-quote-focus-title');
    }

    public function render(QuoteList $quoteList): View
    {
        $summary = $quoteList->summary();
        $this->dropped = array_values(array_unique([...$this->dropped, ...$summary->dropped]));
        if ($this->resyncQuantities || $summary->dropped !== []) {
            $this->syncQuantities($summary);
        }

        if ($summary->dropped !== []) {
            $this->notifyHeader($quoteList);
        }

        return view('livewire.shop.quote', [
            'summary' => $summary,
            'productLines' => array_values(array_filter($summary->lines, fn ($line): bool => ! $line->isSaas())),
            'saasLines' => array_values(array_filter($summary->lines, fn ($line): bool => $line->isSaas())),
        ])->title(__('shop.quote_page.title'))
            ->layoutData(['seo' => [
                'description' => __('shop.meta.description'),
                'robots' => 'noindex, follow',
            ]]);
    }

    private function changeQty(QuoteList $quoteList, string $key, int $qty): void
    {
        $this->lineError = null;
        $this->resyncQuantities = true;

        try {
            $quoteList->setQty($key, $qty);
        } catch (ValidationException $exception) {
            $this->lineError = ['key' => $key, 'message' => (string) collect($exception->errors())->flatten()->first()];

            return;
        }

        $this->notifyHeader($quoteList);
    }

    /**
     * Steppers always show the stored quantities (a refused value goes back to it; the error says why).
     */
    private function syncQuantities(QuoteListSummary $summary): void
    {
        $quantities = [];

        foreach ($summary->lines as $line) {
            if ($line->isSaas()) {
                continue;
            }

            $quantities[$line->key] = $line->qty;
        }

        $this->quantities = $quantities;
    }

    private function notifyHeader(QuoteList $quoteList): void
    {
        $this->dispatch('shop-quote-updated', ok: true, count: $quoteList->count(), ids: $quoteList->productIds(), message: '', added: null);
    }
}
