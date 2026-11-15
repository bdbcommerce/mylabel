<?php

namespace App\Services\Registrations;

use App\Enums\ContactStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\OneCSyncType;
use App\Enums\SyncTrigger;
use App\Jobs\PushOfferToOneC;
use App\Jobs\RunOneCSync;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\User;
use App\Services\Contacts\ParticipantRoles;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\OfferSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * What happens to a company's website drafts when its verification ends (S4 follow-ups, user 2026-10-31). The hooks
 * run on the company becoming approved / rejected, whichever registration did it (a later Mini App join of the same
 * STIR included). Call inside the review transaction; 1C work is queued after commit.
 *
 * - Approved: drafts with no manager get the company's manager; the company is created in 1C first (by its STIR, when
 *   1C is configured and it has no 1C id yet), then the drafts are pushed. Until then they were "Waiting for client
 *   verification" (OfferSync never pushes a draft of a pending company).
 * - Rejected: the drafts are soft-deleted (numbers are not reused; they never reached 1C).
 * - Moved ("Belongs to existing company…"): the drafts go to the chosen company with its manager when they had none.
 */
class WebsiteDrafts
{
    public function __construct(private StatusRecorder $history, private OfferSync $offerSync) {}

    /**
     * @return Builder<Offer>
     */
    public static function query(Company $company): Builder
    {
        return Offer::query()
            ->where('company_id', $company->id)
            ->where('source', OfferSource::Website)
            ->where('status', OfferStatus::Draft);
    }

    public function onCompanyApproved(Company $company, User $reviewer): void
    {
        $drafts = self::query($company)->lockForUpdate()->get();

        foreach ($drafts as $draft) {
            $changes = ['sync_pending_since' => now()];

            if ($draft->manager_id === null && $company->manager_id !== null) {
                $changes['manager_id'] = $company->manager_id;
                $this->history->event($draft, OfferStatus::Draft, DocumentHistoryEvent::Assigned, $reviewer, User::whereKey($company->manager_id)->value('name'));
            }

            // A plain write: the push is queued below, after the company exists in 1C.
            Offer::whereKey($draft->id)->toBase()->update($changes);
            $this->offerSync->markChanged($draft->id, dispatch: false);
        }

        $this->queueOneC($company, $drafts->pluck('id'), $reviewer);
    }

    public function onCompanyRejected(Company $company, User $reviewer): void
    {
        foreach (self::query($company)->lockForUpdate()->get() as $draft) {
            $this->history->event($draft, OfferStatus::Draft, DocumentHistoryEvent::Deleted, $reviewer, __('website.crm.history.rejected_client', [], config('crm.default_locale')));
            $draft->delete();
        }
    }

    /**
     * Move the drafts to the company staff found the request really belongs to. Returns how many moved.
     */
    public function moveTo(Company $from, Company $to, User $reviewer): int
    {
        $drafts = self::query($from)->lockForUpdate()->get();

        foreach ($drafts as $draft) {
            $draft->company_id = $to->id;

            if ($draft->manager_id === null) {
                $draft->manager_id = $to->manager_id;
            }

            $draft->save();
            $this->history->event($draft, OfferStatus::Draft, DocumentHistoryEvent::ClientChanged, $reviewer, $to->legal_name);
        }

        return $drafts->count();
    }

    /**
     * Confirm the website requester as a contact of the offer's (approved) company: their pending link becomes active
     * and they get the participant roles of the company's types. A pending company is confirmed by approving its
     * registration instead.
     *
     * @throws TransitionNotAllowed
     */
    public function confirmRequester(Offer $offer, User $actor): CompanyUser
    {
        return DB::transaction(function () use ($offer): CompanyUser {
            $company = Company::whereKey($offer->company_id)->lockForUpdate()->first();
            $link = $offer->requester_user_id === null ? null : CompanyUser::where('company_id', $offer->company_id)
                ->where('user_id', $offer->requester_user_id)
                ->lockForUpdate()
                ->first();

            if ($company === null || ! $company->isRegistrationApproved()) {
                throw new TransitionNotAllowed(__('website.crm.errors.verify_first'));
            }

            if ($link === null || $link->status !== ContactStatus::Pending) {
                throw new TransitionNotAllowed(__('website.crm.errors.nothing_to_confirm'));
            }

            $link->update(['status' => ContactStatus::Active]);
            $user = User::find($offer->requester_user_id);

            if ($user !== null) {
                app(ParticipantRoles::class)->sync($user);
            }

            return $link;
        });
    }

    /**
     * The requester's contact link on the offer's company when it is still pending, else null.
     */
    public static function pendingRequesterLink(Offer $offer): ?CompanyUser
    {
        if ($offer->requester_user_id === null) {
            return null;
        }

        return CompanyUser::where('company_id', $offer->company_id)
            ->where('user_id', $offer->requester_user_id)
            ->where('status', ContactStatus::Pending)
            ->first();
    }

    /**
     * Company create in 1C after commit (its success pushes the drafts); just the pushes when the company needs no
     * create (already has a 1C id, no STIR, or that endpoint isn't configured). Drafts never go without the 1C id.
     *
     * @param  Collection<int, string>  $offerIds
     */
    private function queueOneC(Company $company, Collection $offerIds, User $reviewer): void
    {
        $pushes = OfferSync::isConfigured() ? $offerIds->map(fn (string $id): PushOfferToOneC => new PushOfferToOneC($id))->all() : [];
        $createsCompany = OneCSyncType::CompanyCreate->isConfigured() && filled($company->tax_id) && blank($company->external_1c_id);

        if (! $createsCompany && $pushes === []) {
            return;
        }

        // A successful create queues the drafts' pushes itself (OfferSync::companyReady); a failed one leaves them
        // due, and the scheduled Offers → 1C run creates the company first (S4 QA D1).
        $jobs = $createsCompany
            ? [new RunOneCSync(OneCSyncType::CompanyCreate, SyncTrigger::Event, $reviewer->id, (string) $company->id)]
            : $pushes;

        DB::afterCommit(fn () => count($jobs) === 1 ? dispatch($jobs[0]) : Bus::chain($jobs)->dispatch());
    }
}
