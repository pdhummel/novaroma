<?php
/**
 * Regression test for ForumPhase::onEnteringState: it must activate the round's
 * FIRST player (the First Player Token holder) so that the first player is the
 * first to place a Patrician in the Forum Phase — NOT the next player after it.
 *
 * The bug: onEnteringState called activeNextPlayer($firstPlayer), which (per the
 * BGA framework) activates the player *after* $firstPlayer, skipping the first
 * player and letting the next player place the first Patrician. The fix uses
 * gamestate->changeActivePlayer($firstPlayer) to select the first player
 * directly.
 *
 * Run from the project root:  php test/test_forum_phase.php
 *
 * The real BGA framework (Table, GameState, StateType, gamestate) only exists on
 * the BGA server. We stub a minimal Table (parent of Game) + an in-memory globals
 * store + a recording gamestate, then load the real Game + ForumPhase and call
 * onEnteringState directly.
 */

namespace Bga\GameFramework {
    // In-memory stand-in for the modern $this->bga->globals typed store.
    class Globals
    {
        /** @var array<string, mixed> */
        public array $store = [];

        public function get($key, $default = null)
        {
            return $this->store[$key] ?? $default;
        }

        public function set($key, $value): void
        {
            $this->store[$key] = $value;
        }
    }

    // Minimal stand-in for $this->bga (only the globals store is used here).
    class BgaStub
    {
        public Globals $globals;

        public function __construct()
        {
            $this->globals = new Globals();
        }
    }

    // Recording stand-in for $this->gamestate: captures the active-player calls
    // so we can assert WHICH one onEnteringState used (changeActivePlayer = the
    // first player directly; activeNextPlayer = the player after it, the bug).
    class GamestateStub
    {
        /** @var int[] player ids passed to changeActivePlayer (newest last) */
        public array $changeActivePlayer = [];
        /** @var array<int, int|string> args passed to activeNextPlayer */
        public array $activeNextPlayer = [];

        public function changeActivePlayer($playerId): void
        {
            $this->changeActivePlayer[] = (int)$playerId;
        }

        public function activeNextPlayer($playerId = null): int
        {
            // Record null (cycling from the current player) distinctly.
            $this->activeNextPlayer[] = $playerId === null ? 'current' : (int)$playerId;
            return (int)$playerId;
        }
    }

    // Minimal stand-in so `class Game extends \Bga\GameFramework\Table` resolves
    // at declaration time, plus an in-memory query log (the constructor is never
    // called — newInstanceWithoutConstructor).
    class Table
    {
        public $bga = null;
        public $gamestate = null;

        /** @var string[] recorded static::DbQuery calls (for assertions) */
        public static array $queries = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
        }

        // ---------------------------------------------------------------------
        // static::DbQuery — record the call (resetForumPlacements issues a
        // DELETE; nothing else is exercised by ForumPhase::onEnteringState).
        // ---------------------------------------------------------------------
        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;
        }

        // activeNextPlayer is a Game/Table method in the real framework that
        // advances to the next player via gamestate. We mirror that by routing
        // the call to the recording gamestate, so a regression back to
        // activeNextPlayer($firstPlayer) is caught as a clean assertion failure
        // (activeNextPlayer was called) rather than a fatal "undefined method".
        public function activeNextPlayer($playerId = null): int
        {
            return $this->gamestate->activeNextPlayer($playerId);
        }
    }

    // Minimal stand-in for the framework's StateType (only the constants the
    // loaded state classes reference at construction time are needed).
    class StateType
    {
        public const GAME = 'game';
        public const ACTIVE_PLAYER = 'active_player';
        public const MULTIPLE_ACTIVE_PLAYER = 'multipleactiveplayer';
        public const PRIVATE = 'private';
    }
}

namespace Bga\GameFramework\States {
    // Minimal stand-in for the framework's GameState. The real one registers the
    // state with the framework; here a no-op constructor that accepts the same
    // named args (id / type) is enough for the loaded state class to construct.
    class GameState
    {
        public function __construct($game, $id = 0, $type = null, array $options = [])
        {
        }
    }
}

namespace {
    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\GamestateStub;
    use Bga\GameFramework\Table;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\States\ForumPhase;
    use Bga\Games\NovaRoma\States\ForumTurn;

    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumPhase.php';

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

    /** Build a Game with a fresh globals store + a recording gamestate mock. */
    function make_game(): Game
    {
        Table::reset();
        $ref = new ReflectionClass(Game::class);
        $game = $ref->newInstanceWithoutConstructor();
        $game->bga = new BgaStub();
        $game->gamestate = new GamestateStub();
        return $game;
    }

    /** Enter the Forum Phase and return the next state class it hands off to. */
    function enter_forum_phase(Game $game): string
    {
        return (new ForumPhase($game))->onEnteringState(0);
    }

    echo "== ForumPhase::onEnteringState tests ==\n";

    // -----------------------------------------------------------------------
    // 1. The first player (FPT holder) is activated directly — the fix.
    // -----------------------------------------------------------------------
    echo "\n[1] the first player is activated\n";

    $g = make_game();
    $g->bga->globals->set('first_player', 7);
    $next = enter_forum_phase($g);
    assert_true($next === ForumTurn::class, 'hands off to ForumTurn', $failures, $checks);
    assert_true($g->gamestate->changeActivePlayer === [7], 'changeActivePlayer(7) activates the first player directly', $failures, $checks);
    assert_true($g->gamestate->activeNextPlayer === [], 'activeNextPlayer is NOT called (that would skip the first player)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. The phase is marked "forum" (the global the front end reads).
    // -----------------------------------------------------------------------
    echo "\n[2] the phase is marked forum\n";

    $g = make_game();
    $g->bga->globals->set('first_player', 3);
    enter_forum_phase($g);
    assert_true($g->getPhase() === Game::PHASE_FORUM, 'phase is set to forum', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. The Forum is given a fresh slate for the round (one DELETE).
    // -----------------------------------------------------------------------
    echo "\n[3] the Forum is reset for the round\n";

    $g = make_game();
    $g->bga->globals->set('first_player', 2);
    enter_forum_phase($g);
    $delete = array_filter(Table::$queries, static fn ($q) => stripos($q, 'DELETE FROM `forum_placement`') !== false);
    assert_true(count($delete) === 1, 'resetForumPlacements issued exactly one DELETE', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. No first player set (first_player = 0): activate no one.
    // -----------------------------------------------------------------------
    echo "\n[4] no first player set -> no activation\n";

    $g = make_game();
    enter_forum_phase($g);
    assert_true($g->gamestate->changeActivePlayer === [], 'changeActivePlayer is not called when first_player = 0', $failures, $checks);
    assert_true($g->gamestate->activeNextPlayer === [], 'activeNextPlayer is not called when first_player = 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. The first-player id is passed through unchanged (any id, not just a low
    //    one — guarding against a "first = ascending player id" regression).
    // -----------------------------------------------------------------------
    echo "\n[5] the first-player id is passed through unchanged\n";

    foreach ([1, 2, 3, 4, 42] as $fp) {
        $g = make_game();
        $g->bga->globals->set('first_player', $fp);
        enter_forum_phase($g);
        assert_true($g->gamestate->changeActivePlayer === [$fp], "first_player=$fp -> changeActivePlayer($fp)", $failures, $checks);
    }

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
