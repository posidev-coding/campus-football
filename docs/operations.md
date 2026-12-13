# Operations: queues, storage, delivery and commands

Where each store lives, how work is queued and throttled, how mail and SMS
go out, and the commands that drive it all.

## Which store lives where, and the two queue tables Redis does not replace

    cache + locks   redis      CACHE_STORE, connection `cache`, DB 1 — always
    queue           cloud on Laravel Cloud (managed queues, set at deploy);
                    redis locally, connection `default`, DB 0
    batching        MYSQL      job_batches
    failed jobs     MYSQL      failed_jobs (locally; Cloud has its own view)
    sessions        redis      SESSION_DRIVER=redis, connection `default`, DB 0
    pulse ingest    redis      connection `pulse`, DB 2 — drained to MySQL
                               by `pulse:work`

`cache`, `cache_locks` and `jobs` are gone from the migrations — Redis holds
all three. **`job_batches` and `failed_jobs` are not**, and that is the part
worth knowing: `queue.batching` and `queue.failed` are configured SEPARATELY
from the queue connection and both default to the database, so a redis queue
still writes them. `cfb:summaries` dispatches a real `Bus::batch`, so dropping
`job_batches` breaks the backfill rather than merely losing bookkeeping.

**`cache:clear` calls `flushdb()`** — it wipes the whole Redis database for
the cache connection, ignoring key prefixes. Cache sits on connection `cache`
(`REDIS_CACHE_DB`, database 1) and everything else on `default` (database 0).
Sessions ride Redis on `SESSION_CONNECTION=default` — DB 0, deliberately, so
a cache clear cannot log everyone out; verify the connection before ever
moving them. And a cache clear is still not free: the mail and SMS daily
budgets and the ESPN limiter are RateLimiter counters in DB 1, so
`cache:clear` RE-ARMS them — a clear right after a big send hands the day a
fresh budget it already spent. Clear deliberately, not reflexively.

**A Redis that cannot be reached still 500s a web request at the session**, and
that is the one touch nothing guards. `StartSession` reads it before any of our
code runs, on its own connection, so it is the first connect of every page.
The cache is an accelerator with MySQL behind it; a session is held nowhere
else, so there is nothing to fall back to, and drawing the page without it
would show a signed-in reader as a guest.

**Sessions stay on Redis anyway, decided 2026-12-13 (CFB-153).** The stall is
rare, one exception in the 24 hours the card measured, and
`SESSION_DRIVER=database` would put a MySQL write on every request, live polling
included. If it stops being rare that is the way out: the `sessions` table is
already migrated.

It is also the **only source of historical players.** Rosters publish the
current season only, so a 2021 player has no roster row to have come from; box
scores name everyone who took a snap.

Two shapes in that payload to respect:

- Player lines are POSITIONAL arrays, but a parallel `keys[]` names each slot.
  Zip them; never index `stats[0]`.
- Box scores contain pseudo-athletes with **negative ids** and the name "Team"
  (sack yardage charged to the team). `athletes.id` is unsigned, so inserting one
  fails outright. Skip `id <= 0`.

## Pulse buffers in Redis DB 2 and lands in our own MySQL

