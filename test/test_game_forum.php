<?php
/**
 * Standalone test for the Nova Roma Forum/turn helpers added to Game.php for
 * the orchestration skeleton (docs/game-states.md §1-2):
 *
 *   - round / phase / first-player globals: getRound/setRound, getPhase/setPhase,
 *     getFirstPlayer
 *   - the in-progress turn (current_turn global): getCurrentTurn/setCurrentTurn/
 *     clearCurrentTurn, markActionPerformed, forfeitAction (+addCoins),
 *     claimAchievement
 *   - the forum_placement table helpers: playerCount, isCellOccupied,
 *     placePatrician, countPatriciansThisRound, getActionIdForSlot,
 *     resetForumPlacements
 *
 * Run from the project root:  php test_game_forum.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table (plus an in-memory forum_placement /
 * forum_action / player store) so the class can be declared, then load the real
 * Game (and its real ForumArea dependency) and call the helpers via reflection
 * with newInstanceWithoutConstructor() (bypassing the framework constructor and
 * any real database access).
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

    // Minimal stub so `class Game extends \Bga\GameFramework\Table` resolves at
    // declaration time, plus an in-memory mini-DB for the forum_placement /
    // forum_action / player tables the new helpers read/write. The constructor
    // is never called (newInstanceWithoutConstructor).
    class Table
    {
        public $bga = null;

        /** @var string[] recorded static::DbQuery calls (for assertions) */
        public static array $queries = [];
        /** @var array<int, array<string,int>> in-memory forum_placement rows */
        public static array $forumPlacement = [];
        /** @var array<int, string> in-memory forum_action map: slot_id => action id */
        public static array $forumAction = [];
        /** @var array<int, array<string,int>> in-memory emperor_placement rows */
        public static array $emperorPlacement = [];
        /** @var int row count for the `player` table (playerCount) */
        public static int $playerCount = 4;
        /** @var array<int, array<string,int>> in-memory `player` resources,
         *  keyed by player_id then by resource suffix (e.g. "patricians"). Empty
         *  by default, so a resource read returns 0 (the pre-existing behaviour);
         *  a test sets it before exercising a get/add/set helper. */
        public static array $playerResources = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$forumPlacement = [];
            self::$forumAction = [];
            self::$emperorPlacement = [];
            self::$playerCount = 4;
            self::$playerResources = [];
        }

        // ---------------------------------------------------------------------
        // static::DbQuery — record the call and apply INSERT/DELETE to the
        // in-memory forum_placement store (UPDATE player is recorded only).
        // ---------------------------------------------------------------------
        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;

            if (preg_match('/INSERT INTO `forum_placement`/i', $sql)) {
                if (preg_match('/VALUES\s*\(\s*(\d+),\s*(\d+),\s*(\d+),\s*(\d+),\s*(\d+),\s*(\d+)\s*\)/i', $sql, $m)) {
                    self::$forumPlacement[] = [
                        'round'        => (int)$m[1],
                        'player_id'    => (int)$m[2],
                        'col'          => (int)$m[3],
                        'row'          => (int)$m[4],
                        'kind'         => (int)$m[5],
                        'placed_order' => (int)$m[6],
                    ];
                }
                return;
            }

            if (preg_match('/DELETE FROM `forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                self::$forumPlacement = array_values(
                    array_filter(
                        self::$forumPlacement,
                        static fn ($r) => $r['round'] !== $round
                    )
                );
                return;
            }
            // UPDATE `player` SET `player_<resource>` = N WHERE `player_id` = M
            // (addCoins / addPatricians / setXxx). Apply it to the in-memory
            // resource store so a following resource read (getPlayerResource)
            // sees the new value. Queries that match no case are recorded only.
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
            }
        }

        // ---------------------------------------------------------------------
        // getCollectionFromDb — answer the read queries from the in-memory store.
        // ---------------------------------------------------------------------
        public function getCollectionFromDb($sql)
        {
            $sql = (string)$sql;

            // A raw player resource read (getPlayerResource):
            // SELECT `player_<resource>` AS `value` FROM `player` WHERE
            // `player_id` = N. Checked BEFORE the generic `FROM `player`` match
            // below (which answers playerCount's COUNT(*)). Returns the stored
            // value, or 0 when the player/resource is unset.
            if (preg_match('/SELECT\s+`player_(\w+)`\s+AS\s+`value`\s+FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $playerId = (int) $m[2];
                return [['value' => self::$playerResources[$playerId][$resource] ?? 0]];
            }

            // playerCount: SELECT COUNT(*) AS n FROM `player`
            if (preg_match('/FROM\s+`player`/i', $sql)) {
                return [['n' => self::$playerCount]];
            }

            // COUNT(*) AS n FROM `forum_placement` — countPatriciansThisRound
            // (every Patrician this round) OR patricianCountInLine (one player's
            // Patricians in a single column/row). Apply the player_id / col / row
            // filters only when the query carries them (countPatriciansThisRound
            // carries none, so it counts every Patrician in the round).
            if (preg_match('/COUNT\(\*\)\s+AS\s+n\s+FROM\s+`forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $col = self::intOrNullFrom($sql, '`col`\s*=\s*(\d+)');
                $row = self::intOrNullFrom($sql, '`row`\s*=\s*(\d+)');
                $n = 0;
                foreach (self::$forumPlacement as $r) {
                    if ($r['round'] !== $round || $r['kind'] !== 1) {
                        continue;
                    }
                    if ($player !== null && $r['player_id'] !== $player) {
                        continue;
                    }
                    if ($col !== null && $r['col'] !== $col) {
                        continue;
                    }
                    if ($row !== null && $r['row'] !== $row) {
                        continue;
                    }
                    $n++;
                }
                return [['n' => $n]];
            }

            // getForumPlacements: SELECT `player_id`, `col`, `row`, `kind`,
            // `placed_order` FROM `forum_placement` WHERE round = N ORDER BY
            // placed_order. Return the full placement rows (ALL kinds) for the
            // round, ordered by placed_order (the query's ORDER BY). Matched BEFORE
            // the isCellOccupied catch-all below (which answers any `FROM
            // forum_placement` query with a single id).
            if (preg_match('/SELECT\s+`player_id`\s*,\s*`col`\s*,\s*`row`\s*,\s*`kind`\s*,\s*`placed_order`\s+FROM\s+`forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $rows = [];
                foreach (self::$forumPlacement as $r) {
                    if ($r['round'] !== $round) {
                        continue;
                    }
                    $rows[] = [
                        'player_id'    => $r['player_id'],
                        'col'          => $r['col'],
                        'row'          => $r['row'],
                        'kind'         => $r['kind'],
                        'placed_order' => $r['placed_order'],
                    ];
                }
                usort($rows, static fn ($a, $b) => $a['placed_order'] <=> $b['placed_order']);
                return $rows;
            }

            // isCellOccupied: SELECT `id` FROM `forum_placement` WHERE round=X col=Y row=Z
            if (preg_match('/FROM\s+`forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $col = self::intFrom($sql, '`col`\s*=\s*(\d+)');
                $row = self::intFrom($sql, '`row`\s*=\s*(\d+)');
                foreach (self::$forumPlacement as $r) {
                    if ($r['round'] === $round && $r['col'] === $col && $r['row'] === $row) {
                        return [['id' => 1]];
                    }
                }
                return [];
            }

            // Emperor queries: isCellOccupied (grid_x AND grid_y both present)
            // OR emperorInLine (only grid_x OR only grid_y present). Filter on
            // whichever cell the query carries; absent cells are left unfiltered.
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

            // forum_action: getActionIdForSlot (slot_id -> action_id_str) OR
            // getSlotForAction (action_id_str -> slot_id). Dispatch on which
            // filter the query carries.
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

            return [];
        }

        /** Extract the first integer captured by $pattern from $sql (0 if none). */
        private static function intFrom(string $sql, string $pattern): int
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (int)$m[1];
            }
            return 0;
        }

        /** Extract the first integer captured by $pattern from $sql, or null if
         *  the pattern is absent (so an optional filter can be skipped). */
        private static function intOrNullFrom(string $sql, string $pattern): ?int
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (int)$m[1];
            }
            return null;
        }

        /** Extract the first string captured by $pattern from $sql, or null if
         *  the pattern is absent. */
        private static function stringFrom(string $sql, string $pattern): ?string
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (string)$m[1];
            }
            return null;
        }
    }
}

