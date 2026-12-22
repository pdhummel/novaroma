<?php
/**
 * Test for the Upgrade action's real sub-actions (rulebook p.8):
 *
 *   - UpgradeAction::getArgs carries the shared action args (action id / player /
 *     power) plus the three button gates: `influenceGained` (the power Influence
 *     already taken — single-use), `wine` (the player's Wine count — the spend
 *     gate, repeatable) and `tileTaken` (an Estate Tile already taken — single
 *     use).
 *   - actGainInfluence (step 1): gains `power` Influence ONCE (the per-turn
 *     `upgrade_influence_gained` flag); the over-8-to-coins rule applies (a gain
 *     that pushes Influence over 8 yields a Coin per extra point —
 *     PlayerBoard::splitInfluence, via Game::addInfluence). Emits
 *     resourcesChanged + upgradeChanged. A second call throws.
 *   - actSpendWineForInfluence (step 2): spends 1 Wine for +1 Influence,
 *     repeatable while Wine remains; no Wine throws. The +1 again applies the
 *     over-8-to-coins rule. Emits resourcesChanged + upgradeChanged.
 *   - actTakeEstateTile (step 3): takes 1 offer tile into the Production Area,
 *     paying the slot cost (free for the two leftmost Basic slots, 1 Coin for the
 *     two rightmost, 1 Wine for the Special — EstateTiles::offerCost), placing it
 *     in an empty cell OR replacing an existing tile (the replaced tile is
 *     discarded), removing it from the offer. Single-use (the `upgrade_tile_taken`
 *     flag). Emits resourcesChanged (only when a cost is paid) + estateGridChanged
 *     + estateOfferChanged + upgradeChanged. Unaffordable cost / non-offer tile /
 *     a second take / another active action all throw.
 *   - All three are guarded (requireUpgradeActive) and throw when the active
 *     action is not the Upgrade action.
 *   - End Action (actFinish) is available only AFTER a sub-action (throws before
 *     one); Forfeit (actForfeit) closes once a sub-action is taken (throws after
 *     one) — the two are mutually exclusive (rulebook p.7). The "upgradeChanged"
 *     notification carries the `subactionTaken` gate.
 *   - EstateTiles::offerCost is the pure cost-by-slot function (free / Coin /
 *     Wine).
 *   - Game::refillEstateBasicOffer / refillEstateSpecialOffer slide the offer left
 *     and draw from the matching stack (a no-op when the offer is full); the
 *     per-turn Basic refill is driven by the gapped offer, the Special refill by
 *     the Cleanup Phase.
 *
 * Stub approach mirrors test_trade_action.php / test_recruit_action.php: a minimal
 * Table (in-memory player resources + forum layout + an in-memory estate_tile_supply
 * and estate_tile store), a recording notify (all + player) and globals store, then
 * the real Game / ForumArea / PlayerBoard / EstateTiles / ForumTurn /
 * ActionStateBase / UpgradeAction are loaded and the state methods called directly.
 *
 * Run from the project root:  php test/test_upgrade_action.php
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
    // at declaration time, plus an in-memory mini-DB (player resources, the
    // forum layout/placements, the emperor placement, the estate_tile_supply and
    // the estate_tile grid) answered by getCollectionFromDb. The constructor is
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
        public static int $playerCount = 2;
        /** @var array<int, array<string,int>> in-memory `player` resources,
         *  keyed by player_id then by resource suffix (e.g. "coins"). */
        public static array $playerResources = [];
        /** @var array<string, array<string,mixed>> in-memory estate_tile_supply
         *  rows, keyed by tile_id_str. Each row carries every column
         *  getEstateTileOfferState / getEstateOfferTile projects. */
        public static array $estateSupply = [];
        /** @var array<int, array<string,mixed>> in-memory estate_tile rows
         *  (the per-player Production Area grid). */
        public static array $estateTile = [];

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
            self::$estateSupply = [];
            self::$estateTile = [];
        }

        // Framework read the real Game methods use. The real framework runs the
        // SQL through DbQuery, so we do the same: answer each query from the
        // in-memory store (unmatched reads fall through to []).
        public function getCollectionFromDb($sql)
        {
            return static::DbQuery($sql);
        }

        // The real BGA Table provides getPlayerNameById (the Upgrade sub-actions'
        // log messages name the player). The stub has no player names, so return a
        // deterministic placeholder.
        public function getPlayerNameById(int $playerId): string
        {
            return 'Player ' . $playerId;
        }

        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;
            $sql = (string) $sql;

            // ---- estate_tile_supply --------------------------------------
            // (No backticks in the Game.php estate_tile_supply SQL.)

            // getEstateTileOfferState: the full 11-column projection (all tiles,
            // ordered by location, broad_type, supply_position). Match first — it
            // is the most specific (all 11 columns) and must not be shadowed by
            // the shorter SELECTs below.
            if (preg_match("/SELECT\s+tile_id_str,\s*tile_name,\s*broad_type,\s*kind,\s*single_use,\s*facing,\s*location,\s*location_arg,\s*supply_position,\s*bg_pos_x,\s*bg_pos_y\s+FROM\s+estate_tile_supply/i", $sql)) {
                $rows = array_values(self::$estateSupply);
                usort($rows, static function (array $a, array $b) {
                    $cmp = strcmp((string) $a['location'], (string) $b['location']);
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                    $cmp = strcmp((string) $a['broad_type'], (string) $b['broad_type']);
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                    return $a['supply_position'] <=> $b['supply_position'];
                });
                return $rows;
            }

            // moveEstateTileToOffer (the refill's stack -> offer move):
            // SET location = 'offer', location_arg = N, facing = F WHERE
            // tile_id_str = '...'. Match before the repack UPDATE (more specific).
            if (preg_match("/UPDATE\s+estate_tile_supply\s+SET\s+location\s*=\s*'offer',\s*location_arg\s*=\s*(\d+),\s*facing\s*=\s*(\d+)\s+WHERE\s+tile_id_str\s*=\s*'([^']*)'/i", $sql, $m)) {
                $id = $m[3];
                if (isset(self::$estateSupply[$id])) {
                    self::$estateSupply[$id]['location'] = 'offer';
                    self::$estateSupply[$id]['location_arg'] = (int) $m[1];
                    self::$estateSupply[$id]['facing'] = (int) $m[2];
                }
                return;
            }

            // repackEstateOfferSlots (the slide): SET location_arg = N WHERE
            // tile_id_str = '...'.
            if (preg_match("/UPDATE\s+estate_tile_supply\s+SET\s+location_arg\s*=\s*(\d+)\s+WHERE\s+tile_id_str\s*=\s*'([^']*)'/i", $sql, $m)) {
                $id = $m[2];
                if (isset(self::$estateSupply[$id])) {
                    self::$estateSupply[$id]['location_arg'] = (int) $m[1];
                }
                return;
            }

            // removeEstateTileFromOffer (a take): DELETE FROM estate_tile_supply
            // WHERE tile_id_str = '...'.
            if (preg_match("/DELETE\s+FROM\s+estate_tile_supply\s+WHERE\s+tile_id_str\s*=\s*'([^']*)'/i", $sql, $m)) {
                unset(self::$estateSupply[$m[1]]);
                return;
            }

            // getEstateOfferTile: SELECT broad_type, location_arg, tile_name FROM
            // estate_tile_supply WHERE tile_id_str = '...' AND location = 'offer'.
            if (preg_match("/SELECT\s+broad_type,\s*location_arg,\s*tile_name\s+FROM\s+estate_tile_supply\s+WHERE\s+tile_id_str\s*=\s*'([^']*)'\s+AND\s+location\s*=\s*'offer'/i", $sql, $m)) {
                $row = self::$estateSupply[$m[1]] ?? null;
                if ($row === null || (string) $row['location'] !== 'offer') {
                    return [];
                }
                return [[
                    'broad_type'   => $row['broad_type'],
                    'location_arg' => $row['location_arg'],
                    'tile_name'    => $row['tile_name'],
                ]];
            }

            // repackEstateOfferSlots read: SELECT tile_id_str, location_arg FROM
            // estate_tile_supply WHERE location = 'offer' AND broad_type = '...'.
            // Keyed by tile_id_str (mirror the real framework's keying by the first
            // column, so a repackIndexes-style bug that trusts the foreach key is
            // caught).
            if (preg_match("/SELECT\s+tile_id_str,\s*location_arg\s+FROM\s+estate_tile_supply\s+WHERE\s+location\s*=\s*'offer'\s+AND\s+broad_type\s*=\s*'([^']*)'/i", $sql, $m)) {
                $broadType = $m[1];
                $rows = array_filter(
                    self::$estateSupply,
                    static fn (array $r) => (string) $r['location'] === 'offer' && (string) $r['broad_type'] === $broadType
                );
                uasort($rows, static fn (array $a, array $b) => $a['location_arg'] <=> $b['location_arg']);
                $indexed = [];
                foreach ($rows as $r) {
                    $indexed[$r['tile_id_str']] = [
                        'tile_id_str'  => $r['tile_id_str'],
                        'location_arg' => $r['location_arg'],
                    ];
                }
                return $indexed;
            }

            // estateOfferSlots ('offer') + nextEstateStackTileId ('stack'):
            // SELECT tile_id_str FROM estate_tile_supply WHERE location = '...'
            // AND broad_type = '...'. One handler branches on the location; 'offer'
            // is ordered by location_arg (slot), 'stack' by supply_position (the
            // top of the pile, drawn first).
            if (preg_match("/SELECT\s+tile_id_str\s+FROM\s+estate_tile_supply\s+WHERE\s+location\s*=\s*'(offer|stack)'\s+AND\s+broad_type\s*=\s*'([^']*)'/i", $sql, $m)) {
                $location = $m[1];
                $broadType = $m[2];
                $rows = array_filter(
                    self::$estateSupply,
                    static fn (array $r) => (string) $r['location'] === $location && (string) $r['broad_type'] === $broadType
                );
                if ($location === 'offer') {
                    uasort($rows, static fn (array $a, array $b) => $a['location_arg'] <=> $b['location_arg']);
                } else {
                    uasort($rows, static fn (array $a, array $b) => $a['supply_position'] <=> $b['supply_position']);
                }
                return array_values(array_map(
                    static fn (array $r) => ['tile_id_str' => $r['tile_id_str']],
                    $rows
                ));
            }

            // ---- estate_tile (the per-player Production Area grid) ---------
            // (Backticks in the Game.php estate_tile SQL.)

            // isEstateCellOccupied: SELECT `id` FROM `estate_tile` WHERE
            // `player_id` = N AND `grid_x` = N AND `grid_y` = N.
            if (preg_match('/SELECT\s+`id`\s+FROM\s+`estate_tile`\s+WHERE\s+`player_id`\s*=\s*(\d+)\s+AND\s+`grid_x`\s*=\s*(\d+)\s+AND\s+`grid_y`\s*=\s*(\d+)/i', $sql, $m)) {
                $pid = (int) $m[1];
                $cx = (int) $m[2];
                $cy = (int) $m[3];
                foreach (self::$estateTile as $r) {
                    if ((int) $r['player_id'] === $pid && (int) $r['grid_x'] === $cx && (int) $r['grid_y'] === $cy) {
                        return [['id' => 1]];
                    }
                }
                return [];
            }

            // placeEstateTile: INSERT INTO `estate_tile` (...) VALUES (...).
            if (preg_match('/INSERT\s+INTO\s+`estate_tile`\s+\(`player_id`,\s*`grid_x`,\s*`grid_y`,\s*`tile_id_str`,\s*`tile_name`,\s*`facing`\)\s+VALUES\s*\((\d+),\s*(\d+),\s*(\d+),\s*\'([^\']*)\',\s*\'([^\']*)\',\s*(\d+)\)/i', $sql, $m)) {
                self::$estateTile[] = [
                    'player_id'   => (int) $m[1],
                    'grid_x'      => (int) $m[2],
                    'grid_y'      => (int) $m[3],
                    'tile_id_str' => $m[4],
                    'tile_name'   => $m[5],
                    'facing'      => (int) $m[6],
                ];
                return;
            }

            // replaceEstateTile (the delete half): DELETE FROM `estate_tile`
            // WHERE `player_id` = N AND `grid_x` = N AND `grid_y` = N.
            if (preg_match('/DELETE\s+FROM\s+`estate_tile`\s+WHERE\s+`player_id`\s*=\s*(\d+)\s+AND\s+`grid_x`\s*=\s*(\d+)\s+AND\s+`grid_y`\s*=\s*(\d+)/i', $sql, $m)) {
                $pid = (int) $m[1];
                $cx = (int) $m[2];
                $cy = (int) $m[3];
                self::$estateTile = array_values(array_filter(
                    self::$estateTile,
                    static function (array $r) use ($pid, $cx, $cy) {
                        return !((int) $r['player_id'] === $pid && (int) $r['grid_x'] === $cx && (int) $r['grid_y'] === $cy);
                    }
                ));
                return;
            }

            // getEstateGrid: SELECT `grid_x`, `grid_y`, `tile_id_str`,
            // `tile_name`, `facing` FROM `estate_tile` WHERE `player_id` = N.
            if (preg_match('/SELECT\s+`grid_x`,\s*`grid_y`,\s*`tile_id_str`,\s*`tile_name`,\s*`facing`\s+FROM\s+`estate_tile`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $pid = (int) $m[1];
                $rows = array_filter(self::$estateTile, static fn (array $r) => (int) $r['player_id'] === $pid);
                usort($rows, static function (array $a, array $b) {
                    if ($a['grid_y'] !== $b['grid_y']) {
                        return $a['grid_y'] <=> $b['grid_y'];
                    }
                    return $a['grid_x'] <=> $b['grid_x'];
                });
                return array_values($rows);
            }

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

            // isCellOccupied: forum_placement at one cell (round + col + row).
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
            // (round + player_id + kind + col|row).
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

            // forum_action: getSlotForAction (action id -> slot) OR
            // getActionIdForSlot (slot -> action id).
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

            // emperorInLine (only grid_x OR only grid_y).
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

            // Increment form (addCoins / addInfluence->addCoins / addPatricians):
            // player_<r> = player_<r> + N (N signed).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*`player_\1`\s*\+\s*(-?\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $delta = (int) $m[2];
                $playerId = (int) $m[3];
                $current = self::$playerResources[$playerId][$resource] ?? 0;
                self::$playerResources[$playerId][$resource] = $current + $delta;
                return;
            }

            // Set form: player_<r> = N (setGood / setInfluence / setArtisans,
            // clamped).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
                return;
            }

            // Single-resource read (getCoins / getGood / getInfluence reads).
            if (preg_match('/SELECT\s+`player_(\w+)`\s+AS\s+`value`\s+FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $playerId = (int) $m[2];
                return [['value' => self::$playerResources[$playerId][$resource] ?? 0]];
            }

            // Full player board row (Game::playerResourceRow).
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
    use Bga\Games\NovaRoma\EstateTiles;
    use Bga\Games\NovaRoma\ForumArea;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\States\ForumTurn;
    use Bga\Games\NovaRoma\States\UpgradeAction;

    // Dependency order: GameState (stub, above) -> ForumArea -> PlayerBoard ->
    // EstateTiles -> FollowerCards -> Hippodrome -> Game -> ForumTurn /
    // ActionStateBase -> UpgradeAction. (EstateTiles before Game: Game uses it,
    // and Game's class definition resolves the `use` alias at load.)
    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/EstateTiles.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumTurn.php';
    require __DIR__ . '/../modules/php/ActionStateBase.php';
    require __DIR__ . '/../modules/php/States/UpgradeAction.php';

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

    /** An estate_tile_supply row (every column the projection reads). */
    function supply_row(string $id, string $broadType, int $supplyPosition, string $location, int $locationArg, string $kind, bool $singleUse = false): array
    {
        return [
            'supply_position' => $supplyPosition,
            'broad_type'      => $broadType,
            'tile_id_str'     => $id,
            'tile_name'       => strtoupper(str_replace('-', ' ', $id)),
            'kind'            => $kind,
            'single_use'      => $singleUse ? 1 : 0,
            'facing'          => $location === 'offer' ? 0 : 1,
            'location'        => $location,
            'location_arg'    => $locationArg,
            'bg_pos_x'        => 0.0,
            'bg_pos_y'        => 0.0,
        ];
    }

    /**
     * Seed a realistic estate_tile_supply: the 4 Basic offer tiles (slots 0-3,
     * supply_position 0-3) + a few Basic stack tiles (supply_position 4-6), and
     * the 1 Special offer tile (slot 0, supply_position 0) + a few Special stack
     * tiles (supply_position 1-2). Enough to exercise a take + a refill.
     */
    function seed_estate_supply(): void
    {
        Table::$estateSupply = [];
        foreach (['b0', 'b1', 'b2', 'b3'] as $i => $id) {
            Table::$estateSupply[$id] = supply_row($id, 'basic', $i, 'offer', $i, 'production');
        }
        foreach (['b4', 'b5', 'b6'] as $i => $id) {
            Table::$estateSupply[$id] = supply_row($id, 'basic', 4 + $i, 'stack', 0, 'production');
        }
        Table::$estateSupply['s0'] = supply_row('s0', 'special', 0, 'offer', 0, 'income', true);
        foreach (['s1', 's2'] as $i => $id) {
            Table::$estateSupply[$id] = supply_row($id, 'special', 1 + $i, 'stack', 0, 'income', true);
        }
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order. Slot 7 = upgrade (the row-3 action).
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
     * A turn with a Patrician placed at (0,3): the column action is slot 0
     * (recruit) and the row action is slot 7 (upgrade, canonical layout) — both
     * pending. The active action is set separately via actPerformAction. The
     * power of the upgrade (row 3) is 1 (one Patrician, no Emperor).
     */
    function make_upgrade_turn(Game $g): void
    {
        Table::$forumAction = canonicalForum();
        $g->placePatrician(1, 0, 3);
        $g->setCurrentTurn([
            'player_id'            => 1,
            'patrician_col'        => 0,
            'patrician_row'        => 3,
            'col_action_id_str'    => 'action-recruit',
            'col_action_status'    => Game::TURN_ACTION_PENDING,
            'row_action_id_str'    => 'action-upgrade',
            'row_action_status'    => Game::TURN_ACTION_PENDING,
            'active_action_id_str' => null,
            'achievement_claimed'  => 0,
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

    /** The tile in a player's grid cell (0-2, 0-2), or null if the cell is empty. */
    function cell_tile(int $pid, int $col, int $row): ?array
    {
        foreach (Table::$estateTile as $r) {
            if ((int) $r['player_id'] === $pid && (int) $r['grid_x'] === $col && (int) $r['grid_y'] === $row) {
                return $r;
            }
        }
        return null;
    }

    // -----------------------------------------------------------------------
    // 1. EstateTiles::offerCost — the pure cost-by-slot function.
    // -----------------------------------------------------------------------
    echo "== Upgrade action sub-action tests ==\n";

    echo "\n[1] EstateTiles::offerCost is the cost by offer slot\n";

    assert_true(EstateTiles::offerCost('basic', 0) === ['kind' => EstateTiles::COST_FREE, 'amount' => 0],
        'basic slot 0 is free', $failures, $checks);
    assert_true(EstateTiles::offerCost('basic', 1) === ['kind' => EstateTiles::COST_FREE, 'amount' => 0],
        'basic slot 1 is free', $failures, $checks);
    assert_true(EstateTiles::offerCost('basic', 2) === ['kind' => EstateTiles::COST_COIN, 'amount' => 1],
        'basic slot 2 costs 1 Coin', $failures, $checks);
    assert_true(EstateTiles::offerCost('basic', 3) === ['kind' => EstateTiles::COST_COIN, 'amount' => 1],
        'basic slot 3 costs 1 Coin', $failures, $checks);
    assert_true(EstateTiles::offerCost('special', 0) === ['kind' => EstateTiles::COST_WINE, 'amount' => 1],
        'the special slot costs 1 Wine', $failures, $checks);
    assert_true(EstateTiles::offerCostIsFree('basic', 0) === true,
        'offerCostIsFree: basic slot 0 is free', $failures, $checks);
    assert_true(EstateTiles::offerCostIsFree('basic', 2) === false,
        'offerCostIsFree: basic slot 2 is not free', $failures, $checks);
    assert_true(EstateTiles::offerCostIsFree('special', 0) === false,
        'offerCostIsFree: the special slot is not free', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. getArgs: the upgrade button gates (power / influenceGained / wine /
    //    tileTaken / subactionTaken).
    // -----------------------------------------------------------------------
    echo "\n[2] UpgradeAction::getArgs carries the button gates\n";

    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 3]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);

    $args = (new UpgradeAction($g))->getArgs();
    assert_true($args['actionId'] === 'action-upgrade', 'getArgs carries the active action id', $failures, $checks);
    assert_true($args['playerId'] === 1, 'getArgs carries the acting player', $failures, $checks);
    assert_true($args['power'] === 1, 'getArgs carries the Upgrade power (1 Patrician in row 3, no Emperor)', $failures, $checks);
    assert_true($args['influenceGained'] === false, 'getArgs: the power Influence is not yet gained', $failures, $checks);
    assert_true($args['wine'] === 3, 'getArgs carries the acting player Wine count (3)', $failures, $checks);
    assert_true($args['tileTaken'] === false, 'getArgs: no tile taken yet', $failures, $checks);
    assert_true($args['subactionTaken'] === false, 'getArgs: no sub-action taken yet (Forfeit still open)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. actGainInfluence: power Influence, once; over-8 -> coins; guarded.
    // -----------------------------------------------------------------------
    echo "\n[3] actGainInfluence gains power Influence, once per Upgrade action\n";

    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'influence' => 0]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actGainInfluence(1);

    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 1, 'actGainInfluence adds power (1) Influence (0 -> 1)', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 0, 'no overflow Coins below the cap (0 coins)', $failures, $checks);
    assert_true(($g->getCurrentTurn()['upgrade_influence_gained'] ?? 0) === 1, 'actGainInfluence sets the per-turn single-use flag', $failures, $checks);
    assert_true((new UpgradeAction($g))->getArgs()['influenceGained'] === true, 'getArgs reports influenceGained = true after the gain', $failures, $checks);

    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null, 'actGainInfluence emits resourcesChanged', $failures, $checks);
    assert_true((int) ($resourcesChanged[1]['id'] ?? 0) === 1 && (int) ($resourcesChanged[1]['influence'] ?? 0) === 1,
        'the resourcesChanged payload is the acting player with 1 Influence', $failures, $checks);
    $upgradeChanged = find_notify($g, 'upgradeChanged');
    assert_true($upgradeChanged !== null, 'actGainInfluence emits upgradeChanged (button re-render)', $failures, $checks);
    assert_true($upgradeChanged[1]['influenceGained'] === true && $upgradeChanged[1]['subactionTaken'] === true,
        'the upgradeChanged payload carries the fresh gates (influenceGained + subactionTaken)', $failures, $checks);

    assert_throws(static fn () => (new UpgradeAction($g))->actGainInfluence(1), 'a second gain is rejected (single use)', $failures, $checks);

    // The over-8-to-coins rule: a player at 8 Influence gains a Coin per extra
    // point instead of a 9th Influence.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'influence' => 8]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actGainInfluence(1);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 8, 'the over-8 gain keeps Influence at the cap (8)', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'the over-8 gain yields 1 Coin (0 -> 1)', $failures, $checks);

    // Guarded: the sub-action throws when the active action is not Upgrade.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['influence' => 0]];
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 0); // column = slot 0 (recruit), row = slot 4 (race)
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
    ]);
    (new ForumTurn($g))->actPerformAction('action-race', 1); // RACE is active
    assert_throws(static fn () => (new UpgradeAction($g))->actGainInfluence(1), 'actGainInfluence rejects when another action is active', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. actSpendWineForInfluence: 1 Wine -> +1 Influence, repeatable; no Wine
    //    throws; over-8 -> coins; guarded.
    // -----------------------------------------------------------------------
    echo "\n[4] actSpendWineForInfluence spends Wine for Influence, repeatable\n";

    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'wine' => 2, 'influence' => 0]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actSpendWineForInfluence(1);

    assert_true((Table::$playerResources[1]['wine'] ?? 0) === 1, 'a spend removes 1 Wine (2 -> 1)', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 1, 'a spend gains +1 Influence (0 -> 1)', $failures, $checks);
    assert_true((new UpgradeAction($g))->getArgs()['subactionTaken'] === true, 'a spend flips the Forfeit/End-Action gate', $failures, $checks);

    // Repeatable while Wine remains.
    (new UpgradeAction($g))->actSpendWineForInfluence(1);
    assert_true((Table::$playerResources[1]['wine'] ?? 0) === 0, 'a second spend is repeatable (1 -> 0 Wine)', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 2, 'a second spend gains +1 more Influence (1 -> 2)', $failures, $checks);

    // No Wine -> throws.
    assert_throws(static fn () => (new UpgradeAction($g))->actSpendWineForInfluence(1), 'a spend with no Wine is rejected', $failures, $checks);

    // Over-8-to-coins on a spend (at 8 Influence, a Wine yields a Coin).
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'wine' => 1, 'influence' => 8]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actSpendWineForInfluence(1);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 8, 'a spend at 8 keeps Influence at the cap (8)', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'a spend at 8 yields 1 Coin (0 -> 1)', $failures, $checks);

    // resourcesChanged + upgradeChanged are emitted.
    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null && (int) ($resourcesChanged[1]['coins'] ?? 0) === 1,
        'actSpendWineForInfluence emits resourcesChanged (the overflow Coin)', $failures, $checks);
    $upgradeChanged = find_notify($g, 'upgradeChanged');
    assert_true($upgradeChanged !== null && $upgradeChanged[1]['wine'] === 0,
        'the upgradeChanged payload re-checks the Wine gate (0 Wine left)', $failures, $checks);

    // Guarded.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['wine' => 1]];
    Table::$forumAction = canonicalForum();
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
    ]);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_throws(static fn () => (new UpgradeAction($g))->actSpendWineForInfluence(1), 'actSpendWineForInfluence rejects when another action is active', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. actTakeEstateTile: take an offer tile into the Production Area, paying
    //    the slot cost, placing / replacing; single-use; guarded.
    // -----------------------------------------------------------------------
    echo "\n[5] actTakeEstateTile takes an offer tile into the Production Area\n";

    // (a) A free Basic tile (slot 0) into an empty cell: no cost, placed.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 5]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actTakeEstateTile('b0', 0, 0, 1);

    // The tile is on the grid (a Basic tile, placed — not a replace — since the
    // cell was empty before the take).
    $cellTile = cell_tile(1, 0, 0);
    assert_true($cellTile !== null && (string) $cellTile['tile_id_str'] === 'b0',
        'a free Basic tile (b0) taken into an empty cell (0,0) is placed there', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 5, 'a free tile costs no Coin (5 coins unchanged)', $failures, $checks);
    // The tile is on the grid.
    assert_true($g->isEstateCellOccupied(1, 0, 0) === true, 'the taken tile occupies the target cell (0,0)', $failures, $checks);
    // The tile is removed from the offer.
    assert_true(!isset(Table::$estateSupply['b0']), 'the taken tile is removed from the offer supply', $failures, $checks);
    // The per-turn single-use flag + the sub-action gate.
    assert_true(($g->getCurrentTurn()['upgrade_tile_taken'] ?? 0) === 1, 'actTakeEstateTile sets the per-turn single-use flag', $failures, $checks);
    assert_true((new UpgradeAction($g))->getArgs()['tileTaken'] === true, 'getArgs reports tileTaken = true after a take', $failures, $checks);
    // A free take changes no resource, so no resourcesChanged — but the grid +
    // offer + upgrade changed.
    assert_true(find_notify($g, 'resourcesChanged') === null, 'a free take emits no resourcesChanged (no cost paid)', $failures, $checks);
    $gridChanged = find_notify($g, 'estateGridChanged');
    assert_true($gridChanged !== null && (int) ($gridChanged[1]['playerId'] ?? 0) === 1, 'actTakeEstateTile emits estateGridChanged (the placed tile)', $failures, $checks);
    $offerChanged = find_notify($g, 'estateOfferChanged');
    assert_true($offerChanged !== null, 'actTakeEstateTile emits estateOfferChanged (the emptied slot)', $failures, $checks);
    // The offer state in the notification no longer carries the taken tile.
    $offerInNotify = $offerChanged[1]['estateTileOffer'] ?? [];
    $stillHasB0 = false;
    foreach ($offerInNotify as $t) {
        if (($t['id'] ?? '') === 'b0') {
            $stillHasB0 = true;
        }
    }
    assert_true($stillHasB0 === false, 'the estateOfferChanged state no longer carries the taken tile', $failures, $checks);

    // A second take is rejected (single use).
    assert_throws(static fn () => (new UpgradeAction($g))->actTakeEstateTile('b1', 1, 1, 1), 'a second take is rejected (single use)', $failures, $checks);

    // (b) A Coin-cost Basic tile (slot 2): 1 Coin paid, placed.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 2, 'wine' => 0]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actTakeEstateTile('b2', 1, 1, 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'a Coin-cost Basic tile (slot 2) costs 1 Coin (2 -> 1)', $failures, $checks);
    assert_true($g->isEstateCellOccupied(1, 1, 1) === true, 'the Coin-cost tile occupies the target cell (1,1)', $failures, $checks);
    assert_true(!isset(Table::$estateSupply['b2']), 'the Coin-cost tile is removed from the offer', $failures, $checks);
    assert_true(find_notify($g, 'resourcesChanged') !== null, 'a Coin-cost take emits resourcesChanged (the Coin paid)', $failures, $checks);

    // (c) A Wine-cost Special tile (the single Special slot): 1 Wine paid, placed.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'wine' => 2]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actTakeEstateTile('s0', 2, 2, 1);
    $cellTile = cell_tile(1, 2, 2);
    assert_true($cellTile !== null && (string) $cellTile['tile_id_str'] === 's0', 'the Special tile (s0) is placed in cell (2,2)', $failures, $checks);
    assert_true((Table::$playerResources[1]['wine'] ?? 0) === 1, 'the Special tile (slot 0) costs 1 Wine (2 -> 1)', $failures, $checks);
    assert_true($g->isEstateCellOccupied(1, 2, 2) === true, 'the Special tile occupies the target cell (2,2)', $failures, $checks);
    assert_true(!isset(Table::$estateSupply['s0']), 'the Special tile is removed from the offer', $failures, $checks);

    // (d) Replace an existing tile: the old tile is discarded from the game.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 5]];
    // Seed an existing tile in cell (0,0) (a prior take).
    Table::$estateTile[] = [
        'player_id' => 1, 'grid_x' => 0, 'grid_y' => 0,
        'tile_id_str' => 'old-tile', 'tile_name' => 'OLD TILE', 'facing' => 0,
    ];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actTakeEstateTile('b0', 0, 0, 1);
    // The old tile is gone (discarded) and the new tile is in the cell — together
    // that proves the take was a replace (replaceEstateTile deletes the old tile
    // and places the new one).
    $hasOld = false;
    $hasNew = false;
    foreach (Table::$estateTile as $r) {
        if ((string) $r['tile_id_str'] === 'old-tile') {
            $hasOld = true;
        }
        if ((string) $r['tile_id_str'] === 'b0' && (int) $r['grid_x'] === 0 && (int) $r['grid_y'] === 0) {
            $hasNew = true;
        }
    }
    assert_true($hasOld === false, 'the replaced tile is discarded from the game', $failures, $checks);
    assert_true($hasNew === true, 'the new tile occupies the replaced cell', $failures, $checks);

    // (e) Cannot afford the Coin -> throws (no partial change).
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'wine' => 5]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    assert_throws(static fn () => (new UpgradeAction($g))->actTakeEstateTile('b2', 1, 1, 1), 'a Coin-cost take with no Coins is rejected', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 0, 'a rejected Coin-cost take changes no Coins', $failures, $checks);
    assert_true(isset(Table::$estateSupply['b2']), 'a rejected Coin-cost take leaves the tile in the offer', $failures, $checks);
    assert_true($g->isEstateCellOccupied(1, 1, 1) === false, 'a rejected Coin-cost take places nothing', $failures, $checks);

    // (f) Cannot afford the Wine -> throws.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 0]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    assert_throws(static fn () => (new UpgradeAction($g))->actTakeEstateTile('s0', 2, 2, 1), 'a Wine-cost Special take with no Wine is rejected', $failures, $checks);
    assert_true(isset(Table::$estateSupply['s0']), 'a rejected Wine-cost take leaves the tile in the offer', $failures, $checks);

    // (g) A tile not in the offer (a stack tile) -> throws.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 5]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    assert_throws(static fn () => (new UpgradeAction($g))->actTakeEstateTile('b4', 0, 0, 1), 'taking a stack tile (not in the offer) is rejected', $failures, $checks);
    assert_throws(static fn () => (new UpgradeAction($g))->actTakeEstateTile('nonexistent', 0, 0, 1), 'taking an unknown tile is rejected', $failures, $checks);

    // (h) Guarded: the take throws when the active action is not Upgrade.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 5]];
    Table::$forumAction = canonicalForum();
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
    ]);
    (new ForumTurn($g))->actPerformAction('action-race', 1);
    assert_throws(static fn () => (new UpgradeAction($g))->actTakeEstateTile('b0', 0, 0, 1), 'actTakeEstateTile rejects when another action is active', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. End Action (actFinish) / Forfeit (actForfeit) — mutually exclusive.
    // -----------------------------------------------------------------------
    echo "\n[6] actFinish / actForfeit are mutually exclusive (rulebook p.7)\n";

    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);

    // No sub-action yet: End Action is not available; Forfeit is.
    assert_throws(static fn () => (new UpgradeAction($g))->actFinish(1), 'actFinish is rejected before any sub-action', $failures, $checks);
    // Forfeit works (+1 Coin), closes the action.
    $next = (new UpgradeAction($g))->actForfeit(1);
    assert_true($next === ForumTurn::class, 'actForfeit returns to ForumTurn', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'actForfeit gains 1 Coin (0 -> 1)', $failures, $checks);

    // After a sub-action: Forfeit is closed; End Action is available.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 0, 'influence' => 0]];
    make_upgrade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-upgrade', 1);
    (new UpgradeAction($g))->actGainInfluence(1); // a sub-action
    assert_throws(static fn () => (new UpgradeAction($g))->actForfeit(1), 'actForfeit is rejected after a sub-action', $failures, $checks);
    $next = (new UpgradeAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'actFinish returns to ForumTurn after a sub-action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. refillEstateBasicOffer: slide + draw (a no-op when the offer is full).
    // -----------------------------------------------------------------------
    echo "\n[7] Game::refillEstateBasicOffer slides the offer left and draws\n";

    // Full offer -> no-op (returns false).
    $g = make_game();
    seed_estate_supply();
    assert_true($g->refillEstateBasicOffer() === false, 'a full Basic offer is a no-op (returns false)', $failures, $checks);
    assert_true(count($g->getEstateTileOfferState()) === 10, 'the supply is unchanged (10 tiles: 4+3 basic + 1+2 special)', $failures, $checks);

    // Gapped offer (take a Basic tile, leaving a gap) -> slide + draw.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 5]];
    $g->takeEstateTileFromOffer(1, 'b1', 0, 0, 0); // take slot 1 (a middle gap)
    $refilled = $g->refillEstateBasicOffer();
    assert_true($refilled === true, 'a gapped Basic offer refills (returns true)', $failures, $checks);
    // The remaining 3 basic offer tiles slid left to slots 0,1,2; b4 drawn to 3.
    $offer = $g->getEstateTileOfferState();
    $basicSlots = [];
    foreach ($offer as $t) {
        if (($t['location'] ?? '') === 'offer' && ($t['broadType'] ?? '') === 'basic') {
            $basicSlots[(int) $t['locationArg']] = $t['id'];
        }
    }
    assert_true($basicSlots === [0 => 'b0', 1 => 'b2', 2 => 'b3', 3 => 'b4'],
        'the Basic offer slid left (b0,b2,b3) and b4 was drawn into the gap (slot 3)', $failures, $checks);
    // b4 left the stack (it is now in the offer).
    assert_true(($offer && isset($basicSlots[3])) === true, 'the drawn tile b4 is in the offer', $failures, $checks);

    // -----------------------------------------------------------------------
    // 8. refillEstateSpecialOffer: draw into the emptied Special slot (a no-op
    //    when the offer is full).
    // -----------------------------------------------------------------------
    echo "\n[8] Game::refillEstateSpecialOffer draws a new Special tile\n";

    // Full offer -> no-op.
    $g = make_game();
    seed_estate_supply();
    assert_true($g->refillEstateSpecialOffer() === false, 'a full Special offer is a no-op (returns false)', $failures, $checks);

    // Gapped offer (take the Special tile) -> draw s1 into slot 0.
    $g = make_game();
    seed_estate_supply();
    Table::$playerResources = [1 => ['coins' => 5, 'wine' => 5]];
    $g->takeEstateTileFromOffer(1, 's0', 2, 2, 0);
    $refilled = $g->refillEstateSpecialOffer();
    assert_true($refilled === true, 'a gapped Special offer refills (returns true)', $failures, $checks);
    $offer = $g->getEstateTileOfferState();
    $specialSlot = null;
    foreach ($offer as $t) {
        if (($t['location'] ?? '') === 'offer' && ($t['broadType'] ?? '') === 'special') {
            $specialSlot = $t['id'];
        }
    }
    assert_true($specialSlot === 's1', 'the Special offer was refilled with the next stack tile (s1)', $failures, $checks);

    // -----------------------------------------------------------------------
    // Report.
    // -----------------------------------------------------------------------
    echo "\n----------------------------------------\n";
    if ($failures === []) {
        echo "OK: all $checks assertions passed\n";
        exit(0);
    }
    echo count($failures) . " of $checks assertions FAILED:\n";
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