`laravel/pulse` is the application monitor — slow requests, slow queries, slow
jobs, slow outgoing requests, exceptions, and usage by user. It was chosen over
[Nightwatch](https://nightwatch.laravel.com/pricing) for one decisive reason
beyond the bill: **its data lives in our own database**, so a report class or a
command reads the aggregates with a query instead of an API. The dashboard is
`/pulse`, gated by the `viewPulse` gate on `User::isAdmin()` — Pulse's own
default answers `environment('local')`, which is open to every developer
locally and closed to everyone in production, i.e. exactly backwards.

**Ingest is `redis` in EVERY environment, local included.** A driver that
differs only in production is a bug you cannot reproduce. Recorders push onto
the `laravel:pulse:ingest` stream and `pulse:work` drains it to MySQL out of
band, so nothing about telemetry rides the request path — which matters here
more than on most apps, because live sync runs every minute from 11:00 to 03:00
and Saturday traffic is `wire:poll.30s` on every live game.

The stream is on its **own Redis database, DB 2** (connection `pulse`), not the
cache's DB 1. `cache:clear` calls `flushdb()`, it is run deliberately, and
buffered telemetry must never be collateral damage of a clear.

**`pulse:work` must be running or nothing reaches MySQL, and a stalled drain
looks exactly like "no traffic."** Locally it rides `composer dev` alongside
server / queue / pail / vite. In production it is a Cloud daemon, beside the
two managed queues.

**The dashboard's own result cache is the `array` store, not our Redis cache**
(`PULSE_CACHE_DRIVER=array`), and this is not a preference. Pulse caches each
card's result as an OBJECT — a `(object)` of counts, a Collection of them.
Laravel 13 ships `cache.serializable_classes => false`, which makes every cache
read `unserialize(..., ['allowed_classes' => false])` to close gadget-chain
attacks if `APP_KEY` ever leaks, so an object written to ANY serializing store
comes back as `__PHP_Incomplete_Class` and the card fatals on `->hits`. That is
also the mechanism behind our own standing rule that nothing but a scalar or an
array goes in the cache.

That setting is **global, not per-store** — `CacheManager::getSerializableClasses()`
takes the store's config and ignores it — so a dedicated Redis store does not
escape it, and relaxing it app-wide would trade the whole application's
protection for one admin-only page. The `array` store does not serialize at all.

Two costs, both accepted:

- Card queries re-run on each `wire:poll.5s` rather than being cached for five
  seconds. One admin, one viewer, aggregates over our own tables.
- **`pulse:restart` no longer reaches a running `pulse:work`.** The signal is a
  cache write in one process read by another, and the array store is
  per-process. Restart the daemon directly: locally that is `composer dev`, in
  production a deploy.

Every card broke on this, not just Cache — Cache is simply the one that
dereferences its object unconditionally, so it failed first with zero data
while the others were waiting for their first row.

Two recorders are deliberately **off**: `CacheInteractions` (every cache read is
an entry, and this app reads the cache hard on every page — TeamGlance, Brand,
standings) and `Queues` (every job state transition, and the sync commands fan
out per game, per team and per week; `feed_runs` already carries the run ledger
the ops screen reads). Both are one env var from being back on when a question
actually needs them. `Servers` stays registered but records nothing, since it
only writes while `pulse:check` runs and we do not run it.

Retention is seven days on both the ingest trim and storage trim. Measure
`pulse_entries` growth after a real Saturday and tune `sample_rate` per recorder
before trusting the defaults at traffic.

## The two `/ops` doors, and why they are the only ones

The maintenance advisor is a Claude Code routine running in Claude's cloud. It
can read this repository and it can make HTTP calls; it has **no database**. So
it reads a telemetry snapshot through `GET /ops/telemetry` and files workbook
items through `POST /ops/workbook`. These are the only externally-reachable
surfaces the AI layer adds, and nothing else should join them without the same
scrutiny.

`php artisan cfb:advisor-setup` prints everything the routine needs. It exists
because **the telemetry URL cannot be typed**: it carries an `APP_KEY`-derived
signature and differs per environment. The command prints, never writes —
`.env` holds real secrets and a command that rewrites it will eventually mangle
one.

The guards, in the order a request meets them:

    throttle:ops     30/min by IP, BEFORE the token check, so a brute force
                     meets the limiter rather than luck
    EnsureOpsToken   X-Ops-Token, hash_equals, 401 on a mismatch
    signed           on the READ only

**Unset means the surface does not exist.** With no `OPS_TOKEN` configured both
routes answer **404, not 403** — a 403 tells an unauthenticated stranger there
is something here worth guessing at. It is also the fail-closed case: the naive
middleware compares a null header against a null config and admits everybody. A
token under 32 characters counts as unset, because `OPS_TOKEN=test` is how a
secret stops being one.

**The read is signed as well as tokened.** The token authenticates; the
signature is about the URL, which is the artifact that ends up in a routine's
configuration, a shell history and a log line. It binds the URL to that exact
path, so a leaked one cannot be edited into something else, and the token means
a leaked URL on its own is not enough. The write is deliberately unsigned —
nothing hands the routine that URL to follow, and `signed` does not cover a
request body.

**Rotating `OPS_TOKEN` is how access is revoked**, and it is the only lever that
is safe to pull: the signature has no expiry (the routine needs a stable URL)
and invalidating it would mean rotating `APP_KEY`, which logs out every session
and breaks every other signed URL in the app. Change the token, run
`cfb:advisor-setup` again, update the routine. The old URL keeps its valid
signature and stops working anyway, because the token no longer matches.

**Both live outside the `web` middleware group**, registered from
`bootstrap/app.php` rather than `routes/web.php`. No user, no session, no form:
cookies and session start would be cost with no benefit, and keeping the POST
out of the group means it needs no CSRF exemption — an exemption is a thing
somebody widens later. `ops/*` does render JSON on error, because a 302 to a
login page tells a machine nothing about a malformed payload and it would retry
the same one every week.

**The write reaches nothing but the workbook.** An item is addressed only by its
`key`; `status`, `position` and `source` in a payload are ignored, because where
work sits on the board is a human's answer. Category and severity validate
against the enums, so the vocabulary cannot grow over HTTP. A dismissed item is
never reopened — that guard lives in `WorkbookItem::propose()`, so it holds for
every caller — and the response tells the advisor which keys were already
answered, which is how the next pass stops re-proposing them.

One request per pass, which is what lets a single `advisor:review` row in
`feed_runs` describe the run, and bounds a runaway loop at the throttle rather
than at fifty times it. An `error` instead of `items` records a failed pass:
without it a routine that died is indistinguishable from one that never ran.

The routine's own instructions are committed at
`.claude/skills/maintenance-advisor/SKILL.md`, so what it is told to do is
reviewable in git rather than living only in a cloud console.

## The ops layer: feed_runs is the ledger, sync_runs is cfb:migrate's alone

Every recurring `cfb:*` command wraps its work in `TracksFeedRun::trackRun()`,
which writes one **feed_runs** row per invocation — records, ESPN requests
(the same singleton counter the console line prints), duration, error, and
the batch id for fan-out commands — then RETHROWS on failure so scheduler
exit codes still mean what they meant. Pruned after a fortnight. `sync_runs`
is a different thing and must stay one: cfb:migrate's resume ledger, unique
per (step, season), overwritten on re-run.

`App\Support\CoverageReport` is the expected-vs-actual layer — team stats,
summaries, standings (FBS+FCS members ONLY: D2/D3's 400 conference members
carry zero standings by design, and counting them turns a healthy 265/265
into a red 265/796), rosters, aggregates, predictor coverage, freshness.
Shared verbatim by the Filament **Sync Health** page and `cfb:doctor`
(non-zero exit on any failure), so the panel and the terminal cannot
disagree. Every check names its remedy command.

The Sync Health page introspects `Schedule::events()` rather than keeping a
second registry — but routes/console.php only loads when the CONSOLE kernel
bootstraps, so in an HTTP request the resolved Schedule is empty until
`app(Console\Kernel::class)->bootstrap()` runs. That is safe precisely
because the schedule file is guaranteed side-effect-free while loading. The
overdue flag comes from each event's own cron expression, evaluated only when
its filters pass, so August does not flag offseason-gated tasks. Manual
triggers dispatch from a curated allowlist — the options ARE the validation.

The chrome-consistency sweeps exclude `filament/` views: the admin panel
renders inside Filament's design system, and the phone-first rules enforced
on an admin table is the right rule on the wrong product.

**The panel does NOT load `resources/css/app.css`, and never will** — that
stylesheet carries Flux's bundle, the brand variables and the phone-first
chrome, none of which belong to an admin table. For a long time that meant
Tailwind utilities written in an admin view had no definitions behind them: the
first Sync Health page laid itself out with `grid grid-cols-2 gap-4` and `flex
items-center gap-3` and rendered as one unaligned column, every class silently
absent, which reads as bad design rather than a missing stylesheet. So the page
is built entirely from Filament's own widgets and tables, which carry their own
CSS: a `StatsOverviewWidget` for spend, `TableWidget`s with `->records(array)`
for the computed coverage and schedule rows, and a normal Eloquent table for
failures.

**Since 2026-08-24 the panel has its OWN compiled Tailwind**, at
`resources/css/filament/admin/theme.css`, registered with `->viteTheme()`. It
scans `app/Filament/**` and `resources/views/filament/**` — and only those, so a
custom admin view written anywhere else still compiles to nothing and renders
unstyled, which is the same silent failure in a new place. `PanelThemeTest`
pins both `@source` lines and the Vite input entry.

Two things the theme does not change. **Flux is still unavailable in the panel**
— its components need Flux's own CSS and JS bundles, which the panel does not
load. And a **built Vite manifest is now required for more admin pages than
before**: `->viteTheme()` resolves through Vite, so `/admin` 500s on a checkout
where `npm run build` has not run. Two admin page tests already had that
property; four do now. `composer setup` and the Cloud deploy both build. Page-scoped widgets set `protected static bool $isDiscovered
= false` so they do not also appear on the dashboard — and their content is
NOT in the page's own HTML, so a test must target the widget class, not the
page.

## `queue:work --memory` is useless below PHP's own limit

Ordering matters and getting it wrong looks like the guard simply not working:

    PHP memory_limit   512M   the hard kill, mid-job, no cleanup
    --memory           200    Laravel's graceful restart, checked BETWEEN jobs

Laravel only checks its threshold between jobs. With the CLI default of 128M,
`--memory=256` can never fire — PHP kills the process first. Run summary workers
as `php -d memory_limit=512M artisan queue:work --memory=200`.

Game summaries need this because memory grows roughly a megabyte per game and
never comes back inside one process. A job per game plus a recycling worker is
the fix; a longer loop is not.

## Bus batches need the Batchable trait

`Illuminate\Foundation\Queue\Queueable` does NOT include it, so `$this->batch()`
is a fatal error at run time rather than a compile-time one. Any job dispatched
in a batch that checks for cancellation must `use Batchable` explicitly.

## Uploads live on R2, and S3-compatible is not S3

`config('cfb.upload_disk')` chooses where user uploads go — `public` locally,
`r2` on Laravel Cloud, whose own filesystem does not survive a deploy. One key,
three call sites (`Brand::asset`, `Brand::bytes`, the Filament FileUpload), so
the move is one env var to undo.

**The SHIPPED brand is not on it and must not be.** `Brand::bytes()` reads
`public_path()` for the git-tracked defaults, so a stock install's favicon never
depends on a bucket being reachable — which is the state every fresh clone and
every CI run is in.

Four things R2 does differently, and none of them announces itself:

- **The S3 endpoint is AUTHENTICATED.** `Storage::url()` composes a URL from the
  endpoint when `AWS_URL` is unset, and every image 401s. Laravel Cloud does not
  inject `AWS_URL` even for a public bucket — it has to be copied in by hand, and
  it is the only thing deciding what an asset URL looks like, so pointing it at
  `cdn.campusfootball.net` is a one-line change.
- **R2 implements no object ACLs and REJECTS them** — Laravel Cloud's own docs
  say `visibility: 'public'` fails with `NotImplemented`. Visibility belongs to
  the BUCKET, chosen when it is created. Filament only calls
  `setVisibility($path, 'public')` when its own `getVisibility()` resolves to
  `public`, which happens when the disk is literally named `public` or when
  `->visibility('public')` was called — so dropping that call is what makes an
  upload safe, and `UploadDiskTest` asserts the framework's default rather than
  our source, because the risk is Filament changing it. **Not asking is not
  enough for the app's own writes** (CFB-41, 2026-09-01): Flysystem's S3
  adapter puts an `ACL` on EVERY PutObject (`private` when nothing asked) and
  has no option to omit it, so `SetGroupIcon`'s copy-back, the account photo,
  the brand assets and every Filament save were refused with `NotImplemented`
  — and `throw => true` made each one a 500 on the Livewire update while the
  suite stayed green. The fix is one seam: `App\Support\R2Writes` is an
  init middleware on the S3 CLIENT that unsets `ACL` from the command, and
  `AppServiceProvider::register()` wraps the `s3` driver through
  `Storage::extend` so the middleware is attached when a disk carrying
  `'no_acl' => true` RESOLVES — never at boot, where it would land on a client
  the tests never see and would not survive `forgetDisk()`. The browser's
  presigned PUT keeps its own fix (`R2SignedUploadUrl`); the init step runs on
  it too and is a no-op there. A refused write now reports the exception and
  says so on the icon's / photo's own error line (`groups.icon.failed`,
  `account.photo.failed`).
- **The AWS SDK sends checksum headers by default.** `request_checksum_calculation`
  defaults to `when_supported` (S3Client.php:295 in the installed 3.390.5),
  putting `x-amz-checksum-crc32` on every PutObject. Both checksum options are
  pinned to `when_required` — at the TOP level of the disk array, not under
  `options`, which is the Flysystem adapter's per-write bag that the SDK never
  reads (the pin sat there, inert, until 2026-09-01; `UploadDiskTest` now
  asks the resolved client what it thinks rather than reading the config).
- **An iPhone answers `accept="image/*"` with a HEIC**, which Laravel 13's
  `image` rule accepts and `dimensions` then misreports as "too small".
  `ImageUpload::rules()` is `bail` + a JPG/PNG/GIF/WebP mime rule, and the
  browser control's `accept` names the same four.

**A platform injects bucket credentials at RUN time; `config:cache` freezes
them at BUILD time.** The first Cloud run of the doctor (2026-09-02) reported
`AWS_URL` set and `AWS_BUCKET`, `AWS_ENDPOINT` and `AWS_ACCESS_KEY_ID` unset —
a disk that cannot be constructed at all, which is why no upload had ever
worked there and why PR #97's presigned-PUT fix could not have helped. The
config was right; the values simply were not in it. `AWS_URL` had been typed
into the environment by hand (so it existed when the config was built) while
the bucket's own names are attached to the environment by the platform and
arrive later. The doctor now reads `env()` BESIDE `config()` and says so in
one line, because reading config alone sends somebody to re-read
`config/filesystems.php`, where the disk is perfectly correct. The fix is to
make the names present when the config is built (set them as plain
environment variables) and redeploy — never to add a fallback in the disk.

**The platform injects the DISK, not the AWS_* names.** Confirmed on Cloud
2026-09-02: the doctor's disk line read `… r2 (s3, no bucket), app (s3,
bucket set)`, and `app` is in no file in this repository. Attaching a bucket
in Cloud's UI adds a fully-configured disk under the name given there; the
`AWS_*` values shown on the Resources tab are for reference, not variables
injected into the app. So the disk this repository owns stayed empty while a
working one sat beside it in the same config array. `UPLOAD_DISK` and
`LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK` point at the mounted disk's name; the
`r2` disk stays for a deployment that supplies its own credentials. The
doctor now prints every disk with whether it holds a bucket, and says which
one to point at.

**A mounted disk is configured by somebody else, so three things are forced
on the way past.** `R2Writes::harden()` fills in, for any disk carrying
`no_acl` or an R2 endpoint: both checksum pins, and `throw => true`. That
last one is load-bearing — a disk with `throw => false` reports a refused
write by RETURNING FALSE, and Livewire's `TemporaryUploadedFile::storeAs()`
discards what `put()` returned and hands back the path it meant to write, so
on the path production actually takes a refusal is indistinguishable from a
success and the column takes a path to an object that does not exist. No
caller check can close that; the disk has to raise.

**The disk NAME is the platform's to choose, so `no_acl` cannot be the only
switch.** Laravel Cloud mounts a bucket under a disk name given in its own UI
(`app`, in this deployment), and nobody can add a key to an array that is not
in this tree. `R2Writes::wants()` therefore attaches the ACL-stripping
middleware for a disk carrying `no_acl` OR one whose ENDPOINT host is
`*.r2.cloudflarestorage.com`. The key stays the documented switch and the one
to write; the endpoint is the net. Harmless in that direction — R2 rejects an
ACL outright and a modern AWS bucket has ACLs disabled — so no bucket on that
endpoint wants the header being dropped. `config('cfb.upload_disk')` is still
the one env var that chooses which disk is used.

**`php artisan cfb:uploads:doctor`** answers, in one screen, what this
repository cannot: the resolved upload disk and Livewire's branch, which of
`AWS_URL` / `AWS_BUCKET` / `AWS_ENDPOINT` / `AWS_ACCESS_KEY_ID` are set (names,
never values — and which are set in the ENVIRONMENT but missing from the
config), the disks this app actually defines, whether the public URL is a
custom domain, the checksum mode as the CLIENT reads it, and whether
`r2.no-acl` is on that client. It never dies of the disease: a disk that
cannot be built is reported, and `--probe` is skipped rather than throwing. `--probe` writes a 12-byte object, reads it
back, HEADs its public URL (which is what tells you `AWS_URL` and the bucket's
public access are right) and deletes it — it WRITES to whatever bucket the
environment names, so it prints the disk and bucket name and refuses outside
production unless `--force`. Run it on Laravel Cloud after a deploy; a CORS
policy allowing PUT from the app origin is still Cloudflare's to hold.
- **`league/flysystem-aws-s3-v3` is a separate package** and was not installed —
  `aws/aws-sdk-php` was only there for Cloud's queue driver. Without the adapter
  `Storage::disk('r2')` throws.

**On Cloud, Livewire's temp disk matters too.** A Filament upload writes to the
temporary disk on one request and moves the file on a SECOND, which can land on
a different container — `LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK` has to point at the
bucket or uploads fail intermittently, looking like a flaky browser rather than a
topology problem.

**`Storage::fake()` cannot test a URL.** It replaces the disk definition with a
local one, taking the configured public URL with it. Assertions about what an
asset URL looks like configure a bucket-shaped disk with dummy credentials
instead — `url()` is string building and touches no network.

## Mail: branded, queued, and budgeted

**A local .env that copies production values can SEND REAL MAIL and write to
the REAL R2 bucket.** The mailer credentials and bucket keys are live; a
`pickem:remind` run against seeded dev data with `MAIL_MAILER=cloudflare`
mails whatever addresses the fixtures hold. Local stays `MAIL_MAILER=log`
and `UPLOAD_DISK=public` unless a test of the real transport is the explicit
point.

Cloudflare Email Service, through Laravel 13's first-party `cloudflare`
transport — an API rather than SMTP, so a rejection comes back as a body naming
the address and the reason instead of a numeric code, and a newsletter drain is
one POST per message rather than one SMTP conversation per message. Templates are
Laravel's own published mail views, restyled — that buys CSS inlining and
client-tested table markup, which is most of the work in an HTML email.

**The Brevo `smtp` mailer stays configured on purpose.** Cloudflare Email Service
reached public beta in April 2026, and with the credentials still in the
environment `MAIL_MAILER=smtp` is a one-variable rollback rather than a deploy.

Two things about the Cloudflare transport, both verified in the framework source
rather than assumed: it posts `getHtmlBody()` VERBATIM as a JSON field, so the
templates render exactly as they did over SMTP; and `getCustomHeaders()` passes
everything through except a small bypass list that does not include
`List-Unsubscribe` — so Gmail's own unsubscribe control survives the move.

**The daily budget starts LOW (100) here, and that is the opposite of what it
looks like.** Cloudflare gives a new account a deliberately conservative daily
quota and raises it as sending reputation builds, so the first newsletter is the
run most likely to meet a ceiling. `ThrottleMail` releases rather than fails —
and a release still burns an attempt, so the sender jobs carry `$tries = 5`;
that is what makes "anything over the budget arrives tomorrow instead of
erroring" true. At a worker's default `--tries=1`, the first release would
delete the job instead of delaying it.

- **The mark in an email is a PNG, never the inline SVG.** Gmail strips `<svg>`
  entirely, so `x-brand.mark` cannot be reused; the header is
  `Brand::asset('icon-192')` as an `<img>` beside HTML text. `AuthMailTest`
  asserts the rendered mail contains no `<svg`, because the failure is silent
  and in one client.
- **The theme CSS is `file_get_contents`, not Blade.** It cannot call `Brand`,
  so anything the admin can retint is an inline `style` on the Blade component
  instead. Buttons are the app's action BLUE rather than Lager — white on Lager
  is about 2:1, and the app already decided it has one action color.
- **The framework's `ResetPassword` and `VerifyEmail` are not queued**, so they
  send inside the web request — free against `log`, a visible stall behind real
  SMTP. Both are overridden on `User` with `ShouldQueue` versions rather than
  restyled via `toMailUsing()`, which would not have moved them off the request.
  Both reproduce the framework's own URL signature, so `password.reset` and
  `EmailVerificationRequest` needed no changes.
- **Transactional mail carries no unsubscribe and no throttle.** A password reset
  is not a list, and an unsubscribe control on it invites turning off the one
  email that gets an account back.
- **The verification reminder ARMS the purge.** `cfb:verification-reminders`
  (daily 07:00, riding the followed-news wake, tracked under ledger key
  `verification-reminders`, `--dry` supported) warns never-verified accounts at
  day 11 of `User::VERIFICATION_GRACE_DAYS` (14) and stamps
  `verification_reminded_at`. `User::prunable()` — User rides both existing
  `model:prune` entries beside `FeedRun` — refuses anyone unwarned or warned
  under 3 days ago, so a mail outage PAUSES deletion rather than breaking the
  "3 days" the mail promised. Admins are never pruned; the FK-less
  notifications rows are cleaned in `pruning()`.

**The daily budget exists because Brevo's 300/day is SHARED** between marketing
and transactional. An unthrottled blast can spend the allowance and leave a
password reset with nowhere to go — which reads as an auth bug, not a mail one.
`ThrottleMail` mirrors `ThrottleEspn` (check the limiter, RELEASE the job, never
sleep) against `MAIL_DAILY_BUDGET`, set below the provider's ceiling so the
headroom belongs to transactional. It counts BEFORE the send: a message that
throws still consumed the allowance.

**`now()->addDay()->diffInSeconds()` is NEGATIVE 86400.** Carbon 3 made the diff
methods signed, so that idiom — the obvious way to say "a day" — expires the
limiter key the instant it is written, every attempt reads zero, and the throttle
silently permits everything. It fails OPEN, which is the worst direction for a
guard protecting somebody else's password reset. The window is a spelled-out
constant.

**`Voice::line()` must be passed `for: $user` in anything queued.** It falls back
to `auth()->user()`, which is null in a job — so a missing argument does not
error, it renders the PG-13 line to everybody regardless of what they chose. The
test for it deliberately does NOT `actingAs` the recipient, because that would
make the fallback resolve correctly by accident and pass while the bug was there.

**Unsubscribe is a signed route outside the auth group**, answering GET and POST.
Somebody who wants the emails to stop is the least likely person to log in to do
it, and RFC 8058's one-click arrives as a POST with no session — it must return a
bare 200, since a redirect or a rendered page makes the client report a failure.
`List-Unsubscribe` and `List-Unsubscribe-Post` are what make Gmail and Apple Mail
show their own control, which is the largest deliverability lever we hold.

**A time-dependent fixture fails one day a week.** `PlayerPageTest` set a game
log fetched "an hour ago" and called it fresh — true Sunday to Friday, false on
Saturday, where the poll window is 15 minutes. Pin fixtures to a value that holds
under the TIGHTEST window, not the usual one.

## The weekly loop: two waves, two claims, three channels

Shipped 2026-08-22. Three sends, all riding plumbing that already existed.

**Pick reminders** — `pickem:remind`, every fifteen minutes 08:00–23:45 in
season. Two waves off the same sweep: `remind` a day before the next open
kickoff, `last_call` ninety minutes before it, each with its own stamp on
`slates` (`picks_reminded_at`, `last_call_sent_at`). A slate is stamped even
when nobody was due, the `games.kickoff_alert_sent_at` discipline — "checked,
nothing to send" must not become "retry forever" at that cadence.

The anchor is `Slate::nextKickoff()`, not `slateDeadline()` and not
`firstKickoff()`. The commissioner's deadline is when an unpublished slate
forfeits to the standard card; players lock game by game at kickoff. And the
FIRST kickoff stops being anybody's deadline once the noon games start, while
the late card is still pickable — anchoring there dropped the whole slate out
of the window the moment its earliest game began.

Wave two is suppressed when wave one fired inside `LAST_CALL_SUPPRESS_HOURS`,
so a late-published card does not produce two messages in twelve hours.

**Results** — dispatched from `SettleSlate`'s claim, the only once-ever
signal in that path, and dispatched as an ID because the in-memory `$slate`
is stale from that line onward (the claim is a query-builder update, so
`status` still reads prelim). `AnnounceSlateResults` takes its OWN claim on
`results_announced_at` before building the batch.

**Why two claims.** `settled_at` claims the money and
`results_announced_at` claims the noise. A queue retry re-runs the whole
fan-out, so without the second claim every entrant is mailed twice; and a
botched announcement is repaired with `pickem:announce --slate=<id>`, which
clears that stamp and replays, while payouts stay keyed and spent. Nothing
in the announcement path can reach the wallet.

**The audience roots in `group_members`**, never `slate_entries` — for both
the reminder and the "you missed it" half of results. An entry row is
created lazily on the first pick, so a member who picked nothing is invisible
to any query rooted there, and is precisely who both messages are for.

**Channels per moment:**

| | mail | push | database | vonage |
| --- | --- | --- | --- | --- |
| Pick reminder | ✅ verified + `pickem_notify_opt_in` | ✅ | ✗ stale after lock | behind `PICKEM_REMINDER_SMS`, off |
| Results (entrant) | ✅ | ✅ | ✅ | ✗ |
| Results (missed it) | ✗ never | ✅ | ✅ | ✗ |

Mail on the pick'em list is its own consent (`pickem_notify_opt_in`, its own
`List-Id`, and the signed unsubscribe names the list) — somebody may want
their reminder and not the Sunday digest.

**The mail budget is one bucket.** The weekly digest and the results
announcement are both bulk; the digest moved from Sunday 08:00 to TUESDAY
08:00 so they do not share a day and release each other's tail into tomorrow.
Tuesday is also the pick'em week's turnover.

**Never resolve Pennant in a sweep.** The reminder mirrors
`config('cfb.pickem_open')` the way `pickem:preflight` does — the database
driver persists a row per resolve, so `Feature::for($user)` inside a loop
writes a row per user per run.

## Web push: VAPID keys, and the subscription is the consent

Push rides `laravel-notification-channels/webpush` (over `minishlink/web-push`;
`ext-gmp` speeds the signing but openssl suffices — check the Cloud runtime
when sends feel slow). `php artisan webpush:vapid` generates the key pair into
the env: the PUBLIC key ships to the browser inside Blade via
`config('webpush.vapid.public_key')`, the PRIVATE key signs every send and is
a real secret, and ROTATING them silently orphans every existing subscription
— treat them like a signing cert. They must exist in the Cloud env before the
first deploy that sends.

There is deliberately NO push consent column. A `push_subscriptions` row can
only exist through an explicit permission grant on a device, so the
subscription IS the consent, device-scoped like the install itself: the
Account switch manages this device's row, `whereHas('pushSubscriptions')` is
the send gate, and no second flag can drift out of agreement with the
browser. The permission prompt is spent the moment it shows — every ask lives
inside a real tap (Account's switch, Home's standalone-only nudge), never on
load.

`cfb:kickoff-alerts` sweeps every five minutes across a fifteen-minute
lookahead, confined to the live window the score tier already keeps awake and
season-gated with it, so it adds no scale-to-zero wakes of its own. The
per-game `kickoff_alert_sent_at` stamp is what makes the overlapping window
send once — and a game with zero reachable followers is stamped too, so
"checked, nothing to send" can never become "retry forever". `--dry` reports
the would-send set without sending or stamping.

## SMS: the one thing that could not be consolidated

Cloudflare has no SMS product — their own Workers docs demonstrate calling Twilio,
which is the answer. So SMS is Vonage, through
`laravel/vonage-notification-channel`, which is the channel Laravel's own
notification docs use and therefore drops into the existing `Notification`
classes as one entry in `via()`.

**The provider barely affects the cost; the CARRIER does.** Since February 2025
US carriers block unregistered numbers outright, so A2P 10DLC registration is
mandatory whoever you use: ~$20 one-time, $1.50-$10/mo per campaign, ~$1.15/mo
for a number, and a $0.003-$0.005 surcharge per message on top of Vonage's
$0.0079. Vonage and Twilio are the same per message; Telnyx is ~35% cheaper.
Choose for how well it disappears into Laravel, because that is the only axis
with real variance. An unapproved number does not fail loudly — messages simply
never arrive.

**Consent is three separate claims, and they fail differently:**

- `sms_opt_in` defaults to FALSE, unlike `newsletter_opt_in`. Signing up for a
  football app can fairly be read as wanting email about football; it cannot be
  read as handing over a phone.
- `phone_verified_at` is not consent, it is identity. One mistyped digit is a
  stranger's phone, and unlike a bounced email they experience it as spam from a
  company they have never heard of. The number is NOT stored until a code proves
  it — writing it first would let anybody park a stranger's phone on their own
  account.
- `sms_opted_in_at` survives an opt-out. It records that consent once happened,
  which stays true afterwards and is what a carrier asks to see when vetting the
  campaign.

The gate lives on `User::routeNotificationForVonage()`, not in each `via()`, so
a new notification cannot forget it — Laravel skips a channel whose route is
falsy, so a user without consent is not an error, they are simply not on that
channel and still get the mail.

**Phone numbers are stored E.164 and only E.164.** An inbound STOP arrives as a
number and nothing else; if the carrier's format and ours differ by a character
the opt-out matches no user and we keep paying to text somebody who told us to
stop. `App\Support\PhoneNumber` normalizes, and REFUSES to guess — a number it
cannot parse is rejected at the form, because a guessed country code is a
stranger's phone.

**The STOP webhook only ever turns SMS OFF, and that is its whole security
model.** It is unauthenticated, because an inbound webhook has no session. Rather
than defend a signature, it is built so forging it is pointless: STOP is
honoured, START is not, so the worst a forged request achieves is what the user
could have asked for anyway. Turning SMS back on requires signing in — an
opt-out must be easy and an opt-IN must be provably the account holder, which is
what consent means. It matches on the WHOLE trimmed message, so "don't stop" is
not an opt-out.

**Vonage's send API returns success for a message the carrier will drop.**
`status 0` means accepted and billed, not delivered — so the delivery-receipt
webhook (`webhooks/sms/status`, required on a Vonage application anyway) is the
only place the truth appears. An unregistered 10DLC campaign shows up there as
`rejected`, which is the failure shape worth recognising: accepted upstream,
charged, silently never arriving. It LOGS and changes no user state: a receipt
describes one message, most non-delivery is transient, and unverifying a number
on a single expiry would quietly disable a channel somebody consented to. Acting
on receipts needs a message log and a threshold across several of them.

`ThrottleSms` is the third of its kind after `ThrottleEspn` and `ThrottleMail`,
and the first where the ceiling is MONEY rather than somebody else's rate limit:
a loop that would merely be rude against the ESPN feed is a bill against this
one. The verification code carries no daily budget — it is transactional, like a
password reset — so a per-USER rate limit on the form is the only thing between
a form and an invoice. Per user, never per number: keyed on the number, somebody
could walk a range and use us as a free SMS cannon.

## Releases: VERSION is the stamp, the tag is `v` + VERSION, and every merge is one

The app runs whatever number is in `VERSION` at the repository root —
`4.0.0-beta.1`, no `v` — and the git tag for that build is `v` plus the file.
`App\Support\Release` reads it (null when the file is missing, blank or not a
version; the screens then print nothing, never a number nobody chose), and it
shows in two quiet places: the last line of Account, and the last line of the
desktop avatar menu. Nothing asks git at runtime: the deployed image does not
carry `.git`, and Cloud injects no commit or tag variable, so the version has
to travel IN the repository.

### The numbers

Semantic versioning, read the way this project actually ships:

- **`4.0.0-beta.N` through the beta.** Every merge to main bumps N. The
  hyphen is semver's pre-release marker, and GitHub badges those releases
  "Pre-release" rather than "Latest".
- **`4.0.0` when the beta is over.** A human decision: edit `VERSION` in a
  pull request (see below). Nothing bumps out of a pre-release on its own.
- **After that, PATCH by default.** A merged PR is a deploy and is usually
  small, and a dozen merges in a September week is a dozen patches — that is
  what patch numbers are for. `4.0.11` is not embarrassing; it is a count.
- **MINOR when a reader would notice.** A new screen, a new mode, a change to
  what a group can do. Also a decision made in the pull request.
- **MAJOR is a rebuild.** v3 lives on the `production` branch; this is v4.
  Never automatic.

**How to choose a number: edit `VERSION` in the pull request.** The Release
workflow tags whatever number it finds there untagged, as-is, with no bot
commit. That is the whole override mechanism — a minor, the `4.0.0` cut, a
`4.1.0-rc.1` — and it is a file in the diff rather than a label, so it is
reviewed with the change and survives a squash. Leave the file alone and the
bot takes one step: `beta.N+1` while the version is a pre-release, `PATCH+1`
once it is not.

### The moving parts

- **`VERSION`** — the stamp. `config('cfb.version_file')` names it, so
  `ReleaseTest` can point `Release` at a fixture.
- **`.github/workflows/release.yml`** — runs on every push to `main`,
  serialized (`concurrency: release`, so two RUNS never race for one number),
  and asks one question: is `v<VERSION>` already a tag?
  - No → a pull request chose it. Tag `HEAD` as-is.
  - Yes → bump with the script, commit `Release vX`, tag that commit.
  - Either way, `gh release create --generate-notes` writes the GitHub
    Release from the merged PR titles since the previous tag, and, when the
    `LARAVEL_CLOUD_DEPLOY_HOOK` secret exists, POSTs Cloud's deploy hook with
    `commit_hash=` the tagged commit.
  - A re-run on a commit that already carries its tag does nothing.
- **`.github/scripts/push-release.sh`** — the push and the tag. Concurrency
  serializes runs, NOT merges: a merge landing between checkout and push
  moves `main`, and a bare `git push origin HEAD:main` was rejected and died
  before tagging — 9 of 21 runs on 2026-11-16. The script fetches `main`,
  rebases the one Release commit onto it and retries (five attempts), then
  tags the commit that actually landed. Two clean exits tag nothing: a rebase
  that conflicts on `VERSION` (a later pull request chose a number — the next
  run tags it), and a bump `main` already carries (an earlier run released
  it). It writes `released=true|false` to `$GITHUB_OUTPUT`, and the notes and
  deploy steps run only on `true`, because `gh release create` on a missing
  tag would mint one at `main`'s tip. Never `--force`: a tag that already
  exists fails the run rather than moving. `ReleaseTest` drives every branch
  against a throwaway bare repository.
- **`.github/scripts/next-version.sh`** — the only place a number is
  computed. Pre-release → last number +1; release → patch +1; anything else
  exits non-zero and prints nothing. `ReleaseTest` drives it through
  `Process::run`, so the ladder is tested even though Actions is not.
- The bot commits as `github-actions[bot]` with `GITHUB_TOKEN`, and GitHub
  never starts a workflow from a push made with that token, so it cannot
  loop. The repository's default token is read-only; the workflow's own
  `permissions: contents: write` is what lets it tag. `main` carries no
  branch protection today — add any, and the bot needs a bypass.
- **It is a tagger, not CI.** It does not run the suite (which needs MySQL
  and Flux Pro credentials); `php artisan test` before merging is still the
  gate, exactly as before.

### Deploys, and the one switch to flip

Cloud's **push-to-deploy** is on, so today a merge deploys the merge commit
and, when the bot then bumps, the bot's push deploys again with the number on
it — two deploys for a bumped merge, one for a PR that chose its own number.
Harmless (zero-downtime, ~a minute each) but wasteful, and the first deploy
briefly wears last release's stamp. The clean shape is **one deploy per
merge, at the tagged commit**, and it is a five-minute switch:

1. Cloud → the production environment → Settings → Deployments → enable
   **Deploy hook** and copy the URL.
2. GitHub → repository → Settings → Secrets and variables → Actions → **New
   repository secret** named `LARAVEL_CLOUD_DEPLOY_HOOK`, value the URL.
3. Back in Cloud's Deployments settings, turn **push-to-deploy OFF** — in the
   same sitting, or every merge deploys twice and then a third time from the
   hook.

From then on the workflow is the deployer: tag, then `POST
<hook>?commit_hash=<tag's commit>`. Nothing about the build changes; Cloud
still pulls the commit and runs its own build and deploy commands.

