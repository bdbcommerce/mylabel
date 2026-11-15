<?php

namespace App\Livewire\Shop;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Request sent (/quote/sent, step 3 of 3; mockup section 8b; S4, user 2026-10-31): the real offer number, the estimated
 * total, how many lines were sent (and how many need a price), products dropped because the shop no longer offers
 * them, and the three next steps. No customer link, no Telegram tracking button, no SMS/email. It reads the visitor's
 * last result from the session (RequestDetails::SESSION_KEY); without one it sends them to the Quote List. Never
 * indexed.
 */
#[Layout('layouts::shop')]
class RequestSent extends Component
{
    /** @var array{offer_number: string, total: int, vat_total: int, line_count: int, price_needed_count: int, dropped: list<string>} */
    public array $result = [];

    public function mount(): void
    {
        $result = session(RequestDetails::SESSION_KEY);

        if (! is_array($result) || ! isset($result['offer_number'])) {
            $this->redirect(route('shop.quote'));

            return;
        }

        $this->result = $result;
    }

    public function render(): View
    {
        return view('livewire.shop.request-sent')
            ->title(__('shop.sent_page.title'))
            ->layoutData(['seo' => [
                'description' => __('shop.meta.description'),
                'robots' => 'noindex, follow',
            ]]);
    }
}
