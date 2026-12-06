<?php

namespace App\Services\Documents;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\PriceSource;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyManagerOfOfferAccepted;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\DocumentSequence;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTemplate;
use App\Models\Order;
use App\Models\PriceType;
use App\Models\Setting;
use App\Models\Tender;
use App\Models\User;
use App\Services\Pricing\PriceResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of offers.status (spec 2026-10-17-offers-orders-workflow.md §1.1 + addendum 2026-10-18,
 * user decisions 2026-10-17/18): draft → sent → accepted | rejected | expired. Only drafts are edited or
 * deleted; a sent offer is locked (no way back to draft). Untouched drafts are archived (archived_at, not a
 * status) and later soft-deleted by the nightly offers:prune-drafts job. Every change runs in a transaction,
 * locks the offer row, re-checks the status inside the lock and writes exactly one status-history row.
 * Authorization is the caller's job (OfferPolicy); the customer link accept has no user at all.
 */
class OfferWorkflow
{
    public function __construct(
        private SalesLineBuilder $lines,
        private PriceResolver $prices,
        private StatusRecorder $history,
        private OrderWorkflow $orders,
    ) {}

    /**
     * @param  array{company_id: int, contact_user_id?: ?int, valid_until?: ?string, notes?: ?string, price_type_id?: ?int, language?: ?string, offer_template_id?: ?int}  $header
     * @param  list<array<string, mixed>>  $lines  see SalesLineBuilder::build()
     */
    public function create(User $actor, array $header, array $lines): Offer
    {
        return DB::transaction(function () use ($actor, $header, $lines): Offer {
            $company = $this->activeClient($header['company_id']);
            $contactId = array_key_exists('contact_user_id', $header)
                ? $this->contactFor($company, $header['contact_user_id'])
                : $company->recipientContact()?->id;
            $priceTypeId = $this->priceTypeFor($company, $header['price_type_id'] ?? null);

            // Lines are priced before the number is taken, so the sequence row lock (DocumentSequence::next) is
            // held only for the last few writes of this transaction, not for the pricing work.
            $builtLines = $this->lines->build($company, $lines, collect(), $priceTypeId);

            $offer = Offer::create([
                'status' => OfferStatus::Draft,
                'company_id' => $company->id,
                'manager_id' => $company->manager_id ?? $actor->id,
                'created_by' => $actor->id,
                'contact_user_id' => $contactId,
                'price_agreement_id' => $this->prices->activeAgreement($company)?->id,
                'price_type_id' => $priceTypeId,
                'language' => $this->languageFor($header['language'] ?? null, $contactId),
                'offer_template_id' => $this->templateFor($header['offer_template_id'] ?? null),
                'source' => OfferSource::Crm,
                'currency' => 'UZS',
                'valid_until' => $header['valid_until'] ?? self::defaultValidUntil()->toDateString(),
                'notes' => $header['notes'] ?? null,
                ...DocumentTotals::header($builtLines),
                'number' => DocumentSequence::next('offer'),
            ]);

            $offer->items()->createMany($builtLines);
            $this->history->record($offer, null, OfferStatus::Draft, $actor);

            return $offer;
        });
    }

    /**
     * Edit a draft. A company change re-resolves manager_id and the agreement (non-manual prices are
     * re-resolved on every save, with the offer's price type) and drops a contact that doesn't belong to the new company.
     *
     * @param  array{company_id: int, contact_user_id?: ?int, valid_until?: ?string, notes?: ?string, price_type_id?: ?int, language?: ?string, offer_template_id?: ?int}  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function update(Offer $offer, User $actor, array $header, array $lines): Offer
    {
        return DB::transaction(function () use ($offer, $actor, $header, $lines): Offer {
            $locked = $this->lock($offer, OfferStatus::Draft);
            $company = $this->editableClient($locked, (int) $header['company_id']);
            $contactId = $this->contactFor($company, $header['contact_user_id'] ?? null, keep: $locked->contact_user_id);

            $locked->fill([
                'company_id' => $company->id,
                'contact_user_id' => $contactId,
                'price_agreement_id' => $this->prices->activeAgreement($company)?->id,
                'price_type_id' => $this->priceTypeFor($company, $header['price_type_id'] ?? $locked->price_type_id),
                'language' => $this->languageFor($header['language'] ?? $locked->language, $contactId),
                'offer_template_id' => array_key_exists('offer_template_id', $header) ? $this->templateFor($header['offer_template_id']) : $locked->offer_template_id,
                'valid_until' => $header['valid_until'] ?? $locked->valid_until,
                'notes' => $header['notes'] ?? null,
            ]);

            if ($locked->isDirty('company_id')) {
                $locked->manager_id = $company->manager_id ?? $actor->id;
            }

            $locked->save();
            $this->replaceLines($locked, $company, $lines);
            // Saving counts as activity even when nothing changed: the draft clean-up clock restarts.
            $locked->touch();

            return $locked;
        });
    }

    /**
     * Soft-delete a draft. Its number is not reused.
     */
    public function delete(Offer $offer, User $actor): void
    {
        DB::transaction(fn () => $this->lock($offer, OfferStatus::Draft, allowArchived: true)->delete());
    }

