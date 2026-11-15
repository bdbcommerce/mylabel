<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shop filters keep several values as one comma-separated string (?brand=zebra,tsc&f[dpi]=203,300). A list-shaped
 * query (?brand[]=zebra&brand[]=tsc, ?f[dpi][]=203) is ignored by Livewire on the server and turned into junk keys
 * (?brand.=zebra) by its URL tracking after the next update, so a GET with one is redirected (301) to the same URL
 * with each list joined by commas. Deeper nesting than key[sub] is dropped. The language switch keeps the query
 * string, so it lands here too.
 */
class FlattenShopQuery
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET')) {
            return $next($request);
        }

        $query = $request->query();
        $flat = self::flatten($query);

        if ($flat === $query) {
            return $next($request);
        }

        return redirect()->to($request->url().($flat === [] ? '' : '?'.str_replace('%2C', ',', Arr::query($flat))), 301);
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @return array<array-key, string|array<array-key, string>>
     */
    private static function flatten(array $query): array
    {
        $flat = [];

        foreach ($query as $key => $value) {
            if (! is_array($value)) {
                $flat[$key] = $value;
            } elseif (array_is_list($value)) {
                $joined = self::joinList($value);
                if ($joined !== null) {
                    $flat[$key] = $joined;
                }
            } else {
                $group = [];
                foreach ($value as $subKey => $subValue) {
                    $joined = is_array($subValue) ? (array_is_list($subValue) ? self::joinList($subValue) : null) : $subValue;
                    if ($joined !== null) {
                        $group[$subKey] = $joined;
                    }
                }
                if ($group !== []) {
                    $flat[$key] = $group;
                }
            }
        }

        return $flat;
    }

    /**
     * A list of plain values as "a,b"; null when it holds nested arrays.
     *
     * @param  list<mixed>  $values
     */
    private static function joinList(array $values): ?string
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                return null;
            }
        }

        return implode(',', array_filter(array_map('strval', $values), fn (string $value): bool => $value !== ''));
    }
}
