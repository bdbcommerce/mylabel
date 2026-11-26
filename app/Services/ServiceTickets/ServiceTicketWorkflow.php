<?php

namespace App\Services\ServiceTickets;

use App\Enums\AttachmentKind;
use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\EquipmentManualTask;
use App\Enums\EquipmentStatus;
use App\Enums\EquipmentTestDecision;
use App\Enums\LeadStatus;
use App\Enums\ReservationStatus;
use App\Enums\ServiceApprovalMethod;
use App\Enums\ServiceBilling;
use App\Enums\ServiceNotice;
use App\Enums\ServiceResolution;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyClientOfServiceTicket;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\Lead;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Policies\ServiceTicketPolicy;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\ServicePartsSync;
use App\Services\Pricing\StockAvailability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of service_tickets.status (S14; review §1, spec §3). Per job type:
 *  - workshop repair: new → diagnosing → (paid) awaiting_approval → in_progress | awaiting_parts → ready → closed
 *    (handed over), with "Client refused" → ready (unit returned unrepaired, optional diagnosis fee) and the
 *    re-approval (R7: any increase above the approved total) back to awaiting_approval;
 *  - on-site visit: the same statuses; ready = work done on site, closed by "Close visit" (no slip, Q11);
 *  - pre-sale test: our in-stock unit, internal, no client; the unit is held (reserved) while tested; "Finish test"
 *    records ready and closed in one command (C10); failed → the unit stays held until decided (R12).
 * Cancel (reason) from new / diagnosing / awaiting_approval / awaiting_parts (D) releases every reservation. Every
 * method authorises through ServiceTicketPolicy, runs in one transaction, locks company → ticket → lines (→ unit),
 * re-checks the status inside the lock and writes history through StatusRecorder. Client notices (Q10) are queued
 * after commit with ids only; no Telegram = a "not sent" history row.
 */
class ServiceTicketWorkflow
{
    public function __construct(
        private StatusRecorder $history,
        private ServiceTicketLines $lines,
        private EquipmentRegister $register,
        private StockAvailability $stock,
        private ServiceSlipPhotos $photos,
        private ServicePartsSync $oneC,
    ) {}

    /**
     * Open a ticket (Q3). $input: type, company_id, contact_id, equipment_id or unit (a manual unit, see
     * EquipmentRegister::createManual), reported_fault, accessories, intake_condition, billing + billing_reason (an
     * override of the warranty rule, technical service / admin only, C7), scheduled_at, site_address_id or
     * site_address_text (on-site), technician_id, notes, lead_id (a repair lead, E11).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function open(User $actor, array $input): ServiceTicket
    {
        $lead = filled($input['lead_id'] ?? null) ? Lead::query()->find((int) $input['lead_id']) : null;

        if (filled($input['lead_id'] ?? null) && $lead === null) {
            throw new TransitionNotAllowed(__('service.errors.lead_missing'));
        }

        $lead === null
            ? Gate::forUser($actor)->authorize('create', ServiceTicket::class)
            : Gate::forUser($actor)->authorize('createFromLead', [ServiceTicket::class, $lead]);

        $type = ServiceTicketType::tryFrom((string) ($input['type'] ?? '')) ?? throw TransitionNotAllowed::on('type', __('service.errors.type_required'));

        if ($lead !== null && $type !== ServiceTicketType::Repair && $type !== ServiceTicketType::OnSite) {
            throw TransitionNotAllowed::on('type', __('service.errors.lead_not_repair'));
        }

        if ($type === ServiceTicketType::PreSale) {
            return $this->openPreSale($actor, (int) ($input['equipment_id'] ?? 0), self::text($input['notes'] ?? null, 2000));
        }

        $result = DB::transaction(function () use ($actor, $input, $type, $lead): array {
            $company = $this->lockClient($input['company_id'] ?? null);
            $contact = $this->contactOf($company, $input['contact_id'] ?? null);
            $fault = self::text($input['reported_fault'] ?? null, 2000);

            if ($fault === null) {
                throw TransitionNotAllowed::on('reported_fault', __($type === ServiceTicketType::OnSite ? 'service.errors.task_required' : 'service.errors.fault_required'));
            }

            $unit = $this->intakeUnit($actor, $company, $input, required: $type === ServiceTicketType::Repair);
            [$billing, $auto, $warrantyUntil, $reason] = $this->intakeBilling($actor, $unit, $input);
            $visit = $type === ServiceTicketType::OnSite ? $this->visit($company, $input) : [];
            $technicianId = $this->technician($actor, $input['technician_id'] ?? null);

            try {
                $ticket = ServiceTicket::create([
                    'number' => DocumentSequence::next('service_ticket'),
                    'status' => ServiceTicketStatus::New,
                    'type' => $type,
                    'company_id' => $company->id,
                    'manager_id' => $company->manager_id ?? $actor->id,
                    'created_by' => $actor->id,
                    'equipment_id' => $unit?->id,
                    'technician_id' => $technicianId,
                    'contact_id' => $contact->id,
                    'language' => self::language($contact),
                    'source_lead_id' => $lead?->id,
                    'reported_fault' => $fault,
                    'accessories' => self::text($input['accessories'] ?? null, 2000),
                    'intake_condition' => self::text($input['intake_condition'] ?? null, 2000),
                    'billing' => $billing,
                    'billing_at_intake' => $auto,
                    'warranty_until_at_intake' => $warrantyUntil,
                    'warranty_override_reason' => $reason,
                    'overridden_at' => $reason !== null ? now() : null,
                    'notes' => self::text($input['notes'] ?? null, 2000),
                    'currency' => 'UZS',
                    ...$visit,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->openTicketRefusal($unit);
            }

            $this->history->record($ticket, null, ServiceTicketStatus::New, $actor, $lead !== null ? __('service.history.from_lead', ['id' => $lead->id]) : null, null, array_filter([
                'type' => $type->value,
                'billing' => $billing->value,
                'billing_rule' => $auto->value,
                'override' => $reason,
                'warranty_until' => $warrantyUntil?->toDateString(),
                'unit' => $unit?->serial_number,
                'lead_id' => $lead?->id,
                'technician_id' => $technicianId,
                'client_blocked' => $company->status === CompanyStatus::Blocked ?: null,
            ], fn (mixed $value): bool => $value !== null));

            if ($lead !== null) {
                $this->convertLead($lead, $actor, $company, $ticket);
            }

            return ['ticket' => $ticket];
        });

        $this->notify($result['ticket'], ServiceNotice::Received, $actor);

        return $result['ticket']->fresh();
    }

    /**
     * Pre-sale test of one of our in-stock units (Q3; review §1.3): no client, internal, the unit held.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function openPreSale(User $actor, int $equipmentId, ?string $notes = null): ServiceTicket
    {
        Gate::forUser($actor)->authorize('create', ServiceTicket::class);

        return DB::transaction(function () use ($actor, $equipmentId, $notes): ServiceTicket {
            $unit = Equipment::query()->whereKey($equipmentId)->lockForUpdate()->first();

            if ($unit === null || $unit->status !== EquipmentStatus::InStock || $unit->product_id === null) {
                throw TransitionNotAllowed::on('equipment_id', __('service.errors.pre_sale_needs_stock_unit'));
            }

            return $this->createPreSale($unit, $actor, null, $notes, $this->stock->defaultWarehouseId());
        });
    }

    /**
     * R2: approving a goods receipt opens one pre-sale test per used / refurbished unit (config
     * crm.service.pre_sale_testing_required_for), unassigned, the unit held. Runs inside the receipt's transaction.
     *
     * @param  iterable<Equipment>  $units
     */
    public function openPreSaleForReceipt(GoodsReceipt $receipt, iterable $units, ?User $approver): int
    {
        $conditions = (array) config('crm.service.pre_sale_testing_required_for', []);
        $warehouseId = $receipt->warehouse_id ?? $this->stock->defaultWarehouseId();
        $count = 0;

        foreach ($units as $unit) {
            if (! in_array($unit->condition?->value, $conditions, true) || $unit->product_id === null) {
                continue;
            }

            $this->createPreSale($unit, null, $receipt, null, $warehouseId, $approver);
            $count++;
        }

        return $count;
    }

