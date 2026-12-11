<?php

namespace App\Actions;

use App\Exceptions\BowlNotOpen;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Support\Bowl;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Seat a person in Bowl Pick'em (bowl-pickem.md, slice 5): in the bowl house
 * always, and in a Bowl Group when a code came with them. A person in two
 * Bowl Groups still holds ONE house seat and picks once.
 *
 * Not JoinGroup, on purpose. Its gates and side effects — mode choice, the
 * handle, the first-group XP, room caps, the verified-email wall on rooms —
 * do not apply here. The bowl's own gate is the confirmation rule, asked by
 * MakeBowlPick and the boards through Bowl::entryCounts().
 *
 * Idempotent: a second call writes nothing, and the house seat's created_at
 * — the start of the confirmation window — is never moved by a re-join.
 */
class JoinBowl
{
    /**
     * @return GroupMember the house seat
     *
     * @throws BowlNotOpen not open to this person yet, or no house built
     * @throws InvalidArgumentException the group is not a Bowl Group — this
     *                                  door never seats anybody in a weekly group
     */
    public function handle(User $user, ?Group $bowlGroup = null): GroupMember
    {
        if (! Bowl::availableTo($user)) {
            throw new BowlNotOpen;
        }

        $house = Bowl::house() ?? throw new BowlNotOpen('There is no bowl house yet: pickem:bowl-slate --force builds it.');

        if ($bowlGroup !== null && (! $bowlGroup->isBowl() || $bowlGroup->id === $house->id || $bowlGroup->isBowlHouse())) {
            throw new InvalidArgumentException("Group {$bowlGroup->id} is not a Bowl Group.");
        }

        return DB::transaction(function () use ($user, $house, $bowlGroup) {
            $seat = GroupMember::query()->firstOrCreate(
                ['group_id' => $house->id, 'user_id' => $user->id],
                ['role' => GroupMember::MEMBER],
            );

            if ($bowlGroup !== null) {
                GroupMember::query()->firstOrCreate(
                    ['group_id' => $bowlGroup->id, 'user_id' => $user->id],
                    ['role' => GroupMember::MEMBER],
                );
            }

            return $seat;
        });
    }
}
