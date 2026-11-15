<?php

namespace App\Services\OneC\Handlers;

use App\Services\OneC\OneCClient;
use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * CRM → 1C: push every pending record (or one given record), one call each, with a per-record idempotency key.
 * A 4xx reply fails that record only; 1C unreachable or a 5xx (after the client's retries) fails the whole run,
 * since every following record would fail the same way.
 */
abstract class OutboundPusher implements SyncHandler
{
    protected const BATCH = 200;

    public function __construct(protected OneCClient $client) {}

    /**
     * @return Collection<int, Model>
     */
    abstract protected function pending(?string $subjectId): Collection;

    /**
     * Push one record and say what happened: 'created' (new in 1C), 'updated' or 'skipped'.
     *
     * @param  array<string, mixed>  $endpoint
     *
     * @throws OneCException
     */
    abstract protected function push(Model $record, array $endpoint): string;

    /**
     * Mark a record whose push failed (e.g. sync_state = failed), without touching its updated_at.
     */
    protected function markFailed(Model $record): void {}

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $result = new SyncResult;

        foreach ($this->pending($subjectId) as $record) {
            try {
                $result->count($this->push($record, $endpoint));
            } catch (OneCException $exception) {
                $this->markFailed($record);

                if ($exception->httpStatus === null || $exception->httpStatus >= 500) {
                    throw $exception;
                }

                $result->fail($this->recordKey($record), $exception->getMessage());
            }
        }

        return $result;
    }

    protected function recordKey(Model $record): string
    {
        return (string) ($record->getAttribute('number') ?? $record->getKey());
    }

    /**
     * @param  array<string, mixed>  $endpoint
     * @param  array<string, mixed>  $payload
     * @return array<mixed>
     *
     * @throws OneCException
     */
    protected function send(array $endpoint, array $payload, string $idempotencyKey, ?string $externalId = null): array
    {
        $header = config('one_c.idempotency_header');
        $path = str_replace('{external_1c_id}', rawurlencode((string) $externalId), (string) $endpoint['path']);

        return $this->client->send(
            (string) $endpoint['method'],
            $path,
            (array) ($endpoint['query'] ?? []),
            $payload,
            filled($header) ? [(string) $header => $idempotencyKey] : [],
        );
    }

    /**
     * Rename CRM payload keys to 1C's (fields: 1C field => CRM key). An empty map sends the CRM keys as they are.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $fields
     * @return array<string, mixed>
     */
    public static function mapOut(array $payload, array $fields): array
    {
        if ($fields === []) {
            return $payload;
        }

        $mapped = [];

        foreach ($fields as $oneCField => $crmKey) {
            data_set($mapped, $oneCField, data_get($payload, (string) $crmKey));
        }

        return $mapped;
    }

    /**
     * A model's attributes as plain JSON values: dates in 1C's format and timezone, enums as their values.
     *
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    public static function plainAttributes(Model $model, array $except = []): array
    {
        $values = [];

        foreach (array_keys($model->getAttributes()) as $key) {
            if (in_array($key, $except, true)) {
                continue;
            }

            $value = $model->getAttribute($key);
            $values[$key] = match (true) {
                $value instanceof CarbonInterface => $value->copy()->setTimezone((string) config('one_c.timezone'))->format((string) config('one_c.date_format')),
                $value instanceof BackedEnum => $value->value,
                default => $value,
            };
        }

        return $values;
    }
}
