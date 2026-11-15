<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\TelegramMessage;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBots;
use App\Services\Telegram\TelegramFileUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff-only, on-demand file of a stored Telegram message (user, 2026-10-21). Files are never kept: the file_id is
 * resolved through getFile on the assistant bot (which received it) and streamed straight to the browser.
 *
 * The conversation screens first call status() (JSON): it resolves the file and answers ok + the download URL, or
 * the error to show on the attachment (user, 2026-10-23: 410 gone, 413 over 20 MB, 502 Telegram unreachable). The
 * resolved file_path is cached for the download that follows (Telegram keeps it valid for at least an hour).
 */
class TelegramFileController extends Controller
{
    private const PATH_CACHE_MINUTES = 50;

    public function status(TelegramMessage $message): JsonResponse
    {
        abort_unless($message->hasFile(), 404);

        if ($message->file_size !== null && $message->file_size > BotApi::MAX_DOWNLOAD_BYTES) {
            return $this->error('too_big', 413);
        }

        try {
            $this->resolve($message, fresh: true);
        } catch (TelegramFileUnavailable $exception) {
            return $exception->isTooBig ? $this->error('too_big', 413) : $this->error('unavailable', 410);
        } catch (TelegramApiException) {
            return $this->error('unreachable', 502);
        }

        return response()->json(['ok' => true, 'url' => route('crm.telegram.files.show', $message)])->header('Cache-Control', 'no-store');
    }

    public function __invoke(TelegramMessage $message): Response
    {
        abort_unless($message->hasFile(), 404);

        try {
            $file = $this->resolve($message);
            $stream = TelegramBots::assistant()->downloadFile($file['file_path']);
        } catch (TelegramFileUnavailable $exception) {
            Cache::forget($this->cacheKey($message));

            return response(__($exception->isTooBig ? 'telegram.crm.file_too_big' : 'telegram.crm.file_unavailable'), $exception->isTooBig ? 413 : 410)
                ->header('Cache-Control', 'no-store');
        } catch (TelegramApiException) {
            return response(__('telegram.crm.file_unreachable'), 502)->header('Cache-Control', 'no-store');
        }

        $name = $message->file_name ?: $message->type->value.'-'.$message->telegram_message_id.'.'.(pathinfo($file['file_path'], PATHINFO_EXTENSION) ?: 'bin');

        return new StreamedResponse(function () use ($stream): void {
            while (! $stream->eof()) {
                echo $stream->read(65536);
                flush();
            }
        }, 200, array_filter([
            'Content-Type' => $message->mime_type ?: 'application/octet-stream',
            'Content-Length' => $file['file_size'] ?? null,
            'Content-Disposition' => 'attachment; filename="'.Str::ascii(str_replace(['"', '\\'], '', $name)).'"; filename*=UTF-8\'\''.rawurlencode($name),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    /**
     * @return array{file_path: string, file_size: int|null}
     *
     * @throws TelegramFileUnavailable|TelegramApiException
     */
    private function resolve(TelegramMessage $message, bool $fresh = false): array
    {
        $key = $this->cacheKey($message);

        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $file = TelegramBots::assistant()->getFile($message->file_id);
        Cache::put($key, $file, now()->addMinutes(self::PATH_CACHE_MINUTES));

        return $file;
    }

    private function cacheKey(TelegramMessage $message): string
    {
        return 'telegram-file-path:'.$message->id;
    }

    private function error(string $reason, int $status): JsonResponse
    {
        $message = match ($reason) {
            'too_big' => __('telegram.crm.conversations.file_too_big'),
            'unavailable' => __('telegram.crm.conversations.file_gone'),
            default => __('telegram.crm.conversations.file_unreachable'),
        };

        return response()->json(['ok' => false, 'reason' => $reason, 'message' => $message], $status)->header('Cache-Control', 'no-store');
    }
}
