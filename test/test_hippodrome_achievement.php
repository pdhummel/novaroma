<?php
/**
 * Standalone test for the Nova Roma Hippodrome UNCLAIMED-Achievement-token
 * stacks (the per-player supply stored in the Hippodrome area):
 *
 *   - the Hippodrome model (single source of truth): ACHIEVEMENT_TOKENS_TOTAL
 *     (7), ACHIEVEMENT_STACK_SLOTS (4), UNCLAIMED_ACHIEVEMENT_Y,
 *     unclaimedAchievements (total minus claimed, floored at 0) and
 *     unclaimedAchievementPosition (the Nth player by id ascending takes the
 *     Nth slot; X from POSITION_X, Y from UNCLAIMED_ACHIEVEMENT_Y).
 *   - Game::getUnclaimedAchievementsState(): projects the player table into the
 *     front-end shape (one entry per player, in ascending id order; the slot is
 *     the index in the FULL list so it is stable as a count drops to 0; the
 *     unclaimed count is 7 - player_achievements floored at 0), coercing the
 *     string DB values to real types.
 *
 * Each player colour has ACHIEVEMENT_TOKENS_TOTAL (7) Achievement tokens:
 * STARTING_ACHIEVEMENTS (4) start on the player's board (tracked as
 * `player_achievements`) and the other 3 are UNCLAIMED in the Hippodrome. The
 * unclaimed count is therefore the simple difference (3 at setup, 0 once all 7
 * are claimed). The front end draws a stack only for a positive count (see
 * Game.js setupUnclaimedAchievements); the backend returns every player (the
 * "display only when > 0" rule is a front-end concern).
 *
 * Run from the project root:  php test/test_hippodrome_achievement.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table (with a recording DbQuery and an in-memory
 * player table answered by getCollectionFromDb, plus the framework no-ops
 * Game.php needs at load time) and load the real Game (and its real Hippodrome /
 * ForumArea / FollowerCards / PlayerBoard dependencies) and call the methods via
 * reflection with newInstanceWithoutConstructor (bypassing the framework
 * constructor and any real database access). Mirrors test_hippodrome_wheel.php.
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

    // Recording stand-in for $this->gamestate (getUnclaimedAchievementsState does
    // not touch it; present so the loaded Game / state classes can build).
    class GamestateStub
    {
        /** @var int[] player ids passed to changeActivePlayer (newest last) */
        public array $changeActivePlayer = [];
        /** @var array<int, int|string> args passed to activeNextPlayer */
        public array $activeNextPlayer = [];

        public function changeActivePlayer($playerId): void
        {
            $this->changeActivePlayer[] = (int) $playerId;
        }

        public function activeNextPlayer($playerId = null): int
        {
            $this->activeNextPlayer[] = $playerId === null ? 'current' : (int) $playerId;
            return (int) $playerId;
        }
    }

    // Minimal stand-in so `class Game extends \Bga\GameFramework\Table` resolves
    // at declaration time, plus a recording DbQuery (getUnclaimedAchievementsState
    // issues no INSERT, so this is a no-op recorder) and an in-memory player table
    // answered by getCollectionFromDb (so the projection has rows to read). The
    // constructor is never called (newInstanceWithoutConstructor). NOTE:
    // $playerEnergy is a typed property declared on Game itself (public
    // PlayerCounter $playerEnergy), so it must NOT be re-declared here; it is
    // assigned in make_game() with a PlayerCounter stub.
    class Table
    {
        public $bga = null;
        public $gamestate = null;

        /** @var string[] recorded static::DbQuery calls (for assertions) */
        public static array $queries = [];
        /** @var array<int, array<string, mixed>> seeded player rows (the player table) */
        public static array $players = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$players = [];
        }

        // static::DbQuery — record the call (getUnclaimedAchievementsState issues
        // none; present for completeness / parity with the wheel test harness).
        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;
        }

        // getCollectionFromDb — answer the seeded player table ordered by player id
        // (the SELECT in getUnclaimedAchievementsState is
        // "SELECT player_id, player_color, player_achievements FROM player
        // ORDER BY player_id"). Everything else returns [].
        public function getCollectionFromDb($sql)
        {
            $sql = (string) $sql;
            if (preg_match('/FROM\s+`?player`?\s/i', $sql)) {
                $rows = array_values(self::$players);
                usort($rows, static fn (array $a, array $b): int => (int) $a['player_id'] <=> (int) $b['player_id']);
                return $rows;
            }
            return [];
        }

        // Framework methods the loaded Game references at load time, stubbed so
        // the real class builds. (getUnclaimedAchievementsState needs none of
        // these; they keep the require list identical to the wheel test.)
        public function getGameinfos(): array
        {
            return ['player_colors' => ['800080', 'ffff00', 'add8e6', 'ffc0cb']];
        }
    }
}

