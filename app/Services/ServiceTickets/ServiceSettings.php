<?php

namespace App\Services\ServiceTickets;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;

/**
 * Settings → Xizmat (S14 R8, spec screen 15; settings.manage = admin): the diagnosis-fee service product (the line a
 * client refusal may add, review §4), and two texts per language printed on the intake receipt: the diagnosis fee
 * and the storage terms. An empty fee text in a ticket's language = no fee on refusal by default (C17).
 */
class ServiceSettings
{
    public const DIAGNOSIS_PRODUCT = 'service.diagnosis_product_id';

    public const FEE_TEXT = 'service.diagnosis_fee_text';

    public const STORAGE_TEXT = 'service.storage_terms_text';

    public static function diagnosisProduct(): ?Product
    {
        $id = Setting::lookup(self::DIAGNOSIS_PRODUCT);

        return $id === null ? null : Product::query()->whereKey((int) $id)->first();
    }

    public static function feeText(?string $locale): ?string
    {
        return self::text(self::FEE_TEXT, $locale);
    }

    public static function storageText(?string $locale): ?string
    {
        return self::text(self::STORAGE_TEXT, $locale);
    }

    /**
     * The fee is announced in this language (C17: the refusal dialog ticks the fee line only then).
     */
    public static function feeAnnounced(?string $locale): bool
    {
        return self::feeText($locale) !== null && self::diagnosisProduct() !== null;
    }

    /**
     * @return array<string, ?string>
     */
    public static function texts(string $key): array
    {
        $stored = (array) Setting::lookup($key, []);

        return collect((array) config('crm.locales'))->mapWithKeys(fn (string $locale): array => [$locale => filled($stored[$locale] ?? null) ? (string) $stored[$locale] : null])->all();
    }

    /**
     * Save the three values (the screen comes in Part B). The product must be an active service-kind product.
     *
     * @param  array{diagnosis_product_id?: int|string|null, fee_text?: array<string, ?string>, storage_text?: array<string, ?string>}  $input
     *
     * @throws TransitionNotAllowed
     */
    public static function save(User $actor, array $input): void
    {
        if (! $actor->can('settings.manage')) {
            throw new TransitionNotAllowed(__('service.errors.forbidden'));
        }

        if (array_key_exists('diagnosis_product_id', $input)) {
            $id = filled($input['diagnosis_product_id']) ? (int) $input['diagnosis_product_id'] : null;

            if ($id !== null) {
                $product = Product::query()->find($id);

                if ($product === null || $product->kind !== ProductKind::Service || ! $product->isQuotable()) {
                    throw new TransitionNotAllowed(__('service.errors.diagnosis_product_invalid'));
                }
            }

            Setting::query()->updateOrCreate(['key' => self::DIAGNOSIS_PRODUCT], ['value' => $id, 'updated_by' => $actor->id]);
        }

        foreach (['fee_text' => self::FEE_TEXT, 'storage_text' => self::STORAGE_TEXT] as $field => $key) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $texts = collect((array) config('crm.locales'))->mapWithKeys(fn (string $locale): array => [
                $locale => filled($input[$field][$locale] ?? null) ? mb_substr(trim((string) $input[$field][$locale]), 0, 2000) : null,
            ])->all();

            Setting::query()->updateOrCreate(['key' => $key], ['value' => $texts, 'updated_by' => $actor->id]);
        }
    }

    private static function text(string $key, ?string $locale): ?string
    {
        return self::texts($key)[$locale ?: (string) config('crm.default_locale')] ?? null;
    }
}
