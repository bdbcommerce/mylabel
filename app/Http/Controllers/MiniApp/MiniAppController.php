<?php

namespace App\Http\Controllers\MiniApp;

use App\Enums\CompanyType;
use App\Enums\OfferStatus;
use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\MiniApp\MiniAppAccess;
use App\Services\Registrations\RegistrationSubmitter;
use App\Services\Shop\Storefront;
use App\Services\Stir\StirLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Telegram Mini App JSON API (/api/mini-app/*). Every route runs behind VerifyTelegramInitData, so the person is
 * the verified Telegram user; section routes also behind EnsureMiniAppSection. Backend only: the Mini App screens
 * are being designed separately.
 */
class MiniAppController extends Controller
{
    private const LIST_LIMIT = 50;

    public function __construct(private MiniAppAccess $access) {}

    /**
     * The first screen: state (phone_required / registration_form / pending / rejected / approved / staff), the
     * person, their registration, companies, sections and manager contact.
     */
    public function state(Request $request): JsonResponse
    {
        return response()->json($this->access->describe($this->account($request), $this->user($request)));
    }

    /**
     * Which sections the person has, each with "available" (false = coming soon).
     */
    public function sections(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['state' => $this->access->stateFor($user), 'sections' => $this->access->sectionsFor($user)]);
    }

    /**
     * STIR preview for the form. Never tells whether the STIR is already a company in the CRM.
     */
    public function stir(Request $request, StirLookup $stirLookup, string $stir): JsonResponse
    {
        if ($this->access->stateFor($this->user($request)) === MiniAppAccess::STATE_PHONE_REQUIRED) {
            return response()->json(['message' => __('telegram.mini_app.cannot_submit.phone_required')], 409);
        }

        if (! $stirLookup->isConfigured()) {
            return response()->json(['configured' => false, 'found' => false, 'company' => null]);
        }

        $result = $stirLookup->find($stir);

        return response()->json([
            'configured' => true,
            'found' => $result !== null,
            'company' => $result === null ? null : ['legal_name' => $result->legalName, 'address' => $result->address],
        ]);
    }

    public function register(Request $request, RegistrationSubmitter $submitter): JsonResponse
    {
        $user = $this->user($request);

        if ($user === null || $this->access->stateFor($user) === MiniAppAccess::STATE_PHONE_REQUIRED) {
            return response()->json(['message' => __('telegram.mini_app.cannot_submit.phone_required')], 409);
        }

        $input = $request->validate([
            'full_name' => ['required', 'string', 'min:3', 'max:255'],
            'stir' => ['required', 'string', 'regex:/^\d{9}$/'],
            'company_types' => ['required', 'array', 'min:1', 'max:4'],
            'company_types.*' => ['required', 'string', 'distinct', Rule::enum(CompanyType::class)->only(CompanyType::general())],
            'company_name' => ['nullable', 'string', 'max:255'],
            'wants_dealer_prices' => ['sometimes', 'boolean'],
        ], [
            'stir.regex' => __('telegram.mini_app.stir_format'),
        ], [
            'full_name' => __('telegram.mini_app.fields.full_name'),
            'stir' => __('telegram.mini_app.fields.stir'),
            'company_types' => __('telegram.mini_app.fields.company_types'),
            'company_types.*' => __('telegram.mini_app.fields.company_types'),
            'company_name' => __('telegram.mini_app.fields.company_name'),
        ]);

        // The shop's "Become a dealer" link opens the Mini App with start_param "dealer" (signed in initData), S5.
        $input['wants_dealer_prices'] = $request->boolean('wants_dealer_prices')
            || $request->attributes->get('telegram_start_param') === Storefront::DEALER_START_PARAM;

        $submitter->submit($user, $this->account($request), $input);

        return response()->json($this->access->describe($this->account($request), $user->refresh()), 201);
    }

    /**
     * Buyer section: the offers sent to the person's buyer companies (no drafts, no archived).
     */
    public function offers(Request $request): JsonResponse
    {
        $offers = Offer::query()
            ->whereIn('company_id', $this->access->companyIdsFor($this->user($request), CompanyType::Buyer))
            ->where('status', '!=', OfferStatus::Draft)
            ->whereNull('archived_at')
            ->latest()
            ->limit(self::LIST_LIMIT)
            ->get();

        return response()->json(['data' => $offers->map(fn (Offer $offer): array => [
            'id' => $offer->id,
            'number' => $offer->number,
            'status' => $offer->status->value,
            'status_label' => $offer->status->label(),
            'total' => (float) $offer->total,
            'currency' => $offer->currency,
            'valid_until' => $offer->valid_until?->toDateString(),
            'created_at' => $offer->created_at?->toIso8601String(),
        ])->values()]);
    }

    /**
     * Buyer section: the orders of the person's buyer companies.
     */
    public function orders(Request $request): JsonResponse
    {
        $orders = Order::query()
            ->whereIn('company_id', $this->access->companyIdsFor($this->user($request), CompanyType::Buyer))
            ->latest()
            ->limit(self::LIST_LIMIT)
            ->get();

        return response()->json(['data' => $orders->map(fn (Order $order): array => [
            'id' => $order->id,
            'number' => $order->number,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'total' => (float) $order->total,
            'created_at' => $order->created_at?->toIso8601String(),
        ])->values()]);
    }

    /**
     * Supplier section: purchase orders already sent to the person's supplier companies.
     */
    public function purchaseOrders(Request $request): JsonResponse
    {
        $purchaseOrders = PurchaseOrder::query()
            ->whereIn('company_id', $this->access->companyIdsFor($this->user($request), CompanyType::Supplier))
            ->whereIn('status', [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received, PurchaseOrderStatus::Closed])
            ->latest()
            ->limit(self::LIST_LIMIT)
            ->get();

        return response()->json(['data' => $purchaseOrders->map(fn (PurchaseOrder $purchaseOrder): array => [
            'id' => $purchaseOrder->id,
            'number' => $purchaseOrder->number,
            'status' => $purchaseOrder->status->value,
            'status_label' => $purchaseOrder->status->label(),
            'total' => (float) $purchaseOrder->total,
            'currency' => $purchaseOrder->currency,
            'expected_at' => $purchaseOrder->expected_at?->toDateString(),
            'created_at' => $purchaseOrder->created_at?->toIso8601String(),
        ])->values()]);
    }

    private function user(Request $request): ?User
    {
        return $request->attributes->get('mini_app_user');
    }

    private function account(Request $request): TelegramAccount
    {
        return $request->attributes->get('telegram_account');
    }
}
