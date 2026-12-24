<?php
/**
 * Test for the Produce action's hire sub-action (rulebook p.13):
 *
 *   - ProduceAction::getArgs carries the shared action args (action id / player
 *     / power / subactionTaken) plus the hire button gates: `powerRemaining`
 *     (power minus the powers already spent this action), `wheat` (afford the
 *     1-Wheat hire cost) and `artisans` (the Available Artisan Area count).
 *   - actHireArtisan: pay 1 Wheat and take a new Artisan from the general supply
 *     into the Available Artisan Area, spending ONE of the action's powers (the
 *     `produce_power_used` flag in the current turn). Emits "resourcesChanged"
 *     (the spent Wheat + the new Artisan, the board redraw, naming the player)
 *     and "produceChanged" (the fresh button gates). Repeatable while a power
 *     remains and a Wheat is held; once the power is spent the next hire throws
 *     ("no Produce power left").
 *   - The Available Artisan Area is NOT capped in play (rulebook p.13: "you may
 *     have any number of Artisans during the round"): a hire grows the count
 *     past 3 (the cap of 3 is a Cleanup concern, PlayerBoard::clampArtisans).
 *   - The hire is guarded (requireProduceActive) and throws when the active
 *     action is not the Produce action; a hire with no Wheat to pay throws
 *     before spending anything (no Artisan added, no power spent).
 *   - The two completions (inherited from ActionStateBase) are mutually exclusive
 *     (rulebook p.7: forfeit OR take sub-actions, not both): Forfeit (actForfeit)
 *     closes once a hire is taken (it throws after one); End Action (actFinish)
 *     opens only after a hire (it throws before one). The "produceChanged"
 *     notification carries the `subactionTaken` gate. A fresh turn resets the
 *     `produce_power_used` flag.
 *
 * Stub approach mirrors test_trade_action.php: a minimal Table (in-memory player
 * resources + forum layout + emperor placement), a recording notify (all + player)
 * and globals store, then the real Game / ForumArea / PlayerBoard / ForumTurn /
 * ActionStateBase / ProduceAction are loaded and the state methods called directly.
 *
 * Run from the project root:  php test/test_produce_action.php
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

    // Recording stand-in for $this->bga->notify (all + player). `all` is recorded
    // as [id, args]; `player` as [playerId, id, args] (unused here — the hire
    // notifies only via all).
    class NotifyStub
    {
        /** @var array<int, array{0:string,1:array}> recorded notify->all calls */
        public array $all = [];
        /** @var array<int, array{0:int,1:string,2:array}> recorded notify->player calls */
        public array $player = [];

        public function all($id, $text, $args = []): void
        {
            $this->all[] = [$id, $args];
        }

        public function player($playerId, $id, $text, $args = []): void
        {
            $this->player[] = [(int) $playerId, $id, $args];
        }
    }

    // Minimal stand-in for $this->bga (globals store + notify).
    class BgaStub
    {
        public Globals $globals;
        public NotifyStub $notify;

        public function __construct()
        {
            $this->globals = new Globals();
            $this->notify = new NotifyStub();
        }
    }

    // Minimal stand-in so `class Game extends \Bga\GameFramework\Table` resolves
    // at declaration time, plus an in-memory mini-DB (player resources, the forum
    // layout/placements, the emperor placement) answered by getCollectionFromDb.
    // The constructor is never called (newInstanceWithoutConstructor).
    class Table
    {
        public $bga = null;
        public $gamestate = null;

        /** @var string[] recorded static::DbQuery calls (for assertions) */
        public static array $queries = [];
        /** @var array<int, array<string,int>> in-memory forum_placement rows */
        public static array $forumPlacement = [];
        /** @var array<int, string> in-memory forum_action map: slot_id => action id */
        public static array $forumAction = [];
        /** @var array<int, array<string,int>> in-memory emperor_placement rows */
        public static array $emperorPlacement = [];
        /** @var int row count for the `player` table (playerCount) */
        public static int $playerCount = 2;
        /** @var array<int, array<string,int>> in-memory `player` resources,
         *  keyed by player_id then by resource suffix (e.g. "coins"). */
        public static array $playerResources = [];

        public function __construct()
        {
        }

        public static function reset(): void
        {
            self::$queries = [];
            self::$forumPlacement = [];
            self::$forumAction = [];
            self::$emperorPlacement = [];
            self::$playerCount = 2;
            self::$playerResources = [];
        }

        // Framework read the real Game methods use. The real framework runs the
        // SQL through DbQuery, so we do the same: answer each query from the
        // in-memory store (unmatched reads fall through to []).
        public function getCollectionFromDb($sql)
        {
            return static::DbQuery($sql);
        }

        // The real BGA Table provides getPlayerNameById (the hire's log message
        // names the player). The stub has no player names, so return a
        // deterministic placeholder (the test only checks that the notification
        // carries a player_name string).
        public function getPlayerNameById(int $playerId): string
        {
            return 'Player ' . $playerId;
        }

        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;

            // ---- forum_layout / placements -------------------------------

            if (preg_match('/INSERT INTO `forum_placement`/i', $sql)) {
                if (preg_match('/VALUES\s*\(\s*(\d+),\s*(\d+),\s*(\d+),\s*(\d+),\s*(\d+),\s*(\d+)\s*\)/i', $sql, $m)) {
                    self::$forumPlacement[] = [
                        'round'        => (int) $m[1],
                        'player_id'    => (int) $m[2],
                        'col'          => (int) $m[3],
                        'row'          => (int) $m[4],
                        'kind'         => (int) $m[5],
                        'placed_order' => (int) $m[6],
                    ];
                }
                return;
            }

            // isCellOccupied: forum_presence at one cell (round + col + row).
            if (preg_match('/SELECT\s+`id`\s+FROM\s+`forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $col = self::intOrNullFrom($sql, '`col`\s*=\s*(\d+)');
                $row = self::intOrNullFrom($sql, '`row`\s*=\s*(\d+)');
                foreach (self::$forumPlacement as $r) {
                    if ($r['round'] === $round
                        && ($col === null || $r['col'] === $col)
                        && ($row === null || $r['row'] === $row)
                    ) {
                        return [['id' => 1]];
                    }
                }
                return [];
            }

            // countPatriciansThisRound (round + kind) AND patricianCountInLine
            // (round + player_id + kind + col|row): parse whichever filters the
            // query carries.
            if (preg_match('/COUNT\(\*\)\s+AS\s+n\s+FROM\s+`forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $kind = self::intOrNullFrom($sql, '`kind`\s*=\s*(\d+)');
                $col = self::intOrNullFrom($sql, '`col`\s*=\s*(\d+)');
                $row = self::intOrNullFrom($sql, '`row`\s*=\s*(\d+)');
                $n = 0;
                foreach (self::$forumPlacement as $r) {
                    if ($r['round'] === $round
                        && ($player === null || $r['player_id'] === $player)
                        && ($kind === null || $r['kind'] === $kind)
                        && ($col === null || $r['col'] === $col)
                        && ($row === null || $r['row'] === $row)
                    ) {
                        $n++;
                    }
                }
                return [['n' => $n]];
            }

            // forum_action: getActionIdForSlot (slot_id -> action id) OR
            // getSlotForAction (action id -> slot_id).
            if (preg_match('/FROM\s+`forum_action`/i', $sql)) {
                $slot = self::intOrNullFrom($sql, '`slot_id`\s*=\s*(\d+)');
                if ($slot !== null) {
                    $id = self::$forumAction[$slot] ?? null;
                    return $id === null ? [] : [['action_id_str' => $id]];
                }
                $actionId = self::stringFrom($sql, "`action_id_str`\s*=\s*'([^']*)'");
                foreach (self::$forumAction as $s => $a) {
                    if ($a === $actionId) {
                        return [['slot_id' => (int) $s]];
                    }
                }
                return [];
            }

            // emperorInLine (only grid_x OR only grid_y) / isCellOccupied (both).
            if (preg_match('/FROM\s+`emperor_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $gx = self::intOrNullFrom($sql, '`grid_x`\s*=\s*(\d+)');
                $gy = self::intOrNullFrom($sql, '`grid_y`\s*=\s*(\d+)');
                foreach (self::$emperorPlacement as $r) {
                    if ($r['round'] !== $round) {
                        continue;
                    }
                    if ($gx !== null && $r['grid_x'] !== $gx) {
                        continue;
                    }
                    if ($gy !== null && $r['grid_y'] !== $gy) {
                        continue;
                    }
                    return [['id' => 1]];
                }
                return [];
            }

            // ---- player resources -----------------------------------------

            // Increment form (addCoins / addPatricians): player_<r> = player_<r>
            // + N (N signed — a forfeit gains a coin with +1).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*`player_\1`\s*\+\s*(-?\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $delta = (int) $m[2];
                $playerId = (int) $m[3];
                $current = self::$playerResources[$playerId][$resource] ?? 0;
                self::$playerResources[$playerId][$resource] = $current + $delta;
                return;
            }

            // Set form: player_<r> = N (addGood -> setGood, clamped 0..5;
            // setArtisans, floored at 0 — unclamped in play).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
                return;
            }

            // Single-resource read (getGood / getArtisans / getPlayerResource).
            if (preg_match('/SELECT\s+`player_(\w+)`\s+AS\s+`value`\s+FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $playerId = (int) $m[2];
                return [['value' => self::$playerResources[$playerId][$resource] ?? 0]];
            }

            // Full player board row (Game::playerResourceRow — the hire's
            // resourcesChanged notification).
            if (preg_match('/FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)
                && !preg_match('/AS\s+`value`/i', $sql)
            ) {
                $playerId = (int) $m[1];
                $row = ['id' => $playerId];
                foreach (['wheat', 'wine', 'stone', 'wood', 'horse', 'coins', 'influence', 'artisans', 'achievements', 'patricians', 'legionnaires', 'buildingblocks'] as $r) {
                    $row[$r] = self::$playerResources[$playerId][$r] ?? 0;
                }
                return [$row];
            }

            if (preg_match('/FROM\s+`player`/i', $sql)) {
                return [['n' => self::$playerCount]];
            }

            return [];
        }

        private static function intFrom(string $sql, string $pattern): int
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (int) $m[1];
            }
            return 0;
        }

        private static function intOrNullFrom(string $sql, string $pattern): ?int
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (int) $m[1];
            }
            return null;
        }

        private static function stringFrom(string $sql, string $pattern): ?string
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (string) $m[1];
            }
            return null;
        }
    }

    // Minimal stand-in for the framework's StateType.
    class StateType
    {
        public const GAME = 'game';
        public const ACTIVE_PLAYER = 'active_player';
        public const MULTIPLE_ACTIVE_PLAYER = 'multipleactiveplayer';
        public const PRIVATE = 'private';
    }
}

