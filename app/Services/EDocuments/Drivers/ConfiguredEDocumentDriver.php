<?php

namespace App\Services\EDocuments\Drivers;

use App\Enums\EDocumentStatus;
use App\Enums\EDocumentSubtype;
use App\Enums\EDocumentType;
use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentException;
use App\Services\EDocuments\EDocumentPage;
use App\Services\Settings\CompanyDetails;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The one HTTP driver of every operator (S13b, user 2026-11-22 "universal controller"): everything operator-specific
 * comes from its entry in config/e_documents.php (auth style, endpoints, parameter names, pagination, response paths,
 * value maps); see the reference at the top of that file. Read-only GET calls only. mappingProblems() validates the
 * entry so a broken mapping shows on the sync page instead of crashing; probe() feeds `php artisan e-documents:probe`.
 * The token goes only into the request (header or query) and is masked wherever a URL is shown.
 */
class ConfiguredEDocumentDriver implements EDocumentDriver
{
    private const AUTH_STYLES = ['bearer', 'header', 'query'];

    private const PAGINATION = ['page', 'cursor', 'none'];

    private const STATUSES = ['waiting', 'signed', 'rejected', 'cancelled', 'draft'];

    /**
     * @param  array<string, mixed>|null  $config  null = config("e_documents.drivers.{$key}")
     */
    public function __construct(private string $key, private ?array $config = null)
    {
        $this->config ??= (array) config("e_documents.drivers.{$key}", []);
    }

    public function operator(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return (string) ($this->config['label'] ?? ucfirst($this->key));
    }

    public function isConfigured(): bool
    {
        return filled($this->get('base_url')) && filled($this->get('token'));
    }

    public function mappingProblems(): array
    {
        if ($this->config === []) {
            return [__('e_documents.mapping.no_entry', ['key' => $this->key])];
        }

        $problems = [];
        $require = function (string $path) use (&$problems): void {
            if (blank($this->get($path))) {
                $problems[] = __('e_documents.mapping.missing', ['path' => $path]);
            }
        };

        foreach (['list.path', 'find.path', 'type_map', 'status_map'] as $path) {
            $require($path);
        }

        foreach (['id', 'type', 'number', 'status'] as $field) {
            if (array_filter((array) $this->get("fields.{$field}")) === []) {
                $problems[] = __('e_documents.mapping.missing', ['path' => "fields.{$field}"]);
            }
        }

        if (! in_array($this->get('auth.style'), self::AUTH_STYLES, true)) {
            $problems[] = __('e_documents.mapping.invalid', ['path' => 'auth.style', 'allowed' => implode(', ', self::AUTH_STYLES)]);
        } elseif ($this->get('auth.style') !== 'bearer' && blank($this->get('auth.name'))) {
            $problems[] = __('e_documents.mapping.missing', ['path' => 'auth.name']);
        }

        $pagination = $this->get('list.pagination', 'none');

        if (! in_array($pagination, self::PAGINATION, true)) {
            $problems[] = __('e_documents.mapping.invalid', ['path' => 'list.pagination', 'allowed' => implode(', ', self::PAGINATION)]);
        } elseif ($pagination !== 'none') {
            $require($pagination === 'page' ? 'list.page_param' : 'list.cursor_param');
            $require('list.next');
        }

        if (filled($this->get('find.path')) && ! str_contains((string) $this->get('find.path'), '{id}')) {
            $problems[] = __('e_documents.mapping.find_id');
        }

        foreach ((array) $this->get('type_map', []) as $value => $type) {
            if (EDocumentType::tryFrom((string) $type) === null) {
                $problems[] = __('e_documents.mapping.invalid', ['path' => "type_map.{$value}", 'allowed' => implode(', ', array_column(EDocumentType::cases(), 'value'))]);
            }
        }

        foreach ((array) $this->get('status_map', []) as $value => $status) {
            if (! in_array($status, self::STATUSES, true)) {
                $problems[] = __('e_documents.mapping.invalid', ['path' => "status_map.{$value}", 'allowed' => implode(', ', self::STATUSES)]);
            }
        }

        foreach ((array) $this->get('subtype_map', []) as $value => $subtype) {
            if (EDocumentSubtype::tryFrom((string) $subtype) === null) {
                $problems[] = __('e_documents.mapping.invalid', ['path' => "subtype_map.{$value}", 'allowed' => implode(', ', array_column(EDocumentSubtype::cases(), 'value'))]);
            }
        }

        foreach ((array) $this->get('types', array_column(EDocumentType::cases(), 'value')) as $type) {
            if (EDocumentType::tryFrom((string) $type) === null) {
                $problems[] = __('e_documents.mapping.invalid', ['path' => 'types', 'allowed' => implode(', ', array_column(EDocumentType::cases(), 'value'))]);
            }
        }

        return array_values(array_unique($problems));
    }

