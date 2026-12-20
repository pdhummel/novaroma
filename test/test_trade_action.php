<?php
/**
 * Test for the Trade action's real sub-actions (rulebook p.8):
 *
 *   - TradeAction::getArgs carries the shared action args (action id / player /
 *     power) plus the three button gates: `gained` (the power coins already
 *     taken), `coins` (afford the purchase) and `handCount` (>= 2 to discard).
 *   - actGainCoins: gains `power` coins ONCE per Trade action (the flag lives
 *     in the current turn, so it survives a mid-action refresh); emits
 *     resourcesChanged + tradeChanged. A second call throws.
 *   - actDiscardFollowers: exactly 2 cards, both must be in the acting
 *     player's hand; the cards move to the SHARED discard pile (location =
 *     'discard', owner 0) and the hand's indexes are repacked to 0..n-1; +1
 *     coin. Emits tradeFollowersDiscarded to ALL (public part only: playerId
 *     + hand count — no card identities) and, additionally to the discarding
 *     player only (notify->player), the fresh follower_deck state. Plus
 *     resourcesChanged + tradeChanged. Wrong card counts / non-hand cards /
 *     duplicates throw.
 *   - actBuyGood: 1 coin -> 1 good of choice (goods capped at 5, excess
 *     wasted); unknown good / no coin throws. Emits resourcesChanged +
 *     tradeChanged.
 *   - All three are guarded (requireTradeActive) and throw when the active
 *     action is not the Trade action.
 *   - End Action (actFinish) is the inherited completion, available only AFTER
 *     a sub-action (it throws before one); Forfeit (actForfeit) closes once a
 *     sub-action is taken (it throws after one) — the two are mutually
 *     exclusive (rulebook p.7). The "tradeChanged" notification carries the
 *     `subactionTaken` gate. A fresh turn resets the `trade_coins_gained` flag.
 *
 * Stub approach mirrors test_action_forfeit.php: a minimal Table (in-memory
 * player resources + forum layout + an in-memory follower_deck store), a
 * recording notify (all + one) and globals store, then the real Game /
 * ForumArea / PlayerBoard / ForumTurn / ActionStateBase / TradeAction are
 * loaded and the state methods called directly.
 *
 * Run from the project root:  php test/test_trade_action.php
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

    // Recording stand-in for $this->bga->notify (all + player). `all` is
    // recorded as [id, args]; `player` as [playerId, id, args] (the Trade
    // discard sends a private follow-up with the discarding player's fresh deck
    // state).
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
    // forum layout/placements, the emperor placement and the follower_deck)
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
        /** @var array<string, array<string,mixed>> in-memory follower_deck rows,
         *  keyed by follower_id_str. Each row carries every column
         *  getFollowerDeckState projects. */
        public static array $followerDeck = [];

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
            self::$followerDeck = [];
        }

        // Framework read the real Game methods use. The real framework runs the
        // SQL through DbQuery, so we do the same: answer each query from the
        // in-memory store (unmatched reads fall through to []).
        public function getCollectionFromDb($sql)
        {
            return static::DbQuery($sql);
        }

        // The real BGA Table provides getPlayerNameById (the Trade discard's
        // public log message names the player). The stub has no player names, so
        // return a deterministic placeholder (the test only checks that the
        // public notification carries a player_name string).
        public function getPlayerNameById(int $playerId): string
        {
            return 'Player ' . $playerId;
        }

        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;

            // ---- follower_deck -------------------------------------------

            // Trade discard: move a named hand card set to the shared discard
            // pile (location = 'discard', owner 0, arg 0).
            if (preg_match(
                "/UPDATE\s+follower_deck\s+SET\s+location\s*=\s*'discard',\s*owner_player_id\s*=\s*0,\s*location_arg\s*=\s*0\s+WHERE\s+location\s*=\s*'hand'\s+AND\s+owner_player_id\s*=\s*(\d+)\s+AND\s+follower_id_str\s+IN\s*\((.*)\)/is",
                $sql,
                $m
            )) {
                $owner = (int) $m[1];
                preg_match_all("/'([^']*)'/", $m[2], $ids);
                foreach ($ids[1] as $id) {
                    $row = self::$followerDeck[$id] ?? null;
                    if ($row === null || $row['location'] !== 'hand' || (int) $row['owner_player_id'] !== $owner) {
                        continue;
                    }
                    $row['location'] = 'discard';
                    $row['owner_player_id'] = 0;
                    $row['location_arg'] = 0;
                    self::$followerDeck[$id] = $row;
                }
                return;
            }

            // Trade hand re-pack: location_arg = N for one named card.
            if (preg_match("/UPDATE\s+follower_deck\s+SET\s+location_arg\s*=\s*(\d+)\s+WHERE\s+follower_id_str\s*=\s*'([^']*)'/", $sql, $m)) {
                $id = $m[2];
                if (isset(self::$followerDeck[$id])) {
                    self::$followerDeck[$id]['location_arg'] = (int) $m[1];
                }
                return;
            }

            // Hand ids (Trade validation) or hand rows (re-pack read), both
            // over location = 'hand' + owner, ordered by location_arg. Dispatch
            // on which projection the SELECT carries.
            //
            // The real framework's getCollectionFromDb returns the rows KEYED BY
            // THE FIRST SELECT COLUMN (follower_id_str), NOT a sequential 0..n-1
            // list — so the 2-column repack read is returned keyed by
            // follower_id_str here too (mirrors reality; a regression where
            // repackIndexes trusts the foreach key as the new index is caught
            // because the key is then the card id, producing
            // "SET location_arg = follower-<slug>"). The 1-column id reads use
            // array_values because their consumer (followerHandCardIds) array_maps
            // over the values regardless of the key.
            if (preg_match("/SELECT\s+follower_id_str(?:,\s*location_arg)?\s+FROM\s+follower_deck\s+WHERE\s+location\s*=\s*'hand'\s+AND\s+owner_player_id\s*=\s*(\d+)(?:\s+ORDER BY\s+location_arg)?/i", $sql, $m)) {
                $owner = (int) $m[1];
                $rows = array_filter(
                    self::$followerDeck,
                    static fn (array $r) => $r['location'] === 'hand' && (int) $r['owner_player_id'] === $owner
                );
                uasort($rows, static fn (array $a, array $b) => $a['location_arg'] <=> $b['location_arg']);
                if (preg_match('/SELECT\s+follower_id_str\s+FROM\s+follower_deck/i', $sql)) {
                    return array_values(array_map(static fn (array $r) => ['follower_id_str' => $r['follower_id_str']], $rows));
                }
                // Keyed by follower_id_str (like the real framework): repackIndexes
                // must use an explicit counter for the new index, NOT this key.
                $indexed = [];
                foreach ($rows as $r) {
                    $indexed[$r['follower_id_str']] = [
                        'follower_id_str' => $r['follower_id_str'],
                        'location_arg'    => $r['location_arg'],
                    ];
                }
                return $indexed;
            }

            // getFollowerDeckState projection (all 40 columns, full deck).
            if (preg_match("/SELECT\s+follower_id_str,\s*follower_name,\s*type,\s*deck_position,\s*location,\s*location_arg,\s*owner_player_id,\s*facing,\s*bg_pos_x,\s*bg_pos_y\s+FROM\s+follower_deck/i", $sql)) {
                $rows = array_values(self::$followerDeck);
                usort($rows, static fn (array $a, array $b) =>
                    strcmp((string) $a['location'], (string) $b['location']) ?: $a['deck_position'] <=> $b['deck_position']
                );
                return $rows;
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
            // + N (N signed — Trade spends a coin with -1).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*`player_\1`\s*\+\s*(-?\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $delta = (int) $m[2];
                $playerId = (int) $m[3];
                $current = self::$playerResources[$playerId][$resource] ?? 0;
                self::$playerResources[$playerId][$resource] = $current + $delta;
                return;
            }

            // Set form: player_<r> = N (addGood -> setGood, clamped).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
                return;
            }

            // Single-resource read (getCoins / getGood / addPatricians reads).
            if (preg_match('/SELECT\s+`player_(\w+)`\s+AS\s+`value`\s+FROM\s+`player`\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $playerId = (int) $m[2];
                return [['value' => self::$playerResources[$playerId][$resource] ?? 0]];
            }

            // Full player board row (Game::playerResourceRow).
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
    use Bga\Games\NovaRoma\States\TradeAction;

    // Dependency order: GameState (stub, above) -> ForumArea -> PlayerBoard ->
    // Game -> ForumTurn / ActionStateBase -> TradeAction.
    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumTurn.php';
    require __DIR__ . '/../modules/php/ActionStateBase.php';
    require __DIR__ . '/../modules/php/States/TradeAction.php';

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

    /** A follower_deck row (every column getFollowerDeckState projects). */
    function deck_row(string $id, int $deckPosition, string $location, int $owner, int $arg): array
    {
        return [
            'deck_position'   => $deckPosition,
            'follower_id_str' => $id,
            'follower_name'   => strtoupper(str_replace('-', ' ', $id)),
            'type'            => 'permanent',
            'location'        => $location,
            'location_arg'    => $arg,
            'owner_player_id' => $owner,
            'facing'          => 0,
            'bg_pos_x'        => 0.0,
            'bg_pos_y'        => 0.0,
        ];
    }

    /**
     * Seed an in-memory follower_deck: the acting player 1's hand (the given
     * card ids, hand indexes 0..n-1) + a couple of deck + offer cards, so the
     * getFollowerDeckState projection has a realistic full deck to return.
     */
    function seed_hand(array $handIds): void
    {
        Table::$followerDeck = [];
        $position = 0;
        foreach ($handIds as $arg => $id) {
            Table::$followerDeck[$id] = deck_row($id, $position++, 'hand', 1, (int) $arg);
        }
        Table::$followerDeck['f-offer'] = deck_row('f-offer', $position++, 'offer', 0, 0);
        Table::$followerDeck['f-deck-1'] = deck_row('f-deck-1', $position++, 'deck', 0, 0);
        Table::$followerDeck['f-deck-2'] = deck_row('f-deck-2', $position++, 'deck', 0, 0);
    }

    /**
     * A turn with a Patrician already placed at (0,2) — the column action is
     * slot 0 (recruit) and the row action is slot 6 (trade, canonical layout) —
     * both pending, with the (optional) $tradeGained flag. The active action is
     * set separately via actPerformAction.
     */
    function make_trade_turn(Game $g, int $tradeGained = 0): void
    {
        Table::$forumAction = canonicalForum();
        $g->placePatrician(1, 0, 2);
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
            'trade_coins_gained'   => $tradeGained,
        ]);
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order. Slot 6 = trade (the row-2 action).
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

    /** The acting player must be the discarding player and the args must NOT
     *  carry card identities (privacy: the discard pile is not broadcast). */
    function public_discard_payload(Game $g): ?array
    {
        $n = find_notify($g, 'tradeFollowersDiscarded');
        return $n === null ? null : $n[1];
    }

    echo "== Trade action sub-action tests ==\n";

    // -----------------------------------------------------------------------
    // 1. getArgs: the trade button gates (power / gained / coins / handCount).
    // -----------------------------------------------------------------------
    echo "\n[1] TradeAction::getArgs carries the button gates\n";

    $g = make_game();
    seed_hand(['f-0', 'f-1', 'f-2', 'f-3']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);

    $args = (new TradeAction($g))->getArgs();
    assert_true($args['actionId'] === 'action-trade', 'getArgs carries the active action id', $failures, $checks);
    assert_true($args['playerId'] === 1, 'getArgs carries the acting player', $failures, $checks);
    assert_true($args['power'] === 1, 'getArgs carries the Trade power (1 Patrician in row 2, no Emperor)', $failures, $checks);
    assert_true($args['gained'] === false, 'getArgs: the power coins are not yet gained', $failures, $checks);
    assert_true($args['coins'] === 5, 'getArgs carries the acting player coins (5)', $failures, $checks);
    assert_true($args['handCount'] === 4, 'getArgs carries the hand size (4)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. actGainCoins: power coins once; single use; guarded.
    // -----------------------------------------------------------------------
    echo "\n[2] actGainCoins gains power coins, once per Trade action\n";

    $g = make_game();
    seed_hand(['f-0', 'f-1', 'f-2', 'f-3']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    (new TradeAction($g))->actGainCoins(1);

    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 6, 'actGainCoins adds power (1) coins (5 -> 6)', $failures, $checks);
    assert_true(($g->getCurrentTurn()['trade_coins_gained'] ?? 0) === 1, 'actGainCoins sets the per-turn single-use flag', $failures, $checks);
    assert_true((new TradeAction($g))->getArgs()['gained'] === true, 'getArgs reports gained = true after the gain', $failures, $checks);

    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null, 'actGainCoins emits resourcesChanged', $failures, $checks);
    assert_true((int) ($resourcesChanged[1]['id'] ?? 0) === 1 && (int) ($resourcesChanged[1]['coins'] ?? 0) === 6,
        'the resourcesChanged payload is the acting player with 6 coins', $failures, $checks);
    $tradeChanged = find_notify($g, 'tradeChanged');
    assert_true($tradeChanged !== null, 'actGainCoins emits tradeChanged (button re-render)', $failures, $checks);
    assert_true($tradeChanged[1]['gained'] === true && $tradeChanged[1]['coins'] === 6 && $tradeChanged[1]['handCount'] === 4,
        'the tradeChanged payload carries the fresh gates (gained/coins/handCount)', $failures, $checks);

    assert_throws(static fn () => (new TradeAction($g))->actGainCoins(1), 'a second gain is rejected (single use)', $failures, $checks);

    // The Emperor in the row adds +1 power (Patrician + Emperor = 2 coins).
    $g = make_game();
    seed_hand(['f-0', 'f-1']);
    Table::$playerResources = [1 => ['coins' => 0]];
    Table::$emperorPlacement = [['round' => 1, 'grid_x' => 1, 'grid_y' => 2]]; // row 2
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    (new TradeAction($g))->actGainCoins(1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 2, 'the Emperor in the row gives power 2 (2 coins gained)', $failures, $checks);

    // Guarded: the sub-actions throw when the active action is not Trade.
    $g = make_game();
    seed_hand(['f-0', 'f-1', 'f-2', 'f-3']);
    Table::$playerResources = [1 => ['coins' => 1]];
    Table::$forumAction = canonicalForum();
    $g->placePatrician(1, 0, 0); // column = slot 0 (recruit), row = slot 4 (sail)
    $g->setCurrentTurn([
        'player_id'            => 1,
        'patrician_col'        => 0,
        'patrician_row'        => 0,
        'col_action_id_str'    => 'action-recruit',
        'col_action_status'    => Game::TURN_ACTION_PENDING,
        'row_action_id_str'    => 'action-sail',
        'row_action_status'    => Game::TURN_ACTION_PENDING,
        'active_action_id_str' => null,
        'achievement_claimed'  => 0,
        'trade_coins_gained'   => 0,
    ]);
    (new ForumTurn($g))->actPerformAction('action-sail', 1); // SAIL is active
    assert_throws(static fn () => (new TradeAction($g))->actGainCoins(1), 'actGainCoins rejects when another action is active', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actDiscardFollowers(['f-0', 'f-1'], 1), 'actDiscardFollowers rejects when another action is active', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actBuyGood('wheat', 1), 'actBuyGood rejects when another action is active', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. actDiscardFollowers: 2 cards -> shared discard pile + repack + coin,
    //    with the public / private notification split.
    // -----------------------------------------------------------------------
    echo "\n[3] actDiscardFollowers discards 2 hand cards for a Coin\n";

    $g = make_game();
    seed_hand(['f-0', 'f-1', 'f-2', 'f-3']);
    Table::$playerResources = [1 => ['coins' => 0]];
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    (new TradeAction($g))->actDiscardFollowers(['f-1', 'f-3'], 1);

    // The coins: +1.
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'actDiscardFollowers adds 1 coin (0 -> 1)', $failures, $checks);
    // The two cards are in the shared discard pile (no owner).
    assert_true(Table::$followerDeck['f-1']['location'] === 'discard' && Table::$followerDeck['f-1']['owner_player_id'] === 0 && Table::$followerDeck['f-1']['location_arg'] === 0,
        'a discarded card is in the discard pile (owner 0, arg 0)', $failures, $checks);
    assert_true(Table::$followerDeck['f-3']['location'] === 'discard' && Table::$followerDeck['f-3']['owner_player_id'] === 0,
        'the second discarded card is in the discard pile', $failures, $checks);
    // The remaining hand is repacked to 0..n-1 (f-0 -> 0, f-2 -> 1).
    assert_true((int) Table::$followerDeck['f-0']['location_arg'] === 0, 'the first remaining hand card keeps index 0', $failures, $checks);
    assert_true((int) Table::$followerDeck['f-2']['location_arg'] === 1, 'the second remaining hand card is repacked to index 1', $failures, $checks);
    assert_true(Table::$followerDeck['f-0']['location'] === 'hand' && Table::$followerDeck['f-2']['location'] === 'hand',
        'the remaining cards stay in the hand', $failures, $checks);
    assert_true($g->countHandCards(1) === 2, 'the hand now has 2 cards', $failures, $checks);
    assert_true($g->followerHandCardIds(1) === ['f-0', 'f-2'], 'followerHandCardIds returns the repacked hand in index order', $failures, $checks);

    // The PUBLIC notification carries no card identities (only the discarding
    // player + the new hand count for the front end, plus the log's player id /
    // name).
    $public = public_discard_payload($g);
    assert_true($public !== null, 'a tradeFollowersDiscarded notification is sent to all players', $failures, $checks);
    assert_true((int) ($public['playerId'] ?? 0) === 1 && (int) ($public['handCount'] ?? 0) === 2,
        'the public payload is the discarding player + new hand count', $failures, $checks);
    assert_true(array_key_exists('player_id', $public) && array_key_exists('player_name', $public),
        'the public payload carries the log keys (player_id + player_name)', $failures, $checks);
    assert_true(!array_key_exists('followerDeck', $public),
        'the public payload carries no card identities (no followerDeck)', $failures, $checks);

    // The PRIVATE follow-up (notify->player) carries the owner's fresh deck state.
    $private = find_notify($g, 'tradeFollowersDiscarded', true);
    assert_true($private !== null, 'a private tradeFollowersDiscarded follow-up is sent (notify->player)', $failures, $checks);
    assert_true($private[0] === 1, 'the private follow-up is sent to the discarding player only', $failures, $checks);
    $deck = $private[2]['followerDeck'] ?? null;
    assert_true(is_array($deck) && count($deck) === 7, 'the private payload is the owner full follower_deck state (7 cards)', $failures, $checks);
    if (is_array($deck)) {
        $byId = [];
        foreach ($deck as $row) {
            $byId[$row['id']] = $row;
        }
        assert_true(($byId['f-2']['location'] ?? '') === 'hand' && (int) ($byId['f-2']['locationArg'] ?? -1) === 1,
            'the owner view shows the repacked hand (f-2 at index 1)', $failures, $checks);
        assert_true(($byId['f-1']['location'] ?? '') === 'discard' && (int) ($byId['f-1']['ownerPlayerId'] ?? -1) === 0,
            'the owner view shows the discarded card in the shared pile', $failures, $checks);
    }

    // resourcesChanged + tradeChanged are also emitted.
    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null && (int) ($resourcesChanged[1]['coins'] ?? 0) === 1,
        'resourcesChanged carries the +1 coin', $failures, $checks);
    $tradeChanged = find_notify($g, 'tradeChanged');
    assert_true($tradeChanged !== null && $tradeChanged[1]['handCount'] === 2 && $tradeChanged[1]['coins'] === 1,
        'tradeChanged re-checks the gates (hand 2, coins 1)', $failures, $checks);

    // The sub-action is repeatable while the hand still holds 2 cards.
    (new TradeAction($g))->actDiscardFollowers(['f-0', 'f-2'], 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 2, 'a second discard is repeatable (+1 coin, 1 -> 2)', $failures, $checks);
    assert_true($g->countHandCards(1) === 0, 'the hand is now empty', $failures, $checks);

    // Validation: exactly 2 distinct cards, all in the hand.
    $g = make_game();
    seed_hand(['f-0', 'f-1', 'f-2', 'f-3']);
    Table::$playerResources = [1 => ['coins' => 0]];
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    assert_throws(static fn () => (new TradeAction($g))->actDiscardFollowers(['f-0'], 1), 'a single card is rejected (must be exactly 2)', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actDiscardFollowers(['f-0', 'f-1', 'f-2'], 1), 'three cards are rejected (must be exactly 2)', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actDiscardFollowers(['f-0', 'f-0'], 1), 'a duplicated id is rejected (must be 2 distinct cards)', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actDiscardFollowers(['f-0', 'f-offer'], 1), 'a card not in the hand (an offer card) is rejected', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actDiscardFollowers(['f-0', 'zzz'], 1), 'an unknown card id is rejected', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 0, 'a rejected discard gains no coin', $failures, $checks);
    assert_true($g->countHandCards(1) === 4, 'a rejected discard does not touch the hand', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. actBuyGood: 1 coin -> 1 good of choice (cap 5), repeatable.
    // -----------------------------------------------------------------------
    echo "\n[4] actBuyGood spends a Coin for a Good of choice\n";

    $g = make_game();
    seed_hand(['f-0', 'f-1']);
    Table::$playerResources = [1 => ['coins' => 3, 'wheat' => 2, 'wine' => 5]];
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    (new TradeAction($g))->actBuyGood('wheat', 1);

    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 2, 'buying a Good spends 1 coin (3 -> 2)', $failures, $checks);
    assert_true((Table::$playerResources[1]['wheat'] ?? 0) === 3, 'the chosen Good is gained (wheat 2 -> 3)', $failures, $checks);
    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null && (int) ($resourcesChanged[1]['coins'] ?? 0) === 2 && (int) ($resourcesChanged[1]['wheat'] ?? 0) === 3,
        'resourcesChanged carries the spent coin + gained good', $failures, $checks);
    $tradeChanged = find_notify($g, 'tradeChanged');
    assert_true($tradeChanged !== null && $tradeChanged[1]['coins'] === 2, 'tradeChanged re-checks affordability (coins 2)', $failures, $checks);

    // Repeatable, and the good cap (5) is clamped (excess wasted).
    (new TradeAction($g))->actBuyGood('wine', 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 1, 'a second purchase spends another coin (2 -> 1)', $failures, $checks);
    assert_true((Table::$playerResources[1]['wine'] ?? 0) === 5, 'a Good at its cap of 5 stays at 5 (excess wasted, coin still spent)', $failures, $checks);

    (new TradeAction($g))->actBuyGood('wood', 1);
    assert_throws(static fn () => (new TradeAction($g))->actBuyGood('wood', 1), 'buying with no Coins left is rejected', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actBuyGood('bogus', 1), 'an unknown good is rejected (no state change — still 0 coins)', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actBuyGood('wheat', 1), 'a buy with no Coins is still rejected after the unknown-good attempt', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. The Forfeit / End-Action gate end-to-end for the Trade action, plus the
    //    per-turn flag lifecycle.
    // -----------------------------------------------------------------------
    echo "\n[5] End Action / Forfeit gate and the per-turn flag lifecycle\n";

    // A fresh Trade action: End Action (actFinish) is NOT available yet, and
    // Forfeit IS.
    $g = make_game();
    seed_hand(['f-0', 'f-1']);
    Table::$playerResources = [1 => ['coins' => 0]];
    make_trade_turn($g);
    (new ForumTurn($g))->actPerformAction('action-trade', 1);
    assert_true(!$g->hasActionSubActionTaken(), 'a fresh Trade action starts with no sub-action taken', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actFinish(1), 'End Action (actFinish) is rejected before any sub-action', $failures, $checks);

    // Taking a sub-action (Gain Coins) flips the gate: Forfeit now closes and
    // End Action opens, and the tradeChanged notification carries the new flag.
    (new TradeAction($g))->actGainCoins(1);
    assert_true($g->hasActionSubActionTaken(), 'actGainCoins marks a sub-action taken (opens End Action)', $failures, $checks);
    assert_throws(static fn () => (new TradeAction($g))->actForfeit(1), 'Forfeit (actForfeit) is rejected once a sub-action has been taken', $failures, $checks);
    $tradeChanged = find_notify($g, 'tradeChanged');
    assert_true($tradeChanged !== null && $tradeChanged[1]['subactionTaken'] === true,
        'the tradeChanged notification carries subactionTaken = true after the gain', $failures, $checks);

    // End Action is now available: it completes the Trade action.
    $next = (new TradeAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'actFinish (End Action) returns ForumTurn', $failures, $checks);
    assert_true($g->getCurrentTurn()['row_action_status'] === Game::TURN_ACTION_PERFORMED, 'actFinish marks the Trade action performed', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actFinish clears the active action', $failures, $checks);

    // A fresh turn (ForumTurn::onEnteringState with no turn in progress) starts
    // with the per-turn flags reset.
    $g = make_game();
    (new ForumTurn($g))->onEnteringState(1);
    $turn = $g->getCurrentTurn();
    assert_true(array_key_exists('trade_coins_gained', $turn), 'a fresh turn carries the trade_coins_gained flag', $failures, $checks);
    assert_true($turn['trade_coins_gained'] === 0, 'a fresh turn starts with the gain flag reset (0)', $failures, $checks);
    assert_true(array_key_exists('action_subaction_taken', $turn), 'a fresh turn carries the action_subaction_taken flag', $failures, $checks);
    assert_true($turn['action_subaction_taken'] === 0, 'a fresh turn starts with the sub-action flag reset (0)', $failures, $checks);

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
