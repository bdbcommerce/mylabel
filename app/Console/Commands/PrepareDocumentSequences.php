<?php

namespace App\Console\Commands;

use App\Models\DocumentSequence;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('documents:prepare-sequences {year? : The year to prepare (default: next year)}')]
#[Description('Pre-create the document number counters of a year, so the first document of the year never races on creating its counter')]
class PrepareDocumentSequences extends Command
{
    public function handle(): int
    {
        $year = $this->argument('year') !== null ? (int) $this->argument('year') : now()->addYear()->year;
        $created = DocumentSequence::preparePeriod($year);

        $this->info("Prepared {$year}: {$created} new counter(s).");

        return self::SUCCESS;
    }
}
