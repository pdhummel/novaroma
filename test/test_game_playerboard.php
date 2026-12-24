<?php
/**
 * Standalone test for the Nova Roma player-board helpers added to Game.php:
 *
 *   - resource trackers (player table columns):
 *       getGood / setGood / addGood        (goods, capped 0..5, excess wasted)
 *       getInfluence / setInfluence / addInfluence (0..8, over 8 -> +1 coin each)
 *       getArtisans / setArtisans / addArtisans     (floor at 0; cap of 3 is a
 *                                                    Cleanup concern)
 *       getAchievements / setAchievements / addAchievements (floor at 0, no cap)
 *       getCoins
 *   - the 3x3 Estate tile grid (estate_tile table):
 *       isEstateCellOccupied / placeEstateTile / removeEstateTile /
 *       replaceEstateTile / getEstateGrid / getEstateGridState / playerIds
 *
 * Run from the project root:  php test_game_playerboard.php
 *
 * Game extends the BGA framework Table class, which only exists on the BGA
 * server. We stub a minimal Table (plus an in-memory `player` and `estate_tile`
 * store) so the class can be declared, then load the real Game (and its real
 * PlayerBoard dependency) and call the helpers via reflection with
 * newInstanceWithoutConstructor() (bypassing the framework constructor and any
 * real database access).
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

    // Minimal stand-in for $this->bga.
    class BgaStub
    {
        public Globals $globals;

        public function __construct()
        {
            $this->globals = new Globals();
        }
    }

    // Minimal stub so `class Game extends \Bga\GameFramework\Table` resolves at
    // declaration time, plus an in-memory `player` and `estate_tile` store. The
    // constructor is never called (newInstanceWithoutConstructor).
    class Table
    {
        public $bga = null;

        /** @var string[] recorded static::DbQuery calls (for assertions) */
        public static array $queries = [];
        /** @var array<int, array<string,int>> players keyed by player_id */
        public static array $players = [];
        /** @var array<int, array<string,mixed>> in-memory estate_tile rows */
        public static array $estate = [];

        public function __construct()
        {
        }

        /** Reset the in-memory store between test sections. */
        public static function reset(): void
        {
            self::$queries = [];
            self::$players = [];
            self::$estate = [];
        }

        /** Seed a player's resource row (defaults to all-zero, patricians 3,
         *  achievements 4, building blocks 20, legionnaires 0 — the game's
         *  starting state for a standard game). */
        public static function seedPlayer(int $pid, array $resources = []): void
        {
            self::$players[$pid] = array_merge([
                'wheat' => 0, 'wine' => 0, 'stone' => 0, 'wood' => 0, 'horse' => 0,
                'coins' => 0, 'influence' => 0, 'artisans' => 0,
                'achievements' => 4, 'patricians' => 3, 'legionnaires' => 0, 'buildingblocks' => 20,
            ], $resources);
        }

        // ---------------------------------------------------------------------
        // static::DbQuery — record the call and apply it to the in-memory store.
        // ---------------------------------------------------------------------
        public static function DbQuery($sql)
        {
            $sql = (string)$sql;
            self::$queries[] = $sql;

            // ---- player UPDATEs ----
            if (preg_match('/UPDATE\s+`player`\s+SET/i', $sql)) {
                // addCoins: player_coins = player_coins + N
                if (preg_match('/`player_coins`\s*=\s*`player_coins`\s*\+\s*(\d+)/i', $sql, $m)) {
                    $pid = self::intClause($sql, 'player_id');
                    self::$players[$pid]['coins'] = (self::$players[$pid]['coins'] ?? 0) + (int)$m[1];
                    return;
                }
                // setGood / setInfluence / setArtisans: player_<col> = N
                if (preg_match('/`player_(\w+)`\s*=\s*(\d+)\s+WHERE/i', $sql, $m)) {
                    $col = $m[1];
                    $val = (int)$m[2];
                    $pid = self::intClause($sql, 'player_id');
                    self::$players[$pid][$col] = $val;
                    return;
                }
                return;
            }

            // ---- estate_tile INSERT (placeEstateTile / replaceEstateTile) ----
            if (preg_match('/INSERT INTO\s+`estate_tile`/i', $sql)) {
                if (preg_match(
                    "/VALUES\s*\(\s*(\d+),\s*(\d+),\s*(\d+),\s*'([^']*)',\s*'([^']*)',\s*(\d+)\s*\)/i",
                    $sql,
                    $m
                )) {
                    self::$estate[] = [
                        'player_id'   => (int)$m[1],
                        'grid_x'      => (int)$m[2],
                        'grid_y'      => (int)$m[3],
                        'tile_id_str' => $m[4],
                        'tile_name'   => $m[5],
                        'facing'      => (int)$m[6],
                    ];
                }
                return;
            }

            // ---- estate_tile DELETE (removeEstateTile / replaceEstateTile) ----
            if (preg_match('/DELETE FROM\s+`estate_tile`/i', $sql)) {
                $pid = self::intClause($sql, 'player_id');
                $gx = self::intClause($sql, 'grid_x');
                $gy = self::intClause($sql, 'grid_y');
                self::$estate = array_values(array_filter(
                    self::$estate,
                    static function (array $t) use ($pid, $gx, $gy): bool {
                        if ($pid !== null && $t['player_id'] !== $pid) return true;
                        if ($gx !== null && $t['grid_x'] !== $gx) return true;
                        if ($gy !== null && $t['grid_y'] !== $gy) return true;
                        return false; // matches every filter -> remove
                    }
                ));
                return;
            }
        }

        // ---------------------------------------------------------------------
        // getCollectionFromDb — answer the read queries from the in-memory store.
        // ---------------------------------------------------------------------
        public function getCollectionFromDb($sql)
        {
            $sql = (string)$sql;

            // ---- player table ----
            if (preg_match('/FROM\s+`player`/i', $sql)) {
                // player id list: SELECT `player_id` AS `id` FROM `player` ...
                if (preg_match('/`player_id`\s+AS\s+`id`/i', $sql)) {
                    $rows = [];
                    ksort(self::$players);
                    foreach (self::$players as $pid => $data) {
                        $rows[] = ['id' => $pid];
                    }
                    return $rows;
                }
                // single resource: SELECT `player_<col>` AS `value` ... WHERE player_id = X
                $col = self::resourceColumn($sql);
                $pid = self::intClause($sql, 'player_id');
                if ($col !== null && $pid !== null) {
                    return [['value' => self::$players[$pid][$col] ?? 0]];
                }
                return [];
            }

            // ---- estate_tile table ----
            if (preg_match('/FROM\s+`estate_tile`/i', $sql)) {
                $pid = self::intClause($sql, 'player_id');
                $gx = self::intClause($sql, 'grid_x');
                $gy = self::intClause($sql, 'grid_y');
                $isIdOnly = (bool) preg_match('/SELECT\s+`id`\s+FROM/i', $sql);
                $wantPlayer = (bool) preg_match('/SELECT\s+`player_id`/i', $sql);

                $matched = [];
                foreach (self::$estate as $t) {
                    if ($pid !== null && $t['player_id'] !== $pid) continue;
                    if ($gx !== null && $t['grid_x'] !== $gx) continue;
                    if ($gy !== null && $t['grid_y'] !== $gy) continue;
                    $matched[] = $t;
                }

                if ($isIdOnly) {
                    // isEstateCellOccupied: just needs a non-empty result.
                    return count($matched) > 0 ? [['id' => 1]] : [];
                }

                $rows = [];
                foreach ($matched as $t) {
                    $row = [];
                    if ($wantPlayer) {
                        $row['player_id'] = $t['player_id'];
                    }
                    $row['grid_x'] = $t['grid_x'];
                    $row['grid_y'] = $t['grid_y'];
                    $row['tile_id_str'] = $t['tile_id_str'];
                    $row['tile_name'] = $t['tile_name'];
                    $row['facing'] = $t['facing'];
                    $rows[] = $row;
                }
                return $rows;
            }

            return [];
        }

        /**
         * The value of `column` = N in the SQL, or null when there is no such
         * equality clause (so a 0 value is distinguishable from "absent").
         */
        private static function intClause(string $sql, string $column): ?int
        {
            if (preg_match('/`' . $column . '`\s*=\s*(\d+)/', $sql, $m)) {
                return (int)$m[1];
            }
            return null;
        }

        /** The resource column name from `player_<col>` AS `value`, or null. */
        private static function resourceColumn(string $sql): ?string
        {
            if (preg_match('/`player_(\w+)`\s+AS\s+`value`/i', $sql, $m)) {
                return $m[1];
            }
            return null;
        }
    }
}

