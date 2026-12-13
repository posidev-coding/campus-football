<?php

use App\Models\Pick;
use App\Models\SlateGame;
use App\Support\BowlLights;
use Illuminate\Support\Facades\Blade;

/** A kicked-off slate game at a given status, with no grade anywhere yet. */
function lightsKick(SlateGame $slateGame, array $game = []): void
{
    $slateGame->game->update([
        'kickoff_at' => now()->subHours(5), 'status' => 'post', 'completed' => true,
        'home_score' => 10, 'away_score' => 24, ...$game,
    ]);
}

function lightsPick(SlateGame $slateGame, ?string $result = null): Pick
{
    return Pick::factory()->create([
        'slate_game_id' => $slateGame->id,
        'picked_team_id' => $slateGame->game->home_team_id,
        'result' => $result,
        'points' => $result === null ? null : ($result === Pick::WIN ? 2 : 0),
    ]);
}

it('says one thing about each game, in kickoff order', function () {
    $slate = bowlScreen([6, 6, 6, 6, 6]);
    [$won, $lost, $missed, $picked, $open] = $slate->games->sortBy('position')->values()->all();

    foreach ([$won, $lost, $missed] as $slateGame) {
        lightsKick($slateGame, ['kickoff_at' => now()->subHours(10 - $slateGame->position)]);
    }

    $picks = collect([lightsPick($won, Pick::WIN), lightsPick($lost, Pick::LOSS), lightsPick($picked)])->keyBy('slate_game_id');

    // Handed over backwards: the order is the kickoffs', not the caller's.
    expect(BowlLights::for($slate->games->reverse(), $picks))->toBe([
        ['id' => $won->id, 'state' => 'won', 'tbd' => false],
        ['id' => $lost->id, 'state' => 'lost', 'tbd' => false],
        ['id' => $missed->id, 'state' => 'missed', 'tbd' => false],
        ['id' => $picked->id, 'state' => 'picked', 'tbd' => false],
        ['id' => $open->id, 'state' => 'open', 'tbd' => false],
    ]);
});

it('never draws a missing result as a loss', function (array $game) {
    // The picked home team is behind, or beaten, and nobody has graded it.
    $slate = bowlScreen([6]);
    $slateGame = $slate->games->first();
    lightsKick($slateGame, $game);
    $picks = collect([lightsPick($slateGame)])->keyBy('slate_game_id');

    expect(BowlLights::for($slate->games, $picks)[0]['state'])->toBe('picked');
})->with([
    'final and ungraded' => [[]],
    'live and losing' => [['status' => 'in', 'completed' => false]],
]);

it('leaves a push lit', function () {
    $slate = bowlScreen([6]);
    $slateGame = $slate->games->first();
    lightsKick($slateGame);

    expect(BowlLights::for($slate->games, collect([lightsPick($slateGame, Pick::PUSH)])->keyBy('slate_game_id'))[0]['state'])->toBe('picked');
});

it('marks a game whose teams are not set, and files one with no kickoff last', function () {
    $slate = bowlScreen([6, 6, 6]);
    [$dateless, $tbd, $set] = $slate->games->sortBy('position')->values()->all();
    // The column is never null today; the order still may not invent a date.
    $dateless->game->kickoff_at = null;
    $tbd->game->update(['away_team_id' => null]);

    expect(BowlLights::for($slate->games, collect()))->toBe([
        ['id' => $tbd->id, 'state' => 'open', 'tbd' => true],
        ['id' => $set->id, 'state' => 'open', 'tbd' => false],
        ['id' => $dateless->id, 'state' => 'open', 'tbd' => false],
    ]);
});

it('draws a bulb a game, hidden from a screen reader, with or without a skin', function (?string $skin) {
    config(['cfb.skin' => $skin]);

    $lights = [
        ['id' => 1, 'state' => 'won', 'tbd' => false],
        ['id' => 2, 'state' => 'lost', 'tbd' => false],
        ['id' => 3, 'state' => 'picked', 'tbd' => false],
        ['id' => 4, 'state' => 'open', 'tbd' => true],
    ];

    $html = Blade::render('<x-bowl-lights :lights="$lights" />', ['lights' => $lights]);

    preg_match_all('/data-light="(\w+)"\s+class="([^"]+)"/', $html, $bulbs);

    expect(trim($html))->toStartWith('<div aria-hidden="true"')
        ->and(trim(strip_tags($html)))->toBe('')
        ->and($bulbs[1])->toBe(['won', 'lost', 'picked', 'open'])
        // A loss is red and does not glow.
        ->and($bulbs[2][1])->toContain('bg-[#ff6b6b]')->not->toContain('shadow-[0')
        ->and($bulbs[2][0])->toContain('shadow-[0_0_8px')
        // A game with no teams yet is the smaller bulb.
        ->and($bulbs[2][3])->toContain('h-[5.5px]');

    expect(trim(Blade::render('<x-bowl-lights :lights="[]" />')))->toBe('');
})->with(['no skin' => null, 'the holiday skin' => 'holiday']);