### The first tag, walked through

There is nothing to type for it. Merging the pull request that added
`VERSION` (saying `4.0.0-beta.1`) pushes to `main`, the Release run starts,
finds no `v4.0.0-beta.1` tag, and tags the merge commit with it. Watch it:
GitHub → **Actions** → "Release" → the run's log says which branch of the
decision it took. Then GitHub → **Releases** shows `v4.0.0-beta.1` with a
"Pre-release" badge and the generated notes, and → **Tags** lists the tag.
Locally:

```
git switch main && git pull --tags      # tags are fetched separately from commits
git tag --sort=-v:refname               # newest first
git tag -n1 v4.0.0-beta.1               # the tag and its message
git describe --tags                     # the nearest tag to HEAD, plus distance
git log v4.0.0-beta.1..v4.0.0-beta.2 --oneline   # what shipped between two
```

What the bot did, so it can be done by hand when it has to be (a run that
failed to push, a hotfix tagged outside `main`):

```
git tag -a v4.0.0-beta.1 -m "Release v4.0.0-beta.1"   # -a: ANNOTATED — a real object with author, date, message
git push origin v4.0.0-beta.1                         # tags are not pushed with commits; name it
git push origin --delete v4.0.0-beta.1                # undo, if it went on the wrong commit
```

A tag is a name for exactly one commit. Annotated (`-a`) is the only kind to
use for a release: a lightweight tag is just a pointer and carries no record
of who made it or when, and `git describe` ignores lightweight tags by
default. Never move a tag that has been pushed — cut the next number instead.

