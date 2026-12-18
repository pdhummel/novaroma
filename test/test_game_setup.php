<?php
/**
 * Standalone test for Nova Roma game-setup logic in Game.php:
 *   - startingCoins()         (rulebook setup step 19: 3/4/5/6 coins clockwise
 *                              from the First Player Token holder)
 *   - coercePlayerResources() (string->int for the twelve player resource counts)
 *
 * Run from the project root:  php test_game_setup.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table so the class can be declared, then load the
 * real Game (and its real ForumArea dependency) and call the private methods
 * via reflection with newInstanceWithoutConstructor() (bypassing the framework
 * constructor and any database access).
 */

namespace Bga\GameFramework {
    // Minimal stub so `class Game extends \Bga\GameFramework\Table` resolves at
    // declaration time. Its constructor is never called (newInstanceWithoutConstructor).
    class Table
    {
        public function __construct()
        {
        }
    }
}

namespace {
    use Bga\Games\NovaRoma\Game;

    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';

    $failures = [];
    $checks = 0;

    function assert_true(bool $cond, string $msg, array &$failures, int &$checks): void
    {
        $checks++;
        if (!$cond) {
            $failures[] = $msg;
            echo "  FAIL: $msg\n";
        }
    }

    // Reflection handles to the private methods under test.
    $ref = new ReflectionClass(Game::class);
    $game = $ref->newInstanceWithoutConstructor();
    $startingCoins = $ref->getMethod('startingCoins');
    $startingCoins->setAccessible(true);
    $startingResources = $ref->getMethod('startingResources');
    $startingResources->setAccessible(true);
    $coerce = $ref->getMethod('coercePlayerResources');
    $coerce->setAccessible(true);

    echo "== Game setup tests ==\n";

    // -----------------------------------------------------------------------
    // 1. startingCoins: 3/4/5/6 clockwise from the First Player Token holder.
    // -----------------------------------------------------------------------
    echo "\n[1] startingCoins\n";

    // 4 players, first = lowest id: 1->3, 2->4, 3->5, 4->6.
    assert_true(
        $startingCoins->invoke($game, [1, 2, 3, 4], 1) === [1 => 3, 2 => 4, 3 => 5, 4 => 6],
        '4 players, first=1: 3/4/5/6 in order',
        $failures, $checks
    );

    // 4 players, first = 3: clockwise 3,4,1,2 -> 3->3, 4->4, 1->5, 2->6.
    assert_true(
        $startingCoins->invoke($game, [1, 2, 3, 4], 3) === [3 => 3, 4 => 4, 1 => 5, 2 => 6],
        '4 players, first=3: rotates clockwise',
        $failures, $checks
    );

    // 4 players, first = 4 (wrap-around): 4,1,2,3 -> 4->3, 1->4, 2->5, 3->6.
    assert_true(
        $startingCoins->invoke($game, [1, 2, 3, 4], 4) === [4 => 3, 1 => 4, 2 => 5, 3 => 6],
        '4 players, first=4: wraps around',
        $failures, $checks
    );

    // 2 players, first = 2: 2->3, 1->4.
    assert_true(
        $startingCoins->invoke($game, [1, 2], 2) === [2 => 3, 1 => 4],
        '2 players, first=2: 3/4',
        $failures, $checks
    );

    // 1 player: always 3 coins.
    assert_true(
        $startingCoins->invoke($game, [5], 5) === [5 => 3],
        '1 player: 3 coins',
        $failures, $checks
    );

    // 3 players, non-trivial ids, first in the middle: 20->3, 30->4, 10->5.
    assert_true(
        $startingCoins->invoke($game, [10, 20, 30], 20) === [20 => 3, 30 => 4, 10 => 5],
        '3 players, first=20: rotates',
        $failures, $checks
    );

    // Invariants across a range of (ids, first) pairs: one entry per player,
    // the first player always gets 3, and the coin values are 3..(2+n).
    foreach ([
        [[1, 2, 3, 4], 2],
        [[1, 2, 3, 4], 4],
        [[7, 9], 7],
        [[42], 42],
        [[3, 1, 2, 4], 1],
    ] as [$ids, $first]) {
        $c = $startingCoins->invoke($game, $ids, $first);
        assert_true(count($c) === count($ids), "n=" . count($ids) . ": one coin entry per player", $failures, $checks);
        assert_true(($c[$first] ?? null) === 3, "first player ($first) always gets 3 coins", $failures, $checks);
        $sorted = array_values($c);
        sort($sorted);
        $expected = [];
        for ($i = 0; $i < count($ids); $i++) {
            $expected[] = 3 + $i;
        }
        assert_true($sorted === $expected, "values are 3..(2+n) for n=" . count($ids), $failures, $checks);
    }

