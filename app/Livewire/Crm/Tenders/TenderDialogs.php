<?php

namespace App\Livewire\Crm\Tenders;

use App\Enums\OfferStatus;
use App\Enums\TenderLostReason;
use App\Enums\TenderStatus;
use App\Models\Attachment;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Tender;
use App\Models\User;
use App\Services\Settings\CompanyDetails;
use App\Services\Tenders\TenderView;
use App\Services\Tenders\TenderWorkflow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Js;

/**
 * The x-crm.confirm-modal calls of the tender commands (S15 spec screens 6 and 8): one method per dialog returns the
 * $store.confirm.ask(...) expression; the config is built here so the views stay declarative. Each action passes the
 * state stamp the dialog was built from (TenderCommands answers a stale one with "Tender yoki taklif oʻzgardi").
 */
class TenderDialogs
{
    /**
     * @param  array<string, mixed>  $config
     */
    public static function ask(array $config, string $action): string
    {
        return '$store.confirm.ask(Object.assign('.Js::from($config + ['busy' => __('tenders_ui.dialogs.busy')]).', { action: (input) => '.$action.' }))';
    }

    private static function stamp(string $stamp): string
    {
        return Js::from($stamp)->toHtml();
    }

    public static function submit(Tender $tender, Offer $offer, string $stamp): string
    {
        $late = $tender->deadline_at !== null && $tender->deadline_at->lte(now());
        $draft = $offer->status === OfferStatus::Draft;
        $warnings = self::submitWarnings($tender, $offer);
        $config = [
            'title' => __($late ? 'tenders_ui.dialogs.late_title' : 'tenders_ui.dialogs.submit_title'),
            'body' => $late
                ? __('tenders_ui.dialogs.late_body', ['date' => TenderView::moment($tender->deadline_at), 'ago' => TenderView::span($tender->deadline_at)])
                : __('tenders_ui.dialogs.submit_body', ['key' => $tender->key(), 'title' => $tender->title]),
            'confirm' => __($draft ? 'tenders_ui.dialogs.submit_send_confirm' : 'tenders_ui.dialogs.submit_confirm'),
            'warningTitle' => $warnings === [] ? null : __('tenders_ui.dialogs.warnings'),
            'warnings' => $warnings,
            'note' => $draft ? __('tenders_ui.dialogs.submit_draft', ['offer' => $offer->number]) : null,
        ];

        if ($draft) {
            $contacts = $offer->company?->contacts()->orderBy('name')->get() ?? collect();
            $recipient = $contacts->firstWhere('id', $offer->contact_user_id) ?? $contacts->firstWhere('id', $offer->company?->default_contact_user_id) ?? $contacts->first();

            if ($contacts->isNotEmpty()) {
                $config['selects'] = [[
                    'name' => 'recipient', 'label' => __('tenders_ui.dialogs.recipient'), 'value' => (string) ($recipient?->id ?? ''),
                    'options' => $contacts->map(fn ($contact): array => [
                        'value' => (string) $contact->id,
                        'label' => collect([$contact->name, $contact->pivot->position, $contact->phone ? CompanyDetails::formatPhone($contact->phone) : null])->filter()->implode(' · '),
                    ])->values()->all(),
                ]];
            }
        }

        return self::ask($config, '$wire.submitTender('.self::stamp($stamp).', input.selects.recipient ?? \'\')');
    }

    /**
     * @return list<string>
     */
    public static function submitWarnings(Tender $tender, Offer $offer): array
    {
        $warnings = [];

        if ($offer->valid_until !== null && $tender->deadline_at !== null && $offer->valid_until->copy()->endOfDay()->lt($tender->deadline_at)) {
            $warnings[] = __('tenders_ui.dialogs.validity_before', ['valid' => $offer->valid_until->format('d.m.Y'), 'deadline' => TenderView::moment($tender->deadline_at)]);
        }

        if ($tender->amount !== null && (float) $offer->total > (float) $tender->amount) {
            $warnings[] = __('tenders_ui.dialogs.total_above', [
                'total' => TenderView::money($offer->total), 'amount' => TenderView::money($tender->amount), 'diff' => TenderView::money((float) $offer->total - (float) $tender->amount),
            ]);
        }

        return $warnings;
    }

