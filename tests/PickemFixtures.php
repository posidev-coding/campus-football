<?php

use App\Actions\GrantWalletEntry;
use App\Actions\PublishSlate;
use App\Enums\ContestMode;
use App\Jobs\GradeGamePicks;
use App\Models\Contest;
use App\Models\Game;
use App\Models\GameOdd;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Season;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\User;
use App\Models\Week;
use App\Notifications\MemberMessageNotification;
use App\Services\Contests\PickGrader;
use App\Support\Bowl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/*
 * Shared pick'em fixtures, loaded from Pest.php so every Pickem*Test file
 * draws the same graph the same way. Plain global functions — defined ONCE
 * here; a test file redefining one is a fatal, which is the point.
 */

/** An admin — inside the `pickem` flag while the phase builds out. */
function pickemAdmin(): User
{
    return User::factory()->create(['admin' => true]);
}

/**
 * One pinned 2026 regular season and its week 1 — REUSED within a test,
 * because seasons carry a (year, type) unique and a test building several
 * slates would otherwise collide with itself.
 *
 * The season also gets its LAST week, Army–Navy week, far from the one under
 * test. SeasonFactory dates the season Aug 23 to Dec 13, so a season holding
 * week 1 alone made week 1 its final week — and the final regular week is
 * where CfbCalendar::postseasonInView() opens and the weekly pick'em goes
 * dark. Without it, every pick'em test ran in the postseason by accident.
 */
function pickemSeasonWeek(): array
{
    $season = Season::query()->where(['year' => 2026, 'type' => Season::REGULAR])->first()
        ?? Season::factory()->create(['year' => 2026, 'type' => Season::REGULAR]);
    $week = Week::query()->where(['season_id' => $season->id, 'number' => 1])->first()
        ?? Week::factory()->create(['season_id' => $season->id]);

    Week::query()->firstOrCreate(['season_id' => $season->id, 'number' => 15], [
        'name' => 'Week 15',
        'start_date' => '2026-12-06 00:00:00',
        'end_date' => '2026-12-12 23:59:59',
    ]);

    return [$season, $week];
}

/** A slate-eligible game: pinned SATURDAY kickoff inside the given week. */
function pickemGame(Season $season, Week $week, array $overrides = []): Game
{
    return Game::factory()->create(array_merge([
        'season_id' => $season->id,
        'week_id' => $week->id,
        'kickoff_at' => '2026-09-05 19:30:00',
    ], $overrides));
}

/** A current-phase line the suggestion engine can freeze. */
function pickemOdd(Game $game, array $overrides = []): GameOdd
{
    return GameOdd::create(array_merge([
        'game_id' => $game->id,
        'provider_id' => 58,
        'provider' => 'ESPN BET',
        'phase' => GameOdd::CURRENT,
        'spread' => -6.5,
        'favorite_team_id' => $game->home_team_id,
        'captured_at' => '2026-09-02 09:00:00',
    ], $overrides));
}

/**
 * The real shape of ESPN's 2026 opening week: ONE week row spanning
 * 8/22 → 9/8, games on TWO Saturdays (seven on 8/29, twelve on 9/5), and
 * nothing at all on the 8/22 the range opens with. Retunes the shared
 * season-week pair rather than minting its own, so it composes with every
 * other fixture inside a test.
 *
 * @return array{0: Season, 1: Week}
 */
function splitPickemWeek(): array
{
    [$season, $week] = pickemSeasonWeek();

    $week->update(['start_date' => '2026-08-22 04:00:00', 'end_date' => '2026-09-08 03:59:59']);

    foreach (range(1, 7) as $i) {
        pickemGame($season, $week, ['kickoff_at' => '2026-08-29 20:00:00']);
    }

    foreach (range(1, 12) as $i) {
        pickemGame($season, $week, ['kickoff_at' => '2026-09-05 19:30:00']);
    }

    return [$season, $week->fresh()];
}

/**
 * A contest inside a real group with a commissioner — the graph every
 * builder and publish test stands on.
 *
 * @return array{0: User, 1: Group, 2: Contest}
 */