    /**
     * Mark a draft as sent to the chosen recipient (one of the company's contacts; null keeps the current one).
     * The customer link is created and ticked Public if it isn't yet (user, 2026-10-18), so it goes live now.
     */
    public function send(Offer $offer, User $actor, ?int $recipientUserId = null): Offer
    {
        return DB::transaction(function () use ($offer, $actor, $recipientUserId): Offer {
            $locked = $this->lock($offer, OfferStatus::Draft);
            $locked->load('items', 'company');

            if ($locked->items->isEmpty()) {
                throw new TransitionNotAllowed(__('crm.offers.errors.no_lines'));
            }

            if ($locked->items->contains(fn ($item): bool => (float) $item->qty <= 0)) {
                throw new TransitionNotAllowed(__('crm.offers.errors.bad_qty'));
            }

            // User 2026-12-06: no line without a price (0 not typed by hand), on every path that sends.
            if (($unpriced = UnpricedLines::count($locked->items)) > 0) {
                throw new TransitionNotAllowed(UnpricedLines::offerMessage($unpriced));
            }

            if ($locked->valid_until === null || $locked->valid_until->lt(today())) {
                throw new TransitionNotAllowed(__('crm.offers.errors.valid_until_past'));
            }

            if ($locked->price_type_id === null) {
                throw new TransitionNotAllowed(__('crm.offers.errors.price_type_required'));
            }

            $this->ensureClientActive($locked);

            if ($problem = self::templateProblem($locked)) {
                throw new TransitionNotAllowed($problem);
            }

            if ($recipientUserId !== null) {
                $contactId = $this->contactFor($locked->company, $recipientUserId);

                if ($contactId === null) {
                    throw new TransitionNotAllowed(__('crm.offers.errors.recipient_not_contact'));
                }

                $locked->contact_user_id = $contactId;
            } elseif ($locked->contact_user_id !== null && $this->contactFor($locked->company, $locked->contact_user_id) === null) {
                // A website requester whose contact link is still pending is not a recipient until confirmed (S4).
                throw new TransitionNotAllowed(__('crm.offers.errors.recipient_not_contact'));
            }

            $locked->forceFill([
                ...DocumentTotals::header($locked->items),
                'offer_template_id' => $locked->offer_template_id ?? OfferTemplate::defaultTemplate()?->id,
                'public_code' => $locked->public_code ?? OfferPublicLink::newCode(),
                'is_public' => true,
            ])->save();

            $recipient = $locked->contact()->first();
            $meta = $recipient === null ? null : [
                'recipient_name' => $recipient->name,
                'recipient_role' => $locked->company->contacts()->whereKey($recipient->id)->first()?->pivot?->contact_role?->value,
            ];

            $from = $locked->status;
            $locked->update(['status' => OfferStatus::Sent]);
            $this->history->record($locked, $from, OfferStatus::Sent, $actor, null, null, $meta);

            return $locked;
        });
    }

    /**
     * Staff "Create order": record the client's acceptance and create the order, all or nothing: if the order
     * can't be created the offer stays sent. One offer → one order.
     */
    public function accept(Offer $offer, User $actor): Order
    {
        return $this->performAccept($offer, $actor, StatusChangeSource::User, null, staffCreatesOrder: true);
    }