    public static function won(Tender $tender, Offer $offer, ?Order $liveOrder, string $stamp): string
    {
        $linked = $offer->status === OfferStatus::Accepted && $liveOrder !== null;
        $expired = ! $linked && ($offer->status === OfferStatus::Expired || ($offer->valid_until !== null && $offer->valid_until->lt(today())));

        $config = [
            'title' => __('tenders_ui.dialogs.won_title'),
            'body' => $linked ? __('tenders_ui.dialogs.won_linked_body', ['order' => $liveOrder->number]) : __('tenders_ui.dialogs.won_body', ['offer' => $offer->number]),
            'confirm' => __($linked ? 'tenders_ui.dialogs.won_link_confirm' : 'tenders_ui.dialogs.won_confirm'),
            'summary' => [
                [__('tenders_ui.dialogs.summary_offer'), $offer->number.' · '.$offer->status->label()],
                [__('tenders_ui.dialogs.summary_client'), (string) $offer->company?->displayName()],
                [__('tenders_ui.dialogs.summary_valid'), $offer->valid_until?->format('d.m.Y') ?? '—'],
                [__('tenders_ui.dialogs.summary_total'), TenderView::money($linked ? $liveOrder->total : $offer->total)],
            ],
            'warningTitle' => $expired ? __('tenders_ui.dialogs.won_expired', ['date' => $offer->valid_until?->format('d.m.Y') ?? '—', 'status' => $offer->status->label()]) : null,
            'inputs' => [[
                'name' => 'portal_ref', 'label' => __('tenders_ui.fields.portal_ref'), 'value' => (string) $tender->portal_contract_ref, 'maxlength' => 64,
                'hint' => __('tenders_ui.dialogs.portal_ref_optional'),
            ]],
            'note' => __('tenders_ui.dialogs.won_partial'),
        ];

        $success = Js::from([
            'title' => __('tenders_ui.dialogs.won_done_title'),
            'confirm' => __('tenders_ui.dialogs.open_order'),
            'cancel' => __('tenders_ui.dialogs.stay'),
            'focusConfirm' => true,
        ])->toHtml();

        return self::ask($config, '$wire.markWon('.self::stamp($stamp).', input.inputs.portal_ref ?? \'\').then((result) => { if (typeof result === \'string\') { return result; }'
            .' if (result && result.url) { setTimeout(() => $store.confirm.ask(Object.assign('.$success.', { body: result.message, action: () => { window.location.assign(result.url); return false; } })), 60); } return true; })');
    }

    public static function lost(Tender $tender, ?Offer $offer, string $stamp): string
    {
        $hints = (array) __('tenders_ui.dialogs.lost_reason_hints');
        $options = collect(TenderLostReason::cases())
            ->reject(fn (TenderLostReason $reason): bool => $reason === TenderLostReason::DeadlineMissed && $tender->status !== TenderStatus::Preparing)
            ->map(fn (TenderLostReason $reason): array => ['value' => $reason->value, 'label' => $reason->label(), 'hint' => $hints[$reason->value] ?? null])
            ->values()->all();

        return self::ask([
            'title' => __('tenders_ui.dialogs.lost_title'),
            'confirm' => __('tenders_ui.dialogs.lost_confirm'),
            'tone' => 'danger',
            'options' => $options,
            'optionsLabel' => __('tenders_ui.dialogs.lost_reason'),
            'focusChoice' => true,
            // Review m4: the text is shown (and required) only while "Boshqa" is picked.
            'inputs' => [
                ['name' => 'text', 'label' => __('tenders_ui.dialogs.lost_text'), 'maxlength' => 1000, 'showFor' => TenderLostReason::Other->value, 'required' => true,
                    'requiredError' => __('tenders.errors.reason_text_required')],
                ['name' => 'winner', 'label' => __('tenders_ui.fields.winner'), 'maxlength' => 255],
                ['name' => 'price', 'label' => __('tenders_ui.fields.winner_price'), 'inputmode' => 'numeric', 'maxlength' => 20],
            ],
            'note' => TenderView::offerEffect($offer, __('tenders.offer_comment.lost', ['reason' => '…'])),
        ], '$wire.markLost('.self::stamp($stamp).', input.choice ?? \'\', input.choice === \''.TenderLostReason::Other->value.'\' ? (input.inputs.text ?? \'\') : \'\', input.inputs.winner ?? \'\', input.inputs.price ?? \'\')');
    }

    public static function cancel(Tender $tender, ?Offer $offer, string $stamp): string
    {
        return self::ask([
            'title' => __('tenders_ui.dialogs.cancel_title'),
            'body' => __('tenders_ui.dialogs.cancel_body'),
            'confirm' => __('tenders_ui.dialogs.cancel_confirm'),
            'cancel' => __('tenders_ui.dialogs.cancel_back'),
            'tone' => 'danger',
            'reason' => 'required',
            'reasonLabel' => __('tenders_ui.fields.cancel_reason'),
            'note' => TenderView::offerEffect($offer, __('tenders.offer_comment.cancelled', ['reason' => '…'])),
        ], '$wire.cancelTender('.self::stamp($stamp).', input.reason)');
    }

