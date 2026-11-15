<?php

use App\Http\Controllers\Telegram\WebhookController;
use App\Http\Middleware\BlockOfferEnumeration;
use App\Http\Middleware\DevAutoLogin;
use App\Http\Middleware\NoIndexHeader;
use App\Http\Middleware\PublicOfferHeaders;
use App\Http\Middleware\PublicOfferSession;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifyTelegramInitData;
use App\Services\Shop\ShopLocale;
use App\Services\Telegram\TelegramBots;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Outside the "web" group: no session, cookies or CSRF for bot updates.
            Route::post('telegram/webhook', WebhookController::class)->name('telegram.webhook');
            // Only used when a separate assistant bot is configured (TELEGRAM_ASSISTANT_BOT_TOKEN); 404 otherwise.
            Route::post('telegram/assistant/webhook', WebhookController::class)
                ->defaults('bot', TelegramBots::ASSISTANT)
                ->name('telegram.assistant.webhook');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // DevAutoLogin first so SetLocale sees the signed-in user's profile language.
        // PublicOfferSession first: it swaps in the short customer-link session before StartSession runs.
        $middleware->web(prepend: [PublicOfferSession::class], append: [DevAutoLogin::class, SetLocale::class]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: DevAutoLogin::class);
        // The shop language switch writes this cookie from the browser (resources/js/shop.js), so it isn't encrypted.
        $middleware->encryptCookies(except: [ShopLocale::COOKIE]);
        // Customer links: the privacy headers wrap the rate limiters, so a 429 carries them too (priority sorting
        // would otherwise run "throttle" before the group's own middleware); the enumeration block runs before them.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: PublicOfferHeaders::class);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: BlockOfferEnumeration::class);
        // Mini App API: verify initData first, so the rate limits key on the verified Telegram user.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: VerifyTelegramInitData::class);
        // Shop search suggestions: the noindex header wraps the rate limiter, so a 429 carries it too.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: NoIndexHeader::class);
        $middleware->redirectGuestsTo(fn () => route('crm.login'));
        $middleware->redirectUsersTo(fn () => route('crm.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Mini App: the top-level message is the first error only, in the person's language (Laravel's summary adds
        // an English "(and N more errors)").
        $exceptions->render(fn (ValidationException $exception, Request $request) => $request->is('api/mini-app/*')
            ? response()->json(['message' => (string) collect($exception->errors())->flatten()->first(), 'errors' => $exception->errors()], $exception->status)
            : null);
    })->create();
