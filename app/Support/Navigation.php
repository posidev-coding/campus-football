<?php

namespace App\Support;

/**
 * The app's information architecture, in one place.
 *
 * Two levels, and the split is deliberate:
 *
 *   AREAS are the bottom tab bar — a small, fixed set of places the app is
 *   "in". They never change as you move around inside one.
 *
 *   SECTIONS are the scrolling strip at the top, and they belong to the
 *   current area. They change completely when the area does.
 *
 * Before this, both navs listed the same nine sections, so the bottom bar and
 * the top strip were largely the same control rendered twice — and the header
 * above them spent 56px on a brand mark, a search icon and an avatar that the
 * tab bar can carry instead.
 *
 * Some overlap between the two levels is fine and sometimes intended: an area's
 * landing route usually appears as its own first section, because "Scores" is
 * both where the Scores area starts and a thing you navigate back to.
 *
 * The fifth area is Picks — the slot Search gave its tab up for, claimed ahead
 * of Pick'em shipping so the destination, the tour stop and the muscle memory
 * exist before the product does. The tab bar sizes itself from the count
 * rather than hardcoding it, which is what made the addition a one-entry
 * change.
 *
 * AREAS are not quite TABS. While the bowl pick'em is open the bar reads
 * Home · Picks · Standings · Scores · Account (bowl-season-refresh.md,
 * checkpoint 2): League is still an area, so its pages keep their strip, its
 * filter keeps its memory and its views keep their bit, but it is `hidden`
 * from the bars. {@see tabs()} is what a bar renders; everything else asks
 * {@see areas()}.
 */
class Navigation
{
    /**
     * Memoized per request, keyed by who is looking. Navigation renders in
     * four chrome components on every page, and the structure only varies
     * by viewer. STATIC, so one Pest process leaks it between tests —
     * tests/Pest.php flushes it in beforeEach, the TeamGlance precedent.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $memo = [];

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     icon: string,
     *     route: string,
     *     routes: list<string>,
     *     sections: list<array{route:string, label:string, routes?:list<string>, more?:bool}>,
     *     guest: bool,
     *     hidden?: bool
     * }>
     */
    public static function areas(): array
    {
        return self::$memo[(string) (auth()->id() ?? 'guest')] ??= self::build();
    }

    /**
     * The areas a tab bar shows: all of them, except one marked `hidden`.
     *
     * @return list<array<string, mixed>>
     */
    public static function tabs(): array
    {
        return array_values(array_filter(
            self::areas(),
            fn (array $area): bool => ! ($area['hidden'] ?? false),
        ));
    }

    public static function flush(): void
    {
        self::$memo = [];
    }