namespace {
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\ForumArea;
    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\Table;

    require __DIR__ . '/../modules/php/ForumArea.php';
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

    /** Build a Game with a fresh in-memory bga/globals and (optionally) DB state. */
    function make_game(): Game
    {
        Table::reset();
        $ref = new ReflectionClass(Game::class);
        $game = $ref->newInstanceWithoutConstructor();
        $game->bga = new BgaStub();
        return $game;
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order. Used by the action/power tests so the
     * slot -> action -> line mapping is known and stable.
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
     * Build a Game with a fresh in-memory store AND the canonical Forum layout
     * installed, so the action/power tests can resolve slots to actions.
     */
    function make_power_game(): Game
    {
        $game = make_game();
        Table::$forumAction = canonicalForum();
        return $game;
    }

    echo "== Game Forum/turn helper tests ==\n";

    // -----------------------------------------------------------------------
    // 1. Round / phase / first-player globals (thin wrappers over globals).
    // -----------------------------------------------------------------------
    echo "\n[1] round / phase / first-player globals\n";

    $g = make_game();
    assert_true($g->getRound() === 1, 'getRound defaults to 1', $failures, $checks);
    $g->setRound(3);
    assert_true($g->getRound() === 3, 'setRound/getRound round-trip', $failures, $checks);

    assert_true($g->getPhase() === Game::PHASE_EMPEROR, 'getPhase defaults to emperor', $failures, $checks);
    $g->setPhase(Game::PHASE_FORUM);
    assert_true($g->getPhase() === 'forum', 'setPhase/getPhase round-trip', $failures, $checks);
    $g->setPhase(Game::PHASE_CLEANUP);
    assert_true($g->getPhase() === 'cleanup', 'phase cleanup round-trip', $failures, $checks);

    assert_true($g->getFirstPlayer() === 0, 'getFirstPlayer defaults to 0', $failures, $checks);
    $g->bga->globals->set('first_player', 7);
    assert_true($g->getFirstPlayer() === 7, 'getFirstPlayer reads the first_player global', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. In-progress turn (current_turn global) helpers.
    // -----------------------------------------------------------------------
    echo "\n[2] current_turn helpers\n";

    $g = make_game();
    assert_true($g->getCurrentTurn() === [], 'getCurrentTurn defaults to empty array', $failures, $checks);

    $turn = [
        'player_id'           => 1,
        'patrician_col'       => null,
        'patrician_row'       => null,
        'col_action_id_str'   => 'action-trade',
        'col_action_status'   => Game::TURN_ACTION_PENDING,
        'row_action_id_str'   => 'action-sail',
        'row_action_status'   => Game::TURN_ACTION_PENDING,
        'achievement_claimed' => 0,
    ];
    $g->setCurrentTurn($turn);
    $rt = $g->getCurrentTurn();
    assert_true($rt === $turn, 'setCurrentTurn/getCurrentTurn round-trip', $failures, $checks);

    // markActionPerformed: matches the column action, then the row action; an
    // unknown id is a no-op.
    $g->markActionPerformed('action-trade');
    assert_true($g->getCurrentTurn()['col_action_status'] === Game::TURN_ACTION_PERFORMED, 'markActionPerformed sets column action performed', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PENDING, 'row action stays pending after marking column', $failures, $checks);
    $g->markActionPerformed('action-sail');
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PERFORMED, 'markActionPerformed sets row action performed', $failures, $checks);
    $before = $g->getCurrentTurn();
    $g->markActionPerformed('action-recruit'); // not one of the two unlocked
    assert_true($g->getCurrentTurn() === $before, 'markActionPerformed ignores an unrelated action id', $failures, $checks);

    // claimAchievement: sets the flag.
    $g->claimAchievement(1, 'mosaic-a');
    assert_true($g->getCurrentTurn()['achievement_claimed'] === 1, 'claimAchievement sets the flag', $failures, $checks);

    // forfeitAction: marks the action forfeited AND adds a coin (a DbQuery).
    $g = make_game();
    $g->setCurrentTurn($turn);
    Table::reset(); // clear the query log so we only see forfeitAction's addCoins
    $g->forfeitAction(1, 'action-sail');
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_FORFEITED, 'forfeitAction marks row action forfeited', $failures, $checks);
    $coinQueries = array_filter(
        Table::$queries,
        static fn ($q) => stripos($q, 'UPDATE `player`') !== false && stripos($q, 'player_coins') !== false
    );
    assert_true(count($coinQueries) === 1, 'forfeitAction adds a coin (one UPDATE player_coins query)', $failures, $checks);

