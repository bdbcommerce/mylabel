<?php

namespace App\Services\SupplierInvoices;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Models\IntegrationLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads a supplier invoice (photos and / or PDF pages) with Claude vision (user decision 2026-11-14) through the
 * Anthropic Messages API, called with Laravel Http (no SDK package). One request per invoice; the reply is a JSON
 * object constrained by schema() (structured outputs) and checked again here, field by field.
 *
 * The key (services.anthropic.api_key, ANTHROPIC_API_KEY) is sent only in the x-api-key header: it is never stored,
 * shown or logged, and is redacted from every error text. integration_logs gets the model, page count, HTTP status,
 * stop reason and token usage only — never the request or response body.
 */
class InvoiceParser
{
    private const URL = 'https://api.anthropic.com/v1/messages';

    private const API_VERSION = '2026-10-21';

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /**
     * Models that accept the server-side refusal fallback (fallbacks: "default").
     */
    private const FALLBACK_MODELS = ['claude-sonnet-5-5', 'claude-opus-5-5', 'claude-opus-5', 'claude-fable-5-1', 'claude-fable-5-2'];

    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * The API's per-image limit for base64 images.
     */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /**
     * Raw bytes of all pages together (base64 grows them by a third; the request limit is 32 MB).
     */
    public const MAX_TOTAL_BYTES = 22 * 1024 * 1024;

    private const MAX_LINES = 300;

    private const SYSTEM = <<<'TXT'
        You read supplier invoices (hisob-faktura, счёт-фактура, invoice, waybill-invoice) for a company in Uzbekistan
        that buys goods. Documents are usually in Uzbek (Latin or Cyrillic) or Russian. Copy what is printed; never guess,
        never compute a value that isn't printed, never translate names.

        Rules:
        - is_invoice: true only if the document is a bill or invoice from a seller. A chat screenshot, a product photo, a
          contract, a payment order or a delivery note without prices is false; then leave every other field null / empty.
        - supplier = the SELLER (yetkazib beruvchi / поставщик / sotuvchi), never the buyer. tax_id = the seller's STIR /
          ИНН (9 digits for a company, 14 for an individual), digits only. bank_account = the seller's 20-digit account
          (hisob raqami / р/с), digits only; bank_mfo = its 5-digit MFO / МФО.
        - invoice.number as printed; date as YYYY-MM-DD; currency as an ISO code (so'm / сум / UZS = UZS) or null if not
          printed; total = the grand total to pay including VAT; vat_total = the total VAT if printed.
        - purchase_order_reference: our order number if printed (looks like PO-2026-000123), else null.
        - lines: one entry per printed line, in order. text = the line's description exactly as printed. sku / barcode only
          if printed on that line. qty, unit (as printed, e.g. dona, шт, kg), unit_price, line_total (the line amount
          INCLUDING VAT), vat_rate (percent, e.g. 12 or 0; null if "без НДС" is not printed and no rate is shown),
          vat_amount. Numbers as plain numbers: "1 234 567,50" = 1234567.5. kind = goods, or freight / customs /
          other_charge for delivery, customs or other service charges billed on the same invoice.
        - Totals rows, subtotals and signatures are not lines.
        - unsure: list the paths of values you could not read with certainty (blurred, cut off, handwritten), e.g.
          "invoice.number", "supplier.tax_id", "lines.2.qty" (lines counted from 1). Empty when everything is clear.
        TXT;

    /**
     * Read the pages (in order) of one invoice.
     *
     * @param  list<array{mime: string, data: string}>  $pages  raw bytes; images (IMAGE_TYPES) and / or application/pdf
     *
     * @throws InvoiceParserException
     */
    public function parse(array $pages, ?string $invoiceId = null): ParsedInvoice
    {
        $key = (string) config('services.anthropic.api_key');
        $model = (string) (config('services.anthropic.invoice_model') ?: 'claude-sonnet-5-5');

        if ($key === '') {
            throw InvoiceParserException::permanent('not_configured');
        }

        if ($pages === []) {
            throw InvoiceParserException::permanent('no_file');
        }

        $body = [
            'model' => $model,
            'max_tokens' => 16000,
            'system' => self::SYSTEM,
            'messages' => [['role' => 'user', 'content' => [...array_map(self::block(...), $pages), [
                'type' => 'text',
                'text' => 'Read this supplier invoice ('.count($pages).' file(s), pages in order) and fill in the JSON.',
            ]]]],
            'output_config' => [
                'effort' => 'medium',
                'format' => ['type' => 'json_schema', 'schema' => self::schema()],
            ],
        ];
        $headers = ['x-api-key' => $key, 'anthropic-version' => self::API_VERSION];

        if (in_array($model, self::FALLBACK_MODELS, true)) {
            // A safety decline is re-run on a fallback model inside the same call.
            $body['fallbacks'] = 'default';
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
        }

        $log = ['model' => $model, 'pages' => count($pages)];

        try {
            $response = Http::withHeaders($headers)->asJson()->acceptJson()
                ->timeout(max(10, (int) config('services.anthropic.timeout', 180)))
                ->post(self::URL, $body);
        } catch (ConnectionException $exception) {
            $this->log($invoiceId, $log, null, 'connection', $this->redact($exception->getMessage(), $key));

            throw InvoiceParserException::retryable('connection', $this->redact($exception->getMessage(), $key));
        }

        if ($response->failed()) {
            $type = mb_substr((string) $response->json('error.type'), 0, 60);
            $this->log($invoiceId, $log, $response, 'http_'.$response->status(), $type);

            $retryable = $response->status() === 429 || $response->status() === 408 || $response->status() >= 500;

            throw new InvoiceParserException('http_'.$response->status(), $retryable);
        }

        $stopReason = (string) $response->json('stop_reason');

        if ($stopReason === 'refusal') {
            $this->log($invoiceId, $log, $response, 'refused');

            throw InvoiceParserException::permanent('refused');
        }

        if ($stopReason === 'max_tokens') {
            $this->log($invoiceId, $log, $response, 'too_long');

            throw InvoiceParserException::permanent('too_long');
        }

        $text = collect((array) $response->json('content'))
            ->filter(fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === 'text')
            ->map(fn (array $block): string => (string) ($block['text'] ?? ''))
            ->implode('');

        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
            $parsed = $this->validated(is_array($data) ? $data : [], (string) ($response->json('model') ?: $model));
        } catch (Throwable) {
            $this->log($invoiceId, $log, $response, 'invalid_reply');

            throw InvoiceParserException::permanent('invalid_reply');
        }

        $this->log($invoiceId, $log, $response);

        return $parsed;
    }

