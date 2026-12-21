<?php
/**
 * Regression test for Game::setupNewGame active-player selection.
 *
 * The first player (the First Player Token holder) must be the ACTIVE player
 * when the game starts, so that the Emperor Phase (the first ACTIVE_PLAYER
 * state, returned by setupNewGame) runs for the first player — the first player
 * is the one who places the Emperor, and the Forum Phase then re-activates the
 * SAME first player (changeActivePlayer) so it is also the first to place a
 * Patrician.
 *
 * The bug: setupNewGame activated the first player with activeNextPlayer($firstPlayerId),
 * which (per the BGA framework) activates the player *after* $firstPlayerId. The
 * successor therefore placed the Emperor while the first player placed the first
 * Patrician — two different players. The fix uses
 * gamestate->changeActivePlayer($firstPlayerId) to select the first player
 * directly.
 *
 * Run from the project root:  php test/test_game_setup_firstplayer.php
 *
 * The real BGA framework (Table, gamestate, playerEnergy, getGameinfos, ...)
 * only exists on the BGA server. We stub a minimal Table (parent of Game) plus
 * in-memory globals, a recording gamestate and a no-op playerEnergy, then load
 * the real Game (and its real ForumArea / PlayerBoard dependencies) and call the
 * protected setupNewGame via reflection (newInstanceWithoutConstructor bypasses
 * the framework constructor and any real database access; static::DbQuery is
 * recorded, not executed).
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
    // so we can assert WHICH one setupNewGame used (changeActivePlayer = the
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
    // called — newInstanceWithoutConstructor). The framework methods setupNewGame
    // reaches through $this are no-ops / fixed returns here. NOTE: $playerEnergy
    // is a typed property declared on Game itself (public PlayerCounter
    // $playerEnergy), so it must NOT be re-declared here; it is assigned in
    // make_game() with a PlayerCounter stub (see the Components\Counters block).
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

        // static::DbQuery — record the call (setupNewGame issues the player
        // INSERT plus the forum_action / emperor_stack / hippodrome_chariot /
        // hippodrome_wheel INSERTs from the private setup helpers; none of it is
        // executed).
        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;
        }

        // getCollectionFromDb — setupWheels reads the players from the player
        // table to build the wheel set. The recording DbQuery does not apply the
        // player INSERT (it is recorded only), so this returns an empty player
        // table: setupWheels then builds zero wheels (its players x tracks guard
        // is 0 === 0) and records an empty wheel INSERT. This test exercises the
        // active-player selection, not the wheels, so the empty player table is
        // fine here. (The dedicated wheel test, test_hippodrome_wheel.php, seeds
        // the player table to exercise the wheel set.)
        public function getCollectionFromDb($sql)
        {
            return [];
        }

        // Framework methods setupNewGame calls through $this, stubbed as no-ops /
        // fixed returns so the real setup flow runs to the end.
        public function getGameinfos(): array
        {
            return ['player_colors' => []];
        }

        public function reattributeColorsBasedOnPreferences($players, $colors): void
        {
        }

        public function reloadPlayersBasicInfos(): void
        {
        }

        // A Table method in the real framework: whether this is the Solo variant.
        // setupEmperorStack consults it for the starting stack size; force the
        // standard (non-Solo) path here.
        public function isSoloGame(): bool
        {
            return false;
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

namespace Bga\GameFramework\Components\Counters {
    // Minimal stand-in for the framework's PlayerCounter: the Game class
    // declares `public PlayerCounter $playerEnergy`, so setupNewGame's
    // `$this->playerEnergy->initDb(...)` needs a real instance of a class with
    // that name. Only initDb (called by setupNewGame) is exercised; it is a
    // no-op here.
    class PlayerCounter
    {
        public function __construct()
        {
        }

        public function initDb($playerIds, int $initialValue = 2): void
        {
        }
    }
}

namespace Bga\GameFramework\States {
    // Minimal stand-in for the framework's GameState (a no-op constructor that
    // accepts the same named args, enough for the loaded state classes to build).
    class GameState
    {
        public function __construct($game, $id = 0, $type = null, array $options = [])
        {
        }
    }
}

namespace {
    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\Components\Counters\PlayerCounter;
    use Bga\GameFramework\GamestateStub;
    use Bga\GameFramework\Table;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\States\EmperorPhase;

    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/EstateTiles.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/EmperorPhase.php';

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

    /** Build a Game with a fresh globals store + recording gamestate + stubs. */
    function make_game(): Game
    {
        Table::reset();
        $ref = new ReflectionClass(Game::class);
        $game = $ref->newInstanceWithoutConstructor();
        $game->bga = new BgaStub();
        $game->gamestate = new GamestateStub();
        $game->playerEnergy = new PlayerCounter();
        return $game;
    }

    /** Run the real (protected) setupNewGame with the given players map. */
    function run_setup(Game $game, array $players): string
    {
        $ref = new ReflectionMethod(Game::class, 'setupNewGame');
        $ref->setAccessible(true);
        return $ref->invoke($game, $players);
    }

    echo "== setupNewGame active-player tests ==\n";

    // -----------------------------------------------------------------------
    // 1. Single player: the first (only) player is activated directly, and
    //    activeNextPlayer is never used (a regression back to activeNextPlayer
    //    would activate a non-existent player and be caught here).
    // -----------------------------------------------------------------------
    echo "\n[1] single player is activated directly\n";

    $g = make_game();
    $next = run_setup($g, [7 => ['player_name' => 'only']]);
    assert_true($next === EmperorPhase::class, 'returns EmperorPhase (the first state)', $failures, $checks);
    assert_true(
        $g->gamestate->changeActivePlayer === [7],
        'changeActivePlayer(7) activates the first player directly',
        $failures,
        $checks
    );
    assert_true(
        $g->gamestate->activeNextPlayer === [],
        'activeNextPlayer is NOT called (that would skip the first player)',
        $failures,
        $checks
    );

    // -----------------------------------------------------------------------
    // 2. Two players: the active player is one of the two (the random First
    //    Player Token holder), activated via changeActivePlayer exactly once,
    //    and activeNextPlayer is never used. Loop several times to exercise both
    //    random outcomes.
    // -----------------------------------------------------------------------
    echo "\n[2] two players: a real player is activated, never the successor\n";

    for ($i = 0; $i < 12; $i++) {
        $g = make_game();
        $next = run_setup($g, [
            10 => ['player_name' => 'a'],
            20 => ['player_name' => 'b'],
        ]);
        assert_true($next === EmperorPhase::class, "run $i: returns EmperorPhase", $failures, $checks);
        $cap = $g->gamestate->changeActivePlayer;
        assert_true(
            count($cap) === 1 && in_array((int) $cap[0], [10, 20], true),
            "run $i: changeActivePlayer is called once with a real player id",
            $failures,
            $checks
        );
        assert_true($g->gamestate->activeNextPlayer === [], "run $i: activeNextPlayer is NOT called", $failures, $checks);
    }

    // -----------------------------------------------------------------------
    // 3. The first-player global is persisted to the id that was activated (the
    //    first_player global and the active player must agree).
    // -----------------------------------------------------------------------
    echo "\n[3] the first_player global matches the activated player\n";

    $g = make_game();
    run_setup($g, [3 => ['player_name' => 'c']]);
    $first = (int) $g->bga->globals->get('first_player', 0);
    assert_true($first === 3, 'first_player global is 3', $failures, $checks);
    assert_true($g->gamestate->changeActivePlayer === [3], 'the activated player is the first_player', $failures, $checks);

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
