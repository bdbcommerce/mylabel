<?php

namespace App\Services\ServiceTickets;

use App\Enums\ClientInvoiceStatus;
use App\Enums\CompanyStatus;
use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\ClientInvoice;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\OfferDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * What a service ticket's screens show for one viewer (spec §0.1, §3, §4): the status label per type, the flags, the
 * "next step" line and which commands may be rendered. The workflow re-checks every command on the server; this only
 * decides what is drawn (actions a role can't perform are not rendered).
 */
class TicketView
{
    /**
     * The badge label (spec §10 label map): pre-sale diagnosing = "Sinov", on-site ready = "Ish bajarildi".
     */
    public static function statusLabel(ServiceTicket $ticket, bool $short = false): string
    {
        return match (true) {
            $ticket->isPreSale() && $ticket->status === ServiceTicketStatus::Diagnosing => __('service_ui.status.testing'),
            $ticket->isOnSite() && $ticket->status === ServiceTicketStatus::Ready => __('service_ui.status.work_done'),
            $short && $ticket->status === ServiceTicketStatus::AwaitingParts => __('service_ui.status.parts_short'),
            default => $ticket->status->label(),
        };
    }

    public static function typeShort(ServiceTicket $ticket): string
    {
        return __('service_ui.type_short.'.$ticket->type->value);
    }

    /**
     * The flags next to the status (spec §0.1): [label, tone].
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function flags(ServiceTicket $ticket, User $viewer, bool $overdue = false): array
    {
        $flags = [];
        $flagDays = (int) config('crm.service.parts_waiting_flag_days', 14);

        if ($ticket->status === ServiceTicketStatus::AwaitingParts) {
            $since = $ticket->relationLoaded('items') ? $ticket->items->whereNotNull('short_since')->min('short_since') : $ticket->items()->whereNotNull('short_since')->min('short_since');

            if ($since !== null) {
                $days = (int) Carbon::parse($since)->startOfDay()->diffInDays(today());
                $flags[] = [__('service_ui.flags.parts_days', ['days' => $days]), $days >= $flagDays ? 'bad' : 'warn'];
            }
        }

        if ($ticket->status === ServiceTicketStatus::AwaitingApproval && $ticket->approved_total !== null && (float) $ticket->estimate_total > (float) $ticket->approved_total) {
            $flags[] = [__('service_ui.flags.reapproval', ['amount' => OfferDocument::money((float) $ticket->estimate_total - (float) $ticket->approved_total)]), 'warn'];
        }

        if ($ticket->company?->status === CompanyStatus::Blocked) {
            $flags[] = [__('service_ui.flags.blocked'), 'bad'];
        }

        if ($overdue) {
            $flags[] = [__('service_ui.flags.overdue'), 'bad'];
        }

        if ($ticket->hasUnreviewedOverride() && (Gate::forUser($viewer)->allows('admin-only') || $viewer->can('service-tickets.assign'))) {
            $flags[] = [self::overrideLabel($ticket), 'warn'];
        }

        if ($ticket->isOnSite() && $ticket->scheduled_at !== null && $ticket->isOpen()) {
            $late = $ticket->status === ServiceTicketStatus::New && $ticket->scheduled_at->isPast();
            $flags[] = [$late ? __('service_ui.flags.late') : $ticket->scheduled_at->copy()->setTimezone((string) config('app.timezone'))->format('d.m · H:i'), $late ? 'bad' : 'info'];
        }

        if ($viewer->can('client-invoices.view') && $ticket->isPaid() && in_array($ticket->status, [ServiceTicketStatus::Ready, ServiceTicketStatus::Closed], true)
            && (float) $ticket->total > 0 && ! $ticket->clientInvoices()->where('status', '!=', ClientInvoiceStatus::Cancelled)->exists()) {
            $flags[] = [__('service_ui.flags.no_invoice'), 'warn'];
        }

        if ($ticket->source_goods_receipt_id !== null && $ticket->isOpen()) {
            $flags[] = [__('service_ui.flags.from_receipt', ['number' => $ticket->sourceGoodsReceipt?->number ?? '—']), 'muted'];
        }

        return $flags;
    }

    /**
     * The override flag (spec §0.1): "Istisno: pullik → kafolat" for a billing change, "Istisno: qator" for a line
     * the client doesn't pay on a paid ticket.
     */
    public static function overrideLabel(ServiceTicket $ticket): string
    {
        if ($ticket->warranty_override_reason !== null && $ticket->billing_at_intake !== null && $ticket->billing_at_intake !== $ticket->billing) {
            return __('service_ui.flags.override_billing', ['from' => mb_strtolower($ticket->billing_at_intake->label()), 'to' => mb_strtolower($ticket->billing->label())]);
        }

        return $ticket->warranty_override_reason !== null ? __('service_ui.flags.override') : __('service_ui.flags.override_line');
    }

    /**
     * Why the ticket is an exception, for the quick view: the billing reason, else the reasons of the lines the client
     * doesn't pay.
     */
    public static function overrideReason(ServiceTicket $ticket): ?string
    {
        if ($ticket->warranty_override_reason !== null) {
            return $ticket->warranty_override_reason;
        }

        $reasons = $ticket->items->whereNotNull('non_billable_reason')->map(fn ($item): string => $item->name.': «'.$item->non_billable_reason.'»');

        return $reasons->isEmpty() ? null : $reasons->implode('; ');
    }

    /**
     * Disabled-with-reason guards (spec §1): "Smetani yuborish…" needs a diagnosis text and a billable line, "Ish
     * bajarildi…" every serialized part line with its unit. $lines / $diagnosis: the page's unsaved state (saved first
     * by the command), else the ticket's saved lines. The workflow checks the same on the server.
     *
     * @param  list<array<string, mixed>>|null  $lines  kind, is_billable, serialized, equipment_id
     * @return array{send_estimate: ?string, work_done: ?string}
     */
    public static function commandRefusals(ServiceTicket $ticket, ?array $lines = null, ?string $diagnosis = null): array
    {
        $lines ??= $ticket->items->map(fn ($item): array => [
            'kind' => $item->kind->value,
            'is_billable' => (bool) $item->is_billable,
            'serialized' => $item->isGoods() && (bool) $item->product?->is_serialized,
            'equipment_id' => $item->equipment_id,
        ])->all();
        $diagnosis ??= (string) $ticket->diagnosis;
        $missingSerial = collect($lines)->search(fn (array $line): bool => (bool) $line['serialized'] && $line['equipment_id'] === null);

        return [
            'send_estimate' => match (true) {
                trim($diagnosis) === '' => __('service_ui.guards.diagnosis'),
                ! collect($lines)->contains(fn (array $line): bool => (bool) $line['is_billable']) => __('service_ui.guards.billable_line'),
                default => null,
            },
            'work_done' => $missingSerial === false ? null : __('service_ui.guards.serial', ['line' => $missingSerial + 1]),
        ];
    }

    /**
     * Why a read-only viewer can't change the lines while the technician works (the line card's subtitle).
     */
    public static function readOnlyReason(ServiceTicket $ticket, User $viewer): string
    {
        return $viewer->can('service-tickets.assign') && ! Gate::forUser($viewer)->allows('work', $ticket)
            ? __('service_ui.lines.locked_not_yours')
            : __('service_ui.lines.locked_technician');
    }

    /**
     * The "Keyingi qadam" line (spec §3): the next step and who takes it.
     */
    public static function nextStep(ServiceTicket $ticket, User $viewer): ?string
    {
        $mine = Gate::forUser($viewer)->allows('work', $ticket);

        return match ($ticket->status) {
            ServiceTicketStatus::New => $ticket->technician_id === null ? __('service_ui.next.assign') : ($mine ? __('service_ui.next.start.'.$ticket->type->value) : __('service_ui.next.waiting_technician')),
            ServiceTicketStatus::Diagnosing => $ticket->isPreSale() ? __('service_ui.next.finish_test') : ($ticket->isPaid() ? __('service_ui.next.send_estimate') : __('service_ui.next.start_repair')),
            ServiceTicketStatus::AwaitingApproval => __('service_ui.next.call_client', ['amount' => OfferDocument::money((float) $ticket->estimate_total)]),
            ServiceTicketStatus::AwaitingParts => __('service_ui.next.parts'),
            ServiceTicketStatus::InProgress => $ticket->isPreSale() ? __('service_ui.next.finish_test') : __('service_ui.next.work_done'),
            ServiceTicketStatus::Ready => $ticket->isOnSite() ? __('service_ui.next.close_visit') : ($ticket->company_id === null ? __('service_ui.next.close_internal') : __('service_ui.next.hand_over')),
            default => null,
        };
    }

    /**
     * Whether "Create invoice" may be drawn for this viewer (finance, admin; the workflow re-checks the rules).
     */
    public static function canInvoice(ServiceTicket $ticket, User $viewer): bool
    {
        return $viewer->can('create', ClientInvoice::class) && $ticket->activeInvoice() === null
            && app(InvoiceBilling::class)->ticketRefusal($ticket) === null;
    }

    /**
     * Lines are edited by the technician (or an admin) in diagnosing / in progress / waiting for parts, before any
     * invoice exists (C3, §8 default 4).
     */
    public static function linesEditable(ServiceTicket $ticket, User $viewer): bool
    {
        return in_array($ticket->status, [ServiceTicketStatus::Diagnosing, ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts], true)
            && Gate::forUser($viewer)->allows('work', $ticket) && $ticket->activeInvoice() === null;
    }

    /**
     * Why the lines are locked, for the line card's subtitle.
     */
    public static function lockReason(ServiceTicket $ticket): ?string
    {
        $invoice = $ticket->activeInvoice();

        return match (true) {
            $invoice !== null => __('service_ui.lines.locked_invoice', ['number' => $invoice->displayNumber()]),
            $ticket->status === ServiceTicketStatus::AwaitingApproval => __('service_ui.lines.locked_approval'),
            $ticket->status === ServiceTicketStatus::Ready => __('service_ui.lines.locked_ready'),
            $ticket->status === ServiceTicketStatus::New => __('service_ui.lines.locked_new'),
            in_array($ticket->status, [ServiceTicketStatus::Closed, ServiceTicketStatus::Cancelled], true) => __('service_ui.lines.locked_closed'),
            default => null,
        };
    }

    /**
     * The warranty result in plain words (spec screen 3 / the intake receipt).
     *
     * @return array{0: string, 1: string} [text, tone ok|bad|warn|muted]
     */
    public static function warrantyResult(?Carbon $until, ServiceTicketType $type = ServiceTicketType::Repair): array
    {
        if ($type === ServiceTicketType::PreSale) {
            return [__('service_ui.warranty.internal'), 'muted'];
        }

        if ($until === null) {
            return [__('service_ui.warranty.unknown'), 'warn'];
        }

        return $until->gte(today())
            ? [__('service_ui.warranty.ok', ['date' => $until->format('d.m.Y')]), 'ok']
            : [__('service_ui.warranty.ended', ['date' => $until->format('d.m.Y')]), 'bad'];
    }

    public static function showsBilling(ServiceBilling $billing): bool
    {
        return $billing !== ServiceBilling::Contract;
    }
}
