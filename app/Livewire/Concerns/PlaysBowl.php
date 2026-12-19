<?php

namespace App\Livewire\Concerns;

use App\Actions\JoinBowl;
use App\Actions\MakeBowlPick;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\BowlNotOpen;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\BowlLights;
use App\Support\PageMeta;
use App\Support\PickemPulse;
use App\Support\Remember;
use App\Support\Skin;
use App\Support\Voice;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * What every Bowl Pick'em screen knows about its reader: whether the bowl
 * is open to them, the house and its slate, their seat and whether their
 * entry counts, their own picks and their own Bowl Groups — and the one way
 * a tap becomes a pick.
 *
 * Who counts is Bowl::entryCounts()'s answer and a pick is written by
 * MakeBowlPick alone; nothing here decides either.
 *
 * NOBODY ELSE'S PICK IS EVER READ. myPicks is the only pick query, it is
 * scoped to the reader before kickoff and after, and no public property
 * holds one — so there is nothing to leak in a page or in its payload.
 */
trait PlaysBowl
{
    /** Everything x-bowl-card reads off a team: the link, the name, the logo, the palette. */
    private const TEAM_COLUMNS = 'id,slug,location,display_name,short_display_name,abbreviation,logo,logo_dark,color,alt_color,header_style';

    /**
     * Why the last tap on a card was refused, as a Voice key per slate game
     * id. Kept until that card is tapped again, so the reason is still there
     * when a second card is tapped a moment later. Locked: only pick()
     * writes it.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $refusals = [];

    /**
     * What a link to this screen unfurls as: the game, the Challenge and its
     * prize, or the Bowl Group the link is for. Called from mount(), because
     * a crawler reads the first response and nothing after it. While the bowl
     * is closed to this reader it says nothing, and the brand's card stands.
     */
    protected function describe(?Group $bowlGroup = null): void
    {
        $meta = app(PageMeta::class);

        // Null with no skin, and the slot then keeps the brand's own card.
        $meta->set(image: Skin::image('og-bowl'));

        if (! $this->available) {
            return;
        }

        $meta->set(
            title: $bowlGroup === null ? "Bowl Pick'em" : $bowlGroup->name." · Bowl Pick'em",
            description: $bowlGroup === null
                ? Voice::line('bowl.challenge.meta', Bowl::challenge())
                : Voice::line('bowl.challenge.meta_group', ['group' => $bowlGroup->name, ...Bowl::challenge()]),
        );
    }

    /** Everybody once open; a signed-in admin before. */
    #[Computed]
    public function available(): bool
    {
        return Bowl::availableTo(auth()->user());
    }

    #[Computed]
    public function house(): ?Group
    {
        return Bowl::house();
    }

    /**
     * The house's published slate with everything a card renders, or null
     * while there is none to show. Team columns are named because lazy
     * loading is off: a column missing here is a 500 on the card.
     */
    #[Computed]
    public function slate(): ?Slate
    {
        $slate = Bowl::houseSlate($this->house);

        if ($slate === null || ! $slate->isPublished()) {
            return null;
        }

        $team = self::TEAM_COLUMNS;

        return $slate->load([
            'contest',
            "games.game.homeTeam:{$team}",
            "games.game.awayTeam:{$team}",
        ]);
    }

    /** @return Collection<int, Group> the reader's own Bowl Groups, by name */
    #[Computed]
    public function myGroups(): Collection
    {
        $user = auth()->user();

        return $user === null ? collect() : Group::query()
            ->bowlGroups()
            ->whereHas('memberships', fn ($seat) => $seat->where('user_id', $user->id))
            ->orderBy('name')
            ->get();
    }

    /** The reader's seat in the bowl house; its created_at starts their confirmation window. */
    #[Computed]
    public function mySeat(): ?GroupMember
    {
        return auth()->check() && $this->house !== null
            ? Bowl::seatOf(auth()->user(), $this->house)
            : null;
    }

    /**
     * Does the reader's entry count right now? Bowl::entryCounts()'s answer
     * and nobody else's: it decides whether a card can be tapped and which
     * line the unconfirmed band says. Never re-derived here.
     */
    #[Computed]
    public function counts(): bool
    {
        return auth()->check() && Bowl::entryCounts(auth()->user(), $this->mySeat);
    }

    /**
     * "Sun, Dec 20 at 3:14pm ET": when an unconfirmed entry stops counting,
     * read off the seat. Bowl::deadlineLabel() owns the format, so this band,
     * the nudge on Home and Account and the mail all print the same moment.
     */
    #[Computed]
    public function deadlineLabel(): ?string
    {
        return $this->mySeat === null ? null : Bowl::deadlineLabel($this->mySeat);
    }