namespace Bga\GameFramework\States {
    // Minimal stand-in for the framework's GameState (the state reaches the bga
    // through it, set from the game's bga).
    class GameState
    {
        public $bga = null;

        public function __construct($game, $id = 0, $type = null, bool $updateGameProgression = false)
        {
            $this->bga = $game->bga;
        }
    }

    #[\Attribute]
    class PossibleAction
    {
    }
}

namespace Bga\GameFramework {
    class UserException extends \Exception
    {
    }
}

namespace {
    // A global stand-in for the BGA clienttranslate() helper (pass-through here).
    function clienttranslate($message)
    {
        return $message;
    }

    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\Table;
    use Bga\Games\NovaRoma\ForumArea;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\States\ForumTurn;
    use Bga\Games\NovaRoma\States\ProduceAction;

    // Dependency order: GameState (stub, above) -> ForumArea -> PlayerBoard ->
    // FollowerCards -> Hippodrome -> Game -> ForumTurn / ActionStateBase ->
    // ProduceAction. (FollowerCards / Hippodrome are required so Game's `use`
    // aliases resolve, mirroring test_trade_action.php; the hire sub-action does
    // not touch them.)
    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumTurn.php';
    require __DIR__ . '/../modules/php/ActionStateBase.php';
    require __DIR__ . '/../modules/php/States/ProduceAction.php';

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

