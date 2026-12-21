<?php
/**
 * Standalone test for the Nova Roma Hippodrome WHEEL tokens (the player race
 * positions on the 3 tracks), added for the wheel-token setup (rulebook setup
 * step 10):
 *
 *   - the Hippodrome track geometry + wheel model (single source of truth):
 *     TRACK_COLORS / TRACK_POSITIONS / TRACK_Y / POSITION_X, trackPosition,
 *     wheels (one per player per track at position 0, stacked by player id) and
 *     buildWheelInsertValues.
 *   - Game::setupWheels(): reads the players, builds the wheel set (one per
 *     player per track) and persists it to hippodrome_wheel (mirrors
 *     setupHippodrome — the catalog + positions come from Hippodrome).
 *   - Game::setupNewGame(): wires setupWheels in (the hippodrome_wheel INSERT is
 *     issued at game start, after the hippodrome_chariot INSERT).
 *   - Game::getWheelsState(): projects the hippodrome_wheel rows into the
 *     front-end shape, coercing the string DB values to real types, in the SQL's
 *     stable order (track, position, stack_order).
 *
 * Run from the project root:  php test/test_hippodrome_wheel.php
 *
 * Mirrors test_hippodrome.php (the chariots): Game extends the BGA framework
 * Table class, which only exists on the BGA server. We stub a minimal Table
 * (with a recording DbQuery that also applies the hippodrome_wheel INSERT to an
 * in-memory store, a seeded player table answered by getCollectionFromDb, and
 * the framework no-ops setupNewGame needs) plus the recording gamestate and the
 * modern globals store, then load the real Game (and its real Hippodrome /
 * ForumArea / FollowerCards / PlayerBoard dependencies) and call the methods via
 * reflection with newInstanceWithoutConstructor (bypassing the framework
 * constructor and any real database access).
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
    // setupNewGame makes (changeActivePlayer = the first player directly).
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
    // at declaration time, plus a recording DbQuery (captures the INSERT the
    // setup helpers issue and applies the hippodrome_wheel INSERT to the
    // in-memory store) and a seeded player table + in-memory hippodrome_wheel
    // store answered by getCollectionFromDb (so setupWheels has players to read
    // and getWheelsState has rows to project). The constructor is never called
    // (newInstanceWithoutConstructor). NOTE: $playerEnergy is a typed property
    // declared on Game itself (public PlayerCounter $playerEnergy), so it must
    // NOT be re-declared here; it is assigned in make_game() with a PlayerCounter
    // stub.
    class Table
    {
        public $bga = null;
        public $gamestate = null;

        /** @var string[] recorded static::DbQuery calls (for assertions) */
        public static array $queries = [];
        /** @var array<int, array<string, mixed>> seeded player rows (the player table) */
        public static array $players = [];
        /** @var array<int, array<string, mixed>> in-memory hippodrome_wheel rows */
        public static array $hippodromeWheels = [];

        public function __construct()
        {
        }

        /** Reset the in-memory stores between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$players = [];
            self::$hippodromeWheels = [];
        }

        // static::DbQuery — record the call and apply the hippodrome_wheel INSERT
        // to the in-memory store (so a later getWheelsState can read it). The
        // other INSERTs (player / forum_action / emperor_stack / follower_deck /
        // hippodrome_chariot) are recorded only.
        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;

            if (preg_match('/INSERT INTO\s+`?hippodrome_wheel`?\s*\(([^)]*)\)\s*VALUES\s*(.+)/is', $sql, $m)) {
                $columns = array_map('trim', explode(',', $m[1]));
                // Split the VALUES list into the top-level tuples (no nesting here).
                $tuples = preg_split('/\),\s*\(/', trim($m[2], '()'));
                foreach ($tuples as $tuple) {
                    if (trim($tuple) === '') {
                        continue; // empty VALUES (no wheels) — nothing to apply
                    }
                    $fields = array_map(
                        static fn ($f): string => trim($f, " \t\n\r'\""),
                        explode(',', $tuple)
                    );
                    $row = [];
                    foreach ($columns as $i => $col) {
                        $row[$col] = $fields[$i] ?? null;
                    }
                    self::$hippodromeWheels[] = $row;
                }
            }
        }

        // getCollectionFromDb — answer the seeded player table and the in-memory
        // hippodrome_wheel store. The player SELECT (setupWheels) returns the
        // seeded players ordered by player id; the wheel SELECT (getWheelsState)
        // returns the recorded wheels ordered by (track, position, stack_order).
        // Everything else (chariots, etc.) returns [].
        public function getCollectionFromDb($sql)
        {
            $sql = (string) $sql;
            if (preg_match('/FROM\s+`?hippodrome_wheel`?/i', $sql)) {
                $rows = array_values(self::$hippodromeWheels);
                usort($rows, static function (array $a, array $b): int {
                    return (strcmp((string) $a['track'], (string) $b['track'])
                        ?: (int) $a['position'] <=> (int) $b['position']
                        ?: (int) $a['stack_order'] <=> (int) $b['stack_order']);
                });
                return $rows;
            }
            if (preg_match('/FROM\s+`?player`?\s/i', $sql)) {
                $rows = array_values(self::$players);
                usort($rows, static fn (array $a, array $b): int => (int) $a['player_id'] <=> (int) $b['player_id']);
                return $rows;
            }
            return [];
        }

        // Framework methods setupNewGame calls through $this, stubbed as no-ops /
        // fixed returns so the real setup flow runs to the end.
        public function getGameinfos(): array
        {
            return ['player_colors' => ['800080', 'ffff00', 'add8e6', 'ffc0cb']];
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
        // the call to the recording gamestate.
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
    // Minimal stand-in for the framework's PlayerCounter: the Game class declares
    // `public PlayerCounter $playerEnergy`, so setupNewGame's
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
    use Bga\Games\NovaRoma\Hippodrome;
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

    /** Seed the player table with the given [id => hex colour] pairs. */
    function seed_players(array $players): void
    {
        Table::$players = [];
        foreach ($players as $id => $color) {
            Table::$players[] = ['player_id' => (int) $id, 'player_color' => (string) $color];
        }
    }

    // The four game colours (gameinfos.jsonc player_colors), in the default
    // assignment order (player id ascending -> the order setupNewGame shifts them
    // off the default list).
    const PURPLE = '800080';
    const YELLOW = 'ffff00';
    const BLUE   = 'add8e6';
    const PINK   = 'ffc0cb';

    echo "== Hippodrome (wheel tokens) tests ==\n";

    // -----------------------------------------------------------------------
    // 1. The Hippodrome track geometry + wheel constants.
    // -----------------------------------------------------------------------
    echo "\n[1] Hippodrome track geometry + constants\n";

    assert_eq(['red', 'blue', 'white'], Hippodrome::TRACK_COLORS, 'TRACK_COLORS are red / blue / white (top to bottom)', $failures, $checks);
    assert_eq(Hippodrome::COLORS, Hippodrome::TRACK_COLORS, 'TRACK_COLORS mirror the chariot COLORS', $failures, $checks);
    assert_eq(8, Hippodrome::TRACK_POSITIONS, 'TRACK_POSITIONS is 8', $failures, $checks);
    assert_eq(3, count(Hippodrome::TRACK_Y), 'TRACK_Y has one Y per track (3)', $failures, $checks);
    assert_eq(8, count(Hippodrome::POSITION_X), 'POSITION_X has one X per position (8)', $failures, $checks);
    // The Y rows are strictly increasing top to bottom (red, blue, white).
    assert_true(
        Hippodrome::TRACK_Y['red'] < Hippodrome::TRACK_Y['blue'] && Hippodrome::TRACK_Y['blue'] < Hippodrome::TRACK_Y['white'],
        'TRACK_Y rows increase top to bottom (red < blue < white)',
        $failures,
        $checks
    );

    // -----------------------------------------------------------------------
    // 2. trackPosition: (track, position) -> (x, y); invalid throws.
    // -----------------------------------------------------------------------
    echo "\n[2] trackPosition\n";

    // Each track/position maps to (POSITION_X[position], TRACK_Y[track]).
    foreach (Hippodrome::TRACK_COLORS as $ti => $track) {
        foreach (range(0, Hippodrome::TRACK_POSITIONS - 1) as $pos) {
            $p = Hippodrome::trackPosition($track, $pos);
            assert_eq((float) Hippodrome::POSITION_X[$pos], (float) $p['x'], "trackPosition($track, $pos) x = POSITION_X[$pos]", $failures, $checks);
            assert_eq((float) Hippodrome::TRACK_Y[$track], (float) $p['y'], "trackPosition($track, $pos) y = TRACK_Y[$track]", $failures, $checks);
        }
    }
    // The three tracks of one position share the X but differ in Y.
    $red0 = Hippodrome::trackPosition('red', 0);
    $blue0 = Hippodrome::trackPosition('blue', 0);
    $white0 = Hippodrome::trackPosition('white', 0);
    assert_eq($red0['x'], $blue0['x'], 'the three tracks share position-0 X', $failures, $checks);
    assert_true($red0['y'] !== $blue0['y'] && $blue0['y'] !== $white0['y'], 'the three tracks have distinct Y', $failures, $checks);
    // Invalid track / position throws.
    $threw = false;
    try { Hippodrome::trackPosition('green', 0); } catch (\InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'trackPosition of an unknown track throws', $failures, $checks);
    $threw = false;
    try { Hippodrome::trackPosition('red', 8); } catch (\InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'trackPosition of position 8 (out of range) throws', $failures, $checks);
    $threw = false;
    try { Hippodrome::trackPosition('red', -1); } catch (\InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'trackPosition of position -1 (out of range) throws', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. wheels(): one wheel per player per track at position 0, stacked by
    //    player id ascending (0 = top of the stack). Deterministic regardless of
    //    the order the players are passed in.
    // -----------------------------------------------------------------------
    echo "\n[3] wheels() initial set\n";

    // 3 players -> 9 wheels (3 x 3).
    $three = [
        ['player_id' => 10, 'player_color' => PURPLE],
        ['player_id' => 20, 'player_color' => YELLOW],
        ['player_id' => 30, 'player_color' => BLUE],
    ];
    $w = Hippodrome::wheels($three);
    assert_eq(9, count($w), '3 players -> 9 wheels (3 x 3 tracks)', $failures, $checks);

    // Every entry has the right keys/types.
    $keysOk = true;
    foreach ($w as $e) {
        if (array_keys($e) !== ['id', 'player_id', 'color', 'track', 'position', 'stack_order', 'left', 'top']) {
            $keysOk = false;
            $failures[] = 'wheels() entry has the wrong keys: ' . json_encode(array_keys($e));
            break;
        }
        if (!is_int($e['player_id']) || !is_int($e['position']) || !is_int($e['stack_order'])
            || !is_float($e['left']) || !is_float($e['top'])
            || !is_string($e['id']) || !is_string($e['color']) || !is_string($e['track'])) {
            $keysOk = false;
            $failures[] = 'wheels() entry has a wrong type: ' . json_encode($e);
            break;
        }
    }
    assert_true($keysOk, 'every wheels() entry has the right keys and types', $failures, $checks);

    // All at position 0; one per (player, track); ids wheel-<id>-<track>.
    $allPos0 = true;
    $seen = [];
    foreach ($w as $e) {
        if ($e['position'] !== 0) {
            $allPos0 = false;
        }
        $key = $e['player_id'] . '-' . $e['track'];
        if (isset($seen[$key])) {
            $allPos0 = false;
            $failures[] = "duplicate wheel for ($key)";
        }
        $seen[$key] = true;
        if ($e['id'] !== 'wheel-' . $e['player_id'] . '-' . $e['track']) {
            $allPos0 = false;
            $failures[] = "wheel id is not wheel-<id>-<track>: " . $e['id'];
        }
    }
    assert_true($allPos0, 'all wheels at position 0, one per (player, track), id = wheel-<id>-<track>', $failures, $checks);
    assert_eq(9, count($seen), '9 distinct (player, track) pairs', $failures, $checks);

    // The stack order is player id ascending (smallest id = order 0 = top), the
    // same on every track. Group by track.
    $byTrack = ['red' => [], 'blue' => [], 'white' => []];
    foreach ($w as $e) {
        $byTrack[$e['track']][$e['player_id']] = $e['stack_order'];
    }
    foreach ($byTrack as $track => $orders) {
        assert_eq([10 => 0, 20 => 1, 30 => 2], $orders, "track $track: stack order is player id ascending (10->0, 20->1, 30->2)", $failures, $checks);
    }

    // The coordinates match the track position (position 0).
    $coordOk = true;
    foreach ($w as $e) {
        $p = Hippodrome::trackPosition($e['track'], 0);
        if ($e['left'] !== (float) $p['x'] || $e['top'] !== (float) $p['y']) {
            $coordOk = false;
            $failures[] = "wheel " . $e['id'] . " coordinates do not match its track position";
            break;
        }
    }
    assert_true($coordOk, 'each wheel carries its track position (position 0) coordinates', $failures, $checks);

    // Determinism: a different input order yields the same stack orders.
    $shuffled = [
        ['player_id' => 30, 'player_color' => BLUE],
        ['player_id' => 10, 'player_color' => PURPLE],
        ['player_id' => 20, 'player_color' => YELLOW],
    ];
    $w2 = Hippodrome::wheels($shuffled);
    $sameOrders = true;
    foreach ($w2 as $e) {
        $expected = $e['player_id'] === 10 ? 0 : ($e['player_id'] === 20 ? 1 : 2);
        if ($e['stack_order'] !== $expected) {
            $sameOrders = false;
        }
    }
    assert_true($sameOrders, 'wheels() is deterministic regardless of the input player order', $failures, $checks);

    // 4 players -> 12 wheels; a 2-player game -> 6; a 1-player game -> 3.
    assert_eq(12, count(Hippodrome::wheels([
        ['player_id' => 1, 'player_color' => PURPLE],
        ['player_id' => 2, 'player_color' => YELLOW],
        ['player_id' => 3, 'player_color' => BLUE],
        ['player_id' => 4, 'player_color' => PINK],
    ])), '4 players -> 12 wheels', $failures, $checks);
    assert_eq(6, count(Hippodrome::wheels([
        ['player_id' => 1, 'player_color' => PURPLE],
        ['player_id' => 2, 'player_color' => YELLOW],
    ])), '2 players -> 6 wheels', $failures, $checks);
    assert_eq(3, count(Hippodrome::wheels([
        ['player_id' => 1, 'player_color' => PURPLE],
    ])), '1 player -> 3 wheels', $failures, $checks);
    // A single player's stack is order 0 on every track.
    $solo = Hippodrome::wheels([['player_id' => 7, 'player_color' => PINK]]);
    $soloAll0 = true;
    foreach ($solo as $e) {
        if ($e['stack_order'] !== 0) {
            $soloAll0 = false;
        }
    }
    assert_true($soloAll0, 'a single player is stack order 0 on every track', $failures, $checks);
    // An empty player list yields no wheels.
    assert_eq([], Hippodrome::wheels([]), 'no players -> no wheels', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. buildWheelInsertValues (the SQL VALUES list): one 8-field tuple per
    //    wheel, in column order, with no over-long float literals.
    // -----------------------------------------------------------------------
    echo "\n[4] buildWheelInsertValues produces a well-formed VALUES list\n";

    $values = Hippodrome::buildWheelInsertValues($w);
    $groups = preg_match_all('/\(([^()]*)\)/', $values, $mm) ? $mm[1] : [];
    assert_eq(9, count($groups), 'one value tuple per wheel (9)', $failures, $checks);
    $tupleOk = true;
    foreach ($groups as $i => $t) {
        $fields = explode(', ', $t);
        if (count($fields) !== 8) {
            $tupleOk = false;
            $failures[] = "tuple #$i has " . count($fields) . ' fields, expected 8';
            continue;
        }
        // 0 id (quoted), 1 player_id (int), 2 colour (quoted), 3 track (quoted);
        // 4 position (int), 5 stack_order (int); 6-7 left/top (numbers).
        foreach ([0, 2, 3] as $f) {
            if (!preg_match("/^'[^']*'$/", $fields[$f])) {
                $tupleOk = false;
                $failures[] = "tuple #$i field $f is not a quoted string";
            }
        }
        foreach ([1, 4, 5] as $f) {
            if (!preg_match('/^\d+$/', $fields[$f])) {
                $tupleOk = false;
                $failures[] = "tuple #$i field $f is not an integer";
            }
        }
        foreach ([6, 7] as $f) {
            if (!preg_match('/^-?\d+(\.\d+)?$/', $fields[$f])) {
                $tupleOk = false;
                $failures[] = "tuple #$i field $f (left/top) is not a number";
            }
        }
    }
    assert_true($tupleOk, 'every tuple has 8 well-typed values in column order', $failures, $checks);
    assert_true(!preg_match('/\d+\.\d{5,}/', $values), 'no over-long float literals in the wheel SQL', $failures, $checks);
    // An empty set yields an empty VALUES list.
    assert_eq('', Hippodrome::buildWheelInsertValues([]), 'an empty wheel set yields an empty VALUES list', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. setupWheels (Game integration): reads the players, issues one
    //    well-formed INSERT into hippodrome_wheel (players x 3 tuples), and the
    //    persisted rows satisfy the invariants.
    // -----------------------------------------------------------------------
    echo "\n[5] setupWheels issues one well-formed hippodrome_wheel INSERT\n";

    $g = make_game();
    seed_players([10 => PURPLE, 20 => YELLOW, 30 => BLUE]);
    $m = new ReflectionMethod(Game::class, 'setupWheels');
    $m->setAccessible(true);
    $m->invoke($g);

    assert_eq(1, count(Table::$queries), 'setupWheels issues exactly one DbQuery', $failures, $checks);
    $sql = (string) (Table::$queries[0] ?? '');
    assert_true((bool) preg_match('/INSERT INTO\s+`?hippodrome_wheel`?\s*\(/i', $sql), 'the query INSERTs into hippodrome_wheel', $failures, $checks);
    assert_true(
        (bool) preg_match(
            '/\(wheel_id_str,\s*player_id,\s*color,\s*track,\s*position,\s*stack_order,\s*`?left`?,\s*`?top`?\)/i',
            $sql
        ),
        'column list is (wheel_id_str, player_id, color, track, position, stack_order, `left`, `top`)',
        $failures,
        $checks
    );

    // The recording DbQuery applied the INSERT to the in-memory store; check the
    // persisted rows: 3 players x 3 tracks = 9 wheels, all at position 0, the
    // stack order by player id ascending.
    assert_eq(9, count(Table::$hippodromeWheels), 'persisted 9 wheel rows (3 players x 3 tracks)', $failures, $checks);
    $rows = Table::$hippodromeWheels;
    $posOk = true;
    $byTrack = ['red' => [], 'blue' => [], 'white' => []];
    foreach ($rows as $r) {
        if ((int) $r['position'] !== 0) {
            $posOk = false;
        }
        $byTrack[(string) $r['track']][(int) $r['player_id']] = (int) $r['stack_order'];
        // The id / colour / coordinates are persisted as the wheels() values.
        if ($r['wheel_id_str'] !== 'wheel-' . $r['player_id'] . '-' . $r['track']) {
            $posOk = false;
            $failures[] = 'persisted wheel id is wrong: ' . $r['wheel_id_str'];
        }
    }
    assert_true($posOk, 'persisted wheels: all position 0, id = wheel-<id>-<track>', $failures, $checks);
    assert_eq([10 => 0, 20 => 1, 30 => 2], $byTrack['red'], 'persisted red track stack order 10->0, 20->1, 30->2', $failures, $checks);
    assert_eq([10 => 0, 20 => 1, 30 => 2], $byTrack['blue'], 'persisted blue track stack order 10->0, 20->1, 30->2', $failures, $checks);
    assert_eq([10 => 0, 20 => 1, 30 => 2], $byTrack['white'], 'persisted white track stack order 10->0, 20->1, 30->2', $failures, $checks);
    // The colour is persisted as the player's hex.
    $colorByPlayer = [];
    foreach ($rows as $r) {
        $colorByPlayer[(int) $r['player_id']] = $r['color'];
    }
    assert_eq(PURPLE, $colorByPlayer[10], 'player 10 wheel colour is its hex (purple)', $failures, $checks);
    assert_eq(YELLOW, $colorByPlayer[20], 'player 20 wheel colour is its hex (yellow)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. getWheelsState (projection): the DB rows (returned as strings) become
    //    the front-end shape with the numeric fields coerced to real types, in
    //    the SQL's stable order (track, position, stack_order).
    // -----------------------------------------------------------------------
    echo "\n[6] getWheelsState projects and coerces the rows\n";

    // The string-typed rows the DB would return (getWheelsState reads them by the
    // SELECT column names). 4 players x 3 tracks = 12 wheels, all at position 0.
    // The board coordinates are DERIVED from the Hippodrome constants (the single
    // source of truth, trackPosition), not hard-coded, so the test stays in sync
    // when a position is tuned. The DB stores them as strings; getWheelsState
    // coerces them to real types.
    $wheelRow = static function (int $pid, string $color, string $track, int $order): array {
        $p = Hippodrome::trackPosition($track, 0);
        return [
            'wheel_id_str' => 'wheel-' . $pid . '-' . $track,
            'player_id' => (string) $pid,
            'color' => $color,
            'track' => $track,
            'position' => '0',
            'stack_order' => (string) $order,
            'left' => (string) (float) $p['x'],
            'top' => (string) (float) $p['y'],
        ];
    };

    // Seed the 12 wheels in a deliberately UN-ordered way (mixed tracks/orders)
    // to prove getWheelsState sorts by (track, position, stack_order).
    $seed = [
        $wheelRow(1, PURPLE, 'white', 0),
        $wheelRow(2, YELLOW, 'red', 1),
        $wheelRow(4, PINK, 'blue', 3),
        $wheelRow(3, BLUE, 'red', 2),
        $wheelRow(1, PURPLE, 'red', 0),
        $wheelRow(2, YELLOW, 'blue', 1),
        $wheelRow(4, PINK, 'white', 3),
        $wheelRow(3, BLUE, 'blue', 2),
        $wheelRow(1, PURPLE, 'blue', 0),
        $wheelRow(2, YELLOW, 'white', 1),
        $wheelRow(3, BLUE, 'white', 2),
        $wheelRow(4, PINK, 'red', 3),
    ];
    $g = make_game();
    Table::$hippodromeWheels = $seed;
    $state = $g->getWheelsState();

    // All 12 wheels are returned (no box to filter).
    assert_eq(12, count($state), 'getWheelsState returns all 12 wheels', $failures, $checks);

    // The order is (track, position, stack_order): tracks alphabetical (the SQL
    // ORDER BY track — blue, red, white; the FE renders each wheel independently,
    // so this order only groups a track's wheels stably), then order within the
    // track (0,1,2,3 = top to bottom of the stack).
    $order = array_map(
        static fn (array $e): string => $e['track'] . '.' . $e['position'] . '.' . $e['stack_order'],
        $state
    );
    $expected = [];
    foreach (['blue', 'red', 'white'] as $track) {
        for ($o = 0; $o <= 3; $o++) {
            $expected[] = $track . '.0.' . $o;
        }
    }
    assert_eq($expected, $order, 'state is ordered by (track, position, stack_order)', $failures, $checks);

    // Each entry carries exactly the front-end keys in order, and the numeric
    // fields are coerced to real types.
    $first = $state[0];
    assert_eq(
        ['id', 'player_id', 'color', 'track', 'position', 'stack_order', 'left', 'top'],
        array_keys($first),
        'each entry carries exactly the front-end keys in order',
        $failures,
        $checks
    );
    // The first row (blue, position 0, order 0) is player 1 (purple).
    assert_true(
        $first['id'] === 'wheel-1-blue' && $first['color'] === PURPLE && is_string($first['color'])
            && $first['track'] === 'blue' && is_string($first['track']),
        'first wheel id/color/track are strings',
        $failures,
        $checks
    );
    assert_true($first['player_id'] === 1 && is_int($first['player_id']), 'player_id coerced to int', $failures, $checks);
    assert_true($first['position'] === 0 && is_int($first['position']), 'position coerced to int', $failures, $checks);
    assert_true($first['stack_order'] === 0 && is_int($first['stack_order']), 'stack_order coerced to int', $failures, $checks);
    assert_true(
        $first['left'] === (float) Hippodrome::POSITION_X[0] && is_float($first['left'])
            && $first['top'] === (float) Hippodrome::TRACK_Y['blue'] && is_float($first['top']),
        'left/top coerced to float (and match POSITION_X[0] / TRACK_Y[blue])',
        $failures,
        $checks
    );

    // A 4-player stack: the bottom (order 3) is the highest stack_order (the
    // Favored Chariot tie-break winner).
    $redStack = array_values(array_filter($state, static fn (array $e): bool => $e['track'] === 'red'));
    $redOrders = array_map(static fn (array $e): int => $e['stack_order'], $redStack);
    sort($redOrders);
    assert_eq([0, 1, 2, 3], $redOrders, 'the red track has a full stack of 4 (orders 0-3)', $failures, $checks);
    // The bottom of the stack (highest order) belongs to the largest player id
    // (player 4, pink), per the deterministic setup order.
    $bottom = array_values(array_filter($state, static fn (array $e): bool => $e['track'] === 'red' && $e['stack_order'] === 3))[0];
    assert_true($bottom['player_id'] === 4, 'the bottom of the red stack (order 3) is the largest player id (4)', $failures, $checks);

    // An empty table yields an empty state.
    $g = make_game();
    assert_eq([], $g->getWheelsState(), 'empty hippodrome_wheel yields an empty state', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. setupNewGame (integration): wires setupWheels in — the hippodrome_wheel
    //    INSERT is issued at game start, after the hippodrome_chariot INSERT.
    // -----------------------------------------------------------------------
    echo "\n[7] setupNewGame wires in setupWheels\n";

    $g = make_game();
    // Seed the players so setupWheels (called within setupNewGame) reads them and
    // emits a non-empty wheel INSERT. (setupNewGame's own player INSERT is
    // recorded but not applied, so the seeded store is what setupWheels sees.)
    seed_players([10 => PURPLE, 20 => YELLOW]);
    $m2 = new ReflectionMethod(Game::class, 'setupNewGame');
    $m2->setAccessible(true);
    $next = $m2->invoke($g, [10 => ['player_name' => 'a'], 20 => ['player_name' => 'b']]);
    assert_eq(EmperorPhase::class, $next, 'setupNewGame still returns EmperorPhase', $failures, $checks);

    $idxChar = -1;
    $idxWheel = -1;
    foreach (Table::$queries as $i => $q) {
        if (preg_match('/INSERT INTO\s+`?hippodrome_chariot`?/i', (string) $q)) {
            $idxChar = (int) $i;
        }
        if (preg_match('/INSERT INTO\s+`?hippodrome_wheel`?/i', (string) $q)) {
            $idxWheel = (int) $i;
        }
    }
    assert_true($idxChar >= 0, 'setupNewGame issues the hippodrome_chariot INSERT', $failures, $checks);
    assert_true($idxWheel >= 0, 'setupNewGame issues the hippodrome_wheel INSERT', $failures, $checks);
    assert_true($idxWheel > $idxChar, 'the hippodrome_wheel INSERT comes after the hippodrome_chariot INSERT', $failures, $checks);
    // 2 players x 3 tracks = 6 wheels persisted.
    assert_eq(6, count(Table::$hippodromeWheels), 'setupNewGame persists 6 wheels (2 players x 3 tracks)', $failures, $checks);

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
