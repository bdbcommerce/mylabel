<?php

namespace App\Services\EDocuments\Drivers;

use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentException;
use App\Services\EDocuments\EDocumentPage;
use Carbon\CarbonImmutable;

/**
 * In-memory operator for tests (bound through EDocumentDrivers). put() adds or replaces a document as the operator
 * would show it; changedSince() returns every document put since the previous discovery; failWith() makes calls throw.
 */
class FakeEDocumentDriver implements EDocumentDriver
{
    /** @var array<string, EDocumentData> */
    public array $documents = [];

    public int $findCalls = 0;

    public int $listCalls = 0;

    /** @var list<string> ids changed since the previous discovery */
    private array $changed = [];

    private ?string $failure = null;

    /**
     * @param  list<string>  $problems  mapping problems to report
     */
    public function __construct(private string $operator = 'fake', private bool $configured = true, private array $problems = []) {}

    public function operator(): string
    {
        return $this->operator;
    }

    public function label(): string
    {
        return ucfirst($this->operator);
    }

    public function mappingProblems(): array
    {
        return $this->problems;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function put(EDocumentData $document): self
    {
        $this->documents[$document->operatorDocumentId] = $document;
        $this->changed[] = $document->operatorDocumentId;

        return $this;
    }

    /**
     * Change a document at the operator without it showing in the next discovery (only find() sees it).
     */
    public function putQuietly(EDocumentData $document): self
    {
        $this->documents[$document->operatorDocumentId] = $document;

        return $this;
    }

    public function failWith(?string $message): self
    {
        $this->failure = $message;

        return $this;
    }

    public function changedSince(?string $cursor, CarbonImmutable $since): EDocumentPage
    {
        $this->listCalls++;
        $this->throwIfFailing();

        $ids = array_values(array_unique($this->changed));
        $this->changed = [];

        return new EDocumentPage(
            array_values(array_filter(array_map(fn (string $id): ?EDocumentData => $this->documents[$id] ?? null, $ids))),
            'fake-cursor-'.$this->listCalls,
        );
    }

    public function find(string $operatorDocumentId): ?EDocumentData
    {
        $this->findCalls++;
        $this->throwIfFailing();

        return $this->documents[$operatorDocumentId] ?? null;
    }

    private function throwIfFailing(): void
    {
        if ($this->failure !== null) {
            throw new EDocumentException($this->failure, 503);
        }
    }
}
