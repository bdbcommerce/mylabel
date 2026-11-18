<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Services\Investments\InvestmentFiles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An S12b document file from the private disk (agreement scan, settlement source, write-off document): only for an
 * attachment of one of those documents and kinds, behind that document's view policy (404 without
 * investments.view). Never cached.
 */
class InvestmentFileController extends Controller
{
    public function __invoke(int $attachment): StreamedResponse
    {
        $file = Attachment::query()->find($attachment);
        $document = $file?->attachable;

        abort_if($file === null || $document === null || (InvestmentFiles::KINDS[$document::class] ?? null) !== $file->kind, 404);

        Gate::authorize('view', $document);

        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);

        return $disk->response($file->path, $file->original_name, [
            'Content-Type' => $file->mime ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
