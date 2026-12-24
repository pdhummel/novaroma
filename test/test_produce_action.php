<?php
/**
 * Test for the Produce action (rulebook p.13). The action lets the player, for
 * each power they have, perform one sub-action in any order (a power budget
 * shared by the two sub-actions). It covers:
 *
 *   - ProduceAction::getArgs carries the shared action args (action id / player
 *     / power / subactionTaken) plus the sub-action button gates: `powerRemaining`
 *     (power minus the powers already spent this action), `wheat` (afford the
 *     1-Wheat hire cost), `artisans` (the Available Artisan Area count) and
 *     `pendingReward` (a just-placed Artisan's choice reward, null while none is
 *     pending).
 *
 *   HIRE sub-action (actHireArtisan):
 *   - pay 1 Wheat and take a new Artisan from the general supply into the
 *     Available Artisan Area, spending ONE of the action's powers (the
 *     `produce_power_used` flag in the current turn). Emits "resourcesChanged"
 *     (the spent Wheat + the new Artisan, the board redraw, naming the player)
 *     and "produceChanged" (the fresh button gates). Repeatable while a power
 *     remains and a Wheat is held; once the power is spent the next hire throws
 *     ("no Produce power left").
 *   - The Available Artisan Area is NOT capped in play (rulebook p.13: "you may
 *     have any number of Artisans during the round"): a hire can grow the count
 *     past 3 (the cap of 3 is a Cleanup concern, PlayerBoard::clampArtisans).
 *   - The hire is guarded (requireProduceActive) and throws when the active
 *     action is not the Produce action; a hire with no Wheat to pay throws
 *     before spending anything (no Artisan added, no power spent).
 *
 *   PLACE sub-action (actPlaceArtisan):
 *   - move an Artisan from the Available Artisan Area into a cell of the 3x3
 *     Production Area, immediately collecting the column good + row good (a Coin
 *     for the coin row), plus 1 extra of each for every OTHER Artisan already in
 *     that row or column (the "+1 extra" bonus, multiplier 1 + otherArtisans),
 *     spending ONE of the action's powers and 1 Artisan. Emits "resourcesChanged"
 *     (the spent Artisan + the collected goods), "estateGridChanged" (the fresh
 *     9-cell grid, showing the placed Artisan) and "produceChanged" (the fresh
 *     button gates, incl. the pending reward).
 *   - Placement rules: a cell may not already hold an Artisan (occupancy); an
 *     Artisan may not go on an Animal Estate Tile unless the player has the Tamer
 *     Follower in their Follower Row (EstateTiles::requiresTamer / Game::
 *     hasTamerInRow); all guards run before any mutation (a rejected place
 *     changes nothing).
 *   - The active Estate Tile's reward is collected on top of the column/row
 *     reward: a resource reward (a Good / Coin / Influence — the production and
 *     4-Coin income tiles) is applied immediately; an action/choice reward (an
 *     action-like tile — build/recruit/hippodrome/sail — a goods-of-choice tile,
 *     or a conversion) is flagged PENDING (the `produce_pending_reward` turn flag,
 *     surfaced via getArgs / produceChanged) for the player to resolve (a later
 *     step); an Animal tile collects nothing (its score is end-game).
 *   - The two completions (inherited from ActionStateBase) are mutually exclusive
 *     (rulebook p.7: forfeit OR take sub-actions, not both): Forfeit (actForfeit)
 *     closes once a hire OR a place is taken (it throws after one); End Action
 *     (actFinish) opens only after a sub-action (it throws before one). The
 *     "produceChanged" notification carries the `subactionTaken` gate. A fresh
 *     turn resets the `produce_power_used` and `produce_pending_reward` flags.
 *
 * Stub approach mirrors test_trade_action.php: a minimal Table (in-memory player
 * resources + forum layout + emperor placement, plus the placement path's
 * estate_artisan and estate_tile layers and the Follower Row, for the Tamer
 * check), a recording notify (all + player) and globals store, then the real Game
 * / ForumArea / PlayerBoard / FollowerCards / Hippodrome / EstateTiles / ForumTurn
 * / ActionStateBase / ProduceAction are loaded and the state methods called
 * directly.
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
        /** @var array<int, array<string,int>> in-memory estate_artisan rows
         *  (the 3x3 Production Area's Artisan layer): player_id / grid_x / grid_y. */
        public static array $estateArtisan = [];
        /** @var array<int, array<string,mixed>> in-memory estate_tile rows
         *  (the 3x3 Production Area's tile layer): player_id / grid_x / grid_y /
         *  tile_id_str / tile_name / facing. */
        public static array $estateTile = [];
        /** @var array<int, array<string,mixed>> in-memory follower_deck rows that
         *  sit in a player's Follower Row (location 'row'): owner_player_id /
         *  follower_id_str (the Tamer check, followerRowCardIds). */
        public static array $followerRow = [];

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
            self::$estateArtisan = [];
            self::$estateTile = [];
            self::$followerRow = [];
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

            // ---- estate_artisan (the 3x3 Production Area's Artisan layer) ----

            // placeEstateArtisan: INSERT one (player_id, grid_x, grid_y) row.
            if (preg_match('/INSERT INTO\s+`?estate_artisan`?/i', $sql)) {
                $m = [];
                if (preg_match('/VALUES\s*\(\s*(-?\d+)\s*,\s*(-?\d+)\s*,\s*(-?\d+)\s*\)/i', $sql, $m)) {
                    self::$estateArtisan[] = [
                        'player_id' => (int) $m[1],
                        'grid_x'    => (int) $m[2],
                        'grid_y'    => (int) $m[3],
                    ];
                }
                return;
            }

            // isEstateArtisanCellOccupied: one row at (player_id, grid_x, grid_y).
            if (preg_match('/SELECT\s+`?id`?\s+FROM\s+`?estate_artisan`?/i', $sql)) {
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $gx = self::intOrNullFrom($sql, '`grid_x`\s*=\s*(\d+)');
                $gy = self::intOrNullFrom($sql, '`grid_y`\s*=\s*(\d+)');
                foreach (self::$estateArtisan as $a) {
                    if (($player === null || $a['player_id'] === $player)
                        && ($gx === null || $a['grid_x'] === $gx)
                        && ($gy === null || $a['grid_y'] === $gy)
                    ) {
                        return [['id' => 1]];
                    }
                }
                return [];
            }

            // countEstateArtisansInLine: COUNT(*) over (player_id, grid_x = col
            // OR grid_y = row) — the "+1 extra" bonus counts the other Artisans in
            // the same row or column.
            if (preg_match('/COUNT\(\*\)\s+AS\s+n\s+FROM\s+`?estate_artisan`?/i', $sql)) {
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $gx = self::intOrNullFrom($sql, '`grid_x`\s*=\s*(\d+)');
                $gy = self::intOrNullFrom($sql, '`grid_y`\s*=\s*(\d+)');
                $n = 0;
                foreach (self::$estateArtisan as $a) {
                    if ($player !== null && $a['player_id'] !== $player) {
                        continue;
                    }
                    // The WHERE is (grid_x = col OR grid_y = row): an Artisan
                    // counts if it shares the column OR the row.
                    if (($gx !== null && $a['grid_x'] === $gx)
                        || ($gy !== null && $a['grid_y'] === $gy)
                    ) {
                        $n++;
                    }
                }
                return [['n' => $n]];
            }

            // artisanCellKeys: all of a player's (grid_x, grid_y) cells.
            if (preg_match('/SELECT\s+`?grid_x`?,\s*`?grid_y`?\s+FROM\s+`?estate_artisan`?/i', $sql)) {
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $out = [];
                foreach (self::$estateArtisan as $a) {
                    if ($player !== null && $a['player_id'] !== $player) {
                        continue;
                    }
                    $out[] = ['grid_x' => $a['grid_x'], 'grid_y' => $a['grid_y']];
                }
                return $out;
            }

            // ---- estate_tile (the 3x3 Production Area's tile layer) ----------

            // getEstateTile: one cell's (tile_id_str, facing) at
            // (player_id, grid_x, grid_y). (Matched before the wider getEstateGrid
            // read below — its SELECT leads with tile_id_str, facing.)
            if (preg_match('/SELECT\s+`?tile_id_str`?,\s*`?facing`?\s+FROM\s+`?estate_tile`?/i', $sql)) {
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $gx = self::intOrNullFrom($sql, '`grid_x`\s*=\s*(\d+)');
                $gy = self::intOrNullFrom($sql, '`grid_y`\s*=\s*(\d+)');
                foreach (self::$estateTile as $t) {
                    if (($player === null || $t['player_id'] === $player)
                        && ($gx === null || $t['grid_x'] === $gx)
                        && ($gy === null || $t['grid_y'] === $gy)
                    ) {
                        return [
                            ['tile_id_str' => $t['tile_id_str'], 'facing' => $t['facing']],
                        ];
                    }
                }
                return [];
            }

            // getEstateGrid: all of a player's cells (grid_x, grid_y,
            // tile_id_str, tile_name, facing), ordered by (grid_y, grid_x).
            if (preg_match('/SELECT\s+`?grid_x`?,\s*`?grid_y`?,\s*`?tile_id_str`?\s+FROM\s+`?estate_tile`?/i', $sql)) {
                $player = self::intOrNullFrom($sql, '`player_id`\s*=\s*(\d+)');
                $out = [];
                foreach (self::$estateTile as $t) {
                    if ($player !== null && $t['player_id'] !== $player) {
                        continue;
                    }
                    $out[] = [
                        'grid_x'      => $t['grid_x'],
                        'grid_y'      => $t['grid_y'],
                        'tile_id_str' => $t['tile_id_str'],
                        'tile_name'   => $t['tile_name'] ?? '',
                        'facing'      => $t['facing'] ?? 0,
                    ];
                }
                return $out;
            }

            // ---- follower_deck (the Follower Row, for the Tamer check) -------
            // followerRowCardIds: the row's follower_id_str, in slot order.
            if (preg_match('/SELECT\s+`?follower_id_str`?\s+FROM\s+`?follower_deck`?/i', $sql)) {
                $player = self::intOrNullFrom($sql, 'owner_player_id\s*=\s*(\d+)');
                $out = [];
                foreach (self::$followerRow as $f) {
                    if ($player !== null && $f['owner_player_id'] !== $player) {
                        continue;
                    }
                    $out[] = ['follower_id_str' => $f['follower_id_str']];
                }
                return $out;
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
    // EstateTiles is needed by the placement path: collectProduceArtisanRewards
    // (estateTilePlacementReward) and getEstateGrid (estateGridCellSprite) look up
    // the placed tile's definition in the catalog, and actPlaceArtisan guards the
    // Animal-tile placement with EstateTiles::requiresTamer.
    require __DIR__ . '/../modules/php/EstateTiles.php';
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

    echo "== Produce action (hire + place) sub-action tests ==\n";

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
    // 9. actPlaceArtisan (no tile): place 1 Artisan in the Production Area,
    //    collecting the column + row reward (multiplier 1 with no other Artisan
    //    in the line), spending 1 Artisan from the Available Area and 1 power,
    //    and emitting resourcesChanged + estateGridChanged + produceChanged.
    // -----------------------------------------------------------------------
    echo "\n[9] actPlaceArtisan places an Artisan and collects the column + row reward\n";

    // Grid: column 0/1/2 = stone/wood/wheat; row 0/1/2 = coin/wine/horse.
    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 0, 'horse' => 0, 'artisans' => 1]];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    // Place at (col 2 = wheat, row 2 = horse): otherArtisans = 0 -> multiplier 1.
    (new ProduceAction($g))->actPlaceArtisan(2, 2, 1);

    // The column good (wheat) and the row good (horse) are each collected once.
    assert_true($g->getGood(1, 'wheat') === 1, 'placement collects 1 of the column good (wheat)', $failures, $checks);
    assert_true($g->getGood(1, 'horse') === 1, 'placement collects 1 of the row good (horse)', $failures, $checks);
    // The Artisan moves from the Available Area into the grid (1 -> 0).
    assert_true($g->getArtisans(1) === 0, 'the Artisan leaves the Available Area (1 -> 0)', $failures, $checks);
    // The cell now holds an Artisan (the occupancy layer).
    assert_true($g->isEstateArtisanCellOccupied(1, 2, 2) === true, 'the placed cell holds an Artisan', $failures, $checks);
    // One power is spent (the budget shared with the hire).
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 1, 'a placement spends one power (produce_power_used = 1)', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'a placement marks a sub-action taken', $failures, $checks);
    // No tile on the cell -> no pending reward.
    assert_true((new ProduceAction($g))->getArgs()['pendingReward'] === null, 'a placement on an empty cell leaves no pending reward', $failures, $checks);

    // Three in-state notifications (BGA does not re-run onEnteringState): the
    // board redraw (resourcesChanged), the grid redraw (estateGridChanged) and
    // the button re-render (produceChanged).
    assert_true(find_notify($g, 'resourcesChanged') !== null, 'a placement emits resourcesChanged (board redraw)', $failures, $checks);
    $gridNotif = find_notify($g, 'estateGridChanged');
    assert_true($gridNotif !== null, 'a placement emits estateGridChanged (grid redraw)', $failures, $checks);
    $eg = $gridNotif[1];
    assert_true((int) ($eg['playerId'] ?? 0) === 1, 'estateGridChanged carries the acting player (FE key)', $failures, $checks);
    assert_true((int) ($eg['col'] ?? -1) === 2 && (int) ($eg['row'] ?? -1) === 2, 'estateGridChanged carries the placed cell (2,2)', $failures, $checks);
    assert_true(is_array($eg['grid'] ?? null) && count($eg['grid']) === 9, 'estateGridChanged carries the fresh 9-cell grid', $failures, $checks);
    // The fresh grid marks the just-placed cell as holding an Artisan.
    $cell = null;
    foreach ($eg['grid'] as $c) {
        if (($c['col'] ?? -1) === 2 && ($c['row'] ?? -1) === 2) {
            $cell = $c;
        }
    }
    assert_true($cell !== null && ($cell['artisan'] ?? false) === true, 'the fresh grid marks cell (2,2) as holding an Artisan', $failures, $checks);
    assert_true(find_notify($g, 'produceChanged') !== null, 'a placement emits produceChanged (button re-render)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 10. The "+1 extra" bonus per OTHER Artisan in the same ROW (rulebook p.13:
    //     "collect 1 extra Good from the row and column ... for every other
    //     Artisan already present in that row or column").
    // -----------------------------------------------------------------------
    echo "\n[10] the +1 extra bonus per other Artisan in the same row\n";

    $g = make_game();
    Table::$playerResources = [1 => ['stone' => 0, 'wood' => 0, 'coins' => 0, 'artisans' => 2]];
    make_produce_turn($g, true); // power 2 (Patrician + Emperor in column 2)
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    // First placement at (col 0 = stone, row 0 = coin): 1 stone + 1 coin.
    (new ProduceAction($g))->actPlaceArtisan(0, 0, 1);
    assert_true($g->getGood(1, 'stone') === 1, 'first placement: 1 stone (column)', $failures, $checks);
    assert_true($g->getCoins(1) === 1, 'first placement: 1 coin (row)', $failures, $checks);

    // Second placement at (col 1 = wood, row 0 = coin): the first Artisan shares
    // the ROW (row 0), so otherArtisans = 1 -> multiplier 2 -> 2 wood + 2 coin.
    (new ProduceAction($g))->actPlaceArtisan(1, 0, 1);
    assert_true($g->getGood(1, 'wood') === 2, 'second placement: 2 wood (1 + 1 extra for the other Artisan in the row)', $failures, $checks);
    assert_true($g->getCoins(1) === 3, 'second placement: 2 more coins (1 + 1 extra) -> 3 total', $failures, $checks);
    assert_true($g->getArtisans(1) === 0, 'both Artisans are placed (2 -> 0)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 2, 'two powers are spent (produce_power_used = 2)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 11. The "+1 extra" bonus per OTHER Artisan in the same COLUMN (the other
    //     arm of the same rule).
    // -----------------------------------------------------------------------
    echo "\n[11] the +1 extra bonus per other Artisan in the same column\n";

    $g = make_game();
    Table::$playerResources = [1 => ['stone' => 0, 'wine' => 0, 'coins' => 0, 'artisans' => 2]];
    make_produce_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    // First placement at (col 0 = stone, row 0 = coin): 1 stone + 1 coin.
    (new ProduceAction($g))->actPlaceArtisan(0, 0, 1);

    // Second placement at (col 0 = stone, row 1 = wine): the first Artisan shares
    // the COLUMN (col 0), so otherArtisans = 1 -> multiplier 2 -> 2 stone + 2 wine.
    (new ProduceAction($g))->actPlaceArtisan(0, 1, 1);
    assert_true($g->getGood(1, 'stone') === 3, 'second placement: 2 more stone (1 + 1 extra for the other Artisan in the column) -> 3 total', $failures, $checks);
    assert_true($g->getGood(1, 'wine') === 2, 'second placement: 2 wine (1 + 1 extra)', $failures, $checks);
    assert_true($g->getArtisans(1) === 0, 'both Artisans are placed (2 -> 0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 12. The occupancy rule: a cell already holding an Artisan cannot receive
    //     another; a rejected placement changes nothing.
    // -----------------------------------------------------------------------
    echo "\n[12] a cell already holding an Artisan rejects a second (occupancy)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 0, 'horse' => 0, 'artisans' => 2]];
    make_produce_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    (new ProduceAction($g))->actPlaceArtisan(2, 2, 1); // first placement, succeeds
    assert_true($g->isEstateArtisanCellOccupied(1, 2, 2) === true, 'the first placement occupies the cell', $failures, $checks);
    assert_true($g->getArtisans(1) === 1, 'one Artisan remains after the first placement', $failures, $checks);

    // A second placement on the same cell throws (the occupancy rule) and changes
    // nothing (no Artisan spent, no power spent).
    $artisansBefore = $g->getArtisans(1);
    $powerBefore = (int) ($g->getCurrentTurn()['produce_power_used'] ?? 0);
    assert_throws(
        static fn () => (new ProduceAction($g))->actPlaceArtisan(2, 2, 1),
        'a second placement on an occupied cell throws (occupancy rule)',
        $failures, $checks
    );
    assert_true($g->getArtisans(1) === $artisansBefore, 'a rejected (occupied) placement spends no Artisan', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === $powerBefore, 'a rejected (occupied) placement spends no power', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 1, 'a rejected (occupied) placement collects no goods', $failures, $checks);

    // -----------------------------------------------------------------------
    // 13. An Artisan may go on an Animal Estate Tile only if the player has the
    //     Tamer Follower in their Follower Row (rulebook p.13 / p.20).
    // -----------------------------------------------------------------------
    echo "\n[13] an Animal tile requires the Tamer in the Follower Row\n";

    // (a) Without the Tamer: the placement throws and changes nothing.
    $g = make_game();
    Table::$playerResources = [1 => ['stone' => 0, 'coins' => 0, 'artisans' => 1]];
    Table::$estateTile = [
        ['player_id' => 1, 'grid_x' => 0, 'grid_y' => 0, 'tile_id_str' => 'estate-basic-bear', 'tile_name' => 'Bear', 'facing' => 0],
    ];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    assert_true($g->hasTamerInRow(1) === false, 'no Tamer in the Follower Row', $failures, $checks);
    assert_throws(
        static fn () => (new ProduceAction($g))->actPlaceArtisan(0, 0, 1),
        'placing on an Animal tile without the Tamer throws',
        $failures, $checks
    );
    assert_true($g->getArtisans(1) === 1, 'a rejected (no-Tamer) placement spends no Artisan', $failures, $checks);
    assert_true($g->isEstateArtisanCellOccupied(1, 0, 0) === false, 'a rejected (no-Tamer) placement places no Artisan', $failures, $checks);

    // (b) With the Tamer: the placement succeeds; the Animal tile collects no
    // reward (its score is end-game), but the column + row reward is collected.
    $g = make_game();
    Table::$playerResources = [1 => ['stone' => 0, 'coins' => 0, 'artisans' => 1]];
    Table::$estateTile = [
        ['player_id' => 1, 'grid_x' => 0, 'grid_y' => 0, 'tile_id_str' => 'estate-basic-bear', 'tile_name' => 'Bear', 'facing' => 0],
    ];
    Table::$followerRow = [
        ['owner_player_id' => 1, 'follower_id_str' => 'follower-tamer'],
    ];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    assert_true($g->hasTamerInRow(1) === true, 'the Tamer is in the Follower Row', $failures, $checks);
    (new ProduceAction($g))->actPlaceArtisan(0, 0, 1);
    assert_true($g->isEstateArtisanCellOccupied(1, 0, 0) === true, 'with the Tamer, the Artisan is placed on the Animal tile', $failures, $checks);
    assert_true($g->getGood(1, 'stone') === 1, 'the column good (stone) is still collected on an Animal tile', $failures, $checks);
    assert_true($g->getCoins(1) === 1, 'the row coin is still collected on an Animal tile', $failures, $checks);
    assert_true($g->getArtisans(1) === 0, 'the Artisan is spent (1 -> 0)', $failures, $checks);
    // An Animal tile collects no reward (its score is end-game) -> not pending.
    assert_true((new ProduceAction($g))->getArgs()['pendingReward'] === null, 'an Animal tile collects no reward (not pending)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 14. A PRODUCTION tile adds its reward on top of the column + row reward.
    // -----------------------------------------------------------------------
    echo "\n[14] a production tile adds its reward on top of the row + column reward\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 0, 'horse' => 0, 'artisans' => 1]];
    Table::$estateTile = [
        ['player_id' => 1, 'grid_x' => 2, 'grid_y' => 2, 'tile_id_str' => 'estate-basic-horse-0', 'tile_name' => 'Horse', 'facing' => 0],
    ];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actPlaceArtisan(2, 2, 1);
    // col 2 = wheat -> 1 wheat; row 2 = horse -> 1 horse; the Horse production tile
    // -> +1 horse. Total: wheat 1, horse 2.
    assert_true($g->getGood(1, 'wheat') === 1, 'the column good (wheat) is collected', $failures, $checks);
    assert_true($g->getGood(1, 'horse') === 2, 'the row good (horse) + the Horse tile (1 + 1) = 2 horse', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['pendingReward'] === null, 'a production (resource) tile is not pending', $failures, $checks);

    // -----------------------------------------------------------------------
    // 15. The 4-Coin INCOME tile adds its Coins (a resource) on top of the
    //     column + row reward.
    // -----------------------------------------------------------------------
    echo "\n[15] the 4-Coin income tile adds its Coins (a resource)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wood' => 0, 'wine' => 0, 'coins' => 0, 'artisans' => 1]];
    Table::$estateTile = [
        ['player_id' => 1, 'grid_x' => 1, 'grid_y' => 1, 'tile_id_str' => 'estate-special-income-coins', 'tile_name' => 'Income: 4 Coins', 'facing' => 0],
    ];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actPlaceArtisan(1, 1, 1);
    // col 1 = wood -> 1 wood; row 1 = wine -> 1 wine; the 4-Coin income tile -> +4
    // coins.
    assert_true($g->getGood(1, 'wood') === 1, 'the column good (wood) is collected', $failures, $checks);
    assert_true($g->getGood(1, 'wine') === 1, 'the row good (wine) is collected', $failures, $checks);
    assert_true($g->getCoins(1) === 4, 'the 4-Coin income tile adds 4 coins', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['pendingReward'] === null, 'a 4-Coin income (resource) tile is not pending', $failures, $checks);

    // -----------------------------------------------------------------------
    // 16. An ACTION-LIKE tile (Build) is NOT a collectable resource: its reward
    //     is a choice the player makes, so it is flagged PENDING (not applied),
    //     while the column + row reward is still collected. The pending reward is
    //     surfaced via getArgs AND the produceChanged notification.
    // -----------------------------------------------------------------------
    echo "\n[16] an action-like (Build) tile flags a PENDING reward (not applied)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wood' => 0, 'wine' => 0, 'artisans' => 1]];
    Table::$estateTile = [
        ['player_id' => 1, 'grid_x' => 1, 'grid_y' => 1, 'tile_id_str' => 'estate-special-build', 'tile_name' => 'Build', 'facing' => 0],
    ];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actPlaceArtisan(1, 1, 1);

    // The column + row reward is still collected (the tile's action is not).
    assert_true($g->getGood(1, 'wood') === 1, 'the column good (wood) is collected even with an action-like tile', $failures, $checks);
    assert_true($g->getGood(1, 'wine') === 1, 'the row good (wine) is collected even with an action-like tile', $failures, $checks);
    // The Build action itself is NOT performed (no building block placed here —
    // the reward is pending the player's resolution, a later step).
    $pending = (new ProduceAction($g))->getArgs()['pendingReward'];
    assert_true(is_array($pending), 'getArgs surfaces the pending reward after an action-like placement', $failures, $checks);
    assert_true(($pending['tile_id_str'] ?? null) === 'estate-special-build', 'the pending reward names the Build tile', $failures, $checks);
    assert_true(($pending['type'] ?? null) === 'action', 'the pending reward is an action (not a collectable resource)', $failures, $checks);
    assert_true(($pending['reward']['action'] ?? null) === 'build', 'the pending reward describes the Build action to resolve', $failures, $checks);
    // The produceChanged notification carries the same pending reward (so the
    // front end opens the "resolve reward" control).
    $pc = find_notify($g, 'produceChanged');
    assert_true($pc !== null, 'the action-like placement emits produceChanged', $failures, $checks);
    assert_true(is_array($pc[1]['pendingReward'] ?? null), 'produceChanged carries the pending reward', $failures, $checks);
    assert_true(($pc[1]['pendingReward']['tile_id_str'] ?? null) === 'estate-special-build', 'produceChanged names the Build tile in the pending reward', $failures, $checks);
    // The grid still shows the placed Artisan.
    assert_true($g->isEstateArtisanCellOccupied(1, 1, 1) === true, 'the Artisan is placed even though its tile reward is pending', $failures, $checks);

    // -----------------------------------------------------------------------
    // 17. The Forfeit / End-Action gate flips on a placement (a placement is a
    //     non-forfeit sub-action, like a hire): End Action opens only after a
    //     placement; Forfeit closes once a placement is taken.
    // -----------------------------------------------------------------------
    echo "\n[17] the Forfeit / End-Action gate flips on a placement\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 0, 'horse' => 0, 'artisans' => 1]];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    // Before a placement: End Action (actFinish) throws (no sub-action taken).
    assert_throws(
        static fn () => (new ProduceAction($g))->actFinish(1),
        'End Action throws before any sub-action (a fresh action)',
        $failures, $checks
    );

    (new ProduceAction($g))->actPlaceArtisan(2, 2, 1);

    // After a placement: Forfeit throws (you may not forfeit after acting); End
    // Action (actFinish) now succeeds (returns to ForumTurn).
    assert_throws(
        static fn () => (new ProduceAction($g))->actForfeit(1),
        'Forfeit throws after a placement (a sub-action was taken)',
        $failures, $checks
    );
    $next = (new ProduceAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'End Action (actFinish) returns to ForumTurn after a placement', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'End Action clears the active action', $failures, $checks);
    assert_true(($g->getCurrentTurn()['col_action_status'] ?? null) === Game::TURN_ACTION_PERFORMED, 'End Action marks the Produce (column) action performed', $failures, $checks);

    // -----------------------------------------------------------------------
    // 18. The power budget is SHARED by the hire and the place sub-actions
    //     (rulebook p.13: "You may perform this action once for each power you
    //     have ... in any order"): power 2 -> hire 1 then place 1 (or any mix).
    // -----------------------------------------------------------------------
    echo "\n[18] the power budget is shared by hire and place (power 2 -> hire 1 + place 1)\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 2, 'horse' => 0, 'artisans' => 1]];
    make_produce_turn($g, true); // power 2
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    // First sub-action: hire (spends 1 Wheat + 1 power).
    (new ProduceAction($g))->actHireArtisan(1);
    assert_true($g->getGood(1, 'wheat') === 1, 'the hire spends 1 Wheat (2 -> 1)', $failures, $checks);
    assert_true($g->getArtisans(1) === 2, 'the hire adds 1 Artisan (1 -> 2)', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 1, 'after the hire, 1 power remains (of 2)', $failures, $checks);

    // Second sub-action: place the just-hired Artisan (spends 1 Artisan + 1 power).
    (new ProduceAction($g))->actPlaceArtisan(2, 2, 1);
    assert_true($g->getArtisans(1) === 1, 'the place spends the Artisan (2 -> 1)', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 2, 'the place collects the column good (wheat 1 -> 2)', $failures, $checks);
    assert_true($g->getGood(1, 'horse') === 1, 'the place collects the row good (horse 0 -> 1)', $failures, $checks);
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 2, 'both powers are spent (produce_power_used = 2)', $failures, $checks);
    assert_true((new ProduceAction($g))->getArgs()['powerRemaining'] === 0, 'no power remains (powerRemaining = 0)', $failures, $checks);

    // A third sub-action of either kind throws: no power left.
    assert_throws(
        static fn () => (new ProduceAction($g))->actPlaceArtisan(0, 0, 1),
        'a third place throws when no power remains',
        $failures, $checks
    );
    assert_throws(
        static fn () => (new ProduceAction($g))->actHireArtisan(1),
        'a third hire throws when no power remains',
        $failures, $checks
    );
    assert_true($g->getArtisans(1) === 1, 'a rejected (no-power) sub-action changes nothing (artisans still 1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 19. A placement with no Artisan to place throws before spending anything
    //     (no power spent, no notification, no Artisan placed) — the guards run
    //     before any mutation.
    // -----------------------------------------------------------------------
    echo "\n[19] a placement with no Artisan to place throws and changes nothing\n";

    $g = make_game();
    Table::$playerResources = [1 => ['wheat' => 0, 'horse' => 0, 'artisans' => 0]];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);

    assert_throws(
        static fn () => (new ProduceAction($g))->actPlaceArtisan(2, 2, 1),
        'a placement with no Artisan throws',
        $failures, $checks
    );
    assert_true((int) ($g->getCurrentTurn()['produce_power_used'] ?? 0) === 0, 'a rejected (no-artisan) placement spends no power', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 0, 'a rejected (no-artisan) placement collects no goods', $failures, $checks);
    assert_true(find_notify($g, 'estateGridChanged') === null, 'a rejected (no-artisan) placement emits no estateGridChanged', $failures, $checks);
    assert_true(find_notify($g, 'produceChanged') === null, 'a rejected (no-artisan) placement emits no produceChanged', $failures, $checks);

    // -----------------------------------------------------------------------
    // 20. The per-turn produce_pending_reward flag: a fresh turn (newTurn) resets
    //     it to null (it lives in the current turn, like produce_power_used).
    // -----------------------------------------------------------------------
    echo "\n[20] a fresh turn resets the produce_pending_reward flag\n";

    // A fresh turn (ForumTurn::onEnteringState -> newTurn) carries the flag,
    // reset to null (no pending reward at the start of a turn).
    $g = make_game();
    (new ForumTurn($g))->onEnteringState(1);
    $turn = $g->getCurrentTurn();
    assert_true(array_key_exists('produce_pending_reward', $turn), 'a fresh turn carries the produce_pending_reward flag', $failures, $checks);
    assert_true($turn['produce_pending_reward'] === null, 'a fresh turn starts with no pending reward (null)', $failures, $checks);

    // Once a placement leaves a reward pending, a mid-action refresh (re-reading
    // the turn) still sees it: the flag lives in the current turn.
    $g = make_game();
    Table::$playerResources = [1 => ['wood' => 0, 'wine' => 0, 'artisans' => 1]];
    Table::$estateTile = [
        ['player_id' => 1, 'grid_x' => 1, 'grid_y' => 1, 'tile_id_str' => 'estate-special-build', 'tile_name' => 'Build', 'facing' => 0],
    ];
    make_produce_turn($g); // power 1
    (new ForumTurn($g))->actPerformAction('action-produce', 1);
    (new ProduceAction($g))->actPlaceArtisan(1, 1, 1); // leaves the Build reward pending
    $pendingAfter = (new ProduceAction($g))->getArgs()['pendingReward'];
    assert_true(is_array($pendingAfter) && ($pendingAfter['tile_id_str'] ?? null) === 'estate-special-build', 'a mid-action refresh keeps the pending reward', $failures, $checks);

    // -----------------------------------------------------------------------
    // 21. estateTilePlacementReward (Game) — the crux of "collect the reward of
    //     any active estate tile ... some of which may be the ability to perform
    //     an additional action as opposed to a resource" (rulebook p.13): it
    //     classifies a tile's reward as a collectable RESOURCE (applied at once)
    //     or an ACTION (a choice, flagged pending for the player to resolve), or
    //     NONE (an animal tile scores at end game only).
    // -----------------------------------------------------------------------
    echo "\n[21] estateTilePlacementReward classifies resource vs action vs none\n";

    $g = make_game();

    // PRODUCTION (a Good): a collectable resource.
    $prod = $g->estateTilePlacementReward('estate-basic-horse-0');
    assert_true($prod['type'] === 'resource', 'a production (Good) tile is a resource', $failures, $checks);
    assert_true($prod['reward']['type'] === 'good' && $prod['reward']['name'] === 'horse' && (int) $prod['reward']['amount'] === 1, 'the production reward is 1 of the depicted Good (horse)', $failures, $checks);

    // PRODUCTION (Influence): a collectable resource (Influence, not a Good).
    $infl = $g->estateTilePlacementReward('estate-basic-influence-0');
    assert_true($infl['type'] === 'resource', 'a production (Influence) tile is a resource', $failures, $checks);
    assert_true($infl['reward']['type'] === 'influence', 'the production reward is Influence', $failures, $checks);

    // INCOME (4 Coins): a collectable resource (Coins).
    $incCoins = $g->estateTilePlacementReward('estate-special-income-coins');
    assert_true($incCoins['type'] === 'resource', 'the 4-Coin income tile is a resource', $failures, $checks);
    assert_true($incCoins['reward']['type'] === 'coin' && (int) $incCoins['reward']['amount'] === 4, 'the income reward is 4 Coins', $failures, $checks);

    // INCOME (3 Goods of your choice): NOT a resource — a choice (action).
    $incGoods = $g->estateTilePlacementReward('estate-special-income-goods');
    assert_true($incGoods['type'] === 'action', 'a goods-of-choice income tile is an action (a choice)', $failures, $checks);
    assert_true($incGoods['reward']['type'] === 'good_choice' && (int) $incGoods['reward']['amount'] === 3, 'the goods-of-choice reward describes 3 Goods of choice', $failures, $checks);

    // CONVERSION (pay a cost for a gain): NOT a resource — a choice (action).
    $conv = $g->estateTilePlacementReward('estate-basic-coin-to-artisan-0');
    assert_true($conv['type'] === 'action', 'a conversion tile is an action (a choice)', $failures, $checks);
    assert_true($conv['reward']['type'] === 'conversion', 'the conversion reward describes a cost -> gain', $failures, $checks);

    // ACTION-LIKE (Build): the "ability to perform an additional action" (p.13
    // caveat) — NOT a resource (action).
    $build = $g->estateTilePlacementReward('estate-special-build');
    assert_true($build['type'] === 'action', 'an action-like (Build) tile is an action', $failures, $checks);
    assert_true($build['reward']['action'] === 'build', 'the action-like reward names the additional action (build)', $failures, $checks);

    // ANIMAL: end-game scoring only — placing an Artisan on one collects nothing
    // (type 'none', not pending; the Tamer precondition is checked separately).
    $animal = $g->estateTilePlacementReward('estate-basic-bear');
    assert_true($animal['type'] === 'none', 'an Animal tile collects nothing (end-game scoring only)', $failures, $checks);

    // Unknown id: defensive 'none' (the caller only passes ids on the grid).
    $unknown = $g->estateTilePlacementReward('no-such-tile');
    assert_true($unknown['type'] === 'none', 'an unknown tile id yields no reward (none)', $failures, $checks);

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
