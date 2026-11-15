<?php

namespace App\Livewire\Crm;

use App\Services\Search\CrmSearch;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

/**
 * The CRM top-bar search box (S9, spec .claude/crm/top-bar-search.html #spec). The browser sends the term only from
 * 3 characters (250 ms after typing stops); the groups, their permissions and scopes live in CrmSearch and are
 * re-checked on every request. Throttle "crm-search": 60 searches a minute per user, then a "too many searches"
 * notice instead of results. Keyboard, phone sheet and stale/error states are Alpine (window.crmGlobalSearch).
 */
class GlobalSearch extends Component
{
    public string $term = '';

    public function render(CrmSearch $search): View
    {
        $user = auth()->user();
        $groups = $search->groupsFor($user);
        $term = CrmSearch::normalize($this->term);
        $results = [];
        $throttled = false;

        if ($groups !== [] && SearchTerm::isLongEnough($term)) {
            $key = 'crm-search:'.$user->id;

            if (RateLimiter::tooManyAttempts($key, CrmSearch::THROTTLE_PER_MINUTE)) {
                $throttled = true;
            } else {
                RateLimiter::hit($key, 60);
                $results = $search->search($user, $term);
            }
        }

        $count = array_sum(array_map(fn (array $group): int => count($group['rows']), $results));

        return view('livewire.crm.global-search', [
            'searched' => SearchTerm::isLongEnough($term) ? $term : '',
            'scopes' => array_map(fn (string $group): string => $search->groupLabel($group, $user), $groups),
            'results' => $results,
            'throttled' => $throttled,
            'announcement' => match (true) {
                $throttled => __('crm.search.throttled'),
                ! SearchTerm::isLongEnough($term) => '',
                $results === [] => __('crm.search.none_live'),
                default => trans_choice('crm.search.results', $count, ['count' => $count, 'groups' => trans_choice('crm.search.groups', count($results), ['count' => count($results)])]),
            },
        ]);
    }
}