    /**
     * R12 "Taʼmirlash": an internal workshop repair of a held unit that failed its test (no client, billing internal).
     */
    public function openInternalRepair(Equipment $unit, User $actor, ?string $fault): ServiceTicket
    {
        Gate::forUser($actor)->authorize('create', ServiceTicket::class);

        return DB::transaction(function () use ($unit, $actor, $fault): ServiceTicket {
            $row = Equipment::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            try {
                $ticket = ServiceTicket::create([
                    'number' => DocumentSequence::next('service_ticket'),
                    'status' => ServiceTicketStatus::New,
                    'type' => ServiceTicketType::Repair,
                    'created_by' => $actor->id,
                    'equipment_id' => $row->id,
                    'reported_fault' => $fault ?? __('service.history.failed_test_fault'),
                    'billing' => ServiceBilling::Internal,
                    'billing_at_intake' => ServiceBilling::Internal,
                    'language' => (string) config('crm.default_locale'),
                    'currency' => 'UZS',
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->openTicketRefusal($row);
            }

            $this->history->record($ticket, null, ServiceTicketStatus::New, $actor, null, null, ['type' => 'repair', 'billing' => 'internal', 'unit' => $row->serial_number, 'failed_test' => true]);

            return $ticket;
        });
    }

    /**
     * Assign / reassign the technician (A, any open status). Null unassigns.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function assign(ServiceTicket $ticket, User $actor, ?int $technicianId): ServiceTicket
    {
        Gate::forUser($actor)->authorize('assign', $ticket);

        return DB::transaction(function () use ($ticket, $actor, $technicianId): ServiceTicket {
            $row = $this->lockOpen($ticket, ServiceTicketStatus::open());
            $technicianId = $this->technician($actor, $technicianId, force: true);

            if ((int) $row->technician_id === (int) $technicianId) {
                return $row;
            }

            $from = $row->technician_id;
            $row->forceFill(['technician_id' => $technicianId])->save();
            $this->history->event($row, $row->status, DocumentHistoryEvent::Assigned, $actor, null, null, ['from' => $from, 'to' => $technicianId]);

            return $row;
        });
    }

    /**
     * On-site visit while new (A): date / time, address and technician; logged old → new.
     *
     * @param  array{scheduled_at?: mixed, site_address_id?: ?int, site_address_text?: ?string, technician_id?: ?int}  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reschedule(ServiceTicket $ticket, User $actor, array $input, ?string $comment = null): ServiceTicket
    {
        Gate::forUser($actor)->authorize('assign', $ticket);

        return DB::transaction(function () use ($ticket, $actor, $input, $comment): ServiceTicket {
            $row = $this->lockOpen($ticket, [ServiceTicketStatus::New]);

            if (! $row->isOnSite()) {
                throw new TransitionNotAllowed(__('service.errors.not_on_site'));
            }

            $company = Company::withTrashed()->find($row->company_id);
            $visit = $this->visit($company, $input + ['scheduled_at' => $row->scheduled_at, 'site_address_id' => $row->site_address_id, 'site_address_text' => $row->site_address_text]);

            if (array_key_exists('technician_id', $input)) {
                $visit['technician_id'] = $this->technician($actor, $input['technician_id'], force: true);
            }

            $old = ['scheduled_at' => $row->scheduled_at?->toIso8601String(), 'site_address_text' => $row->site_address_text, 'technician_id' => $row->technician_id];
            $row->forceFill($visit)->save();
            $new = ['scheduled_at' => $row->scheduled_at?->toIso8601String(), 'site_address_text' => $row->site_address_text, 'technician_id' => $row->technician_id];

            if ($old !== $new) {
                $this->history->event($row, $row->status, DocumentHistoryEvent::Rescheduled, $actor, self::text($comment, 1000), null, ['from' => $old, 'to' => $new]);
            }

            return $row;
        });
    }

    /**
     * new → diagnosing ("Diagnostikani boshlash" / visit "Ishni boshlash" / pre-sale "Sinovni boshlash"): T, needs a
     * technician.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function startDiagnosis(ServiceTicket $ticket, User $actor): ServiceTicket
    {
        return $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::New], function (ServiceTicket $row): ServiceTicketStatus {
            if ($row->technician_id === null) {
                throw new TransitionNotAllowed(__('service.errors.needs_technician'));
            }

            return ServiceTicketStatus::Diagnosing;
        });
    }

    /**
     * Save the diagnosis text and / or the lines (T) while diagnosing, in progress or waiting for parts; locked while
     * the client decides (C3), once ready, and once an invoice draft exists (§8 default 4). Goods lines are reserved
     * now (C21). On a paid ticket at work, a billable total above the approved one sends it back to
     * awaiting_approval (R7) with notice #2 again; a decrease is only logged.
     *
     * @param  list<array<string, mixed>>|null  $lines  null = lines unchanged
     * @return array{ticket: ServiceTicket, warnings: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function saveWork(ServiceTicket $ticket, User $actor, ?array $lines, ?string $diagnosis = null, bool $diagnosisGiven = false): array
    {
        Gate::forUser($actor)->authorize('work', $ticket);

        $result = DB::transaction(function () use ($ticket, $actor, $lines, $diagnosis, $diagnosisGiven): array {
            $row = $this->lockOpen($ticket, [ServiceTicketStatus::Diagnosing, ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts]);
            $this->refuseWhileInvoiced($row);
            $warnings = [];
            $reapproval = false;

            if ($diagnosisGiven) {
                $text = self::text($diagnosis, 5000);

                if ($text !== $row->diagnosis) {
                    $row->forceFill(['diagnosis' => $text])->save();
                    $this->history->event($row, $row->status, DocumentHistoryEvent::FieldChanged, $actor, null, null, ['field' => 'diagnosis']);
                }
            }

            if ($lines !== null) {
                $before = (float) $row->total;
                $outcome = $this->lines->replace($row, $lines, $actor);
                $warnings = $outcome['warnings'];

                if ($outcome['overridden']) {
                    $row->forceFill(['overridden_at' => now()])->save();
                }

                if ($outcome['changed']) {
                    $this->history->event($row, $row->status, DocumentHistoryEvent::LinesChanged, $actor, null, null, array_filter([
                        'total_from' => $before,
                        'total_to' => (float) $row->total,
                        'lines' => $row->items()->count(),
                        'override' => $outcome['overridden'] ?: null,
                    ], fn (mixed $value): bool => $value !== null));
                }

                $reapproval = $this->reapproveIfIncreased($row, $actor);
            }

            return ['ticket' => $row, 'warnings' => $warnings, 'reapproval' => $reapproval];
        });

        if ($result['reapproval']) {
            $this->notify($result['ticket'], ServiceNotice::Estimate, $actor);
        }

        return ['ticket' => $result['ticket']->fresh(), 'warnings' => $result['warnings']];
    }

    /**
     * diagnosing → awaiting_approval ("Smetani yuborish", paid only): diagnosis text and ≥ 1 billable line; the
     * billable total is snapshotted as the estimate. Notice #2.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function sendEstimate(ServiceTicket $ticket, User $actor): ServiceTicket
    {
        $ticket = $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::Diagnosing], function (ServiceTicket $row): array {
            if (! $row->isPaid()) {
                throw new TransitionNotAllowed(__('service.errors.estimate_paid_only'));
            }

            if (blank($row->diagnosis)) {
                throw TransitionNotAllowed::on('diagnosis', __('service.errors.diagnosis_required'));
            }

            $total = $row->billableTotal();

            if (! $row->items()->where('is_billable', true)->exists()) {
                throw new TransitionNotAllowed(__('service.errors.estimate_needs_billable_line'));
            }

            $row->forceFill(['estimate_total' => $total, 'estimate_sent_at' => now()]);

            return [ServiceTicketStatus::AwaitingApproval, DocumentHistoryEvent::EstimateSent, ['amount' => $total]];
        });

        $this->notify($ticket, ServiceNotice::Estimate, $actor);

        return $ticket;
    }

    /**
     * awaiting_approval → diagnosing ("Smetani oʻzgartirish", T, user C): the lines unlock; the old estimate stays in
     * the history.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reopenEstimate(ServiceTicket $ticket, User $actor): ServiceTicket
    {
        return $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::AwaitingApproval], fn (ServiceTicket $row): array => [
            ServiceTicketStatus::Diagnosing, DocumentHistoryEvent::EstimateReopened, ['estimate' => (float) $row->estimate_total],
        ]);
    }

    /**
     * diagnosing → in_progress | awaiting_parts ("Taʼmirni boshlash", T): warranty / internal work needs no client
     * approval; a paid ticket only when its billable total is within what the client already approved (e.g. 0).
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function startRepair(ServiceTicket $ticket, User $actor): ServiceTicket
    {
        return $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::Diagnosing], function (ServiceTicket $row): ServiceTicketStatus {
            if ($row->isPaid() && $row->billableTotal() > (float) ($row->approved_total ?? 0)) {
                throw new TransitionNotAllowed(__('service.errors.needs_client_approval'));
            }

            return $this->workStatus($row);
        });
    }

    /**
     * awaiting_approval → in_progress | awaiting_parts ("Mijoz tasdiqladi", M): who agreed (one of the company's
     * contacts, or a typed name), how, optional comment; the recorder is the actor. The estimate becomes the approved
     * total.
     *
     * @param  array{contact_id?: ?int, name?: ?string, method?: ?string, comment?: ?string}  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function clientApproved(ServiceTicket $ticket, User $actor, array $input): ServiceTicket
    {
        $method = ServiceApprovalMethod::tryFrom((string) ($input['method'] ?? '')) ?? throw TransitionNotAllowed::on('method', __('service.errors.method_required'));

        return $this->transition($ticket, $actor, 'frontDesk', [ServiceTicketStatus::AwaitingApproval], function (ServiceTicket $row) use ($input, $method, $actor): array {
            [$contactId, $name] = $this->approver($row, $input);
            $amount = (float) ($row->estimate_total ?? $row->billableTotal());

            $row->forceFill([
                'approved_total' => $amount,
                'estimate_approved_at' => now(),
                'estimate_approved_by_contact_id' => $contactId,
                'estimate_approved_by_name' => $name,
                'estimate_approval_method' => $method,
                'estimate_approved_recorded_by' => $actor->id,
            ]);

            return [$this->workStatus($row), DocumentHistoryEvent::ClientApproved, array_filter([
                'amount' => $amount,
                'contact_id' => $contactId,
                'contact' => $name,
                'method' => $method->value,
            ], fn (mixed $value): bool => $value !== null), self::text($input['comment'] ?? null, 1000)];
        });
    }

    /**
     * awaiting_approval → ready ("Mijoz rad etdi", M; review §4): every line removed (reservations released), the
     * diagnosis fee added as the only line when ticked (C17: the dialog ticks it when a fee text exists in the
     * ticket's language; unticked = waived, logged), resolution declined_by_client. Notice #3.
     *
     * @param  array{fee?: bool, contact_id?: ?int, name?: ?string, method?: ?string, comment?: ?string}  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function clientRefused(ServiceTicket $ticket, User $actor, array $input): ServiceTicket
    {
        $ticket = $this->transition($ticket, $actor, 'frontDesk', [ServiceTicketStatus::AwaitingApproval], function (ServiceTicket $row) use ($input): array {
            $fee = (bool) ($input['fee'] ?? false);
            $product = ServiceSettings::diagnosisProduct();

            if ($fee && ($product === null || ! $product->isQuotable())) {
                throw TransitionNotAllowed::on('fee', __('service.errors.diagnosis_product_missing'));
            }

            [$contactId, $name] = $this->approver($row, $input, required: false);
            $this->lines->removeAll($row);
            $line = $fee ? $this->lines->addLine($row, $product, 1) : null;

            $row->forceFill([
                'resolution' => ServiceResolution::DeclinedByClient,
                'completed_at' => now(),
            ]);

            return [ServiceTicketStatus::Ready, DocumentHistoryEvent::ClientRefused, array_filter([
                'fee' => $line !== null ? (float) $line->line_total : null,
                'fee_waived' => ! $fee && ServiceSettings::feeAnnounced($row->language) ? true : null,
                'contact_id' => $contactId,
                'contact' => $name,
                'method' => ServiceApprovalMethod::tryFrom((string) ($input['method'] ?? ''))?->value,
            ], fn (mixed $value): bool => $value !== null), self::text($input['comment'] ?? null, 1000)];
        });

        $this->notify($ticket, ServiceNotice::Ready, $actor);

        return $ticket;
    }

    /**
     * awaiting_parts → in_progress ("Qismlar keldi", T): availability re-checked; still short = a warning, allowed.
     *
     * @return array{ticket: ServiceTicket, warnings: list<string>}
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function partsArrived(ServiceTicket $ticket, User $actor): array
    {
        $warnings = [];
        $ticket = $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::AwaitingParts], function (ServiceTicket $row) use (&$warnings): array {
            $warnings = $this->lines->reserve($row, null);

            return [ServiceTicketStatus::InProgress, DocumentHistoryEvent::PartsArrived, ['still_short' => count($warnings) ?: null]];
        });

        return ['ticket' => $ticket, 'warnings' => $warnings];
    }

    /**
     * in_progress → awaiting_parts ("Qism kutilmoqda", T): only when a goods line is short.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function waitForParts(ServiceTicket $ticket, User $actor): ServiceTicket
    {
        return $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::InProgress], function (ServiceTicket $row): ServiceTicketStatus {
            $this->lines->reserve($row, null);

            if (! $this->lines->hasShortLines($row)) {
                throw new TransitionNotAllowed(__('service.errors.nothing_short'));
            }

            return ServiceTicketStatus::AwaitingParts;
        });
    }

    /**
     * in_progress → ready ("Ish bajarildi", T; workshop and on-site): resolution repaired / not repairable / replaced,
     * a diagnosis text, every serialized part line with its unit; replaced needs a serialized goods line. Notice #3
     * (not for visits).
     *
     * @param  array{resolution?: ?string, diagnosis?: ?string}  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function workDone(ServiceTicket $ticket, User $actor, array $input): ServiceTicket
    {
        $ticket = $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::InProgress], function (ServiceTicket $row) use ($input): ServiceTicketStatus {
            if ($row->isPreSale()) {
                throw new TransitionNotAllowed(__('service.errors.use_finish_test'));
            }

            $resolution = ServiceResolution::tryFrom((string) ($input['resolution'] ?? ''));

            if (! in_array($resolution, [ServiceResolution::Repaired, ServiceResolution::NotRepairable, ServiceResolution::Replaced], true)) {
                throw TransitionNotAllowed::on('resolution', __('service.errors.resolution_required'));
            }

            $this->finishChecks($row, $input, $resolution);
            $row->forceFill(['resolution' => $resolution, 'completed_at' => now()]);

            return ServiceTicketStatus::Ready;
        });

        $this->notify($ticket, ServiceNotice::Ready, $actor);

        return $ticket;
    }

    /**
     * ready → in_progress ("Qayta ishga…", T): reason required; refused while an invoice (draft or later) exists.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function backToWork(ServiceTicket $ticket, User $actor, string $reason): ServiceTicket
    {
        $reason = self::required($reason);

        return $this->transition($ticket, $actor, 'work', [ServiceTicketStatus::Ready], function (ServiceTicket $row) use ($reason): array {
            $this->refuseWhileInvoiced($row);
            $row->forceFill(['resolution' => null, 'completed_at' => null]);

            return [ServiceTicketStatus::InProgress, null, null, $reason];
        });
    }

    /**
     * ready → closed ("Topshirildi", M; workshop repair): recipient name (optional only for an internal repair), up to
     * 3 slip photos. Consumes the parts, hands serialized parts to the client with their own warranty, writes off the
     * replaced unit, and queues the 1C parts document (R6).
     *
     * @param  array{recipient?: ?string, photos?: list<UploadedFile>}  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function handOver(ServiceTicket $ticket, User $actor, array $input): ServiceTicket
    {
        Gate::forUser($actor)->authorize('frontDesk', $ticket);
        $files = array_values(array_filter((array) ($input['photos'] ?? [])));
        $this->photos->validate($ticket, $files);
        $stored = $this->photos->store($ticket, $files);

        try {
            return DB::transaction(function () use ($ticket, $actor, $input, $stored): ServiceTicket {
                $row = $this->lockOpen($ticket, [ServiceTicketStatus::Ready]);

                if ($row->type !== ServiceTicketType::Repair) {
                    throw new TransitionNotAllowed(__('service.errors.handover_repair_only'));
                }

                $recipient = self::text($input['recipient'] ?? null, 255);

                if ($recipient === null && $row->company_id !== null) {
                    throw TransitionNotAllowed::on('recipient', __('service.errors.recipient_required'));
                }

                $row->forceFill(['handed_over_at' => now(), 'handed_over_to' => $recipient, 'handed_over_by' => $actor->id]);
                $attachments = $this->photos->attach($row, $actor, $stored);

                return $this->close($row, $actor, DocumentHistoryEvent::HandedOver, ['recipient' => $recipient, 'photos' => $attachments ?: null]);
            });
        } catch (Throwable $exception) {
            $this->photos->discard($stored);

            throw $exception;
        }
    }

    /**
     * Signed-slip photos added to a handed-over workshop repair afterwards (M, as delivery photos S10): still at most
     * crm.service.slip_photos.max in total; logged as photos_added. Returns the new attachment ids.
     *
     * @param  list<UploadedFile>  $files
     * @return list<int>
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function addSlipPhotos(ServiceTicket $ticket, User $actor, array $files): array
    {
        Gate::forUser($actor)->authorize('frontDesk', $ticket);
        $files = array_values(array_filter($files));

        if ($files === []) {
            throw TransitionNotAllowed::on('photos', __('deliveries.errors.photo_invalid'));
        }

        if ($ticket->status !== ServiceTicketStatus::Closed || $ticket->type !== ServiceTicketType::Repair || $ticket->handed_over_at === null) {
            throw TransitionNotAllowed::on('photos', __('service.errors.photos_after_handover'));
        }

        $this->photos->validate($ticket, $files);
        $stored = $this->photos->store($ticket, $files);

        try {
            return DB::transaction(function () use ($ticket, $actor, $stored): array {
                $row = ServiceTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

                if ($row->attachments()->where('kind', AttachmentKind::HandoverSlip)->count() + count($stored) > (int) config('crm.service.slip_photos.max')) {
                    throw TransitionNotAllowed::on('photos', __('service.errors.photos_max', ['max' => (int) config('crm.service.slip_photos.max')]));
                }

                $ids = $this->photos->attach($row, $actor, $stored);
                $this->history->event($row, $row->status, DocumentHistoryEvent::PhotosAdded, $actor, null, null, ['photos' => $ids]);

                return $ids;
            });
        } catch (Throwable $exception) {
            $this->photos->discard($stored);

            throw $exception;
        }
    }

    /**
     * ready → closed ("Tashrifni yopish", M; on-site): optional "confirmed by" name, no slip (Q11).
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function closeVisit(ServiceTicket $ticket, User $actor, ?string $confirmedBy = null): ServiceTicket
    {
        Gate::forUser($actor)->authorize('frontDesk', $ticket);

        return DB::transaction(function () use ($ticket, $actor, $confirmedBy): ServiceTicket {
            $row = $this->lockOpen($ticket, [ServiceTicketStatus::Ready]);

            if (! $row->isOnSite()) {
                throw new TransitionNotAllowed(__('service.errors.not_on_site'));
            }

            $row->forceFill(['visit_confirmed_by' => self::text($confirmedBy, 255)]);

            return $this->close($row, $actor, null, ['confirmed_by' => $row->visit_confirmed_by]);
        });
    }

    /**
     * Pre-sale "Sinovni yakunlash" (T; C10): from diagnosing or in progress, records ready and closed at once. Passed
     * → the unit back in stock (tested); failed → it stays held until decided (R12). Parts used in prep go to 1C.
     *
     * @param  array{passed: bool, diagnosis?: ?string}  $input
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function finishTest(ServiceTicket $ticket, User $actor, array $input): ServiceTicket
    {
        Gate::forUser($actor)->authorize('work', $ticket);

        return DB::transaction(function () use ($ticket, $actor, $input): ServiceTicket {
            $row = $this->lockOpen($ticket, [ServiceTicketStatus::Diagnosing, ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts]);

            if (! $row->isPreSale()) {
                throw new TransitionNotAllowed(__('service.errors.pre_sale_only'));
            }

            $passed = (bool) ($input['passed'] ?? false);
            $resolution = $passed ? ServiceResolution::Repaired : ServiceResolution::NotRepairable;
            $this->finishChecks($row, $input, $resolution);
            $from = $row->status;
            $row->forceFill(['status' => ServiceTicketStatus::Ready, 'resolution' => $resolution, 'completed_at' => now()])->save();
            $this->history->record($row, $from, ServiceTicketStatus::Ready, $actor, null, null, ['passed' => $passed]);

            return $this->close($row, $actor, null, ['passed' => $passed]);
        });
    }

    /**
     * → cancelled (M; review §8 default 1, D): from new / diagnosing / awaiting_approval / awaiting_parts, reason
     * required; every reservation released, picked units freed, a held pre-sale unit back in stock.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function cancel(ServiceTicket $ticket, User $actor, string $reason): ServiceTicket
    {
        $reason = self::required($reason);

        return $this->transition($ticket, $actor, 'frontDesk', [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::AwaitingApproval, ServiceTicketStatus::AwaitingParts], function (ServiceTicket $row) use ($actor, $reason): array {
            $this->lines->releaseAll($row);
            $this->releaseUnitHold($row, $actor);
            $row->forceFill(['cancelled_at' => now()]);

            return [ServiceTicketStatus::Cancelled, null, null, $reason];
        });
    }

    /**
     * "Toʻlov turi…" (T or admin; screen 8, R11): warranty / paid / internal, reason required, logged as an override.
     * To paid every line becomes billable (and an approval is needed again once at work); to warranty / internal none
     * is. Refused once an invoice exists.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function changeBilling(ServiceTicket $ticket, User $actor, string $billing, string $reason): ServiceTicket
    {
        Gate::forUser($actor)->authorize('changeBilling', $ticket);
        $reason = self::required($reason);
        $to = ServiceBilling::tryFrom($billing);

        if ($to === null || ! in_array($to, ServiceBilling::selectable(), true)) {
            throw TransitionNotAllowed::on('billing', __('service.errors.billing_invalid'));
        }

        $result = DB::transaction(function () use ($ticket, $actor, $to, $reason): array {
            $row = $this->lockOpen($ticket, ServiceTicketStatus::open());
            $this->refuseWhileInvoiced($row);
            $from = $row->billing;

            if ($from === $to) {
                return ['ticket' => $row, 'reapproval' => false];
            }

            if ($to === ServiceBilling::Paid) {
                // Only a client pays (m1), and a paid ticket needs an estimate the client approves (spec screen 8):
                // before the work is done, so ready / waiting tickets go "Qayta ishga…" first (QA M1).
                if ($row->company_id === null) {
                    throw TransitionNotAllowed::on('billing', __('service.errors.paid_needs_client'));
                }

                if (! in_array($row->status, [ServiceTicketStatus::New, ServiceTicketStatus::Diagnosing, ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts], true)) {
                    throw TransitionNotAllowed::on('billing', __('service.errors.paid_needs_work_status'));
                }
            }

            $row->forceFill(['billing' => $to, 'warranty_override_reason' => $reason, 'overridden_at' => now()])->save();
            $this->lines->setBillable($row, $to->billsClient());

            if ($to !== ServiceBilling::Paid) {
                $row->forceFill(['approved_total' => null])->save();
            }

            $this->history->event($row, $row->status, DocumentHistoryEvent::BillingChanged, $actor, $reason, null, ['from' => $from->value, 'to' => $to->value]);
            $reapproval = $this->reapproveIfIncreased($row, $actor);

            return ['ticket' => $row, 'reapproval' => $reapproval];
        });

        if ($result['reapproval']) {
            $this->notify($result['ticket'], ServiceNotice::Estimate, $actor);
        }

        return $result['ticket']->fresh();
    }

    /**
     * "Koʻrib chiqildi" (admin; C11): the override is reviewed, the badge clears until the next override.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reviewOverride(ServiceTicket $ticket, User $actor, ?string $comment = null): ServiceTicket
    {
        Gate::forUser($actor)->authorize('reviewOverride', $ticket);

        return DB::transaction(function () use ($ticket, $actor, $comment): ServiceTicket {
            $row = ServiceTicket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();

            if (! $row->hasUnreviewedOverride()) {
                throw new TransitionNotAllowed(__('service.errors.no_override'));
            }

            $row->forceFill(['override_reviewed_at' => now(), 'override_reviewed_by' => $actor->id])->save();
            $this->history->event($row, $row->status, DocumentHistoryEvent::OverrideReviewed, $actor, self::text($comment, 1000));

            return $row;
        });
    }

    /**
     * Queue a client notice (Q10) after commit, or log that it couldn't go (no contact / no Telegram). Never for
     * pre-sale tests; "ready" is skipped for visits (review §6.2).
     */
    public function notify(ServiceTicket $ticket, ServiceNotice $notice, ?User $actor): void
    {
        if ($ticket->isPreSale() || ($notice === ServiceNotice::Ready && $ticket->isOnSite()) || $ticket->company_id === null) {
            return;
        }

        $contact = $ticket->contact_id === null ? null : User::query()->find($ticket->contact_id);

        if ($contact === null || ! $contact->hasTelegram()) {
            $this->history->event($ticket, $ticket->status, DocumentHistoryEvent::NoticeSkipped, $actor, null, null, ['notice' => $notice->value]);

            return;
        }

        NotifyClientOfServiceTicket::dispatch($ticket->id, $notice->value)->afterCommit();
    }

    /**
     * Common close (handed over, visit closed, test finished): parts consumed (written off), serialized parts sold to
     * the client with their own warranty, a replaced unit written off, the pre-sale / internal-repair unit's outcome,
     * and the 1C parts document queued when there are goods lines (R6).
     *
     * @param  array<string, mixed>  $meta
     */
    private function close(ServiceTicket $row, User $actor, ?DocumentHistoryEvent $event, array $meta): ServiceTicket
    {
        $this->lines->consumeAll($row);
        $this->closeUnits($row, $actor);
        $row->forceFill(['status' => ServiceTicketStatus::Closed, 'closed_at' => now()])->save();
        $this->history->record($row, ServiceTicketStatus::Ready, ServiceTicketStatus::Closed, $actor, null, null,
            array_filter($meta, fn (mixed $value): bool => $value !== null) ?: null, $event);
        $this->oneC->markClosed($row);

        return $row;
    }

    /**
     * The units a closing ticket touches (review §3, §1.3, R5, R12).
     */
    private function closeUnits(ServiceTicket $row, User $actor): void
    {
        $today = Carbon::parse(now()->setTimezone((string) config('app.timezone'))->toDateString());

        foreach ($row->items()->whereNotNull('equipment_id')->get() as $item) {
            $part = Equipment::query()->whereKey($item->equipment_id)->lockForUpdate()->first();

            if ($part === null || $row->company_id === null) {
                // Internal work: the part stays ours, built into our own unit.
                $part?->forceFill(['status' => EquipmentStatus::WrittenOff])->save();

                continue;
            }

            $from = $part->status;
            $part->forceFill([
                'status' => EquipmentStatus::Sold,
                'company_id' => $row->company_id,
                'sold_at' => $today,
                // R5: a replacement (or any serialized part) gets a fresh warranty from the handover date.
                'warranty_until' => Equipment::warrantyEnd($part->product, $today),
            ])->save();
            $this->history->record($part, $from, EquipmentStatus::Sold, $actor, $row->number, null, ['ticket' => $row->number], DocumentHistoryEvent::UnitSold);
        }

        $unit = $row->equipment_id === null ? null : Equipment::withTrashed()->whereKey($row->equipment_id)->lockForUpdate()->first();

        if ($unit === null) {
            return;
        }

        if ($row->resolution === ServiceResolution::Replaced && $row->company_id !== null) {
            // The faulty unit is ours now but not in 1C stock: written off with a manual 1C reminder (review §3).
            $from = $unit->status;
            $unit->forceFill([
                'status' => EquipmentStatus::WrittenOff,
                'company_id' => null,
                'notes' => trim(($unit->notes ? $unit->notes."\n" : '').__('service.history.replaced_note', ['number' => $row->number])),
                'manual_1c_reminder' => EquipmentManualTask::Replaced,
                'manual_1c_done_at' => null,
                'manual_1c_done_by' => null,
            ])->save();
            $this->history->record($unit, $from, EquipmentStatus::WrittenOff, $actor, $row->number, null, ['ticket' => $row->number, 'replaced' => true], DocumentHistoryEvent::WrittenOff);

            return;
        }

        if ($row->isPreSale() && $unit->status !== EquipmentStatus::Reserved) {
            // Sold (or written off) while tested: nothing to hold any more.
            $this->register->releaseHold($unit, $actor);

            return;
        }

        if ($row->isPreSale()) {
            if ($row->resolution === ServiceResolution::Repaired) {
                $this->register->releaseHold($unit, $actor);
                $unit->forceFill(['status' => EquipmentStatus::InStock, 'tested_at' => now(), 'test_failed_at' => null])->save();
                $this->history->record($unit, EquipmentStatus::Reserved, EquipmentStatus::InStock, $actor, $row->number, null, ['ticket' => $row->number, 'test' => 'passed']);
            } else {
                $unit->forceFill(['test_failed_at' => now(), 'test_decision' => null, 'test_decided_at' => null])->save();
                $this->history->event($unit, $unit->status, DocumentHistoryEvent::TestDecided, $actor, $row->number, null, ['ticket' => $row->number, 'test' => 'failed']);
            }

            return;
        }

        // An internal repair of a unit that failed its test (R12 "Taʼmirlash"): repaired → back in stock (tested);
        // not repairable → held again, waiting for a new decision.
        if ($row->company_id === null && $unit->test_decision === EquipmentTestDecision::Repair && $unit->status === EquipmentStatus::Reserved) {
            if ($row->resolution === ServiceResolution::Repaired) {
                $this->register->releaseHold($unit, $actor);
                $unit->forceFill(['status' => EquipmentStatus::InStock, 'tested_at' => now(), 'test_failed_at' => null])->save();
                $this->history->record($unit, EquipmentStatus::Reserved, EquipmentStatus::InStock, $actor, $row->number, null, ['ticket' => $row->number, 'repaired' => true]);
            } else {
                $unit->forceFill(['test_decision' => null, 'test_decided_at' => null])->save();
                $this->history->event($unit, $unit->status, DocumentHistoryEvent::TestDecided, $actor, $row->number, null, ['ticket' => $row->number, 'repair' => 'not_repairable']);
            }
        }
    }

    /**
     * Work done / test finished: a diagnosis text, every serialized part line with its unit, and a replacement needs
     * a serialized goods line.
     *
     * @param  array<string, mixed>  $input
     */
    private function finishChecks(ServiceTicket $row, array $input, ServiceResolution $resolution): void
    {
        if (array_key_exists('diagnosis', $input)) {
            $row->forceFill(['diagnosis' => self::text($input['diagnosis'], 5000)])->save();
        }

        if (blank($row->diagnosis)) {
            throw TransitionNotAllowed::on('diagnosis', __('service.errors.diagnosis_required'));
        }

        $items = $row->items()->with('product')->get();
        $missing = $items->first(fn (ServiceTicketItem $item): bool => $item->isGoods() && (bool) $item->product?->is_serialized && $item->equipment_id === null);

        if ($missing !== null) {
            throw TransitionNotAllowed::on('lines', __('service.errors.part_serial_missing', ['line' => $missing->line_no]));
        }

        if ($resolution === ServiceResolution::Replaced && ! $items->contains(fn (ServiceTicketItem $item): bool => $item->isGoods() && $item->equipment_id !== null)) {
            throw TransitionNotAllowed::on('resolution', __('service.errors.replacement_needs_unit'));
        }
    }

    /**
     * R7: a paid ticket at work whose billable total went above the approved one goes back to awaiting_approval (no
     * tolerance); the new total becomes the estimate. Returns whether it did.
     */
    private function reapproveIfIncreased(ServiceTicket $row, User $actor): bool
    {
        if (! $row->isPaid() || ! in_array($row->status, [ServiceTicketStatus::InProgress, ServiceTicketStatus::AwaitingParts], true)) {
            return false;
        }

        $total = $row->billableTotal();
        $approved = (float) ($row->approved_total ?? 0);

        if ($total <= $approved) {
            return false;
        }

        $from = $row->status;
        $row->forceFill(['status' => ServiceTicketStatus::AwaitingApproval, 'estimate_total' => $total, 'estimate_sent_at' => now()])->save();
        $this->history->record($row, $from, ServiceTicketStatus::AwaitingApproval, $actor, '+'.number_format($total - $approved, 0, '', ' '), null,
            ['approved' => $approved, 'total' => $total, 'increase' => $total - $approved], DocumentHistoryEvent::ReapprovalNeeded);

        return true;
    }

    /**
     * in_progress, or awaiting_parts when a goods line is short (lines re-reserved first).
     */
    private function workStatus(ServiceTicket $row): ServiceTicketStatus
    {
        $this->lines->reserve($row, null);

        return $this->lines->hasShortLines($row) ? ServiceTicketStatus::AwaitingParts : ServiceTicketStatus::InProgress;
    }

    /**
     * Lock, check, change the status and write one history row. $change returns the new status, or
     * [status, event, meta, comment].
     *
     * @param  list<ServiceTicketStatus>  $from
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    private function transition(ServiceTicket $ticket, User $actor, string $ability, array $from, callable $change): ServiceTicket
    {
        Gate::forUser($actor)->authorize($ability, $ticket);

        return DB::transaction(function () use ($ticket, $actor, $from, $change): ServiceTicket {
            $row = $this->lockOpen($ticket, $from);
            $previous = $row->status;
            $result = $change($row);
            [$status, $event, $meta, $comment] = is_array($result) ? $result + [null, null, null, null] : [$result, null, null, null];
            $row->forceFill(['status' => $status])->save();
            $this->history->record($row, $previous, $status, $actor, $comment, null, $meta, $event);

            return $row->fresh();
        });
    }

    /**
     * Lock the company (when any) then the ticket, and check the status inside the lock.
     *
     * @param  list<ServiceTicketStatus>  $expected
     */
    private function lockOpen(ServiceTicket $ticket, array $expected): ServiceTicket
    {
        if ($ticket->company_id !== null) {
            Company::withTrashed()->whereKey($ticket->company_id)->lockForUpdate()->first();
        }

        $row = ServiceTicket::query()->whereKey($ticket->id)->lockForUpdate()->first();

        if ($row === null) {
            throw new TransitionNotAllowed(__('service.errors.gone'));
        }

        if (! in_array($row->status, $expected, true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
        }

        return $row;
    }

    private function refuseWhileInvoiced(ServiceTicket $row): void
    {
        $invoice = $row->activeInvoice();

        if ($invoice !== null) {
            throw new TransitionNotAllowed(__('service.errors.invoice_exists', ['number' => $invoice->displayNumber()]));
        }
    }

    /**
     * Release a pre-sale ticket's hold (cancel): the reservation released, the unit back in stock unless it failed a
     * test (still held) or left our stock meanwhile.
     */
    private function releaseUnitHold(ServiceTicket $row, User $actor): void
    {
        StockReservation::query()->where('reservable_type', $row->getMorphClass())->where('reservable_id', $row->id)
            ->where('status', ReservationStatus::Active)->update(['status' => ReservationStatus::Released, 'updated_at' => now()]);

        if (! $row->isPreSale() || $row->equipment_id === null) {
            return;
        }

        $unit = Equipment::query()->whereKey($row->equipment_id)->lockForUpdate()->first();

        if ($unit !== null && $unit->status === EquipmentStatus::Reserved && $unit->test_failed_at === null) {
            $unit->forceFill(['status' => EquipmentStatus::InStock])->save();
            $this->history->record($unit, EquipmentStatus::Reserved, EquipmentStatus::InStock, $actor, $row->number, null, ['ticket' => $row->number, 'cancelled' => true]);
        }
    }

    private function createPreSale(Equipment $unit, ?User $actor, ?GoodsReceipt $receipt, ?string $notes, ?int $warehouseId, ?User $approver = null): ServiceTicket
    {
        try {
            $ticket = ServiceTicket::create([
                'number' => DocumentSequence::next('service_ticket'),
                'status' => ServiceTicketStatus::New,
                'type' => ServiceTicketType::PreSale,
                'created_by' => $actor?->id,
                'equipment_id' => $unit->id,
                'source_goods_receipt_id' => $receipt?->id,
                'billing' => ServiceBilling::Internal,
                'billing_at_intake' => ServiceBilling::Internal,
                'language' => (string) config('crm.default_locale'),
                'notes' => $notes,
                'currency' => 'UZS',
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->openTicketRefusal($unit);
        }

        $this->history->record($ticket, null, ServiceTicketStatus::New, $actor ?? $approver, $receipt?->number, $actor === null ? StatusChangeSource::System : null, array_filter([
            'type' => 'pre_sale',
            'unit' => $unit->serial_number,
            'condition' => $unit->condition?->value,
            'receipt' => $receipt?->number,
        ]));
        $this->register->holdForTest($unit, $ticket, $warehouseId, $actor);

        return $ticket;
    }

    /**
     * The ticket's client: an approved client card (blocked allowed: warnings only, R9; pending / archived refused, E3,
     * E5), locked.
     */
    private function lockClient(mixed $companyId): Company
    {
        $company = filled($companyId) ? Company::query()->whereKey((int) $companyId)->lockForUpdate()->first() : null;

        if ($company === null) {
            throw TransitionNotAllowed::on('company_id', __('service.errors.client_required'));
        }

        if (! $company->is_client || ! $company->isRegistrationApproved()) {
            throw TransitionNotAllowed::on('company_id', __('service.errors.client_not_approved'));
        }

        return $company;
    }

    private function contactOf(Company $company, mixed $contactId): User
    {
        $contact = filled($contactId) ? $company->contacts()->where('users.id', (int) $contactId)->first() : null;

        if ($contact === null) {
            throw TransitionNotAllowed::on('contact_id', __('service.errors.contact_required'));
        }

        return $contact;
    }

    /**
     * The unit at intake: a register row (no open ticket), or a manual unit created now (review §2). Required for a
     * workshop repair, optional for a visit.
     *
     * @param  array<string, mixed>  $input
     */
    private function intakeUnit(User $actor, Company $company, array $input, bool $required): ?Equipment
    {
        if (filled($input['equipment_id'] ?? null)) {
            $unit = Equipment::query()->whereKey((int) $input['equipment_id'])->lockForUpdate()->first();

            if ($unit === null) {
                throw TransitionNotAllowed::on('equipment_id', __('service.errors.unit_missing'));
            }

            if (($open = $unit->openTicket()) !== null) {
                throw TransitionNotAllowed::on('equipment_id', __('service.errors.unit_has_open_ticket', ['number' => $open->number]));
            }

            if (in_array($unit->status, [EquipmentStatus::InStock, EquipmentStatus::Reserved], true)) {
                throw TransitionNotAllowed::on('equipment_id', __('service.errors.unit_in_our_stock'));
            }

            return $unit;
        }

        if (is_array($input['unit'] ?? null)) {
            return $this->register->createManual($actor, ['company_id' => $company->id] + $input['unit'], authorize: false);
        }

        if ($required) {
            throw TransitionNotAllowed::on('equipment_id', __('service.errors.unit_required'));
        }

        return null;
    }

    /**
     * The warranty rule at intake (review §2): warranty when the unit's warranty end ≥ today (Tashkent), else paid.
     * A different billing is an override: technical service / admin only (C7), reason required, logged.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: ServiceBilling, 1: ServiceBilling, 2: ?Carbon, 3: ?string}
     */
    private function intakeBilling(User $actor, ?Equipment $unit, array $input): array
    {
        $warrantyUntil = $unit?->warranty_until === null ? null : Carbon::parse($unit->warranty_until->toDateString());
        $auto = $unit !== null && $unit->isUnderWarranty() ? ServiceBilling::Warranty : ServiceBilling::Paid;
        $wanted = filled($input['billing'] ?? null) ? ServiceBilling::tryFrom((string) $input['billing']) : $auto;

        if ($wanted === null || ! in_array($wanted, [ServiceBilling::Warranty, ServiceBilling::Paid], true)) {
            throw TransitionNotAllowed::on('billing', __('service.errors.billing_invalid'));
        }

        if ($wanted === $auto) {
            return [$auto, $auto, $warrantyUntil, null];
        }

        if (! ServiceTicketPolicy::isTechnical($actor)) {
            throw TransitionNotAllowed::on('billing', __('service.errors.override_technical_only'));
        }

        return [$wanted, $auto, $warrantyUntil, self::required((string) ($input['billing_reason'] ?? ''))];
    }

    /**
     * On-site visit fields: a date / time, and one of the company's addresses or a typed one, snapshotted.
     *
     * @param  array<string, mixed>  $input
     * @return array{scheduled_at: Carbon, site_address_id: ?int, site_address_text: string}
     */
    private function visit(?Company $company, array $input): array
    {
        $at = $input['scheduled_at'] ?? null;

        try {
            $scheduled = $at instanceof \DateTimeInterface ? Carbon::instance($at) : (filled($at) ? Carbon::parse((string) $at) : null);
        } catch (Throwable) {
            $scheduled = null;
        }

        if ($scheduled === null) {
            throw TransitionNotAllowed::on('scheduled_at', __('service.errors.visit_time_required'));
        }

        $addressId = filled($input['site_address_id'] ?? null) ? (int) $input['site_address_id'] : null;
        $address = $addressId === null ? null : $company?->addresses()->whereKey($addressId)->first();

        if ($addressId !== null && $address === null) {
            throw TransitionNotAllowed::on('site_address_id', __('service.errors.address_not_of_company'));
        }

        $text = $address?->address ?? self::text($input['site_address_text'] ?? null, 1000);

        if ($text === null) {
            throw TransitionNotAllowed::on('site_address_text', __('service.errors.visit_address_required'));
        }

        return ['scheduled_at' => $scheduled, 'site_address_id' => $address?->id, 'site_address_text' => $text];
    }

    /**
     * A technician: a staff user who can be assigned (holds service-tickets.assign: technical service, admin).
     * Setting one at intake needs the assign right too.
     */
    private function technician(User $actor, mixed $technicianId, bool $force = false): ?int
    {
        if (blank($technicianId)) {
            return null;
        }

        if (! $force && ! ServiceTicketPolicy::isTechnical($actor)) {
            throw TransitionNotAllowed::on('technician_id', __('service.errors.assign_technical_only'));
        }

        $technician = User::query()->find((int) $technicianId);

        if ($technician === null || ! $technician->can('service-tickets.assign') || ! $technician->can('service-tickets.manage')) {
            throw TransitionNotAllowed::on('technician_id', __('service.errors.not_a_technician'));
        }

        return $technician->id;
    }

    /**
     * Who agreed / refused: one of the company's contacts, else a typed name (required for an approval).
     *
     * @param  array<string, mixed>  $input
     * @return array{0: ?int, 1: ?string}
     */
    private function approver(ServiceTicket $row, array $input, bool $required = true): array
    {
        if (filled($input['contact_id'] ?? null)) {
            $company = Company::withTrashed()->find($row->company_id);
            $contact = $company?->contacts()->where('users.id', (int) $input['contact_id'])->first();

            if ($contact === null) {
                throw TransitionNotAllowed::on('contact_id', __('service.errors.contact_required'));
            }

            return [$contact->id, $contact->name];
        }

        $name = self::text($input['name'] ?? null, 255);

        if ($name === null && $required) {
            throw TransitionNotAllowed::on('name', __('service.errors.approver_required'));
        }

        return [null, $name];
    }

    private function convertLead(Lead $lead, User $actor, Company $company, ServiceTicket $ticket): void
    {
        $locked = Lead::query()->whereKey($lead->id)->lockForUpdate()->first();

        if ($locked === null || ! $locked->isOpen()) {
            throw new TransitionNotAllowed(__('service.errors.lead_not_repair'));
        }

        $from = $locked->status;
        $locked->forceFill([
            'status' => LeadStatus::Converted,
            'company_id' => $locked->company_id ?? $company->id,
            'manager_id' => $locked->manager_id ?? $actor->id,
        ])->save();
        $locked->statusHistory()->create([
            'from_status' => $from->value,
            'to_status' => LeadStatus::Converted->value,
            'user_id' => $actor->id,
            'source' => StatusChangeSource::User,
            'comment' => $ticket->number,
            'meta' => ['service_ticket' => $ticket->id],
            'created_at' => now(),
        ]);
    }

    private function openTicketRefusal(?Equipment $unit): TransitionNotAllowed
    {
        $open = $unit?->openTicket();

        return TransitionNotAllowed::on('equipment_id', __('service.errors.unit_has_open_ticket', ['number' => $open?->number ?? '—']));
    }

    private static function language(?User $contact): string
    {
        return $contact?->preferredLocale() ?? (string) config('crm.default_locale');
    }

    private static function required(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
        }

        return mb_substr($text, 0, 1000);
    }

    private static function text(mixed $value, int $max): ?string
    {
        return filled($value) ? mb_substr(trim((string) $value), 0, $max) : null;
    }

    /**
     * @return Collection<int, User>
     */
    public static function technicians(): Collection
    {
        return User::permission('service-tickets.assign')->orderBy('name')->get()
            ->filter(fn (User $user): bool => $user->can('service-tickets.manage'))->values();
    }
}