    /**
     * The reply's JSON schema (strict structured output: every key required, nulls allowed, no extra keys).
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $string = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        $number = ['anyOf' => [['type' => 'number'], ['type' => 'null']]];
        $object = fn (array $properties): array => [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];

        return $object([
            'is_invoice' => ['type' => 'boolean'],
            'supplier' => $object(['name' => $string, 'tax_id' => $string, 'bank_account' => $string, 'bank_mfo' => $string]),
            'invoice' => $object([
                'number' => $string, 'date' => $string, 'currency' => $string, 'total' => $number, 'vat_total' => $number,
                'purchase_order_reference' => $string,
            ]),
            'lines' => ['type' => 'array', 'items' => $object([
                'text' => $string, 'sku' => $string, 'barcode' => $string, 'qty' => $number, 'unit' => $string,
                'unit_price' => $number, 'line_total' => $number, 'vat_rate' => $number, 'vat_amount' => $number,
                'kind' => ['type' => 'string', 'enum' => ['goods', 'freight', 'customs', 'other_charge']],
            ])],
            'unsure' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]);
    }

    /**
     * @param  array{mime: string, data: string}  $page
     * @return array<string, mixed>
     */
    private static function block(array $page): array
    {
        $source = ['type' => 'base64', 'media_type' => $page['mime'], 'data' => base64_encode($page['data'])];

        return $page['mime'] === 'application/pdf'
            ? ['type' => 'document', 'source' => $source]
            : ['type' => 'image', 'source' => $source];
    }

