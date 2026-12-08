<?php

namespace App\Support;

use App\Models\Contest;
use App\Models\Week;
use App\Services\CfbCalendar;
use App\Services\Contests\SuggestSlate;
use Carbon\CarbonInterface;

/**
 * Whether a GROUP can field a slate on the Saturday in front of it — the
 * private half of `LobbyCatalog::resolve()`.
 *
 * A house room is provisioned: resolve() asks this same question before
 * spawning one, so a Saturday that cannot seat the shape simply has no
 * room and the lobby dashes the row. A group already exists and cannot be
 * un-spawned, so the question its clubhouse asks is "can my commissioner
 * build THIS week" — and the answer has to name both numbers, because
 * "not yet" without them reads as a broken button.
 *
 * A group never downsizes the way a house Shotgun room does. The room is
 * one Saturday and its size is frozen at spawn to whatever exists; a
 * group's mode is a season-long promise its members chose, and quietly
 * dealing eight games one week because that is all there was would change
 * the game under them.
 *
 * COST: one query for the week's slate-eligible games plus the same
 * scoring pass the builder runs — cheap enough for one clubhouse, and
 * deliberately NOT cheap enough for a list. A screen showing many cards
 * resolves the count ONCE (`fromCount()`) and compares every row against
 * it; per row it would be a slate suggestion per row.
 *
 * THE POSTSEASON closes every door at once. While
 * CfbCalendar::postseasonInView() is true the weekly pick'em is dark
 * (bowl-pickem.md): the sweeps stand down, and a commissioner must not be
 * offered a weekly slate of bowl games either. `postseason` is that gate
 * riding the answer, and it makes `ok` false — so the clubhouse, the My
 * Picks card, Home's build nudge and the wizard, which all read `ok`, close
 * together on the same gate the sweeps read, and each surface says why off
 * the flag rather than promising "next Saturday".
 */
class SlateFeasibility
{
    /**
     * @return array{ok: bool, viable: int, scheduled: int|null, needed: int, awaitingLines: bool, postseason: bool, next: CarbonInterface}
     */
    public static function for(Contest $contest, Week $week, CarbonInterface $saturday): array
    {
        $counts = app(SuggestSlate::class)->counts($contest, $week, $saturday);

        return self::fromCount($counts['viable'], $contest, $saturday, $counts['scheduled'], self::postseason());
    }

    /**
     * The calendar half of the answer, for a screen that resolves the count
     * once and calls fromCount() per row — ask this once beside it, never
     * per row.
     */
    public static function postseason(): bool
    {
        return app(CfbCalendar::class)->postseasonInView();
    }

    /**
     * The same answer from a count already in hand — for a screen that
     * asked the Saturday once on behalf of several contests. Only safe
     * where the count was drawn WITHOUT a themed filter, which is every
     * private group: `slate_filter` is a flavored room's knob.
     *
     * `$scheduled` is every game on the card, lined or not. Given, it lets
     * the answer say WHY a Saturday falls short: `awaitingLines` is true
     * when the card holds enough football and only the lines are missing —
     * a wait, not a verdict, and the copy must not send the commissioner
     * to next week over it. Unknown (null) never claims it.
     *
     * `$postseason` is {@see self::postseason()}, asked once by the caller.
     * It closes the door whatever the count says, and it is never a wait:
     * `awaitingLines` stays false under it, because no line ends it.
     *
     * @return array{ok: bool, viable: int, scheduled: int|null, needed: int, awaitingLines: bool, postseason: bool, next: CarbonInterface}
     */
    public static function fromCount(int $viable, Contest $contest, CarbonInterface $saturday, ?int $scheduled = null, bool $postseason = false): array
    {
        $needed = $contest->mode->engine($contest->settings)->slateSize();

        return [
            'ok' => ! $postseason && $viable >= $needed,
            'viable' => $viable,
            'scheduled' => $scheduled,
            'needed' => $needed,
            'awaitingLines' => ! $postseason && $viable < $needed && $scheduled !== null && $scheduled >= $needed,
            'postseason' => $postseason,
            // The next Saturday on the calendar, not the next one proven
            // to be playable — the copy says "can", never "will".
            'next' => $saturday->copy()->addWeek(),
        ];
    }
}
