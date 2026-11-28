<?php

namespace App\Services\Tenders;

use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\RegistrationStatus;
use App\Enums\TenderStatus;
use App\Models\Company;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use Illuminate\Support\Carbon;

/**
 * What the tender screens show (spec S15 screens 2–9): deadline markers, flags, the next step, why a command is
 * blocked (D12, one reason at a time in the §1.3 order) and the history lines. Reads only; every command is re-checked
 * by TenderWorkflow under the tender → offer lock.
 */
class TenderView
{
    /**
     * Tashkent date + time as the screens print it.
     */
    public static function moment(?Carbon $at, bool $year = true): string
    {
        return $at === null ? '—' : $at->copy()->setTimezone((string) config('app.timezone'))->format($year ? 'd.m.Y, H:i' : 'd.m, H:i');
    }

    /**
     * "2 kun" / "5 soat" between now and $at (either way), hours below a day.
     */
    public static function span(Carbon $at, ?Carbon $now = null): string
    {
        $now ??= now();
        $hours = (int) floor(abs($now->diffInMinutes($at)) / 60);

        return $hours < 24
            ? __('tenders_ui.left.hours', ['n' => max(1, $hours)])
            : __('tenders_ui.left.days', ['n' => (int) floor($hours / 24)]);
    }

    /**
     * The deadline marker while preparing (spec §0.1): due soon (≤ crm.tenders.due_soon_hours) or overdue; else null.
     *
     * @return array{0: string, 1: string}|null [label, tone]
     */
    public static function deadlineFlag(Tender $tender): ?array
    {
        if ($tender->status !== TenderStatus::Preparing || $tender->deadline_at === null) {
            return null;
        }

        if ($tender->deadline_at->lte(now())) {
            return [__('tenders_ui.flags.overdue', ['ago' => self::span($tender->deadline_at)]), 'bad'];
        }

        if ($tender->deadline_at->lte(now()->addHours((int) config('crm.tenders.due_soon_hours', 72)))) {
            return [__('tenders_ui.flags.due_soon', ['left' => self::span($tender->deadline_at)]), 'warn'];
        }

        return null;
    }

    /**
     * Row / page flags (screen 2 notes): customer accepted, offer rejected by hand, order cancelled, won after
     * expiry, manager inactive (admin only).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function flags(Tender $tender, ?Order $order, bool $wonAfterExpiry, User $viewer): array
    {
        $flags = [];
        $offer = $tender->relationLoaded('offer') ? $tender->offer : null;

        if (! $tender->isFinal() && $order !== null && $order->status !== OrderStatus::Cancelled && $offer?->status === OfferStatus::Accepted) {
            $flags[] = [__('tenders_ui.flags.customer_accepted'), 'ok'];
        }

        if (! $tender->isFinal() && $offer !== null && ! $offer->trashed() && $offer->status === OfferStatus::Rejected) {
            $flags[] = [__('tenders_ui.flags.offer_rejected'), 'warn'];
        }

        if ($tender->status === TenderStatus::Won && $order !== null && ($order->status === OrderStatus::Cancelled || $order->trashed())) {
            $flags[] = [__('tenders_ui.flags.order_cancelled'), 'bad'];
        }

        if ($tender->status === TenderStatus::Won && $wonAfterExpiry) {
            $flags[] = [__('tenders_ui.flags.won_after_expiry'), 'muted'];
        }

        if ($viewer->hasRole('admin') && TenderQueues::isManagerInactive($tender)) {
            $flags[] = [__('tenders_ui.flags.manager_inactive'), 'warn'];
        }

        return $flags;
    }

    /**
     * The "Keyingi qadam" box (spec §3), null on a final tender.
     */
    public static function nextStep(Tender $tender, ?Offer $offer, ?Order $acceptedOrder): ?string
    {
        if ($tender->isFinal()) {
            return null;
        }

        if ($acceptedOrder !== null) {
            return __('tenders_ui.page.next_accepted');
        }

        if ($tender->status === TenderStatus::Submitted) {
            return __('tenders_ui.page.next_submitted');
        }

        return match (true) {
            $offer === null || $offer->trashed() || in_array($offer->status, [OfferStatus::Rejected, OfferStatus::Expired], true) => __('tenders_ui.page.next_none'),
            $offer->status === OfferStatus::Draft => __('tenders_ui.page.next_draft'),
            default => __('tenders_ui.page.next_sent'),
        };
    }

    /**
     * Why "Topshirildi deb belgilash…" is blocked, or null (the dialog may still refuse a draft that can't be sent).
     */
    public static function submitRefusal(Tender $tender, ?Offer $offer, ?Order $liveOrder, User $viewer): ?string
    {
        if ($offer === null) {
            return __('tenders.errors.link_offer_first');
        }

        if ($offer->trashed()) {
            return __('tenders_ui.refusals.offer_deleted', ['offer' => $offer->number]);
        }

        if (! $offer->isVisibleTo($viewer)) {
            return self::belongsTo($offer);
        }

        if ($offer->status === OfferStatus::Accepted && $liveOrder !== null) {
            return null;
        }

        return match ($offer->status) {
            OfferStatus::Draft => null,
            OfferStatus::Sent => $offer->valid_until === null || $offer->valid_until->lt(today()) ? __('tenders_ui.refusals.offer_expired') : null,
            OfferStatus::Rejected => __('tenders_ui.refusals.offer_rejected', ['offer' => $offer->number]),
            OfferStatus::Expired => __('tenders_ui.refusals.offer_expired'),
            default => __('tenders.errors.offer_not_sent', ['status' => $offer->status->label()]),
        };
    }

