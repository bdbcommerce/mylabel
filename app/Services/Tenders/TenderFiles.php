<?php

namespace App\Services\Tenders;

use App\Enums\AttachmentKind;
use App\Enums\DocumentHistoryEvent;
use App\Models\Attachment;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Tender documents (S15, review §1.7): PDF, DOC/DOCX, XLS/XLSX, JPG/PNG, ZIP on the private disk under tenders/{id}/,
 * ≤ 20 MB each, ≤ 20 per tender (config crm.tenders.files). The server checks the MIME type and the extension; ZIPs
 * are never unpacked. Upload and delete by tender editors while the tender is open (logged file_added / file_deleted
 * with name + size, the row is hard-deleted); a final tender's files are read-only except that an admin may delete one
 * with a reason. Served only by TenderFileController behind the tender's view policy, as a download.
 */
class TenderFiles
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * @throws TransitionNotAllowed
     */
    public function upload(Tender $tender, UploadedFile $file, User $actor): Attachment
    {
        Gate::forUser($actor)->authorize('update', $tender);
        $extension = self::validate($file);
        $disk = (string) config('crm.tenders.files.disk', 'local');
        $path = (string) $file->storeAs('tenders/'.$tender->id, Str::lower((string) Str::ulid()).'.'.$extension, $disk);

        try {
            return DB::transaction(function () use ($tender, $file, $actor, $disk, $path): Attachment {
                $locked = Tender::query()->whereKey($tender->id)->lockForUpdate()->firstOrFail();

                if ($locked->isFinal()) {
                    throw TransitionNotAllowed::on('file', __('tenders.errors.final_files'));
                }

                $max = (int) config('crm.tenders.files.max_files', 20);

                if ($locked->attachments()->where('kind', AttachmentKind::TenderFile)->count() >= $max) {
                    throw TransitionNotAllowed::on('file', __('tenders.errors.file_limit', ['max' => $max]));
                }

                $attachment = $locked->attachments()->create([
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName() ?: basename($path), 0, 255),
                    'mime' => $file->getMimeType(),
                    'size' => (int) $file->getSize(),
                    'kind' => AttachmentKind::TenderFile,
                    'uploaded_by' => $actor->id,
                ]);

                $this->history->event($locked, $locked->status, DocumentHistoryEvent::FileAdded, $actor, null, null, [
                    'attachment_id' => $attachment->id, 'name' => $attachment->original_name, 'size' => $attachment->size,
                ]);

                return $attachment;
            });
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function delete(Tender $tender, Attachment $attachment, User $actor, ?string $reason = null): void
    {
        Gate::forUser($actor)->authorize('update', $tender);

        if (! self::belongsTo($attachment, $tender)) {
            abort(404);
        }

        DB::transaction(function () use ($tender, $attachment, $actor, $reason): void {
            $locked = Tender::query()->whereKey($tender->id)->lockForUpdate()->firstOrFail();
            $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 1000) : null;

            if ($locked->isFinal()) {
                Gate::forUser($actor)->authorize('deleteFinalFile', $locked);

                if ($reason === null) {
                    throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
                }
            }

            $file = Attachment::query()->whereKey($attachment->id)->lockForUpdate()->first();

            if ($file === null) {
                throw new TransitionNotAllowed(__('tenders.errors.changed'));
            }

            $file->delete();
            DB::afterCommit(fn () => Storage::disk($file->disk)->delete($file->path));
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::FileDeleted, $actor, $reason, null, [
                'name' => $file->original_name, 'size' => (int) $file->size,
            ]);
        });
    }

    public static function belongsTo(Attachment $attachment, Tender $tender): bool
    {
        return $attachment->attachable_type === $tender->getMorphClass()
            && (string) $attachment->attachable_id === (string) $tender->id
            && $attachment->kind === AttachmentKind::TenderFile;
    }

    /**
     * The stored extension for an accepted file: the client extension must be on the list and the detected MIME type
     * one of that extension's types.
     *
     * @throws TransitionNotAllowed
     */
    public static function validate(UploadedFile $file): string
    {
        $types = (array) config('crm.tenders.files.mimes', []);
        $extension = Str::lower((string) $file->getClientOriginalExtension());

        if (! $file->isValid() || ! isset($types[$extension]) || ! in_array($file->getMimeType(), (array) $types[$extension], true)) {
            throw TransitionNotAllowed::on('file', __('tenders.errors.file_type'));
        }

        $maxKb = (int) config('crm.tenders.files.max_kb', 20480);

        if ($file->getSize() > $maxKb * 1024) {
            throw TransitionNotAllowed::on('file', __('tenders.errors.file_size', ['mb' => (int) round($maxKb / 1024)]));
        }

        return $extension === 'jpeg' ? 'jpg' : $extension;
    }
}
