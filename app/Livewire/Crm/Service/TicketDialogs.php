<?php

namespace App\Livewire\Crm\Service;

use App\Enums\CompanyStatus;
use App\Enums\ServiceApprovalMethod;
use App\Enums\ServiceBilling;
use App\Enums\ServiceItemKind;
use App\Enums\ServiceNotice;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Jobs\NotifyClientOfServiceTicket;
use App\Livewire\Crm\Service\Concerns\ServiceTicketActions;
use App\Models\Product;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Payments\CreditPosition;
use App\Services\Pricing\PriceResolver;
use App\Services\ServiceTickets\ServiceSettings;
use App\Services\Settings\CompanyDetails;
use Illuminate\Support\Js;

/**
 * The x-crm.confirm-modal calls of a ticket's commands (spec screens 7–10): one method per dialog returns the
 * $store.confirm.ask(...) expression, the config built here so the views stay declarative. Every action is re-checked
 * by ServiceTicketWorkflow.
 */
class TicketDialogs
{
    /**
     * @param  array<string, mixed>  $config
     */
    public static function ask(array $config, string $action, string $atClick = ''): string
    {
        return '$store.confirm.ask(Object.assign('.Js::from($config + ['busy' => __('crm.confirm.working')]).', { action: (input) => '.$action.' }'.$atClick.'))';
    }

    /**
     * QA retest M1: the diagnosis field of "Ish bajarildi…" / "Sinovni yakunlash…" starts from the text on the page at
     * click time (wire:model is deferred, so the server still has the old text), else the saved one (quick view).
     */
    private static function diagnosisAtClick(): string
    {
        return ", (() => { const field = document.getElementById('diagnosis'); return field ? { reasonValue: field.value } : {}; })()";
    }

    public static function assign(ServiceTicket $ticket): string
    {
        $options = ServiceTicketActions::technicianOptions($ticket)->prepend(['value' => '', 'label' => __('service_ui.assign.pick')])->values()->all();

        return self::ask([
            'title' => __('service_ui.assign.title', ['number' => $ticket->number]),
            'confirm' => __('service_ui.assign.confirm'),
            'selects' => [[
                'name' => 'technician', 'label' => __('service_ui.fields.technician'), 'value' => (string) ($ticket->technician_id ?? ''), 'options' => $options,
                'required' => true, 'requiredError' => __('service_ui.assign.required'),
                'hint' => $ticket->technician_id !== null ? __('service_ui.assign.current', ['name' => $ticket->technician?->name ?? '—']) : null,
            ]],
        ], '$wire.assignTechnician(input.selects.technician ?? \'\')');
    }

    public static function reschedule(ServiceTicket $ticket): string
    {
        $at = $ticket->scheduled_at?->copy()->setTimezone((string) config('app.timezone'));
        $addresses = $ticket->company?->addresses()->get()->map(fn ($address): array => ['value' => (string) $address->id, 'label' => $address->address])->all() ?? [];
        $current = (string) ($ticket->site_address_id ?? 'other');
        $technicians = ServiceTicketActions::technicianOptions($ticket)->all();

        return self::ask([
            'title' => __('service_ui.reschedule.title', ['number' => $ticket->number]),
            'confirm' => __('service_ui.reschedule.confirm'),
            'inputs' => [
                ['name' => 'date', 'label' => __('service_ui.fields.visit_date'), 'type' => 'date', 'value' => $at?->format('Y-m-d') ?? '', 'required' => true],
                ['name' => 'time', 'label' => __('service_ui.fields.visit_time'), 'type' => 'time', 'value' => $at?->format('H:i') ?? '', 'required' => true],
                ['name' => 'address', 'label' => __('service_ui.fields.other_address'), 'value' => $ticket->site_address_id === null ? (string) $ticket->site_address_text : '', 'hint' => __('service_ui.reschedule.address_hint')],
            ],
            'selects' => [
                ['name' => 'address', 'label' => __('service_ui.fields.site_address'), 'value' => $current, 'options' => [...$addresses, ['value' => 'other', 'label' => __('service_ui.fields.other_address')]]],
                ['name' => 'technician', 'label' => __('service_ui.fields.technician'), 'value' => (string) ($ticket->technician_id ?? ''), 'options' => $technicians],
            ],
            'reason' => 'optional',
            'reasonLabel' => __('service_ui.reschedule.reason'),
        ], '$wire.rescheduleVisit(input.inputs, input.selects.address === \'other\' ? \'\' : input.selects.address, input.selects.technician ?? \'\', input.reason)');
    }

