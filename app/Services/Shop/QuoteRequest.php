<?php

namespace App\Services\Shop;

use App\Enums\CompanyStatus;
use App\Enums\CompanyType;
use App\Enums\ContactPreference;
use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\OfferDeliveryChoice;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\RegistrationSource;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Enums\UzRegion;
use App\Jobs\NotifyStaffOfWebsiteRequest;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\DocumentSequence;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\StatusRecorder;
use App\Services\Pricing\DefaultPriceType;
use App\Services\Registrations\StirCheck;
use App\Services\Stir\StirLookupResult;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Request details" → a numbered draft Offer (S4, user 2026-10-31 + follow-ups after the business-analyst review).
 *
 * Spam: a filled honeypot field (HONEYPOT) gets a fake success and nothing is saved; at most 5 requests per 10 minutes
 * per IP and 3 per hour per phone. Phone +998 and 9 digits (9 digits alone get the +998), STIR 9 or 14 digits or
 * empty, consent required, delivery address (region of 14 + address) only for "deliver to address".
 *
 * Matching, in one transaction under atomic locks on the STIR and the phone (a double click makes one request):
 * 1. an approved company with the STIR (several: the oldest, noted);
 * 2. else the phone's contact and their primary company (unless a different STIR was typed);
 * 3. else a pending company with the STIR (reused) or a rejected one (re-opened as pending);
 * 4. else a new pending company "from website, unverified" + a Lead (source site) + a website registration in
 *    /crm/registrations + the contact user (typed phone, phone_verified_at null, no email, no role until approved).
 * A new person on a matched company becomes a pending contact link (not a Send recipient until confirmed); existing
 * people and companies are never overwritten. A phone that belongs to a staff user is never attached (internal note).
 *
 * The offer: draft, source website, the URL language, default template and validity, Client price type, Client
 * prices from the Quote List (SaaS lines at the calculator price, as manual prices), "price needed" lines at 0,
 * delivery + contact preference, the visitor's note as customer notes, channel/IP and flags as the internal note,
 * manager = the matched approved company's manager, else none (the "From website" queue). Then the staff Telegram
 * notice (NotifyStaffOfWebsiteRequest, ids only) and the Quote List is emptied.
 */
class QuoteRequest
{
    public const HONEYPOT = 'website';

    public const IP_LIMIT = 5;

    public const IP_DECAY_SECONDS = 600;

    public const PHONE_LIMIT = 3;

    public const PHONE_DECAY_SECONDS = 3600;

    public function __construct(
        private readonly QuoteList $quoteList,
        private readonly StirCheck $stirCheck,
        private readonly StatusRecorder $history,
    ) {}

