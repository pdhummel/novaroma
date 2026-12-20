<?php
/**
 * Test for the Race action's real sub-action (rulebook p.12, the core advance
 * mechanic):
 *
 *   - RaceAction::getArgs carries the shared action args (action id / player /
 *     power) plus `stepsRemaining` (power minus the steps already advanced this
 *     action — the front end gates the three advance buttons on it and shows it
 *     in the title / log as "N steps remaining").
 *   - actAdvanceWheel: advances the named track's wheel one step toward the
 *     finish (stacking on occupied positions — the stack recompute comes from
 *     Hippodrome::advanceWheel), spending one of the action's steps. The step is
 *     spent even when the wheel is already at the finish (it stays put, the step
 *     is still consumed). Emits "wheelMoved" (the fresh full wheel state for the
 *     board redraw, with a log message naming the track + the steps remaining —
 *     the "message to the player") and "raceChanged" (the fresh button gates).
 *   - The steps split across the 3 tracks as the player chooses: power 1 -> 1
 *     step (one track once); power 2 -> 2 steps (one track twice, OR two tracks
 *     once each). The advance buttons are enabled only while steps remain; at 0
 *     the last advance throws and End Action is the only completion.
 *   - actSpendArtisanForStep (rulebook p.12 step 2): spend 1 available Artisan
 *     for an extra step (the `race_steps_bonus` flag raises the step budget, which
 *     the player then spends via actAdvanceWheel — the bonus step can go to any
 *     track). Repeatable while Artisans remain; guarded (requireRaceActive);
 *     rejected with no Artisans. As a non-forfeit sub-action it marks the action
 *     taken (Forfeit closes, End Action opens) and emits "resourcesChanged" (the
 *     spent Artisan, the board redraw) + "raceChanged" (the raised stepsRemaining
 *     + the new Artisan count).
 *   - The two completions (inherited from ActionStateBase) are mutually exclusive
 *     (rulebook p.7: forfeit OR take sub-actions, not both): Forfeit (actForfeit)
 *     while no advance OR Artisan-spend has been taken; End Action (actFinish)
 *     once at least one has. The "raceChanged" notification carries the
 *     `subactionTaken` gate.
 *   - All sub-actions are guarded (requireRaceActive) and throw when the active
 *     action is not the Race action; an unknown track throws.
 *   - Game::advanceWheel persists the moved wheel (an hippodrome_wheel UPDATE) and
 *     getWheelsState reflects it; Hippodrome::advanceWheel recomputes the stack
 *     (the mover takes the top — stack order 0 — when it lands on an occupied
 *     position, the others shift down).
 *   - The per-turn `race_steps_advanced` flag survives a mid-action refresh (it
 *     lives in the current turn) and is reset per turn (ForumTurn::newTurn).
 *
 * Stub approach mirrors test_trade_action.php: a minimal Table (in-memory player
 * resources + forum layout + an in-memory hippodrome_wheel store), a recording
 * notify (all + player) and globals store, then the real Game / ForumArea /
 * PlayerBoard / Hippodrome / ForumTurn / ActionStateBase / RaceAction are loaded
 * and the state methods called directly.
 *
 * Run from the project root:  php test/test_race_action.php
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

    // Recording stand-in for $this->bga->notify (all + player).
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
    // layout/placements, the emperor placement and the hippodrome_wheel store)
    // answered by getCollectionFromDb. The constructor is never called
    // (newInstanceWithoutConstructor).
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
        /** @var array<int, array<string,mixed>> in-memory hippodrome_wheel rows
         *  (the DB shape: every column getWheelsState / advanceWheel read). */
        public static array $hippodromeWheels = [];
        /** @var array<int, string> in-memory `player` colours (player_id => hex),
         *  used by the getUnclaimedAchievementsState projection (SELECT player_id,
         *  player_color, player_achievements FROM player ORDER BY player_id). The
         *  resource counts (incl. achievements) come from $playerResources; the
         *  colour comes from here (a missing colour is treated as an empty string). */
        public static array $playerColors = [];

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
            self::$playerColors = [];
            self::$hippodromeWheels = [];
        }

        // Framework read the real Game methods use. The real framework runs the
        // SQL through DbQuery, so we do the same: answer each query from the
        // in-memory store (unmatched reads fall through to []).
        public function getCollectionFromDb($sql)
        {
            return static::DbQuery($sql);
        }

        // The real BGA Table provides getPlayerNameById (the Race advance's log
        // message names the player). The stub has no player names, so return a
        // deterministic placeholder (the test only checks the public
        // notification carries a player_name string).
        public function getPlayerNameById(int $playerId): string
        {
            return 'Player ' . $playerId;
        }

        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;

            // ---- hippodrome_wheel ------------------------------------------

            // Game::advanceWheel persist: UPDATE one wheel's position / stack
            // order / left / top after a move. Apply it to the in-memory store so
            // a later getWheelsState (and the "wheelMoved" notification) reflects
            // the move.
            if (preg_match(
                "/UPDATE\s+hippodrome_wheel\s+SET\s+position\s*=\s*(\d+)\s*,\s*stack_order\s*=\s*(\d+)\s*,\s*`?left`?\s*=\s*([\d.]+)\s*,\s*`?top`?\s*=\s*([\d.]+)\s+WHERE\s+wheel_id_str\s*=\s*'([^']*)'/i",
                $sql,
                $m
            )) {
                $id = $m[5];
                foreach (self::$hippodromeWheels as &$w) {
                    if ($w['wheel_id_str'] === $id) {
                        $w['position']    = (int) $m[1];
                        $w['stack_order'] = (int) $m[2];
                        $w['left']        = (float) $m[3];
                        $w['top']         = (float) $m[4];
                        break;
                    }
                }
                unset($w);
                return;
            }

            // Wheel reads: Game::advanceWheel reads ONE track's wheels (WHERE track
            // = 'X' ORDER BY stack_order); getWheelsState reads ALL wheels (ORDER
            // BY track, position, stack_order). Dispatch on the WHERE clause.
            if (preg_match('/FROM\s+hippodrome_wheel/i', $sql)) {
                $track = self::stringFrom($sql, "track\s*=\s*'([^']*)'");
                $rows = array_values(self::$hippodromeWheels);
                if ($track !== null) {
                    $rows = array_values(array_filter(
                        $rows,
                        static fn (array $r) => (string) $r['track'] === $track
                    ));
                    usort($rows, static fn (array $a, array $b) =>
                        (int) $a['stack_order'] <=> (int) $b['stack_order']);
                } else {
                    usort($rows, static function (array $a, array $b): int {
                        return (strcmp((string) $a['track'], (string) $b['track'])
                            ?: (int) $a['position'] <=> (int) $b['position']
                            ?: (int) $a['stack_order'] <=> (int) $b['stack_order']);
                    });
                }
                return $rows;
            }

            // ---- forum_layout / placements --------------------------------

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

            // forum_action: getSlotForAction (action id -> slot_id) OR
            // getActionIdForSlot (slot_id -> action id).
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

            // Set form: player_<r> = N (none issued by the Race action, but the
            // handler is harmless and keeps the stub general).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
                return;
            }

            // Single-resource read (getCoins / getPlayerResource reads).
            if (preg_match('/SELECT\s+`player_(\w+)`\s+AS\s+`value`\s+FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $playerId = (int) $m[2];
                return [['value' => self::$playerResources[$playerId][$resource] ?? 0]];
            }

            // Full player board row (Game::playerResourceRow — the forfeit's
            // resourcesChanged notification).
            if (preg_match('/FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)
                && !preg_match('/AS\s+`value`/i', $sql)
                && !preg_match('/ORDER BY/i', $sql)
            ) {
                $playerId = (int) $m[1];
                $row = ['id' => $playerId];
                foreach (['wheat', 'wine', 'stone', 'wood', 'horse', 'coins', 'influence', 'artisans', 'achievements', 'patricians', 'legionnaires', 'buildingblocks'] as $r) {
                    $row[$r] = self::$playerResources[$playerId][$r] ?? 0;
                }
                return [$row];
            }

            // getUnclaimedAchievementsState: SELECT player_id, player_color,
            // player_achievements FROM player ORDER BY player_id. Build one row per
            // seeded player (the count from $playerResources, the colour from
            // $playerColors), ordered by player id ascending — the unclaimed
            // Achievement-token stacks the Race reward (actClaimRaceRewardAchievement)
            // redraws via the "unclaimedAchievementsChanged" notification.
            if (preg_match('/`player_achievements`\s+FROM\s+`player`\s+ORDER BY/i', $sql)) {
                $ids = array_keys(self::$playerResources);
                $ids = array_values(array_unique(array_merge($ids, array_keys(self::$playerColors))));
                sort($ids);
                $rows = [];
                foreach ($ids as $pid) {
                    $rows[] = [
                        'player_id'           => (int) $pid,
                        'player_color'        => (string) (self::$playerColors[$pid] ?? ''),
                        'player_achievements' => (int) (self::$playerResources[$pid]['achievements'] ?? 0),
                    ];
                }
                return $rows;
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
    use Bga\Games\NovaRoma\Hippodrome;
    use Bga\Games\NovaRoma\States\ForumTurn;
    use Bga\Games\NovaRoma\States\RaceAction;

    // Dependency order: GameState (stub, above) -> ForumArea -> PlayerBoard ->
    // FollowerCards -> Hippodrome -> Game -> ForumTurn / ActionStateBase ->
    // RaceAction. Hippodrome must precede Game (Game::advanceWheel uses it).
    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumTurn.php';
    require __DIR__ . '/../modules/php/ActionStateBase.php';
    require __DIR__ . '/../modules/php/States/RaceAction.php';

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

    /** The game colours (gameinfos.jsonc player_colors). */
    const PURPLE = '800080';
    const YELLOW = 'ffff00';

    /**
     * Seed the in-memory hippodrome_wheel store from Hippodrome::wheels (the
     * single source of truth): one wheel per player per track at position 0,
     * stacked by player id ascending. Stored in the DB shape (string-typed
     * numeric fields, as the real DB returns them).
     */
    function seed_wheels(): void
    {
        $players = [
            ['player_id' => 1, 'player_color' => PURPLE],
            ['player_id' => 2, 'player_color' => YELLOW],
        ];
        Table::$hippodromeWheels = [];
        foreach (Hippodrome::wheels($players) as $w) {
            Table::$hippodromeWheels[] = [
                'wheel_id_str' => $w['id'],
                'player_id'    => (string) $w['player_id'],
                'color'        => (string) $w['color'],
                'track'        => (string) $w['track'],
                'position'     => (string) $w['position'],
                'stack_order'  => (string) $w['stack_order'],
                'left'         => (string) $w['left'],
                'top'          => (string) $w['top'],
            ];
        }
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order. Slot 4 = race (the row-0 action), slot 0 =
     * recruit (the column-0 action), slot 6 = trade (the row-2 action).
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
     * Set up a turn in which the active action can be the Race action: a Patrician
     * at (col 0, row 0) — the column action is slot 0 (recruit) and the row action
     * is slot 4 (race) — so the Race action's power is 1 (one Patrician in row 0,
     * no Emperor). With $emperorInRow the Emperor sits in row 0 too (grid_y = 0),
     * giving the Race action power 2. The active action is set separately via
     * actPerformAction.
     */
    function make_race_turn(Game $g, bool $emperorInRow = false): void
    {
        Table::$forumAction = canonicalForum();
        if ($emperorInRow) {
            // The Emperor in row 0 (a different cell from the Patrician at (0,0)):
            // grid_y = 0 makes emperorInLine(row 0) true, +1 power.
            Table::$emperorPlacement = [['round' => 1, 'grid_x' => 1, 'grid_y' => 0]];
        }
        $g->placePatrician(1, 0, 0);
        $g->setCurrentTurn([
            'player_id'            => 1,
            'patrician_col'        => 0,
            'patrician_row'        => 0,
            'col_action_id_str'    => 'action-recruit',
            'col_action_status'    => Game::TURN_ACTION_PENDING,
            'row_action_id_str'    => 'action-race',
            'row_action_status'    => Game::TURN_ACTION_PENDING,
            'active_action_id_str' => null,
            'achievement_claimed'  => 0,
            'trade_coins_gained'   => 0,
            'race_steps_advanced'  => 0,
            'race_steps_bonus'     => 0,
            'race_reward_pending'  => 0,
            'action_subaction_taken' => 0,
        ]);
    }

    /** Find a recorded notify->all by id (last one wins), or null. */
    function find_notify(Game $g, string $id, bool $private = false): ?array
    {
        $calls = $private ? $g->bga->notify->player : $g->bga->notify->all;
        // The two recorded shapes differ: `all` is [id, args] (id at index 0),
        // `player` is [playerId, id, args] (id at index 1).
        $idIndex = $private ? 1 : 0;
        $found = null;
        foreach ($calls as $n) {
            if ($n[$idIndex] === $id) {
                $found = $n;
            }
        }
        return $found;
    }

    /** The (player, track) -> [position, stack_order] from the wheel state. */
    function wheel_at(array $state, int $playerId, string $track): ?array
    {
        foreach ($state as $e) {
            if ((int) $e['player_id'] === $playerId && (string) $e['track'] === $track) {
                return [(int) $e['position'], (int) $e['stack_order']];
            }
        }
        return null;
    }

    /**
     * Push the acting player's wheel on a track to a given position (the in-memory
     * DB shape, the string-typed position), mirroring the inline "push to the
     * finish" in [10]. Used to set up a costly step: the step's Horse cost is the
     * position being left (Hippodrome::stepHorseCost), so placing the wheel at
     * position 2 / 4 / 6 makes the next advance cost 1 / 1 / 2 Horses.
     */
    function push_wheel(int $playerId, string $track, int $position): void
    {
        $id = 'wheel-' . $playerId . '-' . $track;
        foreach (Table::$hippodromeWheels as &$w) {
            if ($w['wheel_id_str'] === $id) {
                $w['position'] = (string) $position;
                break;
            }
        }
        unset($w);
    }

    echo "== Race action sub-action tests ==\n";

    // -----------------------------------------------------------------------
    // 1. getArgs carries the shared action args + `stepsRemaining` (= power,
    //    before any advance).
    // -----------------------------------------------------------------------
    echo "\n[1] RaceAction::getArgs carries the button gates (power / stepsRemaining)\n";

    // Power 1 (one Patrician in row 0, no Emperor).
    $g = make_game();
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    $args = (new RaceAction($g))->getArgs();
    assert_true($args['actionId'] === 'action-race', 'getArgs carries the active action id', $failures, $checks);
    assert_true($args['playerId'] === 1, 'getArgs carries the acting player', $failures, $checks);
    assert_true($args['power'] === 1, 'getArgs carries the Race power (1: one Patrician in row 0, no Emperor)', $failures, $checks);
    assert_true($args['stepsRemaining'] === 1, 'getArgs: all power is remaining before any advance (power 1 -> 1)', $failures, $checks);
    assert_true($args['subactionTaken'] === false, 'getArgs: no sub-action taken yet', $failures, $checks);

    // Power 2 (Emperor in row 0 too).
    $g = make_game();
    make_race_turn($g, true);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    $args = (new RaceAction($g))->getArgs();
    assert_true($args['power'] === 2, 'getArgs carries the Race power (2: Patrician + Emperor in row 0)', $failures, $checks);
    assert_true($args['stepsRemaining'] === 2, 'getArgs: all power is remaining before any advance (power 2 -> 2)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. actAdvanceWheel (power 1): advance one track one step, spend the step,
    //    emit wheelMoved (with the steps-remaining message) + raceChanged, mark
    //    the sub-action taken.
    // -----------------------------------------------------------------------
    echo "\n[2] actAdvanceWheel advances a track one step and spends a step\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    // The red wheel starts at position 0; after the advance it is at position 1.
    $before = $g->getWheelsState();
    $redBefore = wheel_at($before, 1, 'red');
    assert_true($redBefore !== null && $redBefore[0] === 0, 'the acting player red wheel starts at position 0', $failures, $checks);

    (new RaceAction($g))->actAdvanceWheel('red', 1);

    // The red wheel moved one step (0 -> 1) and is persisted (getWheelsState
    // reflects the UPDATE).
    $after = $g->getWheelsState();
    $redAfter = wheel_at($after, 1, 'red');
    assert_true($redAfter !== null && $redAfter[0] === 1, 'actAdvanceWheel moved the red wheel 0 -> 1', $failures, $checks);
    // An unrelated track is untouched.
    $blueAfter = wheel_at($after, 1, 'blue');
    assert_true($blueAfter !== null && $blueAfter[0] === 0, 'actAdvanceWheel does not touch another track (blue stays 0)', $failures, $checks);

    // The step is spent (the per-turn counter is now 1; stepsRemaining is 0).
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 1, 'actAdvanceWheel records one spent step (race_steps_advanced = 1)', $failures, $checks);
    assert_true((new RaceAction($g))->getArgs()['stepsRemaining'] === 0, 'stepsRemaining is 0 after spending the only power-1 step', $failures, $checks);

    // A (non-forfeit) sub-action has been taken (flips the Forfeit / End-Action
    // gate).
    assert_true($g->hasActionSubActionTaken(), 'actAdvanceWheel marks a sub-action taken', $failures, $checks);

    // The "wheelMoved" notification: the fresh full wheel state + a log message
    // naming the track and the steps remaining (the "message to the player").
    $wheelMoved = find_notify($g, 'wheelMoved');
    assert_true($wheelMoved !== null, 'actAdvanceWheel emits wheelMoved (board redraw)', $failures, $checks);
    $wm = $wheelMoved[1];
    assert_true((int) ($wm['playerId'] ?? 0) === 1, 'wheelMoved carries the acting player id', $failures, $checks);
    assert_true(($wm['track'] ?? '') === 'red', 'wheelMoved names the track advanced (red)', $failures, $checks);
    assert_true(array_key_exists('player_id', $wm) && array_key_exists('player_name', $wm),
        'wheelMoved carries the log keys (player_id + player_name)', $failures, $checks);
    // The fresh wheel state is the full set (all players x 3 tracks = 6 wheels),
    // so the front end can replace gamedatas.wheels wholesale.
    assert_true(is_array($wm['wheels'] ?? null) && count($wm['wheels'] ?? []) === 6,
        'wheelMoved carries the full fresh wheel state (6 wheels)', $failures, $checks);
    // The steps-remaining message: the power-1 step is now spent (0 remaining).
    assert_true(($wm['steps'] ?? '') === '0 steps remaining', 'wheelMoved message shows "0 steps remaining" after the power-1 step', $failures, $checks);

    // The "raceChanged" notification: the fresh button gates (the spent step
    // shrinks stepsRemaining; the subactionTaken gate flips).
    $raceChanged = find_notify($g, 'raceChanged');
    assert_true($raceChanged !== null, 'actAdvanceWheel emits raceChanged (button re-render)', $failures, $checks);
    assert_true((int) ($raceChanged[1]['playerId'] ?? 0) === 1, 'raceChanged carries the acting player id', $failures, $checks);
    assert_true((int) ($raceChanged[1]['stepsRemaining'] ?? -1) === 0, 'raceChanged re-checks stepsRemaining (0 after the power-1 step)', $failures, $checks);
    assert_true(($raceChanged[1]['subactionTaken'] ?? false) === true, 'raceChanged carries subactionTaken = true after the advance', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. The steps-remaining message is singular/plural and counts down: power 2
    //    -> first advance leaves 1 ("1 step remaining"), second leaves 0
    //    ("0 steps remaining").
    // -----------------------------------------------------------------------
    echo "\n[3] the steps-remaining message counts down (singular / plural)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    (new RaceAction($g))->actAdvanceWheel('red', 1);
    $wm = find_notify($g, 'wheelMoved');
    assert_true(($wm[1]['steps'] ?? '') === '1 step remaining', 'after the first of two steps the message is singular: "1 step remaining"', $failures, $checks);

    (new RaceAction($g))->actAdvanceWheel('blue', 1);
    $wm = find_notify($g, 'wheelMoved');
    assert_true(($wm[1]['steps'] ?? '') === '0 steps remaining', 'after the second step the message is "0 steps remaining"', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. Power 2, advance the SAME track twice (1 token, 2 steps): red 0 -> 1 -> 2.
    // -----------------------------------------------------------------------
    echo "\n[4] power 2 can advance one track twice (1 token, 2 steps)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g, true);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 1, 'first advance moves red 0 -> 1', $failures, $checks);
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 2, 'second advance moves red 1 -> 2 (2 steps on one token)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 2, 'two steps are recorded (race_steps_advanced = 2)', $failures, $checks);
    assert_true((new RaceAction($g))->getArgs()['stepsRemaining'] === 0, 'both steps are spent (stepsRemaining = 0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. Power 2, split across TWO tracks (2 tokens, 1 step each): red 0 -> 1 and
    //    blue 0 -> 1.
    // -----------------------------------------------------------------------
    echo "\n[5] power 2 can split across two tracks (2 tokens, 1 step each)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g, true);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    (new RaceAction($g))->actAdvanceWheel('red', 1);
    (new RaceAction($g))->actAdvanceWheel('white', 1);
    $state = $g->getWheelsState();
    assert_true(wheel_at($state, 1, 'red')[0] === 1, 'the split advances the red track once (0 -> 1)', $failures, $checks);
    assert_true(wheel_at($state, 1, 'white')[0] === 1, 'the split advances the white track once (0 -> 1)', $failures, $checks);
    assert_true(wheel_at($state, 1, 'blue')[0] === 0, 'the split leaves the blue track untouched (0)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 2, 'the split spends both steps (race_steps_advanced = 2)', $failures, $checks);

    // All three tracks are valid advance targets (red / blue / white).
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g, true);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('blue', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'blue')[0] === 1, 'the blue track is a valid advance target (0 -> 1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. No steps remaining: the last advance is rejected once all power is spent.
    // -----------------------------------------------------------------------
    echo "\n[6] a Race advance with no steps remaining is rejected\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // spends the only step
    assert_throws(static fn () => (new RaceAction($g))->actAdvanceWheel('blue', 1), 'a second advance with no steps remaining is rejected', $failures, $checks);
    // The rejected advance does not move any wheel.
    assert_true(wheel_at($g->getWheelsState(), 1, 'blue')[0] === 0, 'the rejected advance does not move the blue wheel', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. Guarded: the sub-actions throw when the active action is not the Race
    //    action; an unknown track throws.
    // -----------------------------------------------------------------------
    echo "\n[7] the sub-action is guarded (active action) and validates the track\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    // A turn in which TRADE (slot 6, row 2) is the active action, not the Race.
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 2); // column 0 (recruit), row 2 (trade)
    $g->setCurrentTurn([
        'player_id'            => 1,
        'patrician_col'        => 0,
        'patrician_row'        => 2,
        'col_action_id_str'    => 'action-recruit',
        'col_action_status'    => Game::TURN_ACTION_PENDING,
        'row_action_id_str'    => 'action-trade',
        'row_action_status'    => Game::TURN_ACTION_PENDING,
        'active_action_id_str' => null,
        'achievement_claimed'  => 0,
        'trade_coins_gained'   => 0,
        'race_steps_advanced'  => 0,
        'action_subaction_taken' => 0,
    ]);
    (new ForumTurn($g))->actPerformAction('action-trade', 1); // TRADE is active
    assert_throws(static fn () => (new RaceAction($g))->actAdvanceWheel('red', 1),
        'actAdvanceWheel rejects when another action (trade) is active', $failures, $checks);

    // An unknown track throws (even with the Race action active).
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_throws(static fn () => (new RaceAction($g))->actAdvanceWheel('green', 1),
        'actAdvanceWheel rejects an unknown track (green)', $failures, $checks);
    // The rejected advance did not spend a step.
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 0, 'the rejected unknown-track advance spends no step', $failures, $checks);

    // -----------------------------------------------------------------------
    // 8. The Forfeit / End-Action gate end-to-end for the Race action, plus the
    //    per-turn flag lifecycle.
    // -----------------------------------------------------------------------
    echo "\n[8] the End Action / Forfeit gate and the per-turn flag lifecycle\n";

    // A fresh Race action: End Action (actFinish) is NOT available yet, and
    // Forfeit IS.
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_true(!$g->hasActionSubActionTaken(), 'a fresh Race action starts with no sub-action taken', $failures, $checks);
    assert_throws(static fn () => (new RaceAction($g))->actFinish(1), 'End Action (actFinish) is rejected before any advance', $failures, $checks);

    // Taking an advance flips the gate: Forfeit now closes and End Action opens.
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true($g->hasActionSubActionTaken(), 'actAdvanceWheel marks a sub-action taken (opens End Action)', $failures, $checks);
    assert_throws(static fn () => (new RaceAction($g))->actForfeit(1), 'Forfeit (actForfeit) is rejected once an advance has been taken', $failures, $checks);
    $raceChanged = find_notify($g, 'raceChanged');
    assert_true($raceChanged !== null && ($raceChanged[1]['subactionTaken'] ?? false) === true,
        'the raceChanged notification carries subactionTaken = true after the advance', $failures, $checks);

    // End Action is now available: it completes the Race action and returns to the
    // turn (marking the row action performed, clearing the active action).
    $next = (new RaceAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'actFinish (End Action) returns ForumTurn', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PERFORMED, 'actFinish marks the Race action performed', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actFinish clears the active action', $failures, $checks);

    // A fresh turn (ForumTurn::onEnteringState with no turn in progress) starts
    // with the per-turn flags reset.
    $g = make_game();
    (new ForumTurn($g))->onEnteringState(1);
    $turn = $g->getCurrentTurn();
    assert_true(array_key_exists('race_steps_advanced', $turn), 'a fresh turn carries the race_steps_advanced flag', $failures, $checks);
    assert_true($turn['race_steps_advanced'] === 0, 'a fresh turn starts with the steps-advanced flag reset (0)', $failures, $checks);
    assert_true(array_key_exists('action_subaction_taken', $turn), 'a fresh turn carries the action_subaction_taken flag', $failures, $checks);
    assert_true($turn['action_subaction_taken'] === 0, 'a fresh turn starts with the sub-action flag reset (0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 9. Forfeit the Race action (no advance taken yet): +1 coin, mark the row
    //    action forfeited, emit resourcesChanged.
    // -----------------------------------------------------------------------
    echo "\n[9] Forfeit the Race action before any advance\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    $next = (new RaceAction($g))->actForfeit(1);
    assert_true($next === ForumTurn::class, 'actForfeit (Forfeit) returns ForumTurn', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'forfeiting the Race action gains 1 coin (0 -> 1)', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_FORFEITED, 'actForfeit marks the Race action forfeited', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actForfeit clears the active action', $failures, $checks);
    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null && (int) ($resourcesChanged[1]['coins'] ?? 0) === 1,
        'the forfeit emits resourcesChanged with the +1 coin', $failures, $checks);

    // -----------------------------------------------------------------------
    // 10. Game::advanceWheel persists the move (an hippodrome_wheel UPDATE) and
    //     getWheelsState reflects it; a wheel at the finish stays put (the step
    //     is still consumed by the caller).
    // -----------------------------------------------------------------------
    echo "\n[10] Game::advanceWheel persists the move; the finish clamps\n";

    // A single move persists the mover (an hippodrome_wheel UPDATE for it) and,
    // because the mover leaves position 0, also recomputes the stack of the wheel
    // left behind (player 2's red shifts to order 0) — so two UPDATEs are issued
    // and getWheelsState reflects both.
    $g = make_game();
    seed_wheels();
    Table::$queries = [];
    $g->advanceWheel(1, 'red');
    $updates = array_values(array_filter(
        Table::$queries,
        static fn (string $q) => (bool) preg_match('/UPDATE\s+hippodrome_wheel/i', $q)
    ));
    // The mover (wheel-1-red) is persisted to position 1.
    $moverUpdate = array_values(array_filter(
        $updates,
        static fn (string $q) => str_contains($q, "wheel_id_str = 'wheel-1-red'")
    ));
    assert_true(count($moverUpdate) === 1, 'a single advance issues an UPDATE for the moved wheel (wheel-1-red)', $failures, $checks);
    assert_true(
        (bool) preg_match('/SET\s+position\s*=\s*1\b/', $moverUpdate[0] ?? ''),
        'the UPDATE moves wheel-1-red to position 1',
        $failures,
        $checks
    );
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 1, 'getWheelsState reflects the persisted move (red at 1)', $failures, $checks);
    // The wheel left behind at position 0 (player 2's red) is recomputed to stack
    // order 0 and persisted too (the mover vacated the top of that stack).
    $left = wheel_at($g->getWheelsState(), 2, 'red');
    assert_true($left !== null && $left[0] === 0 && $left[1] === 0,
        'the wheel left behind at position 0 is recomputed to stack order 0', $failures, $checks);

    // A wheel already at the finish (position TRACK_POSITIONS - 1) stays put, but
    // the step is still spent (actAdvanceWheel consumes it regardless).
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_race_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    // Push the red wheel to the finish (position 7) directly via the store.
    foreach (Table::$hippodromeWheels as &$w) {
        if ($w['wheel_id_str'] === 'wheel-1-red') {
            $w['position'] = (string) (Hippodrome::TRACK_POSITIONS - 1);
        }
    }
    unset($w);
    $finishBefore = wheel_at($g->getWheelsState(), 1, 'red');
    assert_true($finishBefore[0] === Hippodrome::TRACK_POSITIONS - 1, 'the red wheel is at the finish before the advance', $failures, $checks);
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === Hippodrome::TRACK_POSITIONS - 1,
        'a wheel at the finish stays put (clamped)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 1,
        'a finish-clamped advance still spends the step', $failures, $checks);

    // -----------------------------------------------------------------------
    // 11. Hippodrome::advanceWheel (the single source of truth): the mover takes
    //     the top of the stack (order 0) when it lands on an occupied position,
    //     and the wheels it leaves behind / stacks onto shift in their stack.
    // -----------------------------------------------------------------------
    echo "\n[11] Hippodrome::advanceWheel recomputes the stack on a landing\n";

    // Player 1 (red, stack 0) at position 0 advances onto player 2 (red, stack 1)
    // at position 1: the mover takes order 0 (top), player 2 shifts to order 1.
    $wheels = [
        ['id' => 'wheel-1-red', 'player_id' => 1, 'track' => 'red', 'position' => 0, 'stack_order' => 0],
        ['id' => 'wheel-2-red', 'player_id' => 2, 'track' => 'red', 'position' => 1, 'stack_order' => 0],
    ];
    $out = Hippodrome::advanceWheel($wheels, 1, 'red');
    $byId = [];
    foreach ($out as $e) {
        $byId[$e['id']] = $e;
    }
    assert_true((int) $byId['wheel-1-red']['position'] === 1, 'the mover advances 0 -> 1 (landing on the occupied position)', $failures, $checks);
    assert_true((int) $byId['wheel-1-red']['stack_order'] === 0, 'the mover takes the top of the stack (order 0) on landing', $failures, $checks);
    assert_true((int) $byId['wheel-2-red']['stack_order'] === 1, 'the wheel under the mover shifts to order 1 (the bottom)', $failures, $checks);
    assert_true((int) $byId['wheel-2-red']['position'] === 1, 'the wheel under the mover keeps its position (1)', $failures, $checks);

    // An advance onto an empty position leaves the mover alone (stack 0) and
    // moves only it.
    $wheels = [
        ['id' => 'wheel-1-red', 'player_id' => 1, 'track' => 'red', 'position' => 2, 'stack_order' => 0],
        ['id' => 'wheel-2-red', 'player_id' => 2, 'track' => 'red', 'position' => 5, 'stack_order' => 0],
    ];
    $out = Hippodrome::advanceWheel($wheels, 1, 'red');
    $byId = [];
    foreach ($out as $e) {
        $byId[$e['id']] = $e;
    }
    assert_true((int) $byId['wheel-1-red']['position'] === 3, 'an advance onto an empty position moves only the mover (2 -> 3)', $failures, $checks);
    assert_true((int) $byId['wheel-1-red']['stack_order'] === 0, 'the mover keeps stack order 0 on an empty landing', $failures, $checks);
    assert_true((int) $byId['wheel-2-red']['position'] === 5, 'an unrelated wheel is untouched (stays 5)', $failures, $checks);

    // A wheel at the finish stays put (no-op), returning the input unchanged.
    $atFinish = [
        ['id' => 'wheel-1-red', 'player_id' => 1, 'track' => 'red', 'position' => Hippodrome::TRACK_POSITIONS - 1, 'stack_order' => 0],
    ];
    $out = Hippodrome::advanceWheel($atFinish, 1, 'red');
    assert_true((int) $out[0]['position'] === Hippodrome::TRACK_POSITIONS - 1, 'a wheel at the finish is a no-op (stays at the finish)', $failures, $checks);

    // Unknown track / a player with no wheel on the track throw.
    assert_throws(static fn () => Hippodrome::advanceWheel([], 1, 'green'), 'advanceWheel of an unknown track throws', $failures, $checks);
    assert_throws(static fn () => Hippodrome::advanceWheel($wheels, 9, 'red'), 'advanceWheel for a player with no wheel on the track throws', $failures, $checks);

    // -----------------------------------------------------------------------
    // 12. getArgs carries the available Artisans (the "Spend Artisan (+1 step)"
    //     button gate); stepsRemaining is still the power before any spend.
    // -----------------------------------------------------------------------
    echo "\n[12] RaceAction::getArgs carries the available Artisans\n";

    $g = make_game();
    Table::$playerResources = [1 => ['coins' => 0, 'artisans' => 2]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    $args = (new RaceAction($g))->getArgs();
    assert_true($args['artisans'] === 2, 'getArgs carries the available Artisans (2)', $failures, $checks);
    assert_true($args['stepsRemaining'] === 1, 'getArgs: stepsRemaining is the power before any Artisan spend (power 1 -> 1)', $failures, $checks);
    assert_true($args['subactionTaken'] === false, 'getArgs: no sub-action taken yet', $failures, $checks);

    // -----------------------------------------------------------------------
    // 13. actSpendArtisanForStep spends one Artisan (2 -> 1), raises the step
    //     budget by one (race_steps_bonus), marks the sub-action taken (Forfeit
    //     closes, End Action opens), and emits resourcesChanged + raceChanged.
    // -----------------------------------------------------------------------
    echo "\n[13] actSpendArtisanForStep spends an Artisan for an extra step\n";

    $g = make_game();
    Table::$playerResources = [1 => ['coins' => 0, 'artisans' => 2]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    // Before: 2 Artisans, 1 step remaining (the power), no sub-action taken.
    assert_true((int) $g->getArtisans(1) === 2, 'the player starts with 2 available Artisans', $failures, $checks);
    assert_true((new RaceAction($g))->getArgs()['stepsRemaining'] === 1, 'before the spend: 1 step remaining (the power)', $failures, $checks);
    assert_true(!$g->hasActionSubActionTaken(), 'before the spend: no sub-action taken', $failures, $checks);

    (new RaceAction($g))->actSpendArtisanForStep(1);

    // The Artisan is spent (2 -> 1) and the step budget is raised by one.
    assert_true((int) $g->getArtisans(1) === 1, 'actSpendArtisanForStep spends one Artisan (2 -> 1)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_bonus'] ?? 0) === 1, 'actSpendArtisanForStep records one bonus step (race_steps_bonus = 1)', $failures, $checks);
    assert_true((new RaceAction($g))->getArgs()['stepsRemaining'] === 2, 'after the spend: 2 steps remaining (power 1 + bonus 1)', $failures, $checks);

    // A (non-forfeit) sub-action has been taken: the Forfeit / End-Action gate
    // flips (Forfeit closes, End Action opens).
    assert_true($g->hasActionSubActionTaken(), 'actSpendArtisanForStep marks a sub-action taken', $failures, $checks);
    assert_throws(static fn () => (new RaceAction($g))->actForfeit(1),
        'Forfeit is rejected once an Artisan has been spent (a sub-action)', $failures, $checks);

    // The "resourcesChanged" notification: the player's fresh board row (the spent
    // Artisan) + the log keys (player_id + player_name, so the message names the
    // player).
    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null, 'actSpendArtisanForStep emits resourcesChanged (board redraw)', $failures, $checks);
    assert_true((int) ($resourcesChanged[1]['artisans'] ?? -1) === 1, 'resourcesChanged carries the spent Artisan count (2 -> 1)', $failures, $checks);
    assert_true(array_key_exists('player_id', $resourcesChanged[1]) && array_key_exists('player_name', $resourcesChanged[1]),
        'resourcesChanged carries the log keys (player_id + player_name)', $failures, $checks);

    // The "raceChanged" notification: the raised stepsRemaining, the new Artisan
    // count (the button re-gate) and the flipped sub-action gate.
    $raceChanged = find_notify($g, 'raceChanged');
    assert_true($raceChanged !== null, 'actSpendArtisanForStep emits raceChanged (button re-render)', $failures, $checks);
    assert_true((int) ($raceChanged[1]['stepsRemaining'] ?? -1) === 2, 'raceChanged re-checks stepsRemaining (2 after the spend)', $failures, $checks);
    assert_true((int) ($raceChanged[1]['artisans'] ?? -1) === 1, 'raceChanged carries the new Artisan count (2 -> 1, the button re-gate)', $failures, $checks);
    assert_true(($raceChanged[1]['subactionTaken'] ?? false) === true, 'raceChanged carries subactionTaken = true after the Artisan spend', $failures, $checks);

    // -----------------------------------------------------------------------
    // 14. The Artisan bonus is repeatable (one Artisan per step) and its steps
    //     can be advanced (power 2 + 2 Artisans = 4 steps; advance 2 -> 2 remain).
    // -----------------------------------------------------------------------
    echo "\n[14] the Artisan bonus is repeatable and its steps can be advanced\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'artisans' => 3]];
    make_race_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    // Spend 2 Artisans (3 -> 1): the step budget rises by 2 (power 2 + bonus 2 =
    // 4 steps).
    (new RaceAction($g))->actSpendArtisanForStep(1);
    (new RaceAction($g))->actSpendArtisanForStep(1);
    assert_true((int) $g->getArtisans(1) === 1, 'two Artisans are spent (3 -> 1)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_bonus'] ?? 0) === 2, 'two bonus steps are recorded (race_steps_bonus = 2)', $failures, $checks);
    assert_true((new RaceAction($g))->getArgs()['stepsRemaining'] === 4, 'stepsRemaining is power 2 + bonus 2 = 4', $failures, $checks);

    // Now advance with the (bonus) steps: red 0 -> 1 -> 2 (two of the four steps).
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 2, 'the bonus steps advance the red track (0 -> 2)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 2, 'two steps are advanced (race_steps_advanced = 2)', $failures, $checks);
    assert_true((new RaceAction($g))->getArgs()['stepsRemaining'] === 2, 'stepsRemaining is 4 - 2 advanced = 2', $failures, $checks);

    // -----------------------------------------------------------------------
    // 15. actSpendArtisanForStep is guarded: rejected with no available Artisans
    //     (and it takes no sub-action / records no bonus) and rejected when the
    //     Race action is not the active one.
    // -----------------------------------------------------------------------
    echo "\n[15] actSpendArtisanForStep is guarded (no Artisans; active action)\n";

    // No available Artisans: rejected; the step budget is unchanged and no
    // sub-action is taken (Forfeit is still available).
    $g = make_game();
    Table::$playerResources = [1 => ['coins' => 0, 'artisans' => 0]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_throws(static fn () => (new RaceAction($g))->actSpendArtisanForStep(1),
        'actSpendArtisanForStep is rejected with no available Artisans', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_bonus'] ?? 0) === 0, 'a rejected Artisan spend records no bonus step', $failures, $checks);
    assert_true(!$g->hasActionSubActionTaken(), 'a rejected Artisan spend takes no sub-action (Forfeit still available)', $failures, $checks);

    // The Race action is not the active one: rejected (a turn in which TRADE
    // (slot 6, row 2) is the active action, not the Race).
    $g = make_game();
    Table::$playerResources = [1 => ['coins' => 0, 'artisans' => 2]];
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 2); // column 0 (recruit), row 2 (trade)
    $g->setCurrentTurn([
        'player_id'            => 1,
        'patrician_col'        => 0,
        'patrician_row'        => 2,
        'col_action_id_str'    => 'action-recruit',
        'col_action_status'    => Game::TURN_ACTION_PENDING,
        'row_action_id_str'    => 'action-trade',
        'row_action_status'    => Game::TURN_ACTION_PENDING,
        'active_action_id_str' => null,
        'achievement_claimed'  => 0,
        'trade_coins_gained'   => 0,
        'race_steps_advanced'  => 0,
        'race_steps_bonus'     => 0,
        'action_subaction_taken' => 0,
    ]);
    (new ForumTurn($g))->actPerformAction('action-trade', 1); // TRADE is active
    assert_throws(static fn () => (new RaceAction($g))->actSpendArtisanForStep(1),
        'actSpendArtisanForStep is rejected when another action (trade) is active', $failures, $checks);
    assert_true((int) $g->getArtisans(1) === 2, 'a rejected Artisan spend does not spend an Artisan', $failures, $checks);

    // -----------------------------------------------------------------------
    // 16. A fresh turn (ForumTurn::onEnteringState -> newTurn) carries the
    //     race_steps_bonus flag, reset to 0 (it lives in the current turn).
    // -----------------------------------------------------------------------
    echo "\n[16] a fresh turn resets the Artisan-bonus flag\n";

    $g = make_game();
    (new ForumTurn($g))->onEnteringState(1);
    $turn = $g->getCurrentTurn();
    assert_true(array_key_exists('race_steps_bonus', $turn), 'a fresh turn carries the race_steps_bonus flag', $failures, $checks);
    assert_true($turn['race_steps_bonus'] === 0, 'a fresh turn starts with the Artisan-bonus flag reset (0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 17. After an Artisan spend the action is completed via End Action
    //     (actFinish); Forfeit is closed.
    // -----------------------------------------------------------------------
    echo "\n[17] after an Artisan spend the action completes via End Action\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'artisans' => 1]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actSpendArtisanForStep(1);
    // Forfeit is closed (a sub-action was taken); End Action is available.
    assert_throws(static fn () => (new RaceAction($g))->actForfeit(1),
        'Forfeit is closed after an Artisan spend', $failures, $checks);
    $next = (new RaceAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'actFinish (End Action) returns ForumTurn after an Artisan spend', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PERFORMED, 'actFinish marks the Race action performed', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actFinish clears the active action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 18. Hippodrome::stepHorseCost (the single source of truth for a step's
    //     Horse cost, rulebook p.12): the rulebook's step 1..8 is the 0-based
    //     position + 1, so "from step N to N+1" leaves position N-1 — the costs
    //     fall on the 0-based positions 2 (1 horse), 4 (1 horse) and 6 (2 horses);
    //     every other step is free.
    // -----------------------------------------------------------------------
    echo "\n[18] Hippodrome::stepHorseCost: the per-step Horse cost mapping\n";

    assert_true(Hippodrome::stepHorseCost(0) === 0, 'step 1 -> 2 (position 0) costs 0', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(1) === 0, 'step 2 -> 3 (position 1) costs 0', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(2) === 1, 'step 3 -> 4 (position 2) costs 1 horse', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(3) === 0, 'step 4 -> 5 (position 3) costs 0', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(4) === 1, 'step 5 -> 6 (position 4) costs 1 horse', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(5) === 0, 'step 6 -> 7 (position 5) costs 0', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(6) === 2, 'step 7 -> 8 (position 6) costs 2 horses', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(7) === 0, 'at the finish (position 7) the next step is a no-op (costs 0)', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(-1) === 0, 'a position below the start costs 0', $failures, $checks);
    assert_true(Hippodrome::stepHorseCost(8) === 0, 'a position beyond the finish costs 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 19. RaceAction::getArgs carries the Horse gate: the player's Horse count
    //     (`horses`) and the per-track cost of the NEXT step (`stepHorseCost`,
    //     read from each wheel's current position via Hippodrome::stepHorseCost).
    // -----------------------------------------------------------------------
    echo "\n[19] RaceAction::getArgs carries the Horse gate (horses + per-track stepHorseCost)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 3]];
    // The red wheel at position 2 -> its next step costs 1 horse; blue / white
    // stay at position 0 -> their next step is free.
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    $args = (new RaceAction($g))->getArgs();
    assert_true($args['horses'] === 3, 'getArgs carries the player Horse count (3)', $failures, $checks);
    assert_true(is_array($args['stepHorseCost'] ?? null), 'getArgs carries a per-track stepHorseCost map', $failures, $checks);
    assert_true($args['stepHorseCost']['red'] === 1, 'stepHorseCost: red at position 2 -> next step costs 1 horse', $failures, $checks);
    assert_true($args['stepHorseCost']['blue'] === 0, 'stepHorseCost: blue at position 0 -> next step costs 0', $failures, $checks);
    assert_true($args['stepHorseCost']['white'] === 0, 'stepHorseCost: white at position 0 -> next step costs 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 20. actAdvanceWheel deducts the Horses for a costly step (the position
    //     being left costs them), spends the step, marks the sub-action, and
    //     reflects the deduction on the player's board (resourcesChanged) + the
    //     fresh Horse gate (raceChanged re-gates the next step's cost).
    // -----------------------------------------------------------------------
    echo "\n[20] actAdvanceWheel deducts Horses for a costly step + redraws the board\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 3]];
    push_wheel(1, 'red', 2); // the next step (2 -> 3) costs 1 horse
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    (new RaceAction($g))->actAdvanceWheel('red', 1);

    // The wheel moved 2 -> 3 and the Horse was deducted (3 -> 2).
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 3, 'the costly advance moved the red wheel 2 -> 3', $failures, $checks);
    assert_true((int) $g->getGood(1, 'horse') === 2, 'the costly advance deducted 1 horse (3 -> 2)', $failures, $checks);
    // The step was spent and a sub-action was taken (the gate flips).
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 1, 'the costly advance spent a step', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'the costly advance marks a sub-action taken', $failures, $checks);
    // The "resourcesChanged" notification carries the reduced Horse count (the
    // board redraw) + the log keys (the message names the player).
    $rc = find_notify($g, 'resourcesChanged');
    assert_true($rc !== null, 'a costly advance emits resourcesChanged (the board redraw)', $failures, $checks);
    assert_true((int) ($rc[1]['horse'] ?? -1) === 2, 'resourcesChanged carries the reduced Horse count (2)', $failures, $checks);
    assert_true(array_key_exists('player_id', $rc[1]) && array_key_exists('player_name', $rc[1]),
        'resourcesChanged carries the log keys (player_id + player_name)', $failures, $checks);
    // The "raceChanged" carries the fresh Horse gate: the reduced count + the
    // re-gated per-track cost (red is now at position 3 -> its next step is free).
    $rcg = find_notify($g, 'raceChanged');
    assert_true((int) ($rcg[1]['horses'] ?? -1) === 2, 'raceChanged carries the reduced Horse count (2)', $failures, $checks);
    assert_true($rcg[1]['stepHorseCost']['red'] === 0, 'raceChanged re-gates: red at 3 -> next step costs 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 21. A step the player cannot afford is rejected: the wheel does not move,
    //     no step is spent, no Horse is deducted, and no sub-action is taken
    //     (Forfeit stays available). The guard reads the cost from the position
    //     being left (here position 6 -> the next step costs 2 Horses).
    // -----------------------------------------------------------------------
    echo "\n[21] actAdvanceWheel rejects a costly step the player cannot afford\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 0]]; // no Horses
    push_wheel(1, 'red', 6); // the next step (6 -> 7) costs 2 Horses
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    assert_throws(static fn () => (new RaceAction($g))->actAdvanceWheel('red', 1),
        'a costly step the player cannot afford is rejected', $failures, $checks);
    // Nothing changed: no move, no step, no deduction, no sub-action.
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 6, 'the rejected advance did not move the wheel (stays 6)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_steps_advanced'] ?? 0) === 0, 'the rejected advance spent no step', $failures, $checks);
    assert_true((int) $g->getGood(1, 'horse') === 0, 'the rejected advance deducted no horse', $failures, $checks);
    assert_true(!$g->hasActionSubActionTaken(), 'the rejected advance took no sub-action (Forfeit still available)', $failures, $checks);
    assert_true(find_notify($g, 'resourcesChanged') === null, 'a rejected advance emits no resourcesChanged', $failures, $checks);

    // -----------------------------------------------------------------------
    // 22. The 2-Horse step (rulebook step 7 -> 8, position 6 -> 7) deducts 2
    //     Horses at once (the step into the finish).
    // -----------------------------------------------------------------------
    echo "\n[22] the 2-Horse step (step 7 -> 8) deducts 2 Horses at once\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 2]];
    push_wheel(1, 'red', 6); // the next step (6 -> 7) costs 2 Horses
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    (new RaceAction($g))->actAdvanceWheel('red', 1);

    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 7, 'the 2-horse advance moved the red wheel 6 -> 7 (the finish)', $failures, $checks);
    assert_true((int) $g->getGood(1, 'horse') === 0, 'the 2-horse advance deducted 2 horses (2 -> 0)', $failures, $checks);
    $rc = find_notify($g, 'resourcesChanged');
    assert_true((int) ($rc[1]['horse'] ?? -1) === 0, 'resourcesChanged carries the reduced Horse count (0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 23. A free step (the position being left costs 0) deducts no Horses and
    //     emits no resourcesChanged (contrast to [20]: only a costly step
    //     redraws the player board).
    // -----------------------------------------------------------------------
    echo "\n[23] a free step (cost 0) deducts no Horses and emits no resourcesChanged\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 2]];
    // The red wheel at position 0 -> the next step (0 -> 1) costs 0.
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);

    (new RaceAction($g))->actAdvanceWheel('red', 1);

    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 1, 'the free advance moved the red wheel 0 -> 1', $failures, $checks);
    assert_true((int) $g->getGood(1, 'horse') === 2, 'a free step deducted no horse (stays 2)', $failures, $checks);
    assert_true(find_notify($g, 'resourcesChanged') === null, 'a free step emits no resourcesChanged (nothing deducted)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 24. Hippodrome::isRewardPosition / REWARD_POSITIONS (the single source of
    //     truth for the golden-wheel reward trigger, rulebook p.12): step 4
    //     (0-based position 3) and step 6 (position 5) are reward positions — the
    //     two "line crossings" whose entry costs a Horse; every other position is
    //     not.
    // -----------------------------------------------------------------------
    echo "\n[24] Hippodrome::isRewardPosition: step 4 (pos 3) and step 6 (pos 5) are reward positions\n";

    assert_true(Hippodrome::REWARD_POSITIONS === [3, 5], 'REWARD_POSITIONS is [3, 5] (step 4 and step 6, 0-based)', $failures, $checks);
    assert_true(Hippodrome::isRewardPosition(3) === true, 'position 3 (step 4) is a reward position', $failures, $checks);
    assert_true(Hippodrome::isRewardPosition(5) === true, 'position 5 (step 6) is a reward position', $failures, $checks);
    foreach ([0, 1, 2, 4, 6, 7] as $p) {
        assert_true(Hippodrome::isRewardPosition($p) === false, "position $p is not a reward position", $failures, $checks);
    }
    assert_true(Hippodrome::isRewardPosition(-1) === false, 'a position below the start is not a reward position', $failures, $checks);
    assert_true(Hippodrome::isRewardPosition(8) === false, 'a position beyond the finish is not a reward position', $failures, $checks);

    // -----------------------------------------------------------------------
    // 25. actAdvanceWheel sets the reward-pending flag when the wheel lands on a
    //     reward position (step 4 / step 6) and NOT on a non-reward position.
    // -----------------------------------------------------------------------
    echo "\n[25] actAdvanceWheel sets the reward-pending flag on a reward landing (not otherwise)\n";

    // Landing on step 4 (position 3): the flag is set. (2 -> 3 costs 1 horse.)
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 4]];
    Table::$playerColors = [1 => PURPLE];
    push_wheel(1, 'red', 2); // the next step (2 -> 3) costs 1 horse and lands on step 4
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'before the advance: no reward pending', $failures, $checks);
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 3, 'the advance moved the red wheel 2 -> 3 (step 4)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'landing on step 4 (position 3) sets the reward-pending flag', $failures, $checks);

    // Landing on step 6 (position 5): the flag is set too. (4 -> 5 costs 1 horse.)
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 4]];
    Table::$playerColors = [1 => PURPLE];
    push_wheel(1, 'red', 4); // the next step (4 -> 5) costs 1 horse and lands on step 6
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1);
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 5, 'the advance moved the red wheel 4 -> 5 (step 6)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'landing on step 6 (position 5) sets the reward-pending flag', $failures, $checks);

    // Landing on a NON-reward position (step 2, position 1; the wheel starts at 0):
    // the flag stays clear.
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 0, 'achievements' => 4]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // 0 -> 1 (step 2), free, not a reward
    assert_true(wheel_at($g->getWheelsState(), 1, 'red')[0] === 1, 'the advance moved the red wheel 0 -> 1 (step 2)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'landing on a non-reward position (step 2) does not set the flag', $failures, $checks);

    // -----------------------------------------------------------------------
    // 26. getArgs / raceChanged carry the golden-wheel-reward gate (rewardPending
    //     + the unclaimed-Achievement count, 7 - held).
    // -----------------------------------------------------------------------
    echo "\n[26] getArgs / raceChanged carry the reward-pending flag + the unclaimed count\n";

    // A fresh Race action (no reward yet): rewardPending false, unclaimed = 3 (7 - 4).
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 0, 'achievements' => 4]];
    Table::$playerColors = [1 => PURPLE];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    $args = (new RaceAction($g))->getArgs();
    assert_true(($args['rewardPending'] ?? true) === false, 'getArgs: no reward pending at the start', $failures, $checks);
    assert_true((int) ($args['unclaimed'] ?? -1) === 3, 'getArgs: the unclaimed count is 7 - 4 = 3', $failures, $checks);

    // After a reward landing: the raceChanged notification carries rewardPending
    // true + the unclaimed count.
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 4]];
    Table::$playerColors = [1 => PURPLE];
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    $rc = find_notify($g, 'raceChanged');
    assert_true(($rc[1]['rewardPending'] ?? false) === true, 'raceChanged: rewardPending true after a reward landing', $failures, $checks);
    assert_true((int) ($rc[1]['unclaimed'] ?? -1) === 3, 'raceChanged: the unclaimed count is 7 - 4 = 3', $failures, $checks);

    // -----------------------------------------------------------------------
    // 27. actClaimRaceRewardAchievement: take an unclaimed token (+1 held, -1
    //     unclaimed), clear the pending flag, mark a sub-action taken, and emit
    //     resourcesChanged (the player board) + unclaimedAchievementsChanged (the
    //     Hippodrome stacks) + raceChanged (rewardPending cleared).
    // -----------------------------------------------------------------------
    echo "\n[27] actClaimRaceRewardAchievement takes an unclaimed token (+1 held, -1 unclaimed)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 4]];
    Table::$playerColors = [1 => PURPLE];
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the advance left a reward pending', $failures, $checks);
    assert_true((int) $g->getAchievements(1) === 4, 'before the claim: 4 held achievements', $failures, $checks);

    (new RaceAction($g))->actClaimRaceRewardAchievement(1);

    // After: 5 held (so 2 unclaimed = 7 - 5), the flag cleared, a sub-action taken.
    assert_true((int) $g->getAchievements(1) === 5, 'the reward added 1 held achievement (4 -> 5)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'the reward cleared the pending flag', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'the reward marks a sub-action taken', $failures, $checks);

    // resourcesChanged: the player board (the held achievements 4 -> 5).
    $rc = find_notify($g, 'resourcesChanged');
    assert_true($rc !== null, 'the reward emits resourcesChanged (the player board redraw)', $failures, $checks);
    assert_true((int) ($rc[1]['achievements'] ?? -1) === 5, 'resourcesChanged carries the held achievements (5)', $failures, $checks);
    assert_true(array_key_exists('player_id', $rc[1]) && array_key_exists('player_name', $rc[1]),
        'resourcesChanged carries the log keys (player_id + player_name)', $failures, $checks);
    // unclaimedAchievementsChanged: the Hippodrome stacks (the unclaimed count 3 -> 2).
    $ua = find_notify($g, 'unclaimedAchievementsChanged');
    assert_true($ua !== null, 'the reward emits unclaimedAchievementsChanged (the Hippodrome redraw)', $failures, $checks);
    $uaState = $ua[1]['unclaimedAchievements'] ?? [];
    $uaP1 = null;
    foreach ($uaState as $e) {
        if ((int) $e['player_id'] === 1) {
            $uaP1 = $e;
        }
    }
    assert_true($uaP1 !== null && (int) $uaP1['count'] === 2,
        'unclaimedAchievementsChanged carries the reduced unclaimed count (7 - 5 = 2)', $failures, $checks);
    // raceChanged: rewardPending cleared + the reduced unclaimed count.
    $rcg = find_notify($g, 'raceChanged');
    assert_true(($rcg[1]['rewardPending'] ?? true) === false, 'raceChanged: rewardPending false after the claim', $failures, $checks);
    assert_true((int) ($rcg[1]['unclaimed'] ?? -1) === 2, 'raceChanged: the unclaimed count is 2 after the claim', $failures, $checks);

    // -----------------------------------------------------------------------
    // 28. actClaimRaceRewardInfluence: +1 Influence, clear the pending flag, mark
    //     a sub-action taken, and emit resourcesChanged (the player board) +
    //     raceChanged (rewardPending cleared).
    // -----------------------------------------------------------------------
    echo "\n[28] actClaimRaceRewardInfluence gains +1 Influence (clears the flag)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'influence' => 3]];
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the advance left a reward pending', $failures, $checks);
    assert_true((int) $g->getInfluence(1) === 3, 'before the claim: 3 Influence', $failures, $checks);

    (new RaceAction($g))->actClaimRaceRewardInfluence(1);

    // After: 4 Influence, the flag cleared, a sub-action taken, no coin overflow.
    assert_true((int) $g->getInfluence(1) === 4, 'the reward gained +1 Influence (3 -> 4)', $failures, $checks);
    assert_true((int) $g->getCoins(1) === 0, 'no coin overflow below the cap (0 coins)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'the reward cleared the pending flag', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'the reward marks a sub-action taken', $failures, $checks);
    $rc = find_notify($g, 'resourcesChanged');
    assert_true($rc !== null && (int) ($rc[1]['influence'] ?? -1) === 4, 'resourcesChanged carries the +1 Influence (4)', $failures, $checks);
    $rcg = find_notify($g, 'raceChanged');
    assert_true(($rcg[1]['rewardPending'] ?? true) === false, 'raceChanged: rewardPending false after the claim', $failures, $checks);

    // -----------------------------------------------------------------------
    // 29. The Influence reward applies the over-8-to-coins rule (PlayerBoard::
    //     splitInfluence): a player at 8 Influence gains a Coin instead of a 9th
    //     Influence point.
    // -----------------------------------------------------------------------
    echo "\n[29] the Influence reward over-8 overflow gives a Coin (Influence stays 8)\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'influence' => 8]];
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the advance left a reward pending', $failures, $checks);
    (new RaceAction($g))->actClaimRaceRewardInfluence(1);
    // Influence capped at 8; the overflow is 1 coin.
    assert_true((int) $g->getInfluence(1) === 8, 'Influence is capped at 8 (stays 8)', $failures, $checks);
    assert_true((int) $g->getCoins(1) === 1, 'the over-8 overflow is 1 coin (0 -> 1)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'the reward cleared the pending flag', $failures, $checks);
    $rc = find_notify($g, 'resourcesChanged');
    assert_true($rc !== null && (int) ($rc[1]['coins'] ?? -1) === 1, 'resourcesChanged carries the +1 coin (1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 30. actClaimRaceRewardAchievement is rejected with no unclaimed tokens (all
    //     7 held -> unclaimed 0); the Influence reward is still available. The
    //     choices are also guarded (requireRaceActive + reward pending).
    // -----------------------------------------------------------------------
    echo "\n[30] the reward choices are guarded (no unclaimed; no reward pending; active action)\n";

    // No unclaimed tokens (7 held -> 0 unclaimed): the Achievement claim is
    // rejected, but the Influence reward is still available.
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 7]]; // 0 unclaimed
    Table::$playerColors = [1 => PURPLE];
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the advance left a reward pending', $failures, $checks);
    assert_throws(static fn () => (new RaceAction($g))->actClaimRaceRewardAchievement(1),
        'actClaimRaceRewardAchievement is rejected with no unclaimed tokens', $failures, $checks);
    // The rejected claim changed nothing: still 7 held, the flag still pending.
    assert_true((int) $g->getAchievements(1) === 7, 'the rejected claim added no achievement (stays 7)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the rejected claim left the flag pending', $failures, $checks);
    // The Influence reward is still claimable (the flag is still pending).
    (new RaceAction($g))->actClaimRaceRewardInfluence(1);
    assert_true((int) $g->getInfluence(1) === 1, 'after the rejected achievement claim, the Influence reward is claimable (0 -> 1)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'the Influence reward cleared the pending flag', $failures, $checks);

    // No reward pending (nothing to claim): both choices rejected.
    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'achievements' => 4]];
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_throws(static fn () => (new RaceAction($g))->actClaimRaceRewardAchievement(1),
        'actClaimRaceRewardAchievement is rejected when no reward is pending', $failures, $checks);
    assert_throws(static fn () => (new RaceAction($g))->actClaimRaceRewardInfluence(1),
        'actClaimRaceRewardInfluence is rejected when no reward is pending', $failures, $checks);

    // A turn in which TRADE (slot 6, row 2) is the active action (not the Race):
    // the reward choices are rejected (requireRaceActive).
    $g = make_game();
    Table::$playerResources = [1 => ['coins' => 0, 'achievements' => 4]];
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 2); // column 0 (recruit), row 2 (trade)
    $g->setCurrentTurn([
        'player_id'            => 1,
        'patrician_col'        => 0,
        'patrician_row'        => 2,
        'col_action_id_str'    => 'action-recruit',
        'col_action_status'    => Game::TURN_ACTION_PENDING,
        'row_action_id_str'    => 'action-trade',
        'row_action_status'    => Game::TURN_ACTION_PENDING,
        'active_action_id_str' => null,
        'achievement_claimed'  => 0,
        'trade_coins_gained'   => 0,
        'race_steps_advanced'  => 0,
        'race_steps_bonus'     => 0,
        'race_reward_pending'  => 0,
        'action_subaction_taken' => 0,
    ]);
    (new ForumTurn($g))->actPerformAction('action-trade', 1); // TRADE is active
    assert_throws(static fn () => (new RaceAction($g))->actClaimRaceRewardAchievement(1),
        'actClaimRaceRewardAchievement is rejected when another action (trade) is active', $failures, $checks);
    assert_throws(static fn () => (new RaceAction($g))->actClaimRaceRewardInfluence(1),
        'actClaimRaceRewardInfluence is rejected when another action (trade) is active', $failures, $checks);

    // -----------------------------------------------------------------------
    // 31. A pending reward blocks a further advance AND an Artisan-spend (the
    //     reward must be claimed first — requireNoPendingReward); after it is
    //     resolved the advance re-opens.
    // -----------------------------------------------------------------------
    echo "\n[31] a pending reward blocks a further advance and an Artisan-spend\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 4, 'artisans' => 1]];
    push_wheel(1, 'red', 2);
    make_race_turn($g, true); // power 2 (so a second advance would have steps left)
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the advance left a reward pending', $failures, $checks);
    // A further advance is rejected (the reward must be claimed first).
    assert_throws(static fn () => (new RaceAction($g))->actAdvanceWheel('blue', 1),
        'a further advance is rejected while a reward is pending', $failures, $checks);
    // An Artisan-spend is rejected too.
    assert_throws(static fn () => (new RaceAction($g))->actSpendArtisanForStep(1),
        'an Artisan-spend is rejected while a reward is pending', $failures, $checks);
    // Nothing changed: the blue wheel stays at 0, the Artisan is unspent.
    assert_true(wheel_at($g->getWheelsState(), 1, 'blue')[0] === 0, 'the rejected advance did not move the blue wheel', $failures, $checks);
    assert_true((int) $g->getArtisans(1) === 1, 'the rejected Artisan-spend did not spend an Artisan', $failures, $checks);
    // After resolving the reward, the advance re-opens.
    (new RaceAction($g))->actClaimRaceRewardInfluence(1);
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 0, 'the reward cleared the pending flag', $failures, $checks);
    (new RaceAction($g))->actAdvanceWheel('blue', 1); // now allowed (free step 0 -> 1)
    assert_true(wheel_at($g->getWheelsState(), 1, 'blue')[0] === 1, 'after resolving the reward, the advance re-opens (blue 0 -> 1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 32. End Action (actFinish) is rejected while a reward is pending (the player
    //     must claim it before ending the action); after resolving it, End Action
    //     completes the action.
    // -----------------------------------------------------------------------
    echo "\n[32] End Action (actFinish) is rejected while a reward is pending\n";

    $g = make_game();
    seed_wheels();
    Table::$playerResources = [1 => ['coins' => 0, 'horse' => 1, 'achievements' => 4]];
    push_wheel(1, 'red', 2);
    make_race_turn($g);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    (new RaceAction($g))->actAdvanceWheel('red', 1); // lands on step 4 -> reward pending
    assert_true((int) ($g->getCurrentTurn()['race_reward_pending'] ?? 0) === 1, 'the advance left a reward pending', $failures, $checks);
    // End Action is rejected (the reward must be claimed first).
    assert_throws(static fn () => (new RaceAction($g))->actFinish(1),
        'End Action (actFinish) is rejected while a reward is pending', $failures, $checks);
    // After resolving the reward, End Action is available (a sub-action was taken).
    (new RaceAction($g))->actClaimRaceRewardInfluence(1);
    $next = (new RaceAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'after resolving the reward, End Action returns ForumTurn', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actFinish clears the active action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 33. A fresh turn (ForumTurn::newTurn) resets the reward-pending flag to 0
    //     (it lives in the current turn, like the other per-turn Race flags).
    // -----------------------------------------------------------------------
    echo "\n[33] a fresh turn resets the reward-pending flag\n";

    $g = make_game();
    (new ForumTurn($g))->onEnteringState(1);
    $turn = $g->getCurrentTurn();
    assert_true(array_key_exists('race_reward_pending', $turn), 'a fresh turn carries the race_reward_pending flag', $failures, $checks);
    assert_true($turn['race_reward_pending'] === 0, 'a fresh turn starts with the reward-pending flag reset (0)', $failures, $checks);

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
