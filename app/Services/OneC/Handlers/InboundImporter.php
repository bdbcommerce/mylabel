<?php

namespace App\Services\OneC\Handlers;

use App\Services\OneC\OneCClient;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 1C → CRM: fetch every page first (no transaction held over HTTP), map each record through the endpoint's
 * `fields`, then import them all in one transaction, each record in its own savepoint so one bad record is
 * counted as failed without losing the others. The run's cursor is returned for the runner to save after commit.
 */
abstract class InboundImporter implements SyncHandler
{
    private const MAX_PAGES = 1000;

    /**
     * The total the reply announced (endpoint count_path, summed over pages), null when the endpoint has none.
     */
    protected ?int $reportedCount = null;

    public function __construct(protected OneCClient $client) {}

    /**
     * The CRM field names this importer reads (keys of config `fields`).
     *
     * @return list<string>
     */
    abstract protected function fieldNames(): array;

    /**
     * Import one mapped record.
     *
     * @param  array<string, mixed>  $record  CRM field => value (only fields present in 1C's reply)
     * @return string 'created' | 'updated' | 'skipped'
     *
     * @throws OneCException a record-level problem (missing key, unknown product, ...)
     */
    abstract protected function import(array $record): string;

    /**
     * A readable key of a raw record for the error list.
     *
     * @param  array<string, mixed>  $record
     */
    protected function recordKey(array $record): string
    {
        return (string) ($record['external_1c_id'] ?? $record['sku'] ?? $record['product_external_id'] ?? '?');
    }

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $startedAt = now();
        $rawRecords = $this->fetchAll($endpoint, $cursor);
        $result = new SyncResult;
        $failed = [];

        DB::transaction(function () use ($rawRecords, $endpoint, $result, &$failed): void {
            foreach ($rawRecords as $index => $raw) {
                $record = $this->map(is_array($raw) ? $raw : [], $endpoint['fields'] ?? []);
                $key = $this->recordKey($record) !== '?' ? $this->recordKey($record) : '#'.($index + 1);

                try {
                    $result->count(DB::transaction(fn (): string => $this->import($record)));
                } catch (OneCException $exception) {
                    $failed[] = $index;
                    $result->fail($key, $exception->getMessage());
                } catch (Throwable $exception) {
                    report($exception);
                    $failed[] = $index;
                    $result->fail($key, $exception->getMessage());
                }
            }
        });

        $result->nextCursor = $this->nextCursor($endpoint, $rawRecords, $startedAt, $failed);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $endpoint
     * @return list<mixed>
     */
    protected function fetchAll(array $endpoint, ?string $cursor): array
    {
        $pagination = (array) ($endpoint['pagination'] ?? []);
        $style = $pagination['style'] ?? null;
        $query = (array) ($endpoint['query'] ?? []);

        if (filled($endpoint['since_param'] ?? null) && filled($cursor)) {
            $query[$endpoint['since_param']] = $cursor;
        }

        if ($style === 'page' && filled($pagination['limit_param'] ?? null) && filled($pagination['limit'] ?? null)) {
            $query[$pagination['limit_param']] = (int) $pagination['limit'];
        }

        $records = [];
        $this->reportedCount = null;
        $page = 1;
        $pageCursor = null;

        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $pageQuery = $query;

            if ($style === 'page') {
                $pageQuery[$pagination['page_param'] ?? 'page'] = $page;
            } elseif ($style === 'cursor' && $pageCursor !== null) {
                $pageQuery[$pagination['cursor_param'] ?? 'cursor'] = $pageCursor;
            }

            $body = $this->client->send((string) $endpoint['method'], (string) $endpoint['path'], $pageQuery);

            if (filled($endpoint['count_path'] ?? null) && is_numeric(data_get($body, $endpoint['count_path']))) {
                $this->reportedCount = ($this->reportedCount ?? 0) + (int) data_get($body, $endpoint['count_path']);
            }
            $pageRecords = filled($endpoint['records_path'] ?? null) ? data_get($body, $endpoint['records_path']) : $body;

            if (! is_array($pageRecords) || ! array_is_list($pageRecords)) {
                throw new OneCException(__('crm.sync.errors.no_records'));
            }

            array_push($records, ...$pageRecords);

            if ($style === 'page') {
                $limit = (int) ($pagination['limit'] ?? 0);

                if ($pageRecords === [] || ($limit > 0 && count($pageRecords) < $limit)) {
                    break;
                }

                $page++;
            } elseif ($style === 'cursor') {
                $pageCursor = data_get($body, $pagination['next_cursor_path'] ?? 'next_cursor');

                if (blank($pageCursor) || $pageRecords === []) {
                    break;
                }
            } else {
                break;
            }
        }