    // clearCurrentTurn: empties the turn.
    $g->clearCurrentTurn();
    assert_true($g->getCurrentTurn() === [], 'clearCurrentTurn empties the turn', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. forum_placement table helpers (in-memory store).
    // -----------------------------------------------------------------------
    echo "\n[3] forum_placement helpers\n";

    $g = make_game();
    assert_true($g->playerCount() === 4, 'playerCount reads the player table', $failures, $checks);
    Table::$playerCount = 2;
    assert_true($g->playerCount() === 2, 'playerCount reflects the player count', $failures, $checks);

    // isTwoPlayerGame is true only for exactly two players (the Legionnaire
    // variant); it is what setupNewGame uses to grant 2 Legionnaires a player.
    Table::$playerCount = 4;
    assert_true($g->isTwoPlayerGame() === false, 'isTwoPlayerGame is false for 4 players', $failures, $checks);
    Table::$playerCount = 3;
    assert_true($g->isTwoPlayerGame() === false, 'isTwoPlayerGame is false for 3 players', $failures, $checks);
    Table::$playerCount = 2;
    assert_true($g->isTwoPlayerGame() === true, 'isTwoPlayerGame is true for 2 players', $failures, $checks);
    Table::$playerCount = 4;

    assert_true($g->isCellOccupied(1, 0, 0) === false, 'empty cell is not occupied', $failures, $checks);
    assert_true($g->countPatriciansThisRound(1) === 0, 'no Patricians placed initially', $failures, $checks);

    // Place a Patrician at (0, 0) for player 1, round 1.
    $g->placePatrician(1, 0, 0);
    assert_true($g->isCellOccupied(1, 0, 0) === true, 'cell is occupied after placement', $failures, $checks);
    assert_true($g->isCellOccupied(1, 1, 1) === false, 'an untouched cell stays unoccupied', $failures, $checks);
    assert_true($g->countPatriciansThisRound(1) === 1, 'Patrician count is 1 after one placement', $failures, $checks);

    // Occupancy is per-round: the same cell is free in another round.
    assert_true($g->isCellOccupied(2, 0, 0) === false, 'occupancy is scoped to the round', $failures, $checks);

    // A second placement increments the count and records placed_order.
    $g->placePatrician(2, 1, 2);
    assert_true($g->countPatriciansThisRound(1) === 2, 'Patrician count is 2 after two placements', $failures, $checks);
    $rows = array_values(array_filter(Table::$forumPlacement, static fn ($r) => $r['round'] === 1));
    $orders = array_map(static fn ($r) => $r['placed_order'], $rows);
    sort($orders);
    assert_true($orders === [1, 2], 'placed_order is 1..N among patricians this round', $failures, $checks);

    // Out-of-range and duplicate placements throw.
    assert_throws(static fn () => $g->placePatrician(1, 4, 0), 'out-of-range column throws', $failures, $checks);
    assert_throws(static fn () => $g->placePatrician(1, 0, 4), 'out-of-range row throws', $failures, $checks);
    assert_throws(static fn () => $g->placePatrician(3, 0, 0), 'duplicate cell throws', $failures, $checks);
    // (The throws do not mutate the store, so the count is still 2.)
    assert_true($g->countPatriciansThisRound(1) === 2, 'count unchanged after rejected placements', $failures, $checks);

    // The Emperor occupies a cell of the same 4x4 grid this round: it counts as
    // occupied, and a Patrician may not be placed on top of it. Use a cell that
    // is free of Patricians (the placed ones are at (0,0) and (1,2)).
    Table::$emperorPlacement = [
        ['round' => 1, 'grid_x' => 2, 'grid_y' => 2],
    ];
    assert_true($g->isCellOccupied(1, 2, 2) === true, 'the Emperor cell is occupied', $failures, $checks);
    assert_true($g->isCellOccupied(1, 0, 0) === true, 'a Patrician cell is still occupied (forum_placement checked first)', $failures, $checks);
    assert_true($g->isCellOccupied(1, 3, 3) === false, 'a cell without the Emperor or a Patrician stays unoccupied', $failures, $checks);
    assert_true($g->isCellOccupied(2, 2, 2) === false, 'Emperor occupancy is scoped to the round', $failures, $checks);
    assert_throws(static fn () => $g->placePatrician(1, 2, 2), 'placePatrician rejects the Emperor cell', $failures, $checks);
    Table::$emperorPlacement = [];
    assert_true($g->isCellOccupied(1, 2, 2) === false, 'a cell is free once the Emperor is gone', $failures, $checks);

    // getActionIdForSlot: reads the forum_action map (slot => action id).
    Table::$forumAction = [0 => 'action-recruit', 4 => 'action-race'];
    assert_true($g->getActionIdForSlot(0) === 'action-recruit', 'getActionIdForSlot returns the slot action', $failures, $checks);
    assert_true($g->getActionIdForSlot(4) === 'action-race', 'getActionIdForSlot maps slot 4 (row action)', $failures, $checks);
    assert_true($g->getActionIdForSlot(5) === null, 'getActionIdForSlot is null for an unfilled slot', $failures, $checks);

    // resetForumPlacements: clears the current round's placements only.
    $g->setRound(1);
    $g->resetForumPlacements();
    assert_true($g->isCellOccupied(1, 0, 0) === false, 'resetForumPlacements clears the round', $failures, $checks);
    assert_true($g->countPatriciansThisRound(1) === 0, 'Patrician count is 0 after reset', $failures, $checks);
    // Placements in a different round are untouched.
    $g->setRound(2);
    $g->placePatrician(1, 0, 0);
    $g->resetForumPlacements();
    assert_true($g->isCellOccupied(2, 0, 0) === false, 'resetForumPlacements only clears the current round', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. The two actions a Patrician unlocks (actionsForPatrician).
    // -----------------------------------------------------------------------
    echo "\n[4] actionsForPatrician — the two actions a Patrician unlocks\n";

    $g = make_power_game();

    // A Patrician at (col, row) unlocks the column action (slot col, the top
    // row) and the row action (slot 4 + row, the right column).
    $actions = $g->actionsForPatrician(0, 2);
    assert_true($actions['colActionId'] === 'action-recruit', 'column action = slot 0 (top of column 0)', $failures, $checks);
    assert_true($actions['rowActionId'] === 'action-trade', 'row action = slot 4 + 2 = slot 6 (right of row 2)', $failures, $checks);

    $actions = $g->actionsForPatrician(3, 3);
    assert_true($actions['colActionId'] === 'action-sail', 'column action = slot 3 (top of column 3)', $failures, $checks);
    assert_true($actions['rowActionId'] === 'action-upgrade', 'row action = slot 4 + 3 = slot 7 (right of row 3)', $failures, $checks);

    // The result is deterministic and reads only the forum_action layout (the
    // placement store is irrelevant here), and each slot maps to its own action.
    $actions = $g->actionsForPatrician(1, 0);
    assert_true($actions['colActionId'] === 'action-build' && $actions['rowActionId'] === 'action-race', 'each slot maps to its own action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. getSlotForAction — the inverse of getActionIdForSlot.
    // -----------------------------------------------------------------------
    echo "\n[5] getSlotForAction — the inverse of getActionIdForSlot\n";

    $g = make_power_game();
    assert_true($g->getSlotForAction('action-recruit') === 0, 'getSlotForAction maps recruit -> slot 0', $failures, $checks);
    assert_true($g->getSlotForAction('action-sail') === 3, 'getSlotForAction maps sail -> slot 3 (last column action)', $failures, $checks);
    assert_true($g->getSlotForAction('action-race') === 4, 'getSlotForAction maps race -> slot 4 (first row action)', $failures, $checks);
    assert_true($g->getSlotForAction('action-upgrade') === 7, 'getSlotForAction maps upgrade -> slot 7 (last row action)', $failures, $checks);
    assert_true($g->getSlotForAction('action-nonexistent') === null, 'getSlotForAction is null for an unknown action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. actionPower — the power of an action (rulebook p.7 / docs §5).
    //    The user's five worked examples plus edge cases: the cap at 3, line
    //    selection, exclusion of Legionnaires and other players' Patricians, the
    //    Emperor-in-a-line bonus, and the unknown-action error.
    // -----------------------------------------------------------------------
    echo "\n[6] actionPower — power of an action for a player\n";

    // Example 1: a Patrician in column 0, no other Patrician in column 0, no
    // Emperor in column 0 -> power 1. The column action is slot 0 (recruit).
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    assert_true($g->actionPower(1, 'action-recruit') === 1, 'col 0: 1 Patrician, no Emperor -> power 1', $failures, $checks);

    // Example 2: a Patrician in column 0, the Emperor in column 0 -> power 2
    // (the Patrician at (0,0) and the Emperor at (0,1) are distinct cells).
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 0, 'grid_y' => 1]];
    assert_true($g->actionPower(1, 'action-recruit') === 2, 'col 0: 1 Patrician + Emperor in column -> power 2', $failures, $checks);

    // Example 3: a Patrician in column 0, no Emperor, a second Patrician in
    // column 0 -> power 2.
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    $g->placePatrician(1, 0, 1);
    assert_true($g->actionPower(1, 'action-recruit') === 2, 'col 0: 2 Patricians, no Emperor -> power 2', $failures, $checks);

    // Example 4: a Patrician in column 0, the Emperor in column 0, and a second
    // Patrician in column 0 -> power 3.
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    $g->placePatrician(1, 0, 2);
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 0, 'grid_y' => 1]];
    assert_true($g->actionPower(1, 'action-recruit') === 3, 'col 0: 2 Patricians + Emperor -> power 3', $failures, $checks);

