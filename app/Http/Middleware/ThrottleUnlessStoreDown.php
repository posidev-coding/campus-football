<?php

namespace App\Http\Middleware;

use App\Support\Remember;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use RedisException;

/**
 * The framework's `throttle`, for a limiter whose store can go away.
 *
 * The limiter counts in the cache store, which is Redis, and it runs before
 * the page does. Nothing in App\Support\Remember is above it, so a Redis that
 * could not be reached was a 500 on a route that needed nothing from it
 * (CFB-153). Aliased over `throttle` in bootstrap/app.php, so a route added
 * later is covered without knowing this exists.
 *
 * A READ FAILS OPEN, A WRITE DOES NOT. A limiter bounds attempts, and on a GET
 * it is never the lock: the sign-in and verify links are signed, the `/ops`
 * reads check a 32-character token, and both still run behind this. Going
 * uncounted for the length of a stall costs nothing that refusing to render
 * would save. On a POST the count is part of the protection (spending a
 * sign-in link, an upload, an ops write), so a write nobody can count is
 * refused exactly as it was before.
 *
 * ONLY THE LIMITER IS GUARDED. A RedisException out of the route itself is
 * rethrown, and the route is never run a second time.
 */
class ThrottleUnlessStoreDown extends ThrottleRequests
{
    protected function handleRequest($request, Closure $next, array $limits)
    {
        $entered = false;
        $response = null;

        try {
            return parent::handleRequest($request, function ($request) use ($next, &$entered, &$response) {
                $entered = true;

                return $response = $next($request);
            }, $limits);
        } catch (RedisException $e) {
            $refused = $entered ? $response === null : ! $request->isMethodSafe();

            if ($refused) {
                throw $e;
            }

            Remember::storeFailed('limit', 'throttle:'.$request->route()?->uri(), $e, 'let the request through uncounted');

            /*
             * With a response in hand, the store went away while the limiter
             * was filling in its X-RateLimit headers. The work is done, on a
             * write as much as a read, so it goes back without them.
             */
            return $response ?? $next($request);
        }
    }
}