    function assert_throws(callable $fn, string $msg, array &$failures, int &$checks): void
    {
        $checks++;
        try {
            $fn();
            $failures[] = $msg . ' (no exception thrown)';
            echo "  FAIL: $msg (no exception thrown)\n";
        } catch (\Throwable $e) {
            // expected
        }
    }

    function make_game(): Game
    {
        Table::reset();
        $ref = new \ReflectionClass(Game::class);
        $game = $ref->newInstanceWithoutConstructor();
        $game->bga = new BgaStub();
        return $game;
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order. Slot 2 = produce (the column-2 action).
     *
     * @return array<int, string>
     */
    function canonicalForum(): array
    {
        return [
            0 => 'action-recruit',   1 => 'action-build',     2 => 'action-produce', 3 => 'action-sail',
            4 => 'action-race',      5 => 'action-petition',  6 => 'action-trade',   7 => 'action-upgrade',
        ];
    }

    /**
     * Set up a turn in which the active action can be the Produce action: a
     * Patrician at (col 2, row 0) — the column action is slot 2 (produce) and the
     * row action is slot 4 (race) — so the Produce action's power is 1 (one
     * Patrician in column 2, no Emperor). With $emperorInColumn the Emperor sits in
     * column 2 too (grid_x = 2, a different cell from the Patrician at (2,0)),
     * giving the Produce action power 2. The active action is set separately via
     * actPerformAction. $extraPatricianRows places further Patricians in column 2
     * (rows, 0-based) to raise the power (each +1), for the "grow past 3" test.
     *
     * @param array<int, int> $extraPatricianRows
     */
    function make_produce_turn(Game $g, bool $emperorInColumn = false, array $extraPatricianRows = []): void
    {
        Table::$forumAction = canonicalForum();
        if ($emperorInColumn) {
            // The Emperor in column 2 (a different cell from the Patrician at (2,0)):
            // grid_x = 2 makes emperorInLine(column 2) true, +1 power.
            Table::$emperorPlacement = [['round' => 1, 'grid_x' => 2, 'grid_y' => 3]];
        }
        $g->placePatrician(1, 2, 0);
        foreach ($extraPatricianRows as $row) {
            $g->placePatrician(1, 2, $row);
        }
        $g->setCurrentTurn([
            'player_id'            => 1,
            'patrician_col'        => 2,
            'patrician_row'        => 0,
            'col_action_id_str'    => 'action-produce',
            'col_action_status'    => Game::TURN_ACTION_PENDING,
            'row_action_id_str'    => 'action-race',
            'row_action_status'    => Game::TURN_ACTION_PENDING,
            'active_action_id_str' => null,
            'achievement_claimed'  => 0,
            'produce_power_used'   => 0,
        ]);
    }

    /** Find a recorded notify->all by id (last one wins), or null. */
    function find_notify(Game $g, string $id): ?array
    {
        $found = null;
        foreach ($g->bga->notify->all as $n) {
            if ($n[0] === $id) {
                $found = $n;
            }
        }
        return $found;
    }

    echo "== Produce action hire sub-action tests ==\n";

    // -----------------------------------------------------------------------
    // 1. getArgs carries the shared action args + the hire button gates
    //    (powerRemaining / wheat / artisans).
    // -----------------------------------------------------------------------
    echo "\n[1] ProduceAction::getArgs carries the button gates\n";

    // Power 1 (one Patrician in column 2, no Emperor), 2 Wheat, 1 Artisan.
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 1]];
    make_produce_turn($g);
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    $args = (new ProduceAction($g))->getArgs();
    assert_true($args['actionId'] === 'action-produce', 'getArgs carries the active action id', $failures, $checks);
    assert_true($args['playerId'] === 1, 'getArgs carries the acting player', $failures, $checks);
    assert_true($args['power'] === 1, 'getArgs carries the Produce power (1: one Patrician in column 2, no Emperor)', $failures, $checks);
    assert_true($args['powerRemaining'] === 1, 'getArgs: all power is remaining before any hire (power 1 -> 1)', $failures, $checks);
    assert_true($args['wheat'] === 2, 'getArgs carries the acting player Wheat (2)', $failures, $checks);
    assert_true($args['artisans'] === 1, 'getArgs carries the Available Artisan Area count (1)', $failures, $checks);
    assert_true($args['subactionTaken'] === false, 'getArgs: no sub-action taken yet', $failures, $checks);

    // Power 2 (Emperor in column 2 too): powerRemaining is 2 before any hire.
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 3, 'artisans' => 0]];
    make_produce_turn($g, true);
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    $args = (new ProduceAction($g))->getArgs();
    assert_true($args['power'] === 2, 'getArgs carries the Produce power (2: Patrician + Emperor in column 2)', $failures, $checks);
    assert_true($args['powerRemaining'] === 2, 'getArgs: all power is remaining before any hire (power 2 -> 2)', $failures, $checks);
    assert_true($args['wheat'] === 3, 'getArgs carries the acting player Wheat (3)', $failures, $checks);
    assert_true($args['artisans'] === 0, 'getArgs carries the Available Artisan Area count (0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. actHireArtisan (power 1): hire 1 Artisan, spend 1 Wheat, consume 1
    //    power, emit resourcesChanged + produceChanged, mark the sub-action
    //    taken.
    // -----------------------------------------------------------------------
    echo "\n[2] actHireArtisan hires one Artisan (spends 1 Wheat, 1 power)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 1]];
    make_produce_turn($g);
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    (new ProduceAction($g))->actHireArtisan(1);

    // The 1 Wheat is spent (2 -> 1) and the Available Artisan Area grows (1 -> 2).
    assert_true($g->getGood(1, 'wheat') === 1, 'actHireArtisan spends 1 Wheat (2 -> 1)', $failures, $checks);
    assert_true($g->getArtisans(1) === 2, 'actHireArtisan adds 1 Artisan to the Available Area (1 -> 2)', $failures, $checks);
    // One power is spent (produce_power_used = 1; powerRemaining 0 at power 1).
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 1, 'actHireArtisan spends one power (produce_power_used = 1)', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 0, 'powerRemaining is 0 after spending the only power-1 power', $failures, $checks);
    // A (non-forfeit) sub-action has been taken (flips the Forfeit / End-Action gate).
    assert_true($g->hasActionSubActionTaken(), 'actHireArtisan marks a sub-action taken', $failures, $checks);

    // The "resourcesChanged" notification: the fresh board row + the log keys
    // (player_id + player_name, the message names the player), carrying the spent
    // Wheat and the new Artisan.
    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null, 'actHireArtisan emits resourcesChanged (board redraw)', $failures, $checks);
    $rc = $resourcesChanged[1];
    assert_true((int) ($rc['player_id'] ?? 0) === 1, 'resourcesChanged carries the acting player id (log key)', $failures, $checks);
    assert_true(($rc['player_name'] ?? '') === 'Player 1', 'resourcesChanged carries the player name (log key)', $failures, $checks);
    assert_true((int) ($rc['wheat'] ?? -1) === 1, 'resourcesChanged carries the spent Wheat (1)', $failures, $checks);
    assert_true((int) ($rc['artisans'] ?? -1) === 2, 'resourcesChanged carries the new Artisan count (2)', $failures, $checks);

    // The "produceChanged" notification: the fresh button gates.
    $produceChanged = find_notify($g, 'produceChanged');
    assert_true($produceChanged !== null, 'actHireArtisan emits produceChanged (button re-render)', $failures, $checks);
    $pc = $produceChanged[1];
    assert_true((int) ($pc['playerId'] ?? 0) === 1, 'produceChanged carries the acting player id', $failures, $checks);
    assert_true((int) ($pc['power'] ?? -1) === 1, 'produceChanged carries the power (1)', $failures, $checks);
    assert_true((int) ($pc['powerRemaining'] ?? -1) === 0, 'produceChanged re-checks powerRemaining (0 after the power-1 hire)', $failures, $checks);
    assert_true((int) ($pc['wheat'] ?? -1) === 1, 'produceChanged carries the Wheat (1)', $failures, $checks);
    assert_true((int) ($pc['artisans'] ?? -1) === 2, 'produceChanged carries the new Artisan count (2)', $failures, $checks);
    assert_true(($pc['subactionTaken'] ?? false) === true, 'produceChanged carries subactionTaken = true after the hire', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. The power budget: power 2 -> two hires; the third throws (no power
    //    left). Each hire spends 1 Wheat + 1 power.
    // -----------------------------------------------------------------------
    echo "\n[3] the power budget limits the number of hires (power 2 -> two hires)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 3, 'artisans' => 0]];
    make_produce_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getGood(1, 'wheat') === 2, 'first hire spends 1 Wheat (3 -> 2)', $failures, $checks);
    assert_true($g->getArtisans(1) === 1, 'first hire adds 1 Artisan (0 -> 1)', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 1, 'after the first of two powers, 1 remains', $failures, $checks);

    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getGood(1, 'wheat') === 1, 'second hire spends 1 Wheat (2 -> 1)', $failures, $checks);
    assert_true($g->getArtisans(1) === 2, 'second hire adds 1 Artisan (1 -> 2)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 2, 'two powers are spent (produce_power_used = 2)', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 0, 'both powers are spent (powerRemaining = 0)', $failures, $checks);

    // A third hire throws: no power left (the Wheat is still available, so this
    // is the power guard, not the Wheat guard).
    assert_throws(
        static fn () => (new ProduceAction($g))->actHireArtisan(1),
        'a third hire throws when no power remains',
        $failures, $checks
    );
    // The rejected hire spent nothing (no Artisan, no further Wheat, no power).
    assert_true($g->getArtisans(1) === 2, 'a rejected (no-power) hire adds no Artisan', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 1, 'a rejected (no-power) hire spends no Wheat', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 2, 'a rejected (no-power) hire spends no power', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. The Wheat cost: a hire with no Wheat throws before spending anything
    //    (no Artisan added, no power spent).
    // -----------------------------------------------------------------------
    echo "\n[4] the hire needs 1 Wheat (a hire with no Wheat throws, changes nothing)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 0, 'artisans' => 0]];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    assert_throws(
        static fn () => (new ProduceAction($g))->actHireArtisan(1),
        'a hire with no Wheat throws',
        $failures, $checks
    );
    assert_true($g->getArtisans(1) === 0, 'a rejected (no-Wheat) hire adds no Artisan', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 0, 'a rejected (no-Wheat) hire spends no power', $failures, $checks);
    assert_true(find_notify($g, 'resourcesChanged') === null, 'a rejected (no-Wheat) hire emits no resourcesChanged', $failures, $checks);
    assert_true(find_notify($g, 'produceChanged') === null, 'a rejected (no-Wheat) hire emits no produceChanged', $failures, $checks);

    // With exactly 1 Wheat the hire succeeds (the boundary).
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 1, 'artisans' => 0]];
    make_produce_turn($g);
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getGood(1, 'wheat') === 0, 'a hire with exactly 1 Wheat spends it (1 -> 0)', $failures, $checks);
    assert_true($g->getArtisans(1) === 1, 'a hire with exactly 1 Wheat adds the Artisan (0 -> 1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. The guard: actHireArtisan throws when the active action is not the
    //    Produce action.
    // -----------------------------------------------------------------------
    echo "\n[5] the hire is guarded (requireProduceActive)\n";

    // A turn whose active action is the Trade action (not Produce): the hire
    // throws and changes nothing.
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 0]];
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 2); // column action slot 0 (recruit), row action slot 6 (trade)
    $g->setCurrentTurn([
        'player_id'            => 1,
        'patrician_col'        => 0,
        'patrician_row'        => 2,
        'col_action_id_str'    => 'action-recruit',
        'col_action_status'    => Game::TURN_ACTION_PENDING,
        'row_action_id_str'    => 'action-trade',
        'row_action_status'    => Game::TURN_ACTION_PENDING,
        'active_action_id_str' => 'action-trade',
        'action_subaction_taken' => 0,
        'produce_power_used'   => 0,
    ]);
    assert_throws(
        static fn () => (new ProduceAction($g))->actHireArtisan(1),
        'the hire throws when the active action is not Produce',
        $failures, $checks
    );
    assert_true($g->getArtisans(1) === 0, 'a guarded-out hire adds no Artisan', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 2, 'a guarded-out hire spends no Wheat', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. The Available Artisan Area is unclamped in play (rulebook p.13: "any
    //    number of Artisans during the round"): a hire can grow the count past 3.
    // -----------------------------------------------------------------------
    echo "\n[6] the Available Artisan Area grows past 3 (unclamped in play)\n";

    // Power 3 (three Patricians in column 2), starting with 1 Artisan: three
    // hires grow the count 1 -> 2 -> 3 -> 4 (past the old cap of 3).
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 3, 'artisans' => 1]];
    make_produce_turn($g, false, [1, 2]); // Patricians at (2,0),(2,1),(2,2) -> power 3
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    assert_true((new ProduceAction($g))->getArgs()['power'] === 3, 'three Patricians in column 2 give power 3', $failures, $checks);

    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getArtisans(1) === 2, 'first hire: 1 -> 2', $failures, $checks);
    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getArtisans(1) === 3, 'second hire: 2 -> 3 (at the old cap)', $failures, $checks);
    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getArtisans(1) === 4, 'third hire: 3 -> 4 (grows PAST the old cap of 3, unclamped in play)', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 0, 'all three powers are spent (powerRemaining = 0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. The Forfeit / End-Action gate (inherited from ActionStateBase):
    //    Forfeit closes after a hire; End Action opens only after a hire.
    // -----------------------------------------------------------------------
    echo "\n[7] the Forfeit / End-Action gate flips on the first hire\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 0]];
    make_produce_turn($g);
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    // Before a hire: End Action (actFinish) throws; Forfeit (actForfeit) succeeds.
    assert_throws(
        static fn () => (new ProduceAction($g))->actFinish(1),
        'End Action throws before any sub-action (no sub-action taken yet)',
        $failures, $checks
    );

    (new ProduceAction($g))->actHireArtisan(1);

    // After a hire: Forfeit (actForfeit) throws (you may not forfeit after
    // acting); End Action (actFinish) now succeeds (returns to ForumTurn).
    assert_throws(
        static fn () => (new ProduceAction($g))->actForfeit(1),
        'Forfeit throws after a sub-action (you may not forfeit once you have acted)',
        $failures, $checks
    );
    $next = (new ProduceAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'End Action (actFinish) returns to ForumTurn after a hire', $failures, $checks);
    // Finishing marks the action performed and clears the active action.
    assert_true($g->getActiveAction() === null, 'End Action clears the active action', $failures, $checks);
    assert_true(($g->getCurrentTurn()['col_action_status'] ?? null) === Game::TURN_ACTION_PERFORMED, 'End Action marks the Produce (column) action performed', $failures, $checks);

    // -----------------------------------------------------------------------
    // 8. The per-turn produce_power_used flag: a fresh turn resets it (so a new
    //    turn re-opens the budget); it lives in the current turn (a mid-action
    //    refresh keeps the count).
    // -----------------------------------------------------------------------
    echo "\n[8] the produce_power_used flag resets per turn and survives a refresh\n";

    // A spent power (produce_power_used = 1) at power 1.
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 0]];
    make_produce_turn($g); // power 1, produce_power_used = 0
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actHireArtisan(1); // spend the only power
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 1, 'the power is spent (produce_power_used = 1)', $failures, $checks);

    // A fresh turn (newTurn, via make_produce_turn on a FRESH game — a new turn is
    // a new forum, so the Patrician is re-placed) resets produce_power_used to 0,
    // re-opening the budget.
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 0]];
    make_produce_turn($g);
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 0, 'a fresh turn resets produce_power_used to 0', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 1, 'a fresh turn re-opens the budget (powerRemaining = 1)', $failures, $checks);

    // A mid-action refresh (re-reading the turn) keeps the spent count: the flag
    // lives in the current turn, so re-entering the sub-state after spending one
    // power still sees powerRemaining = 1 (of 2).
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'artisans' => 0]];
    make_produce_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actHireArtisan(1); // spend 1 of 2
    // Re-instantiate the sub-state (a page refresh re-runs getArgs from the turn).
    $args = (new ProduceAction($g))->getArgs();
    assert_true((int) ($args['powerRemaining'] ?? -1) === 1, 'a mid-action refresh keeps the spent count (powerRemaining = 1 of 2)', $failures, $checks);
    assert_true((int) ($args['artisans'] ?? -1) === 1, 'a mid-action refresh keeps the hired Artisan (artisans = 1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // Summary
    // -----------------------------------------------------------------------
    $failed = count($failures);
    echo "\n== Summary: $checks checks, $failed failure(s) ==\n";
    if ($failed > 0) {
        foreach ($failures as $f) {
            echo "  - $f\n";
        }
        exit(1);
    }
    echo "ALL TESTS PASSED\n";
}
