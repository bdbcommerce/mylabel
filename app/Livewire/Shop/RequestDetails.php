<?php

namespace App\Livewire\Shop;

use App\Enums\ContactPreference;
use App\Enums\OfferDeliveryChoice;
use App\Enums\UzRegion;
use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteRequest;
use App\Services\Shop\Storefront;
use Illuminate\Contracts\View\View;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Request details (/quote/request, step 2 of 3; mockup section 8a; S4, user 2026-10-31): company (name, STIR optional),
 * contact (name, phone +998, phone call / Telegram), delivery (to an address = region + address, pick-up from the
 * Company details address, or agree with the manager), comment and consent, beside the list's estimate. Submitting
 * hands everything to App\Services\Shop\QuoteRequest::submit(), which validates, throttles and creates the numbered
 * draft offer; errors come back keyed by field and are shown in a role=alert summary that takes focus, linked to
 * aria-described inline messages. A filled honeypot (QuoteRequest::HONEYPOT, off-screen, never focusable) gets the
 * service's fake success. On success the result is kept in the session (SESSION_KEY) and the Sent page shows it.
 * An empty list sends the visitor back to the Quote List. Never indexed.
 */
#[Layout('layouts::shop')]
class RequestDetails extends Component
{
    /** The Sent page reads the last result from here (QuoteRequestResult::toArray()). */
    public const SESSION_KEY = 'shop.quote_sent';

    public string $company_name = '';

    public string $stir = '';

    public string $name = '';

    public string $phone = '';

    public string $contact_preference = 'phone';

    public string $delivery = '';

    public string $region = '';

    public string $address = '';

    public string $note = '';

    public bool $consent = false;

    /** Honeypot (QuoteRequest::HONEYPOT): people never see or reach it. */
    public string $website = '';

    /** @var list<string> names of products dropped since the page opened */
    public array $dropped = [];

    public function mount(QuoteList $quoteList): void
    {
        if ($quoteList->isEmpty()) {
            $this->redirect(route('shop.quote'));
        }
    }

    public function submit(QuoteRequest $quoteRequest): void
    {
        $this->resetErrorBag();

        try {
            $result = $quoteRequest->submit([
                'name' => $this->name,
                'phone' => $this->phone,
                'company_name' => $this->company_name,
                'stir' => $this->stir,
                'delivery' => $this->delivery,
                'region' => $this->region,
                'address' => $this->address,
                'contact_preference' => $this->contact_preference,
                'note' => $this->note,
                'consent' => $this->consent,
                QuoteRequest::HONEYPOT => $this->website,
            ], (string) request()->ip(), app()->getLocale());
        } catch (ValidationException $exception) {
            $this->setErrorBag(new MessageBag($exception->errors()));
            $this->dispatch('shop-request-errors');

            return;
        }

        session()->put(self::SESSION_KEY, $result->toArray());
        $this->redirect(route('shop.quote.sent'));
    }

    public function render(QuoteList $quoteList, Storefront $storefront): View
    {
        $summary = $quoteList->summary();
        $this->dropped = array_values(array_unique([...$this->dropped, ...$summary->dropped]));

        return view('livewire.shop.request-details', [
            'summary' => $summary,
            'regions' => UzRegion::cases(),
            'deliveries' => OfferDeliveryChoice::cases(),
            'contactPreferences' => ContactPreference::cases(),
            'pickupAddress' => $storefront->company()->get('address'),
        ])->title(__('shop.request_page.title'))
            ->layoutData(['seo' => [
                'description' => __('shop.meta.description'),
                'robots' => 'noindex, follow',
            ]]);
    }
}