    /**
     * Why "Yutildi…" is blocked (screen 7, first match wins), or null.
     */
    public static function wonRefusal(Tender $tender, ?Offer $offer, User $viewer): ?string
    {
        if ($tender->status !== TenderStatus::Submitted) {
            return __('tenders.errors.submit_first');
        }

        if ($offer === null) {
            return __('tenders.errors.link_offer_first');
        }

        if ($offer->trashed()) {
            return __('tenders_ui.refusals.offer_deleted', ['offer' => $offer->number]);
        }

        if ($offer->status === OfferStatus::Rejected) {
            return __('tenders_ui.refusals.offer_rejected', ['offer' => $offer->number]);
        }

        if ($offer->status === OfferStatus::Draft) {
            return __('tenders.errors.send_offer_first');
        }

        if ($offer->status === OfferStatus::Accepted) {
            $order = Order::withTrashed()->where('offer_id', $offer->id)->first();

            if ($order === null || $order->trashed() || $order->status === OrderStatus::Cancelled) {
                return __('tenders.errors.order_cancelled', ['order' => $order?->number ?? '—']);
            }
        } elseif (($client = self::clientRefusal($offer)) !== null) {
            return $client;
        }

        return $offer->isVisibleTo($viewer) ? null : self::belongsTo($offer);
    }

    /**
     * Why Lost / Cancel / Replace are blocked: the offer is already a live order, or the viewer can't open it.
     */
    public static function closeRefusal(?Offer $offer, ?Order $liveOrder, User $viewer): ?string
    {
        if ($offer === null || $offer->trashed()) {
            return null;
        }

        if (! $offer->isVisibleTo($viewer)) {
            return self::belongsTo($offer);
        }

        if ($offer->status === OfferStatus::Accepted && $liveOrder !== null) {
            return __('tenders.errors.order_live', ['order' => $liveOrder->number]);
        }

        return null;
    }

    public static function belongsTo(Offer $offer): string
    {
        return __('tenders.belongs_to', ['name' => $offer->manager?->name ?? $offer->creator?->name ?? '—']);
    }

    /**
     * A client the Won order can't be created for (blocked / archived / pending), else null.
     */
    public static function clientRefusal(Offer $offer): ?string
    {
        $company = Company::withTrashed()->find($offer->company_id);

        return match (true) {
            $company === null => __('tenders_ui.refusals.client_inactive'),
            $company->trashed() => __('tenders_ui.refusals.client_archived'),
            $company->registration_status === RegistrationStatus::Pending => __('tenders_ui.refusals.client_pending'),
            $company->status === CompanyStatus::Blocked => __('tenders_ui.refusals.client_blocked'),
            ! $company->isActiveClient() => __('tenders_ui.refusals.client_inactive'),
            default => null,
        };
    }

    /**
     * What Lost / Cancelled does to the linked offer (review §1.4, D31), as one sentence.
     */
    public static function offerEffect(?Offer $offer, string $comment): string
    {
        if ($offer === null || $offer->trashed()) {
            return __('tenders_ui.dialogs.effect_none');
        }

        return match ($offer->status) {
            OfferStatus::Sent => __('tenders_ui.dialogs.effect_rejected', ['offer' => $offer->number, 'status' => $offer->status->label(), 'comment' => $comment]),
            OfferStatus::Draft => __('tenders_ui.dialogs.effect_draft', ['offer' => $offer->number]),
            default => __('tenders_ui.dialogs.effect_unchanged', ['offer' => $offer->number, 'status' => $offer->status->label()]),
        };
    }

    /**
     * The tender a document belongs to (an offer, or an order made from that offer), as $viewer may see it (spec screen
     * 9): "Lot … · platform" (else the title), a link and the status / deadline only with tenders.view + scope; the
     * portal contract no. for an order. Null when there is no tender.
     *
     * @return array{tender: Tender, openable: bool, url: ?string, label: string, sub: ?string}|null
     */
    public static function forDocument(?string $offerId, User $viewer, bool $forOrder = false): ?array
    {
        $tender = $offerId === null ? null : Tender::query()->where('offer_id', $offerId)->first();

        if ($tender === null) {
            return null;
        }

        $openable = $tender->isVisibleTo($viewer);
        // No title for a viewer outside the tender (spec screen 9 B): the lot no., else "Tender #id".
        $label = collect([
            filled($tender->external_ref) ? __('tenders_ui.offer_page.lot', ['lot' => $tender->external_ref]) : ($openable ? $tender->title : __('tasks.record_types.tender').' #'.$tender->id),
            $tender->platform,
        ])->filter()->implode(' · ');

        $sub = $forOrder
            ? (filled($tender->portal_contract_ref) ? __('tenders_ui.offer_page.order_portal_ref', ['ref' => $tender->portal_contract_ref]) : null)
            : ($openable ? collect([
                $tender->status->label(),
                $tender->status === TenderStatus::Preparing ? __('tenders_ui.offer_page.deadline', ['date' => self::moment($tender->deadline_at)]) : null,
            ])->filter()->implode(' · ') : null);

        return [
            'tender' => $tender,
            'openable' => $openable,
            'url' => $openable ? route('crm.tenders.show', $tender) : null,
            'label' => $label,
            'sub' => $sub,
        ];
    }