function pickemContest(ContestMode $mode = ContestMode::Classic): array
{
    $commissioner = pickemAdmin();
    $group = Group::factory()->create();
    GroupMember::factory()->commissioner()->create([
        'group_id' => $group->id, 'user_id' => $commissioner->id,
    ]);
    $contest = Contest::factory()->create(['group_id' => $group->id, 'mode' => $mode]);

    return [$commissioner, $group, $contest];
}

/**
 * A complete, publishable DRAFT slate for the mode: full count, tiers per
 * spec, tiebreaker designated, and every row SEEDED the way AddSlateGame
 * seeds it — the half-pointed contest line, the book's number beside it,
 * and the provenance of both. Publish validates and commits; it copies
 * nothing.
 */
function pickemDraftSlate(Contest $contest): Slate
{
    [$season, $week] = pickemSeasonWeek();
    $slate = Slate::factory()->create(['contest_id' => $contest->id, 'week_id' => $week->id]);

    $engine = $contest->mode->engine();
    $tiers = [];

    foreach ($engine->tierSpec() ?? [] as $tier => $count) {
        $tiers = [...$tiers, ...array_fill(0, $count, $tier)];
    }

    foreach (range(1, $engine->slateSize()) as $i) {
        $game = pickemGame($season, $week);
        pickemOdd($game);

        SlateGame::factory()->create([
            'slate_id' => $slate->id,
            'game_id' => $game->id,
            'tier' => $tiers[$i - 1] ?? null,
            'position' => $i,
            'spread' => -6.5,
            'market_spread' => -6.5,
            'favorite_team_id' => $game->home_team_id,
            'odds_provider' => 'ESPN BET',
            'odds_captured_at' => '2026-09-02 09:00:00',
        ]);
    }

    $slate->update([
        'tiebreaker_slate_game_id' => $slate->games()->first()->id,
        'tiebreaker_metric' => 'combined_points',
    ]);

    return $slate->fresh();
}

/**
 * A published slate with two picking members — the graph every scoring,
 * settlement and payout scenario stands on.
 *
 * @return array{0: Slate, 1: User, 2: User}
 */
function pickemContestants(): array
{
    [$commissioner, $group, $contest] = pickemContest();
    $slate = pickemDraftSlate($contest);
    app(PublishSlate::class)->handle($commissioner, $slate);
    $slate = $slate->fresh();

    $alice = User::factory()->create(['handle' => 'alice', 'admin' => true]);
    $bob = User::factory()->create(['handle' => 'bob']);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $alice->id]);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $bob->id]);

    return [$slate, $alice, $bob];
}

/** Kick and score one slate game, then regrade it the way the events do. */
function pickemScore(Slate $slate, int $position, int $home, int $away, bool $final = false): void
{
    $game = $slate->games()->orderBy('position')->skip($position - 1)->first()->game;

    $game->update([
        'home_score' => $home,
        'away_score' => $away,
        'status' => $final ? 'post' : 'in',
        'completed' => $final,
    ]);

    (new GradeGamePicks($game->id))->handle(app(PickGrader::class));
}

/**
 * A wallet with something in it. Spotlight rooms cost a Tallboy, so any
 * fixture that seats somebody on the marquee shelf has to fund them first
 * — an empty wallet is a refusal now, which is the point.
 */
function pickemStocked(?User $user = null, int $credits = 1): User
{
    $user ??= User::factory()->create();

    if ($credits !== 0) {
        app(GrantWalletEntry::class)->handle($user, 0, $credits, 'test-stock');
    }

    return $user;
}

/*
 * ------------------------------------------------------------ Bowl Pick'em
 *
 * The postseason as ESPN files it: one POSTSEASON season row and ONE week
 * (number 1, "Bowls") holding every bowl and playoff game, Dec 13 to Jan 26.
 * Built beside the shared regular season, never instead of it.
 */