    /** @return list<array<string, mixed>> */
    private static function build(): array
    {
        /*
         * WHILE THE BOWL PICK'EM IS OPEN the Picks tab IS the bowl screen and
         * nothing else (bowl-pickem.md, slice 9): it points at /bowls, /bowls
         * and /bowls/{code} light it, and the strip is gone — its four chips
         * are doors to a weekly game that is dark. The Standings tab joins
         * it and League steps out of the bars. Asked once per build, and
         * the config half is asked first (App\Support\Bowl), so the regular
         * season spends no query here. Closed, every key below is exactly
         * what it was before the slice.
         */
        $bowl = Bowl::isOpen();

        $areas = [
            [
                'key' => 'home',
                'label' => 'Home',
                'icon' => 'home',
                'route' => 'home',
                // News has no section strip to live in anymore, so its tab
                // lighting comes from being listed here; the screen itself is
                // reached through Home's "More" link. Search folded into Home
                // when it lost its tab — the bar at the top of Home IS the
                // search experience now, and /search survives only for deep
                // links and shared URLs.
                // `article` rides along so reading a story keeps Home lit, the
                // same way a game page keeps Scores lit. `get-app` is reached
                // from Home's install banner (and Account's row), so Home
                // staying lit is the honest answer to "where am I".
                'routes' => ['home', 'news', 'search', 'article', 'get-app'],
                /*
                 * No sections. "For You" and "News" made a two-tab strip whose
                 * first tab was the screen you were already on, and the search
                 * bar now claims that row of the viewport instead.
                 */
                'sections' => [],
                'guest' => true,
            ],
            [
                'key' => 'scores',
                'label' => 'Scores',
                'icon' => 'calendar-days',
                'route' => 'scoreboard',
                // A game belongs to Scores: you got there from a scoreboard and
                // that is the tab that should stay lit.
                'routes' => ['scoreboard', 'game'],
                /*
                 * No sections. Bowls and the playoff are entries at the end of
                 * the week scroller rather than a separate screen — ESPN
                 * publishes them as part of the same season and that is where
                 * a reader scrolls to find them. With one screen in the area
                 * the strip would be a single tab, which is chrome, not
                 * navigation.
                 */
                'sections' => [],
                'guest' => true,
            ],
            [
                // The product's point takes the center of the five-tab bar:
                // Home and Scores keep their muscle-memory slots on the left,
                // League and Account stay right. "Picks" rather than
                // "Pick'em" — the short form is the nav label; the tab lands
                // on MY PICKS, and the product name lives on the screen.
                'key' => 'picks',
                'label' => 'Picks',
                'icon' => 'check-badge',
                'route' => $bowl ? 'bowl' : 'pickem.home',
                // Only routes that RENDER belong here — the permanent
                // redirects (picks.groups, picks.group) never paint a nav
                // to light.
                //
                // The bowl screen's two routes join the list only while the
                // bowl pick'em is open: closed, /bowls is an admin's rehearsal
                // or a "not open yet" page and lights no tab, as it always
                // has. That makes this list calendar-conditional for the two
                // bowl names — the same answer for a guest, a member and the
                // console's rollup, which is what ActivityArea needs of it.
                'routes' => [
                    'pickem.home', 'pickem.lobby', 'pickem.group', 'pickem.room', 'pickem.create', 'pickem.build', 'pickem.join', 'pickem.leaderboard', 'pickem.history', 'pickem.how',
                    ...($bowl ? ['bowl', 'bowl.group'] : []),
                ],
                /*
                 * Sections exist only inside the `pickem` flag: outside it
                 * the area is one coming-soon screen and a one-tab strip
                 * would be chrome, not navigation. History earns its slot
                 * because its prime moment — Sunday and Monday — is
                 * exactly when the lobby's inventory is emptiest.
                 *
                 * THE CONFIG MIRROR, never Feature::active(). This renders
                 * for every visitor in four chrome components, and Pennant's
                 * database driver pays a SELECT — plus a first-resolve
                 * INSERT — per resolve. The expression is byte-identical to
                 * the flag closure in AppServiceProvider, the same mirror
                 * PickReminders and pickem:preflight read; the flag itself
                 * still gates the ROUTES via EnsureFeaturesAreActive.
                 *
                 * A room or group visit lights MY PICKS, not the Lobby:
                 * a reader inside one is a seated member playing, and the
                 * Lobby chip is for the browse. The one exception a chip
                 * cannot show is walking from the Lobby into a room you
                 * just joined — which is the moment you stopped browsing.
                 *
                 * NO STRIP while the bowl pick'em is open, for an admin
                 * too: every chip here would land on /bowls.
                 */
                'sections' => (! $bowl && (config('cfb.pickem_open') === true || (bool) auth()->user()?->isAdmin())) ? [
                    ['route' => 'pickem.home', 'label' => 'My Picks', 'routes' => ['pickem.home', 'pickem.group', 'pickem.room', 'pickem.create', 'pickem.build', 'pickem.join', 'pickem.talk', 'pickem.how']],
                    ['route' => 'pickem.lobby', 'label' => 'Lobby'],
                    ['route' => 'pickem.leaderboard', 'label' => 'Leaderboard'],
                    ['route' => 'pickem.history', 'label' => 'History'],
                ] : [],
                'guest' => true,
            ],
            [
                'key' => 'league',
                'label' => 'League',
                'icon' => 'trophy',
                'route' => 'standings',
                // Teams, players and conferences are all "who's who", so they
                // keep League lit rather than dropping the tab bar's context.
                'routes' => [
                    'standings', 'rankings', 'teams', 'team', 'players', 'player',
                    'coach', 'conference', 'stats', 'recruiting',
                ],
                /*
                 * Team Stats and Player Stats were two sections answering one
                 * question, which spent two of six slots and made "stats" a
                 * place you had to guess at. They are now one screen with a
                 * Team/Players sub-toggle, and the freed slot went to Players —
                 * a player index, which the app did not have at all.
                 *
                 * `more` puts a section behind the strip's More menu rather
                 * than on its own chip (CFB-134): over 28 days to 2026-11-16
                 * Standings drew 14 member views and Rankings 4, while the
                 * Players, Stats and Recruiting indexes drew 1, 1 and 2 —
                 * unused at this scale, which is not the same as unwanted. The
                 * menu is on every League screen at every width, so nothing
                 * became harder to reach than one more tap.
                 */
                'sections' => [
                    ['route' => 'standings', 'label' => 'Standings'],
                    ['route' => 'rankings', 'label' => 'Rankings'],
                    // `routes` lights the section on detail pages inside it,
                    // the same way an area's `routes` lights its tab: a team
                    // page keeps Teams underlined.
                    ['route' => 'teams', 'label' => 'Teams', 'routes' => ['teams', 'team']],
                    // Same idea, and it fixes a real gap: `player` was in the
                    // area's routes but belonged to no section, so a player
                    // page lit League with the whole strip unlit.
                    ['route' => 'players', 'label' => 'Players', 'routes' => ['players', 'player'], 'more' => true],
                    ['route' => 'stats', 'label' => 'Stats', 'more' => true],
                    ['route' => 'recruiting', 'label' => 'Recruiting', 'more' => true],
                ],
                'guest' => true,
                // Out of the bars, not out of the app: every League page
                // answers at its own address, under its own strip.
                'hidden' => $bowl,
            ],
            [
                'key' => 'account',
                'label' => 'Account',
                'icon' => 'user-circle',
                'route' => 'account',
                'routes' => ['account', 'notifications'],
                /*
                 * The first strip this area has ever rendered. Notifications
                 * live here rather than behind a header bell because below
                 * `sm` there IS no header — a bell would be unreachable on a
                 * phone, which is where the notifications were tapped from.
                 *
                 * Signed-in only: a guest has no inbox, and a one-tab strip
                 * is chrome rather than navigation.
                 */
                'sections' => auth()->check() ? [
                    ['route' => 'account', 'label' => 'Account'],
                    ['route' => 'notifications', 'label' => 'Notifications'],
                ] : [],
                // Shown to guests too, pointing at sign-in — the tab bar is the
                // only navigation on a phone, so a signed-out visitor with no
                // Account tab has no way to sign in at all.
                'guest' => true,
            ],
        ];

        return $bowl ? self::forBowlSeason($areas) : $areas;
    }