namespace Bga\GameFramework\Components\Counters {
    // Minimal stand-in for the framework's PlayerCounter: the Game class declares
    // `public PlayerCounter $playerEnergy`, so make_game() assigns an instance.
    class PlayerCounter
    {
        public function __construct()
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
    use Bga\Games\NovaRoma\Hippodrome;
    use Bga\Games\NovaRoma\Game;

    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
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

    function assert_eq($expected, $actual, string $msg, array &$failures, int &$checks): void
    {
        $checks++;
        if ($expected !== $actual) {
            $failures[] = $msg . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')';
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

    /** Seed the player table with [id => [color, achievements]] pairs. */
    function seed_players(array $players): void
    {
        Table::$players = [];
        foreach ($players as $id => $spec) {
            Table::$players[] = [
                'player_id'          => (int) $id,
                'player_color'       => (string) $spec['color'],
                'player_achievements'=> (int) $spec['achievements'],
            ];
        }
    }

    // The four game colours (gameinfos.jsonc player_colors), in the default
    // assignment order (player id ascending).
    const PURPLE = '800080';
    const YELLOW = 'ffff00';
    const BLUE   = 'add8e6';
    const PINK   = 'ffc0cb';

    echo "== Hippodrome (unclaimed Achievement tokens) tests ==\n";

    // -----------------------------------------------------------------------
    // 1. The Hippodrome unclaimed-Achievement constants.
    // -----------------------------------------------------------------------
    echo "\n[1] Hippodrome unclaimed-Achievement constants\n";

    // Each player colour has 7 Achievement tokens total (4 on the board + 3
    // unclaimed).
    assert_eq(7, Hippodrome::ACHIEVEMENT_TOKENS_TOTAL, 'ACHIEVEMENT_TOKENS_TOTAL is 7', $failures, $checks);
    // One slot per player (the game supports 1-4), so the Nth player (by id
    // ascending) takes the Nth slot.
    assert_eq(4, Hippodrome::ACHIEVEMENT_STACK_SLOTS, 'ACHIEVEMENT_STACK_SLOTS is 4 (max players)', $failures, $checks);
    // The stack row sits above the red track (TRACK_Y['red'] = 53.42): the row Y
    // must be smaller (further up the board).
    assert_true(
        Hippodrome::UNCLAIMED_ACHIEVEMENT_Y < Hippodrome::TRACK_Y['red'],
        'UNCLAIMED_ACHIEVEMENT_Y is above the red (top) race track',
        $failures,
        $checks
    );
    // 7 total - 4 claimed at setup = 3 unclaimed at setup (the task's "the other
    // 3 are unclaimed").
    assert_eq(3, Hippodrome::unclaimedAchievements(4), 'unclaimed at setup (4 claimed) is 3', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. unclaimedAchievements: total minus claimed, floored at 0.
    // -----------------------------------------------------------------------
    echo "\n[2] unclaimedAchievements(claimed)\n";

    // 0 claimed -> all 7 unclaimed; 4 -> 3; 7 -> 0 (all claimed).
    assert_eq(7, Hippodrome::unclaimedAchievements(0), '0 claimed -> 7 unclaimed', $failures, $checks);
    assert_eq(3, Hippodrome::unclaimedAchievements(4), '4 claimed -> 3 unclaimed (the setup value)', $failures, $checks);
    assert_eq(1, Hippodrome::unclaimedAchievements(6), '6 claimed -> 1 unclaimed', $failures, $checks);
    assert_eq(0, Hippodrome::unclaimedAchievements(7), '7 claimed -> 0 unclaimed (all claimed)', $failures, $checks);
    // A count over the total (should not happen) floors at 0 unclaimed (never
    // negative).
    assert_eq(0, Hippodrome::unclaimedAchievements(8), '8 claimed (> total) -> 0 unclaimed (floored)', $failures, $checks);
    assert_eq(0, Hippodrome::unclaimedAchievements(100), '100 claimed -> 0 unclaimed (floored)', $failures, $checks);
    // A negative claimed is treated as 0 claimed (all tokens unclaimed).
    assert_eq(7, Hippodrome::unclaimedAchievements(-1), '-1 claimed -> 7 unclaimed (floored at 0 claimed)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. unclaimedAchievementPosition: the Nth player (by id ascending) takes
    //    the Nth slot (X from POSITION_X[N], Y from UNCLAIMED_ACHIEVEMENT_Y);
    //    out of range throws.
    // -----------------------------------------------------------------------
    echo "\n[3] unclaimedAchievementPosition(index)\n";

    // Each of the 4 slots maps to (POSITION_X[N], UNCLAIMED_ACHIEVEMENT_Y).
    for ($i = 0; $i < Hippodrome::ACHIEVEMENT_STACK_SLOTS; $i++) {
        $p = Hippodrome::unclaimedAchievementPosition($i);
        assert_eq((float) Hippodrome::POSITION_X[$i], (float) $p['x'], "slot $i x = POSITION_X[$i]", $failures, $checks);
        assert_eq((float) Hippodrome::UNCLAIMED_ACHIEVEMENT_Y, (float) $p['y'], "slot $i y = UNCLAIMED_ACHIEVEMENT_Y", $failures, $checks);
        assert_true(is_float($p['x']) && is_float($p['y']), "slot $i x/y are floats", $failures, $checks);
    }
    // The row is horizontal (all slots share the Y) and the X is increasing
    // left to right (the slots line up above the first N track positions).
    $xs = [];
    for ($i = 0; $i < Hippodrome::ACHIEVEMENT_STACK_SLOTS; $i++) {
        $xs[] = (float) Hippodrome::unclaimedAchievementPosition($i)['x'];
    }
    assert_true(
        $xs[0] < $xs[1] && $xs[1] < $xs[2] && $xs[2] < $xs[3],
        'the 4 slot X positions increase left to right',
        $failures,
        $checks
    );
    // Out of range throws (the slot must be a valid player index 0..3).
    $threw = false;
    try { Hippodrome::unclaimedAchievementPosition(-1); } catch (\InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'slot -1 (out of range) throws', $failures, $checks);
    $threw = false;
    try { Hippodrome::unclaimedAchievementPosition(4); } catch (\InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'slot 4 (== ACHIEVEMENT_STACK_SLOTS, out of range) throws', $failures, $checks);
    $threw = false;
    try { Hippodrome::unclaimedAchievementPosition(99); } catch (\InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'slot 99 (far out of range) throws', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. getUnclaimedAchievementsState (projection): one entry per player in
    //    ascending id order; the slot is the index in the FULL list (stable as a
    //    count drops to 0); the unclaimed count is 7 - player_achievements
    //    floored at 0; the string DB values are coerced to real types.
    // -----------------------------------------------------------------------
    echo "\n[4] getUnclaimedAchievementsState projects and coerces the rows\n";

    // A 4-player table with varied claimed counts, seeded in a deliberately
    // UN-ordered way (ids 30, 10, 20, 40) to prove the projection orders by
    // player id ascending (the SQL's ORDER BY player_id). make_game() FIRST (it
    // resets the store), then seed_players() so the rows survive.
    $g = make_game();
    seed_players([
        30 => ['color' => BLUE,   'achievements' => 4],  // 3 unclaimed -> slot 1
        10 => ['color' => PURPLE, 'achievements' => 7],  // 0 unclaimed -> slot 0
        20 => ['color' => YELLOW, 'achievements' => 4],  // 3 unclaimed -> slot 2
        40 => ['color' => PINK,   'achievements' => 0],  // 7 unclaimed -> slot 3
    ]);
    $state = $g->getUnclaimedAchievementsState();

    // Every player is returned (the projection is complete; the "display only
    // when > 0" rule is a front-end concern).
    assert_eq(4, count($state), 'getUnclaimedAchievementsState returns one entry per player (4)', $failures, $checks);

    // The order is player id ascending (10, 20, 30, 40) and the slot is the index
    // in that FULL list — so player 10 is slot 0 even though its count is 0.
    $ids = array_map(static fn (array $e): int => $e['player_id'], $state);
    assert_eq([10, 20, 30, 40], $ids, 'state is ordered by player id ascending', $failures, $checks);

    // Each entry carries exactly the front-end keys in order.
    assert_eq(
        ['id', 'player_id', 'color', 'count', 'left', 'top'],
        array_keys($state[0]),
        'each entry carries exactly the front-end keys in order',
        $failures,
        $checks
    );

    // Player 10 (purple, 7 claimed -> 0 unclaimed) is slot 0 with count 0 and the
    // slot-0 coordinates; the count is 0 but the entry is STILL returned (the
    // front end omits the 0-count stack).
    $p10 = $state[0];
    assert_eq('nr-unclaimed-achievement-10', $p10['id'], 'player 10 id is nr-unclaimed-achievement-10', $failures, $checks);
    assert_true($p10['player_id'] === 10 && is_int($p10['player_id']), 'player 10 player_id coerced to int', $failures, $checks);
    assert_eq(PURPLE, $p10['color'], 'player 10 colour is its hex (purple)', $failures, $checks);
    assert_true(is_string($p10['color']), 'player 10 colour is a string', $failures, $checks);
    assert_eq(0, $p10['count'], 'player 10 (7 claimed) has 0 unclaimed', $failures, $checks);
    assert_true(is_int($p10['count']), 'player 10 count coerced to int', $failures, $checks);
    assert_true(
        $p10['left'] === (float) Hippodrome::POSITION_X[0] && is_float($p10['left'])
            && $p10['top'] === (float) Hippodrome::UNCLAIMED_ACHIEVEMENT_Y && is_float($p10['top']),
        'player 10 (slot 0) left/top match POSITION_X[0] / UNCLAIMED_ACHIEVEMENT_Y (floats)',
        $failures,
        $checks
    );

    // Player 20 (yellow, 4 claimed -> 3 unclaimed) is slot 1.
    $p20 = $state[1];
    assert_eq(3, $p20['count'], 'player 20 (4 claimed) has 3 unclaimed', $failures, $checks);
    assert_true(
        $p20['left'] === (float) Hippodrome::POSITION_X[1]
            && $p20['top'] === (float) Hippodrome::UNCLAIMED_ACHIEVEMENT_Y,
        'player 20 (slot 1) left/top match POSITION_X[1] / UNCLAIMED_ACHIEVEMENT_Y',
        $failures,
        $checks
    );

    // Player 40 (pink, 0 claimed -> 7 unclaimed) is slot 3 (the last).
    $p40 = $state[3];
    assert_eq(7, $p40['count'], 'player 40 (0 claimed) has 7 unclaimed', $failures, $checks);
    assert_true(
        $p40['left'] === (float) Hippodrome::POSITION_X[3]
            && $p40['top'] === (float) Hippodrome::UNCLAIMED_ACHIEVEMENT_Y,
        'player 40 (slot 3) left/top match POSITION_X[3] / UNCLAIMED_ACHIEVEMENT_Y',
        $failures,
        $checks
    );

    // The slot is the index in the FULL ascending list, independent of the count:
    // a player who drops to 0 keeps their slot (their neighbours keep theirs too).
    $slotsByPlayer = [];
    foreach ($state as $i => $e) {
        $slotsByPlayer[$e['player_id']] = $i;
    }
    assert_eq(0, $slotsByPlayer[10], 'player 10 keeps slot 0 even with 0 unclaimed', $failures, $checks);
    assert_eq(3, $slotsByPlayer[40], 'player 40 keeps slot 3 (the last) with 7 unclaimed', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. Edge cases for the projection.
    // -----------------------------------------------------------------------
    echo "\n[5] getUnclaimedAchievementsState edge cases\n";

    // An empty player table yields an empty state.
    $g = make_game();
    seed_players([]);
    assert_eq([], $g->getUnclaimedAchievementsState(), 'empty player table yields an empty state', $failures, $checks);

    // A single player is slot 0 with 7 unclaimed (0 claimed).
    $g = make_game();
    seed_players([1 => ['color' => PINK, 'achievements' => 0]]);
    $state = $g->getUnclaimedAchievementsState();
    assert_eq(1, count($state), 'one player -> one entry', $failures, $checks);
    assert_eq('nr-unclaimed-achievement-1', $state[0]['id'], 'the single player id is nr-unclaimed-achievement-1', $failures, $checks);
    assert_eq(7, $state[0]['count'], 'the single player (0 claimed) has 7 unclaimed', $failures, $checks);
    assert_true(
        $state[0]['left'] === (float) Hippodrome::POSITION_X[0]
            && $state[0]['top'] === (float) Hippodrome::UNCLAIMED_ACHIEVEMENT_Y,
        'the single player (slot 0) left/top match POSITION_X[0] / UNCLAIMED_ACHIEVEMENT_Y',
        $failures,
        $checks
    );

    // A player who has claimed all 7 has 0 unclaimed (the front end omits the
    // stack, but the entry is still present with count 0).
    $g = make_game();
    seed_players([1 => ['color' => PURPLE, 'achievements' => 7]]);
    $state = $g->getUnclaimedAchievementsState();
    assert_eq(0, $state[0]['count'], 'a player with 7 claimed has 0 unclaimed', $failures, $checks);

    // The projection issues no DbQuery (it only reads via getCollectionFromDb).
    $g = make_game();
    seed_players([1 => ['color' => PURPLE, 'achievements' => 4]]);
    $g->getUnclaimedAchievementsState();
    assert_eq([], Table::$queries, 'getUnclaimedAchievementsState issues no DbQuery (read-only)', $failures, $checks);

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