/** @return array{0: Season, 1: Week} */
function bowlPostseason(): array
{
    pickemSeasonWeek();

    $season = Season::query()->where(['year' => 2026, 'type' => Season::POSTSEASON])->first()
        ?? Season::factory()->create([
            'year' => 2026, 'type' => Season::POSTSEASON, 'name' => 'Postseason',
            'start_date' => '2026-12-13', 'end_date' => '2027-01-26',
        ]);

    $week = Week::query()->where(['season_id' => $season->id, 'number' => 1])->first()
        ?? Week::factory()->create([
            'season_id' => $season->id, 'number' => 1, 'name' => 'Bowls',
            'start_date' => '2026-12-13 00:00:00', 'end_date' => '2027-01-26 23:59:59',
        ]);

    return [$season, $week];
}

/**
 * A postseason game. Defaults to an Undercard-shaped bowl on a TUESDAY
 * night — a weekday kickoff, which no weekly reader would ever seat.
 */
function bowlGame(array $overrides = []): Game
{
    [$season, $week] = bowlPostseason();

    return Game::factory()->create(array_merge([
        'season_id' => $season->id,
        'week_id' => $week->id,
        'kickoff_at' => '2026-12-15 22:30:00',
        'note' => 'Myrtle Beach Bowl',
    ], $overrides));
}

/**
 * The bowl house and its bowl contest — found the one way the app finds it,
 * as the group that OWNS the season's Bowl contest (Group::scopeBowlHouse).
 * Never by kind: a Bowl Group shares the kind and owns no contest.
 *
 * @return array{0: Group, 1: Contest}
 */
function bowlHouse(): array
{
    $group = Group::query()->bowlHouse(2026)->first();

    if ($group === null) {
        $group = Group::factory()->bowl()->create();

        Contest::factory()->create(['group_id' => $group->id, 'season_year' => 2026, 'mode' => ContestMode::Bowl]);
    }

    return [$group, Contest::query()->bowlHouse(2026)->where('group_id', $group->id)->sole()];
}

/**
 * The bowl slate, PUBLISHED through the one publish door, with one game per
 * given tier. Each game carries the frozen line pickem:bowl-slate would
 * write (home favored) unless `$lined` is false.
 *
 * @param  list<int>  $tiers
 */
function bowlSlate(array $tiers = [6], bool $lined = true): Slate
{
    [, $week] = bowlPostseason();
    [, $contest] = bowlHouse();

    $slate = Slate::factory()->bowl()->create(['contest_id' => $contest->id, 'week_id' => $week->id]);

    foreach ($tiers as $i => $tier) {
        $game = bowlGame(['kickoff_at' => CarbonImmutable::parse('2026-12-15 22:30:00')->addDays($i)]);

        SlateGame::factory()->create([
            'slate_id' => $slate->id,
            'game_id' => $game->id,
            'tier' => $tier,
            'position' => $i + 1,
            'spread' => $lined ? -6.5 : null,
            'market_spread' => $lined ? -6.5 : null,
            'favorite_team_id' => $lined ? $game->home_team_id : null,
            'odds_provider' => $lined ? 'ESPN BET' : null,
            'odds_captured_at' => $lined ? '2026-12-08 09:00:00' : null,
        ]);
    }

    expect(app(PublishSlate::class)->force($slate->fresh()))->toBe([]);

    return $slate->fresh();
}

/**
 * A bowl slate game whose line has CLOSED, the way CloseBowlLine leaves it:
 * what is on the row is the closing line, and the Undercard's upset bonus is
 * paid against it. BowlMode pays no bonus before this stamp. `$line`
 * overrides what closed (a flipped favorite, a pick'em).
 */
function bowlClosed(SlateGame $slateGame, array $line = []): SlateGame
{
    $slateGame->update([...$line, 'line_closed_at' => now()]);

    return $slateGame->fresh();
}

