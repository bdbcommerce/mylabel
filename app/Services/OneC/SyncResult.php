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
     * S16: run-level warnings (unknown units, the archive safety stop): the run still succeeds.
     *
     * @var list<string>
     */
    public array $warnings = [];

    public function add(string $counter, int $by = 1): void
    {
        $this->extra[$counter] = ($this->extra[$counter] ?? 0) + $by;
    }

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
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
            'skipped_flag', 'restored' => $this->add($outcome),
            default => null,
        };
    }
}
