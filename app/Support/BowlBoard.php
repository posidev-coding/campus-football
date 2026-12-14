<?php

namespace App\Support;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Bowl Pick'em standings (bowl-pickem.md, slice 5): the house slate's
 * entries, and for a Bowl Group those same entries filtered to its members.
 * A Bowl Group has no contest, no slate and no picks of its own — a person
 * in two groups picked once, and shows on both.
 *
 * Only entries that COUNT, by the one predicate (Bowl::entryCounts): an
 * unconfirmed entry inside its window is listed and marked, one past it is
 * off. Points are SUMs over picks (pick points are signed; the bowl never
 * goes negative, but nothing here assumes it). Rendering is slice 6's.
 *
 * A TIE ON POINTS IS SHARED UNTIL THE TITLE GAME IS FINAL, and then broken on
 * every table the same way (the founder's rule, 2026-12-13): the closest guess
 * at that game's total points, then the most winners picked, then the earliest
 * guess. Nobody guessed on their behalf: no guess loses to any guess. Two
 * people level on all three still share the place.
 *
 * NOBODY'S GUESS LEAVES HERE BEFORE THAT FINAL, and after it only for the
 * people the guess placed (`broke`).
 *
 * Four queries for the whole board, never per row: the entries with their
 * users, the house seats, the pick tallies and the title game — plus the
 * group's members when one is asked for.
 *
 * `rows()` is the live read. A SCREEN READS `listed()`: the same rows as
 * plain arrays, held for 30 seconds, because every reader watching a game
 * polls the standings and the table is the same for all of them.
 */
final class BowlBoard
{
    /** How long a table of rows is held: one poll of one reader. */
    private const TTL = 30;

    /**
     * The board as a page prints it, one read per 30 seconds however many are
     * looking. Nothing here is about the reader — whose row is "You" is the
     * screen's to say — and nothing here is a model.
     *
     * @return list<array{id: int, name: string, rank: int, points: int, correct: int, played: int, picks: int, confirmed: bool, broke: bool, guess: ?int}>
     */
    public static function listed(Slate $houseSlate, ?Group $bowlGroup = null): array
    {
        return Remember::orSource(
            self::key($houseSlate, $bowlGroup),
            self::TTL,
            fn (): array => self::rows($houseSlate, $bowlGroup)
                ->map(fn (array $row): array => [
                    'id' => $row['user']->id,
                    'name' => self::shortName($row['user']),
                    'rank' => $row['rank'],
                    'points' => $row['points'],
                    'correct' => $row['correct'],
                    'played' => $row['played'],
                    'picks' => $row['picks'],
                    'confirmed' => $row['confirmed'],
                    'broke' => $row['broke'],
                    'guess' => $row['guess'],
                ])
                ->values()
                ->all(),
        );
    }

    /**
     * Who is in a Bowl Group and has not made a pick: they hold no entry, so
     * no row above can name them, and a group that has just filled up would
     * read as empty. Held as long as the table it sits under.
     *
     * @return list<array{id: int, name: string}>
     */
    public static function unpicked(Slate $houseSlate, Group $bowlGroup): array
    {
        return Remember::orSource(
            self::unpickedKey($houseSlate, $bowlGroup),
            self::TTL,
            fn (): array => User::query()
                ->whereIn('id', GroupMember::query()->where('group_id', $bowlGroup->id)->select('user_id'))
                ->whereNotIn('id', SlateEntry::query()->where('slate_id', $houseSlate->id)->select('user_id'))
                ->orderBy('last_name')
                ->orderBy('id')
                ->get()
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => self::shortName($user)])
                ->all(),
        );
    }

    /**
     * Drop the held table for each scope given (null is everybody), when a
     * reader has just put themselves on one: they are never shown a table
     * that is missing them. A store that cannot be reached is holding
     * nothing to drop.
     */
    public static function forget(?Slate $houseSlate, ?Group ...$bowlGroups): void
    {
        if ($houseSlate === null) {
            return;
        }

        foreach ($bowlGroups as $bowlGroup) {
            $keys = array_filter([
                self::key($houseSlate, $bowlGroup),
                $bowlGroup === null ? null : self::unpickedKey($houseSlate, $bowlGroup),
            ]);

            foreach ($keys as $key) {
                Remember::orSkip($key, fn () => Cache::forget($key));
            }
        }
    }

    private static function key(Slate $houseSlate, ?Group $bowlGroup): string
    {
        return 'bowl:standings:v3:'.$houseSlate->id.':'.($bowlGroup?->id ?? 'all');
    }

    private static function unpickedKey(Slate $houseSlate, Group $bowlGroup): string
    {
        return 'bowl:unpicked:v1:'.$houseSlate->id.':'.$bowlGroup->id;
    }

    /** "Pat S." — first name and last initial. A handle is never required here. */
    private static function shortName(User $user): string
    {
        $initial = Str::upper(mb_substr(trim((string) $user->last_name), 0, 1));

        return trim($user->first_name.' '.($initial === '' ? '' : $initial.'.'));
    }

    /**
     * `picks` is how many a person has made and never which: it is all there
     * is to say about anybody before the first final.
     *
     * @return Collection<int, array{user: User, points: int, correct: int, played: int, picks: int, confirmed: bool, broke: bool, guess: ?int, rank: int}>
     */
    public static function rows(Slate $houseSlate, ?Group $bowlGroup = null, ?CarbonInterface $at = null): Collection
    {
        $houseSlate->loadMissing('contest');

        $entries = SlateEntry::query()
            ->where('slate_id', $houseSlate->id)
            ->with('user')
            ->get();

        if ($bowlGroup !== null) {
            $members = GroupMember::query()->where('group_id', $bowlGroup->id)->pluck('user_id')->all();
            $entries = $entries->whereIn('user_id', $members);
        }

        if ($entries->isEmpty()) {
            return collect();
        }

        $userIds = $entries->pluck('user_id')->all();

        $seats = GroupMember::query()
            ->where('group_id', $houseSlate->contest->group_id)
            ->whereIn('user_id', $userIds)
            ->get()
            ->keyBy('user_id');

        $tallies = Pick::query()
            ->join('slate_games', 'slate_games.id', '=', 'picks.slate_game_id')
            ->where('slate_games.slate_id', $houseSlate->id)
            ->whereIn('picks.user_id', $userIds)
            ->groupBy('picks.user_id')
            ->selectRaw('picks.user_id, COALESCE(SUM(picks.points), 0) AS total_points')
            ->selectRaw('SUM(CASE WHEN picks.result = ? THEN 1 ELSE 0 END) AS correct_picks', [Pick::WIN])
            ->selectRaw('SUM(CASE WHEN picks.result IS NOT NULL THEN 1 ELSE 0 END) AS graded_picks')
            ->selectRaw('COUNT(*) AS made_picks')
            ->get()
            ->keyBy('user_id');

        $total = Bowl::titleTotal($houseSlate);

        $rows = $entries
            ->filter(fn (SlateEntry $entry) => $entry->user !== null
                && Bowl::entryCounts($entry->user, $seats->get($entry->user_id), $at))
            ->map(function (SlateEntry $entry) use ($tallies, $total) {
                $tally = $tallies->get($entry->user_id);

                return [
                    'user' => $entry->user,
                    'points' => (int) ($tally->total_points ?? 0),
                    'correct' => (int) ($tally->correct_picks ?? 0),
                    'played' => (int) ($tally->graded_picks ?? 0),
                    'picks' => (int) ($tally->made_picks ?? 0),
                    'confirmed' => $entry->user->hasVerifiedEmail(),
                    'guess' => $total === null ? null : $entry->tiebreaker_total,
                    // Both are level for everybody until the title game is
                    // final, so until then neither says anything.
                    'off' => $total === null ? 0 : ($entry->tiebreaker_total === null ? PHP_INT_MAX : abs($entry->tiebreaker_total - $total)),
                    'since' => $total === null ? 0 : ($entry->tiebreaker_at?->getTimestamp() ?? PHP_INT_MAX),
                ];
            })
            ->sortBy([['points', 'desc'], ['off', 'asc'], ['correct', 'desc'], ['since', 'asc'], ['user.last_name', 'asc']])
            ->values();

        $level = $rows->countBy('points');

        // Competition ranking: a tie shares a place and the next place skips.
        $rank = 0;
        $previous = null;

        return $rows->map(function (array $row, int $index) use (&$rank, &$previous, $total, $level) {
            $place = $total === null ? [$row['points']] : [$row['points'], $row['off'], $row['correct'], $row['since']];

            if ($place !== $previous) {
                $rank = $index + 1;
                $previous = $place;
            }

            $broke = $total !== null && $level[$row['points']] > 1;

            return [
                ...Arr::except($row, ['off', 'since']),
                'broke' => $broke,
                'guess' => $broke ? $row['guess'] : null,
                'rank' => $rank,
            ];
        });
    }
}