/** The bowl pick'em open, two days before its first kickoff: one game per tier given. */
function bowlScreen(array $tiers = [6], bool $lined = true): Slate
{
    $slate = bowlSlate($tiers, $lined);

    test()->travelTo('2026-12-13 12:00:00');
    config(['cfb.bowl_open' => true]);

    expect(Bowl::isOpen())->toBeTrue();

    return $slate->load('games.game');
}

/** Somebody seated in the bowl house: no handle, confirmed unless told otherwise. */
function bowlScreenPlayer(array $attributes = [], ?string $joined = null): User
{
    [$house] = bowlHouse();

    $user = User::factory()->create(['handle' => null, 'first_name' => 'Pat', 'last_name' => 'Summitt', ...$attributes]);
    $seat = GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

    if ($joined !== null) {
        $seat->forceFill(['created_at' => $joined])->save();
    }

    return $user;
}

/** One card's own HTML and nothing after it: a card holds no <section>. */
function bowlCardHtml(string $html, SlateGame|int $slateGame): string
{
    $id = $slateGame instanceof SlateGame ? $slateGame->id : $slateGame;
    $marker = 'data-bowl-game="'.$id.'"';

    expect($html)->toContain($marker);

    $at = strpos($html, $marker);
    $card = substr($html, strrpos(substr($html, 0, $at), '<'));

    return substr($card, 0, strpos($card, '</section>') ?: strlen($card));
}

/** The words inside the first element carrying this marker. */
function bowlWords(string $html, string $marker): string
{
    expect($html)->toContain($marker);

    $from = substr($html, strpos($html, $marker));
    $from = substr($from, strpos($from, '>') + 1);

    return trim(preg_replace('/\s+/', ' ', strip_tags(substr($from, 0, strpos($from, '</')))));
}

/** One contest's board on the bowl Standings screen, by its key: "overall" or a group's code. */
function bowlBoard(string $html, string $key): string
{
    $marker = 'data-bowl-board="'.$key.'"';

    expect($html)->toContain($marker);

    $from = substr($html, strpos($html, $marker));

    return substr($from, 0, strpos($from, '</section>'));
}

/** @return list<string> the state of every bulb in the bar, in order */
function bowlBulbs(string $html): array
{
    $bar = substr($html, strpos($html, 'data-bowl-lit'), strpos($html, 'data-bowl-count>') - strpos($html, 'data-bowl-lit'));
    preg_match_all('/data-light="(\w+)"/', $bar, $found);

    return $found[1];
}

/** A seated entrant with one graded pick worth `$points`. */
function bowlScreenEntrant(Slate $slate, int $points, array $attributes = []): User
{
    $user = bowlScreenPlayer($attributes);
    $slateGame = $slate->games->first();

    SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $user->id]);
    Pick::query()->create([
        'slate_game_id' => $slateGame->id, 'user_id' => $user->id,
        'picked_team_id' => $slateGame->game->home_team_id,
        'result' => $points > 0 ? Pick::WIN : Pick::LOSS, 'points' => $points,
    ]);

    return $user;
}

/** Bowl Pick'em open, the way it is on launch day. */
function bowlInviteOpen(): void
{
    bowlSlate([6]);

    test()->travelTo('2026-12-13 12:00:00');
    config(['cfb.bowl_open' => true]);
}

/**
 * Every mail the array transport is holding.
 *
 * @return Collection<int, Email>
 */
function memberMails(): Collection
{
    return Mail::mailer()->getSymfonyTransport()->messages()->map->getOriginalMessage()->values();
}

function memberMailTo(User $user): ?Email
{
    return memberMails()->first(fn (Email $mail) => $mail->getTo()[0]->getAddress() === $user->email);
}

/**
 * The blocks a member message's mail is built from.
 *
 * @return Collection<int, array<string, string>>
 */
function memberBlocks(MemberMessageNotification $notification, User $user): Collection
{
    return collect($notification->toMail($user)->viewData['blocks']);
}

/** Run a command and hand back its exit code and everything it printed. */
function memberCommand(string $command, array $arguments = []): array
{
    $code = Artisan::call($command, $arguments);

    return [$code, Artisan::output()];
}