    public function changedSince(?string $cursor, CarbonImmutable $since): EDocumentPage
    {
        $from = $cursor !== null ? CarbonImmutable::parse($cursor) : $since;
        $documents = [];
        $latest = $from;

        foreach ($this->pages($from) as $body) {
            foreach ($this->items($body) as $raw) {
                $updatedAt = $this->time($this->field($raw, 'updated_at'));

                if ($updatedAt !== null && $updatedAt->gt($latest)) {
                    $latest = $updatedAt;
                }

                if (($document = $this->map($raw)) instanceof EDocumentData) {
                    $documents[] = $document;
                }
            }
        }

        return new EDocumentPage($documents, $latest->toIso8601String());
    }

    public function find(string $operatorDocumentId): ?EDocumentData
    {
        $response = $this->request($this->findPath($operatorDocumentId), [], allowNotFound: true);

        if ($response->status() === 404) {
            return null;
        }

        $raw = $this->findItem($response->json());
        $document = is_array($raw) ? $this->map($raw) : null;

        return $document instanceof EDocumentData ? $document : null;
    }

    /**
     * One read-only call for `e-documents:probe`: the masked URL, HTTP status, raw reply and, per document, what it
     * mapped to or why it is skipped. The list call reads the first page only.
     *
     * @return array{url: string, status: int, body: mixed, documents: list<array{raw: array<string, mixed>, mapped: EDocumentData|string}>}
     */
    public function probe(?string $operatorDocumentId, CarbonImmutable $since): array
    {
        if ($operatorDocumentId !== null) {
            $path = $this->findPath($operatorDocumentId);
            $response = $this->request($path, [], allowNotFound: true);
            $raw = $this->findItem($response->json());
            $documents = is_array($raw) && $response->status() !== 404 ? [$raw] : [];
            $query = [];
        } else {
            $path = (string) $this->get('list.path');
            $query = $this->listQuery($since, 1, null);
            $response = $this->request($path, $query);
            $documents = $this->items($response->json() ?? []);
        }

        return [
            'url' => $this->maskedUrl($path, $query),
            'status' => $response->status(),
            'body' => $response->json() ?? $response->body(),
            'documents' => array_map(fn (array $raw): array => ['raw' => $raw, 'mapped' => $this->map($raw)], $documents),
        ];
    }

