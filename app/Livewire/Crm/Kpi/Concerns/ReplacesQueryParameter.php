<?php

namespace App\Livewire\Crm\Kpi\Concerns;

/**
 * After a bad query value was replaced on the first load, send the browser to the same page with the cleaned value
 * (or without the parameter): a plain redirect on the first GET, so the address bar, a reload and a shared link show
 * what the page shows. A client-side history.replaceState is undone by Livewire's own #[Url] sync (QA retest), so
 * this is done on the server. Called from mount() only, and only when the value was present and changed: no loop.
 */
trait ReplacesQueryParameter
{
    protected function replaceQueryParameter(string $name, string $value): void
    {
        $this->redirect($value === '' ? request()->fullUrlWithoutQuery([$name]) : request()->fullUrlWithQuery([$name => $value]));
    }
}
