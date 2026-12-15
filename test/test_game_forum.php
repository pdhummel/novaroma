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
            // UPDATE `player` SET `player_coins` = ... (addCoins) is recorded only.
        }

        // ---------------------------------------------------------------------
        // getCollectionFromDb — answer the read queries from the in-memory store.
        // ---------------------------------------------------------------------
        public function getCollectionFromDb($sql)
        {
            $sql = (string)$sql;

            // playerCount: SELECT COUNT(*) AS n FROM `player`
            if (preg_match('/FROM\s+`player`/i', $sql)) {
                return [['n' => self::$playerCount]];
            }

            // countPatriciansThisRound: SELECT COUNT(*) AS n FROM `forum_placement` ...
            if (preg_match('/COUNT\(\*\)\s+AS\s+n\s+FROM\s+`forum_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $n = 0;
                foreach (self::$forumPlacement as $r) {
                    if ($r['round'] === $round && $r['kind'] === 1) {
                        $n++;
                    }
                }
                return [['n' => $n]];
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

            // isCellOccupied (Emperor): SELECT `id` FROM `emperor_placement` WHERE round=X grid_x=Y grid_y=Z
            if (preg_match('/FROM\s+`emperor_placement`/i', $sql)) {
                $round = self::intFrom($sql, '`round`\s*=\s*(\d+)');
                $col = self::intFrom($sql, '`grid_x`\s*=\s*(\d+)');
                $row = self::intFrom($sql, '`grid_y`\s*=\s*(\d+)');
                foreach (self::$emperorPlacement as $r) {
                    if ($r['round'] === $round && $r['grid_x'] === $col && $r['grid_y'] === $row) {
                        return [['id' => 1]];
                    }
                }
                return [];
            }

            // getActionIdForSlot: SELECT `action_id_str` FROM `forum_action` WHERE slot_id = X
            if (preg_match('/FROM\s+`forum_action`/i', $sql)) {
                $slot = self::intFrom($sql, '`slot_id`\s*=\s*(\d+)');
                $id = self::$forumAction[$slot] ?? null;
                return $id === null ? [] : [['action_id_str' => $id]];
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
    }
}

namespace {
    use Bga\Games\NovaRoma\Game;
    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\Table;

    require __DIR__ . '/../modules/php/ForumArea.php';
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