    public static function back(Tender $tender, string $stamp): string
    {
        return self::ask([
            'title' => __('tenders_ui.dialogs.back_title'),
            'body' => __('tenders_ui.dialogs.back_body'),
            'confirm' => __('tenders_ui.dialogs.back_confirm'),
            'reason' => 'required',
            'reasonLabel' => __('tenders_ui.dialogs.lost_reason'),
            'inputs' => [
                ['name' => 'date', 'label' => __('tenders_ui.dialogs.new_deadline'), 'type' => 'date', 'hint' => __('tenders_ui.dialogs.new_deadline_hint')],
                ['name' => 'time', 'label' => __('tenders_ui.dialogs.new_time'), 'type' => 'time'],
            ],
        ], '$wire.backToPreparing('.self::stamp($stamp).', input.reason, input.inputs.date ?? \'\', input.inputs.time ?? \'\')');
    }

    public static function reopen(Tender $tender, ?Offer $offer, string $stamp): string
    {
        return self::ask([
            'title' => __('tenders_ui.dialogs.reopen_title'),
            'body' => __($tender->status === TenderStatus::Lost ? 'tenders_ui.dialogs.reopen_lost' : 'tenders_ui.dialogs.reopen_cancelled'),
            'confirm' => __('tenders_ui.dialogs.reopen_confirm'),
            'reason' => 'required',
            'reasonLabel' => __('tenders_ui.dialogs.lost_reason'),
            'warningTitle' => $offer !== null && $offer->status === OfferStatus::Rejected ? __('tenders_ui.dialogs.reopen_rejected', ['offer' => $offer->number]) : null,
        ], '$wire.reopenTender('.self::stamp($stamp).', input.reason)');
    }