    /**
     * The reader's OWN picks on the bowl slate, keyed by slate game. The
     * only picks this screen ever reads: nobody else's is loaded, rendered
     * or carried in the payload, before kickoff or after.
     *
     * @return Collection<int, Pick>
     */
    #[Computed]
    public function myPicks(): Collection
    {
        if (auth()->guest() || $this->slate === null) {
            return collect();
        }

        return Pick::query()
            ->where('user_id', auth()->id())
            ->whereIn('slate_game_id', $this->slate->games->pluck('id'))
            ->get()
            ->keyBy('slate_game_id');
    }

    /**
     * The string of lights: the reader's slate as one bulb a game.
     *
     * @return list<array{id: int, state: string, tbd: bool, live: bool}>
     */
    #[Computed]
    public function lights(): array
    {
        return BowlLights::for($this->slate?->games ?? collect(), $this->myPicks);
    }

    /**
     * Is there anything for an open page to catch up on? Each bowl screen
     * wears `wire:poll.30s.visible` on this answer, and a poll reads our own
     * tables: the live sync is what asks ESPN, whoever is watching.
     *
     * Yes while a game is on or kicks off within the hour, so a page opened
     * before kickoff sees it. And yes for the few minutes after a final,
     * until `line_closed_at` is stamped: grading is queued and the upset
     * bonus waits for the close, so a page that stopped at "Final" would
     * never light its bulb. The same hours bound it as bound a live game.
     */
    #[Computed]
    public function polls(): bool
    {
        return ($this->slate?->games ?? collect())->contains(function (SlateGame $slateGame): bool {
            $game = $slateGame->game;

            return match (true) {
                $game->completed => $slateGame->line_closed_at === null && $game->kickoff_at !== null && ! $game->isPastGrace(),
                $game->hasKickedOff() => $game->isOnNow(),
                default => $game->kickoff_at !== null && $game->kickoff_at->lte(now()->addHour()),
            };
        });
    }

    /**
     * Seat the signed-in reader in the house, and in a Bowl Group when they
     * came by its link.
     *
     * Seating on a GET is the plan's "signed in already: they are seated".
     * Its worst case is a forged link seating a signed-in reader in a Bowl
     * Group whose code the forger already holds — the same thing sharing
     * the link does.
     */
    protected function seat(?Group $bowlGroup = null): void
    {
        try {
            app(JoinBowl::class)->handle(auth()->user(), $bowlGroup);
        } catch (BowlNotOpen) {
            // No house built yet: the screen says so to the admin.
        }

        // Somebody new on a group's standings, which are held for 30 seconds.
        if ($bowlGroup !== null) {
            BowlBoard::forget($this->slate, $bowlGroup);
        }

        unset($this->mySeat, $this->counts, $this->myGroups);
    }

    /**
     * One tap, one pick, through MakeBowlPick and nothing else. Every
     * refusal the action can make becomes a reason on that card; the render
     * that follows prints what is actually stored, so the card can never
     * keep showing a pick that was not saved.
     */
    public function pick(int $slateGameId, int $teamId, MakeBowlPick $action): void
    {
        if (! $this->available) {
            return;
        }

        unset($this->refusals[$slateGameId]);

        try {
            $action->handle(auth()->user(), SlateGame::query()->findOrFail($slateGameId), $teamId);

            // The Picks dot may be about this very game. The pick is already
            // saved, so a store that cannot be reached is not a failed tap.
            Remember::orSkip('pickem-pulse:dot', fn () => PickemPulse::forgetAttention(auth()->user()));

            // A first pick is what puts somebody on the standings.
            BowlBoard::forget($this->slate, null, ...$this->myGroups);
        } catch (PickLocked) {
            $this->refusals[$slateGameId] = 'bowl.pick.locked';
        } catch (BowlEntryUnconfirmed) {
            $this->refusals[$slateGameId] = 'bowl.pick.unconfirmed';
        } catch (NotGroupMember|AuthenticationException) {
            $this->refusals[$slateGameId] = 'bowl.pick.no_seat';
        } catch (ModelNotFoundException|InvalidArgumentException) {
            // A stale card: the game left the slate, lost a team or changed
            // one between the render and the tap.
            $this->refusals[$slateGameId] = 'bowl.pick.changed';
        }

        unset($this->myPicks, $this->mySeat, $this->counts, $this->lights);
    }
}
