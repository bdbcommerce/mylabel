<?php

namespace App\Services\Tasks;

use App\Models\Company;
use App\Models\Delivery;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\ServiceTicket;
use App\Models\Task;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The one record a task may be about (S15 T1): lead, tender, company card, offer, order, delivery, purchase order,
 * service ticket (morph aliases). Whether a user can open a record is the record's own rule (its policy or visibility
 * scope), so a courier can only link deliveries they see and an investor-only company never appears without
 * investments.view. label() is the one place that decides what a viewer may read about a linked record (spec §4.1 /
 * §4.2, D22): openable → name + link; not openable → type + number + status only, never a client name or an amount;
 * a company out of reach → "Company (no access)"; deleted / archived → marked, no link; Telegram → type + number always.
 */
class TaskRecords
{
    /**
     * Morph alias => model class, in the picker's order.
     *
     * @var array<string, class-string<Model>>
     */
    public const TYPES = [
        'lead' => Lead::class,
        'tender' => Tender::class,
        'company' => Company::class,
        'offer' => Offer::class,
        'order' => Order::class,
        'delivery' => Delivery::class,
        'purchase_order' => PurchaseOrder::class,
        'service_ticket' => ServiceTicket::class,
    ];

    /**
     * The record to link, checked for the author now. Null type = no record.
     *
     * @throws TransitionNotAllowed
     */
    public static function forLink(?string $type, mixed $id, User $author): ?Model
    {
        if (blank($type) && blank($id)) {
            return null;
        }

        $class = self::TYPES[(string) $type] ?? throw TransitionNotAllowed::on('record', __('tasks.errors.record_type'));
        $record = blank($id) ? null : $class::query()->find($id);

        if ($record === null || ! self::canOpen($author, $record)) {
            throw TransitionNotAllowed::on('record', __('tasks.errors.record_not_open'));
        }

        return $record;
    }

    /**
     * Whether $user may open $record now (the same rule its page uses).
     */
    public static function canOpen(User $user, Model $record): bool
    {
        if (method_exists($record, 'trashed') && $record->trashed()) {
            return false;
        }

        if ($record instanceof Lead) {
            return $record->isVisibleTo($user);
        }

        return Gate::forUser($user)->allows('view', $record);
    }

    /**
     * The linked record, deleted / archived ones included.
     */
    public static function resolve(Task $task): ?Model
    {
        $class = self::TYPES[(string) $task->taskable_type] ?? null;

        if ($class === null || blank($task->taskable_id)) {
            return null;
        }

        $query = $class::query();

        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed();
        }

        return $query->find($task->taskable_id);
    }

    /**
     * What $viewer may see of the task's record. $telegram: the type + number form always (D22).
     *
     * @return array{type: string, type_label: string, label: string, number: ?string, status: ?string, url: ?string, openable: bool, deleted: bool, archived: bool}|null
     */
    public static function label(Task $task, ?User $viewer, bool $telegram = false, ?string $locale = null): ?array
    {
        if (blank($task->taskable_type)) {
            return null;
        }

        $type = (string) $task->taskable_type;
        $typeLabel = __('tasks.record_types.'.$type, [], $locale);
        $record = self::resolve($task);

        if ($record === null) {
            return self::row($type, $typeLabel, __('tasks.record_label.missing', ['type' => $typeLabel], $locale), null, null, null, false, true, false);
        }

        $deleted = method_exists($record, 'trashed') && $record->trashed();
        $archived = $record instanceof Offer && $record->isArchived();
        $number = self::number($record);
        $status = self::status($record);
        $openable = ! $telegram && $viewer !== null && ! $deleted && self::canOpen($viewer, $record);

        if ($record instanceof Company) {
            // Never the name unless the viewer may open the card (investor-only companies stay hidden, S12b). An
            // archived card (soft-deleted) shows its name with "(archived)" to those viewers, without a link.
            if ($telegram) {
                return self::row($type, $typeLabel, $typeLabel, null, null, null, false, false, $deleted);
            }

            if ($viewer === null || ! Gate::forUser($viewer)->allows('view', $record)) {
                return self::row($type, $typeLabel, __('tasks.record_label.company_no_access', [], $locale), null, null, null, false, false, false);
            }

            if ($deleted) {
                return self::row($type, $typeLabel, __('tasks.record_label.archived', ['label' => $record->displayName()], $locale), null, null, null, false, false, true);
            }

            return self::row($type, $typeLabel, $record->displayName(), null, null, self::url($record), true, false, false);
        }

        $plain = trim($typeLabel.' '.($number ?? ''));

        if ($deleted) {
            return self::row($type, $typeLabel, __('tasks.record_label.deleted', ['label' => $plain], $locale), $number, $status, null, false, true, false);
        }

        if (! $openable) {
            return self::row($type, $typeLabel, $status === null ? $plain : $plain.' · '.$status, $number, $status, null, false, false, $archived);
        }

        $label = match (true) {
            $record instanceof Lead => trim($plain.' · '.($record->name ?: $record->company_name ?: '')),
            $record instanceof Tender => trim($typeLabel.' '.$record->key()),
            default => $plain,
        };

        return self::row($type, $typeLabel, rtrim($label, ' ·'), $number, $status, self::url($record), true, false, $archived);
    }

    /**
     * The number shown in plain text: the document number; a lead #id; a tender's lot no. (else #id).
     */
    public static function number(Model $record): ?string
    {
        return match (true) {
            $record instanceof Lead => '#'.$record->id,
            $record instanceof Tender => filled($record->external_ref) ? (string) $record->external_ref : '#'.$record->id,
            $record instanceof Company => null,
            default => $record->getAttribute('number'),
        };
    }

    /**
     * The record's status label in the current locale (a Telegram job switches the locale to the recipient's first).
     */
    private static function status(Model $record): ?string
    {
        $status = $record->getAttribute('status');

        return $status instanceof BackedEnum && method_exists($status, 'label') ? (string) $status->label() : null;
    }

    private static function url(Model $record): ?string
    {
        [$name, $parameter] = match (true) {
            $record instanceof Lead => ['crm.leads.show', $record],
            $record instanceof Tender => ['crm.tenders.show', $record],
            $record instanceof Company => ['crm.clients.show', $record],
            $record instanceof Offer => ['crm.offers.show', $record],
            $record instanceof Order => ['crm.orders.show', $record],
            $record instanceof Delivery => ['crm.deliveries.show', $record],
            $record instanceof PurchaseOrder => ['crm.purchase-orders.show', $record],
            $record instanceof ServiceTicket => ['crm.service-tickets.show', $record],
            default => [null, null],
        };

        return $name !== null && Route::has($name) ? route($name, $parameter) : null;
    }

    /**
     * @return array{type: string, type_label: string, label: string, number: ?string, status: ?string, url: ?string, openable: bool, deleted: bool, archived: bool}
     */
    private static function row(string $type, string $typeLabel, string $label, ?string $number, ?string $status, ?string $url, bool $openable, bool $deleted, bool $archived): array
    {
        return compact('type', 'label', 'number', 'status', 'url', 'openable', 'deleted', 'archived') + ['type_label' => $typeLabel];
    }
}
