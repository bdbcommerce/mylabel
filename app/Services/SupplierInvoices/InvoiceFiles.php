<?php

namespace App\Services\SupplierInvoices;

use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceFile;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramFileUnavailable;

/**
 * Fetches an invoice's pages from Telegram for one reading (user U7: no copy on our disk). The bytes are read from
 * the download stream into memory only and dropped when the parse job ends; nothing is written to a file.
 */
class InvoiceFiles
{
    /**
     * At most this many pages per invoice (an album of photos, or the pages of a PDF).
     */
    public const MAX_PAGES = 10;

    public function __construct(private BotApi $bot) {}

    /**
     * @return list<array{mime: string, data: string}>
     *
     * @throws InvoiceParserException
     */
    public function pages(SupplierInvoice $invoice): array
    {
        $files = $invoice->files()->get();

        if ($files->isEmpty()) {
            throw InvoiceParserException::permanent('no_file');
        }

        $pages = [];
        $bytes = 0;
        $pageCount = 0;

        foreach ($files as $file) {
            $mime = $this->mimeOf($file);
            $data = $this->download($file);
            $bytes += strlen($data);
            $pageCount += $mime === 'application/pdf' ? max(1, self::pdfPageCount($data)) : 1;

            if ($mime !== 'application/pdf' && strlen($data) > InvoiceParser::MAX_IMAGE_BYTES) {
                throw InvoiceParserException::permanent('image_too_big');
            }

            if ($bytes > InvoiceParser::MAX_TOTAL_BYTES) {
                throw InvoiceParserException::permanent('too_big');
            }

            if ($pageCount > self::MAX_PAGES) {
                throw InvoiceParserException::permanent('too_many_pages');
            }

            $pages[] = ['mime' => $mime, 'data' => $data];
        }

        return $pages;
    }

    /**
     * Pages of a PDF, counted from its page objects; 0 when they can't be seen (compressed object streams), in which
     * case the file counts as one page here.
     */
    public static function pdfPageCount(string $data): int
    {
        return (int) preg_match_all('#/Type\s*/Page(?![A-Za-z])#', $data);
    }

    private function mimeOf(SupplierInvoiceFile $file): string
    {
        $mime = strtolower((string) $file->mime);

        return $mime === 'application/pdf' || in_array($mime, InvoiceParser::IMAGE_TYPES, true) ? $mime : 'image/jpeg';
    }

    /**
     * @throws InvoiceParserException
     */
    private function download(SupplierInvoiceFile $file): string
    {
        try {
            $info = $this->bot->getFile($file->telegram_file_id);
            $stream = $this->bot->downloadFile($info['file_path']);
        } catch (TelegramFileUnavailable $exception) {
            throw InvoiceParserException::permanent('file_unavailable', $exception->getMessage());
        } catch (TelegramApiException $exception) {
            throw InvoiceParserException::retryable('telegram', $exception->getMessage());
        }

        $data = '';

        while (! $stream->eof()) {
            $data .= $stream->read(1024 * 1024);

            if (strlen($data) > BotApi::MAX_DOWNLOAD_BYTES) {
                throw InvoiceParserException::permanent('too_big');
            }
        }

        return $data;
    }
}
