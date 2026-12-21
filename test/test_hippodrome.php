<?php
/**
 * Standalone test for the Nova Roma Hippodrome (chariot-race area) added for
 * the chariot-token setup (rulebook setup step 9):
 *
 *   - the Hippodrome area class (single source of truth): the 9 chariot tokens
 *     (3 per colour), the 3 fixed board positions, chariotPosition /
 *     chariotImage, and the random 5-of-9 selection + location assignment.
 *   - Game::setupHippodrome(): shuffles the 9 and persists the full set (5 in
 *     play: 1 Favored, 1 Upcoming, 3 available; 4 to the box) to
 *     hippodrome_chariot (mirrors setupEmperorStack / setupForumArea).
 *   - Game::setupNewGame(): wires setupHippodrome in (the hippodrome_chariot
 *     INSERT is issued at game start, after the follower_deck INSERT).
 *   - Game::getHippodromeState(): projects the hippodrome_chariot rows into the
 *     front-end shape (the 5 in play, box rows filtered out), coercing the
 *     string DB values to real types, in the SQL's stable order.
 *
 * Run from the project root:  php test/test_hippodrome.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table (with a recording DbQuery, an in-memory
 * hippodrome_chariot store answered by getCollectionFromDb, and the framework
 * no-ops setupNewGame needs) plus the recording gamestate and the modern globals
 * store, then load the real Game (and its real Hippodrome / ForumArea /
 * FollowerCards / PlayerBoard dependencies) and call the methods via reflection
 * with newInstanceWithoutConstructor (bypassing the framework constructor and
 * any real database access). Mirrors test_game_follower_deck.php.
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
            $this->changeActivePlayer[] = (int)$playerId;
        }

        public function activeNextPlayer($playerId = null): int
        {
            $this->activeNextPlayer[] = $playerId === null ? 'current' : (int)$playerId;
            return (int)$playerId;
        }
    }

    // Minimal stand-in so `class Game extends \Bga\GameFramework\Table` resolves
    // at declaration time, plus a recording DbQuery (captures the INSERT the
    // setup helpers issue and applies it to the in-memory hippodrome_chariot
    // store) and an in-memory hippodrome_chariot store answered by
    // getCollectionFromDb (so getHippodromeState has rows to project). The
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
        /** @var array<int, array<string, mixed>> in-memory hippodrome_chariot rows */
        public static array $hippodromeChariot = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$hippodromeChariot = [];
        }

        // static::DbQuery — record the call and apply the hippodrome_chariot
        // INSERT to the in-memory store (so a later getHippodromeState can read
        // it). The other INSERTs (forum_action / emperor_stack / follower_deck /
        // player) are recorded only.
        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;

            if (preg_match('/INSERT INTO\s+`?hippodrome_chariot`?\s*\(([^)]*)\)\s*VALUES\s*(.+)/is', $sql, $m)) {
                $columns = array_map('trim', explode(',', $m[1]));
                // Split the VALUES list into the top-level tuples (no nesting here).
                $tuples = preg_split('/\),\s*\(/', trim($m[2], '()'));
                foreach ($tuples as $tuple) {
                    $fields = array_map(
                        static fn ($f): string => trim($f, " \t\n\r'\""),
                        explode(',', $tuple)
                    );
                    $row = [];
                    foreach ($columns as $i => $col) {
                        $row[$col] = $fields[$i] ?? null;
                    }
                    self::$hippodromeChariot[] = $row;
                }
            }
        }

        // getCollectionFromDb — answer the hippodrome_chariot read from the
        // in-memory store, mimicking the real query (WHERE location <> 'box'
        // then ORDER BY location, position). getHippodromeState is the only
        // reader in this test.
        public function getCollectionFromDb($sql)
        {
            $sql = (string)$sql;
            if (preg_match('/FROM\s+`?hippodrome_chariot`?/i', $sql)) {
                $rows = array_values(array_filter(
                    self::$hippodromeChariot,
                    static fn (array $r): bool => ($r['location'] ?? null) !== 'box'
                ));
                // Mimic ORDER BY location, position (string then int).
                usort($rows, static function (array $a, array $b): int {
                    return (strcmp((string)$a['location'], (string)$b['location'])
                        ?: (int)$a['position'] <=> (int)$b['position']);
                });
                return $rows;
            }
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

    echo "== Hippodrome (chariot tokens) tests ==\n";

    // -----------------------------------------------------------------------
    // 1. The Hippodrome area class (the single source of truth): the 9 tokens,
    //    the colours, the constants, and the lookups.
    // -----------------------------------------------------------------------
    echo "\n[1] Hippodrome catalog + constants + lookups\n";

    assert_eq(9, Hippodrome::TOTAL, 'TOTAL is 9 chariot tokens', $failures, $checks);
    assert_eq(5, Hippodrome::IN_PLAY, 'IN_PLAY is 5', $failures, $checks);
    assert_eq(4, Hippodrome::TO_BOX, 'TO_BOX is 4 (9 - 5)', $failures, $checks);
    assert_eq(3, Hippodrome::CHARIOTS_PER_COLOR, 'CHARIOTS_PER_COLOR is 3', $failures, $checks);
    assert_eq(['red', 'blue', 'white'], Hippodrome::COLORS, 'COLORS are red / blue / white', $failures, $checks);

    $chariots = Hippodrome::chariots();
    assert_eq(9, count($chariots), 'chariots() returns 9 tokens', $failures, $checks);

    // 3 tokens per colour, indices 0-2, ids chariot-<color>-<index>, in the
    // canonical colour-then-index order.
    $byColor = ['red' => 0, 'blue' => 0, 'white' => 0];
    $ids = [];
    foreach ($chariots as $i => $c) {
        $ids[] = $c['id'];
        assert_true(
            in_array($c['color'], Hippodrome::COLORS, true),
            "chariot #$i colour is one of COLORS (got " . $c['color'] . ')',
            $failures,
            $checks
        );
        assert_eq($i % 3, $c['index'], "chariot #$i has index " . ($i % 3) . ' (0-2 within its colour)', $failures, $checks);
        assert_eq(
            'chariot-' . $c['color'] . '-' . $c['index'],
            $c['id'],
            "chariot #$i id is chariot-<color>-<index> (got " . $c['id'] . ')',
            $failures,
            $checks
        );
        $byColor[$c['color']]++;
    }
    assert_eq(['red' => 3, 'blue' => 3, 'white' => 3], $byColor, 'exactly 3 tokens per colour', $failures, $checks);
    assert_true(count($ids) === count(array_unique($ids)), 'all 9 chariot ids are unique', $failures, $checks);

    // Lookups.
    assert_eq(9, count(Hippodrome::chariotsById()), 'chariotsById() has 9 entries', $failures, $checks);
    $red0 = Hippodrome::byId('chariot-red-0');
    assert_true(
        $red0 !== null && $red0['color'] === 'red' && $red0['index'] === 0,
        'byId("chariot-red-0") returns the red token index 0',
        $failures,
        $checks
    );
    assert_eq(null, Hippodrome::byId('chariot-red-3'), 'byId of an out-of-range index is null', $failures, $checks);
    assert_eq(null, Hippodrome::byId('nope'), 'byId of an unknown id is null', $failures, $checks);
    assert_true(Hippodrome::isValidId('chariot-white-2'), 'isValidId of a real id is true', $failures, $checks);
    assert_eq(false, Hippodrome::isValidId('chariot-red-3'), 'isValidId of an out-of-range id is false', $failures, $checks);
    assert_eq(false, Hippodrome::isValidId('nope'), 'isValidId of an unknown id is false', $failures, $checks);

    // chariotPosition: each location maps to its fixed board position; the box
    // and an unknown location map to 0/0 (not rendered).
    assert_eq(Hippodrome::FAVORED_POSITION, Hippodrome::chariotPosition(Hippodrome::LOCATION_FAVORED), 'chariotPosition(favored) = FAVORED_POSITION', $failures, $checks);
    assert_eq(Hippodrome::UPCOMING_POSITION, Hippodrome::chariotPosition(Hippodrome::LOCATION_UPCOMING), 'chariotPosition(upcoming) = UPCOMING_POSITION', $failures, $checks);
    assert_eq(Hippodrome::STACK_POSITION, Hippodrome::chariotPosition(Hippodrome::LOCATION_AVAILABLE), 'chariotPosition(available) = STACK_POSITION', $failures, $checks);
    assert_eq(['x' => 0.0, 'y' => 0.0], Hippodrome::chariotPosition(Hippodrome::LOCATION_BOX), 'chariotPosition(box) = 0/0', $failures, $checks);
    assert_eq(['x' => 0.0, 'y' => 0.0], Hippodrome::chariotPosition('nonsense'), 'chariotPosition(unknown) = 0/0', $failures, $checks);
    // Favored sits on the lower printed graphic, so it is distinct from the
    // upcoming/stack (the upper graphic). The upcoming and stack share the SAME
    // position by design (UPCOMING_POSITION === STACK_POSITION): the face-up
    // Upcoming is drawn exactly on top of the face-down pile so it completely
    // covers it.
    assert_true(
        Hippodrome::FAVORED_POSITION !== Hippodrome::UPCOMING_POSITION
            && Hippodrome::FAVORED_POSITION !== Hippodrome::STACK_POSITION,
        'the favored position is distinct from the upcoming / stack',
        $failures,
        $checks
    );
    assert_eq(
        Hippodrome::UPCOMING_POSITION,
        Hippodrome::STACK_POSITION,
        'the upcoming position equals the stack position (the face-up Upcoming fully covers the face-down pile)',
        $failures,
        $checks
    );

    // chariotImage: the colour selects the face image; unknown throws.
    assert_eq('img/red-chariot.png', Hippodrome::chariotImage('red'), 'chariotImage(red) = img/red-chariot.png', $failures, $checks);
    assert_eq('img/blue-chariot.png', Hippodrome::chariotImage('blue'), 'chariotImage(blue) = img/blue-chariot.png', $failures, $checks);
    assert_eq('img/white-chariot.png', Hippodrome::chariotImage('white'), 'chariotImage(white) = img/white-chariot.png', $failures, $checks);
    $threw = false;
    try {
        Hippodrome::chariotImage('green');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    assert_true($threw, 'chariotImage of an unknown colour throws', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. buildRandomChariotSelection (the core data structure): 5 of the 9 are
    //    in play (1 Favored, 1 Upcoming, 3 available in stack order) and 4 go to
    //    the box; every token appears exactly once; positions and coordinates are
    //    correct. Run many times to exercise the randomness.
    // -----------------------------------------------------------------------
    echo "\n[2] buildRandomChariotSelection invariants (over many shuffles)\n";

    $allIds = array_map(static fn (array $c): string => $c['id'], $chariots);
    $iterations = 300;
    $selectionOk = true;
    for ($it = 0; $it < $iterations && $selectionOk; $it++) {
        $sel = Hippodrome::buildRandomChariotSelection();
        if (count($sel) !== 9) {
            $selectionOk = false;
            $failures[] = "selection #$it has " . count($sel) . ' entries, expected 9';
            continue;
        }
        // Every entry has the right keys/types.
        foreach ($sel as $e) {
            if (array_keys($e) !== ['id', 'color', 'location', 'position', 'left', 'top']) {
                $selectionOk = false;
                $failures[] = "selection #$it has an entry with the wrong keys";
                continue 2;
            }
            if (!is_int($e['position']) || !is_float($e['left']) || !is_float($e['top'])) {
                $selectionOk = false;
                $failures[] = "selection #$it has an entry with a wrong type";
                continue 2;
            }
        }
        // The 9 ids are exactly the 9 chariot ids (a permutation, no dupes).
        $selIds = array_map(static fn (array $e): string => $e['id'], $sel);
        sort($selIds);
        $sortedAll = $allIds;
        sort($sortedAll);
        if ($selIds !== $sortedAll) {
            $selectionOk = false;
            $failures[] = "selection #$it does not reference all 9 ids exactly once";
            continue;
        }
        // Location counts: 1 favored, 1 upcoming, 3 available, 4 box.
        $counts = ['favored' => 0, 'upcoming' => 0, 'available' => 0, 'box' => 0];
        foreach ($sel as $e) {
            if (!isset($counts[$e['location']])) {
                $selectionOk = false;
                $failures[] = "selection #$it has an unknown location " . $e['location'];
                continue 2;
            }
            $counts[$e['location']]++;
        }
        if ($counts !== ['favored' => 1, 'upcoming' => 1, 'available' => 3, 'box' => 4]) {
            $selectionOk = false;
            $failures[] = "selection #$it has the wrong location counts: " . json_encode($counts);
            continue;
        }
        // Favored / Upcoming have position 0; the 3 available have positions
        // 0/1/2 (stack order); the 4 box have position 0.
        $fav = $sel[0];
        if ($fav['location'] !== 'favored' || $fav['position'] !== 0) {
            $selectionOk = false;
            $failures[] = "selection #$it favored is not at position 0";
            continue;
        }
        $up = $sel[1];
        if ($up['location'] !== 'upcoming' || $up['position'] !== 0) {
            $selectionOk = false;
            $failures[] = "selection #$it upcoming is not at position 0";
            continue;
        }
        $availPositions = [];
        foreach ($sel as $e) {
            if ($e['location'] === 'available') {
                $availPositions[] = $e['position'];
            }
        }
        sort($availPositions);
        if ($availPositions !== [0, 1, 2]) {
            $selectionOk = false;
            $failures[] = "selection #$it available positions are not 0/1/2: " . json_encode($availPositions);
            continue;
        }
        // Each entry's colour matches its id, and its coordinates match the
        // location's fixed board position.
        foreach ($sel as $e) {
            $def = Hippodrome::byId($e['id']);
            if ($def === null || $def['color'] !== $e['color']) {
                $selectionOk = false;
                $failures[] = "selection #$it " . $e['id'] . ' colour does not match its id';
                continue 2;
            }
            $pos = Hippodrome::chariotPosition($e['location']);
            if ($e['left'] !== (float)$pos['x'] || $e['top'] !== (float)$pos['y']) {
                $selectionOk = false;
                $failures[] = "selection #$it " . $e['id'] . ' coordinates do not match its location';
                continue 2;
            }
        }
    }
    assert_true($selectionOk, 'every selection satisfies the 5-in-play / 4-box invariants', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. buildInsertValues (the SQL VALUES list): one 6-field tuple per token,
    //    in column order (chariot_id_str, color, location, position, left, top),
    //    with no over-long float literals.
    // -----------------------------------------------------------------------
    echo "\n[3] buildInsertValues produces a well-formed VALUES list\n";

    $sel = Hippodrome::buildRandomChariotSelection();
    $values = Hippodrome::buildInsertValues($sel);
    $groups = preg_match_all('/\(([^()]*)\)/', $values, $mm) ? $mm[1] : [];
    assert_eq(9, count($groups), 'one value tuple per token (9)', $failures, $checks);
    $tupleOk = true;
    foreach ($groups as $i => $t) {
        $fields = explode(', ', $t);
        if (count($fields) !== 6) {
            $tupleOk = false;
            $failures[] = "tuple #$i has " . count($fields) . ' fields, expected 6';
            continue;
        }
        // 0 id, 1 colour, 2 location (quoted strings); 3 position (int);
        // 4-5 left/top (numbers).
        for ($f = 0; $f <= 2; $f++) {
            if (!preg_match("/^'[^']*'$/", $fields[$f])) {
                $tupleOk = false;
                $failures[] = "tuple #$i field $f is not a quoted string";
            }
        }
        if (!preg_match('/^-?\d+$/', $fields[3])) {
            $tupleOk = false;
            $failures[] = "tuple #$i field 3 (position) is not an integer";
        }
        for ($f = 4; $f <= 5; $f++) {
            if (!preg_match('/^-?\d+(\.\d+)?$/', $fields[$f])) {
                $tupleOk = false;
                $failures[] = "tuple #$i field $f (left/top) is not a number";
            }
        }
    }
    assert_true($tupleOk, 'every tuple has 6 well-typed values in column order', $failures, $checks);
    assert_true(!preg_match('/\d+\.\d{5,}/', $values), 'no over-long float literals in the chariot SQL', $failures, $checks);
    $refsAll = true;
    foreach ($allIds as $id) {
        if (!str_contains($values, "'" . $id . "'")) {
            $refsAll = false;
        }
    }
    assert_true($refsAll, 'buildInsertValues references every one of the 9 chariot ids', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. setupHippodrome (Game integration): one well-formed INSERT into
    //    hippodrome_chariot, the right column list, 9 tuples, all 9 ids, and the
    //    1 favored / 1 upcoming / 3 available / 4 box invariants.
    // -----------------------------------------------------------------------
    echo "\n[4] setupHippodrome issues one well-formed hippodrome_chariot INSERT\n";

    $g = make_game();
    $m = new ReflectionMethod(Game::class, 'setupHippodrome');
    $m->setAccessible(true);
    $m->invoke($g);

    assert_eq(1, count(Table::$queries), 'setupHippodrome issues exactly one DbQuery', $failures, $checks);
    $sql = (string)(Table::$queries[0] ?? '');
    assert_true((bool)preg_match('/INSERT INTO\s+`?hippodrome_chariot`?\s*\(/i', $sql), 'the query INSERTs into hippodrome_chariot', $failures, $checks);
    assert_true(
        (bool)preg_match(
            '/\(chariot_id_str,\s*color,\s*location,\s*position,\s*`?left`?,\s*`?top`?\)/i',
            $sql
        ),
        'column list is (chariot_id_str, color, location, position, `left`, `top`) — left/top backtick-quoted (MySQL reserved words)',
        $failures,
        $checks
    );

    // The first parenthesised group is the column list; the rest are the value
    // tuples (6 fields each).
    $groups = preg_match_all('/\(([^()]*)\)/', $sql, $mm) ? $mm[1] : [];
    $valueTuples = array_slice($groups, 1);
    assert_eq(9, count($valueTuples), 'one value tuple per token (9)', $failures, $checks);

    // The invariants on the persisted rows (the recording DbQuery applied them to
    // the in-memory store): 1 favored, 1 upcoming, 3 available, 4 box.
    $counts = ['favored' => 0, 'upcoming' => 0, 'available' => 0, 'box' => 0];
    $rowIds = [];
    foreach (Table::$hippodromeChariot as $row) {
        $rowIds[] = $row['chariot_id_str'];
        $loc = $row['location'];
        if (isset($counts[$loc])) {
            $counts[$loc]++;
        }
    }
    assert_eq(['favored' => 1, 'upcoming' => 1, 'available' => 3, 'box' => 4], $counts, 'persisted rows: 1 favored / 1 upcoming / 3 available / 4 box', $failures, $checks);
    $sortedAll = $allIds;
    sort($sortedAll);
    sort($rowIds);
    assert_eq($sortedAll, $rowIds, 'the persisted rows reference all 9 ids', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. setupNewGame (integration): wires setupHippodrome in — the
    //    hippodrome_chariot INSERT is issued at game start, after the
    //    follower_deck INSERT (the last of the setup INSERTs).
    // -----------------------------------------------------------------------
    echo "\n[5] setupNewGame wires in setupHippodrome\n";

    $g = make_game();
    $m2 = new ReflectionMethod(Game::class, 'setupNewGame');
    $m2->setAccessible(true);
    $next = $m2->invoke($g, [10 => ['player_name' => 'a'], 20 => ['player_name' => 'b']]);
    assert_eq(EmperorPhase::class, $next, 'setupNewGame still returns EmperorPhase', $failures, $checks);

    $idxFollower = -1;
    $idxHippodrome = -1;
    foreach (Table::$queries as $i => $q) {
        if (preg_match('/INSERT INTO\s+`?follower_deck`?/i', (string)$q)) {
            $idxFollower = (int)$i;
        }
        if (preg_match('/INSERT INTO\s+`?hippodrome_chariot`?/i', (string)$q)) {
            $idxHippodrome = (int)$i;
        }
    }
    assert_true($idxFollower >= 0, 'setupNewGame issues the follower_deck INSERT', $failures, $checks);
    assert_true($idxHippodrome >= 0, 'setupNewGame issues the hippodrome_chariot INSERT', $failures, $checks);
    assert_true($idxHippodrome > $idxFollower, 'the hippodrome_chariot INSERT comes after the follower_deck INSERT', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. getHippodromeState (projection): the DB rows (returned as strings)
    //    become the front-end shape with the numeric fields coerced to real
    //    types, in the SQL's stable order (location, position). The 4 box rows
    //    are filtered out (WHERE location <> 'box').
    // -----------------------------------------------------------------------
    echo "\n[6] getHippodromeState projects and coerces the in-play rows\n";

    // The string-typed rows the DB would return (getHippodromeState reads them by
    // the SELECT column names). 5 in play (1 favored, 1 upcoming, 3 available) +
    // 4 box. The stub filters the box rows and orders by (location, position).
    //
    // The board coordinates are DERIVED from the Hippodrome constants (the single
    // source of truth, chariotPosition), not hard-coded here, so the test stays
    // in sync when a position is tuned. The DB stores them as strings;
    // getHippodromeState coerces them to floats.
    $coord = static function (string $location): array {
        $p = Hippodrome::chariotPosition($location);
        return [(string) (float) $p['x'], (string) (float) $p['y']];
    };
    list($favL, $favT) = $coord(Hippodrome::LOCATION_FAVORED);
    list($upL, $upT)   = $coord(Hippodrome::LOCATION_UPCOMING);
    list($stkL, $stkT) = $coord(Hippodrome::LOCATION_AVAILABLE);

    $seed = [
        ['chariot_id_str' => 'chariot-red-0', 'color' => 'red', 'location' => 'favored', 'position' => '0', 'left' => $favL, 'top' => $favT],
        ['chariot_id_str' => 'chariot-blue-1', 'color' => 'blue', 'location' => 'upcoming', 'position' => '0', 'left' => $upL, 'top' => $upT],
        ['chariot_id_str' => 'chariot-white-0', 'color' => 'white', 'location' => 'available', 'position' => '0', 'left' => $stkL, 'top' => $stkT],
        ['chariot_id_str' => 'chariot-red-2', 'color' => 'red', 'location' => 'available', 'position' => '1', 'left' => $stkL, 'top' => $stkT],
        ['chariot_id_str' => 'chariot-blue-0', 'color' => 'blue', 'location' => 'available', 'position' => '2', 'left' => $stkL, 'top' => $stkT],
        ['chariot_id_str' => 'chariot-white-1', 'color' => 'white', 'location' => 'box', 'position' => '0', 'left' => '0', 'top' => '0'],
        ['chariot_id_str' => 'chariot-white-2', 'color' => 'white', 'location' => 'box', 'position' => '0', 'left' => '0', 'top' => '0'],
        ['chariot_id_str' => 'chariot-red-1', 'color' => 'red', 'location' => 'box', 'position' => '0', 'left' => '0', 'top' => '0'],
        ['chariot_id_str' => 'chariot-blue-2', 'color' => 'blue', 'location' => 'box', 'position' => '0', 'left' => '0', 'top' => '0'],
    ];

    $g = make_game();
    Table::$hippodromeChariot = $seed;
    $state = $g->getHippodromeState();

    // Only the 5 in-play tokens are returned (the 4 box rows are filtered).
    assert_eq(5, count($state), 'getHippodromeState returns the 5 in-play tokens (box filtered)', $failures, $checks);
    $ids = array_map(static fn (array $e): string => $e['id'], $state);
    assert_true(!in_array('chariot-white-1', $ids, true) && !in_array('chariot-red-1', $ids, true), 'box tokens are not in the state', $failures, $checks);

    // The order is (location, position): available (0,1,2), favored (0),
    // upcoming (0).
    $order = array_map(static fn (array $e): string => $e['location'] . '.' . $e['position'], $state);
    assert_eq(
        ['available.0', 'available.1', 'available.2', 'favored.0', 'upcoming.0'],
        $order,
        'state is ordered by (location, position)',
        $failures,
        $checks
    );

    // First in-play row (an available token): strings stay strings, ints/floats
    // are coerced, and it carries exactly the front-end keys in order.
    $first = $state[0];
    assert_eq(
        ['id', 'color', 'location', 'position', 'left', 'top'],
        array_keys($first),
        'each entry carries exactly the front-end keys in order',
        $failures,
        $checks
    );
    assert_true(
        $first['id'] === 'chariot-white-0' && $first['color'] === 'white'
            && $first['location'] === 'available' && is_string($first['location']),
        'first token id/color/location are strings',
        $failures,
        $checks
    );
    assert_true($first['position'] === 0 && is_int($first['position']), 'position coerced to int', $failures, $checks);
    assert_true(
        $first['left'] === (float) Hippodrome::STACK_POSITION['x'] && is_float($first['left'])
            && $first['top'] === (float) Hippodrome::STACK_POSITION['y'] && is_float($first['top']),
        'left/top coerced to float (and match STACK_POSITION for the available token)',
        $failures,
        $checks
    );

    // The favored and upcoming tokens are present and carry their location +
    // coordinates.
    $byLoc = [];
    foreach ($state as $e) {
        $byLoc[$e['location']][] = $e;
    }
    assert_eq(1, count($byLoc['favored'] ?? []), 'exactly one favored token in the state', $failures, $checks);
    assert_eq(1, count($byLoc['upcoming'] ?? []), 'exactly one upcoming token in the state', $failures, $checks);
    assert_eq(3, count($byLoc['available'] ?? []), 'three available tokens in the state', $failures, $checks);
    $fav = $byLoc['favored'][0];
    assert_true(
        $fav['id'] === 'chariot-red-0' && $fav['color'] === 'red'
            && $fav['left'] === (float)Hippodrome::FAVORED_POSITION['x']
            && $fav['top'] === (float)Hippodrome::FAVORED_POSITION['y'],
        'the favored token carries its colour and board coordinates',
        $failures,
        $checks
    );

    // An empty table yields an empty state (no rows to project).
    $g = make_game();
    assert_eq([], $g->getHippodromeState(), 'empty hippodrome_chariot yields an empty state', $failures, $checks);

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
