<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PartnerFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /api/v1/partner/products (user, 2026-10-29): the partner's last generated JSON file, served as stored (never
 * rebuilt here). Its creation time is in the body (generated_at), in Last-Modified and in X-Generated-At (ISO 8601,
 * Tashkent offset). ETag / If-None-Match and If-Modified-Since give a 304. No file yet: 404.
 */
class PartnerProductsController extends Controller
{
    public function __invoke(Request $request): Response|JsonResponse
    {
        /** @var PartnerFeed $feed */
        $feed = $request->attributes->get('partner_feed');

        PartnerFeed::query()->whereKey($feed->id)->toBase()->update(['token_last_used_at' => now()]);

        if (! $feed->hasPayload()) {
            return new JsonResponse(['message' => 'No price file has been generated yet.'], 404, ['Cache-Control' => 'no-store']);
        }

        $response = new Response($feed->payload, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Generated-At' => $feed->generated_at->toIso8601String(),
            'Cache-Control' => 'private, no-cache',
        ]);
        $response->setEtag($feed->payload_etag ?? sha1($feed->payload));
        $response->setLastModified($feed->generated_at);
        $response->isNotModified($request);

        return $response;
    }
}