    /**
     * @param  array<string, mixed>  $input  name, phone, company_name?, stir?, delivery (address|pickup|agree), region?, address?,
     *                                       contact_preference (phone|telegram), note?, consent, website (honeypot)
     * @param  string|null  $locale  the shop URL language (uz/ru/en)
     *
     * @throws ValidationException field errors, an empty list ('quote_list') or too many requests ('throttle')
     */
    public function submit(array $input, string $ip, ?string $locale = null): QuoteRequestResult
    {
        $locale = in_array($locale, config('crm.locales'), true) ? $locale : config('crm.default_locale');

        if (filled($input[self::HONEYPOT] ?? null)) {
            return $this->fakeResult($locale);
        }

        $data = $this->validate($input);
        $summary = $this->quoteList->summary($locale);

        if ($summary->isEmpty()) {
            throw ValidationException::withMessages(['quote_list' => $summary->dropped === []
                ? __('website.request.errors.empty')
                : __('website.request.errors.all_dropped', ['names' => implode(', ', $summary->dropped)])]);
        }

        $this->throttle($ip, $data['phone']);

        $stirCheck = $data['stir'] !== null && ! Company::where('tax_id', $data['stir'])->where('registration_status', RegistrationStatus::Approved)->exists()
            ? $this->stirCheck->check($data['stir'])
            : null;

        $offer = $this->withLocks($data, fn (): Offer => DB::transaction(fn (): Offer => $this->store($data, $summary, $ip, $locale, $stirCheck)));

        NotifyStaffOfWebsiteRequest::dispatch($offer->id);
        $this->quoteList->clear();

        return new QuoteRequestResult($offer->number, (int) $offer->total, (int) $offer->vat_total, $summary->count(), $summary->priceNeededCount(), $summary->dropped);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, phone: string, company_name: ?string, stir: ?string, delivery: OfferDeliveryChoice, region: ?UzRegion, address: ?string, contact_preference: ContactPreference, note: ?string}
     */
    private function validate(array $input): array
    {
        $prepared = [
            'name' => trim((string) ($input['name'] ?? '')),
            'phone' => self::normalizePhone((string) ($input['phone'] ?? '')),
            'company_name' => trim((string) ($input['company_name'] ?? '')),
            'stir' => preg_replace('/\s+/', '', (string) ($input['stir'] ?? '')),
            'delivery' => (string) ($input['delivery'] ?? ''),
            'region' => (string) ($input['region'] ?? ''),
            'address' => trim((string) ($input['address'] ?? '')),
            'contact_preference' => (string) ($input['contact_preference'] ?? ''),
            'note' => trim((string) ($input['note'] ?? '')),
            'consent' => $input['consent'] ?? null,
        ];

        $isAddress = $prepared['delivery'] === OfferDeliveryChoice::Address->value;

        Validator::make($prepared, [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'regex:/^998\d{9}$/'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'stir' => ['nullable', 'regex:/^(\d{9}|\d{14})$/'],
            'delivery' => ['required', Rule::enum(OfferDeliveryChoice::class)],
            'region' => [$isAddress ? 'required' : 'nullable', Rule::enum(UzRegion::class)],
            'address' => [$isAddress ? 'required' : 'nullable', 'string', 'max:500'],
            'contact_preference' => ['required', Rule::enum(ContactPreference::class)],
            'note' => ['nullable', 'string', 'max:2000'],
            'consent' => ['accepted'],
        ], [
            'phone.regex' => __('website.request.errors.phone'),
            'stir.regex' => __('website.request.errors.stir'),
            'consent.accepted' => __('website.request.errors.consent'),
        ], __('website.request.fields'))->validate();

        return [
            'name' => $prepared['name'],
            'phone' => $prepared['phone'],
            'company_name' => $prepared['company_name'] !== '' ? $prepared['company_name'] : null,
            'stir' => $prepared['stir'] !== '' ? $prepared['stir'] : null,
            'delivery' => OfferDeliveryChoice::from($prepared['delivery']),
            'region' => $isAddress ? UzRegion::from($prepared['region']) : null,
            'address' => $isAddress ? $prepared['address'] : null,
            'contact_preference' => ContactPreference::from($prepared['contact_preference']),
            'note' => $prepared['note'] !== '' ? $prepared['note'] : null,
        ];
    }

