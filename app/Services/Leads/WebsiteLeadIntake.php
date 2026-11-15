<?php

namespace App\Services\Leads;

use App\Enums\LabelMaterial;
use App\Enums\LeadKind;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyStaffOfWebsiteLead;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\LabelSpec;
use App\Models\Lead;
use App\Models\User;
use App\Services\Shop\ConsumablesFinder;
use App\Services\Shop\ProductSpecs;
use App\Services\Shop\QuoteRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Shop forms → Leads (S5, user 2026-11-04): "Get a commercial offer" without Quote List items, the custom-label print
 * request (/custom), the repair request (/service) and "Request a call".
 *
 * Spam, as for the S4 Quote List request: a filled honeypot (QuoteRequest::HONEYPOT) gets a fake success and nothing
 * is saved; at most QuoteRequest::IP_LIMIT forms per 10 minutes per IP and QuoteRequest::PHONE_LIMIT per hour per
 * phone (own counters, not shared with the Quote List request); phone +998 and 9 digits; consent required.
 *
 * The lead: source website, the form's kind, status new, unassigned (staff take it), the visitor's answers in
 * details. A known client is matched and linked, never changed: an approved company with the typed STIR (the oldest
 * when several), else the primary approved company of the person with that phone. A staff member's phone is never
 * matched. Then a Telegram notice to admins and sales managers with Telegram linked (NotifyStaffOfWebsiteLead, the
 * lead id only).
 */
