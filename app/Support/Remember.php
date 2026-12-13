<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RedisException;
use Throwable;

/**
 * Cache::remember for values whose emptiness is a moment, not a fact.
 *
 * The season menus are built from "which years have rows" lookups, and the
 * rows arrive asynchronously — a backfill drains through queued jobs long
 * after the command that started it exits. Cache::remember treats whatever
 * the first request computes as authoritative, so a page opened before the
 * backfill landed pinned an EMPTY year list for a full TTL while the slates
 * beside it (cached per year) healed on their own. Production served a
 * populated stats screen with a season menu holding no options.
 *
 * Same family as "never write a default when a feed returns nothing" — this
 * is that rule at the cache layer: never serve cached nothing as if it were
 * an answer.
 */
class Remember
{
    /**
     * Serve the cached value only when it is non-null and non-empty;
     * otherwise recompute, storing only a non-empty result.
     *
     * An already-cached empty is treated as a miss too, so a fix deploys
     * without a coordinated cache:clear — the next request recomputes and,
     * if the data has landed, overwrites the pinned nothing.
     *
     * Guarded like orSource(): a store that throws is skipped for the closure.
     * filled() has render-path callers in the Home rails, Standings, Stats and
     * Teams, and an unguarded read here was still a 500 on the next Redis
     * stall after CFB-97 moved the layout's own reads over (CFB-112).
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $compute
     * @return TValue
     */
    public static function filled(string $key, int $ttl, Closure $compute)
    {
        return self::guarded($key, $ttl, $compute, fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * Cache::remember for a read the page cannot render without, where the
     * cache is only an accelerator in front of a source that is still up.
     *
     * The cache is Redis, and a Redis stall mid-render used to 500 every page:
     * `partials/head` reads the brand through the cache, Blade wrapped the
     * RedisException in a ViewException, and the brand_settings row it was
     * standing in front of never got asked (CFB-97). Here, a store that throws
     * on the read is skipped and the closure runs. The closure is the same
     * source of truth the cache would have been filled from, never a default.
     * A store that throws on the fill is skipped too, because the value is
     * already in hand.
     *
     * ONLY THE STORE CALLS ARE GUARDED. The closure runs outside every `try`,
     * so a database that is down still throws. Masking that would serve a
     * page built from nothing.
     *
     * Not silent: each failure is a warning naming the store, so the next
     * stall is as visible as the last one was. Not for a write path either.
     * This is for reads a render needs, not a way to make the app fail open.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $compute
     * @return TValue
     */
    public static function orSource(string $key, int $ttl, Closure $compute)
    {
        return self::guarded($key, $ttl, $compute, fn (mixed $value): bool => $value !== null);
    }

    /**
     * The same read as filled(), which now carries orSource()'s guard itself.
     *
     * Named for the read the layout cannot render without: TeamGlance::year()
     * sits under the header search on every page, and has to stay filled() or
     * a sync still draining pins "not held" for an hour.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $compute
     * @return TValue
     */
    public static function filledOrSource(string $key, int $ttl, Closure $compute)
    {
        return self::filled($key, $ttl, $compute);
    }

    /**
     * The one guarded read-through behind filled() and orSource().
     * `$isAnswer` decides both whether a cached value is served and whether
     * a computed one is stored.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $compute
     * @param  Closure(mixed): bool  $isAnswer
     * @return TValue
     */
    private static function guarded(string $key, int $ttl, Closure $compute, Closure $isAnswer)
    {
        try {
            $cached = Cache::get($key);
        } catch (Throwable $e) {
            self::storeFailed('read', $key, $e);

            return $compute();
        }

        if ($isAnswer($cached)) {
            return $cached;
        }

        $value = $compute();

        if (! $isAnswer($value)) {
            return $value;
        }

        try {
            Cache::put($key, $value, $ttl);
        } catch (Throwable $e) {
            self::storeFailed('write', $key, $e);
        }

        return $value;
    }

    /**
     * Run a side effect at most once per `$ttl` seconds, gated on the store.
     *
     * For a render that kicks off a queued fetch (a team's news, an article's
     * body) so a busy page is one dispatch, not one per reader. The read
     * helpers above fall back to the source, but this gate has nothing to fall
     * back to. Running the side effect on every render while the store is
     * down is the opposite of a gate, and the dispatch would reach the job's
     * own unique lock on the same store anyway. So a store that throws skips
     * the side effect with a warning, and the page renders what it already
     * has. The next render after recovery dispatches.
     *
     * @param  Closure(): mixed  $sideEffect
     * @return bool whether the side effect ran
     */
    public static function oncePer(string $key, int $ttl, Closure $sideEffect): bool
    {
        try {
            $claimed = Cache::add($key, true, $ttl);
        } catch (Throwable $e) {
            self::storeFailed('gate', $key, $e);

            return false;
        }

        if (! $claimed) {
            return false;
        }

        // Guarded as well: the gate is on the `cache` connection and a job's
        // unique lock is on `default`, so either can fail while the other is up.
        return self::orSkip($key, $sideEffect);
    }

    /**
     * Fire a side effect a render starts on its way past, or skip it when the
     * store cannot be reached.
     *
     * For a dispatch with no oncePer() gate because the job is unique: the
     * game page's box score, the player page's log. Taking that unique lock IS
     * a store call, made while the page mounts, so it was a 500 on a page whose
     * rows were all there (CFB-153). Skipped, the page draws what it holds, and
     * the next view finds it still stale and asks again.
     *
     * Not for something a reader tapped. A refresh they asked for has to fail
     * out loud rather than do nothing.
     *
     * @param  Closure(): mixed  $sideEffect
     * @return bool whether the side effect ran
     */
    public static function orSkip(string $key, Closure $sideEffect): bool
    {
        try {
            // A bare statement on purpose. A dispatch happens when its
            // PendingDispatch is destroyed, so holding the return value would
            // move the store call outside this try.
            $sideEffect();
        } catch (RedisException $e) {
            self::storeFailed('dispatch', $key, $e, 'skipped it, the next view asks again');

            return false;
        }

        return true;
    }

    /**
     * Ask the store something only the store knows, or null when it cannot be
     * reached.
     *
     * For a render that reads a fact with no row behind it: a limiter's count,
     * whether a one-time code is out. There is no source to fall back to, so
     * the answer is null, meaning NOT KNOWN, and never the empty answer a
     * healthy store would give. The caller skips what it was about to draw.
     *
     * For rendering only. A gate in front of a write or a bill has to let the
     * store throw, or an outage opens it.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $ask
     * @return TValue|null
     */
    public static function orUnknown(string $key, Closure $ask)
    {
        try {
            return $ask();
        } catch (RedisException $e) {
            self::storeFailed('read', $key, $e, 'nothing else holds this, so it is not known');

            return null;
        }
    }

    /**
     * The one warning a store failure leaves, whoever caught it. Public for
     * the throttle middleware, which catches one before any read here can.
     */
    public static function storeFailed(string $operation, string $key, Throwable $e, string $instead = 'read the source instead'): void
    {
        Log::warning("Cache store unavailable on {$operation}; {$instead}", [
            'store' => config('cache.default'),
            'key' => $key,
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);
    }
}
