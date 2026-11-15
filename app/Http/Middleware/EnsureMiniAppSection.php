<?php

namespace App\Http\Middleware;

use App\Services\MiniApp\MiniAppAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mini App endpoints of one section (e.g. "offers") are open only to people whose approved companies give them
 * that section (MiniAppAccess). Runs after VerifyTelegramInitData.
 */
class EnsureMiniAppSection
{
    public function __construct(private MiniAppAccess $access) {}

    public function handle(Request $request, Closure $next, string $section): Response
    {
        if (! $this->access->allows($request->attributes->get('mini_app_user'), $section)) {
            return response()->json(['message' => __('telegram.mini_app.section_forbidden')], 403);
        }

        return $next($request);
    }
}
