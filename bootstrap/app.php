<?php

use App\Actions\RecordActivity;
use App\Http\Middleware\EndStaleSessions;
use App\Http\Middleware\RecordPageView;
use App\Http\Middleware\ThrottleUnlessStoreDown;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        /*
         * The two `/ops` surfaces, registered OUTSIDE the `web` group on
         * purpose. They are machine-to-machine — no user, no session, no form
         * — so cookies, session start and CSRF would all be cost with no
         * benefit, and keeping the POST out of the group means it needs no
         * CSRF exemption. An exemption is a thing somebody widens later.
         */
        then: function (): void {
            Route::group([], __DIR__.'/../routes/ops.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * The framework's own throttle, except that a GET whose limiter cannot
         * reach Redis is let through instead of answered with a 500. Over the
         * built-in alias rather than a new name, so every `throttle:*` gets
         * it, including the one Livewire puts on its upload route.
         */
        $middleware->alias(['throttle' => ThrottleUnlessStoreDown::class]);

        /*
         * Ends a session its account has ended — the half of an emailed
         * sign-in link's "sign out everywhere else" that runs on every
         * request. See EndStaleSessions: it does nothing for an account a
         * link has never confirmed, so no existing account is affected.
         * Ahead of the page-view sensor, so a signed-out session is signed
         * out before anything of ours reads the request.
         */
        $middleware->web(append: [EndStaleSessions::class]);

        /*
         * The page-view sensor, on every web route by default. Appended
         * rather than aliased because a route added next month that nobody
         * remembers to tag would silently stop being counted, and a screen
         * missing from the attention numbers still reads as a quiet screen
         * rather than as a broken sensor. It records in terminate(), after
         * the response has gone.
         */
        $middleware->web(append: [RecordPageView::class]);

        /*
         * The client cookie is written by JavaScript before first paint, so
         * it arrives in plaintext. EncryptCookies swallows the
         * DecryptException and hands the request a NULL — the sensor would
         * see no viewport and no installed state on every request, forever,
         * with nothing anywhere saying why. It carries no identifier: a
         * width and a flag, which is exactly what `client_errors` already
         * stores for the same reason.
         */
        $middleware->encryptCookies(except: [
            RecordActivity::COOKIE,
        ]);

        /*
         * One-click unsubscribe arrives as a POST from Gmail or Apple Mail
         * (RFC 8058 List-Unsubscribe-Post) with no session and therefore no
         * CSRF token. Exempting it is safe because the URL carries a signature
         * bound to the user id — `signed` is the authentication, and a tampered
         * link 403s before the controller runs.
         */
        $middleware->validateCsrfTokens(except: [
            'unsubscribe/*',
            /* Vonage posts an inbound SMS with no session and no token. Safe to
               exempt because the handler can only turn SMS off — see
               SmsWebhookController for why that is the whole defense. */
            'webhooks/sms/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * `ops/*` renders JSON as well, and it is not a nicety: the callers
         * there are machines. A validation failure that comes back as a 302 to
         * a login page tells a Claude Code routine nothing about what it got
         * wrong, and it would retry the same malformed payload every week.
         */
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('ops/*'),
        );

        /*
         * A refused write to a #[Locked] property is the CLIENT's fault, so it
         * answers 403 rather than 500. No browser running this app sends one:
         * Livewire posts only what changed, and nothing on a page writes a
         * locked name (SearchLockedPropertiesTest sweeps for that). What does
         * send them is a signed-out probe posting every property back one at
         * a time — ten of eleven "exceptions" in a day (CFB-122).
         *
         * Mapped, not just rendered, because an HttpException is never
         * reported: the refusal leaves Pulse's exception count, which was
         * reading a stranger's probing as an application fault and re-filing
         * it every pass. The lock itself is untouched and still refuses.
         */
        $exceptions->map(
            CannotUpdateLockedPropertyException::class,
            fn (CannotUpdateLockedPropertyException $e) => new AccessDeniedHttpException('That cannot be changed from here.', $e),
        );
    })->create();
