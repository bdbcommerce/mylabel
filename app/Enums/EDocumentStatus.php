<?php

namespace App\Enums;

/**
 * Normalised status of an e-document read from the operator (S13b review §10). The operator's own wording is kept
 * alongside (e_documents.operator_status). Operator drafts are never imported; "superseded" and "tracking stopped"
 * are flags, not statuses.
 */
enum EDocumentStatus: string
{
    case Waiting = 'waiting';
    case Signed = 'signed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __("e_documents.status.{$this->value}");
    }

    /**
     * Badge tone by lifecycle role: waiting = in progress, signed = terminal success, rejected = terminal failure,
     * cancelled by the sender = muted.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Waiting => 'info',
            self::Signed => 'ok',
            self::Rejected => 'bad',
            self::Cancelled => 'muted',
        };
    }

    /**
     * Polling stops on these.
     */
    public function isFinal(): bool
    {
        return $this !== self::Waiting;
    }
}