The second merge is the interesting one. `VERSION` still says `4.0.0-beta.1`,
that tag exists, so the bot bumps to `4.0.0-beta.2`, commits "Release
v4.0.0-beta.2", tags it, and the Releases page lists the PRs between the two.
When the beta is over, open a pull request that changes `VERSION` to `4.0.0`
— that merge is tagged `v4.0.0`, badged "Latest", and every merge after it
counts patches.

If a run goes red because somebody merged while it was pushing, nothing is
lost: `VERSION` on `main` still names the taken number, so the next merge's
run bumps from it — or re-run the failed job.

## Commands

```
# ALWAYS raise the memory limit for a multi-season migrate. Memory accumulates
# across steps in one process and PHP's CLI default is 128M — it dies partway
# through with a fatal, not an error the command can report. --resume picks up
# from sync_runs, so nothing is lost, but it costs a restart.
php -d memory_limit=1024M artisan cfb:migrate --from=2021 --to=2026
php artisan cfb:migrate --resume                  # after an interruption
php artisan cfb:migrate --summaries               # opt in to the slow pass

php artisan cfb:sync --year=2025 [--only=step]    # reference data + standings
php artisan cfb:games --tier=live|today|current|recent|season
php artisan cfb:players [--only=rosters|stats] [--team=61]
php artisan cfb:summaries --missing [--year=2025] # box scores, 1 req/game
php artisan cfb:coaches [--missing|--current]     # careers + tenures, 2+2N req/coach
php artisan cfb:aggregate                         # season totals, 0 requests
```

