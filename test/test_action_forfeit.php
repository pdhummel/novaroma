<?php
/**
 * Regression test for the "forfeit lives in the action sub-state" flow
 * (design change, 2026-12-15):
 *
 *   - ForumTurn::actPerformAction marks the action the ACTIVE one (in the turn)
 *     and transitions to the action sub-state — WITHOUT resolving it (the
 *     sub-state resolves it).
 *   - ActionStateBase::actForfeit (available only while NO non-forfeit
 *     sub-action has been taken) gains 1 Coin, marks the action forfeited,
 *     clears the active action, and returns ForumTurn; once a sub-action has
 *     been taken it is no longer available (throws).
 *   - ActionStateBase::actFinish (End Action, available only AFTER at least one
 *     non-forfeit sub-action) marks the action performed, clears the active
 *     action, and returns ForumTurn; before any sub-action it is not available
 *     (throws). The two completions are mutually exclusive (rulebook p.7), and
 *     the "a sub-action has been taken" flag is reset when an action begins.
 *   - ForumTurn::actEndTurn returns NextPlayer only when both actions are
 *     resolved (and throws otherwise).
 *   - NextPlayer routes to CleanupPhase on the last player's last turn, else to
 *     the next player's ForumTurn.
 *
 * The real BGA framework (Table, GameState, StateType, PossibleAction,
 * UserException, notify) only exists on the BGA server. We stub a minimal Table
 * (parent of Game) + an in-memory globals/DB store + a recording gamestate + a
 * recording notify, then load the real Game / ForumArea / ForumTurn /
 * ActionStateBase / concrete action sub-states and call the state methods
 * directly.
 *
 * Run from the project root:  php test/test_action_forfeit.php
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

    // Recording stand-in for $this->bga->notify (all / one).
    class NotifyStub
    {
        /** @var array<int, array{0:string,1:array}> recorded notify->all calls */
        public array $all = [];

        public function all($id, $text, $args = []): void
        {
            $this->all[] = [$id, $args];
        }

        public function one($playerId, $id, $text, $args = []): void
        {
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

    // Recording stand-in for $this->gamestate: captures the active-player calls
    // so we can assert WHICH one NextPlayer used (changeActivePlayer = a specific
    // player; activeNextPlayer = the player after the current, the next player).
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
    // at declaration time, plus an in-memory mini-DB and the framework methods
    // the states call (activeNextPlayer / giveExtraTime). The constructor is
    // never called (newInstanceWithoutConstructor).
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
        public static int $playerCount = 4;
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
            self::$playerCount = 4;
            self::$playerResources = [];
        }

        // Framework method the states call (NextPlayer::onEnteringState).
        public function activeNextPlayer($playerId = null): int
        {
            return $this->gamestate->activeNextPlayer($playerId);
        }

        // Framework method the states call (NextPlayer::onEnteringState). No-op
        // here (only its effect on the active player would matter in play).
        public function giveExtraTime($playerId, $seconds = 30): void
        {
        }

        // Framework read the real Game methods use (isCellOccupied /
        // countPatriciansThisRound / getPlayerResource / playerCount). The real
        // framework runs the SQL through DbQuery, so we do the same: answer the
        // query from the in-memory store. (Unmatched reads fall through to [],
        // which is the "not found / not occupied" answer.)
        public function getCollectionFromDb($sql)
        {
            return static::DbQuery($sql);
        }

        public static function DbQuery($sql)
        {
            self::$queries[] = (string)$sql;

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

            // Increment form (addCoins / addPatricians): player_<r> = player_<r> + N.
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*`player_\1`\s*\+\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $delta = (int) $m[2];
                $playerId = (int) $m[3];
                $current = self::$playerResources[$playerId][$resource] ?? 0;
                self::$playerResources[$playerId][$resource] = $current + $delta;
                return;
            }

            // Set form: player_<r> = N.
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
                return;
            }

            if (preg_match('/SELECT\s+`player_(\w+)`\s+AS\s+`value`\s+FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $playerId = (int) $m[2];
                return [['value' => self::$playerResources[$playerId][$resource] ?? 0]];
            }

            // Full player board row (Game::playerResourceRow): SELECT ... FROM
            // player WHERE player_id = X (multi-column, NOT the single-resource
            // "AS value" form above, which is matched first). Return the player's
            // resource row from the in-memory store; name/colour/score are not
            // modelled here (the test asserts only on the resource fields).
            // Coercion to int happens in playerResourceRow (coercePlayerResources).
            if (preg_match('/FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)
                && !preg_match('/AS\s+`value`/i', $sql)) {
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

            // Emperor queries: emperorInLine (only grid_x OR only grid_y present)
            // / isCellOccupied (grid_x AND grid_y). Filter on whichever cell the
            // query carries; absent cells are left unfiltered.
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

            return [];
        }

        private static function intFrom(string $sql, string $pattern): int
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (int) $m[1];
            }
            return 0;
        }

        /** Extract the first integer captured by $pattern from $sql, or null if
         *  the pattern is absent (so an optional filter can be skipped). */
        private static function intOrNullFrom(string $sql, string $pattern): ?int
        {
            if (preg_match('/' . $pattern . '/', $sql, $m)) {
                return (int) $m[1];
            }
            return null;
        }

        /** Extract the first string captured by $pattern from $sql, or null if
         *  the pattern is absent. */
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
    // Minimal stand-in for the framework's GameState (a no-op constructor that
    // accepts the same named args the real one does).
    class GameState
    {
        /** @var mixed the game's bga, reached by the states via $this->bga
         *  (e.g. $this->bga->notify->all after a forfeit), like the real GameState. */
        public $bga = null;

        public function __construct($game, $id = 0, $type = null, bool $updateGameProgression = false)
        {
            // Mirror the real BGA GameState: the state reaches the bga through
            // this, set from the game's bga (the test sets $game->bga in
            // make_game, like the real framework does).
            $this->bga = $game->bga;
        }
    }

    // Minimal stand-in for the PossibleAction attribute (only resolved on
    // reflection, which the test does not do; declared so the attribute name is
    // valid if it is ever reflected).
    #[\Attribute]
    class PossibleAction
    {
    }
}