        return $records;
    }

    /**
     * CRM field => value, for the fields present in the raw record. A null mapping means the same name in 1C.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, ?string>  $fields
     * @return array<string, mixed>
     */
    protected function map(array $raw, array $fields): array
    {
        $record = [];

        foreach ($this->fieldNames() as $crmField) {
            $source = $fields[$crmField] ?? $crmField;
            $missing = new \stdClass;
            $value = data_get($raw, $source, $missing);

            if ($value !== $missing) {
                $record[$crmField] = is_string($value) ? trim($value) : $value;
            }
        }

        return $record;
    }

    /**
     * The cursor to store: none unless the endpoint polls "changed since"; then the max of cursor_field over the
     * fetched records, or the run's start time (changes made during the run are fetched again next time).
     *
     * A failed record must be fetched again (S11 review finding 3: a payment for a company not synced yet was lost
     * for good): with failures the cursor moves only up to the last successful record before the first failed one
     * (cursor_field), or doesn't move at all (start-time cursors, or no such record). Successful records fetched again
     * are re-imported idempotently.
     *
     * @param  array<string, mixed>  $endpoint
     * @param  list<mixed>  $rawRecords
     * @param  list<int>  $failed  indexes into $rawRecords
     */
    protected function nextCursor(array $endpoint, array $rawRecords, Carbon $startedAt, array $failed = []): ?string
    {
        if (blank($endpoint['since_param'] ?? null)) {
            return null;
        }

        if (filled($endpoint['cursor_field'] ?? null)) {
            $values = collect($rawRecords)->map(fn (mixed $raw): mixed => is_array($raw) ? data_get($raw, $endpoint['cursor_field']) : null);

            if ($failed !== []) {
                $firstFailed = $values->only($failed)->filter()->min();

                if ($firstFailed === null) {
                    return null;
                }

                $before = $values->except($failed)->filter(fn (mixed $value): bool => $value !== null && (string) $value < (string) $firstFailed);

                return $before->isEmpty() ? null : (string) $before->max();
            }

            $values = $values->filter();

            return $values->isEmpty() ? null : (string) $values->max();
        }

        if ($failed !== []) {
            return null;
        }

        return $startedAt->copy()->setTimezone((string) config('one_c.timezone', config('app.timezone')))
            ->format((string) config('one_c.date_format', 'Y-m-d\TH:i:s'));
    }

    /**
     * @param  array<string, mixed>  $record
     *
     * @throws OneCException
     */
    protected function required(array $record, string $field): string
    {
        $value = $record[$field] ?? null;

        if (blank($value)) {
            throw new OneCException(__('crm.sync.errors.missing_field', ['field' => $field]));
        }

        return (string) $value;
    }

    /**
     * Save and say what happened: created, updated, or skipped (nothing changed).
     */
    protected static function persist(Model $model): string
    {
        $isNew = ! $model->exists;

        if (! $isNew && ! $model->isDirty()) {
            return 'skipped';
        }

        $model->save();

        return $isNew ? 'created' : 'updated';
    }

    protected static function truthy(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
    }
}