**`php artisan cfb:brand:splashes` belongs in Cloud's deploy commands.** The
iOS launch-screen set is stored under a fingerprint of the ink, the icon and
`Brand::SPLASH_REVISION` — a constant in the code. A BrandSetting save
re-renders it, but a deploy that moves the fingerprint (a bumped revision, a
new shipped icon) saves nothing, so until this ran the first reader on each
size paid for the render. It is idempotent: an unchanged brand writes nothing,
and every other fingerprint's folder is swept. It runs INLINE, not queued — a
worker still on the previous release would compute the old fingerprint and
sweep the new set. It never fails a deploy: a size the icon cannot render, or
an upload disk that throws, is a warning naming what failed and the exit is 0
(`--strict` makes it non-zero for a manual run). It never stores a stand-in.
Trade-off: if Cloud runs it while the previous release still serves, that
release's readers re-store their old folder on the request path, and it sits
there until the next run sweeps it.

The pick'em loop's own commands, all DB-only and all safe to dry-run:

```
php artisan pickem:remind --dry                   # who would be nudged, stamps nothing
php artisan pickem:remind --wave=last_call        # one wave rather than both
php artisan pickem:announce --slate=42 --dry      # what a replay would re-send
php artisan pickem:announce --slate=42            # clears results_announced_at, replays
```