    /**
     * @param  list<array{name: string, qty: float, total: float, billable: bool}>|null  $draft  the page's unsaved lines
     *                                                                                           (saved first by the command)
     */
    public static function sendEstimate(ServiceTicket $ticket, User $viewer, ?array $draft = null): string
    {
        $lines = collect($draft ?? $ticket->items->map(fn ($item): array => ['name' => $item->name, 'qty' => (float) $item->qty, 'total' => (float) $item->line_total, 'billable' => (bool) $item->is_billable])->all());
        $billable = $lines->where('billable', true);
        $free = $lines->where('billable', false);
        $total = (float) $billable->sum('total');

        return self::ask([
            'title' => __('service_ui.estimate.title'),
            'body' => __('service_ui.estimate.body'),
            'confirm' => __('service_ui.estimate.confirm'),
            'summary' => [
                ...$billable->map(fn (array $line): array => [$line['name'].' × '.OfferDocument::quantity($line['qty']), OfferDocument::money($line['total'])])->values()->all(),
                [__('service_ui.estimate.client_pays'), OfferDocument::money($total).' '.__('crm.documents.currency')],
            ],
            'warningTitle' => self::moneyWarningTitle($ticket),
            'warnings' => self::moneyWarnings($ticket),
            'note' => trim(($draft !== null ? __('service_ui.estimate.unsaved_saved_first').' ' : '')
                .($free->isEmpty() ? '' : __('service_ui.estimate.free_lines', ['lines' => $free->map(fn (array $line): string => $line['name'].' '.OfferDocument::money($line['total']))->implode(', ')]))) ?: null,
            'preview' => self::preview($ticket, ServiceNotice::Estimate, $total),
        ], '$wire.sendEstimate()');
    }

