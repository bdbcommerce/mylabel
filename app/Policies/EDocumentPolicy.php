<?php

namespace App\Policies;

use App\Models\EDocument;
use App\Models\User;

/**
 * E-documents (S13b review §3, §7): the list and the e-document page for e-documents.view (admin, finance); link,
 * unlink and "Check now" for e-documents.manage (the same pair). The badges on deliveries, invoices and orders follow
 * those documents' own visibility instead.
 */
class EDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('e-documents.view');
    }

    public function view(User $user, EDocument $document): bool
    {
        return $user->can('e-documents.view');
    }

    public function link(User $user, EDocument $document): bool
    {
        return $user->can('e-documents.manage') && ! $document->isLinked();
    }

    public function unlink(User $user, EDocument $document): bool
    {
        return $user->can('e-documents.manage') && $document->isLinked();
    }
}