`pickem:announce` refuses a slate that has not settled. It is a repair for
the ANNOUNCEMENT, never a settle button: payouts are keyed and `settled_at`
is untouched by anything it does.

Folding private groups into one survivor is `pickem:merge-groups`, and it
is IRREVERSIBLE — the folded groups are deleted with their slates, picks,
entries, invites, Talk posts and icons (XP and Tallboys stay; those weeks
leave History and the weeks-played count behind the Tallboy milestones).
Snapshot the database first, and read the dry run before the real one:

```
php artisan pickem:merge-groups                   # every private group, with its code
php artisan pickem:merge-groups WDSQVFOX --from=AAAA1111,BBBB2222 \
    --mode=woodshed --ledger=fresh --dry          # the whole plan, nothing written
php artisan pickem:merge-groups WDSQVFOX --from=AAAA1111,BBBB2222 \
    --mode=woodshed --ledger=fresh --force        # production refuses without --force
```

`--mode` (classic, tiered, woodshed or keep) and `--ledger` (fresh or keep)
are required on every run. `fresh` re-marks the survivor's settled slates as
exhibitions so its season table starts at 0–0 — the one sanctioned rewrite
of that flag. It refuses while any slate in the set is published or prelim,
so its window is settle-to-publish: run it on a Monday, and never within a
few minutes of the top of the hour, when the publish and settle sweeps run.
Every member of the survivor gets `GroupsMerged` (inbox always, mail to
verified addresses, push where subscribed), and the real run prints and
logs a JSON record of every id it changed, the flipped slates included.