namespace {
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\PlayerBoard;
    use Bga\Games\NovaRoma\EstateTiles;
    use Bga\GameFramework\BgaStub;
    use Bga\GameFramework\Table;

    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    // EstateTiles before Game: getEstateGrid / getEstateGridState now enrich an
    // occupied cell with the tile's sprite (broadType / kind / singleUse /
    // bgPosX / bgPosY) looked up from the EstateTiles catalog.
    require __DIR__ . '/../modules/php/EstateTiles.php';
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

    /** Build a Game with a fresh in-memory store and (optionally) seeded players. */
    function make_game(): Game
    {
        Table::reset();
        $ref = new ReflectionClass(Game::class);
        $game = $ref->newInstanceWithoutConstructor();
        $game->bga = new BgaStub();
        return $game;
    }

    echo "== Game player-board helper tests ==\n";

    // -----------------------------------------------------------------------
    // 1. Resource getters read the player table.
    // -----------------------------------------------------------------------
    echo "\n[1] Resource getters\n";

    $g = make_game();
    Table::seedPlayer(1, ['wheat' => 3, 'wine' => 0, 'stone' => 5, 'wood' => 2, 'horse' => 1, 'coins' => 12, 'influence' => 8, 'artisans' => 3, 'achievements' => 7]);
    assert_true($g->getGood(1, 'wheat') === 3, 'getGood reads wheat', $failures, $checks);
    assert_true($g->getGood(1, 'stone') === 5, 'getGood reads stone', $failures, $checks);
    assert_true($g->getGood(1, 'horse') === 1, 'getGood reads horse', $failures, $checks);
    assert_true($g->getInfluence(1) === 8, 'getInfluence reads influence', $failures, $checks);
    assert_true($g->getArtisans(1) === 3, 'getArtisans reads artisans', $failures, $checks);
    assert_true($g->getCoins(1) === 12, 'getCoins reads coins', $failures, $checks);
    assert_true($g->getAchievements(1) === 7, 'getAchievements reads achievements', $failures, $checks);
    // A player with no row defaults to 0.
    assert_true($g->getGood(9, 'wheat') === 0, 'getGood is 0 for an unknown player', $failures, $checks);
    assert_true($g->getInfluence(9) === 0, 'getInfluence is 0 for an unknown player', $failures, $checks);
    assert_true($g->getAchievements(9) === 0, 'getAchievements is 0 for an unknown player', $failures, $checks);
    // getGood rejects an unknown good.
    assert_throws(static fn () => $g->getGood(1, 'silver'), 'getGood throws for an unknown good', $failures, $checks);
    assert_throws(static fn () => $g->setGood(1, 'silver', 1), 'setGood throws for an unknown good', $failures, $checks);
    assert_throws(static fn () => $g->addGood(1, 'silver', 1), 'addGood throws for an unknown good', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. Goods: setGood / addGood clamp to 0..5 (excess wasted).
    // -----------------------------------------------------------------------
    echo "\n[2] Goods (setGood / addGood, cap 5)\n";

    $g = make_game();
    Table::seedPlayer(1);
    assert_true($g->setGood(1, 'wheat', 3) === 3, 'setGood(3) stores 3', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 3, 'getGood after setGood is 3', $failures, $checks);
    // Over the cap is clamped to 5.
    assert_true($g->setGood(1, 'wheat', 9) === 5, 'setGood(9) clamps to 5', $failures, $checks);
    assert_true($g->getGood(1, 'wheat') === 5, 'getGood after over-cap set is 5', $failures, $checks);
    // Negative is floored to 0.
    assert_true($g->setGood(1, 'wheat', -4) === 0, 'setGood(-4) floors to 0', $failures, $checks);
    // addGood sums then clamps.
    assert_true($g->addGood(1, 'wheat', 3) === 3, 'addGood(+3) from 0 = 3', $failures, $checks);
    assert_true($g->addGood(1, 'wheat', 2) === 5, 'addGood(+2) clamps to 5', $failures, $checks);
    assert_true($g->addGood(1, 'wheat', 5) === 5, 'addGood over the cap stays 5', $failures, $checks);
    assert_true($g->addGood(1, 'wheat', -2) === 3, 'addGood(-2) from 5 = 3', $failures, $checks);
    assert_true($g->addGood(1, 'wheat', -10) === 0, 'addGood over-spend floors to 0', $failures, $checks);
    // Each good is independent.
    $g->setGood(1, 'wine', 4);
    assert_true($g->getGood(1, 'wheat') === 0 && $g->getGood(1, 'wine') === 4, 'goods are independent', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. Influence: setInfluence / addInfluence cap at 8, over-8 -> +1 coin each.
    // -----------------------------------------------------------------------
    echo "\n[3] Influence (setInfluence / addInfluence, cap 8 -> coins)\n";

    $g = make_game();
    Table::seedPlayer(1, ['coins' => 5]);
    // Within the cap: no coins added.
    $r = $g->setInfluence(1, 6);
    assert_true($r === ['influence' => 6, 'coins' => 0], 'setInfluence(6) keeps 6, no coins', $failures, $checks);
    assert_true($g->getInfluence(1) === 6, 'getInfluence after setInfluence(6) is 6', $failures, $checks);
    assert_true($g->getCoins(1) === 5, 'coins unchanged within the cap', $failures, $checks);
    // Exactly at the cap.
    $r = $g->setInfluence(1, 8);
    assert_true($r === ['influence' => 8, 'coins' => 0], 'setInfluence(8) keeps 8, no coins', $failures, $checks);
    // Over the cap: excess becomes coins.
    $r = $g->setInfluence(1, 10);
    assert_true($r === ['influence' => 8, 'coins' => 2], 'setInfluence(10) -> 8 influence + 2 coins', $failures, $checks);
    assert_true($g->getInfluence(1) === 8, 'getInfluence after setInfluence(10) is 8', $failures, $checks);
    assert_true($g->getCoins(1) === 7, 'coins increased by the overflow (5 + 2 = 7)', $failures, $checks);
    // addInfluence sums then applies the overflow.
    $g = make_game();
    Table::seedPlayer(1, ['influence' => 7, 'coins' => 0]);
    $r = $g->addInfluence(1, 3); // 7 + 3 = 10 -> 8 influence + 2 coins
    assert_true($r === ['influence' => 8, 'coins' => 2], 'addInfluence(+3) from 7 -> 8 + 2 coins', $failures, $checks);
    assert_true($g->getCoins(1) === 2, 'addInfluence overflow coins stored', $failures, $checks);
    // addInfluence below the cap adds no coins; over-spend floors to 0.
    $g = make_game();
    Table::seedPlayer(1, ['influence' => 3, 'coins' => 0]);
    $r = $g->addInfluence(1, 2); // 5 -> 5, 0 coins
    assert_true($r === ['influence' => 5, 'coins' => 0], 'addInfluence(+2) from 3 -> 5, 0 coins', $failures, $checks);
    $r = $g->addInfluence(1, -10); // 5 - 10 = -5 -> 0, 0 coins
    assert_true($r === ['influence' => 0, 'coins' => 0], 'addInfluence over-spend floors to 0, no coins', $failures, $checks);
    assert_true($g->getInfluence(1) === 0, 'getInfluence after over-spend is 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. Artisans: setArtisans / addArtisans floor at 0 (the Available Artisan
    //    Area holds any number during the round; the cap of 3 is a Cleanup
    //    concern, PlayerBoard::clampArtisans).
    // -----------------------------------------------------------------------
    echo "\n[4] Artisans (setArtisans / addArtisans, floor at 0)\n";

    $g = make_game();
    Table::seedPlayer(1);
    assert_true($g->setArtisans(1, 3) === 3, 'setArtisans(3) stores 3', $failures, $checks);
    assert_true($g->getArtisans(1) === 3, 'getArtisans after setArtisans(3) is 3', $failures, $checks);
    assert_true($g->setArtisans(1, 5) === 5, 'setArtisans(5) stores 5 (no cap in play; the cap of 3 is a Cleanup concern)', $failures, $checks);
    assert_true($g->setArtisans(1, -1) === 0, 'setArtisans(-1) floors to 0', $failures, $checks);
    assert_true($g->addArtisans(1, 2) === 2, 'addArtisans(+2) from 0 = 2', $failures, $checks);
    assert_true($g->addArtisans(1, 2) === 4, 'addArtisans(+2) from 2 = 4 (grows past the old cap of 3)', $failures, $checks);
    assert_true($g->addArtisans(1, -10) === 0, 'addArtisans over-spend floors to 0', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. Achievements: setAchievements / addAchievements (floor at 0, no cap).
    // -----------------------------------------------------------------------
    echo "\n[5] Achievements (setAchievements / addAchievements, floor at 0)\n";

    $g = make_game();
    Table::seedPlayer(1, ['achievements' => 4]);
    // A player starts with 4 achievement tokens (the game's setup default).
    assert_true($g->getAchievements(1) === 4, 'a seeded player starts with 4 achievements', $failures, $checks);
    // setAchievements stores the value (uncapped: 7 is the in-play max, but there
    // is no hard cap, so a larger value is stored as-is).
    assert_true($g->setAchievements(1, 7) === 7, 'setAchievements(7) stores 7 (no cap)', $failures, $checks);
    assert_true($g->getAchievements(1) === 7, 'getAchievements after setAchievements(7) is 7', $failures, $checks);
    // A negative value is floored at 0 (you cannot hold fewer than zero tokens).
    assert_true($g->setAchievements(1, -3) === 0, 'setAchievements(-3) floors to 0', $failures, $checks);
    assert_true($g->getAchievements(1) === 0, 'getAchievements after a negative set is 0', $failures, $checks);
    // addAchievements sums then floors at 0.
    assert_true($g->addAchievements(1, 2) === 2, 'addAchievements(+2) from 0 = 2', $failures, $checks);
    assert_true($g->addAchievements(1, -10) === 0, 'addAchievements over-spend floors to 0', $failures, $checks);
    // addAchievements can grow the count past the "4 at setup" (up to 7 in play).
    assert_true($g->addAchievements(1, 7) === 7, 'addAchievements(+7) can grow the count', $failures, $checks);
    assert_true($g->getAchievements(1) === 7, 'getAchievements after earning is 7', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. Building blocks: get / set / add (floor at 0, no cap; 20 at setup).
    // -----------------------------------------------------------------------
    echo "\n[6] Building blocks (setBuildingBlocks / addBuildingBlocks, floor at 0)\n";

    $g = make_game();
    Table::seedPlayer(1, ['buildingblocks' => 20]);
    // A player starts with 20 building blocks (the game's setup default).
    assert_true($g->getBuildingBlocks(1) === 20, 'a seeded player starts with 20 building blocks', $failures, $checks);
    // setBuildingBlocks stores the value (uncapped, like coins/achievements).
    assert_true($g->setBuildingBlocks(1, 12) === 12, 'setBuildingBlocks(12) stores 12', $failures, $checks);
    assert_true($g->getBuildingBlocks(1) === 12, 'getBuildingBlocks after setBuildingBlocks(12) is 12', $failures, $checks);
    // A negative value is floored at 0 (you cannot hold fewer than zero blocks).
    assert_true($g->setBuildingBlocks(1, -3) === 0, 'setBuildingBlocks(-3) floors to 0', $failures, $checks);
    assert_true($g->getBuildingBlocks(1) === 0, 'getBuildingBlocks after a negative set is 0', $failures, $checks);
    // addBuildingBlocks sums then floors at 0 (spending below 0 is clamped).
    assert_true($g->addBuildingBlocks(1, 5) === 5, 'addBuildingBlocks(+5) from 0 = 5', $failures, $checks);
    assert_true($g->addBuildingBlocks(1, -3) === 2, 'addBuildingBlocks(-3) from 5 = 2', $failures, $checks);
    assert_true($g->addBuildingBlocks(1, -10) === 0, 'addBuildingBlocks over-spend floors to 0', $failures, $checks);
    // A player with no row defaults to 0.
    assert_true($g->getBuildingBlocks(9) === 0, 'getBuildingBlocks is 0 for an unknown player', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. Legionnaires: get / set / add (floor at 0, no cap; 2 at setup in a
    //    2-player game, 0 otherwise).
    // -----------------------------------------------------------------------
    echo "\n[7] Legionnaires (setLegionnaires / addLegionnaires, floor at 0)\n";

    $g = make_game();
    Table::seedPlayer(1, ['legionnaires' => 2]);
    // A 2-player game starts each player with 2 Legionnaires (the setup value).
    assert_true($g->getLegionnaires(1) === 2, 'a 2-player player starts with 2 legionnaires', $failures, $checks);
    // setLegionnaires stores the value (uncapped, like coins/building blocks).
    assert_true($g->setLegionnaires(1, 1) === 1, 'setLegionnaires(1) stores 1', $failures, $checks);
    assert_true($g->getLegionnaires(1) === 1, 'getLegionnaires after setLegionnaires(1) is 1', $failures, $checks);
    // A negative value is floored at 0 (you cannot hold fewer than zero).
    assert_true($g->setLegionnaires(1, -3) === 0, 'setLegionnaires(-3) floors to 0', $failures, $checks);
    assert_true($g->getLegionnaires(1) === 0, 'getLegionnaires after a negative set is 0', $failures, $checks);
    // addLegionnaires sums then floors at 0 (spending below 0 is clamped).
    assert_true($g->addLegionnaires(1, 2) === 2, 'addLegionnaires(+2) from 0 = 2', $failures, $checks);
    assert_true($g->addLegionnaires(1, -1) === 1, 'addLegionnaires(-1) from 2 = 1 (placing one)', $failures, $checks);
    assert_true($g->addLegionnaires(1, -10) === 0, 'addLegionnaires over-spend floors to 0', $failures, $checks);
    // A player with no row defaults to 0 (a non-2-player game holds none).
    assert_true($g->getLegionnaires(9) === 0, 'getLegionnaires is 0 for an unknown player', $failures, $checks);

    // -----------------------------------------------------------------------
    // 8. Estate grid: place / occupancy / remove / replace.
    // -----------------------------------------------------------------------
    echo "\n[8] Estate grid place / occupancy / remove\n";

    $g = make_game();
    Table::seedPlayer(1);
    Table::seedPlayer(2);
    // An empty cell is not occupied.
    assert_true($g->isEstateCellOccupied(1, 0, 0) === false, 'an empty cell is not occupied', $failures, $checks);
    // Place a tile.
    $rec = $g->placeEstateTile(1, 0, 0, 'estate-basic-1', 'Wheat Farm', PlayerBoard::FACING_UP);
    assert_true($rec['tile_id_str'] === 'estate-basic-1', 'placeEstateTile returns the tile id', $failures, $checks);
    assert_true($rec['col'] === 0 && $rec['row'] === 0, 'placeEstateTile returns the cell', $failures, $checks);
    assert_true($rec['facing'] === PlayerBoard::FACING_UP, 'placeEstateTile returns the facing', $failures, $checks);
    assert_true($g->isEstateCellOccupied(1, 0, 0) === true, 'the cell is occupied after placement', $failures, $checks);
    // Placing into an occupied cell throws (and does not change the store).
    assert_throws(
        static fn () => $g->placeEstateTile(1, 0, 0, 'estate-basic-2'),
        'placing into an occupied cell throws',
        $failures, $checks
    );
    // Occupancy is per player: player 2's same cell is still free.
    assert_true($g->isEstateCellOccupied(2, 0, 0) === false, 'occupancy is per player', $failures, $checks);
    $g->placeEstateTile(2, 0, 0, 'estate-basic-3', 'Coin Purse', PlayerBoard::FACING_DOWN);
    assert_true($g->isEstateCellOccupied(2, 0, 0) === true, 'player 2 can occupy the same cell', $failures, $checks);
    // Out-of-range cells throw.
    assert_throws(static fn () => $g->placeEstateTile(1, 3, 0, 'x'), 'out-of-range column throws', $failures, $checks);
    assert_throws(static fn () => $g->placeEstateTile(1, 0, 3, 'x'), 'out-of-range row throws', $failures, $checks);
    assert_throws(static fn () => $g->placeEstateTile(1, -1, 0, 'x'), 'negative column throws', $failures, $checks);

    // Remove frees the cell; removing an empty cell throws.
    $g->removeEstateTile(1, 0, 0);
    assert_true($g->isEstateCellOccupied(1, 0, 0) === false, 'the cell is empty after removal', $failures, $checks);
    assert_throws(
        static fn () => $g->removeEstateTile(1, 0, 0),
        'removing an empty cell throws',
        $failures, $checks
    );
    assert_throws(
        static fn () => $g->removeEstateTile(1, 3, 0),
        'removing from an out-of-range cell throws',
        $failures, $checks
    );

    // -----------------------------------------------------------------------
    // 9. Estate grid: replace (upgrade: discard old, place new).
    // -----------------------------------------------------------------------
    echo "\n[9] Estate grid replace\n";

    $g = make_game();
    Table::seedPlayer(1);
    $g->placeEstateTile(1, 1, 2, 'estate-basic-1', 'Old', PlayerBoard::FACING_UP);
    $rec = $g->replaceEstateTile(1, 1, 2, 'estate-basic-2', 'New', PlayerBoard::FACING_UP);
    assert_true($rec['tile_id_str'] === 'estate-basic-2', 'replaceEstateTile returns the new tile id', $failures, $checks);
    assert_true($g->isEstateCellOccupied(1, 1, 2) === true, 'the cell is still occupied after replace', $failures, $checks);
    // Only the new tile remains (one row for that cell).
    $grid = $g->getEstateGrid(1);
    $cell = $grid[PlayerBoard::cellKey(1, 2)];
    assert_true($cell['tile_id_str'] === 'estate-basic-2', 'getEstateGrid shows the new tile', $failures, $checks);
    // replace into an empty cell also works (just places).
    $g->replaceEstateTile(1, 0, 0, 'estate-basic-9', 'Fresh', PlayerBoard::FACING_UP);
    assert_true($g->isEstateCellOccupied(1, 0, 0) === true, 'replace into an empty cell places the tile', $failures, $checks);
    // Out-of-range replace throws.
    assert_throws(static fn () => $g->replaceEstateTile(1, 5, 0, 'x'), 'out-of-range replace throws', $failures, $checks);

    // -----------------------------------------------------------------------
    // 10. getEstateGrid: full 9-cell grid, row-major, with labels + tiles.
    // -----------------------------------------------------------------------
    echo "\n[10] getEstateGrid\n";

    $g = make_game();
    Table::seedPlayer(1);
    $g->placeEstateTile(1, 0, 0, 'estate-basic-1', 'Stone/Coin', PlayerBoard::FACING_UP);
    $g->placeEstateTile(1, 2, 2, 'estate-special-1', 'Wheat/Horse', PlayerBoard::FACING_DOWN);
    $grid = $g->getEstateGrid(1);
    assert_true(count($grid) === 9, 'getEstateGrid returns 9 cells', $failures, $checks);
    // Cell (0,0): occupied, correct labels.
    $c0 = $grid[PlayerBoard::cellKey(0, 0)];
    assert_true($c0['col'] === 0 && $c0['row'] === 0, 'cell (0,0) has the right indices', $failures, $checks);
    assert_true($c0['colLabel'] === 'stone' && $c0['rowLabel'] === 'coin', 'cell (0,0) labels are stone/coin', $failures, $checks);
    assert_true($c0['label'] === 'stone / coin', 'cell (0,0) combined label', $failures, $checks);
    assert_true($c0['occupied'] === true, 'cell (0,0) is occupied', $failures, $checks);
    assert_true($c0['tile_id_str'] === 'estate-basic-1', 'cell (0,0) tile id', $failures, $checks);
    assert_true($c0['tile_name'] === 'Stone/Coin', 'cell (0,0) tile name', $failures, $checks);
    assert_true($c0['facing'] === PlayerBoard::FACING_UP, 'cell (0,0) facing up', $failures, $checks);
    // Cell (2,2): occupied, face-down.
    $c8 = $grid[PlayerBoard::cellKey(2, 2)];
    assert_true($c8['colLabel'] === 'wheat' && $c8['rowLabel'] === 'horse', 'cell (2,2) labels are wheat/horse', $failures, $checks);
    assert_true($c8['tile_id_str'] === 'estate-special-1' && $c8['facing'] === PlayerBoard::FACING_DOWN, 'cell (2,2) is the face-down special tile', $failures, $checks);
    // Cell (1,1): empty.
    $c4 = $grid[PlayerBoard::cellKey(1, 1)];
    assert_true($c4['occupied'] === false, 'cell (1,1) is empty', $failures, $checks);
    assert_true($c4['tile_id_str'] === null && $c4['tile_name'] === null, 'an empty cell has null tile', $failures, $checks);
    assert_true($c4['colLabel'] === 'wood' && $c4['rowLabel'] === 'wine', 'cell (1,1) labels are wood/wine', $failures, $checks);
    // A player with no tiles gets a full empty 9-cell grid.
    $g = make_game();
    Table::seedPlayer(7);
    $empty = $g->getEstateGrid(7);
    assert_true(count($empty) === 9 && !array_filter($empty, static fn ($c) => $c['occupied']), 'a player with no tiles gets a full empty grid', $failures, $checks);

    // -----------------------------------------------------------------------
    // 11. getEstateGridState + playerIds (all players, keyed by id).
    // -----------------------------------------------------------------------
    echo "\n[11] getEstateGridState / playerIds\n";

    $g = make_game();
    Table::seedPlayer(2);
    Table::seedPlayer(10);
    Table::seedPlayer(5);
    assert_true($g->playerIds() === [2, 5, 10], 'playerIds returns ids ascending', $failures, $checks);

    $g->placeEstateTile(2, 0, 0, 'estate-basic-1', 'P2 tile', PlayerBoard::FACING_UP);
    $g->placeEstateTile(10, 1, 1, 'estate-basic-2', 'P10 tile', PlayerBoard::FACING_UP);
    // Player 5 has no tiles but still gets a full empty grid.
    $state = $g->getEstateGridState();
    assert_true(array_keys($state) === [2, 5, 10], 'getEstateGridState is keyed by player id (ascending)', $failures, $checks);
    assert_true(count($state[2]) === 9 && count($state[5]) === 9 && count($state[10]) === 9, 'every player gets a 9-cell grid', $failures, $checks);
    $t2 = $state[2][PlayerBoard::cellKey(0, 0)];
    assert_true($t2['occupied'] === true && $t2['tile_id_str'] === 'estate-basic-1', 'player 2 cell (0,0) is filled', $failures, $checks);
    $t10 = $state[10][PlayerBoard::cellKey(1, 1)];
    assert_true($t10['occupied'] === true && $t10['tile_id_str'] === 'estate-basic-2', 'player 10 cell (1,1) is filled', $failures, $checks);
    $t5 = $state[5][PlayerBoard::cellKey(1, 1)];
    assert_true($t5['occupied'] === false, 'player 5 (no tiles) has an empty grid', $failures, $checks);

    // -----------------------------------------------------------------------
    // 12. getEstateGrid enriches an occupied cell with the placed tile's sprite
    //     (broadType / kind / singleUse / bgPosX / bgPosY) from the EstateTiles
    //     catalog — the data the front end (Game.js renderEstateGrid /
    //     createEstateGridCell) uses to draw the placed tile's FACE, exactly like
    //     the shared Upgrade Offer tiles. Every earlier section used FAKE ids
    //     (estate-basic-1, estate-special-1, …) that EstateTiles::byId rejects, so
    //     this "known tile" branch — the one that makes a placed tile render its
    //     face — was otherwise unexercised.
    // -----------------------------------------------------------------------
    echo "\n[12] getEstateGrid sprite enrichment (real catalog tiles)\n";

    // Pick a real basic and a real special tile from the catalog (dynamic, so the
    // test survives a catalog rename). Their front-end projections (frontEndTile)
    // are the catalog's single source of truth for a tile's face — the very data
    // the front end consumes.
    $all = EstateTiles::tiles();
    $realBasic = null;
    $realSpecial = null;
    foreach ($all as $t) {
        if ($t['broadType'] === 'basic' && $realBasic === null) $realBasic = $t;
        if ($t['broadType'] === 'special' && $realSpecial === null) $realSpecial = $t;
    }
    assert_true($realBasic !== null && $realSpecial !== null, 'catalog has a basic and a special tile', $failures, $checks);
    $basicId = $realBasic['id'];
    $specialId = $realSpecial['id'];
    $feBasic = EstateTiles::frontEndTile($basicId);
    $feSpecial = EstateTiles::frontEndTile($specialId);
    // The raw catalog defs + their independently-computed sprite positions (used
    // to cross-check the enrichment, so the test is not a tautology on
    // frontEndTile).
    $defBasic = EstateTiles::byId($basicId);
    $posBasic = EstateTiles::spritePosition($defBasic['spriteCol'], $defBasic['spriteRow'], $defBasic['sprite']);
    $defSpecial = EstateTiles::byId($specialId);
    $posSpecial = EstateTiles::spritePosition($defSpecial['spriteCol'], $defSpecial['spriteRow'], $defSpecial['sprite']);

    $g = make_game();
    Table::seedPlayer(1);
    $g->placeEstateTile(1, 0, 0, $basicId, $feBasic['name'], PlayerBoard::FACING_UP);
    $g->placeEstateTile(1, 2, 2, $specialId, $feSpecial['name'], PlayerBoard::FACING_DOWN);
    $grid = $g->getEstateGrid(1);

    // Cell (0,0): the basic tile, enriched with the catalog's sprite fields.
    $e0 = $grid[PlayerBoard::cellKey(0, 0)];
    assert_true($e0['tile_id_str'] === $basicId, 'enrichment: cell (0,0) holds the real basic tile', $failures, $checks);
    // The sprite fields are PRESENT (the key contract: an unknown id omits them).
    foreach (['broadType', 'kind', 'singleUse', 'bgPosX', 'bgPosY'] as $f) {
        assert_true(array_key_exists($f, $e0), "enrichment: cell (0,0) carries $f", $failures, $checks);
    }
    // They MATCH the catalog's front-end projection (the FE's source of truth) …
    assert_true($e0['broadType'] === $feBasic['broadType'], 'enrichment: basic broadType matches frontEndTile', $failures, $checks);
    assert_true($e0['kind'] === $feBasic['kind'], 'enrichment: basic kind matches frontEndTile', $failures, $checks);
    assert_true((bool) $e0['singleUse'] === (bool) $feBasic['singleUse'], 'enrichment: basic singleUse matches frontEndTile', $failures, $checks);
    assert_true((float) $e0['bgPosX'] === (float) $feBasic['bgPosX'], 'enrichment: basic bgPosX matches frontEndTile', $failures, $checks);
    assert_true((float) $e0['bgPosY'] === (float) $feBasic['bgPosY'], 'enrichment: basic bgPosY matches frontEndTile', $failures, $checks);
    // … and the position is computed from the right sprite cell (an independent
    // spritePosition call — breaks any tautology with frontEndTile).
    assert_true((float) $e0['bgPosX'] === (float) $posBasic['x'], 'enrichment: basic bgPosX == spritePosition(spriteCol, spriteRow)', $failures, $checks);
    assert_true((float) $e0['bgPosY'] === (float) $posBasic['y'], 'enrichment: basic bgPosY == spritePosition(spriteCol, spriteRow)', $failures, $checks);
    // And broadType/kind/singleUse are copied verbatim from the raw catalog def.
    assert_true($e0['broadType'] === $defBasic['broadType'], 'enrichment: basic broadType copied from the catalog def', $failures, $checks);
    assert_true($e0['kind'] === $defBasic['kind'], 'enrichment: basic kind copied from the catalog def', $failures, $checks);
    assert_true((bool) $e0['singleUse'] === (bool) $defBasic['singleUse'], 'enrichment: basic singleUse copied from the catalog def', $failures, $checks);

    // Cell (2,2): the special tile, enriched too.
    $e2 = $grid[PlayerBoard::cellKey(2, 2)];
    assert_true($e2['broadType'] === $feSpecial['broadType'], 'enrichment: special broadType matches frontEndTile', $failures, $checks);
    assert_true((bool) $e2['singleUse'] === (bool) $feSpecial['singleUse'], 'enrichment: special singleUse matches frontEndTile', $failures, $checks);
    assert_true((float) $e2['bgPosX'] === (float) $posSpecial['x'], 'enrichment: special bgPosX == spritePosition(spriteCol, spriteRow)', $failures, $checks);
    assert_true((float) $e2['bgPosY'] === (float) $posSpecial['y'], 'enrichment: special bgPosY == spritePosition(spriteCol, spriteRow)', $failures, $checks);

    // An empty cell is NOT enriched (no sprite fields — the FE shows a label).
    $eEmpty = $grid[PlayerBoard::cellKey(1, 1)];
    assert_true($eEmpty['occupied'] === false, 'enrichment: empty cell not occupied', $failures, $checks);
    assert_true(!array_key_exists('broadType', $eEmpty), 'enrichment: empty cell has no broadType', $failures, $checks);
    assert_true(!array_key_exists('bgPosX', $eEmpty), 'enrichment: empty cell has no bgPosX', $failures, $checks);

    // A FAKE id (not in the catalog) is occupied but NOT enriched — the FE falls
    // back to the name-only rendering. This locks in the boundary the enrichment
    // relies on (EstateTiles::byId returns null for an unknown id).
    $g = make_game();
    Table::seedPlayer(1);
    $g->placeEstateTile(1, 0, 1, 'estate-basic-not-a-real-id', 'Fake', PlayerBoard::FACING_UP);
    $grid2 = $g->getEstateGrid(1);
    $eFake = $grid2[PlayerBoard::cellKey(0, 1)];
    assert_true($eFake['occupied'] === true && $eFake['tile_id_str'] === 'estate-basic-not-a-real-id', 'enrichment: a fake id still occupies the cell', $failures, $checks);
    assert_true(!array_key_exists('broadType', $eFake), 'enrichment: a fake id is NOT enriched (name-only fallback)', $failures, $checks);

    // getEstateGridState carries the same enrichment (what getAllDatas sends the
    // front end on setup).
    $g = make_game();
    Table::seedPlayer(1);
    $g->placeEstateTile(1, 0, 0, $basicId, $feBasic['name'], PlayerBoard::FACING_UP);
    $state = $g->getEstateGridState();
    $s0 = $state[1][PlayerBoard::cellKey(0, 0)];
    assert_true(($s0['broadType'] ?? null) === $feBasic['broadType'], 'enrichment: getEstateGridState carries broadType', $failures, $checks);
    assert_true((float) ($s0['bgPosX'] ?? -1) === (float) $feBasic['bgPosX'], 'enrichment: getEstateGridState carries bgPosX', $failures, $checks);
    assert_true((float) ($s0['bgPosY'] ?? -1) === (float) $feBasic['bgPosY'], 'enrichment: getEstateGridState carries bgPosY', $failures, $checks);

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
