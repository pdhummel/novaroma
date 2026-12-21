<?php
/**
 * Standalone test for the Follower deck setup + state helpers added to Game.php:
 *
 *   - setupFollowerDeck(): shuffles all 40 Follower Cards and persists the full
 *     order to the follower_deck table (mirrors setupEmperorStack). The card
 *     catalog and the SQL VALUES list come from FollowerCards (single source of
 *     truth), so this test only checks the wiring: one INSERT, the right column
 *     list, one well-typed 6-field tuple per card, every card referenced, and a
 *     defensive count guard (40 cards).
 *   - setupNewGame(): wires setupFollowerDeck in — the follower_deck INSERT is
 *     issued at game start, after the forum_action and emperor_stack INSERTs.
 *   - getFollowerDeckState(): projects the follower_deck rows into the front-end
 *     shape (id/name/type/deckPosition/location/locationArg/ownerPlayerId/
 *     facing/bgPosX/bgPosY), coercing the string DB values to real types.
 *
 * Run from the project root:  php test/test_game_follower_deck.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table (with a recording DbQuery, an in-memory
 * follower_deck store answered by getCollectionFromDb, and the framework no-ops
 * setupNewGame needs) plus the recording gamestate and the modern globals store,
 * then load the real Game (and its real ForumArea / FollowerCards / PlayerBoard
 * dependencies) and call the methods via reflection with
 * newInstanceWithoutConstructor (bypassing the framework constructor and any
 * real database access). Mirrors test_game_setup_firstplayer.php.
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
    // setup helpers issue) and an in-memory follower_deck store answered by
    // getCollectionFromDb (so getFollowerDeckState has rows to project). The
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
        /** @var array<int, array<string, mixed>> in-memory follower_deck rows */
        public static array $followerDeck = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$followerDeck = [];
        }

        // static::DbQuery — record the call (setupFollowerDeck / setupNewGame
        // issue the follower_deck INSERT plus the player / forum_action /
        // emperor_stack INSERTs; none of it is executed).
        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;
        }

        // getCollectionFromDb — answer the follower_deck read from the in-memory
        // store (getFollowerDeckState is the only reader in this test).
        public function getCollectionFromDb($sql)
        {
            $sql = (string)$sql;
            if (preg_match('/FROM\s+`?follower_deck`?/i', $sql)) {
                return self::$followerDeck;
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
    use Bga\Games\NovaRoma\FollowerCards;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\PlayerBoard;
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

    // Every card id, for the "references all 40 ids" assertions.
    $allIds = array_map(static fn ($c) => $c['id'], FollowerCards::CARDS);

    echo "== Follower deck setup + state tests ==\n";

    // -----------------------------------------------------------------------
    // 1. setupFollowerDeck (unit): one INSERT into follower_deck, the right
    //    column list, one well-typed 6-field tuple per card (0..39), and every
    //    card id referenced. The card catalog + SQL come from FollowerCards.
    // -----------------------------------------------------------------------
    echo "\n[1] setupFollowerDeck issues one well-formed follower_deck INSERT\n";

    $g = make_game();
    $m = new ReflectionMethod(Game::class, 'setupFollowerDeck');
    $m->setAccessible(true);
    // A 4-player game: the top 4 cards are the Follower Offer (step 8), 2 cards
    // each are dealt to the 4 hands (step 18), and the remaining 28 stay in the
    // draw deck. (Single-wrap: invoke passes this array as the one $playerIds
    // argument, like the setupNewGame invoke in section [2].)
    $m->invoke($g, [10, 20, 30, 40]);

    assert_true(count(Table::$queries) === 1, 'setupFollowerDeck issues exactly one DbQuery', $failures, $checks);
    $sql = (string)(Table::$queries[0] ?? '');
    assert_true((bool) preg_match('/INSERT INTO\s+`?follower_deck`?\s*\(/i', $sql), 'the query INSERTs into follower_deck', $failures, $checks);
    assert_true(
        (bool) preg_match(
            '/\(deck_position,\s*follower_id_str,\s*follower_name,\s*type,\s*bg_pos_x,\s*bg_pos_y,\s*location,\s*owner_player_id,\s*location_arg\)/i',
            $sql
        ),
        'column list is (deck_position, follower_id_str, follower_name, type, bg_pos_x, bg_pos_y, location, owner_player_id, location_arg)',
        $failures,
        $checks
    );

    // The first parenthesised group is the column list; the rest are the value
    // tuples. Each value tuple has exactly 9 fields (the 6 deck fields + the 3
    // lifecycle fields: location, owner_player_id, location_arg).
    $groups = preg_match_all('/\(([^()]*)\)/', $sql, $mm) ? $mm[1] : [];
    $valueTuples = array_slice($groups, 1);
    assert_true(count($valueTuples) === FollowerCards::TOTAL, 'one value tuple per card (40)', $failures, $checks);

    $tupleOk = true;
    $handCount = 0;
    foreach ($valueTuples as $i => $t) {
        $fields = explode(", ", $t);
        if (count($fields) !== 9) {
            $tupleOk = false;
            $failures[] = "tuple #$i has " . count($fields) . " fields, expected 9";
            continue;
        }
        // field 0: deck_position (integer); fields 1-3: quoted strings
        // (id, name, type); fields 4-5: numbers (bg_pos_x, bg_pos_y).
        if (!preg_match('/^-?\d+$/', $fields[0])) {
            $tupleOk = false;
        }
        for ($f = 1; $f <= 3; $f++) {
            if (!preg_match("/^'[^']*'$/", $fields[$f])) {
                $tupleOk = false;
            }
        }
        for ($f = 4; $f <= 5; $f++) {
            if (!preg_match('/^-?\d+(\.\d+)?$/', $fields[$f])) {
                $tupleOk = false;
            }
        }
        // field 6: location (a quoted location); fields 7-8: owner_player_id and
        // location_arg (integers).
        if (!preg_match("/^'(deck|offer|hand|row|discard)'$/", $fields[6])) {
            $tupleOk = false;
        }
        for ($f = 7; $f <= 8; $f++) {
            if (!preg_match('/^-?\d+$/', $fields[$f])) {
                $tupleOk = false;
            }
        }
        // Count the dealt (hand) cards for the deal assertions below.
        if ($fields[6] === "'hand'") {
            $handCount++;
        }
    }
    assert_true($tupleOk, 'every tuple has 9 well-typed values in column order', $failures, $checks);

    // The INSERT references every one of the 40 card ids, and the deck_position
    // values run 0..39 (one per card, unique — matches the UNIQUE key).
    $refsAll = true;
    foreach ($allIds as $id) {
        if (!str_contains($sql, "'" . $id . "'")) {
            $refsAll = false;
        }
    }
    assert_true($refsAll, 'the INSERT references every one of the 40 card ids', $failures, $checks);
    assert_true(!preg_match('/\d+\.\d{5,}/', $sql), 'no over-long float literals in the deck SQL', $failures, $checks);
    $positions = array_map(static fn ($t) => (int) explode(", ", $t)[0], $valueTuples);
    sort($positions);
    assert_true($positions === range(0, FollowerCards::TOTAL - 1), 'deck_position runs 0..39 (one per card)', $failures, $checks);

    // The Follower Offer (step 8) + the starting-hand deal (step 18): the top
    // OFFER_SIZE (4) cards are the offer (location 'offer', owner 0, slot 0-3);
    // each of the 4 players is then dealt 2 cards (location 'hand', their owner,
    // slot 0/1); the remaining 28 stay in the draw deck (location 'deck', owner
    // 0, arg 0).
    $offerCount = 0;
    $offerSlots = [];
    $dealOk = true;
    $byPlayer = [10 => [], 20 => [], 30 => [], 40 => []];
    $deckCount = 0;
    foreach ($valueTuples as $t) {
        $fields = explode(", ", $t);
        $location = $fields[6] ?? '';
        if ($location === "'hand'") {
            $owner = (int) ($fields[7] ?? 0);
            $slot = (int) ($fields[8] ?? 0);
            if (!isset($byPlayer[$owner]) || $slot < 0 || $slot >= FollowerCards::START_IN_HAND) {
                $dealOk = false;
                $failures[] = "hand row has a bad owner/slot: owner=$owner slot=$slot";
            } else {
                $byPlayer[$owner][] = $slot;
            }
        } elseif ($location === "'offer'") {
            // An offer card: owner 0, slot 0-3 (the offer position).
            $slot = (int) ($fields[8] ?? -1);
            if ((int) ($fields[7] ?? -1) !== 0 || $slot < 0 || $slot >= FollowerCards::OFFER_SIZE) {
                $dealOk = false;
                $failures[] = "offer row is not owner 0 / slot 0-3: " . $t;
            } else {
                $offerSlots[] = $slot;
            }
            $offerCount++;
        } elseif ($location === "'deck'") {
            if ((int) ($fields[7] ?? -1) !== 0 || (int) ($fields[8] ?? -1) !== 0) {
                $dealOk = false;
                $failures[] = "deck row is not owner 0 / arg 0: " . $t;
            }
            $deckCount++;
        } else {
            $dealOk = false;
            $failures[] = "tuple has an unexpected location: $location";
        }
    }
    assert_true($dealOk, 'every tuple is an offer / hand row (owner + slot) or a deck row (owner 0 / arg 0)', $failures, $checks);
    // The Follower Offer: exactly OFFER_SIZE (4) cards, one per slot 0-3.
    sort($offerSlots);
    assert_true(
        $offerCount === FollowerCards::OFFER_SIZE,
        "the offer INSERT has OFFER_SIZE offer rows (got $offerCount)",
        $failures,
        $checks
    );
    assert_true(
        $offerSlots === range(0, FollowerCards::OFFER_SIZE - 1),
        'the offer fills slots 0-' . (FollowerCards::OFFER_SIZE - 1) . ' exactly once',
        $failures,
        $checks
    );
    // The starting-hand deal: each of the 4 players is dealt 2 cards (slots 0/1).
    assert_true(
        $handCount === FollowerCards::START_IN_HAND * 4,
        "the deal INSERT has START_IN_HAND * 4 hand rows (got $handCount)",
        $failures,
        $checks
    );
    $eachPlayer = true;
    foreach ($byPlayer as $owner => $slots) {
        sort($slots);
        if ($slots !== range(0, FollowerCards::START_IN_HAND - 1)) {
            $eachPlayer = false;
            $failures[] = "player $owner has slots " . json_encode($slots) . ', expected 0..' . (FollowerCards::START_IN_HAND - 1);
        }
    }
    assert_true($eachPlayer, 'each of the 4 players is dealt exactly START_IN_HAND cards (slots 0/1)', $failures, $checks);
    // The offer + hands are taken off the top; the rest stay in the draw deck.
    assert_true(
        $deckCount === FollowerCards::TOTAL - FollowerCards::OFFER_SIZE - FollowerCards::START_IN_HAND * 4,
        'the remaining cards stay in the draw deck (after the offer + hands)',
        $failures,
        $checks
    );

    // -----------------------------------------------------------------------
    // 2. setupNewGame (integration): the follower_deck INSERT is issued at game
    //    start, after the forum_action and emperor_stack INSERTs.
    // -----------------------------------------------------------------------
    echo "\n[2] setupNewGame wires in setupFollowerDeck\n";

    $g = make_game();
    $m2 = new ReflectionMethod(Game::class, 'setupNewGame');
    $m2->setAccessible(true);
    $next = $m2->invoke($g, [10 => ['player_name' => 'a'], 20 => ['player_name' => 'b']]);
    assert_true($next === EmperorPhase::class, 'setupNewGame still returns EmperorPhase', $failures, $checks);

    $idxForum = -1;
    $idxEmperor = -1;
    $idxFollower = -1;
    foreach (Table::$queries as $i => $q) {
        if (preg_match('/INSERT INTO\s+`?forum_action`?/i', (string)$q)) {
            $idxForum = (int)$i;
        }
        if (preg_match('/INSERT INTO\s+`?emperor_stack`?/i', (string)$q)) {
            $idxEmperor = (int)$i;
        }
        if (preg_match('/INSERT INTO\s+`?follower_deck`?/i', (string)$q)) {
            $idxFollower = (int)$i;
        }
    }
    assert_true($idxForum >= 0, 'setupNewGame issues the forum_action INSERT', $failures, $checks);
    assert_true($idxEmperor >= 0, 'setupNewGame issues the emperor_stack INSERT', $failures, $checks);
    assert_true($idxFollower >= 0, 'setupNewGame issues the follower_deck INSERT', $failures, $checks);
    assert_true(
        $idxFollower > $idxEmperor && $idxEmperor > $idxForum,
        'the follower_deck INSERT comes after the forum_action and emperor_stack INSERTs',
        $failures,
        $checks
    );
    // The follower_deck INSERT produced by setupNewGame references every id.
    $refsAllSetup = true;
    $followerSql = (string)(Table::$queries[$idxFollower] ?? '');
    foreach ($allIds as $id) {
        if (!str_contains($followerSql, "'" . $id . "'")) {
            $refsAllSetup = false;
        }
    }
    assert_true($refsAllSetup, 'the setupNewGame follower_deck INSERT references every card id', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. getFollowerDeckState (projection): the DB rows (returned as strings)
    //    become the front-end shape with the numeric fields coerced to real
    //    types, in the SQL's stable order.
    // -----------------------------------------------------------------------
    echo "\n[3] getFollowerDeckState projects and coerces the rows\n";

    // The string-typed rows the DB would return (getFollowerDeckState reads them
    // by the SELECT column names). Three locations (hand / row / deck), one
    // face-down, owners and float sprite cells.
    $seed = [
        [
            'follower_id_str' => 'follower-translator', 'follower_name' => 'Translator',
            'type' => 'once_per_round', 'deck_position' => '3', 'location' => 'hand',
            'location_arg' => '1', 'owner_player_id' => '10', 'facing' => '0',
            'bg_pos_x' => '0', 'bg_pos_y' => '0',
        ],
        [
            'follower_id_str' => 'follower-tamer', 'follower_name' => 'Tamer',
            'type' => 'permanent', 'deck_position' => '7', 'location' => 'row',
            'location_arg' => '0', 'owner_player_id' => '20', 'facing' => '1',
            'bg_pos_x' => '37.5', 'bg_pos_y' => '25',
        ],
        [
            'follower_id_str' => 'follower-minter', 'follower_name' => 'Minter',
            'type' => 'end_game', 'deck_position' => '12', 'location' => 'deck',
            'location_arg' => '0', 'owner_player_id' => '0', 'facing' => '0',
            'bg_pos_x' => '50', 'bg_pos_y' => '50',
        ],
    ];

    $g = make_game();
    Table::$followerDeck = $seed;
    $state = $g->getFollowerDeckState();

    assert_true(count($state) === 3, 'getFollowerDeckState returns one entry per row', $failures, $checks);

    // First card (hand, face-up, owner 10): strings stay strings, ints/floats
    // are coerced.
    $first = $state[0];
    assert_true(
        $first['id'] === 'follower-translator' && $first['name'] === 'Translator'
            && $first['type'] === 'once_per_round' && $first['location'] === 'hand',
        'first card id/name/type/location are strings',
        $failures,
        $checks
    );
    assert_true($first['deckPosition'] === 3 && is_int($first['deckPosition']), 'deckPosition coerced to int', $failures, $checks);
    assert_true(
        $first['locationArg'] === 1 && is_int($first['locationArg'])
            && $first['ownerPlayerId'] === 10 && is_int($first['ownerPlayerId'])
            && $first['facing'] === 0 && is_int($first['facing']),
        'locationArg/ownerPlayerId/facing coerced to int',
        $failures,
        $checks
    );
    assert_true(
        $first['bgPosX'] === 0.0 && is_float($first['bgPosX'])
            && $first['bgPosY'] === 0.0 && is_float($first['bgPosY']),
        'bgPosX/bgPosY coerced to float',
        $failures,
        $checks
    );
    // Exactly the expected keys, in order (the front-end contract).
    assert_true(
        array_keys($first) === [
            'id', 'name', 'type', 'deckPosition', 'location', 'locationArg',
            'ownerPlayerId', 'facing', 'bgPosX', 'bgPosY',
        ],
        'each entry carries exactly the front-end keys in order',
        $failures,
        $checks
    );

    // Second card (row, face-down, owner 20, non-zero float sprite cell).
    $second = $state[1];
    assert_true(
        $second['facing'] === 1 && $second['ownerPlayerId'] === 20
            && $second['location'] === 'row' && $second['bgPosX'] === 37.5
            && $second['bgPosY'] === 25.0,
        'second card: face-down facing, owner, row, and its sprite cell',
        $failures,
        $checks
    );

    // A deck-only card has owner 0 (not in a player's possession).
    $third = $state[2];
    assert_true($third['ownerPlayerId'] === 0 && $third['location'] === 'deck', 'deck card has owner 0', $failures, $checks);

    // An empty deck yields an empty state (no rows to project).
    $g = make_game();
    assert_true($g->getFollowerDeckState() === [], 'empty follower_deck yields an empty state', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. getFollowerDeckState privacy: a hand is private to its owner. A hand
    //    card not owned by the viewing player is blanked (id ->
    //    FOLLOWER_HIDDEN_ID, name/type empty, sprite cell 0/0, facing face-down)
    //    while its grouping (location / location_arg / owner_player_id /
    //    deck_position) is kept so the front end can still count the hand. Cards
    //    in every other location (offer / row / deck / discard) are public and
    //    sent in full, even when the viewer does not own them. $currentPlayerId =
    //    0 (the no-viewer / god case, also the default in section [3]) shows all.
    // -----------------------------------------------------------------------
    echo "\n[4] getFollowerDeckState hides hands not owned by the viewer\n";

    // Reuse the section [3] seed: card 0 = hand (owner 10), card 1 = row
    // (owner 20), card 2 = deck (owner 0).
    $g = make_game();
    Table::$followerDeck = $seed;

    // 4a. Viewer IS the hand owner (10): the hand card is shown in full (its
    //     identity is intact), and the public row / deck cards are shown too.
    $stateOwner = $g->getFollowerDeckState(10);
    assert_true(count($stateOwner) === 3, 'owner view still returns all 3 cards', $failures, $checks);
    $ownHand = $stateOwner[0];
    assert_true(
        $ownHand['id'] === 'follower-translator' && $ownHand['name'] === 'Translator'
            && $ownHand['type'] === 'once_per_round' && $ownHand['facing'] === 0
            && $ownHand['bgPosX'] === 0.0 && $ownHand['bgPosY'] === 0.0,
        'the owner sees their own hand card in full (identity intact)',
        $failures,
        $checks
    );
    // The public row card (owned by someone else) is shown in full to the owner.
    $ownRow = $stateOwner[1];
    assert_true(
        $ownRow['id'] === 'follower-tamer' && $ownRow['name'] === 'Tamer'
            && $ownRow['type'] === 'permanent' && $ownRow['facing'] === 1
            && $ownRow['bgPosX'] === 37.5,
        'the owner sees another player\'s public Follower-Row card in full',
        $failures,
        $checks
    );

    // 4b. Viewer owns NOTHING in the seed (99): the hand card is hidden, the
    //     public row card (owned by 20, not the viewer) is still shown in full
    //     (the Follower Row is public regardless of owner), and the deck card is
    //     shown.
    $stateOther = $g->getFollowerDeckState(99);
    assert_true(count($stateOther) === 3, 'non-owner view still returns all 3 cards (hidden ones kept for the count)', $failures, $checks);
    $hiddenHand = $stateOther[0];
    assert_true(
        $hiddenHand['id'] === Game::FOLLOWER_HIDDEN_ID
            && $hiddenHand['name'] === '' && $hiddenHand['type'] === '',
        'a non-owner\'s hand card is blanked (hidden id, empty name/type)',
        $failures,
        $checks
    );
    assert_true(
        $hiddenHand['facing'] === PlayerBoard::FACING_DOWN
            && $hiddenHand['bgPosX'] === 0.0 && $hiddenHand['bgPosY'] === 0.0,
        'the hidden hand card is face-down with a blanked sprite cell',
        $failures,
        $checks
    );
    // The grouping fields survive, so the front end can count the hand.
    assert_true(
        $hiddenHand['location'] === 'hand' && $hiddenHand['locationArg'] === 1
            && $hiddenHand['ownerPlayerId'] === 10 && $hiddenHand['deckPosition'] === 3,
        'the hidden hand card keeps its grouping (location/arg/owner/position)',
        $failures,
        $checks
    );
    // The public row card (owner 20, viewer 99) is still shown in full: the
    // Follower Row is public regardless of who owns the card.
    $publicRow = $stateOther[1];
    assert_true(
        $publicRow['id'] === 'follower-tamer' && $publicRow['name'] === 'Tamer'
            && $publicRow['type'] === 'permanent' && $publicRow['facing'] === 1
            && $publicRow['bgPosX'] === 37.5 && $publicRow['ownerPlayerId'] === 20,
        'a Follower-Row card is public to a viewer who does not own it',
        $failures,
        $checks
    );
    // The deck card (owner 0) is shown in full (public).
    $publicDeck = $stateOther[2];
    assert_true(
        $publicDeck['id'] === 'follower-minter' && $publicDeck['name'] === 'Minter'
            && $publicDeck['type'] === 'end_game' && $publicDeck['bgPosX'] === 50.0,
        'a deck card is public to any viewer',
        $failures,
        $checks
    );

    // 4c. An OFFER card (location = offer) is public too — hidden only when in a
    //     hand. Add an offer card to the seed and confirm it is shown to a viewer
    //     who does not own it (offer has no owner, owner 0).
    $seedOffer = $seed;
    $seedOffer[] = [
        'follower_id_str' => 'follower-architect', 'follower_name' => 'Architect',
        'type' => 'once_per_round', 'deck_position' => '5', 'location' => 'offer',
        'location_arg' => '2', 'owner_player_id' => '0', 'facing' => '0',
        'bg_pos_x' => '12.5', 'bg_pos_y' => '75',
    ];
    $g = make_game();
    Table::$followerDeck = $seedOffer;
    $stateOffer = $g->getFollowerDeckState(99);
    // The offer card is the 4th (alphabetical offer < row, but the stub returns
    // the seed in seed order, so it is appended last).
    $offerCard = $stateOffer[3];
    assert_true(
        $offerCard['id'] === 'follower-architect' && $offerCard['name'] === 'Architect'
            && $offerCard['location'] === 'offer' && $offerCard['bgPosX'] === 12.5,
        'an offer card is public to any viewer (not hidden)',
        $failures,
        $checks
    );
    // And the hand card in that same view is still hidden.
    assert_true(
        $stateOffer[0]['id'] === Game::FOLLOWER_HIDDEN_ID && $stateOffer[0]['name'] === '',
        'the hand is still hidden in a view that also contains a public offer',
        $failures,
        $checks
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
