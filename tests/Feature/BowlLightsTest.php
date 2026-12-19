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
        ['id' => $won->id, 'state' => 'won', 'tbd' => false, 'live' => false],
        ['id' => $lost->id, 'state' => 'lost', 'tbd' => false, 'live' => false],
        ['id' => $missed->id, 'state' => 'missed', 'tbd' => false, 'live' => false],
        ['id' => $picked->id, 'state' => 'picked', 'tbd' => false, 'live' => false],
        ['id' => $open->id, 'state' => 'open', 'tbd' => false, 'live' => false],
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

it('flashes a game the feed says is being played, picked or not', function () {
    $slate = bowlScreen([6, 6, 6, 6, 6]);
    [$picked, $missed, $late, $final, $open] = $slate->games->sortBy('position')->values()->all();
    $live = ['kickoff_at' => now()->subHour(), 'status' => 'in', 'completed' => false];

    lightsKick($picked, $live);
    lightsKick($missed, $live);
    // Past its kickoff with no word from the feed: late, postponed or on.
    lightsKick($late, [...$live, 'status' => 'pre']);
    lightsKick($final);

    $lights = collect(BowlLights::for($slate->games, collect([lightsPick($picked)])->keyBy('slate_game_id')))->keyBy('id');

    expect($lights[$picked->id])->toMatchArray(['state' => 'picked', 'live' => true])
        ->and($lights[$missed->id])->toMatchArray(['state' => 'missed', 'live' => true])
        ->and($lights[$late->id]['live'])->toBeFalse()
        ->and($lights[$final->id]['live'])->toBeFalse()
        ->and($lights[$open->id]['live'])->toBeFalse();
});

it('flashes by opacity alone, slower than three times a second, and rests lit', function () {
    $lights = [
        ['id' => 1, 'state' => 'picked', 'tbd' => false, 'live' => true],
        ['id' => 2, 'state' => 'missed', 'tbd' => false, 'live' => true],
        ['id' => 3, 'state' => 'picked', 'tbd' => false, 'live' => false],
    ];

    preg_match_all('/data-light="\w+"\s+class="([^"]+)"/', Blade::render('<x-bowl-lights :lights="$lights" />', ['lights' => $lights]), $bulbs);

    expect(array_map(fn (string $class): bool => str_contains($class, 'animate-bulb-flash'), $bulbs[1]))->toBe([true, true, false])
        // It flashes in its own color: the pick is still what the color says.
        ->and($bulbs[1][0])->toContain('bg-[#ffd166]');

    $css = file_get_contents(resource_path('css/app.css'));
    preg_match('/@utility animate-bulb-flash \{(.*?)\n\}/s', $css, $utility);
    preg_match('/@keyframes bowl-bulb-flash \{(.*?)\n\}/s', $css, $flash);
    preg_match('/bowl-bulb-flash ([\d.]+)s /', $utility[1], $seconds);
    preg_match_all('/^\s+([a-z-]+):/m', $flash[1], $moved);

    expect(array_unique($moved[1]))->toBe(['opacity'])
        ->and((float) $seconds[1])->toBeGreaterThan(1 / 3)
        // Where reduced motion, and a tab that draws no frames, leave it.
        ->and($flash[1])->toMatch('/0%,\s+50%,\s+100% \{\s+opacity: 1;/');
});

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
        ['id' => $tbd->id, 'state' => 'open', 'tbd' => true, 'live' => false],
        ['id' => $set->id, 'state' => 'open', 'tbd' => false, 'live' => false],
        ['id' => $dateless->id, 'state' => 'open', 'tbd' => false, 'live' => false],
    ]);
});

it('draws a bulb a game, hidden from a screen reader, with or without a skin', function (?string $skin) {
    config(['cfb.skin' => $skin]);

    $lights = [
        ['id' => 1, 'state' => 'won', 'tbd' => false, 'live' => false],
        ['id' => 2, 'state' => 'lost', 'tbd' => false, 'live' => false],
        ['id' => 3, 'state' => 'picked', 'tbd' => false, 'live' => false],
        ['id' => 4, 'state' => 'open', 'tbd' => true, 'live' => false],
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
