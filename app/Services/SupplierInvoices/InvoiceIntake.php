<?php

namespace App\Services\SupplierInvoices;

use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Jobs\ParseSupplierInvoice;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Telegram\BotApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Supplier invoice intake from the ONE Telegram group (user, 2026-11-20): every photo, image document or PDF posted
 * there by anyone becomes a supplier invoice (group membership is the allowlist). Only Telegram ids are stored, the
 * group message is the archive. Runs inside the webhook, so it only writes rows and queues the reading
 * (ParseSupplierInvoice); downloads happen in the job.
 *
 *  - an album (media_group_id) is one invoice: pages join it while it waits to be read, the reading waits
 *    ALBUM_DEBOUNCE_SECONDS after the last page;
 *  - the same file again (file_unique_id, on an invoice that isn't rejected) → reply "already received SINV-…";
 *  - at most FILES_PER_HOUR files per sender per hour; other formats and files over 20 MB get a short reply.
 */
class InvoiceIntake
{
    public const FILES_PER_HOUR = 30;

    public const ALBUM_DEBOUNCE_SECONDS = 8;

    public const DOCUMENT_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(private SupplierInvoiceWorkflow $workflow, private IntakeReplies $replies) {}

    public static function groupId(): ?int
    {
        $id = trim((string) config('services.telegram.invoice_group_id'));

        return preg_match('/^-?\d+$/', $id) === 1 ? (int) $id : null;
    }

    /**
     * Is this message from the intake group? (A chat of type group / supergroup with the configured id.)
     *
     * @param  array<string, mixed>  $message
     */
    public static function isIntakeMessage(array $message): bool
    {
        return self::groupId() !== null && (int) ($message['chat']['id'] ?? 0) === self::groupId();
    }

    /**
     * A message in some group while intake isn't configured: if it carries a file, admins are told once.
     *
     * @param  array<string, mixed>  $message
     */
    public function handleUnconfigured(array $message): void
    {
        if (self::groupId() === null && (isset($message['photo']) || isset($message['document'])) && (! ($message['from']['is_bot'] ?? false) || self::isAnonymousAdmin($message))) {
            $this->replies->notifyUnconfigured((int) $message['chat']['id'], $message['chat']['title'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>  $message  a message from the intake group
     */
    public function handle(array $message): void
    {
        // An anonymous group admin posts as the group itself (sender_chat = this group, from = GroupAnonymousBot): taken,
        // recorded as "group admin" with no CRM user (pm, 2026-11-21). Every other bot is ignored.
        $anonymousAdmin = self::isAnonymousAdmin($message);

        if ((($message['from']['is_bot'] ?? false) && ! $anonymousAdmin) || ! isset($message['message_id'])) {
            return;
        }

        $file = self::fileOf($message);

        if ($file === null) {
            return;
        }

        $chatId = (int) $message['chat']['id'];
        $messageId = (int) $message['message_id'];
        $senderId = $anonymousAdmin ? null : (int) $message['from']['id'];

        if ($file['mime'] === null) {
            $this->replies->notice($chatId, $messageId, 'unsupported');

            return;
        }

        if ($file['size'] !== null && $file['size'] > BotApi::MAX_DOWNLOAD_BYTES) {
            $this->replies->notice($chatId, $messageId, 'too_big');

            return;
        }

        $limiter = 'supplier-invoice-intake:'.($senderId ?? "group-admin:{$chatId}");

        if (RateLimiter::tooManyAttempts($limiter, self::FILES_PER_HOUR)) {
            // One "slow down" reply per sender and window, not one per file.
            if (Cache::add("{$limiter}:warned", true, RateLimiter::availableIn($limiter))) {
                $this->replies->notice($chatId, $messageId, 'rate_limited');
            }

            return;
        }

        RateLimiter::hit($limiter, 3600);

        Cache::lock("supplier-invoice-file:{$file['unique_id']}", 10)->block(5, function () use ($message, $file, $chatId, $messageId, $senderId): void {
            if (($original = self::duplicateOf($file['unique_id'])) !== null) {
                $this->replies->notice($chatId, $messageId, 'duplicate_file', ['number' => $original->number]);

                return;
            }

            $row = [
                'telegram_chat_id' => $chatId,
                'telegram_message_id' => $messageId,
                'telegram_file_id' => $file['file_id'],
                'telegram_file_unique_id' => $file['unique_id'],
                'mime' => $file['mime'],
                'size' => $file['size'],
                'original_name' => $file['name'],
            ];
            $albumId = isset($message['media_group_id']) ? mb_substr((string) $message['media_group_id'], 0, 64) : null;

            if ($albumId === null) {
                $this->createInvoice($message, $senderId, null, $row, ParsedInvoiceMapper::purchaseOrderNumber($message['caption'] ?? null));

                return;
            }

            Cache::lock("supplier-invoice-album:{$chatId}:{$albumId}", 10)->block(5, function () use ($message, $senderId, $albumId, $row, $chatId): void {
                $invoice = $this->waitingAlbum($chatId, $albumId);

                if ($invoice !== null && $invoice->files()->count() < InvoiceFiles::MAX_PAGES) {
                    $invoice->files()->create(['page_no' => (int) $invoice->files()->max('page_no') + 1, ...$row]);
                    ParseSupplierInvoice::dispatch($invoice->id, ParsedInvoiceMapper::purchaseOrderNumber($message['caption'] ?? null))
                        ->delay(now()->addSeconds(self::ALBUM_DEBOUNCE_SECONDS));

                    return;
                }

                $this->createInvoice($message, $senderId, $albumId, $row, ParsedInvoiceMapper::purchaseOrderNumber($message['caption'] ?? null));
            });
        });
    }

    /**
     * The photo (largest size) or document of a message; mime null = a document in a format we don't read.
     *
     * @param  array<string, mixed>  $message
     * @return array{file_id: string, unique_id: string, mime: ?string, size: ?int, name: ?string}|null
     */
    public static function fileOf(array $message): ?array
    {
        if (is_array($message['photo'] ?? null) && $message['photo'] !== []) {
            $photo = collect($message['photo'])->filter(fn (mixed $size): bool => is_array($size) && isset($size['file_id'], $size['file_unique_id']))
                ->sortByDesc(fn (array $size): int => (int) ($size['file_size'] ?? ((int) ($size['width'] ?? 0) * (int) ($size['height'] ?? 0))))
                ->first();

            return $photo === null ? null : [
                'file_id' => (string) $photo['file_id'],
                'unique_id' => mb_substr((string) $photo['file_unique_id'], 0, 64),
                'mime' => 'image/jpeg',
                'size' => isset($photo['file_size']) ? (int) $photo['file_size'] : null,
                'name' => null,
            ];
        }

        $document = $message['document'] ?? null;

        if (! is_array($document) || ! isset($document['file_id'], $document['file_unique_id'])) {
            return null;
        }

        $mime = strtolower((string) ($document['mime_type'] ?? ''));

        return [
            'file_id' => (string) $document['file_id'],
            'unique_id' => mb_substr((string) $document['file_unique_id'], 0, 64),
            'mime' => in_array($mime, self::DOCUMENT_TYPES, true) ? $mime : null,
            'size' => isset($document['file_size']) ? (int) $document['file_size'] : null,
            'name' => isset($document['file_name']) ? mb_substr((string) $document['file_name'], 0, 255) : null,
        ];
    }

    /**
     * An invoice (not rejected, not deleted) that already has this exact file.
     */
    public static function duplicateOf(string $uniqueId): ?SupplierInvoice
    {
        return SupplierInvoice::query()->notRejected()
            ->whereHas('files', fn ($query) => $query->where('telegram_file_unique_id', $uniqueId))
            ->orderBy('created_at')->first();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    public static function isAnonymousAdmin(array $message): bool
    {
        return isset($message['sender_chat']['id'], $message['chat']['id']) && (int) $message['sender_chat']['id'] === (int) $message['chat']['id'];
    }

    private function waitingAlbum(int $chatId, string $albumId): ?SupplierInvoice
    {
        return SupplierInvoice::query()
            ->where('telegram_media_group_id', $albumId)
            ->where('parse_state', SupplierInvoiceParseState::Queued->value)
            ->whereIn('status', array_map(fn (SupplierInvoiceStatus $status): string => $status->value, SupplierInvoice::OPEN_STATUSES))
            ->whereHas('files', fn ($query) => $query->where('telegram_chat_id', $chatId))
            ->latest('created_at')->first();
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $file  supplier_invoice_files columns
     */
    private function createInvoice(array $message, ?int $senderId, ?string $albumId, array $file, ?string $purchaseOrderHint): void
    {
        $from = (array) $message['from'];
        $name = $senderId === null
            ? __('supplier_invoices.intake.group_admin', [], IntakeReplies::locale())
            : trim(trim((string) ($from['first_name'] ?? '')).' '.trim((string) ($from['last_name'] ?? '')));
        $poster = $senderId === null ? null : User::query()->where('telegram_chat_id', $senderId)->first();

        $invoice = $this->workflow->create(null, [], [], SupplierInvoiceSource::TelegramOcr, [
            'telegram_sender_id' => $senderId,
            'telegram_sender_name' => $name !== '' ? $name : (isset($from['username']) ? '@'.$from['username'] : (string) $senderId),
            'telegram_media_group_id' => $albumId,
            'submitted_by' => $poster?->id,
            'parse_state' => SupplierInvoiceParseState::Queued,
        ], [$file]);

        $job = ParseSupplierInvoice::dispatch($invoice->id, $purchaseOrderHint);

        if ($albumId !== null) {
            $job->delay(now()->addSeconds(self::ALBUM_DEBOUNCE_SECONDS));
        }
    }
}
