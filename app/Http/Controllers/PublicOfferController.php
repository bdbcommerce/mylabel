<?php

namespace App\Http\Controllers;

use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Models\User;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OfferPublicLink;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Settings\CompanyDetails;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The offer's customer link (user decisions 2026-10-18, addendum A1/A4): a plain controller + Blade, no
 * Livewire (nothing internal is serialised into the page). Only the 16-character code is checked; unknown,
 * malformed, disabled, regenerated, draft, archived and deleted all get the same 404. A sent, valid offer of an
 * active client shows the document with Print / PDF / Accept; any other state only a short notice with the
 * date and the manager's contact. The page is always in the offer's language.
 */
class PublicOfferController extends Controller
{
    /**
     * User agents of link-preview fetchers (Telegram, WhatsApp, Facebook, ...): they never count or trigger anything.
     */
    public const PREVIEW_BOTS = '/TelegramBot|WhatsApp|facebookexternalhit|Facebot|Twitterbot|Slackbot|LinkedInBot|Discordbot|SkypeUriPreview|vkShare|Viber|Googlebot|bingbot|YandexBot/i';

    public function show(Request $request, string $link): SymfonyResponse
    {
        $offer = $this->resolve($link);

        if ($offer === null) {
            return $this->notFound();
        }

        $code = (string) $offer->public_code;

        return OfferDocument::inLanguage($offer, function () use ($request, $offer, $code): Response {
            $data = OfferDocument::data($offer);
            $state = self::state($offer);
            $view = match (true) {
                $request->session()->get('offer_accepted') === $code => 'offer-public.success',
                $state !== 'open' => 'offer-public.notice',
                default => 'offer-public.show',
            };

            return response()->view($view, [
                ...$data,
                'state' => $state,
                'link' => $offer->publicSlug(),
                'isStaff' => self::viewerIsStaff($request),
                'confirmOpen' => $request->boolean('accept') || $request->session()->has('errors'),
                'acceptedName' => $request->session()->get('offer_accepted_name'),
                'stateDate' => self::stateDate($offer, $state),
                'daysLeft' => $offer->valid_until === null ? null : (int) today()->diffInDays($offer->valid_until, false),
                'og' => self::openGraph($offer, $state, $data),
            ]);
        });
    }

    public function pdf(string $link): SymfonyResponse
    {
        $offer = $this->resolve($link);

        if ($offer === null || self::state($offer) !== 'open') {
            return $this->notFound();
        }

        return OfferDocument::pdf($offer);
    }