    /**
     * Digits only; 9 digits get the 998 country code ("90 123 45 67" → "998901234567").
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = User::normalizePhone($phone);

        return strlen($digits) === 9 ? '998'.$digits : $digits;
    }

    private function throttle(string $ip, string $phone): void
    {
        $limits = [
            'quote-request:ip:'.$ip => [self::IP_LIMIT, self::IP_DECAY_SECONDS],
            'quote-request:phone:'.$phone => [self::PHONE_LIMIT, self::PHONE_DECAY_SECONDS],
        ];

        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages(['throttle' => __('website.request.errors.throttled', [
                    'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
                ])]);
            }
        }

        foreach ($limits as $key => [, $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }

    /**
     * Run under atomic locks on the phone and (when given) the STIR, so two identical submits never create two
     * companies or two contacts (a missing row can't be locked with lockForUpdate).
     *
     * @template T
     *
     * @param  array{phone: string, stir: ?string}  $data
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLocks(array $data, callable $callback): mixed
    {
        $locks = array_filter([
            Cache::lock('quote-request:lock:phone:'.$data['phone'], 30),
            $data['stir'] !== null ? Cache::lock('quote-request:lock:stir:'.$data['stir'], 30) : null,
        ]);

        $held = [];

        try {
            foreach ($locks as $lock) {
                $lock->block(10);
                $held[] = $lock;
            }

            return $callback();
        } finally {
            array_map(fn (Lock $lock) => $lock->release(), $held);
        }
    }

    /**
     * @param  array{name: string, phone: string, company_name: ?string, stir: ?string, delivery: OfferDeliveryChoice, region: ?UzRegion, address: ?string, contact_preference: ContactPreference, note: ?string}  $data
     * @param  array{status: string, checked_at: string, result: StirLookupResult|null}|null  $stirCheck
     */
    private function store(array $data, QuoteListSummary $summary, string $ip, string $locale, ?array $stirCheck): Offer
    {
        $staffLocale = config('crm.default_locale');
        $flags = [];
        $stir = $data['stir'];

        $phoneOwner = User::where('phone', $data['phone'])->lockForUpdate()->first();
        $phoneIsStaff = false;

        if ($phoneOwner?->isStaff()) {
            $flags[] = __('website.request.note.staff_phone', ['phone' => '+'.$data['phone']], $staffLocale);
            $phoneOwner = null;
            $phoneIsStaff = true;
        }

        $company = null;

        if ($stir !== null) {
            $approved = Company::where('tax_id', $stir)->where('registration_status', RegistrationStatus::Approved)->orderBy('id')->lockForUpdate()->get();
            $company = $approved->first();

            if ($approved->count() > 1) {
                $flags[] = __('website.request.note.stir_shared', ['count' => $approved->count()], $staffLocale);
            }
        }

        if ($company === null && $phoneOwner !== null) {
            $primary = CompanyUser::where('user_id', $phoneOwner->id)->where('is_primary', true)->first()?->company;

            if ($primary !== null && $primary->registration_status !== RegistrationStatus::Rejected
                && ($stir === null || $primary->tax_id === null || $primary->tax_id === $stir)) {
                $company = Company::whereKey($primary->id)->lockForUpdate()->first();
            }
        }

        $needsRegistration = false;

        if ($company === null && $stir !== null) {
            $company = Company::where('tax_id', $stir)
                ->whereIn('registration_status', [RegistrationStatus::Pending, RegistrationStatus::Rejected])
                ->orderByRaw("case registration_status when 'pending' then 0 else 1 end")
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($company?->registration_status === RegistrationStatus::Rejected) {
                // A rejected company asks again: re-opened as pending with a new registration (as the Mini App does).
                $company->forceFill(['registration_status' => RegistrationStatus::Pending, 'registration_reviewed_by' => null, 'registration_reviewed_at' => null, 'is_client' => true])->save();
                $needsRegistration = true;
            }
        }

        if ($company === null) {
            $company = Company::create([
                'legal_name' => $stirCheck['result']?->legalName ?? $data['company_name'] ?? __('website.request.unnamed_company', ['name' => $data['name']], $staffLocale),
                'tax_id' => $stir,
                'is_client' => true,
                'is_supplier' => false,
                'status' => CompanyStatus::Active,
                'registration_status' => RegistrationStatus::Pending,
                'phone' => $data['phone'],
            ]);
            $needsRegistration = true;
        }

        if (! $company->isRegistrationApproved() && ! $needsRegistration && ! $company->registrations()->pending()->exists()) {
            $needsRegistration = true;
        }

        $person = $phoneOwner;

        if ($person === null && ! $phoneIsStaff) {
            $person = new User;
            $person->forceFill([
                'name' => $data['name'],
                'email' => null,
                'phone' => $data['phone'],
                'phone_verified_at' => null,
                'password' => Str::password(40),
                'locale' => $locale,
            ])->save();
        }

        $link = null;

        if ($person !== null) {
            $link = CompanyUser::where('company_id', $company->id)->where('user_id', $person->id)->first()
                ?? CompanyUser::create([
                    'company_id' => $company->id,
                    'user_id' => $person->id,
                    'contact_role' => ContactRole::Other,
                    'status' => ContactStatus::Pending,
                    'can_order' => true,
                ]);
        }

        $isApproved = $company->isRegistrationApproved();

        if ($isApproved && $link?->status === ContactStatus::Pending) {
            $flags[] = __('website.request.note.pending_contact', ['name' => $person->name, 'phone' => '+'.$data['phone']], $staffLocale);
        }

        if ($isApproved && $stir === null && $data['company_name'] !== null && $data['company_name'] !== $company->legal_name) {
            $flags[] = __('website.request.note.typed_company', ['name' => $data['company_name']], $staffLocale);
        }

        if ($isApproved && $stir !== null && $company->tax_id !== $stir) {
            $flags[] = __('website.request.note.typed_stir', ['stir' => $stir], $staffLocale);
        }

        if ($needsRegistration) {
            $this->openRegistration($company, $person, $data, $stirCheck);
        }

        $contactId = match (true) {
            $link?->status === ContactStatus::Active => $person->id,
            $isApproved => $company->recipientContact()?->id,
            default => $person?->id,
        };

        $lines = $this->offerLines($summary);
        $note = implode("\n", [
            __('website.request.note.channel', ['ip' => $ip, 'language' => config("crm.locale_names.{$locale}", $locale)], $staffLocale),
            ...$flags,
        ]);

        $offer = Offer::create([
            'status' => OfferStatus::Draft,
            'company_id' => $company->id,
            'manager_id' => $isApproved ? $company->manager_id : null,
            'created_by' => null,
            'contact_user_id' => $contactId,
            'requester_user_id' => $person?->id,
            'price_type_id' => DefaultPriceType::forStorefront()?->id,
            'language' => $locale,
            'offer_template_id' => OfferTemplate::defaultTemplate()?->id,
            'source' => OfferSource::Website,
            'currency' => 'UZS',
            'valid_until' => OfferWorkflow::defaultValidUntil()->toDateString(),
            'notes' => $note,
            'customer_notes' => $data['note'],
            'delivery_choice' => $data['delivery'],
            'delivery_region' => $data['region'],
            'delivery_address' => $data['address'],
            'contact_preference' => $data['contact_preference'],
            ...DocumentTotals::header($lines),
            'number' => DocumentSequence::next('offer'),
        ]);

        $offer->items()->createMany($lines);
        $this->history->record($offer, null, OfferStatus::Draft, null, null, StatusChangeSource::Storefront);

        return $offer;
    }