    /**
     * Strict check of the decoded reply (the schema is enforced by the API, but nothing is trusted unchecked).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvoiceParserException
     */
    private function validated(array $data, string $model): ParsedInvoice
    {
        $invalid = fn (): InvoiceParserException => InvoiceParserException::permanent('invalid_reply');

        if (! is_bool($data['is_invoice'] ?? null) || ! is_array($data['supplier'] ?? null) || ! is_array($data['invoice'] ?? null)
            || ! is_array($data['lines'] ?? null) || ! array_is_list($data['lines']) || ! is_array($data['unsure'] ?? null)) {
            throw $invalid();
        }

        $string = function (array $source, string $key, int $max) use ($invalid): ?string {
            $value = $source[$key] ?? null;

            if ($value !== null && ! is_string($value)) {
                throw $invalid();
            }

            $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));

            return $value === '' ? null : mb_substr($value, 0, $max);
        };
        $number = function (array $source, string $key) use ($invalid): ?float {
            $value = $source[$key] ?? null;

            if ($value === null) {
                return null;
            }

            if (! is_int($value) && ! is_float($value) || ! is_finite((float) $value) || abs((float) $value) > 1e15) {
                throw $invalid();
            }

            return (float) $value;
        };

        if (count($data['lines']) > self::MAX_LINES) {
            throw $invalid();
        }

        $lines = array_map(function (mixed $line) use ($string, $number, $invalid): array {
            if (! is_array($line) || ! in_array($line['kind'] ?? null, ['goods', 'freight', 'customs', 'other_charge'], true)) {
                throw $invalid();
            }

            return [
                'text' => $string($line, 'text', 2000),
                'sku' => $string($line, 'sku', 64),
                'barcode' => $string($line, 'barcode', 64),
                'qty' => $number($line, 'qty'),
                'unit' => $string($line, 'unit', 16),
                'unit_price' => $number($line, 'unit_price'),
                'line_total' => $number($line, 'line_total'),
                'vat_rate' => $number($line, 'vat_rate'),
                'vat_amount' => $number($line, 'vat_amount'),
                'kind' => $line['kind'],
            ];
        }, $data['lines']);

        $unsure = array_values(array_unique(array_map(function (mixed $path) use ($invalid): string {
            if (! is_string($path)) {
                throw $invalid();
            }

            return mb_substr(trim($path), 0, 60);
        }, array_slice($data['unsure'], 0, 100))));

        return new ParsedInvoice(
            isInvoice: $data['is_invoice'],
            supplier: [
                'name' => $string($data['supplier'], 'name', 255),
                'tax_id' => $string($data['supplier'], 'tax_id', 32),
                'bank_account' => $string($data['supplier'], 'bank_account', 40),
                'bank_mfo' => $string($data['supplier'], 'bank_mfo', 16),
            ],
            invoice: [
                'number' => $string($data['invoice'], 'number', 64),
                'date' => $string($data['invoice'], 'date', 20),
                'currency' => $string($data['invoice'], 'currency', 10),
                'total' => $number($data['invoice'], 'total'),
                'vat_total' => $number($data['invoice'], 'vat_total'),
                'purchase_order_reference' => $string($data['invoice'], 'purchase_order_reference', 64),
            ],
            lines: $lines,
            unsure: array_values(array_filter($unsure, fn (string $path): bool => $path !== '')),
            model: mb_substr($model, 0, 64),
        );
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function log(?string $invoiceId, array $request, ?Response $response, ?string $error = null, ?string $detail = null): void
    {
        IntegrationLog::create([
            'system' => IntegrationSystem::Ocr,
            'direction' => IntegrationDirection::Outbound,
            'entity_type' => $invoiceId === null ? null : 'supplier_invoice',
            'entity_id' => $invoiceId,
            'operation' => 'claude.read_invoice',
            'status' => $error === null ? IntegrationLogStatus::Success : IntegrationLogStatus::Failed,
            'attempts' => 1,
            'http_status' => $response?->status(),
            'request' => $request,
            'response' => $response === null ? null : array_filter([
                'stop_reason' => $response->json('stop_reason'),
                'model' => $response->json('model'),
                'input_tokens' => $response->json('usage.input_tokens'),
                'output_tokens' => $response->json('usage.output_tokens'),
            ], fn (mixed $value): bool => $value !== null),
            'error' => $error === null ? null : mb_substr($error.($detail ? ': '.$detail : ''), 0, 500),
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }

    private function redact(string $text, string $key): string
    {
        return $key !== '' ? str_replace($key, '***', $text) : $text;
    }
}