**A seed is not finished when `cfb:migrate` exits.** Its `rosters` and `stats`
steps QUEUE `SyncTeamSeason` jobs rather than running inline, and seeding
completed games trips the just-final branch in `SyncGames::store()`, so a
six-season run leaves ~4,800 summary jobs on `live` and ~1,600 roster jobs on
`default`. With no worker running, the command reports success and exits 0
while those tables stay empty — the same "looks done, did nothing" shape as a
403. Start workers, then let the queues drain:

```
for i in $(seq 1 12); do
  php -d memory_limit=512M artisan queue:work --queue=live,default \
      --memory=200 --stop-when-empty &
done
```

`--stop-when-empty` is for DRAINS only, never for a steady-state worker: a
job ThrottleMail releases with a delay leaves the queue momentarily empty,
the worker exits, and the released job is abandoned until something starts a
worker again. The mail path's whole retry design assumes a worker that stays
up.

## The Pick'em flip is a config change, and it needs a purge behind it

`Feature::define('pickem', ...)` reads `config('cfb.pickem_open')`, which reads
`PICKEM_OPEN`. False keeps the real surfaces to admins and everybody else on
the coming-soon screen; true opens them to every signed-in user. It lives in
config rather than in the closure so launch is an environment change with an
instant rollback, and so the preflight can REPORT the flag's state without
resolving Pennant — which would persist a row as a side effect of asking.