class WebsiteLeadIntake
{
    /**
     * @param  array<string, mixed>  $input  name, phone, consent, website (honeypot), plus the kind's own fields:
     *                                       offer_request: need, company?, stir?; custom_label: roll_width,
     *                                       label_height, columns, core?, material?, quantity?, company?, comment?;
     *                                       repair: device_model, serial?, fault; callback: comment?
     * @param  string|null  $locale  the shop URL language
     * @param  string|null  $page  the shop path the form was sent from
     * @return Lead|null null when the honeypot was filled (the visitor is shown a success all the same)
     *
     * @throws ValidationException field errors or too many requests ('throttle')
     */
    public function submit(LeadKind $kind, array $input, string $ip, ?string $locale = null, ?string $page = null): ?Lead
    {
        $locale = in_array($locale, config('crm.locales'), true) ? $locale : config('crm.default_locale');

        if (filled($input[QuoteRequest::HONEYPOT] ?? null)) {
            return null;
        }

        $data = $this->validate($kind, $input);
        $this->throttle($ip, $data['phone']);

        $details = array_filter([
            ...$data['details'],
            'page' => $page !== null ? mb_substr($page, 0, 255) : null,
            'language' => $locale,
            'ip' => $ip,
        ], fn ($value): bool => $value !== null && $value !== '');

        $lead = DB::transaction(function () use ($kind, $data, $details): Lead {
            [$company, $person] = $this->match($data['stir'], $data['phone']);

            $lead = Lead::create([
                'name' => $data['name'],
                'company_name' => $data['company'] ?? $company?->legal_name,
                'contact_phone' => $data['phone'],
                'source' => LeadSource::Site,
                'status' => LeadStatus::New,
                'manager_id' => null,
                'kind' => $kind,
                'details' => $details,
                'matched_company_id' => $company?->id,
                'matched_user_id' => $person?->id,
            ]);

            $lead->statusHistory()->create([
                'to_status' => LeadStatus::New->value,
                'source' => StatusChangeSource::Storefront,
                'user_id' => null,
            ]);

            return $lead;
        });

        NotifyStaffOfWebsiteLead::dispatch($lead->id);

        return $lead;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, phone: string, stir: ?string, company: ?string, details: array<string, string|null>}
     */
    private function validate(LeadKind $kind, array $input): array
    {
        $text = fn (string $key): string => trim((string) ($input[$key] ?? ''));

        $prepared = [
            'name' => $text('name'),
            'phone' => QuoteRequest::normalizePhone((string) ($input['phone'] ?? '')),
            'consent' => $input['consent'] ?? null,
        ];

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'regex:/^998\d{9}$/'],
            'consent' => ['accepted'],
        ];

        $fields = match ($kind) {
            LeadKind::OfferRequest => ['need' => ['required', 'string', 'max:2000'], 'company' => ['nullable', 'string', 'max:255'], 'stir' => ['nullable', 'regex:/^(\d{9}|\d{14})$/']],
            LeadKind::CustomLabel => [
                'roll_width' => ['required'], 'label_height' => ['required'], 'columns' => ['required'], 'core' => ['nullable'],
                'material' => ['nullable', Rule::enum(LabelMaterial::class)], 'quantity' => ['nullable', 'string', 'max:60'],
                'company' => ['nullable', 'string', 'max:255'], 'comment' => ['nullable', 'string', 'max:2000'],
            ],
            LeadKind::Repair => ['device_model' => ['required', 'string', 'max:120'], 'serial' => ['nullable', 'string', 'max:60'], 'fault' => ['required', 'string', 'max:2000']],
            LeadKind::Callback => ['comment' => ['nullable', 'string', 'max:1000']],
        };

        foreach ($fields as $key => $fieldRules) {
            $prepared[$key] = $key === 'stir' ? preg_replace('/\s+/', '', $text($key)) : $text($key);
            $rules[$key] = $fieldRules;
        }

        $validator = Validator::make($prepared, $rules, [
            'phone.regex' => __('website.request.errors.phone'),
            'stir.regex' => __('website.request.errors.stir'),
            'consent.accepted' => __('website.request.errors.consent'),
        ], __('forms.fields'));

        $size = [];

        if ($kind === LeadKind::CustomLabel) {
            $validator->after(function ($validator) use ($prepared, &$size): void {
                $size = $this->labelSize($prepared, $validator->errors());
            });
        }

        $validator->validate();

        $details = collect($fields)->keys()->reject(fn (string $key): bool => in_array($key, ['stir', 'company'], true))
            ->mapWithKeys(fn (string $key): array => [$key => $prepared[$key] !== '' ? $prepared[$key] : null])
            ->all();

        $stir = $prepared['stir'] ?? '';
        $company = $prepared['company'] ?? '';

        return [
            'name' => $prepared['name'],
            'phone' => $prepared['phone'],
            'stir' => $stir !== '' ? $stir : null,
            'company' => $company !== '' ? $company : null,
            'details' => [...$details, ...$size, 'company' => $company !== '' ? $company : null, 'stir' => $stir !== '' ? $stir : null],
        ];
    }

    /**
     * The custom label's size, as the widget checks it: roll width and label height within the finder's limits
     * (comma or dot decimals), 1–6 across with each label at least the minimum width, core within 10–100 mm.
     *
     * @param  array<string, mixed>  $prepared
     * @return array<string, string>
     */
    private function labelSize(array $prepared, MessageBag $errors): array
    {
        $geometry = config('shop.label_geometry');
        $format = fn (float $value): string => ProductSpecs::formatNumber($value);
        $rollMin = LabelSpec::rollWidthFor((float) $geometry['min_label_width_mm']);
        $rollMax = (float) ConsumablesFinder::LABEL_WIDTH_MAX;
        $number = fn (string $key): ?float => is_numeric($raw = str_replace(',', '.', (string) $prepared[$key])) ? round((float) $raw, 1) : null;

        $roll = $number('roll_width');
        $height = $number('label_height');
        $core = $prepared['core'] === '' ? null : $number('core');
        $columns = filter_var($prepared['columns'], FILTER_VALIDATE_INT);

        if ($roll === null || $roll < $rollMin || $roll > $rollMax) {
            $errors->add('roll_width', __('shop.label_widget.errors.roll_width', ['min' => $format($rollMin), 'max' => $format($rollMax)]));
        }

        if ($height === null || $height < ConsumablesFinder::LABEL_HEIGHT_MIN || $height > ConsumablesFinder::LABEL_HEIGHT_MAX) {
            $errors->add('label_height', __('shop.label_widget.errors.height', ['min' => $format(ConsumablesFinder::LABEL_HEIGHT_MIN), 'max' => $format(ConsumablesFinder::LABEL_HEIGHT_MAX)]));
        }

        if ($columns === false || $columns < $geometry['min_columns'] || $columns > $geometry['max_columns']) {
            $errors->add('columns', __('forms.errors.columns', ['min' => $geometry['min_columns'], 'max' => $geometry['max_columns']]));
        } elseif ($roll !== null && ! $errors->has('roll_width') && ! LabelSpec::isValidSplit($roll, $columns)) {
            $errors->add('columns', __('shop.label_widget.errors.narrow', ['width' => $format(LabelSpec::labelWidthFor($roll, $columns)), 'min' => $format((float) $geometry['min_label_width_mm'])]));
        }

        if ($prepared['core'] !== '' && ($core === null || $core < ConsumablesFinder::CORE_MIN || $core > ConsumablesFinder::CORE_MAX)) {
            $errors->add('core', __('forms.errors.core', ['min' => ConsumablesFinder::CORE_MIN, 'max' => ConsumablesFinder::CORE_MAX]));
        }

        if ($errors->hasAny(['roll_width', 'label_height', 'columns', 'core'])) {
            return [];
        }

        // Stored with a dot ("47.5"), whatever the page language.
        $plain = fn (float $value): string => (string) round($value, 1);

        return [
            'roll_width' => $plain($roll),
            'label_width' => $plain(LabelSpec::labelWidthFor($roll, (int) $columns)),
            'label_height' => $plain($height),
            'columns' => (string) $columns,
            'core' => $core !== null ? $plain($core) : null,
        ];
    }

    private function throttle(string $ip, string $phone): void
    {
        $limits = [
            'website-lead:ip:'.$ip => [QuoteRequest::IP_LIMIT, QuoteRequest::IP_DECAY_SECONDS],
            'website-lead:phone:'.$phone => [QuoteRequest::PHONE_LIMIT, QuoteRequest::PHONE_DECAY_SECONDS],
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
     * The known client behind the form: an approved company with the STIR (oldest first), else the phone owner's
     * primary approved company; and the phone owner (never a staff member).
     *
     * @return array{0: ?Company, 1: ?User}
     */
    private function match(?string $stir, string $phone): array
    {
        $person = User::where('phone', $phone)->first();

        if ($person?->isStaff()) {
            $person = null;
        }

        $company = $stir !== null
            ? Company::where('tax_id', $stir)->where('registration_status', RegistrationStatus::Approved)->orderBy('id')->first()
            : null;

        if ($company === null && $person !== null) {
            $primary = CompanyUser::where('user_id', $person->id)->where('is_primary', true)->first()?->company;
            $company = $primary?->isRegistrationApproved() && ! $primary->trashed() ? $primary : null;
        }

        return [$company, $person];
    }
}
