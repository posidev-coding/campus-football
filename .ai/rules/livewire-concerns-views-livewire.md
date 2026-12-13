---
paths:
  - 'app/Support/Remember.php,app/Http/Middleware/ThrottleUnlessStoreDown.php,app/Livewire/Concerns/**,resources/views/livewire/**'
---

# Livewire Concerns Views Livewire

## A render that touches Redis outside Remember is a 500 on the next stall
Read-throughs are not the only way a page reaches Redis (CFB-153, 2026-12-13). Three more shipped unguarded: RateLimiter or Cache::has asked during render (use Remember::orUnknown — null means NOT KNOWN, draw neither state), a unique job dispatched from mount() (the unique lock is the store call — use Remember::orSkip), and the throttle middleware (ThrottleUnlessStoreDown, over the alias: GET fails open, a write does not).

Never use orUnknown or orSkip on a gate in front of a write, a bill, or something the reader tapped; those must throw.

In a test, the RateLimiter singleton is built at boot and keeps the array store, so breaking the cache config alone leaves every limiter healthy and the test passes for the wrong reason. Use breakCacheStore() in CacheOutageTest, which swaps it too. And a dispatch happens when its PendingDispatch is destroyed, so never hold its return value past a try.
