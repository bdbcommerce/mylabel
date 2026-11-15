<?php

namespace App\Services\OneC\Handlers;

use App\Services\OneC\OneCException;
use App\Services\OneC\SyncResult;

/**
 * Runs one data type against 1C. A whole-run failure (1C down, bad reply) throws; a failure of one record is
 * counted in the result and the run goes on.
 */
interface SyncHandler
{
    /**
     * @param  array<string, mixed>  $endpoint  the type's entry in config/one_c.php
     * @param  ?string  $cursor  the last committed cursor (inbound "changed since")
     * @param  ?string  $subjectId  one record to push instead of every pending one (e.g. a company id)
     *
     * @throws OneCException
     */
    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult;
}