    // Example 5: a Patrician in the last row (row 3), the Emperor in row 3, and
    // two more Patricians in row 3 -> 4, capped to power 3. The row action is
    // slot 4 + 3 = slot 7 (upgrade).
    $g = make_power_game();
    $g->placePatrician(1, 0, 3);
    $g->placePatrician(1, 1, 3);
    $g->placePatrician(1, 2, 3);
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 3, 'grid_y' => 3]];
    assert_true($g->actionPower(1, 'action-upgrade') === 3, 'row 3: 3 Patricians + Emperor -> power 3 (capped from 4)', $failures, $checks);

    // The cap is only at 3: without the Emperor the same full row is power 3,
    // not 4 (guards against a missing min()).
    $g = make_power_game();
    $g->placePatrician(1, 0, 3);
    $g->placePatrician(1, 1, 3);
    $g->placePatrician(1, 2, 3);
    assert_true($g->actionPower(1, 'action-upgrade') === 3, 'row 3: 3 Patricians, no Emperor -> power 3 (cap at 3)', $failures, $checks);

    // Line selection: a Patrician at (0,1) feeds its column action (slot 0) but
    // not the row action of row 0 (slot 4 = race) — the row action counts only
    // Patricians in row 0, of which there are none here.
    $g = make_power_game();
    $g->placePatrician(1, 0, 1);
    assert_true($g->actionPower(1, 'action-recruit') === 1, 'column action counts Patricians in the column', $failures, $checks);
    assert_true($g->actionPower(1, 'action-race') === 0, 'row action (row 0) ignores a Patrician in row 1', $failures, $checks);

    // Another player's Patricians do not count toward this player's power, but
    // do count toward their own.
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    $g->placePatrician(2, 0, 1);
    assert_true($g->actionPower(1, 'action-recruit') === 1, "player 1's power ignores player 2's Patrician", $failures, $checks);
    assert_true($g->actionPower(2, 'action-recruit') === 1, "player 2's power counts player 2's own Patrician", $failures, $checks);

    // Legionnaires (kind = 2) block a cell but give no power.
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    Table::$forumPlacement[] = ['round' => 1, 'player_id' => 2, 'col' => 0, 'row' => 1, 'kind' => 2, 'placed_order' => 1];
    assert_true($g->actionPower(1, 'action-recruit') === 1, 'a Legionnaire in the column does not add power', $failures, $checks);

    // The Emperor adds +1 only to the line it sits in: a Patrician AND the
    // Emperor in column 1 -> power 2; the same Emperor (row 0) does not add to a
    // row-1 action; an Emperor with no Patrician in its line still gives power 1.
    $g = make_power_game();
    $g->placePatrician(1, 1, 1);                                  // column 1, row 1
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 1, 'grid_y' => 0]]; // column 1, row 0
    assert_true($g->actionPower(1, 'action-build') === 2, 'Patrician + Emperor in column 1 -> power 2', $failures, $checks);
    assert_true($g->actionPower(1, 'action-petition') === 1, 'Emperor in row 0 does not add to the row-1 action (power 1)', $failures, $checks);
    assert_true($g->actionPower(1, 'action-race') === 1, 'Emperor alone in row 0 -> power 1 (no Patrician in row 0)', $failures, $checks);

    // No Emperor placed this round: no bonus.
    $g = make_power_game();
    $g->placePatrician(1, 0, 0);
    assert_true($g->actionPower(1, 'action-recruit') === 1, 'no Emperor this round -> no Emperor bonus', $failures, $checks);

    // An unknown action id (not on the Forum) throws.
    $g = make_power_game();
    assert_throws(static fn () => $g->actionPower(1, 'action-nonexistent'), 'unknown action id throws', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6b. actionPowerOrNull — the safe wrapper for rendering an optional power
    //     label (the "Trade (2)" action buttons / the action sub-state title).
    //     Returns the power for a valid action, null otherwise (so a caller never
    //     has to catch actionPower's exception).
    // -----------------------------------------------------------------------
    echo "\n[6b] actionPowerOrNull — power or null for rendering\n";

    // Null action id or player -> null (before placement the action ids are null).
    $g = make_power_game();
    assert_true($g->actionPowerOrNull(1, null) === null, 'null action id -> null power', $failures, $checks);
    assert_true($g->actionPowerOrNull(0, 'action-trade') === null, 'player 0 -> null power', $failures, $checks);
    assert_true($g->actionPowerOrNull(null, 'action-trade') === null, 'null player -> null power', $failures, $checks);

    // An unknown action id (not on the Forum) -> null (actionPower would throw).
    assert_true($g->actionPowerOrNull(1, 'action-nonexistent') === null, 'unknown action id -> null power (no throw)', $failures, $checks);

    // A valid action id returns the power, matching actionPower (1 Patrician in
    // column 0, no Emperor -> power 1; the column action is slot 0 = recruit).
    $g->placePatrician(1, 0, 0);
    assert_true($g->actionPowerOrNull(1, 'action-recruit') === 1, 'valid action -> its power (matches actionPower)', $failures, $checks);
    assert_true($g->actionPowerOrNull(1, 'action-recruit') === $g->actionPower(1, 'action-recruit'), 'actionPowerOrNull equals actionPower for a valid action', $failures, $checks);

    // A full column + the Emperor caps at 3 (same as actionPower).
    $g2 = make_power_game();
    $g2->placePatrician(1, 0, 0);
    $g2->placePatrician(1, 0, 1);
    $g2->placePatrician(1, 0, 2);
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 0, 'grid_y' => 1]];
    assert_true($g2->actionPowerOrNull(1, 'action-recruit') === 3, 'valid action -> capped power 3', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. placePatrician decrements the placing player's Patrician supply
    //    (the "available patricians" shown on the player board: 3 at setup,
    //    recalled to 3 in Cleanup each round). addPatricians / setPatricians
    //    floor at 0 and refresh with a positive delta.
    // -----------------------------------------------------------------------
    echo "\n[7] placePatrician decrements the player's Patrician supply\n";

    // Each placement spends one from the placing player's supply (3 -> 2 -> 1 -> 0).
    $g = make_game();
    Table::$playerResources = [1 => ['patricians' => 3]];
    assert_true($g->getPatricians(1) === 3, 'a player starts with 3 Patricians', $failures, $checks);
    $g->placePatrician(1, 0, 0);
    assert_true($g->getPatricians(1) === 2, 'placing a Patrician decrements the supply to 2', $failures, $checks);
    $g->placePatrician(1, 1, 1);
    assert_true($g->getPatricians(1) === 1, 'a second Patrician decrements the supply to 1', $failures, $checks);
    $g->placePatrician(1, 2, 2);
    assert_true($g->getPatricians(1) === 0, 'a third Patrician empties the supply', $failures, $checks);

    // Only the placing player's supply is touched; another player is unchanged.
    $g = make_game();
    Table::$playerResources = [1 => ['patricians' => 3], 2 => ['patricians' => 3]];
    $g->placePatrician(1, 0, 0);
    assert_true($g->getPatricians(1) === 2, 'the placing player is decremented', $failures, $checks);
    assert_true($g->getPatricians(2) === 3, 'another player is not decremented', $failures, $checks);

    // The supply is floored at 0 (setPatricians / addPatricians): a delta past
    // zero stays 0, and a positive delta refreshes it (Cleanup recalls the
    // Patricians back to 3).
    $g = make_game();
    Table::$playerResources = [1 => ['patricians' => 0]];
    $g->placePatrician(1, 0, 0);
    assert_true($g->getPatricians(1) === 0, 'the supply cannot go below 0', $failures, $checks);
    $g->addPatricians(1, 3);
    assert_true($g->getPatricians(1) === 3, 'addPatricians refreshes the supply (Cleanup recall)', $failures, $checks);
    assert_true($g->setPatricians(1, -5) === 0, 'setPatricians floors a negative value at 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 8. getForumPlacements — the persistent Forum layer (Patricians now; a
    //    Legionnaire later). This is the data guarantee behind the fix for the
    //    marker vanishing at turn end: the layer reads the forum_placement table,
    //    NOT the current_turn global, so a placed Patrician survives the turn
    //    ending (clearCurrentTurn, as actEndTurn does before NextPlayer) and is
    //    visible on every subsequent turn until the Cleanup phase clears the round.
    // -----------------------------------------------------------------------
    echo "\n[8] getForumPlacements — the persistent Forum layer\n";

    // Nothing placed yet -> an empty layer.
    $g = make_game();
    assert_true($g->getForumPlacements() === [], 'no placements -> an empty layer', $failures, $checks);

    // A single placed Patrician is returned with its full record and board coords
    // (from ForumArea::emperorGridPosition, the shared 4x4 grid).
    $g = make_game();
    $g->placePatrician(1, 2, 1);
    $placements = $g->getForumPlacements();
    assert_true(count($placements) === 1, 'one Patrician -> one placement', $failures, $checks);
    $p = $placements[0];
    assert_true($p['playerId'] === 1, 'the placement carries the placing player', $failures, $checks);
    assert_true($p['col'] === 2 && $p['row'] === 1, 'the placement carries its grid cell (2,1)', $failures, $checks);
    assert_true($p['kind'] === 1, 'a Patrician is kind 1', $failures, $checks);
    assert_true($p['placedOrder'] === 1, 'the first placement is order 1', $failures, $checks);
    $cell = ForumArea::emperorGridPosition(2, 1);
    assert_true($p['left'] === $cell['x'] && $p['top'] === $cell['y'], 'the placement carries its board coords (emperorGridPosition)', $failures, $checks);

    // THE REGRESSION: the layer is the persistent forum_placement table, NOT the
    // current_turn global. Place a Patrician (as a turn would), then clear the
    // turn (as actEndTurn does before handing off to NextPlayer) — the placement
    // must still be returned, so the front end can keep the marker on the Forum
    // for the next player's turn.
    $g = make_game();
    $g->placePatrician(1, 0, 0);
    $g->setCurrentTurn([
        'player_id'         => 1,
        'patrician_col'     => 0,
        'patrician_row'     => 0,
        'col_action_id_str' => 'action-recruit',
        'col_action_status' => Game::TURN_ACTION_PERFORMED,
        'row_action_id_str' => 'action-race',
        'row_action_status' => Game::TURN_ACTION_PERFORMED,
        'achievement_claimed' => 0,
    ]);
    assert_true(count($g->getForumPlacements()) === 1, 'the placement is visible while its turn is active', $failures, $checks);
    $g->clearCurrentTurn(); // actEndTurn clears the turn before NextPlayer.
    assert_true($g->getCurrentTurn() === [], 'the turn is cleared (actEndTurn)', $failures, $checks);
    $placements = $g->getForumPlacements();
    assert_true(count($placements) === 1, 'the Patrician survives the turn ending (not tied to current_turn)', $failures, $checks);
    assert_true($placements[0]['col'] === 0 && $placements[0]['row'] === 0, 'the surviving placement is at (0,0)', $failures, $checks);

    // Multiple placements come back in placed_order (placement) order.
    $g = make_game();
    $g->placePatrician(1, 0, 0);
    $g->placePatrician(2, 1, 2);
    $g->placePatrician(3, 3, 3);
    $placements = $g->getForumPlacements();
    assert_true(count($placements) === 3, 'three Patricians -> three placements', $failures, $checks);
    $orders = array_map(static fn ($r) => $r['placedOrder'], $placements);
    assert_true($orders === [1, 2, 3], 'placements are ordered by placed_order', $failures, $checks);
    $cells = array_map(static fn ($r) => [$r['col'], $r['row']], $placements);
    assert_true($cells === [[0, 0], [1, 2], [3, 3]], 'placements are in placement order (by placed_order)', $failures, $checks);

    // The layer is kind-agnostic: a Legionnaire (kind 2) is returned too (with
    // its kind), so the front end can render both — it filters by kind itself.
    $g = make_game();
    $g->placePatrician(1, 0, 0);
    Table::$forumPlacement[] = ['round' => 1, 'player_id' => 2, 'col' => 1, 'row' => 1, 'kind' => 2, 'placed_order' => 2];
    $placements = $g->getForumPlacements();
    assert_true(count($placements) === 2, 'a Patrician and a Legionnaire both appear in the layer', $failures, $checks);
    assert_true($placements[1]['kind'] === 2, 'the Legionnaire is returned with kind 2', $failures, $checks);
    assert_true($placements[1]['playerId'] === 2, 'the Legionnaire carries its placing player', $failures, $checks);

    // The layer is scoped to the round: a Patrician placed in round 1 is not in
    // round 2's layer (the Cleanup phase clears the round, so a fresh round
    // starts empty).
    $g = make_game();
    $g->placePatrician(1, 0, 0);
    assert_true(count($g->getForumPlacements()) === 1, 'round 1 has its Patrician', $failures, $checks);
    $g->setRound(2);
    assert_true($g->getForumPlacements() === [], 'round 2 has no placements (round scoping)', $failures, $checks);
    $g->setRound(1);
    assert_true(count($g->getForumPlacements()) === 1, 'round 1 still has its Patrician after leaving it', $failures, $checks);

    // resetForumPlacements (the Cleanup step) empties the layer for the round.
    $g = make_game();
    $g->placePatrician(1, 0, 0);
    $g->resetForumPlacements();
    assert_true($g->getForumPlacements() === [], 'resetForumPlacements (Cleanup) empties the layer', $failures, $checks);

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
