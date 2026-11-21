<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceFile;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramFileUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A supplier invoice page, opened on demand from the intake group message (user U7: no copy on our disk; S13 Part C
 * spec §3.3). Same pattern as TelegramFileController: status() resolves the file through getFile on the login bot (a
 * member of the intake group) and answers ok + the stream URL, or 410 gone / 413 over 20 MB / 502 unreachable; the
 * stream follows (inline, so the page shows images and PDFs). getFile paths are reused for 50 minutes. 404 without
 * supplier-invoices.view or when the file isn't the invoice's.
 */
class SupplierInvoiceFileController extends Controller
{
    private const PATH_CACHE_MINUTES = 50;

    public function status(SupplierInvoice $invoice, int $file): JsonResponse
    {
        $page = $this->page($invoice, $file);

        if ($page->size !== null && $page->size > BotApi::MAX_DOWNLOAD_BYTES) {
            return $this->error('too_big', 413);
        }

        try {
            $this->resolve($page);
        } catch (TelegramFileUnavailable $exception) {
            return $exception->isTooBig ? $this->error('too_big', 413) : $this->error('unavailable', 410);
        } catch (TelegramApiException) {
            return $this->error('unreachable', 502);
        }

        return response()->json([
            'ok' => true,
            'url' => route('crm.supplier-invoices.files.show', [$invoice, $page->id]),
            'mime' => $this->mime($page),
        ])->header('Cache-Control', 'no-store');
    }

    public function __invoke(SupplierInvoice $invoice, int $file): Response
    {
        $page = $this->page($invoice, $file);

        try {
            $resolved = $this->resolve($page);
            $stream = app(BotApi::class)->downloadFile($resolved['file_path']);
        } catch (TelegramFileUnavailable $exception) {
            Cache::forget($this->cacheKey($page));

            return response(__($exception->isTooBig ? 'supplier_invoices.ui.file.too_big' : 'supplier_invoices.ui.file.gone'), $exception->isTooBig ? 413 : 410)
                ->header('Cache-Control', 'no-store');
        } catch (TelegramApiException) {
            return response(__('supplier_invoices.ui.file.unreachable'), 502)->header('Cache-Control', 'no-store');
        }

        $mime = $this->mime($page);
        $name = $page->original_name ?: $invoice->number.'-'.$page->page_no.'.'.($mime === 'application/pdf' ? 'pdf' : (pathinfo($resolved['file_path'], PATHINFO_EXTENSION) ?: 'jpg'));

        return new StreamedResponse(function () use ($stream): void {
            while (! $stream->eof()) {
                echo $stream->read(65536);
                flush();
            }
        }, 200, array_filter([
            'Content-Type' => $mime,
            'Content-Length' => $resolved['file_size'] ?? null,
            'Content-Disposition' => (request()->boolean('download') ? 'attachment' : 'inline').'; filename="'.Str::ascii(str_replace(['"', '\\'], '', $name)).'"; filename*=UTF-8\'\''.rawurlencode($name),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    private function page(SupplierInvoice $invoice, int $file): SupplierInvoiceFile
    {
        abort_unless(request()->user()?->can('view', $invoice), 404);

        return $invoice->files()->whereKey($file)->firstOrFail();
    }

    /**
     * Only a PDF or an image type is ever served (never HTML / SVG from the group).
     */
    private function mime(SupplierInvoiceFile $page): string
    {
        $mime = strtolower((string) $page->mime);

        return in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $mime : 'image/jpeg';
    }

    /**
     * @return array{file_path: string, file_size: int|null}
     *
     * @throws TelegramFileUnavailable|TelegramApiException
     */
    private function resolve(SupplierInvoiceFile $page, bool $fresh = false): array
    {
        $key = $this->cacheKey($page);

        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $resolved = app(BotApi::class)->getFile($page->telegram_file_id);
        Cache::put($key, $resolved, now()->addMinutes(self::PATH_CACHE_MINUTES));

        return $resolved;
    }

    private function cacheKey(SupplierInvoiceFile $page): string
    {
        return 'supplier-invoice-file-path:'.$page->id;
    }

    private function error(string $reason, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'reason' => $reason, 'message' => __('supplier_invoices.ui.file.'.match ($reason) {
            'too_big' => 'too_big',
            'unavailable' => 'gone',
            default => 'unreachable',
        })], $status)->header('Cache-Control', 'no-store');
    }
}
