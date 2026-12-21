<?php
/**
 * Standalone test for the Estate Tiles Offer + supply setup + state helpers
 * added to Game.php (rulebook setup step 7, feature H, bottom-right of the main
 * board):
 *
 *   - setupEstateTiles(): shuffles the 23 Basic and 7 Special tiles SEPARATELY
 *     and persists the whole set (30 tiles, one INSERT) to estate_tile_supply
 *     (mirrors setupFollowerDeck / setupEmperorStack). The tile catalog, the
 *     shuffle and the SQL VALUES list come from EstateTiles (single source of
 *     truth), so this test only checks the wiring: one INSERT, the right column
 *     list, one well-typed 11-field tuple per tile, every tile id referenced
 *     exactly once, and the offer/stack split (4 Basic + 1 Special face-up offer;
 *     19 Basic + 6 Special face-down stacks).
 *   - setupNewGame(): wires setupEstateTiles in — the estate_tile_supply INSERT
 *     is issued at game start, after the forum_action and emperor_stack INSERTs
 *     (step 7, before the follower_deck INSERT of step 8).
 *   - getEstateTileOfferState(): projects the estate_tile_supply rows into the
 *     front-end shape (id/name/broadType/kind/singleUse/facing/location/
 *     locationArg/supplyPosition/bgPosX/bgPosY), coercing the string DB values to
 *     real types (single_use -> bool), in the SQL's stable order.
 *
 * Run from the project root:  php test/test_game_estate_tiles.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table (with a recording DbQuery, an in-memory
 * estate_tile_supply store answered by getCollectionFromDb, and the framework
 * no-ops setupNewGame needs) plus the recording gamestate and the modern globals
 * store, then load the real Game (and its real ForumArea / FollowerCards /
 * PlayerBoard / Hippodrome / EstateTiles dependencies) and call the methods via
 * reflection with newInstanceWithoutConstructor (bypassing the framework
 * constructor and any real database access). Mirrors test_game_follower_deck.php.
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
    // at declaration time, plus a recording DbQuery (captures the INSERTs the
    // setup helpers issue) and an in-memory estate_tile_supply store answered by
    // getCollectionFromDb (so getEstateTileOfferState has rows to project). The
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
        /** @var array<int, array<string, mixed>> in-memory estate_tile_supply rows */
        public static array $estateTileSupply = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$estateTileSupply = [];
        }

        // static::DbQuery — record the call (setupEstateTiles / setupNewGame issue
        // the estate_tile_supply INSERT plus the player / forum_action /
        // emperor_stack / follower_deck / hippodrome INSERTs; none of it is
        // executed).
        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;
        }

        // getCollectionFromDb — answer the estate_tile_supply read from the
        // in-memory store (getEstateTileOfferState is the only reader in this
        // test). Every other query returns [] (the setup helpers that read the
        // player table tolerate an empty result).
        public function getCollectionFromDb($sql)
        {
            $sql = (string)$sql;
            if (preg_match('/FROM\s+`?estate_tile_supply`?/i', $sql)) {
                return self::$estateTileSupply;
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
    use Bga\Games\NovaRoma\EstateTiles;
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

    // Every tile id, for the "references all 30 ids" assertions.
    $allIds = array_map(static fn ($t) => (string)$t['id'], EstateTiles::tiles());

    echo "== Estate Tiles Offer + supply setup + state tests ==\n";

    // -----------------------------------------------------------------------
    // 1. setupEstateTiles (unit): one INSERT into estate_tile_supply, the right
    //    column list, one well-typed 11-field tuple per tile (30 total), every
    //    tile id referenced exactly once, and the offer/stack split. The tile
    //    catalog + shuffle + SQL come from EstateTiles; the split is structural
    //    (by broad_type + supply_position) so it holds for any shuffle.
    // -----------------------------------------------------------------------
    echo "\n[1] setupEstateTiles issues one well-formed estate_tile_supply INSERT\n";

    $g = make_game();
    $m = new ReflectionMethod(Game::class, 'setupEstateTiles');
    $m->setAccessible(true);
    $m->invoke($g);

    assert_true(count(Table::$queries) === 1, 'setupEstateTiles issues exactly one DbQuery', $failures, $checks);
    $sql = (string)(Table::$queries[0] ?? '');
    assert_true((bool) preg_match('/INSERT INTO\s+`?estate_tile_supply`?\s*\(/i', $sql), 'the query INSERTs into estate_tile_supply', $failures, $checks);
    // Tolerate backtick-quoted column names: the estate_tile_supply INSERT
    // backticks its columns (like the sibling estate_tile INSERT), so strip the
    // backticks for this check only (the rest of the SQL is matched verbatim).
    $colList = str_replace('`', '', $sql);
    assert_true(
        (bool) preg_match(
            '/\(supply_position,\s*broad_type,\s*tile_id_str,\s*tile_name,\s*kind,\s*single_use,\s*facing,\s*location,\s*location_arg,\s*bg_pos_x,\s*bg_pos_y\)/i',
            $colList
        ),
        'column list is (supply_position, broad_type, tile_id_str, tile_name, kind, single_use, facing, location, location_arg, bg_pos_x, bg_pos_y)',
        $failures,
        $checks
    );

    // The first parenthesised group is the column list; the rest are the value
    // tuples. Each value tuple has exactly 11 fields.
    $groups = preg_match_all('/\(([^()]*)\)/', $sql, $mm) ? $mm[1] : [];
    $valueTuples = array_slice($groups, 1);
    assert_true(count($valueTuples) === EstateTiles::TOTAL, 'one value tuple per tile (30)', $failures, $checks);

    // Per-tuple structural checks. The shuffle is random, so the structure is
    // asserted by broad_type + supply_position (the offer is the top OFFER of each
    // pile, the rest the stack), not by a fixed tile order.
    $tupleOk = true;
    $idsInSql = [];
    $offerBasic = 0;
    $offerSpecial = 0;
    $stackBasic = 0;
    $stackSpecial = 0;
    $basicPositions = [];
    $specialPositions = [];
    $basicOfferSlots = [];
    foreach ($valueTuples as $i => $t) {
        $fields = explode(", ", $t);
        if (count($fields) !== 11) {
            $tupleOk = false;
            $failures[] = "tuple #$i has " . count($fields) . " fields, expected 11";
            continue;
        }
        // field 0: supply_position (integer); fields 1-4: quoted strings
        // (broad_type, id, name, kind); fields 5-6: single_use, facing (0/1);
        // field 7: location (quoted); field 8: location_arg (integer); fields
        // 9-10: bg_pos_x, bg_pos_y (numbers, from num()).
        if (!preg_match('/^-?\d+$/', $fields[0])) {
            $tupleOk = false;
        }
        for ($f = 1; $f <= 4; $f++) {
            if (!preg_match("/^'[^']*'$/", $fields[$f])) {
                $tupleOk = false;
            }
        }
        if (!in_array($fields[5], ['0', '1'], true) || !in_array($fields[6], ['0', '1'], true)) {
            $tupleOk = false;
        }
        if (!preg_match("/^'(offer|stack)'$/", $fields[7])) {
            $tupleOk = false;
        }
        if (!preg_match('/^-?\d+$/', $fields[8])) {
            $tupleOk = false;
        }
        for ($f = 9; $f <= 10; $f++) {
            if (!preg_match('/^-?\d+(\.\d+)?$/', $fields[$f])) {
                $tupleOk = false;
            }
        }

        // Collect the (quoted) id and the broad_type / supply_position / location.
        $id = trim($fields[2], "'");
        $broadType = trim($fields[1], "'");
        $position = (int)$fields[0];
        $location = trim($fields[7], "'");
        $facing = (int)$fields[6];
        $locArg = (int)$fields[8];

        if (!EstateTiles::isValidId($id)) {
            $tupleOk = false;
            $failures[] = "tuple #$i references an unknown id: $id";
        }
        $idsInSql[] = $id;

        // The offer/stack split is structural: the top OFFER of each pile is the
        // face-up offer (facing 0, location 'offer'), the rest are the face-down
        // stack (facing 1, location 'stack').
        if ($broadType === 'basic') {
            $basicPositions[] = $position;
            if ($position < EstateTiles::OFFER_BASIC) {
                // A basic offer tile: facing 0, location 'offer', location_arg =
                // its slot (0-3).
                if ($location !== 'offer' || $facing !== 0 || $locArg !== $position) {
                    $tupleOk = false;
                    $failures[] = "basic offer tuple #$i is not (offer, facing 0, arg=position): $t";
                }
                $offerBasic++;
                $basicOfferSlots[] = $locArg;
            } else {
                // A basic stack tile: facing 1, location 'stack', location_arg 0.
                if ($location !== 'stack' || $facing !== 1 || $locArg !== 0) {
                    $tupleOk = false;
                    $failures[] = "basic stack tuple #$i is not (stack, facing 1, arg 0): $t";
                }
                $stackBasic++;
            }
        } elseif ($broadType === 'special') {
            $specialPositions[] = $position;
            if ($position < EstateTiles::OFFER_SPECIAL) {
                // The single special offer tile: facing 0, location 'offer',
                // location_arg 0.
                if ($location !== 'offer' || $facing !== 0 || $locArg !== 0) {
                    $tupleOk = false;
                    $failures[] = "special offer tuple #$i is not (offer, facing 0, arg 0): $t";
                }
                $offerSpecial++;
            } else {
                // A special stack tile: facing 1, location 'stack', location_arg 0.
                if ($location !== 'stack' || $facing !== 1 || $locArg !== 0) {
                    $tupleOk = false;
                    $failures[] = "special stack tuple #$i is not (stack, facing 1, arg 0): $t";
                }
                $stackSpecial++;
            }
        } else {
            $tupleOk = false;
            $failures[] = "tuple #$i has an unexpected broad_type: $broadType";
        }
    }
    assert_true($tupleOk, 'every tuple has 11 well-typed values in column order', $failures, $checks);

    // The INSERT references every one of the 30 tile ids, exactly once, and the
    // 30 ids cover the catalog (no tile dropped or duplicated).
    $refsAll = true;
    foreach ($allIds as $id) {
        if (substr_count($sql, "'" . $id . "'") !== 1) {
            $refsAll = false;
            $failures[] = "id '$id' is not referenced exactly once";
        }
    }
    assert_true($refsAll, 'the INSERT references every one of the 30 tile ids exactly once', $failures, $checks);
    assert_true(count($idsInSql) === count(array_unique($idsInSql)), 'no two tuples reference the same id', $failures, $checks);
    assert_true(
        count(array_diff($allIds, $idsInSql)) === 0 && count(array_diff($idsInSql, $allIds)) === 0,
        'the 30 tuples cover exactly the 30 catalog tiles',
        $failures,
        $checks
    );
    assert_true(!preg_match('/\d+\.\d{5,}/', $sql), 'no over-long float literals in the estate SQL', $failures, $checks);

    // The offer/stack split: 4 Basic + 1 Special offer, 19 Basic + 6 Special stack.
    assert_true($offerBasic === EstateTiles::OFFER_BASIC, "OFFER_BASIC (4) basic offer tiles (got $offerBasic)", $failures, $checks);
    assert_true($offerSpecial === EstateTiles::OFFER_SPECIAL, "OFFER_SPECIAL (1) special offer tile (got $offerSpecial)", $failures, $checks);
    assert_true($stackBasic === EstateTiles::BASIC_TOTAL - EstateTiles::OFFER_BASIC, "BASIC_TOTAL - OFFER (19) basic stack tiles (got $stackBasic)", $failures, $checks);
    assert_true($stackSpecial === EstateTiles::SPECIAL_TOTAL - EstateTiles::OFFER_SPECIAL, "SPECIAL_TOTAL - OFFER (6) special stack tiles (got $stackSpecial)", $failures, $checks);
    // supply_position runs 0..22 for basic and 0..6 for special (one per pile,
    // top first).
    sort($basicPositions);
    sort($specialPositions);
    assert_true($basicPositions === range(0, EstateTiles::BASIC_TOTAL - 1), 'basic supply_position runs 0..22', $failures, $checks);
    assert_true($specialPositions === range(0, EstateTiles::SPECIAL_TOTAL - 1), 'special supply_position runs 0..6', $failures, $checks);
    // The 4 basic offer slots are exactly 0-3 (one per slot).
    sort($basicOfferSlots);
    assert_true($basicOfferSlots === range(0, EstateTiles::OFFER_BASIC - 1), 'the 4 basic offer slots fill 0-3 exactly once', $failures, $checks);

    // The single-use flag matches the catalog: a tile's single_use column is 1
    // iff EstateTiles marks it single-use (the 6 special ability tiles).
    $singleUseOk = true;
    foreach ($valueTuples as $t) {
        $fields = explode(", ", $t);
        $id = trim($fields[2], "'");
        $flag = (int)$fields[5];
        $expected = EstateTiles::byId($id)['singleUse'] ? 1 : 0;
        if ($flag !== $expected) {
            $singleUseOk = false;
            $failures[] = "single_use for $id is $flag, expected $expected";
        }
    }
    assert_true($singleUseOk, 'every tuple single_use matches the catalog', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. setupNewGame (integration): the estate_tile_supply INSERT is issued at
    //    game start, after the forum_action and emperor_stack INSERTs (step 7,
    //    before the follower_deck INSERT of step 8).
    // -----------------------------------------------------------------------
    echo "\n[2] setupNewGame wires in setupEstateTiles\n";

    $g = make_game();
    $m2 = new ReflectionMethod(Game::class, 'setupNewGame');
    $m2->setAccessible(true);
    $next = $m2->invoke($g, [10 => ['player_name' => 'a'], 20 => ['player_name' => 'b']]);
    assert_true($next === EmperorPhase::class, 'setupNewGame still returns EmperorPhase', $failures, $checks);

    $idxForum = -1;
    $idxEmperor = -1;
    $idxEstate = -1;
    $idxFollower = -1;
    foreach (Table::$queries as $i => $q) {
        if (preg_match('/INSERT INTO\s+`?forum_action`?/i', (string)$q)) {
            $idxForum = (int)$i;
        }
        if (preg_match('/INSERT INTO\s+`?emperor_stack`?/i', (string)$q)) {
            $idxEmperor = (int)$i;
        }
        if (preg_match('/INSERT INTO\s+`?estate_tile_supply`?/i', (string)$q)) {
            $idxEstate = (int)$i;
        }
        if (preg_match('/INSERT INTO\s+`?follower_deck`?/i', (string)$q)) {
            $idxFollower = (int)$i;
        }
    }
    assert_true($idxForum >= 0, 'setupNewGame issues the forum_action INSERT', $failures, $checks);
    assert_true($idxEmperor >= 0, 'setupNewGame issues the emperor_stack INSERT', $failures, $checks);
    assert_true($idxEstate >= 0, 'setupNewGame issues the estate_tile_supply INSERT', $failures, $checks);
    assert_true($idxFollower >= 0, 'setupNewGame issues the follower_deck INSERT', $failures, $checks);
    // Step 7 (estate) comes after forum + emperor (steps 4-6) and before the
    // follower deck (step 8).
    assert_true(
        $idxEstate > $idxEmperor && $idxEmperor > $idxForum,
        'the estate_tile_supply INSERT comes after the forum_action and emperor_stack INSERTs',
        $failures,
        $checks
    );
    assert_true(
        $idxEstate < $idxFollower,
        'the estate_tile_supply INSERT comes before the follower_deck INSERT (step 7 before step 8)',
        $failures,
        $checks
    );
    // The estate INSERT produced by setupNewGame references every id.
    $estateSql = (string)(Table::$queries[$idxEstate] ?? '');
    $refsAllSetup = true;
    foreach ($allIds as $id) {
        if (substr_count($estateSql, "'" . $id . "'") !== 1) {
            $refsAllSetup = false;
        }
    }
    assert_true($refsAllSetup, 'the setupNewGame estate_tile_supply INSERT references every tile id exactly once', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. getEstateTileOfferState (projection): the DB rows (returned as strings)
    //    become the front-end shape with the numeric fields coerced to real
    //    types (single_use -> bool), in the SQL's stable order.
    // -----------------------------------------------------------------------
    echo "\n[3] getEstateTileOfferState projects and coerces the rows\n";

    // The string-typed rows the DB would return (getEstateTileOfferState reads
    // them by the SELECT column names). One of each location/broad_type: a basic
    // offer, a basic stack, a special offer, a special stack.
    $seed = [
        [
            'tile_id_str' => 'estate-basic-horse-0', 'tile_name' => 'Horse',
            'broad_type' => 'basic', 'kind' => 'production', 'single_use' => '0',
            'facing' => '0', 'location' => 'offer', 'location_arg' => '2',
            'supply_position' => '2', 'bg_pos_x' => '66.67', 'bg_pos_y' => '40',
        ],
        [
            'tile_id_str' => 'estate-basic-wood-1', 'tile_name' => 'Wood',
            'broad_type' => 'basic', 'kind' => 'production', 'single_use' => '0',
            'facing' => '1', 'location' => 'stack', 'location_arg' => '0',
            'supply_position' => '15', 'bg_pos_x' => '33.33', 'bg_pos_y' => '20',
        ],
        [
            'tile_id_str' => 'estate-special-build', 'tile_name' => 'Build',
            'broad_type' => 'special', 'kind' => 'build', 'single_use' => '1',
            'facing' => '0', 'location' => 'offer', 'location_arg' => '0',
            'supply_position' => '0', 'bg_pos_x' => '33.33', 'bg_pos_y' => '0',
        ],
        [
            'tile_id_str' => 'estate-special-sail', 'tile_name' => 'Sail',
            'broad_type' => 'special', 'kind' => 'sail', 'single_use' => '1',
            'facing' => '1', 'location' => 'stack', 'location_arg' => '0',
            'supply_position' => '5', 'bg_pos_x' => '0', 'bg_pos_y' => '100',
        ],
    ];

    $g = make_game();
    Table::$estateTileSupply = $seed;
    $state = $g->getEstateTileOfferState();

    assert_true(count($state) === 4, 'getEstateTileOfferState returns one entry per row', $failures, $checks);

    // First row (basic offer): strings stay strings, ints/floats are coerced.
    $first = $state[0];
    assert_true(
        $first['id'] === 'estate-basic-horse-0' && $first['name'] === 'Horse'
            && $first['broadType'] === 'basic' && $first['kind'] === 'production'
            && $first['location'] === 'offer',
        'first row id/name/broadType/kind/location are strings',
        $failures,
        $checks
    );
    assert_true(
        $first['supplyPosition'] === 2 && is_int($first['supplyPosition'])
            && $first['locationArg'] === 2 && is_int($first['locationArg'])
            && $first['facing'] === 0 && is_int($first['facing']),
        'supplyPosition/locationArg/facing coerced to int',
        $failures,
        $checks
    );
    assert_true(
        $first['bgPosX'] === 66.67 && is_float($first['bgPosX'])
            && $first['bgPosY'] === 40.0 && is_float($first['bgPosY']),
        'bgPosX/bgPosY coerced to float',
        $failures,
        $checks
    );
    // single_use is a real bool (not a string/0/1): a basic tile is not
    // single-use.
    assert_true($first['singleUse'] === false && is_bool($first['singleUse']), 'single_use coerced to bool (false for a basic tile)', $failures, $checks);
    // Exactly the expected keys, in order (the front-end contract).
    assert_true(
        array_keys($first) === [
            'id', 'name', 'broadType', 'kind', 'singleUse', 'facing', 'location',
            'locationArg', 'supplyPosition', 'bgPosX', 'bgPosY',
        ],
        'each entry carries exactly the front-end keys in order',
        $failures,
        $checks
    );

    // Second row (basic stack): face-down, location 'stack', location_arg 0.
    $second = $state[1];
    assert_true(
        $second['facing'] === 1 && $second['location'] === 'stack' && $second['locationArg'] === 0
            && $second['supplyPosition'] === 15 && $second['bgPosX'] === 33.33,
        'second row: face-down stack, location, arg 0, position and its sprite cell',
        $failures,
        $checks
    );

    // Third row (special offer): single_use coerced to TRUE, location 'offer'.
    $third = $state[2];
    assert_true(
        $third['singleUse'] === true && is_bool($third['singleUse'])
            && $third['broadType'] === 'special' && $third['location'] === 'offer'
            && $third['locationArg'] === 0,
        'third row: a single-use special offer (singleUse true, offer, arg 0)',
        $failures,
        $checks
    );

    // Fourth row (special stack): face-down stack.
    $fourth = $state[3];
    assert_true(
        $fourth['location'] === 'stack' && $fourth['facing'] === 1 && $fourth['bgPosY'] === 100.0,
        'fourth row: face-down special stack',
        $failures,
        $checks
    );

    // An empty supply yields an empty state (no rows to project).
    $g = make_game();
    assert_true($g->getEstateTileOfferState() === [], 'empty estate_tile_supply yields an empty state', $failures, $checks);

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
