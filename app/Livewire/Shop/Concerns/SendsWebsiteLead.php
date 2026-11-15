<?php

namespace App\Livewire\Shop\Concerns;

use App\Enums\LeadKind;
use App\Services\Leads\WebsiteLeadIntake;
use App\Services\Shop\QuoteRequest;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * What every shop lead form shares (S5): name, phone, consent, the honeypot (QuoteRequest::HONEYPOT, off-screen) and
 * the "sent" state. sendLead() hands the form to WebsiteLeadIntake; errors come back keyed by field for the linked
 * summary (the view focuses it on "shop-form-errors"), success shows the form's thank-you box ("shop-form-sent").
 * The page the form was opened on is kept from the first render (a Livewire update request has no page URL).
 */
trait SendsWebsiteLead
{
    public string $name = '';

    public string $phone = '';

    public bool $consent = false;

    /** Honeypot (QuoteRequest::HONEYPOT): people never see or reach it. */
    public string $website = '';

    public bool $sent = false;

    #[Locked]
    public string $page = '';

    public function mountSendsWebsiteLead(): void
    {
        $this->page = '/'.ltrim(request()->path(), '/');
    }

    /**
     * The form's own fields for WebsiteLeadIntake::submit().
     *
     * @return array<string, mixed>
     */
    abstract protected function leadFields(): array;

    /**
     * The DOM id prefix of the form (error summary, success box).
     */
    abstract protected function formId(): string;

    protected function sendLead(LeadKind $kind): void
    {
        $this->resetErrorBag();

        try {
            app(WebsiteLeadIntake::class)->submit($kind, [
                ...$this->leadFields(),
                'name' => $this->name,
                'phone' => $this->phone,
                'consent' => $this->consent,
                QuoteRequest::HONEYPOT => $this->website,
            ], (string) request()->ip(), app()->getLocale(), $this->page);
        } catch (ValidationException $exception) {
            $this->showErrors($exception);

            return;
        }

        $this->sent = true;
        $this->dispatch('shop-form-sent', form: $this->formId());
    }

    protected function showErrors(ValidationException $exception): void
    {
        $this->setErrorBag(new MessageBag($exception->errors()));
        $this->dispatch('shop-form-errors', form: $this->formId());
    }

    /**
     * Start over after a sent form (the modal opened again): the contact details stay, the rest is cleared.
     */
    public function again(): void
    {
        $this->reset(['consent', 'website', ...$this->resettableFields()]);
        $this->sent = false;
        $this->resetErrorBag();
    }

    /**
     * The form's own properties cleared by again().
     *
     * @return list<string>
     */
    abstract protected function resettableFields(): array;
}
