<?php

namespace App\Support;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\MemberMessage;
use App\Models\User;
use App\Services\CfbCalendar;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * The two one-off messages to existing members (bowl-pickem.md, slice 7):
 * the season's thank-you and the bowl opening. Who each one is for, which
 * channels a person hears it on, and the ledger that makes it a one-time
 * thing.
 *
 * The app has no broadcast tool and this is not one. Each message is sent
 * by a command a person runs (pickem:season-wrap, pickem:bowl-invite); the
 * commands' --dry and their real run both read the answers HERE, so what a
 * dry run prints is what a send does.
 *
 * Channels follow GroupsMerged: the inbox always, a push where a device
 * said yes, and mail only to a CONFIRMED address that is still on the
 * pick'em list. Unlike the merge note, these are not transactional —
 * nobody's seat moved — so the mail rides the pick'em consent, carries its
 * one-click unsubscribe and is counted against the daily budget.
 */
final class MemberMessages
{
    public const SEASON_WRAP = 'season-wrap';

    public const BOWL_INVITE = 'bowl-invite';

    /** The personal invite into one private Bowl Group (pickem:group-invite). */
    public const BOWL_GROUP_INVITE = 'bowl-group-invite';

    /**
     * The ledger's name for a message: its own name and the season it
     * belongs to, so next year's thank-you is not blocked by this year's row.
     */
    public static function key(string $message): string
    {
        return $message.':'.app(CfbCalendar::class)->currentYear();
    }

    /**
     * Who the thank-you is for: a confirmed account that made at least one
     * pick this season. Everybody else hears only the opening.
     *
     * ROOTED IN PICKS, on purpose, against the rule that a pick'em audience
     * roots in memberships (.ai/rules/commands.md). That rule protects a
     * reminder, whose whole audience is people who have NOT picked. This is
     * the opposite question — who played — and a pick row is the only thing
     * that answers it.
     *
     * A pick on a WEEKLY slate of this season's contests (Slate::scopeWeekly:
     * the slate has a Saturday). A bowl pick is not "playing this season":
     * somebody who walked in through the bowl door and picked a bowl was
     * not here for the season being thanked.
     *
     * @return Builder<User>
     */
    public static function seasonWrapAudience(): Builder
    {
        $year = app(CfbCalendar::class)->currentYear();

        return User::query()
            ->whereNotNull('users.email_verified_at')
            ->whereExists(fn (QueryBuilder $picked) => $picked
                ->selectRaw('1')
                ->from('picks')
                ->join('slate_games', 'slate_games.id', '=', 'picks.slate_game_id')
                ->join('slates', 'slates.id', '=', 'slate_games.slate_id')
                ->join('contests', 'contests.id', '=', 'slates.contest_id')
                ->whereColumn('picks.user_id', 'users.id')
                ->where('contests.season_year', $year)
                ->whereNotNull('slates.saturday'));
    }

    /**
     * Who the opening is for: every account that has not been asked in
     * already. Somebody sent a personal invite (pickem:group-invite), or
     * seated in any Bowl Group, knows the bowl is open, and a general
     * announcement on top of "Pat invited you" makes the first look like a
     * mail merge. The channels decide what each one actually hears — an
     * unconfirmed address gets the inbox row and no mail.
     *
     * @return Builder<User>
     */
    public static function bowlInviteAudience(): Builder
    {
        return User::query()->whereNotIn('users.id', self::askedIn()->select('users.id'));
    }

    /**
     * The accounts the opening leaves alone, which its dry run names.
     *
     * @return Builder<User>
     */
    public static function askedIn(): Builder
    {
        return User::query()->where(fn (Builder $user) => $user
            ->whereIn('users.id', MemberMessage::query()
                ->select('user_id')
                ->where('message', self::key(self::BOWL_GROUP_INVITE)))
            ->orWhereIn('users.id', GroupMember::query()
                ->select('user_id')
                ->whereIn('group_id', Group::query()->bowlGroups()->select('id'))));
    }

    /**
     * Whether this account may be MAILED one of these: a confirmed address
     * that has not left the pick'em list. Asked when the send is planned and
     * again when it runs — an unsubscribe in between has to win.
     */
    public static function mails(User $user): bool
    {
        return self::mailRefusal($user) === null;
    }

    /** Why this account gets no mail, in a few words for a dry run — or null when it does. */
    public static function mailRefusal(User $user): ?string
    {
        if ($user->email_verified_at === null) {
            return 'address not confirmed';
        }

        if (! $user->pickem_notify_opt_in) {
            return 'unsubscribed from pick\'em mail';
        }

        return null;
    }

    /**
     * Claim this reader for this message. True for exactly one caller, ever:
     * the unique index on (user_id, message) makes a second insert a
     * zero-row no-op, so a second run — or two runs racing — cannot both
     * send. Taken BEFORE the send is queued, never after.
     */
    public static function claim(int $userId, string $key): bool
    {
        return MemberMessage::query()->insertOrIgnore([
            'user_id' => $userId,
            'message' => $key,
            'created_at' => now(),
        ]) === 1;
    }

    /** Whether this reader is claimed for this message right now. */
    public static function claimed(int $userId, string $key): bool
    {
        return MemberMessage::query()->where('user_id', $userId)->where('message', $key)->exists();
    }

    /**
     * Give claims back, for a send that could not be queued or a mail that
     * could not be sent. A claim with no send behind it would silence that
     * reader for good.
     *
     * @param  list<int>  $userIds
     */
    public static function release(array $userIds, string $key): void
    {
        MemberMessage::query()->where('message', $key)->whereIn('user_id', $userIds)->delete();
    }

    /**
     * Which of these accounts already have this message, and when.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, CarbonInterface> user id => when it was claimed
     */
    public static function sent(string $key, array $userIds): Collection
    {
        return MemberMessage::query()
            ->where('message', $key)
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'created_at'])
            ->mapWithKeys(fn (MemberMessage $row) => [$row->user_id => $row->created_at]);
    }
}
