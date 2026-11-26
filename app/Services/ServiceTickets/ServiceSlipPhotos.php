<?php

namespace App\Services\ServiceTickets;

use App\Enums\AttachmentKind;
use App\Models\Attachment;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Photos of the signed handover slip (Q8, review §1.1): up to crm.service.slip_photos.max per ticket, jpg/png/webp,
 * each up to max_kb, on the private disk under service-tickets/{id}/. Checked before anything is stored, as delivery
 * photos (S10 F32).
 */
class ServiceSlipPhotos
{
    /**
     * @param  list<UploadedFile|null>  $files
     *
     * @throws TransitionNotAllowed
     */
    public function validate(ServiceTicket $ticket, array $files): void
    {
        $config = (array) config('crm.service.slip_photos');
        $existing = $ticket->attachments()->where('kind', AttachmentKind::HandoverSlip)->count();

        if ($existing + count($files) > (int) $config['max']) {
            throw TransitionNotAllowed::on('photos', __('service.errors.photos_max', ['max' => (int) $config['max']]));
        }

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw TransitionNotAllowed::on('photos', __('deliveries.errors.photo_invalid'));
            }

            if (! in_array($file->getMimeType(), (array) $config['mimes'], true)) {
                throw TransitionNotAllowed::on('photos', __('deliveries.errors.photo_type', ['name' => $file->getClientOriginalName()]));
            }

            if ($file->getSize() > (int) $config['max_kb'] * 1024) {
                throw TransitionNotAllowed::on('photos', __('deliveries.errors.photo_size', ['name' => $file->getClientOriginalName(), 'mb' => (int) round((int) $config['max_kb'] / 1024)]));
            }
        }
    }

    /**
     * @param  list<UploadedFile>  $files
     * @return list<array{disk: string, path: string, original_name: string, mime: ?string, size: int}>
     */
    public function store(ServiceTicket $ticket, array $files): array
    {
        $disk = (string) config('crm.service.slip_photos.disk', 'local');
        $stored = [];

        foreach ($files as $file) {
            $extension = match ($file->getMimeType()) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => 'jpg',
            };
            $path = $file->storeAs("service-tickets/{$ticket->id}", Str::lower((string) Str::ulid()).'.'.$extension, $disk);

            $stored[] = [
                'disk' => $disk,
                'path' => (string) $path,
                'original_name' => mb_substr($file->getClientOriginalName() ?: "slip.{$extension}", 0, 255),
                'mime' => $file->getMimeType(),
                'size' => (int) $file->getSize(),
            ];
        }

        return $stored;
    }

    /**
     * @param  list<array{disk: string, path: string, original_name: string, mime: ?string, size: int}>  $stored
     * @return list<int>
     */
    public function attach(ServiceTicket $ticket, User $actor, array $stored): array
    {
        return array_map(fn (array $file): int => $ticket->attachments()->create($file + [
            'kind' => AttachmentKind::HandoverSlip,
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

    public static function find(ServiceTicket $ticket, int $attachmentId): ?Attachment
    {
        return $ticket->attachments()->whereKey($attachmentId)->where('kind', AttachmentKind::HandoverSlip)->first();
    }
}
