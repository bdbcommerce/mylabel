<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Tender;
use App\Services\Tenders\TenderFiles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A tender document from the private disk (S15 review §1.7): behind the tender's view policy (out of scope = 404),
 * only a file of that tender, always as a download (Content-Disposition: attachment). Never cached.
 */
class TenderFileController extends Controller
{
    public function __invoke(int $tender, int $attachment): StreamedResponse
    {
        $record = Tender::query()->find($tender);
        abort_if($record === null, 404);
        Gate::authorize('view', $record);

        $file = Attachment::query()->find($attachment);
        abort_if($file === null || ! TenderFiles::belongsTo($file, $record), 404);

        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);

        return $disk->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
