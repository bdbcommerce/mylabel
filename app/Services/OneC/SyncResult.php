<?php

namespace App\Services\OneC;

/**
 * What one run did: counts, the record-level errors (first few kept for the log) and the cursor to save once
 * the run's data has committed (null = leave the stored cursor as it is).
 */
class SyncResult
{
    private const MAX_ERRORS = 20;

    public int $created = 0;

    public int $updated = 0;

    public int $failed = 0;

    public ?string $nextCursor = null;

    /**
     * @var list<string>
     */
    public array $errors = [];

    /**
     * S16: further counts a handler reports (products: archived, restored, skipped_flag), shown on /crm/sync-1c.
     *
     * @var array<string, int>
     */
    public array $extra = [];

    /**
     * S16: run-level warnings (unknown units, the archive safety stop): the run still succeeds. Stored as a lang key
     * under crm.sync + its parameters, rendered in the viewer's language (render()).
     *
     * @var list<array{code: string, params: array<string, mixed>}>
     */
    public array $warnings = [];

    public function add(string $counter, int $by = 1): void
    {
        $this->extra[$counter] = ($this->extra[$counter] ?? 0) + $by;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function warn(string $code, array $params = []): void
    {
        $this->warnings[] = ['code' => $code, 'params' => $params];
    }

    /**
     * A stored warning in the current language (older runs stored the text itself).
     *
     * @param  array{code?: string, params?: array<string, mixed>}|string  $warning
     */
    public static function render(array|string $warning): string
    {
        return is_string($warning) ? $warning : __('crm.sync.'.($warning['code'] ?? ''), (array) ($warning['params'] ?? []));
    }

    public function fail(string $recordKey, string $message): void
    {
        $this->failed++;

        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = "{$recordKey}: {$message}";
        }
    }

    public function count(string $outcome): void
    {
        match ($outcome) {
            'created' => $this->created++,
            'updated' => $this->updated++,
            // S16: products archived / restored / not for the CRM; companies linked by STIR / skipped on a conflict.
            'skipped_flag', 'restored', 'linked', 'skipped_conflict' => $this->add($outcome),
            default => null,
        };
    }
}