    /**
     * "2,4 MB" / "184 KB" (decimal comma, as the mockups).
     */
    public static function fileSize(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return str_replace('.', ',', (string) round($bytes / 1024 / 1024, 1)).' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }

    public static function money(float|int|string|null $amount): string
    {
        return OfferDocument::money((float) $amount).' '.__('crm.documents.currency');
    }

    /**
     * Whether the tender was won after its offer expired (Won history meta).
     */
    public static function wonAfterExpiry(Tender $tender): bool
    {
        if ($tender->status !== TenderStatus::Won) {
            return false;
        }

        $entry = $tender->relationLoaded('statusHistory')
            ? $tender->statusHistory->last(fn (DocumentStatusHistory $row) => $row->event === null && $row->to_status === TenderStatus::Won->value)
            : $tender->statusHistory()->whereNull('event')->where('to_status', TenderStatus::Won->value)->latest('id')->first();

        return (bool) ($entry?->meta['won_after_expiry'] ?? false);
    }

    /**
     * One history row as [title, detail] (spec screen 4 "Tarix").
     *
     * @param  array<int, string>  $userNames
     * @return array{0: string, 1: ?string, 2: string}
     */
    public static function historyLine(DocumentStatusHistory $entry, array $userNames = []): array
    {
        $meta = $entry->meta ?? [];
        $from = TenderStatus::tryFrom((string) $entry->from_status);
        $to = TenderStatus::tryFrom((string) $entry->to_status);
        $name = fn ($id): string => $userNames[(int) $id] ?? '—';
        $at = fn (?string $iso): string => $iso === null ? '—' : self::moment(Carbon::parse($iso));

        return match ($entry->event) {
            DocumentHistoryEvent::OfferLinked => [__(! empty($meta['created']) ? 'tenders_ui.history.offer_created' : 'tenders_ui.history.offer_linked', ['offer' => $meta['offer'] ?? '—']), null, 'info'],
            DocumentHistoryEvent::OfferUnlinked => [__(! empty($meta['replaced']) ? 'tenders_ui.history.offer_replaced' : 'tenders_ui.history.offer_unlinked', ['offer' => $meta['offer'] ?? '—']), $entry->comment, 'muted'],
            DocumentHistoryEvent::Reassigned => [__('tenders_ui.history.reassigned', ['old' => $name($meta['old'] ?? null), 'new' => $name($meta['new'] ?? null)]), null, 'muted'],
            DocumentHistoryEvent::DeadlineChanged => [__('tenders_ui.history.deadline_changed', ['old' => $at($meta['old'] ?? null), 'new' => $at($meta['new'] ?? null)]), null, 'warn'],
            DocumentHistoryEvent::ClientChanged => [__('tenders_ui.history.client_changed'), null, 'muted'],
            DocumentHistoryEvent::FileAdded => [__('tenders_ui.history.file_added', ['name' => $meta['name'] ?? '—']), null, 'muted'],
            DocumentHistoryEvent::FileDeleted => [__('tenders_ui.history.file_deleted', ['name' => $meta['name'] ?? '—']), $entry->comment, 'muted'],
            DocumentHistoryEvent::Reopened => [__('tenders_ui.history.reopened').' · '.($from?->label() ?? '').' → '.($to?->label() ?? ''), $entry->comment, 'info'],
            null => $from === null
                ? [__('tenders_ui.history.created').' · '.($to?->label() ?? ''), null, 'muted']
                : [__('tenders_ui.history.status', ['from' => $from->label(), 'to' => $to?->label() ?? (string) $entry->to_status]), collect([
                    $entry->comment,
                    ! empty($meta['after_deadline']) ? __('tenders_ui.history.after_deadline') : null,
                    ! empty($meta['won_after_expiry']) ? __('tenders_ui.history.won_after_expiry') : null,
                    ! empty($meta['order']) ? __('tenders_ui.history.order', ['order' => $meta['order']]) : null,
                    ! empty($meta['winner_name']) ? __('tenders_ui.fields.winner').': '.$meta['winner_name'].(isset($meta['winner_price']) && $meta['winner_price'] !== null ? ', '.self::money($meta['winner_price']) : '') : null,
                ])->filter()->implode(' · ') ?: null, $to?->tone() ?? 'muted'],
            default => [$entry->event->label(), $entry->comment, 'muted'],
        };
    }
}
