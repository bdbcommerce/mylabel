<?php

namespace App\Services\Investments;

use App\Enums\AttachmentKind;
use App\Enums\DocumentHistoryEvent;
use App\Models\Attachment;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentSettlement;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The optional files of S12b documents, one per document and kind, on the private disk (config crm.investments.scan:
 * pdf / jpg / png, 10 MB): the agreement's signed scan (G8), the settlement's source document (B9) and a write-off's
 * supporting document (§8.9). A new upload replaces the old one. Served only through InvestmentFileController
 * behind the document's policy. Callers authorise and lock; this stores, records and cleans up.
 */
class InvestmentFiles
{
    /**
     * Where each document type keeps its file.
     */
    public const KINDS = [
        InvestmentAgreement::class => AttachmentKind::SignedAgreement,
        InvestmentSettlement::class => AttachmentKind::SettlementSource,
        InvestmentCarryWriteoff::class => AttachmentKind::WriteoffDocument,
    ];

    public function __construct(private StatusRecorder $history) {}

    /**
     * @throws TransitionNotAllowed
     */
    public static function validate(UploadedFile $file): void
    {
        $config = (array) config('crm.investments.scan');

        if (! $file->isValid() || ! in_array($file->getMimeType(), (array) $config['mimes'], true)) {
            throw TransitionNotAllowed::on('file', __('investments.errors.scan_type'));
        }

        if ($file->getSize() > (int) $config['max_kb'] * 1024) {
            throw TransitionNotAllowed::on('file', __('investments.errors.scan_size', ['mb' => (int) round((int) $config['max_kb'] / 1024)]));
        }
    }

    /**
     * Store $file for $document (replacing the previous one); the history row goes on $historyOn (the document itself
     * unless it has none, e.g. a write-off logs on its carry item).
     *
     * @throws TransitionNotAllowed
     */
    public function store(Model $document, UploadedFile $file, User $actor, ?Model $historyOn = null): Attachment
    {
        self::validate($file);
        $disk = (string) config('crm.investments.scan.disk');
        $extension = match ($file->getMimeType()) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            default => 'jpg',
        };
        $folder = Str::of($document->getMorphClass())->replace('_', '-')->plural().'/'.$document->getKey();
        $path = (string) $file->storeAs((string) $folder, Str::lower((string) Str::ulid()).'.'.$extension, $disk);

        try {
            return DB::transaction(function () use ($document, $file, $actor, $historyOn, $disk, $path): Attachment {
                $old = self::fileOf($document);
                $attachment = $document->attachments()->create([
                    'disk' => $disk, 'path' => $path, 'original_name' => mb_substr($file->getClientOriginalName() ?: basename($path), 0, 255),
                    'mime' => $file->getMimeType(), 'size' => (int) $file->getSize(), 'kind' => self::KINDS[$document::class], 'uploaded_by' => $actor->id,
                ]);

                if ($old !== null) {
                    $old->delete();
                    DB::afterCommit(fn () => Storage::disk($old->disk)->delete($old->path));
                }

                $this->log($historyOn ?? $document, DocumentHistoryEvent::ScanUploaded, $actor, $attachment->original_name);

                return $attachment;
            });
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    public function remove(Model $document, User $actor, ?Model $historyOn = null): void
    {
        $file = self::fileOf($document);

        if ($file === null) {
            return;
        }

        $file->delete();
        DB::afterCommit(fn () => Storage::disk($file->disk)->delete($file->path));
        $this->log($historyOn ?? $document, DocumentHistoryEvent::ScanRemoved, $actor, $file->original_name);
    }

    public static function fileOf(Model $document): ?Attachment
    {
        return $document->attachments()->where('kind', self::KINDS[$document::class])->latest('id')->first();
    }

    private function log(Model $document, DocumentHistoryEvent $event, User $actor, string $name): void
    {
        $this->history->event($document, $document->getAttribute('status'), $event, $actor, null, null, ['name' => $name]);
    }
}
