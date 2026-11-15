<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Services\Shop\ShopSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The header search's suggestions (GET {locale prefix}/search/suggest?q=…): models with their "consumables for"
 * link, categories and products, in the page's language (the URL's prefix). Empty below 3 characters. Rate limited
 * per IP (throttle:shop-search); never indexed (NoIndexHeader, 429s included); starts no session (routes/web.php).
 */
class SearchSuggestController extends Controller
{
    public function __invoke(Request $request, ShopSearch $search): JsonResponse
    {
        $query = $request->query('q');
        $term = is_string($query) ? mb_substr(trim($query), 0, 100) : '';

        return response()->json($search->suggestions($term, modelsOnly: $request->query('only') === 'models'))
            ->header('Cache-Control', 'private, max-age=60');
    }
}