    /**
     * Tender "Won" (S15 review §1.3 A): the same acceptance as accept() — same lock, one order per offer, active client,
     * createFromOffer() — but allowed from sent or expired and without the valid_until check, because the portal's
     * result decides, not the offer's validity. The transition expired → accepted (or a sent offer past valid_until)
     * is recorded with meta won_after_expiry; both history rows carry tender_id. No credit check (that runs when the
     * order is accepted). The caller (TenderWorkflow::won) has locked the tender row first and authorised the actor.
     */
    public function acceptForTender(Offer $offer, User $actor, Tender $tender): Order
    {
        return DB::transaction(function () use ($offer, $actor, $tender): Order {
            $locked = Offer::query()->whereKey($offer->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw new TransitionNotAllowed(__('crm.offers.errors.gone'));
            }

            if (! in_array($locked->status, [OfferStatus::Sent, OfferStatus::Expired], true)) {
                throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
            }

            if (Order::withTrashed()->where('offer_id', $locked->id)->exists()) {
                throw new TransitionNotAllowed(__('crm.offers.errors.already_has_order'));
            }

            $this->ensureClientActive($locked);

            $wonAfterExpiry = $locked->status === OfferStatus::Expired || ($locked->valid_until !== null && $locked->valid_until->lt(today()));
            $meta = ['tender_id' => $tender->id, 'won_after_expiry' => $wonAfterExpiry];

            $from = $locked->status;
            $locked->update(['status' => OfferStatus::Accepted]);
            $this->history->record($locked, $from, OfferStatus::Accepted, $actor, null, null, $meta);

            return $this->orders->createFromOffer($locked, $actor, StatusChangeSource::User, ['tender_id' => $tender->id]);
        });
    }

    /**
     * The client accepts through the customer link (addendum A1): the same guards and order as the staff path,
     * plus the link itself must still be live with the code the client used. The manager is told by Telegram
     * once the transaction has committed.
     */
    public function acceptByCustomer(Offer $offer, string $publicCode, CustomerAcceptance $acceptance): Order
    {
        return $this->performAccept($offer, null, StatusChangeSource::CustomerLink, $acceptance, $publicCode);
    }

    private function performAccept(Offer $offer, ?User $actor, StatusChangeSource $source, ?CustomerAcceptance $acceptance, ?string $publicCode = null, bool $staffCreatesOrder = false): Order
    {
        return DB::transaction(function () use ($offer, $actor, $source, $acceptance, $publicCode, $staffCreatesOrder): Order {
            $locked = $this->lock($offer, OfferStatus::Sent);
            $locked->load('company');

            // S15 Q-A: no staff "Create order" on a tender's offer, for anyone; the order comes from the tender's Won (or
            // the customer link, which leaves the tender's status alone).
            if ($staffCreatesOrder && $locked->isLinkedToTender()) {
                throw new TransitionNotAllowed(__('tenders.errors.offer_in_tender'));
            }

            if ($publicCode !== null && (! $locked->is_public || ! hash_equals((string) $locked->public_code, $publicCode))) {
                throw new TransitionNotAllowed(__('crm.offers.errors.gone'));
            }

            if ($locked->valid_until !== null && $locked->valid_until->lt(today())) {
                throw new TransitionNotAllowed(__('crm.offers.errors.expired_on', ['date' => OfferDocument::sentenceDate($locked->valid_until)]));
            }

            if (Order::withTrashed()->where('offer_id', $locked->id)->exists()) {
                throw new TransitionNotAllowed(__('crm.offers.errors.already_has_order'));
            }

            $this->ensureClientActive($locked);

            $from = $locked->status;
            $locked->update(['status' => OfferStatus::Accepted]);
            $this->history->record($locked, $from, OfferStatus::Accepted, $actor, null, $actor === null ? $source : null, $acceptance?->offerMeta());

            $order = $this->orders->createFromOffer($locked, $actor, $source, $acceptance?->orderMeta());

            if ($acceptance !== null) {
                NotifyManagerOfOfferAccepted::dispatch($locked->id, $order->id)->afterCommit();
            }

            return $order;
        });
    }

    public function reject(Offer $offer, User $actor, ?string $reason = null): Offer
    {
        return DB::transaction(function () use ($offer, $actor, $reason): Offer {
            $locked = $this->lock($offer, OfferStatus::Sent);

            return $this->transition($locked, OfferStatus::Rejected, $actor, filled($reason) ? trim($reason) : null);
        });
    }

    /**
     * System-only: a sent offer whose valid_until is before today. Returns false when the offer
     * was accepted/rejected meanwhile or isn't due yet, so the daily job can skip it quietly.
     */
    public function expire(Offer $offer): bool
    {
        return DB::transaction(function () use ($offer): bool {
            $locked = Offer::query()->whereKey($offer->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OfferStatus::Sent || $locked->valid_until === null || ! $locked->valid_until->lt(today())) {
                return false;
            }

            $this->transition($locked, OfferStatus::Expired, null);

            return true;
        });
    }

