<?php

namespace App\Services\Documents;

use App\Enums\AttachmentKind;
use App\Models\Attachment;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Photos of the signed delivery note (S10 F32): up to crm.delivery_photos.max per delivery, jpg/png/webp, each up
 * to max_kb, on the private disk under deliveries/{id}/. Served only through the authorised
 * crm.deliveries.photos.show route (DeliveryPolicy::viewPhoto). Checked before anything is stored.
 */
class DeliveryPhotos
{
    /**
     * $countOnly re-checks just the total (under the delivery's row lock, before attaching).
     *
     * @param  list<UploadedFile|null>  $files
     *
     * @throws TransitionNotAllowed
     */
    public function validate(Delivery $delivery, array $files, bool $countOnly = false): void
    {
        $config = (array) config('crm.delivery_photos');
        $existing = $delivery->attachments()->where('kind', AttachmentKind::SignedDeliveryNote)->count();

        if ($existing + count($files) > (int) $config['max']) {
            throw new TransitionNotAllowed(__('deliveries.errors.photos_max', ['max' => (int) $config['max']]));
        }

        if ($countOnly) {
            return;
        }

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw new TransitionNotAllowed(__('deliveries.errors.photo_invalid'));
            }

            if (! in_array($file->getMimeType(), (array) $config['mimes'], true)) {
                throw new TransitionNotAllowed(__('deliveries.errors.photo_type', ['name' => $file->getClientOriginalName()]));
            }

            if ($file->getSize() > (int) $config['max_kb'] * 1024) {
                throw new TransitionNotAllowed(__('deliveries.errors.photo_size', ['name' => $file->getClientOriginalName(), 'mb' => (int) round((int) $config['max_kb'] / 1024)]));
            }
        }
    }

    /**
     * Write the files; returns what to attach (paths written, so a failed transaction can remove them).
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{disk: string, path: string, original_name: string, mime: ?string, size: int}>
     */
    public function store(Delivery $delivery, array $files): array
    {
        $disk = (string) config('crm.delivery_photos.disk', 'local');
        $stored = [];

        foreach ($files as $file) {
            $extension = match ($file->getMimeType()) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => 'jpg',
            };
            $path = $file->storeAs("deliveries/{$delivery->id}", Str::lower((string) Str::ulid()).'.'.$extension, $disk);

            $stored[] = [
                'disk' => $disk,
                'path' => (string) $path,
                'original_name' => mb_substr($file->getClientOriginalName() ?: "photo.{$extension}", 0, 255),
                'mime' => $file->getMimeType(),
                'size' => (int) $file->getSize(),
            ];
        }

        return $stored;
    }

    /**
     * @param  list<array{disk: string, path: string, original_name: string, mime: ?string, size: int}>  $stored
     * @return list<int> attachment ids
     */
    public function attach(Delivery $delivery, User $actor, array $stored): array
    {
        return array_map(fn (array $file): int => $delivery->attachments()->create($file + [
            'kind' => AttachmentKind::SignedDeliveryNote,
            'uploaded_by' => $actor->id,
        ])->id, $stored);
    }

    /**
     * @param  list<array{disk: string, path: string}>  $stored
     */
    public function discard(array $stored): void
    {
        foreach ($stored as $file) {
            Storage::disk($file['disk'])->delete($file['path']);
        }
    }

    /**
     * The attachment as a stored file of this delivery, or null.
     */
    public static function find(Delivery $delivery, int $attachmentId): ?Attachment
    {
        return $delivery->attachments()->whereKey($attachmentId)->where('kind', AttachmentKind::SignedDeliveryNote)->first();
    }
}