    /**
     * Link (preparing, no offer) or replace (preparing / submitted): this client's draft / sent offers the viewer can
     * open, not archived; offers bound to another tender are listed disabled with that tender.
     */
    /**
     * The offers the link / replace dialog lists: this client's draft / sent offers the viewer can open, not archived.
     *
     * @return Collection<int, Offer>
     */
    public static function linkableOffers(Tender $tender, ?Offer $current, User $viewer): Collection
    {
        return Offer::query()->visibleTo($viewer)->where('company_id', $tender->company_id)
            ->whereIn('status', [OfferStatus::Draft, OfferStatus::Sent])->whereNull('archived_at')
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current->id))
            ->withCount('items')->latest('created_at')->limit(50)->get();
    }

    /**
     * Review m3: with no offer that could be linked, the command is blocked with this reason instead of a dialog.
     */
    public static function linkRefusal(Tender $tender, ?Offer $current, User $viewer): ?string
    {
        $offers = self::linkableOffers($tender, $current, $viewer);
        $taken = Tender::withTrashed()->whereIn('offer_id', $offers->modelKeys())->whereKeyNot($tender->id)->pluck('offer_id')->map(fn ($id): string => (string) $id)->all();

        if ($offers->contains(fn (Offer $offer): bool => ! in_array((string) $offer->id, $taken, true))) {
            return null;
        }

        return __('tenders_ui.dialogs.link_none').($current === null && $tender->status === TenderStatus::Preparing ? ' '.__('tenders_ui.dialogs.link_none_create') : '');
    }

    public static function link(Tender $tender, ?Offer $current, User $viewer, string $stamp): string
    {
        $offers = self::linkableOffers($tender, $current, $viewer);
        $taken = Tender::withTrashed()->whereIn('offer_id', $offers->modelKeys())->whereKeyNot($tender->id)->get(['id', 'offer_id', 'external_ref', 'title'])->keyBy('offer_id');

        $options = $offers->map(fn (Offer $offer): array => [
            'value' => (string) $offer->id,
            'disabled' => $taken->has($offer->id),
            'label' => collect([
                $offer->number, $offer->status->label(), trans_choice('tenders_ui.offer.lines', $offer->items_count, ['n' => $offer->items_count]),
                TenderView::money($offer->total), $offer->valid_until ? __('tenders_ui.offer.valid', ['date' => $offer->valid_until->format('d.m.Y')]) : null,
                $taken->has($offer->id) ? __('tenders_ui.dialogs.in_other_tender', ['tender' => $taken[$offer->id]->key()]) : null,
            ])->filter()->implode(' · '),
        ])->values()->all();

        $replace = $current !== null;
        $submitted = $tender->status === TenderStatus::Submitted;

        return self::ask([
            'title' => __($replace ? 'tenders_ui.dialogs.replace_title' : 'tenders_ui.dialogs.link_title'),
            'body' => __('tenders_ui.dialogs.link_hint'),
            'confirm' => __($replace ? 'tenders_ui.dialogs.replace_confirm' : 'tenders_ui.dialogs.link_confirm'),
            'selects' => [[
                'name' => 'offer', 'label' => __('tenders_ui.fields.offer'), 'value' => '', 'required' => true, 'requiredError' => __('tenders_ui.dialogs.link_required'),
                'options' => [['value' => '', 'label' => $options === [] ? __('tenders_ui.dialogs.link_none') : __('tenders_ui.dialogs.link_pick')], ...$options],
            ]],
            'reason' => $replace && $submitted ? 'required' : null,
            'reasonLabel' => __('tenders_ui.dialogs.lost_reason'),
            'warningTitle' => $replace ? __($submitted && $current->status === OfferStatus::Sent ? 'tenders_ui.dialogs.replace_old_rejected' : 'tenders_ui.dialogs.replace_old_kept', ['offer' => $current->number]) : null,
            'note' => $replace && $submitted ? __('tenders_ui.dialogs.replace_reason_hint') : null,
        ], '$wire.linkTenderOffer('.self::stamp($stamp).', input.selects.offer ?? \'\', input.reason ?? \'\')');
    }

    public static function unlink(Offer $offer, string $stamp): string
    {
        return self::ask([
            'title' => __('tenders_ui.dialogs.unlink_title'),
            'body' => __('tenders_ui.dialogs.unlink_body', ['offer' => $offer->number, 'status' => $offer->status->label()]),
            'confirm' => __('tenders_ui.dialogs.unlink_confirm'),
            'tone' => 'danger',
        ], '$wire.unlinkTenderOffer('.self::stamp($stamp).')');
    }

    public static function reassign(Tender $tender, ?Offer $offer, string $stamp): string
    {
        $candidates = TenderWorkflow::reassignCandidates()->with('roles:id,name')->get(['users.id', 'users.name'])
            ->filter(fn (User $user): bool => $user->isStaff() && $user->id !== (int) $tender->manager_id)
            ->map(fn (User $user): array => ['value' => (string) $user->id, 'label' => $user->name.' · '.collect($user->getRoleNames())->map(fn ($role) => __("crm.roles.{$role}"))->implode(', ')])
            ->values()->all();

        $moves = $offer !== null && ! $offer->trashed() && in_array($offer->status, [OfferStatus::Draft, OfferStatus::Sent], true);

        return self::ask([
            'title' => __('tenders_ui.reassign.title'),
            'body' => __('tenders_ui.reassign.body', ['key' => $tender->key()]).($tender->external_ref ? ' · '.$tender->title : ''),
            'confirm' => __('tenders_ui.reassign.confirm'),
            'selects' => [[
                'name' => 'manager', 'label' => __('tenders_ui.reassign.label'), 'value' => '', 'required' => true, 'requiredError' => __('tenders_ui.reassign.required'),
                'hint' => __('tenders_ui.reassign.hint'),
                'options' => [['value' => '', 'label' => __('tenders_ui.reassign.pick')], ...$candidates],
            ]],
            'note' => $offer === null ? null : __($moves ? 'tenders_ui.reassign.moves' : 'tenders_ui.reassign.no_move', ['offer' => $offer->number, 'status' => $offer->status->label()]),
        ], '$wire.reassignTender('.self::stamp($stamp).', input.selects.manager ?? \'\')');
    }

    public static function deleteFile(Tender $tender, Attachment $file): string
    {
        $size = TenderView::fileSize((int) $file->size);

        return self::ask($tender->isFinal() ? [
            'title' => __('tenders_ui.files.admin_delete_title'),
            'body' => __('tenders_ui.files.admin_delete_body', ['name' => $file->original_name, 'size' => $size, 'status' => $tender->status->label()]),
            'confirm' => __('tenders_ui.files.delete_confirm'),
            'tone' => 'danger',
            'reason' => 'required',
        ] : [
            'title' => __('tenders_ui.files.delete_title'),
            'body' => __('tenders_ui.files.delete_body', ['name' => $file->original_name, 'size' => $size]),
            'confirm' => __('tenders_ui.files.delete_confirm'),
            'tone' => 'danger',
        ], '$wire.deleteTenderFile('.$file->id.', input.reason ?? \'\')');
    }
}