    /**
     * System-only (nightly): archive a draft untouched since $untouchedSince. Not a status: archived_at is
     * set without touching updated_at, so the deletion clock keeps running from the last real edit.
     */
    public function archive(Offer $offer, Carbon $untouchedSince): bool
    {
        return DB::transaction(function () use ($offer, $untouchedSince): bool {
            $locked = Offer::query()->whereKey($offer->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OfferStatus::Draft || $locked->isArchived() || $locked->updated_at->gt($untouchedSince)) {
                return false;
            }

            $locked->timestamps = false;
            $locked->forceFill(['archived_at' => now()])->save();
            $this->history->event($locked, OfferStatus::Draft, DocumentHistoryEvent::Archived, null);

            return true;
        });
    }

    /**
     * Bring an archived draft back to the normal list as an ordinary draft. Restoring counts as activity.
     */
    public function unarchive(Offer $offer, User $actor): Offer
    {
        return DB::transaction(function () use ($offer, $actor): Offer {
            $locked = $this->lock($offer, OfferStatus::Draft, allowArchived: true);

            if (! $locked->isArchived()) {
                throw new TransitionNotAllowed(__('crm.offers.errors.not_archived'));
            }

            $locked->update(['archived_at' => null]);
            $this->history->event($locked, OfferStatus::Draft, DocumentHistoryEvent::Restored, $actor);

            return $locked;
        });
    }

    /**
     * System-only (nightly): soft-delete an archived draft untouched since $untouchedSince.
     */
    public function purgeArchived(Offer $offer, Carbon $untouchedSince): bool
    {
        return DB::transaction(function () use ($offer, $untouchedSince): bool {
            $locked = Offer::query()->whereKey($offer->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OfferStatus::Draft || ! $locked->isArchived() || $locked->updated_at->gt($untouchedSince)) {
                return false;
            }

            $this->history->event($locked, OfferStatus::Draft, DocumentHistoryEvent::Deleted, null);
            $locked->delete();

            return true;
        });
    }

    /**
     * Why the offer's template/language pair blocks sending, or null when it is fine (user, 2026-10-18):
     * the template (the offer's, else the default) must be active and its language complete. With no
     * templates at all the document simply has no template texts.
     */
    public static function templateProblem(Offer $offer): ?string
    {
        $template = $offer->offer_template_id !== null
            ? OfferTemplate::withTrashed()->find($offer->offer_template_id)
            : OfferTemplate::defaultTemplate();

        if ($template === null) {
            return OfferTemplate::query()->exists() ? __('crm.offers.errors.template_required') : null;
        }

        if ($template->trashed() || ! $template->is_active) {
            return __('crm.offers.errors.template_unavailable', ['template' => $template->name]);
        }

        if (! $template->isLanguageComplete($offer->language)) {
            return __('crm.offers.errors.template_language_incomplete', [
                'template' => $template->name,
                'language' => config("crm.locale_names.{$offer->language}", $offer->language),
            ]);
        }

        return null;
    }

    public static function draftArchiveDays(): int
    {
        return max(1, (int) Setting::lookup('offers.draft_archive_days', 30));
    }

    public static function draftDeleteDays(): int
    {
        return max(self::draftArchiveDays(), (int) Setting::lookup('offers.draft_delete_days', 60));
    }

    public static function defaultValidUntil(): Carbon
    {
        return today()->addDays((int) Setting::lookup('offers.default_validity_days', 14));
    }

    /**
     * Re-read the offer under a row lock and check its status there; what the caller loaded doesn't count.
     */
    private function lock(Offer $offer, OfferStatus $expected, bool $allowArchived = false): Offer
    {
        $locked = Offer::query()->whereKey($offer->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('crm.offers.errors.gone'));
        }