```
php artisan pickem:preflight        # readiness; non-zero while anything blocks
# set PICKEM_OPEN=true
php artisan config:clear
php artisan pennant:purge pickem    # REQUIRED — see below
```

> Launch-hardening note (2026-08-24): the chrome and launch copy no
> longer resolve Pennant at all — Navigation, the Home teaser, the guest
> pitch and the tour all read the config mirror directly, so the flip
> reaches them purge-free. The purge remains REQUIRED while the ROUTES
> still ride `EnsureFeaturesAreActive`; once `PENNANT_STORE=array` lands
> in production (runbook step 5 — both flags are config-derived), delete
> the purge line from this checklist.

**The purge is not optional.** Pennant's database driver PERSISTS every
resolved value, so the closure runs once per user and the answer is read from
a `features` row after that. Flipping the config reaches nobody who has
already loaded a page: they keep the false stored for them, and the launch
silently does nothing for exactly the people who were already here. The
preflight's `Stored flag values` row counts those rows and prints the purge
command; `PickemPreflightTest` pins the whole sequence.

The preflight checks what has to be TRUE underneath the flag, not the flag
itself: a week resolved from the calendar (never a hardcoded season), an open
public room with a published slate for EVERY mode, at least fifteen lined
games in the Saturday window (a game with no posted line can never publish),
the league clock, and the three sweeps — `pickem:publish-slates`,
`pickem:settle`, `pickem:open-lobbies` — actually registered. A flag opened
over an unstocked lobby lands a new user in an empty room, which is the one
first impression that cannot be taken back.

The `Group slates` row is the one that looks past the lobby: every private
group with no slate for the active Saturday that CANNOT have one, named, with
its viable count against its mode's size. A group never downsizes, so on a
thin card the deadline sweep correctly publishes nothing and leaves no draft
behind (CFB-170); this row is where an operator sees that, because the
sweep's own console line scrolls off with the run.

It never writes, never stocks anything, and never flips the flag.

## The practice window

`pickem_settings.counts_from` is the first Saturday whose slates COUNT.
Every slate published for an earlier Saturday is stamped `exhibition` —
real picks, real grading, real XP, no season credit — which is how a launch
rehearses in front of real people. Set it on the Pick'em Settings page
before the Saturday it names; blank means no practice window and every
slate counts, which is the normal state of a season.

A DATE, never a week number: ESPN's Week 1 can hold two Saturdays. The flag
is written ONCE, by `PublishSlate::force()` — the one door every publish
comes through, the commissioner's button, the deadline fallback and a
room's spawn alike — so moving the window afterwards never rewrites a week
people already played. The season ledger is the three readers that leave an
exhibition off: the clubhouse's season table, its "no history yet" gate,
and the group card's wins badge. Everything else (the week's own standings
and winner, XP, History, the Monday payoff) treats a practice week as the
real week it was, and the settled notification says which it was. The
preflight's `League clock` row prints the window, or says there is none.

`--env=testing` does NOT switch databases — there is no `.env.testing`, so
artisan loads `.env` and `migrate:fresh --env=testing` drops the DEVELOPMENT
database. phpunit.xml's `<env>` block applies to PHPUnit runs only. Validate
schema changes with `php artisan test`, never by rebuilding the dev database.
