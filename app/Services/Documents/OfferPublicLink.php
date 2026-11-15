<?php

namespace App\Services\Documents;

use App\Enums\OfferStatus;
use App\Models\Offer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The offer's customer link (user, 2026-10-18): /offer/{OFFER-NUMBER}-{16-char code}. Only the code is
 * checked. It can be prepared on a draft but only opens once the offer was sent; unticking Public turns
 * it off; regenerating replaces the code so the old link stops working. Authorization is the caller's job.
 */
class OfferPublicLink
{
    public const CODE_LENGTH = 16;

    /**
     * Create the code if missing and tick Public.
     */
    public function enable(Offer $offer): Offer
    {
        return $this->locked($offer, function (Offer $locked): void {
            $locked->forceFill([
                'public_code' => $locked->public_code ?? self::newCode(),
                'is_public' => true,
            ])->save();
        });
    }

    /**
     * Untick Public: the same link answers 404 until ticked again.
     */
    public function disable(Offer $offer): Offer
    {
        return $this->locked($offer, fn (Offer $locked) => $locked->forceFill(['is_public' => false])->save());
    }

    /**
     * A new code; the old link stops working at once.
     */
    public function regenerate(Offer $offer): Offer
    {
        return $this->locked($offer, fn (Offer $locked) => $locked->forceFill(['public_code' => self::newCode(), 'is_public' => true])->save());
    }

    /**
     * The 16-character code from a link segment ("OFR-2026-000148-k7Rm2xQp9WtL4bNa" or the bare code), or null
     * when it is malformed, so a malformed link never reaches the database.
     */
    public static function codeFrom(string $segment): ?string
    {
        $code = str_contains($segment, '-') ? Str::afterLast($segment, '-') : $segment;

        return preg_match('/^[A-Za-z0-9]{'.self::CODE_LENGTH.'}$/', $code) ? $code : null;
    }

    public static function newCode(): string
    {
        do {
            $code = Str::random(self::CODE_LENGTH);
        } while (Offer::withTrashed()->where('public_code', $code)->exists());

        return $code;
    }

    /**
     * @param  callable(Offer): mixed  $change
     */
    private function locked(Offer $offer, callable $change): Offer
    {
        return DB::transaction(function () use ($offer, $change): Offer {
            $locked = Offer::query()->whereKey($offer->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw new TransitionNotAllowed(__('crm.offers.errors.gone'));
            }

            if (! in_array($locked->status, [OfferStatus::Draft, OfferStatus::Sent], true)) {
                throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
            }

            $change($locked);

            return $locked;
        });
    }
}
