<?php

namespace App\Support;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\MemberMessage;
use App\Models\Pick;
use App\Models\SlateGame;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Whether Bowl Pick'em is working, for the admin page (bowl-pickem.md, "How
 * we will know"): who joined, confirmed and picked, and who has not.
 *
 * Reads tables and writes nothing. Roots in ACCOUNTS, not in entries or
 * picks: the people this page is for are the ones who hold neither.
 *
 * Whether an entry counts is Bowl::entryCounts()'s answer, and a day is an
 * Eastern calendar date, as everywhere else in the bowl.
 */
final class BowlStatus
{
    /** The answers the people list can be narrowed to. */
    public const NOT_JOINED = 'not-joined';

    public const NO_PICKS = 'no-picks';

    public const PICKING = 'picking';

    public const UNCONFIRMED = 'unconfirmed';

    /** What "really playing" means beside "tried it once". */
    public const REGULAR_PICKS = 10;

    /**
     * An account made by the bowl door is seated in the same transaction
     * (EnterBowlDoor), so the two stamps are moments apart. Nothing on the
     * account records which door it came through.
     */
    private const DOOR_SECONDS = 10;

    /**
     * Every account, each carrying `joined_at` (null: never joined),
     * `picks_made` and `invited_at` (null: neither invite was sent to them).
     *
     * @return Builder<User>
     */
    public static function people(): Builder
    {
        return User::query()
            ->select('users.*')
            ->addSelect([
                'joined_at' => self::seats()->select('created_at')->whereColumn('group_members.user_id', 'users.id')->limit(1),
                'picks_made' => self::picks()->selectRaw('count(*)')->whereColumn('picks.user_id', 'users.id'),
                'invited_at' => MemberMessage::query()
                    ->selectRaw('min(created_at)')
                    ->whereColumn('member_messages.user_id', 'users.id')
                    ->whereIn('message', [
                        MemberMessages::key(MemberMessages::BOWL_INVITE),
                        MemberMessages::key(MemberMessages::BOWL_GROUP_INVITE),
                    ]),
            ])
            ->withCasts(['joined_at' => 'datetime', 'picks_made' => 'integer', 'invited_at' => 'datetime']);
    }

    /**
     * @param  Builder<User>  $people
     * @return Builder<User>
     */
    public static function narrow(Builder $people, ?string $to): Builder
    {
        $seated = self::seats()->select('group_members.user_id');
        $picked = self::picks()->select('picks.user_id');

        return match ($to) {
            self::NOT_JOINED => $people->whereNotIn('users.id', $seated),
            self::NO_PICKS => $people->whereIn('users.id', $seated)->whereNotIn('users.id', $picked),
            self::PICKING => $people->whereIn('users.id', $picked),
            self::UNCONFIRMED => $people->whereIn('users.id', $seated)->whereNull('users.email_verified_at'),
            default => $people,
        };
    }

    /**
     * The people to nudge first: joined with no picks, then never joined,
     * then whoever has picked the fewest.
     *
     * @param  Builder<User>  $people
     * @return Builder<User>
     */
    public static function nudgeFirst(Builder $people): Builder
    {
        return $people
            ->orderByRaw('case when joined_at is not null and picks_made = 0 then 0 when joined_at is null then 1 else 2 end')
            ->orderBy('picks_made')
            ->orderBy('users.last_name');
    }

    /** Whether this person's entry is off the standings because the address was never confirmed. */
    public static function lapsed(User $person): bool
    {
        return $person->joined_at !== null && ! Bowl::entryCounts($person, self::seat($person));
    }

    /** "Dec 20", the last day to confirm, or null when this person has no deadline to meet. */
    public static function deadline(User $person): ?string
    {
        if ($person->joined_at === null || $person->hasVerifiedEmail() || self::lapsed($person)) {
            return null;
        }

        return self::shortDay(Bowl::confirmationDeadline(self::seat($person)));
    }

    /**
     * @return array{accounts: int, joined: int, picked: int, regulars: int, idle: int, unconfirmed: int, lapsed: int}
     */
    public static function totals(): array
    {
        $people = self::people()->get();
        $joined = $people->whereNotNull('joined_at');

        return [
            'accounts' => $people->count(),
            'joined' => $joined->count(),
            'picked' => $joined->where('picks_made', '>', 0)->count(),
            'regulars' => $joined->where('picks_made', '>=', self::REGULAR_PICKS)->count(),
            'idle' => $joined->where('picks_made', 0)->count(),
            'unconfirmed' => $joined->whereNull('email_verified_at')->count(),
            'lapsed' => $joined->filter(fn (User $person): bool => self::lapsed($person))->count(),
        ];
    }