    /**
     * The lead and the website registration of an unknown visitor's company (one open registration per company).
     *
     * @param  array{name: string, phone: string, company_name: ?string, stir: ?string}  $data
     * @param  array{status: string, checked_at: string, result: mixed}|null  $stirCheck
     */
    private function openRegistration(Company $company, ?User $person, array $data, ?array $stirCheck): void
    {
        $lead = Lead::create([
            'name' => $data['name'],
            'company_name' => $data['company_name'] ?? $company->legal_name,
            'contact_phone' => $data['phone'],
            'source' => LeadSource::Site,
            'status' => LeadStatus::New,
        ]);

        $registration = CompanyRegistration::create([
            'user_id' => $person?->id,
            'company_id' => $company->id,
            'source' => RegistrationSource::Website,
            'lead_id' => $lead->id,
            'full_name' => $data['name'],
            'tax_id' => $data['stir'],
            'company_name' => $data['company_name'],
            'company_types' => [CompanyType::Buyer->value],
            'joined_existing_company' => false,
            'stir_lookup' => StirCheck::toStored($data['stir'] === null ? StirCheck::noStir() : ($stirCheck ?? $this->stirCheck->check($data['stir']))),
            'status' => RegistrationStatus::Pending,
        ]);

        $registration->statusHistory()->create([
            'to_status' => RegistrationStatus::Pending->value,
            'source' => StatusChangeSource::Storefront,
            'user_id' => null,
        ]);
    }

    /**
     * Offer item rows from the priced Quote List. A SaaS line is stored with its configuration in the name and as a
     * manual price (so the CRM never re-prices it with the 1C price); a "price needed" line has unit price 0.
     *
     * @return list<array<string, mixed>>
     */
    private function offerLines(QuoteListSummary $summary): array
    {
        $rows = [];

        foreach ($summary->lines as $index => $line) {
            $product = $line->product;
            $rows[] = [
                'line_no' => $index + 1,
                'product_id' => $product->id,
                'sku' => $product->sku,
                'name' => $line->isSaas() ? Str::limit($product->name.' — '.$line->configuration, 252) : $product->name,
                'unit' => $product->unit,
                'qty' => $line->qty,
                'unit_price' => $line->unitPrice ?? 0,
                // Shop lines are always priced automatically (Client price): the list price is the price itself.
                'list_unit_price' => $line->unitPrice,
                'discount_pct' => 0,
                'vat_rate' => (float) $product->vat_rate,
                'price_source' => $line->priceSource,
                'line_total' => $line->lineTotal,
                'vat_amount' => $line->vatAmount,
            ];
        }

        return $rows;
    }

    /**
     * What a bot that filled the honeypot sees: a plausible success; nothing is saved and no number is used.
     */
    private function fakeResult(string $locale): QuoteRequestResult
    {
        $summary = $this->quoteList->summary($locale);
        $this->quoteList->clear();

        return new QuoteRequestResult(
            sprintf('%s-%d-%06d', DocumentSequence::PREFIXES['offer'], now()->year, random_int(100, 999999)),
            $summary->total,
            $summary->vatTotal,
            $summary->count(),
            $summary->priceNeededCount(),
            $summary->dropped,
        );
    }
}