    /**
     * The same areas in the order the bowl season's bar reads, with Standings
     * beside Picks. Its key is `board` because `standings` is already League's
     * route and its first section.
     *
     * @param  list<array<string, mixed>>  $areas
     * @return list<array<string, mixed>>
     */
    private static function forBowlSeason(array $areas): array
    {
        $areas = collect($areas)->keyBy('key')->put('board', [
            'key' => 'board',
            'label' => 'Standings',
            'icon' => 'chart-bar',
            'route' => 'bowl.standings',
            'routes' => ['bowl.standings', 'bowl.challenge'],
            'sections' => [],
            'guest' => true,
        ]);

        return array_map(
            fn (string $key): array => $areas[$key],
            ['home', 'picks', 'board', 'scores', 'league', 'account'],
        );
    }

    /**
     * The area the current request is in, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function currentArea(): ?array
    {
        foreach (self::areas() as $area) {
            if (request()->routeIs(...$area['routes'])) {
                return $area;
            }
        }

        return null;
    }

    /**
     * Sections for the current area.
     *
     * Empty when the area has one screen, or when the request is outside every
     * area (auth screens, for instance) — the strip renders nothing rather than
     * showing another area's sections.
     *
     * @return list<array{route:string, label:string}>
     */
    public static function currentSections(): array
    {
        return self::currentArea()['sections'] ?? [];
    }

    /**
     * Where an area's tab points.
     *
     * Account resolves to sign-in for a guest, so the tab is never a dead end.
     */
    public static function href(array $area): string
    {
        if ($area['key'] === 'account' && ! auth()->check()) {
            return route('login');
        }

        return route($area['route']);
    }

    public static function label(array $area): string
    {
        if ($area['key'] === 'account' && ! auth()->check()) {
            return 'Sign in';
        }

        return $area['label'];
    }

    public static function isCurrent(array $area): bool
    {
        return request()->routeIs(...$area['routes']);
    }
}