    public function accept(Request $request, string $link, OfferWorkflow $workflow): SymfonyResponse
    {
        $offer = $this->resolve($link);

        if ($offer === null) {
            return $this->notFound();
        }

        // Staff record acceptance in the CRM ("Create order"), never as the client through the link.
        abort_if(self::viewerIsStaff($request), 403);

        $code = (string) $offer->public_code;
        $back = route('offers.public', ['link' => $offer->publicSlug()]);

        if (self::state($offer) !== 'open') {
            return $this->afterRefusal($request, $code, $back);
        }

        $input = [
            'customer_name' => CustomerAcceptance::cleanName((string) $request->input('customer_name')),
            'customer_phone' => (string) $request->input('customer_phone'),
        ];

        $validator = OfferDocument::inLanguage($offer, fn () => Validator::make($input, [
            'customer_name' => ['required', 'string', 'min:2', 'max:100', 'regex:/\p{L}/u'],
            'customer_phone' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail): void {
                if (CustomerAcceptance::normalizePhone((string) $value) === null) {
                    $fail(__('offer_document.accept.errors.phone'));
                }
            }],
        ], [
            'customer_name.*' => __('offer_document.accept.errors.name'),
            'customer_phone.required' => __('offer_document.accept.errors.phone'),
            'customer_phone.max' => __('offer_document.accept.errors.phone'),
        ]));

        // Evaluated in the offer language too: the phone rule builds its message lazily.
        if (OfferDocument::inLanguage($offer, fn (): bool => $validator->fails())) {
            // No #accept fragment: the browser's fragment navigation would run after the dialog opened and take focus
            // away from the first invalid field (the page script focuses it).
            return redirect()->to($back.'?accept=1')->withErrors($validator)->withInput($input);
        }

        $acceptance = new CustomerAcceptance(
            $input['customer_name'],
            CustomerAcceptance::normalizePhone($input['customer_phone']),
            $request->ip(),
            $request->userAgent(),
        );

        try {
            $workflow->acceptByCustomer($offer, $code, $acceptance);
        } catch (TransitionNotAllowed|UniqueConstraintViolationException) {
            return $this->afterRefusal($request, $code, $back);
        }

        $request->session()->push('offer_accepted_codes', $code);
        $request->session()->flash('offer_accepted', $code);
        $request->session()->flash('offer_accepted_name', $acceptance->name);

        return redirect()->to($back);
    }

    /**
     * Open (the offer and Accept), accepted, expired (incl. overdue before the nightly job) or closed
     * (rejected, or the client is blocked/deleted: the word "blocked" is never shown).
     */
    public static function state(Offer $offer): string
    {
        return match (true) {
            $offer->status === OfferStatus::Accepted => 'accepted',
            $offer->status === OfferStatus::Expired, $offer->isOverdue() => 'expired',
            $offer->status === OfferStatus::Sent && $offer->company?->isActiveClient() === true => 'open',
            default => 'closed',
        };
    }

    public static function isPreviewBot(?string $userAgent): bool
    {
        return $userAgent !== null && preg_match(self::PREVIEW_BOTS, $userAgent) === 1;
    }

    /**
     * Signed-in staff ("Open as customer") see a banner and no Accept. The link pages use their own session
     * (PublicOfferSession), so the main CRM session is looked up read-only from its cookie.
     */
    public static function viewerIsStaff(Request $request): bool
    {
        $user = $request->user();

        if ($user === null) {
            $staffSession = $request->attributes->get('staff_session');
            $sessionId = is_array($staffSession) ? $request->cookie($staffSession['cookie']) : null;

            if (is_string($sessionId) && $staffSession['driver'] === 'database') {
                $userId = DB::table($staffSession['table'])->where('id', $sessionId)->value('user_id');
                $user = $userId === null ? null : User::find($userId);
            }
        }

        return $user !== null && $user->can('crm.access');
    }

    /**
     * A generated, ticked, sent (not archived, not deleted) offer with exactly this code; else null.
     */
    private function resolve(string $link): ?Offer
    {
        $code = OfferPublicLink::codeFrom($link);

        if ($code === null) {
            return null;
        }

        $offer = Offer::query()->with(['company', 'manager'])->where('public_code', $code)->first();

        return $offer !== null && $offer->hasLiveLink() && hash_equals((string) $offer->public_code, $code) ? $offer : null;
    }

    /**
     * The same body and status for every link that doesn't open.
     */
    private function notFound(): Response
    {
        return response()->view('offer-public.not-found', ['og' => ['site_name' => CompanyDetails::current()->brandName()]], 404);
    }

    /**
     * The accept was refused (accepted meanwhile, closed, overdue, link changed): a double submit from the browser
     * that just accepted shows the success screen again; anyone else gets the page, which now shows the notice.
     */
    private function afterRefusal(Request $request, string $code, string $back): RedirectResponse
    {
        if (in_array($code, (array) $request->session()->get('offer_accepted_codes', []), true)) {
            $request->session()->flash('offer_accepted', $code);
            $request->session()->keep('offer_accepted_name');
        }

        return redirect()->to($back);
    }

    private static function stateDate(Offer $offer, string $state): ?string
    {
        $date = match ($state) {
            'accepted' => $offer->statusHistory->last(fn ($entry): bool => $entry->event === null && $entry->to_status === OfferStatus::Accepted->value)?->created_at,
            'expired' => $offer->valid_until,
            'closed' => $offer->statusHistory->last(fn ($entry): bool => $entry->event === null && $entry->to_status === OfferStatus::Rejected->value)?->created_at,
            default => null,
        };

        return OfferDocument::date($date);
    }

    /**
     * Link-preview tags in the offer's language, without the total (user, 2026-10-18). Closed offers get neutral
     * text with no client details, since chat apps cache previews.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, ?string>
     */
    private static function openGraph(Offer $offer, string $state, array $data): array
    {
        $site = $data['company']->brandName();
        $title = $data['texts']['title'].' '.__('offer_document.number').' '.$offer->number;
        $template = $data['template'];
        $image = OfferDocument::image($template?->preview_image_path ?? $template?->logo_path ?? $data['company']->get('logo_path'), false);

        return [
            'site_name' => $site,
            'title' => $title,
            'description' => $state === 'open'
                ? __('offer_document.og.description', ['client' => $offer->company?->legal_name, 'count' => $offer->items->count(), 'date' => $data['validUntil']])
                : __('offer_document.og.closed', ['number' => $offer->number]),
            'url' => route('offers.public', ['link' => $offer->publicSlug()]),
            'image' => $image === null ? null : url($image),
            'locale' => ['uz' => 'uz_UZ', 'ru' => 'ru_RU', 'en' => 'en_US'][$offer->language] ?? 'uz_UZ',
        ];
    }
}
