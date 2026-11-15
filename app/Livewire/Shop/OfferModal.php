<?php

namespace App\Livewire\Shop;

use App\Enums\ContactPreference;
use App\Enums\LeadKind;
use App\Enums\OfferDeliveryChoice;
use App\Livewire\Shop\Concerns\SendsWebsiteLead;
use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * "Get a commercial offer" modal (S5, user 2026-11-04; mockup #modal-offer), in every shop page's layers and opened
 * by any [data-shop-open="offer"] button (shopShell). Fields: name, phone, company name and STIR (optional), what the
 * visitor needs, consent, and "include the Quote List items" (shown while the list has items, ticked by default).
 *
 * - Ticked with items: the S4 Quote List request (QuoteRequest::submit(): same matching, pending registration, lead,
 *   spam limits and staff notice) with delivery "agree with the manager", contact by phone and the text as the
 *   comment; then the Sent page with the real number. The text is optional here (the list is the request).
 * - Otherwise: a Lead "offer request" with the visitor's text (WebsiteLeadIntake); the modal shows a thank-you.
 */
class OfferModal extends Component
{
    use SendsWebsiteLead;

    public string $company = '';

    public string $stir = '';

    public string $need = '';

    public bool $include = true;

    public function submit(QuoteList $quoteList, QuoteRequest $quoteRequest): void
    {
        if (! $this->include || $quoteList->isEmpty()) {
            $this->sendLead(LeadKind::OfferRequest);

            return;
        }

        $this->resetErrorBag();

        try {
            $result = $quoteRequest->submit([
                'name' => $this->name,
                'phone' => $this->phone,
                'company_name' => $this->company,
                'stir' => $this->stir,
                'delivery' => OfferDeliveryChoice::Agree->value,
                'contact_preference' => ContactPreference::Phone->value,
                'note' => $this->need,
                'consent' => $this->consent,
                QuoteRequest::HONEYPOT => $this->website,
            ], (string) request()->ip(), app()->getLocale());
        } catch (ValidationException $exception) {
            // The Quote List request names its fields after Request details; this form calls them company / need.
            $errors = [];

            foreach ($exception->errors() as $field => $messages) {
                $errors[match ($field) {
                    'company_name' => 'company',
                    'note' => 'need',
                    default => $field,
                }] = $messages;
            }

            $this->showErrors(ValidationException::withMessages($errors));

            return;
        }

        session()->put(RequestDetails::SESSION_KEY, $result->toArray());
        $this->redirect(route('shop.quote.sent'));
    }

    protected function leadFields(): array
    {
        return ['need' => $this->need, 'company' => $this->company, 'stir' => $this->stir];
    }

    protected function formId(): string
    {
        return 'om';
    }

    protected function resettableFields(): array
    {
        return ['need', 'include'];
    }

    public function render(): View
    {
        return view('livewire.shop.offer-modal');
    }
}
