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
            default => null,
        };
    }
}
