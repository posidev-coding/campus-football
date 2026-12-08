<?php

namespace App\Actions;

use App\Exceptions\BowlNotOpen;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Support\Bowl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Start a Bowl Group: one field, a name (bowl-pickem.md, slice 5). Any player
 * may, and so may an admin before opening, so the founder's two groups exist
 * on launch morning.
 *
 * A Bowl Group is a `groups` row of kind `bowl` with a name, a code and
 * members, and NO contest of its own — its board is the house slate filtered
 * to its members (App\Support\BowlBoard). Not CreateGroup: no mode, no
 * handle, no first-group XP, no weekly anything.
 *
 * The creator is seated as its commissioner, which records who started it
 * and nothing more, and is seated in the house through JoinBowl.
 */
class CreateBowlGroup
{
    /** groups.name is varchar(40). */
    public const MAX_NAME = 40;

    /**
     * @throws BowlNotOpen
     * @throws InvalidArgumentException an empty or over-long name — the screen validates first
     */
    public function handle(User $user, string $name): Group
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException('A Bowl Group needs a name of 1 to '.self::MAX_NAME.' characters.');
        }

        if (! Bowl::availableTo($user)) {
            throw new BowlNotOpen;
        }

        return DB::transaction(function () use ($user, $name) {
            // Retried against the unique index, CreateGroup's way.
            do {
                $code = Str::upper(Str::random(8));
            } while (Group::query()->where('code', $code)->exists());

            $group = Group::query()->create([
                'name' => $name,
                'code' => $code,
                'kind' => Group::KIND_BOWL,
            ]);

            GroupMember::query()->create([
                'group_id' => $group->id,
                'user_id' => $user->id,
                'role' => GroupMember::COMMISSIONER,
            ]);

            app(JoinBowl::class)->handle($user);

            return $group;
        });
    }
}