    // -----------------------------------------------------------------------
    // 2. coercePlayerResources: string->int for the twelve resource counts.
    // -----------------------------------------------------------------------
    echo "\n[2] coercePlayerResources\n";

    // The DB returns every value as a string; the twelve resource counts must
    // become ints (id/score are left as returned).
    $players = [
        1 => [
            'id' => '1', 'score' => '0',
            'wheat' => '3', 'wine' => '0', 'stone' => '5', 'wood' => '2', 'horse' => '1',
            'coins' => '12', 'influence' => '8', 'artisans' => '3', 'achievements' => '5', 'patricians' => '3',
            'legionnaires' => '2',
            'buildingblocks' => '20',
        ],
    ];
    $coerce->invokeArgs($game, [&$players]);
    $p = $players[1];
    assert_true(
        $p['wheat'] === 3 && $p['stone'] === 5 && $p['coins'] === 12 && $p['patricians'] === 3
            && $p['legionnaires'] === 2
            && $p['achievements'] === 5 && $p['buildingblocks'] === 20,
        'string resource counts coerced to int',
        $failures, $checks
    );
    assert_true(
        is_int($p['influence']) && is_int($p['artisans']) && is_int($p['wine'])
            && is_int($p['achievements']) && is_int($p['buildingblocks']) && is_int($p['legionnaires']),
        'all twelve resources are ints',
        $failures, $checks
    );
    assert_true($p['id'] === '1' && $p['score'] === '0', 'id/score left untouched by coercion', $failures, $checks);

    // Missing resource fields default to 0.
    $players = [7 => ['id' => '7', 'score' => '0']];
    $coerce->invokeArgs($game, [&$players]);
    assert_true(
        $players[7]['wheat'] === 0 && $players[7]['coins'] === 0 && $players[7]['patricians'] === 0
            && $players[7]['legionnaires'] === 0,
        'missing resource fields default to 0',
        $failures, $checks
    );

    // Works on a list-keyed player array too (as getCollectionFromDb may return).
    $players = [['wheat' => '2', 'coins' => '4'], ['wine' => '1']];
    $coerce->invokeArgs($game, [&$players]);
    assert_true(
        $players[0]['wheat'] === 2 && $players[0]['coins'] === 4 && $players[0]['wine'] === 0,
        'coercion works on a list-keyed array',
        $failures, $checks
    );

    // -----------------------------------------------------------------------
    // 3. startingResources: the fixed bundle every player gets at game start.
    // -----------------------------------------------------------------------
    echo "\n[3] startingResources\n";

    $resources = $startingResources->invoke($game);

    // Exactly the 5 goods + influence + artisans + achievements + building
    // blocks, nothing else (the coins are per-position and handled separately by
    // startingCoins).
    $expectedSuffixes = ['wheat', 'wood', 'stone', 'wine', 'horse', 'influence', 'artisans', 'achievements', 'buildingblocks'];
    assert_true(
        array_keys($resources) === $expectedSuffixes,
        'starts with 5 goods + influence + artisans + achievements + building blocks (no extras)',
        $failures, $checks
    );

    // The 5 goods, influence and artisans all start at 1; the achievements start
    // at 4 and the building blocks at 20 (rulebook setup: each player holds 4
    // achievement tokens and 20 building blocks).
    $correct = true;
    foreach ($resources as $suffix => $value) {
        if ($suffix === 'achievements') {
            if ($value !== 4) {
                $correct = false;
            }
        } elseif ($suffix === 'buildingblocks') {
            if ($value !== 20) {
                $correct = false;
            }
        } elseif ($value !== 1) {
            $correct = false;
        }
    }
    assert_true($correct, 'goods/influence/artisans start at 1, achievements at 4, building blocks at 20', $failures, $checks);

    // The good suffixes are exactly PlayerBoard::GOODS, in order, and the two
    // special resources are appended after them (so the INSERT column order is
    // stable and matches the values).
    $goodsSuffixes = array_slice(array_keys($resources), 0, count(\Bga\Games\NovaRoma\PlayerBoard::GOODS));
    assert_true(
        $goodsSuffixes === \Bga\Games\NovaRoma\PlayerBoard::GOODS,
        'good suffixes match PlayerBoard::GOODS in order',
        $failures, $checks
    );
    assert_true(
        array_keys($resources)[5] === 'influence' && array_keys($resources)[6] === 'artisans',
        'influence and artisans follow the goods',
        $failures, $checks
    );

    // -----------------------------------------------------------------------
    // Summary
    // -----------------------------------------------------------------------
    echo "\n== Summary: $checks checks, " . count($failures) . " failure(s) ==\n";
    if (count($failures) > 0) {
        echo "FAILURES:\n";
        foreach ($failures as $f) {
            echo "  - $f\n";
        }
        exit(1);
    }
    echo "ALL TESTS PASSED\n";
    exit(0);
}