    /**
     * Who joined on each day, newest first, and how many of them are
     * accounts the bowl brought in.
     *
     * @return list<array{day: string, joined: int, new: int, confirmed: int}>
     */
    public static function joinsByDay(): array
    {
        return self::people()->get()
            ->whereNotNull('joined_at')
            ->groupBy(fn (User $person): string => self::easternDay($person->joined_at))
            ->sortKeysDesc()
            ->map(function (Collection $people, string $day): array {
                $new = $people->filter(fn (User $person): bool => $person->created_at !== null
                    && abs($person->created_at->diffInSeconds($person->joined_at)) <= self::DOOR_SECONDS);

                return [
                    'day' => self::dayLabel($day),
                    'joined' => $people->count(),
                    'new' => $new->count(),
                    'confirmed' => $new->whereNotNull('email_verified_at')->count(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Each game day whose teams are known: its games, how many people picked
     * at least one of them, and how many picks that came to.
     *
     * @return list<array{day: string, games: int, people: int, picks: int}>
     */
    public static function picksByGameDay(): array
    {
        $games = self::games();

        $picks = Pick::query()
            ->whereIn('slate_game_id', $games->modelKeys())
            ->get(['slate_game_id', 'user_id'])
            ->groupBy('slate_game_id');

        return $games
            ->groupBy(fn (SlateGame $slateGame): string => self::easternDay($slateGame->game->kickoff_at))
            ->sortKeys()
            ->map(function (Collection $day, string $date) use ($picks): array {
                $made = $day->flatMap(fn (SlateGame $slateGame): Collection => $picks->get($slateGame->id, collect()));

                return [
                    'day' => self::dayLabel($date),
                    'games' => $day->count(),
                    'people' => $made->pluck('user_id')->unique()->count(),
                    'picks' => $made->count(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The private Bowl Groups, biggest first.
     *
     * @return list<array{name: string, owner: ?string, members: int, picked: int}>
     */
    public static function groups(): array
    {
        $picked = self::picks()->distinct()->pluck('picks.user_id');

        return Group::query()
            ->bowlGroups()
            ->with('members')
            ->get()
            ->map(fn (Group $group): array => [
                'name' => $group->name,
                'owner' => $group->members->first(fn (User $member): bool => $member->pivot->role === GroupMember::COMMISSIONER)?->name,
                'members' => $group->members->count(),
                'picked' => $group->members->whereIn('id', $picked)->count(),
            ])
            ->sortBy([['members', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /** How many games on the slate have both teams, so can be or could have been picked. */
    public static function gameCount(): int
    {
        return self::games()->count();
    }

    /** "Dec 13": an instant on the league's own calendar. */
    public static function shortDay(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(config('cfb.timezone'))->format('M j');
    }

    /** @return Collection<int, SlateGame> */
    private static function games(): Collection
    {
        $slate = Bowl::houseSlate();

        return $slate === null ? (new SlateGame)->newCollection() : $slate->games()->with('game')->get()
            ->filter(fn (SlateGame $slateGame): bool => $slateGame->game?->kickoff_at !== null
                && $slateGame->game->home_team_id !== null
                && $slateGame->game->away_team_id !== null);
    }

    /** The seat Bowl's rules are asked about, rebuilt from the row already in hand. */
    private static function seat(User $person): GroupMember
    {
        return (new GroupMember)->forceFill(['user_id' => $person->id, 'created_at' => $person->joined_at]);
    }

    /** @return Builder<GroupMember> seats in the bowl house; none when there is no house */
    private static function seats(): Builder
    {
        return GroupMember::query()->where('group_members.group_id', Bowl::house()?->id);
    }

    /** @return Builder<Pick> picks on the house slate; none when there is no slate */
    private static function picks(): Builder
    {
        return Pick::query()
            ->join('slate_games', 'slate_games.id', '=', 'picks.slate_game_id')
            ->where('slate_games.slate_id', Bowl::houseSlate()?->id);
    }

    private static function easternDay(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(config('cfb.timezone'))->toDateString();
    }

    private static function dayLabel(string $day): string
    {
        return CarbonImmutable::parse($day, config('cfb.timezone'))->format('D, M j');
    }
}