namespace Bga\GameFramework {
    // Minimal stand-in for UserException (thrown by the state validations).
    class UserException extends \Exception
    {
    }
}

namespace {
    // Global stand-in for the BGA clienttranslate() helper (translation +
    // ${...} substitution on the real server). The state methods call it for
    // their notification messages; the test only needs the text to pass through.
    function clienttranslate($message)
    {
        return $message;
    }

    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\GamestateStub;
    use Bga\GameFramework\Table;
    use Bga\Games\NovaRoma\ForumArea;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\States\ForumTurn;
    use Bga\Games\NovaRoma\States\NextPlayer;
    use Bga\Games\NovaRoma\States\TradeAction;
    use Bga\Games\NovaRoma\States\BuildAction;
    use Bga\Games\NovaRoma\States\CleanupPhase;

    // Dependency order: GameState (stub, above) -> ForumArea -> Game ->
    // ForumTurn / ActionStateBase -> concrete action sub-states -> NextPlayer /
    // CleanupPhase (the transition targets, loaded so their ::class resolves and
    // their onEnteringState is testable).
    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumTurn.php';
    require __DIR__ . '/../modules/php/ActionStateBase.php';
    require __DIR__ . '/../modules/php/States/TradeAction.php';
    require __DIR__ . '/../modules/php/States/BuildAction.php';
    require __DIR__ . '/../modules/php/States/NextPlayer.php';
    require __DIR__ . '/../modules/php/States/CleanupPhase.php';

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

    /** Build a Game with a fresh globals/DB store + a recording gamestate. */
    function make_game(): Game
    {
        Table::reset();
        $ref = new \ReflectionClass(Game::class);
        $game = $ref->newInstanceWithoutConstructor();
        $game->bga = new BgaStub();
        $game->gamestate = new GamestateStub();
        return $game;
    }