    /**
     * One operator document → EDocumentData, or why it is skipped (a type out of scope, a draft, another seller, no id).
     *
     * @param  array<string, mixed>  $raw
     */
    public function map(array $raw): EDocumentData|string
    {
        $rawType = mb_strtolower((string) $this->field($raw, 'type'));
        $type = EDocumentType::tryFrom((string) ($this->get('type_map', [])[$rawType] ?? ''));
        $id = (string) $this->field($raw, 'id');
        $number = trim((string) $this->field($raw, 'number'));

        if ($id === '' || $number === '') {
            return __('e_documents.probe.skip_no_id');
        }

        if ($type === null || ! in_array($type->value, (array) $this->get('types', array_column(EDocumentType::cases(), 'value')), true)) {
            return __('e_documents.probe.skip_type', ['type' => $rawType !== '' ? $rawType : '—']);
        }

        $rawStatus = (string) $this->field($raw, 'status');
        $mappedStatus = $this->get('status_map', [])[mb_strtolower($rawStatus)] ?? null;

        if ($mappedStatus === 'draft') {
            return __('e_documents.probe.skip_draft');
        }

        $seller = $this->digits($this->field($raw, 'seller_tax_id'));
        $ours = CompanyDetails::current()->values['tax_id'] ?? null;

        if ($seller !== null && filled($ours) && $seller !== $ours) {
            return __('e_documents.probe.skip_seller', ['stir' => $seller]);
        }

        $status = EDocumentStatus::tryFrom((string) $mappedStatus) ?? EDocumentStatus::Waiting;
        $actionRaw = $this->field($raw, 'action_at');
        $total = $this->field($raw, 'total');
        $url = (string) $this->field($raw, 'url');

        return new EDocumentData(
            operatorDocumentId: mb_substr($id, 0, 100),
            type: $type,
            number: $number,
            status: $status,
            rawStatus: mb_substr($rawStatus, 0, 64),
            statusKnown: $mappedStatus !== null,
            subtype: EDocumentSubtype::tryFrom((string) ($this->get('subtype_map', [])[mb_strtolower((string) $this->field($raw, 'subtype'))] ?? '')) ?? EDocumentSubtype::Original,
            roamingId: filled($roaming = $this->field($raw, 'roaming_id')) ? mb_substr((string) $roaming, 0, 100) : null,
            documentDate: $this->time($this->field($raw, 'date'))?->startOfDay(),
            buyerTaxId: $this->digits($this->field($raw, 'buyer_tax_id')),
            buyerName: filled($name = $this->field($raw, 'buyer_name')) ? mb_substr((string) $name, 0, 255) : null,
            contractNumber: filled($contract = $this->field($raw, 'contract_number')) ? mb_substr((string) $contract, 0, 64) : null,
            contractDate: $this->time($this->field($raw, 'contract_date'))?->startOfDay(),
            total: is_numeric($total) ? (float) $total : null,
            sentAt: $this->time($this->field($raw, 'sent_at')),
            actionAt: $status === EDocumentStatus::Waiting ? null : $this->time($actionRaw),
            actionDateOnly: is_string($actionRaw) && preg_match('/^\s*(\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.\d{4})\s*$/', $actionRaw) === 1,
            rejectionReason: $status === EDocumentStatus::Rejected && filled($reason = $this->field($raw, 'rejection_reason')) ? (string) $reason : null,
            correctsRef: filled($corrects = $this->field($raw, 'corrects')) ? mb_substr((string) $corrects, 0, 100) : null,
            url: str_starts_with($url, 'https://') ? mb_substr($url, 0, 500) : null,
        );
    }

