<?php

namespace App\Support;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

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
 * Three queries for the whole board, never per row: the entries with their
 * users, the house seats, the pick tallies — plus the group's members when
 * one is asked for.
 */
final class BowlBoard
{
    /**
     * @return Collection<int, array{user: User, points: int, correct: int, played: int, confirmed: bool, rank: int}>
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
            ->get()
            ->keyBy('user_id');

        $rows = $entries
            ->filter(fn (SlateEntry $entry) => $entry->user !== null
                && Bowl::entryCounts($entry->user, $seats->get($entry->user_id), $at))
            ->map(function (SlateEntry $entry) use ($tallies) {
                $tally = $tallies->get($entry->user_id);

                return [
                    'user' => $entry->user,
                    'points' => (int) ($tally->total_points ?? 0),
                    'correct' => (int) ($tally->correct_picks ?? 0),
                    'played' => (int) ($tally->graded_picks ?? 0),
                    'confirmed' => $entry->user->hasVerifiedEmail(),
                ];
            })
            ->sortBy([['points', 'desc'], ['correct', 'desc'], ['user.last_name', 'asc']])
            ->values();

        // Competition ranking: a tie shares a place and the next place skips.
        $rank = 0;
        $previous = null;

        return $rows->map(function (array $row, int $index) use (&$rank, &$previous) {
            if ($previous === null || $row['points'] !== $previous) {
                $rank = $index + 1;
                $previous = $row['points'];
            }

            return [...$row, 'rank' => $rank];
        });
    }
}
