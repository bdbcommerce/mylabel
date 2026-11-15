<?php

namespace App\Http\Middleware;

use App\Models\PartnerFeed;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Partner price API (user, 2026-10-29): `Authorization: Bearer <token>`, looked up by its sha256. Unknown, malformed
 * and revoked tokens get the same 401; a token whose company is blocked, not approved, not a client or deleted gets
 * a 403 (the token is genuine, access is suspended). The token is never logged or echoed. Runs before the rate
 * limiter (bootstrap/app.php), which then keys on the partner.
 */
class AuthenticatePartnerToken
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $feed = is_string($token) && $token !== '' ? PartnerFeed::findByToken($token) : null;

        if ($feed === null) {
            return new JsonResponse(['message' => 'Invalid or revoked API token.'], 401, ['WWW-Authenticate' => 'Bearer', 'Cache-Control' => 'no-store']);
        }

        if ($feed->company === null || ! $feed->company->isActiveClient()) {
            return new JsonResponse(['message' => 'Partner access is suspended. Please contact your manager.'], 403, ['Cache-Control' => 'no-store']);
        }

        $request->attributes->set('partner_feed', $feed);

        return $next($request);
    }
}