    /**
     * A turn with a Patrician already placed and two actions unlocked (col + row),
     * both pending. The active action is null (no sub-state entered yet).
     *
     * @param string $colAction the column action id
     * @param string $rowAction the row action id
     */
    function make_turn(Game $game, string $colAction, string $rowAction): void
    {
        $game->setCurrentTurn([
            'player_id'            => 1,
            'patrician_col'        => 0,
            'patrician_row'        => 0,
            'col_action_id_str'    => $colAction,
            'col_action_status'    => Game::TURN_ACTION_PENDING,
            'row_action_id_str'    => $rowAction,
            'row_action_status'    => Game::TURN_ACTION_PENDING,
            'active_action_id_str' => null,
            'achievement_claimed'  => 0,
        ]);
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order, so the slot -> action -> line mapping is
     * known and stable for the getArgs power tests.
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

    echo "== Action-forfeit flow tests ==\n";

    // -----------------------------------------------------------------------
    // 1. actPerformAction marks the active action and transitions — without
    //    resolving it.
    // -----------------------------------------------------------------------
    echo "\n[1] actPerformAction marks the active action and transitions\n";

    $g = make_game();
    make_turn($g, 'action-trade', 'action-sail');
    $turn = new ForumTurn($g);
    $next = $turn->actPerformAction('action-trade', 1);

    assert_true($next === TradeAction::class, 'actPerformAction transitions to the action sub-state', $failures, $checks);
    assert_true($g->getActiveAction() === 'action-trade', 'actPerformAction sets the active action', $failures, $checks);
    assert_true($g->getCurrentTurn()['col_action_status'] === Game::TURN_ACTION_PENDING, 'the action is NOT resolved by actPerformAction (still pending)', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PENDING, 'the other action stays pending', $failures, $checks);

    // actPerformAction rejects an unknown action and an already-resolved one.
    assert_throws(static fn () => $turn->actPerformAction('action-recruit', 1), 'actPerformAction rejects an action not unlocked this turn', $failures, $checks);
    // Resolve the col action (forfeit it — a fresh action has no End Action, only
    // the forfeit) so the row is the only pending one; then re-performing the col
    // action is rejected.
    $g2 = make_game();
    make_turn($g2, 'action-trade', 'action-sail');
    $t2 = new ForumTurn($g2);
    $t2->actPerformAction('action-trade', 1);
    (new TradeAction($g2))->actForfeit(1);
    assert_throws(static fn () => $t2->actPerformAction('action-trade', 1), 'actPerformAction rejects an already-resolved action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. actForfeit (always available in the sub-state): +1 coin, mark forfeited,
    //    clear the active action, return ForumTurn.
    // -----------------------------------------------------------------------
    echo "\n[2] actForfeit gains a coin, forfeits, clears active, returns ForumTurn\n";

    $g = make_game();
    make_turn($g, 'action-trade', 'action-sail');
    Table::$playerResources = [1 => ['coins' => 5]];
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    $next = (new TradeAction($g))->actForfeit(1);

    assert_true($next === ForumTurn::class, 'actForfeit returns ForumTurn', $failures, $checks);
    assert_true($g->getCurrentTurn()['col_action_status'] === Game::TURN_ACTION_FORFEITED, 'actForfeit marks the active action forfeited', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actForfeit clears the active action', $failures, $checks);
    assert_true(Table::$playerResources[1]['coins'] === 6, 'actForfeit adds exactly 1 coin (5 -> 6)', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PENDING, 'the other action stays pending after a forfeit', $failures, $checks);

    // The forfeit also emits a resourcesChanged notification carrying the
    // player's fresh board row (with the +1 Coin), so the front end can redraw
    // the board (BGA does not re-run setup() on a state change).
    $resourcesChanged = null;
    foreach ($g->bga->notify->all as $n) {
        if ($n[0] === 'resourcesChanged') {
            $resourcesChanged = $n[1];
        }
    }
    assert_true($resourcesChanged !== null, 'actForfeit emits a resourcesChanged notification', $failures, $checks);
    assert_true((int) ($resourcesChanged['id'] ?? 0) === 1, 'the resourcesChanged payload is the forfeiting player', $failures, $checks);
    assert_true((int) ($resourcesChanged['coins'] ?? 0) === 6, 'the resourcesChanged payload carries the updated coin count (5 -> 6)', $failures, $checks);

    // actForfeit throws when no action is active.
    $g3 = make_game();
    make_turn($g3, 'action-trade', 'action-sail'); // active action is null
    assert_throws(static fn () => (new TradeAction($g3))->actForfeit(1), 'actForfeit throws when no action is active', $failures, $checks);

    // actForfeit on a DIFFERENT sub-state still forfeits the active action (the
    // action is tracked in the turn, not the sub-state class).
    $g4 = make_game();
    make_turn($g4, 'action-trade', 'action-sail');
    (new ForumTurn($g4))->actPerformAction('action-sail', 1);
    // Enter the sail action but forfeit through the TradeAction class: the active
    // action (sail) is what is forfeited, not the class's own action.
    $next = (new TradeAction($g4))->actForfeit(1);
    assert_true($g4->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_FORFEITED, 'actForfeit forfeits the active action, not the sub-state class', $failures, $checks);
    assert_true($next === ForumTurn::class, 'actForfeit returns ForumTurn (different sub-state)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2b. The Forfeit / End-Action gate: a non-forfeit sub-action closes Forfeit
    //     and opens End Action (mutually exclusive — rulebook p.7). The flag is
    //     reset when an action begins (actPerformAction), so each action of the
    //     turn starts fresh.
    // -----------------------------------------------------------------------
    echo "\n[2b] Forfeit and End Action are mutually exclusive\n";

    // A fresh action: the flag is false, so Forfeit is available and End Action
    // is not.
    $g = make_game();
    make_turn($g, 'action-trade', 'action-sail');
    Table::$playerResources = [1 => ['coins' => 5]];
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    assert_true(!$g->hasActionSubActionTaken(), 'a fresh action starts with no sub-action taken', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actFinish(1), 'End Action is rejected before any non-forfeit sub-action', $failures, $checks);

    // markActionSubActionPerformed sets the flag; resolving this action (End
    // Action is now open) and beginning the NEXT one resets the flag, so the
    // second action of the turn starts fresh.
    $g->markActionSubActionPerformed();
    assert_true($g->hasActionSubActionTaken(), 'markActionSubActionPerformed sets the flag', $failures, $checks);
    (new TradeAction($g))->actFinish(1); // End Action is open (a sub-action was taken)
    (new ForumTurn($g))->actPerformAction('action-sail', 1);
    assert_true(!$g->hasActionSubActionTaken(), 'actPerformAction resets the flag for the next action', $failures, $checks);

    // Once a non-forfeit sub-action has been taken, Forfeit closes: it throws and
    // changes nothing (no coin, the action stays pending, the active action
    // remains in place).
    $g = make_game();
    make_turn($g, 'action-trade', 'action-sail');
    Table::$playerResources = [1 => ['coins' => 5]];
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    $g->markActionSubActionPerformed();
    assert_throws(static fn () => (new TradeAction($g))->actForfeit(1), 'Forfeit is rejected once a sub-action has been taken', $failures, $checks);
    assert_true(Table::$playerResources[1]['coins'] === 5, 'a rejected forfeit gains no coin (5 stays 5)', $failures, $checks);
    assert_true($g->getCurrentTurn()['col_action_status'] === Game::TURN_ACTION_PENDING, 'a rejected forfeit does not resolve the action (still pending)', $failures, $checks);
    assert_true($g->getActiveAction() === 'action-trade', 'a rejected forfeit leaves the active action in place', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. actFinish (End Action) marks the action performed, clears the active
    //    action, returns ForumTurn (no coin gained — that is the forfeit's job).
    //    End Action is available only AFTER a non-forfeit sub-action (the gate is
    //    tested in [2b]); here a sub-action is marked first.
    // -----------------------------------------------------------------------
    echo "\n[3] actFinish marks performed, clears active, returns ForumTurn\n";

    $g = make_game();
    make_turn($g, 'action-trade', 'action-sail');
    Table::$playerResources = [1 => ['coins' => 0]];
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    $g->markActionSubActionPerformed(); // a sub-action was taken -> End Action is open
    $next = (new TradeAction($g))->actFinish(1);

    assert_true($next === ForumTurn::class, 'actFinish returns ForumTurn', $failures, $checks);
    assert_true($g->getCurrentTurn()['col_action_status'] === Game::TURN_ACTION_PERFORMED, 'actFinish marks the active action performed', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actFinish clears the active action', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 0, 'actFinish gains NO coin (only forfeit does)', $failures, $checks);

    // actFinish throws when no action is active.
    $g5 = make_game();
    make_turn($g5, 'action-trade', 'action-sail');
    assert_throws(static fn () => (new BuildAction($g5))->actFinish(1), 'actFinish throws when no action is active', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. actEndTurn returns NextPlayer only when both actions are resolved.
    // -----------------------------------------------------------------------
    echo "\n[4] actEndTurn waits for both actions, then returns NextPlayer\n";

    $g = make_game();
    make_turn($g, 'action-trade', 'action-sail');
    $turn = new ForumTurn($g);
    // Neither action resolved yet -> end turn is rejected.
    assert_throws(static fn () => $turn->actEndTurn(1), 'actEndTurn is rejected while an action is still pending', $failures, $checks);
    // Forfeit the col action.
    $turn->actPerformAction('action-trade', 1);
    (new TradeAction($g))->actForfeit(1);
    assert_throws(static fn () => $turn->actEndTurn(1), 'actEndTurn is rejected while one action is still pending', $failures, $checks);
    // Finish the row action (End Action is open only after a sub-action).
    $turn->actPerformAction('action-sail', 1);
    $g->markActionSubActionPerformed();
    (new TradeAction($g))->actFinish(1);
    $next = $turn->actEndTurn(1);
    assert_true($next === NextPlayer::class, 'actEndTurn returns NextPlayer once both actions are resolved', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. NextPlayer routing: last player's last turn -> CleanupPhase; otherwise
    //    the next player's ForumTurn.
    // -----------------------------------------------------------------------
    echo "\n[5] NextPlayer routes to CleanupPhase on the final turn, else next player\n";

    // 2 players, 3 patricians each = 6 total. With 5 placed, one turn remains ->
    // activate the next player (ForumTurn), NOT CleanupPhase.
    $g = make_game();
    Table::$playerCount = 2;
    Table::$playerResources = [1 => ['patricians' => 6], 2 => ['patricians' => 6]];
    for ($i = 0; $i < 5; $i++) {
        // Distinct cells (0,0),(1,0),(2,0),(3,0),(0,1); alternate the player.
        $g->placePatrician($i % 2 + 1, $i % 4, intdiv($i, 4));
    }
    $next = (new NextPlayer($g))->onEnteringState(2);
    assert_true($next === ForumTurn::class, 'NextPlayer -> ForumTurn while patricians remain to place', $failures, $checks);
    assert_true($g->gamestate->activeNextPlayer !== [], 'NextPlayer activates the next player (not CleanupPhase)', $failures, $checks);
    assert_true(count($g->gamestate->activeNextPlayer) === 1, 'NextPlayer activates exactly one next player', $failures, $checks);

    // With all 6 placed (last player's last turn) -> CleanupPhase, no activation.
    $g = make_game();
    Table::$playerCount = 2;
    Table::$playerResources = [1 => ['patricians' => 6], 2 => ['patricians' => 6]];
    for ($i = 0; $i < 6; $i++) {
        // Distinct cells; alternate the player.
        $g->placePatrician($i % 2 + 1, $i % 4, intdiv($i, 4));
    }
    $next = (new NextPlayer($g))->onEnteringState(1);
    assert_true($next === CleanupPhase::class, 'NextPlayer -> CleanupPhase when all patricians are placed', $failures, $checks);
    assert_true($g->gamestate->activeNextPlayer === [], 'NextPlayer does NOT activate a next player when the round is complete', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. getArgs carries the placed Patrician's cell (patricianCol/patricianRow,
    //    which gate the turn UI) and each action's power — so the front end knows
    //    the Patrician is placed (and can label its buttons "Trade (2)").
    //
    //    The Patrician MARKER itself is NOT in getArgs anymore: it is a persistent
    //    Forum layer (Game::getForumPlacements, rendered in setup() and added live
    //    via the "patricianPlaced" notification), so it survives the turn ending
    //    and is visible on every player's turn until Cleanup. That layer is tested
    //    in test_game_forum.php (section 8).
    // -----------------------------------------------------------------------
    echo "\n[6] getArgs carries the Patrician gate and the action powers\n";

    // A turn with a Patrician at (0,0): the column action is slot 0 (recruit), the
    // row action is slot 4 (race). The Patrician is in forum_placement (so the
    // power counts it) and the canonical Forum layout is installed (so the slot
    // -> action -> line mapping resolves).
    $g = make_game();
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 0);
    make_turn($g, 'action-recruit', 'action-race');

    $args = (new ForumTurn($g))->getArgs();
    assert_true($args['patricianCol'] === 0 && $args['patricianRow'] === 0, 'ForumTurn::getArgs carries the Patrician gate (col/row)', $failures, $checks);
    assert_true(!array_key_exists('patrician', $args), 'ForumTurn::getArgs no longer carries a Patrician marker (it is the persistent layer)', $failures, $checks);
    assert_true($args['colActionPower'] === 1, 'the column action (recruit) has power 1 (1 Patrician, no Emperor)', $failures, $checks);
    assert_true($args['rowActionPower'] === 1, 'the row action (race) has power 1 (1 Patrician, no Emperor)', $failures, $checks);

    // The Emperor in the column adds +1 to the column action's power (and only
    // that action — the row-0 action does not see an Emperor in row 0).
    $g = make_game();
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 0);
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 0, 'grid_y' => 1]]; // column 0, row 1
    make_turn($g, 'action-recruit', 'action-race');
    $args = (new ForumTurn($g))->getArgs();
    assert_true($args['colActionPower'] === 2, 'the Emperor in column 0 adds +1 to the column action (power 2)', $failures, $checks);
    assert_true($args['rowActionPower'] === 1, 'the Emperor in column 0 does not add to the row-0 action (power 1)', $failures, $checks);

    // Before a Patrician is placed (an empty turn), there is no gate and no
    // power (the action ids are null).
    $g = make_game();
    Table::$forumAction = canonicalForum();
    $args = (new ForumTurn($g))->getArgs();
    assert_true($args['patricianCol'] === null && $args['patricianRow'] === null, 'an empty turn has no Patrician gate', $failures, $checks);
    assert_true($args['colActionPower'] === null, 'an empty turn has no column-action power', $failures, $checks);
    assert_true($args['rowActionPower'] === null, 'an empty turn has no row-action power', $failures, $checks);

    // The action sub-state's getArgs carries the active action's power (and the
    // acting player) — but NOT the Patrician (it is the persistent layer). Enter
    // the recruit action (marks it active), then read the sub-state's args.
    $g = make_game();
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 0);
    make_turn($g, 'action-recruit', 'action-race');
    (new ForumTurn($g))->actPerformAction('action-recruit', 1);
    $args = (new TradeAction($g))->getArgs();
    assert_true($args['actionId'] === 'action-recruit', 'the sub-state getArgs carries the active action id', $failures, $checks);
    assert_true($args['playerId'] === 1, 'the sub-state getArgs carries the acting player', $failures, $checks);
    assert_true($args['power'] === 1, 'the sub-state getArgs carries the active action power (1)', $failures, $checks);
    assert_true(!array_key_exists('patrician', $args), 'the sub-state getArgs no longer carries a Patrician marker (it is the persistent layer)', $failures, $checks);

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