    public static function approve(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.approve.title', ['amount' => OfferDocument::money((float) $ticket->estimate_total)]),
            'confirm' => __('service_ui.approve.confirm'),
            ...self::whoAndHow($ticket),
            'note' => __('service_ui.approve.note'),
            'warningTitle' => self::moneyWarningTitle($ticket),
            'warnings' => self::moneyWarnings($ticket),
        ], '$wire.recordApproval(String(input.choice ?? \'\'), input.inputs, input.selects.method, input.reason)');
    }

    public static function refuse(ServiceTicket $ticket): string
    {
        $fee = ServiceSettings::diagnosisProduct();
        $feeText = ServiceSettings::feeText($ticket->language);

        return self::ask([
            'title' => __('service_ui.refuse.title'),
            'body' => __('service_ui.refuse.body', ['lines' => $ticket->items->pluck('name')->implode(', ') ?: '—']),
            'confirm' => __('service_ui.refuse.confirm'),
            ...self::whoAndHow($ticket),
            'optionsLabel' => __('service_ui.refuse.who'),
            'checks' => $fee === null ? null : [['value' => 'fee', 'label' => self::feeLabel($ticket, $fee)]],
            'checksLabel' => $fee === null ? '' : ($feeText !== null ? __('service_ui.refuse.fee_announced', ['text' => $feeText]) : __('service_ui.refuse.fee_not_announced')),
            'checked' => $fee !== null && ServiceSettings::feeAnnounced($ticket->language) ? ['fee'] : [],
            'note' => $ticket->isOnSite() ? __('service_ui.refuse.note_visit') : __('service_ui.refuse.note'),
        ], '$wire.recordRefusal(String(input.choice ?? \'\'), input.inputs, input.selects.method, input.reason, input.checks)');
    }

    public static function reopenEstimate(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.reopen.title'),
            'body' => __('service_ui.reopen.body', ['amount' => OfferDocument::money((float) $ticket->estimate_total)]),
            'confirm' => __('service_ui.reopen.confirm'),
        ], '$wire.reopenEstimate()');
    }

    /**
     * @param  float|null  $draftTotal  the billable total of the page's unsaved lines (saved first by the command)
     */
    public static function workDone(ServiceTicket $ticket, ?float $draftTotal = null): string
    {
        $options = collect([ServiceResolution::Repaired, ServiceResolution::NotRepairable, ServiceResolution::Replaced])
            ->map(fn (ServiceResolution $resolution): array => ['value' => $resolution->value, 'label' => $resolution->label(), 'hint' => __('service_ui.work_done.hints.'.$resolution->value)])->all();

        return self::ask([
            'title' => __('service_ui.work_done.title'),
            'confirm' => __('service_ui.work_done.confirm'),
            'options' => $options,
            'optionsLabel' => __('service_ui.work_done.result'),
            'reason' => 'required',
            'reasonLabel' => __('service_ui.work_done.diagnosis'),
            'reasonValue' => (string) $ticket->diagnosis,
            'summary' => $ticket->isPaid() ? [
                [__('service_ui.estimate.client_pays'), OfferDocument::money($draftTotal ?? (float) $ticket->total)],
                [__('service_ui.estimate.approved'), $ticket->approved_total === null ? '—' : OfferDocument::money((float) $ticket->approved_total)],
            ] : [],
            'note' => trim(($draftTotal !== null ? __('service_ui.estimate.unsaved_saved_first').' ' : '')
                .($ticket->isOnSite() ? '' : (self::hasTelegram($ticket) ? __('service_ui.work_done.notice') : __('service_ui.no_telegram')))) ?: null,
        ], '$wire.workDone(String(input.choice ?? \'\'), input.reason)', self::diagnosisAtClick());
    }

    public static function finishTest(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.finish_test.title'),
            'confirm' => __('service_ui.finish_test.confirm'),
            'options' => [
                ['value' => 'passed', 'label' => __('service.resolutions.test_passed'), 'hint' => __('service_ui.finish_test.passed_hint')],
                ['value' => 'failed', 'label' => __('service.resolutions.test_failed'), 'hint' => __('service_ui.finish_test.failed_hint')],
            ],
            'optionsLabel' => __('service_ui.work_done.result'),
            'reason' => 'required',
            'reasonLabel' => __('service_ui.finish_test.description'),
            'reasonValue' => (string) $ticket->diagnosis,
        ], '$wire.finishTest(String(input.choice ?? \'\'), input.reason)', self::diagnosisAtClick());
    }

    public static function backToWork(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.back_to_work.title'),
            'body' => __('service_ui.back_to_work.body'),
            'confirm' => __('service_ui.back_to_work.confirm'),
            'reason' => 'required',
            'reasonLabel' => __('service_ui.back_to_work.reason'),
        ], '$wire.backToWork(input.reason)');
    }

    public static function handOver(ServiceTicket $ticket, int $photos = 0): string
    {
        $parts = $ticket->items->where('kind', ServiceItemKind::Part)->count();

        return self::ask([
            'title' => __('service_ui.handover.title'),
            'confirm' => __('service_ui.handover.confirm'),
            'inputs' => [[
                'name' => 'recipient', 'label' => __('service_ui.handover.recipient'), 'value' => (string) $ticket->contact?->name,
                'required' => $ticket->company_id !== null, 'requiredError' => __('service_ui.handover.recipient_required'), 'hint' => __('service_ui.handover.recipient_hint'),
            ]],
            'note' => trim(($photos > 0 ? trans_choice('service_ui.handover.photos_count', $photos, ['count' => $photos]).' ' : __('service_ui.handover.photos_hint').' ')
                .($parts > 0 ? __('service_ui.handover.parts_note', ['count' => $parts]) : '')),
            'warningTitle' => $ticket->isPaid() && $ticket->activeInvoice() === null && (float) $ticket->total > 0 ? __('service_ui.handover.no_invoice', ['amount' => OfferDocument::money((float) $ticket->total)]) : null,
        ], '$wire.handOver(input.inputs)');
    }

    public static function closeVisit(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.close_visit.title'),
            'confirm' => __('service_ui.close_visit.confirm'),
            'inputs' => [['name' => 'confirmed_by', 'label' => __('service_ui.close_visit.confirmed_by'), 'hint' => __('service_ui.close_visit.hint')]],
        ], '$wire.closeVisit(input.inputs)');
    }

    public static function cancel(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.cancel.title', ['number' => $ticket->number]),
            'body' => $ticket->isOnSite() || $ticket->isPreSale() ? __('service_ui.cancel.body') : __('service_ui.cancel.body_unit'),
            'confirm' => __('service_ui.cancel.confirm'),
            'cancel' => __('service_ui.cancel.back'),
            'tone' => 'danger',
            'reason' => 'required',
            'reasonLabel' => __('service_ui.cancel.reason'),
        ], '$wire.cancelTicket(input.reason)');
    }

    public static function billing(ServiceTicket $ticket): string
    {
        $options = collect(ServiceTicketActions::billingChoices($ticket))
            ->map(fn (ServiceBilling $billing): array => ['value' => $billing->value, 'label' => $billing->label(), 'hint' => __('service_ui.billing.hints.'.$billing->value)])->all();

        return self::ask([
            'title' => __('service_ui.billing.title'),
            'body' => __('service_ui.billing.current', ['billing' => $ticket->billing->label(), 'rule' => ($ticket->billing_at_intake ?? $ticket->billing)->label()]),
            'confirm' => __('service_ui.billing.confirm'),
            'options' => $options,
            'optionsLabel' => __('service_ui.billing.new'),
            'reason' => 'required',
            'reasonLabel' => __('service_ui.billing.reason'),
            'note' => __('service_ui.billing.note'),
        ], '$wire.changeBilling(String(input.choice ?? \'\'), input.reason)');
    }

    public static function reviewOverride(ServiceTicket $ticket): string
    {
        return self::ask([
            'title' => __('service_ui.override.title', ['number' => $ticket->number]),
            'body' => $ticket->warranty_override_reason ?? __('service_ui.override.lines'),
            'confirm' => __('service_ui.override.confirm'),
            'reason' => 'optional',
            'reasonLabel' => __('service_ui.override.comment'),
        ], '$wire.reviewOverride(input.reason)');
    }

    /**
     * Contacts as radio options (+ another person), the method and a comment (screens 7B / 7C).
     *
     * @return array<string, mixed>
     */
    private static function whoAndHow(ServiceTicket $ticket): array
    {
        $contacts = $ticket->company?->contacts()->orderBy('name')->get() ?? collect();
        $options = $contacts->map(fn (User $contact): array => [
            'value' => (string) $contact->id,
            'label' => $contact->name,
            'hint' => collect([$contact->pivot?->position, $contact->phone ? (CompanyDetails::formatPhone($contact->phone) ?? $contact->phone) : null])->filter()->implode(' · '),
            'badge' => $contact->id === $ticket->contact_id ? __('service_ui.approve.brought') : null,
        ])->push(['value' => 'other', 'label' => __('service_ui.approve.other'), 'hint' => __('service_ui.approve.other_hint')])->values()->all();
        $methods = collect(ServiceApprovalMethod::cases())->map(fn (ServiceApprovalMethod $method): array => ['value' => $method->value, 'label' => $method->label()])->all();

        return [
            'options' => $options,
            'optionsLabel' => __('service_ui.approve.who'),
            'choice' => (string) ($ticket->contact_id ?? $options[0]['value']),
            'focusChoice' => true,
            'inputs' => [['name' => 'name', 'label' => __('service_ui.approve.other_name'), 'showFor' => 'other', 'required' => true, 'requiredError' => __('service_ui.approve.other_name_required')]],
            'selects' => [['name' => 'method', 'label' => __('service_ui.approve.how'), 'value' => $ticket->isOnSite() ? ServiceApprovalMethod::InPerson->value : ServiceApprovalMethod::Phone->value, 'options' => $methods]],
            'reason' => 'optional',
            'reasonLabel' => __('service_ui.approve.comment'),
        ];
    }

    /**
     * "Diagnostika haqi olinsin — 150 000 soʻm" (the client's price for the fee product).
     */
    private static function feeLabel(ServiceTicket $ticket, Product $fee): string
    {
        $price = app(PriceResolver::class)->resolveMany($ticket->company, [[$fee, 1]])[0]->unitPrice;

        return __('service_ui.refuse.fee', ['name' => $fee->name, 'amount' => OfferDocument::money((float) $price)]);
    }

    private static function moneyWarningTitle(ServiceTicket $ticket): ?string
    {
        return self::moneyWarnings($ticket) === [] ? null : __('service_ui.money.title');
    }

    /**
     * Blocked client, overdue invoices, exposure over the limit: a warning, never a block (R9).
     *
     * @return list<string>
     */
    public static function moneyWarnings(ServiceTicket $ticket): array
    {
        if ($ticket->company === null) {
            return [];
        }

        $position = CreditPosition::for($ticket->company);
        $warnings = [];

        if ($ticket->company->status === CompanyStatus::Blocked) {
            $warnings[] = __('service_ui.money.blocked');
        }

        foreach ($position['overdue'] as $invoice) {
            $warnings[] = __('service_ui.money.overdue', ['number' => $invoice->number, 'amount' => OfferDocument::money($invoice->remaining()), 'days' => $invoice->overdueDays()]);
        }

        if ($position['over_limit']) {
            $warnings[] = __('service_ui.money.over_limit', ['exposure' => OfferDocument::money($position['exposure']), 'limit' => OfferDocument::money((float) $position['limit'])]);
        }

        return $warnings;
    }

    /**
     * @return array<string, string>|null
     */
    private static function preview(ServiceTicket $ticket, ServiceNotice $notice, float $amount): ?array
    {
        $contact = $ticket->contact;

        if ($contact === null || ! $contact->hasTelegram()) {
            return ['label' => __('service_ui.no_telegram_label'), 'text' => __('service_ui.no_telegram_call', ['phone' => $contact?->phone ?? '—'])];
        }

        $copy = $ticket->replicate();
        $copy->number = $ticket->number;
        $copy->estimate_total = $amount;
        $copy->setRelation('equipment', $ticket->equipment);

        return [
            'label' => __('service_ui.preview_label', ['name' => $contact->name, 'locale' => $contact->preferredLocale()]),
            'text' => strip_tags(NotifyClientOfServiceTicket::text($copy, $notice, $contact)),
        ];
    }

    private static function hasTelegram(ServiceTicket $ticket): bool
    {
        return (bool) $ticket->contact?->hasTelegram();
    }

    public static function statusIs(ServiceTicket $ticket, ServiceTicketStatus ...$statuses): bool
    {
        return in_array($ticket->status, $statuses, true);
    }
}