        if ($locked->status !== $expected) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
        }

        if (! $allowArchived && $locked->isArchived()) {
            throw new TransitionNotAllowed(__('crm.offers.errors.archived'));
        }

        return $locked;
    }

    private function transition(Offer $offer, OfferStatus $to, ?User $actor, ?string $comment = null): Offer
    {
        $from = $offer->status;
        $offer->update(['status' => $to]);
        $this->history->record($offer, $from, $to, $actor, $comment);

        return $offer;
    }

    /**
     * @param  list<array<string, mixed>>  $inputs
     */
    private function replaceLines(Offer $offer, Company $company, array $inputs): void
    {
        $existing = $offer->items()->orderBy('line_no')->get()->keyBy('id');
        $lines = $this->lines->build($company, $inputs, $existing, $offer->price_type_id);

        // Unchanged lines are left alone: re-creating them would mark the offer changed for 1C (QA 2026-10-20).
        if (self::sameLines($existing->values()->all(), $lines)) {
            return;
        }

        $offer->items()->delete();
        foreach ($lines as $line) {
            $offer->items()->create($line);
        }

        $offer->update(DocumentTotals::header($lines));
    }

    /**
     * Whether the built lines equal the stored ones, in order: product, snapshot, qty, price, discount and price source.
     *
     * @param  list<OfferItem>  $items
     * @param  list<array<string, mixed>>  $lines
     */
    private static function sameLines(array $items, array $lines): bool
    {
        if (count($items) !== count($lines)) {
            return false;
        }

        foreach ($lines as $index => $line) {
            $item = $items[$index];
            $source = $line['price_source'] instanceof PriceSource ? $line['price_source'] : PriceSource::from((string) $line['price_source']);

            if ((int) $item->line_no !== (int) $line['line_no']
                || $item->product_id !== $line['product_id']
                || $item->sku !== $line['sku'] || $item->name !== $line['name'] || $item->unit !== $line['unit']
                || round((float) $item->vat_rate, 2) !== round((float) $line['vat_rate'], 2)
                || round((float) $item->qty, 3) !== round((float) $line['qty'], 3)
                || round((float) $item->unit_price, 2) !== round((float) $line['unit_price'], 2)
                || round((float) $item->discount_pct, 2) !== round((float) $line['discount_pct'], 2)
                || $item->price_source !== $source) {
                return false;
            }
        }

        return true;
    }

    /**
     * The client a draft may be saved with: an active client, or (S4) the draft's own pending company when it is a
     * website draft waiting for client verification. That client is fixed: another company must be an active client.
     */
    private function editableClient(Offer $offer, int $companyId): Company
    {
        $current = $offer->isFromWebsite() ? Company::query()->find($offer->company_id) : null;

        if ($current !== null && $current->registration_status === RegistrationStatus::Pending) {
            if ($companyId !== (int) $current->id) {
                throw new TransitionNotAllowed(__('website.crm.errors.client_locked'));
            }

            return $current;
        }

        return $this->activeClient($companyId);
    }

    private function activeClient(int $companyId): Company
    {
        $company = Company::query()->activeClient()->find($companyId);

        if ($company === null) {
            throw new TransitionNotAllowed(__('crm.offers.errors.client_inactive'));
        }

        return $company;
    }

    private function ensureClientActive(Offer $offer): void
    {
        $company = Company::withTrashed()->find($offer->company_id);

        if ($company?->registration_status === RegistrationStatus::Pending && ! $company->trashed()) {
            throw new TransitionNotAllowed(__('website.crm.errors.verify_first'));
        }

        if ($company === null || ! $company->isActiveClient()) {
            throw new TransitionNotAllowed(__('crm.offers.errors.client_inactive'));
        }
    }

    /**
     * The contact only if they are an active contact of the company; otherwise none. $keep: the draft's current
     * contact, kept while linked at all (a website requester whose link is still pending, S4) but never a recipient.
     */
    private function contactFor(Company $company, ?int $contactUserId, ?int $keep = null): ?int
    {
        if ($contactUserId === null) {
            return null;
        }

        if ($contactUserId === $keep && CompanyUser::where('company_id', $company->id)->where('user_id', $contactUserId)->exists()) {
            return $contactUserId;
        }

        return $company->contacts()->whereKey($contactUserId)->exists() ? $contactUserId : null;
    }

    /**
     * The offer's own price type, else the client card's. Required: no fallback to the default type.
     */
    private function priceTypeFor(Company $company, ?int $priceTypeId): int
    {
        $priceTypeId ??= $company->price_type_id;

        if ($priceTypeId === null || ! PriceType::query()->whereKey($priceTypeId)->exists()) {
            throw new TransitionNotAllowed(__('crm.offers.errors.price_type_required'));
        }

        return $priceTypeId;
    }

    /**
     * The chosen document language, else the recipient's interface language, else uz.
     */
    private function languageFor(?string $language, ?int $contactUserId): string
    {
        $locales = config('crm.locales');

        if (in_array($language, $locales, true)) {
            return $language;
        }

        $contactLocale = $contactUserId === null ? null : User::query()->whereKey($contactUserId)->value('locale');

        return in_array($contactLocale, $locales, true) ? $contactLocale : 'uz';
    }

    private function templateFor(?int $templateId): ?int
    {
        if ($templateId !== null && OfferTemplate::query()->whereKey($templateId)->exists()) {
            return $templateId;
        }

        return OfferTemplate::defaultTemplate()?->id;
    }
}