    /**
     * Every reply body of the list call, following the configured pagination.
     *
     * @return iterable<array<mixed>>
     */
    private function pages(CarbonImmutable $from): iterable
    {
        $pagination = $this->get('list.pagination', 'none');
        $maxPages = max(1, (int) $this->get('list.max_pages', 50));
        $page = 1;
        $cursor = null;

        for ($call = 1; $call <= $maxPages; $call++) {
            $body = $this->request((string) $this->get('list.path'), $this->listQuery($from, $page, $cursor))->json() ?? [];
            yield $body;

            $next = $pagination === 'none' ? null : Arr::get($body, (string) $this->get('list.next'));

            if (blank($next)) {
                return;
            }

            if ($pagination === 'page') {
                $page = is_numeric($next) ? (int) $next : $page + 1;
            } else {
                $cursor = (string) $next;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function listQuery(CarbonImmutable $from, int $page, ?string $cursor): array
    {
        $sinceFormat = $this->get('list.since_format');
        $since = $from->setTimezone($this->get('timezone') ?: config('app.timezone'));
        $query = [...(array) $this->get('list.query', [])];

        if (filled($this->get('list.since_param'))) {
            $query[$this->get('list.since_param')] = filled($sinceFormat) ? $since->format($sinceFormat) : $since->toIso8601String();
        }

        if (filled($this->get('list.limit_param')) && filled($this->get('list.limit'))) {
            $query[$this->get('list.limit_param')] = (int) $this->get('list.limit');
        }

        match ($this->get('list.pagination', 'none')) {
            'page' => $query[$this->get('list.page_param')] = $page,
            'cursor' => $cursor !== null ? $query[$this->get('list.cursor_param')] = $cursor : null,
            default => null,
        };

        return $query;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(mixed $body): array
    {
        $path = (string) $this->get('list.items', '');
        $items = $path === '' ? $body : Arr::get((array) $body, $path, []);

        return array_values(array_filter(is_array($items) ? $items : [], 'is_array'));
    }

    private function findItem(mixed $body): mixed
    {
        $path = (string) $this->get('find.item', '');

        return $path === '' ? $body : Arr::get((array) $body, $path);
    }

    private function findPath(string $operatorDocumentId): string
    {
        return str_replace('{id}', rawurlencode($operatorDocumentId), (string) $this->get('find.path'));
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function field(array $raw, string $name): mixed
    {
        foreach ((array) $this->get("fields.{$name}", []) as $path) {
            $value = Arr::get($raw, (string) $path);

            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function digits(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits === '' ? null : mb_substr($digits, 0, 14);
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (blank($value) || ! is_scalar($value)) {
            return null;
        }

        $zone = $this->get('timezone') ?: config('app.timezone');
        $format = $this->get('date_format');

        try {
            $time = filled($format)
                ? (CarbonImmutable::createFromFormat((string) $format, (string) $value, $zone) ?: CarbonImmutable::parse((string) $value, $zone))
                : CarbonImmutable::parse((string) $value, $zone);
        } catch (Throwable) {
            return null;
        }

        return $time->setTimezone(config('app.timezone'));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function request(string $path, array $query, bool $allowNotFound = false): Response
    {
        if (! $this->isConfigured()) {
            throw new EDocumentException(__('e_documents.errors.not_configured', ['operator' => $this->label()]));
        }

        if (($problems = $this->mappingProblems()) !== []) {
            throw new EDocumentException(__('e_documents.mapping.incomplete', ['operator' => $this->label(), 'problems' => implode('; ', $problems)]));
        }

        $request = Http::baseUrl(rtrim((string) $this->get('base_url'), '/'))
            ->acceptJson()
            ->timeout(max(1, (int) ($this->get('timeout') ?: 20)))
            ->retry(2, 500, fn (Throwable $exception): bool => $exception instanceof ConnectionException, throw: false);

        try {
            $response = $this->authenticate($request, $query)->get($path, $query);
        } catch (ConnectionException) {
            throw new EDocumentException(__('e_documents.errors.connection', ['operator' => $this->label()]));
        }

        if ($allowNotFound && $response->status() === 404) {
            return $response;
        }

        if ($response->failed()) {
            throw new EDocumentException(__('e_documents.errors.http', ['operator' => $this->label(), 'status' => $response->status()]), $response->status());
        }

        if (! is_array($response->json())) {
            throw new EDocumentException(__('e_documents.errors.unreadable', ['operator' => $this->label()]), $response->status());
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $query  receives the token for auth.style = query
     */
    private function authenticate(PendingRequest $request, array &$query): PendingRequest
    {
        $token = (string) $this->get('token');

        return match ($this->get('auth.style')) {
            'bearer' => $request->withToken($token),
            'header' => $request->withHeaders([(string) $this->get('auth.name') => $token]),
            default => tap($request, function () use (&$query, $token): void {
                $query[(string) $this->get('auth.name')] = $token;
            }),
        };
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function maskedUrl(string $path, array $query): string
    {
        if ($this->get('auth.style') === 'query') {
            $query[(string) $this->get('auth.name')] = '***';
        }

        return rtrim((string) $this->get('base_url'), '/').$path.($query === [] ? '' : '?'.http_build_query($query));
    }

    private function get(string $path, mixed $default = null): mixed
    {
        return Arr::get($this->config ?? [], $path, $default);
    }
}
