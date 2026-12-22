<?php
/**
 * Test for the Recruit action's real sub-actions (rulebook p.9):
 *
 *   - RecruitAction::getArgs carries the shared action args (action id / player /
 *     power) plus the button gates: handCount, rowCount, coins, influence and
 *     `drawn` (the single-use draw flag).
 *   - actDrawFollowers (step 1): draw `power` Follower Cards, the player picking
 *     the specific Offer cards to take PLUS a count from the face-down deck (the
 *     two must sum to the power). Offer cards move to the hand (offer is NOT
 *     refilled), deck cards are drawn from the top; single-use (the per-turn
 *     `recruit_drawn` flag). If the deck cannot supply the count, the discard pile
 *     is reshuffled first (p.9). Wrong sums / non-offer cards / a too-short deck
 *     throw.
 *   - actDiscardFollowerRow (the 8th-follower room-maker): discard one played
 *     Follower from the Follower Row to the shared discard pile and repack the row.
 *     A card not in the row throws.
 *   - actPlayFollower (step 2): play exactly one Follower from the hand to the row,
 *     paying the cost by power (p1 -> 2 coins, p2 -> 1 coin, p3 -> free) plus +1
 *     Influence from the 4th Follower onward (even when free). A full row, a
 *     non-hand card, or an unaffordable cost throw.
 *   - actDiscardToSix (step 3): discard the excess (handCount - 6) from the hand to
 *     the shared discard pile; wrong count / non-hand card / a hand at the cap throw.
 *   - reshuffleFollowerDeck: an empty deck + a non-empty discard pile reshuffles the
 *     discard into a new deck (used by actDrawFollowers when the deck is short).
 *   - All four are guarded (requireRecruitActive) and throw when the active action
 *     is not Recruit; the inherited End Action (actFinish) / Forfeit (actForfeit)
 *     gate works (Forfeit before any sub-action, End Action after).
 *
 * Stub approach mirrors test_trade_action.php: a minimal Table (in-memory player
 * resources + forum layout + an in-memory follower_deck store), a recording notify
 * (all + player) and globals store, then the real Game / ForumArea / PlayerBoard /
 * FollowerCards / ForumTurn / ActionStateBase / RecruitAction are loaded and the
 * state methods called directly.
 *
 * Run from the project root:  php test/test_recruit_action.php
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
    // as [id, args]; `player` as [playerId, id, args] (Recruit's deck change sends
    // a private follow-up with the acting player's fresh full deck).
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

    // Minimal stand-in so `class Game extends \Bga\GameFramework\Table` resolves at
    // declaration time, plus an in-memory mini-DB (player resources, the forum
    // layout/placements, the emperor placement and the follower_deck) answered by
    // getCollectionFromDb. The constructor is never called (newInstanceWithoutConstructor).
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
        /** @var array<int, array<string,int>> in-memory `player` resources, keyed
         *  by player_id then by resource suffix (e.g. "coins"). */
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

        // Framework read the real Game methods use. The real framework runs the SQL
        // through DbQuery, so we do the same: answer each query from the in-memory
        // store (unmatched reads fall through to []).
        public function getCollectionFromDb($sql)
        {
            return static::DbQuery($sql);
        }

        // The real BGA Table provides getPlayerNameById (Recruit's public log
        // message names the player). The stub has no player names, so return a
        // deterministic placeholder (the test only checks the public notification
        // carries a player_name string).
        public function getPlayerNameById(int $playerId): string
        {
            return 'Player ' . $playerId;
        }

        public static function DbQuery($sql)
        {
            self::$queries[] = (string) $sql;
            $sql = (string) $sql;

            // ---- follower_deck -------------------------------------------

            // COUNT(*) AS n over a location + owner (countDeckCards /
            // followerRowCount).
            if (preg_match("/SELECT\s+COUNT\(\*\)\s+AS\s+n\s+FROM\s+follower_deck\s+WHERE\s+location\s*=\s*'(\w+)'\s+AND\s+owner_player_id\s*=\s*(\d+)/i", $sql, $m)) {
                $n = count(self::deckRowsByLocation($m[1], (int) $m[2]));
                return [['n' => $n]];
            }

            // MAX(deck_position) (reshuffle: the fresh positions start just above it).
            if (preg_match("/SELECT\s+MAX\(deck_position\)\s+AS\s+m\s+FROM\s+follower_deck/i", $sql)) {
                $max = 0;
                foreach (self::$followerDeck as $r) {
                    $max = max($max, (int) $r['deck_position']);
                }
                return [['m' => $max]];
            }

            // Top of the draw deck (drawFollowerFromDeckToHand): lowest deck_position.
            if (preg_match("/SELECT\s+follower_id_str\s+FROM\s+follower_deck\s+WHERE\s+location\s*=\s*'deck'\s+AND\s+owner_player_id\s*=\s*0\s+ORDER BY\s+deck_position/i", $sql)) {
                $rows = self::deckRowsByLocation('deck', 0);
                usort($rows, static fn (array $a, array $b) => $a['deck_position'] <=> $b['deck_position']);
                if ($rows === []) {
                    return [];
                }
                return [['follower_id_str' => $rows[0]['follower_id_str']]];
            }

            // Follower Offer ids (followerOfferCardIds): location='offer', slot order.
            if (preg_match("/SELECT\s+follower_id_str\s+FROM\s+follower_deck\s+WHERE\s+location\s*=\s*'offer'\s+AND\s+owner_player_id\s*=\s*0\s+ORDER BY\s+location_arg/i", $sql)) {
                $rows = self::deckRowsByLocation('offer', 0);
                uasort($rows, static fn (array $a, array $b) => $a['location_arg'] <=> $b['location_arg']);
                return array_values(array_map(static fn (array $r) => ['follower_id_str' => $r['follower_id_str']], $rows));
            }

            // Discard pile ids (reshuffleFollowerDeck read): location='discard', deck order.
            if (preg_match("/SELECT\s+follower_id_str\s+FROM\s+follower_deck\s+WHERE\s+location\s*=\s*'discard'\s+AND\s+owner_player_id\s*=\s*0\s+ORDER BY\s+deck_position/i", $sql)) {
                $rows = self::deckRowsByLocation('discard', 0);
                usort($rows, static fn (array $a, array $b) => $a['deck_position'] <=> $b['deck_position']);
                return array_values(array_map(static fn (array $r) => ['follower_id_str' => $r['follower_id_str']], $rows));
            }

            // Hand / row / offer ids or rows (followerHandCardIds /
            // followerRowCardIds / followerOfferCardIds and the repack read):
            // location in {hand,row,offer} + owner, by location_arg. Dispatch on
            // which projection the SELECT carries.
            //
            // The offer repack (refillFollowerOffer's slide, repackIndexes(0,
            // 'offer')) is the 2-column read for location='offer', owner 0; the
            // 1-column followerOfferCardIds read (also location='offer', owner 0)
            // is matched by the more specific handler above and never reaches here.
            //
            // The real framework's getCollectionFromDb returns the rows KEYED BY
            // THE FIRST SELECT COLUMN (follower_id_str), NOT a sequential 0..n-1
            // list — so the 2-column repack read is returned keyed by
            // follower_id_str here too (mirrors reality; a regression where
            // repackIndexes trusts the foreach key as the new index is caught
            // because the key is then the card id, producing
            // "SET location_arg = follower-<slug>"). The 1-column id reads use
            // array_values because their consumers (followerHandCardIds /
            // followerRowCardIds / followerOfferCardIds) array_map over the values
            // regardless of the key.
            if (preg_match("/SELECT\s+follower_id_str(?:,\s*location_arg)?\s+FROM\s+follower_deck\s+WHERE\s+location\s*=\s*'(hand|row|offer)'\s+AND\s+owner_player_id\s*=\s*(\d+)(?:\s+ORDER BY\s+location_arg)?/i", $sql, $m)) {
                $rows = self::deckRowsByLocation($m[1], (int) $m[2]);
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

            // Generic follower_deck UPDATE: parse the SET assignments + the WHERE
            // (id or IN, with optional location/owner guards) and apply to the
            // matching in-memory row(s). Covers moveFollowerToHand,
            // playFollowerToRow, discardFollowerFromRow, the hand-discard (IN ...),
            // the hand/row repack, and the reshuffle move.
            if (preg_match("/UPDATE\s+follower_deck\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is", $sql, $m)) {
                $assignments = self::parseAssignments($m[1]);
                $where = $m[2];
                $ids = [];
                if (preg_match("/follower_id_str\s+IN\s*\((.*)\)/i", $where, $inM)) {
                    preg_match_all("/'([^']*)'/", $inM[1], $all);
                    $ids = $all[1];
                } elseif (preg_match("/follower_id_str\s*=\s*'([^']*)'/i", $where, $eqM)) {
                    $ids = [$eqM[1]];
                }
                $guardLoc = self::stringOrNullFrom($where, "location\s*=\s*'([^']*)'");
                $guardOwner = self::intOrNullFrom($where, "owner_player_id\s*=\s*(\d+)");
                foreach ($ids as $id) {
                    $row = self::$followerDeck[$id] ?? null;
                    if ($row === null) {
                        continue;
                    }
                    if ($guardLoc !== null && $row['location'] !== $guardLoc) {
                        continue;
                    }
                    if ($guardOwner !== null && (int) $row['owner_player_id'] !== $guardOwner) {
                        continue;
                    }
                    foreach ($assignments as $col => $val) {
                        $row[$col] = $val;
                    }
                    self::$followerDeck[$id] = $row;
                }
                return;
            }

            // getFollowerDeckState / getPublicFollowerDeckState projection (all 10
            // columns, full deck).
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

            // countPatriciansThisRound (round + player_id + kind) AND
            // patricianCountInLine (round + player_id + kind + col|row): parse
            // whichever filters the query carries.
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
                $actionId = self::stringOrNullFrom($sql, "`action_id_str`\s*=\s*'([^']*)'");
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

            // Increment form (addCoins / addPatricians / addInfluence-via-set is
            // below): player_<r> = player_<r> + N (N signed — the play spends with
            // -N).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*`player_\1`\s*\+\s*(-?\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $delta = (int) $m[2];
                $playerId = (int) $m[3];
                $current = self::$playerResources[$playerId][$resource] ?? 0;
                self::$playerResources[$playerId][$resource] = $current + $delta;
                return;
            }

            // Set form: player_<r> = N (setGood / setInfluence / setArtisans).
            if (preg_match('/UPDATE\s+`player`\s+SET\s+`player_(\w+)`\s*=\s*(\d+)\s+WHERE\s+`player_id`\s*=\s*(\d+)/i', $sql, $m)) {
                $resource = $m[1];
                $value = (int) $m[2];
                $playerId = (int) $m[3];
                self::$playerResources[$playerId][$resource] = $value;
                return;
            }

            // Single-resource read (getCoins / getInfluence / getGood / addPatricians reads).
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

        // The follower_deck rows at $location (optionally filtered to $owner),
        // copied (so the in-memory store is not aliased by the caller).
        private static function deckRowsByLocation(string $location, ?int $owner = null): array
        {
            return array_values(array_filter(
                self::$followerDeck,
                static fn (array $r) => $r['location'] === $location
                    && ($owner === null || (int) $r['owner_player_id'] === $owner)
            ));
        }

        // Parse a "col = value, col2 = value2, ..." SET clause into a map. String
        // values keep their quotes stripped; integer values are cast.
        private static function parseAssignments(string $s): array
        {
            $out = [];
            foreach (explode(',', $s) as $piece) {
                if (preg_match("/^\s*(\w+)\s*=\s*'([^']*)'\s*$/", $piece, $m)) {
                    $out[$m[1]] = $m[2];
                } elseif (preg_match("/^\s*(\w+)\s*=\s*(-?\d+)\s*$/", $piece, $m)) {
                    $out[$m[1]] = (int) $m[2];
                }
            }
            return $out;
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

        private static function stringOrNullFrom(string $sql, string $pattern): ?string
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

namespace Bga\GameFramework\Actions\Types {
    // Minimal stand-ins for the action parameter attributes the real framework
    // applies (Recruit's actDrawFollowers / actDiscardToSix take a #[JsonParam]
    // array). The test passes already-decoded arrays, so the attribute is a no-op.
    #[\Attribute]
    class JsonParam
    {
    }

    #[\Attribute]
    class IntArrayParam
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
    use Bga\Games\NovaRoma\FollowerCards;
    use Bga\Games\NovaRoma\ForumArea;
    use Bga\Games\NovaRoma\Game;
    use Bga\Games\NovaRoma\States\ForumTurn;
    use Bga\Games\NovaRoma\States\RecruitAction;

    // Dependency order: GameState (stub, above) -> ForumArea -> PlayerBoard ->
    // FollowerCards -> Game -> ForumTurn / ActionStateBase -> RecruitAction.
    require __DIR__ . '/../modules/php/ForumArea.php';
    require __DIR__ . '/../modules/php/PlayerBoard.php';
    require __DIR__ . '/../modules/php/FollowerCards.php';
    require __DIR__ . '/../modules/php/Hippodrome.php';
    require __DIR__ . '/../modules/php/Game.php';
    require __DIR__ . '/../modules/php/States/ForumTurn.php';
    require __DIR__ . '/../modules/php/ActionStateBase.php';
    require __DIR__ . '/../modules/php/States/RecruitAction.php';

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
    function deck_row(string $id, int $position, string $location, int $owner, int $arg, int $facing = 0): array
    {
        return [
            'deck_position'   => $position,
            'follower_id_str' => $id,
            'follower_name'   => strtoupper(str_replace('-', ' ', $id)),
            'type'            => 'permanent',
            'location'        => $location,
            'location_arg'    => $arg,
            'owner_player_id' => $owner,
            'facing'          => $facing,
            'bg_pos_x'        => 0.0,
            'bg_pos_y'        => 0.0,
        ];
    }

    /**
     * Seed an in-memory follower_deck with explicit sections, assigning unique
     * deck positions (0, 1, 2, ...) in the order hand, offer, row, deck, discard.
     * $handIds / $rowIds are hand-indexed / row-indexed (0..n-1); $offerSlots are
     * offer-slotted (0..3); $deckIds are top-first (lowest position first);
     * $discardIds are the shared discard pile.
     */
    function seed_deck(array $handIds, array $offerSlots, array $deckIds, array $rowIds = [], array $discardIds = []): void
    {
        Table::$followerDeck = [];
        $position = 0;
        foreach ($handIds as $i => $id) {
            Table::$followerDeck[$id] = deck_row($id, $position++, 'hand', 1, (int) $i);
        }
        foreach ($offerSlots as $slot => $id) {
            Table::$followerDeck[$id] = deck_row($id, $position++, 'offer', 0, (int) $slot);
        }
        foreach ($rowIds as $i => $id) {
            Table::$followerDeck[$id] = deck_row($id, $position++, 'row', 1, (int) $i);
        }
        foreach ($deckIds as $id) {
            Table::$followerDeck[$id] = deck_row($id, $position++, 'deck', 0, 0);
        }
        foreach ($discardIds as $id) {
            Table::$followerDeck[$id] = deck_row($id, $position++, 'discard', 0, 0);
        }
    }

    /**
     * The canonical (unshuffled) Forum layout: slot => action id, matching
     * ForumArea::TILES reading order. Slot 0 = recruit (the column-0 action).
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
     * A turn with the Recruit action active and a chosen power. The Patrician is
     * placed in column 0 (slot 0 = recruit, the column action) and, for power 2/3,
     * a second Patrician in column 0 (and for power 3, the Emperor in column 0).
     * The column action is recruit and the row action is trade (canonical layout),
     * both pending; recruit is then marked the active action.
     */
    function make_recruit_turn(Game $g, int $power = 1): void
    {
        Table::$forumAction = canonicalForum();
        // Column 0 = recruit; place Patrician(s) there to set the power.
        $g->placePatrician(1, 0, 2);
        if ($power >= 2) {
            $g->placePatrician(1, 0, 0);
        }
        if ($power >= 3) {
            // Emperor in column 0 (grid_x = 0) adds +1.
            Table::$emperorPlacement = [['round' => 1, 'grid_x' => 0, 'grid_y' => 2]];
        }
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
            'recruit_drawn'        => 0,
            'recruit_played'       => 0,
        ]);
        (new ForumTurn($g))->actPerformAction('action-recruit', 1);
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

    echo "== Recruit action sub-action tests ==\n";

    // -----------------------------------------------------------------------
    // 0. The pure play-cost helpers (FollowerCards) — the single source of truth.
    // -----------------------------------------------------------------------
    echo "\n[0] FollowerCards play cost (coins by power + Influence from the 4th)\n";

    assert_true(FollowerCards::playCoinCost(1) === 2, 'power 1 costs 2 Coins to play', $failures, $checks);
    assert_true(FollowerCards::playCoinCost(2) === 1, 'power 2 costs 1 Coin to play', $failures, $checks);
    assert_true(FollowerCards::playCoinCost(3) === 0, 'power 3 plays for free', $failures, $checks);
    assert_true(FollowerCards::playCoinCost(0) === 2, 'a sub-1 power falls back to the 2-Coin cost', $failures, $checks);
    assert_true(FollowerCards::playCoinCost(4) === 0, 'an over-3 power falls back to the free cost', $failures, $checks);

    // The 1st/2nd/3rd followers cost no Influence; the 4th and after do.
    assert_true(FollowerCards::playInfluenceCost(0) === 0, 'the 1st Follower (row empty) costs no Influence', $failures, $checks);
    assert_true(FollowerCards::playInfluenceCost(1) === 0, 'the 2nd Follower costs no Influence', $failures, $checks);
    assert_true(FollowerCards::playInfluenceCost(2) === 0, 'the 3rd Follower (the last free one) costs no Influence', $failures, $checks);
    assert_true(FollowerCards::playInfluenceCost(3) === 1, 'the 4th Follower costs +1 Influence', $failures, $checks);
    assert_true(FollowerCards::playInfluenceCost(6) === 1, 'the 7th Follower costs +1 Influence', $failures, $checks);

    assert_true(FollowerCards::totalPlayCost(1, 0) === ['coins' => 2, 'influence' => 0], 'total cost (p1, 1st) = 2 coins, no influence', $failures, $checks);
    assert_true(FollowerCards::totalPlayCost(3, 3) === ['coins' => 0, 'influence' => 1], 'total cost (p3 free, 4th) = 0 coins + 1 influence (even when free)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 1. getArgs: the recruit button gates.
    // -----------------------------------------------------------------------
    echo "\n[1] RecruitAction::getArgs carries the button gates\n";

    $g = make_game();
    seed_deck(['h-0', 'h-1', 'h-2', 'h-3'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);

    $args = (new RecruitAction($g))->getArgs();
    assert_true($args['actionId'] === 'action-recruit', 'getArgs carries the active action id', $failures, $checks);
    assert_true($args['playerId'] === 1, 'getArgs carries the acting player', $failures, $checks);
    assert_true($args['power'] === 1, 'getArgs carries the Recruit power (1 Patrician in column 0, no Emperor)', $failures, $checks);
    assert_true($args['handCount'] === 4, 'getArgs carries the hand size (4)', $failures, $checks);
    assert_true($args['rowCount'] === 0, 'getArgs carries the row size (0)', $failures, $checks);
    assert_true($args['coins'] === 5, 'getArgs carries the acting player coins (5)', $failures, $checks);
    assert_true($args['influence'] === 3, 'getArgs carries the acting player influence (3)', $failures, $checks);
    assert_true($args['drawn'] === false, 'getArgs: the draw has not happened yet (drawn = false)', $failures, $checks);
    assert_true($args['played'] === false, 'getArgs: no Follower played yet (played = false)', $failures, $checks);
    assert_true($args['subactionTaken'] === false, 'getArgs: no sub-action taken on a fresh action', $failures, $checks);

    // -----------------------------------------------------------------------
    // 2. actDrawFollowers: draw power cards (offer picks + deck count), single use.
    // -----------------------------------------------------------------------
    echo "\n[2] actDrawFollowers draws power cards (specific offer + deck count)\n";

    // 2a. Draw 2 from the offer (power 2, deckCount 0): both cards move to the
    // hand and the offer is NOT refilled (the per-turn refresh is at turn end, in
    // NextPlayer — see test_action_forfeit). The untouched cards keep their slots,
    // leaving a gap; the draw is single-use.
    $g = make_game();
    seed_deck(['h-0', 'h-1'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1', 'd-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 2);
    (new RecruitAction($g))->actDrawFollowers(['o-1', 'o-2'], 0, 1);

    assert_true(Table::$followerDeck['o-1']['location'] === 'hand' && (int) Table::$followerDeck['o-1']['owner_player_id'] === 1,
        'an offered card is drawn into the hand (owner = the player)', $failures, $checks);
    assert_true(Table::$followerDeck['o-2']['location'] === 'hand' && (int) Table::$followerDeck['o-2']['owner_player_id'] === 1,
        'the second offered card is drawn into the hand', $failures, $checks);
    assert_true($g->followerHandCardIds(1) === ['h-0', 'h-1', 'o-1', 'o-2'], 'the drawn cards are appended to the hand in the picked order', $failures, $checks);
    assert_true($g->countHandCards(1) === 4, 'the hand grew by the 2 drawn cards (2 -> 4)', $failures, $checks);
    // The offer is NOT refilled after the draw (p.9 / §7: the per-turn refresh is
    // at turn end, in NextPlayer). The 2 untouched cards keep their slots (o-0 at
    // slot 0, o-3 at slot 3), leaving a gap at slots 1,2; the deck is untouched.
    assert_true($g->followerOfferCardIds() === ['o-0', 'o-3'],
        'the offer is NOT refilled: the untouched cards keep their slots (o-0 at 0, o-3 at 3), leaving a gap', $failures, $checks);
    assert_true($g->countDeckCards() === 3, 'the deck is untouched (no refill drew from it; still 3)', $failures, $checks);
    assert_true((int) Table::$followerDeck['o-0']['location_arg'] === 0 && (int) Table::$followerDeck['o-3']['location_arg'] === 3,
        'the untouched offer cards keep their original slots (o-0 -> 0, o-3 -> 3)', $failures, $checks);
    assert_true(($g->getCurrentTurn()['recruit_drawn'] ?? 0) === 1, 'actDrawFollowers sets the per-turn single-use flag', $failures, $checks);
    assert_true((new RecruitAction($g))->getArgs()['drawn'] === true, 'getArgs reports drawn = true after the draw', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'actDrawFollowers marks a sub-action taken (opens End Action)', $failures, $checks);

    // A second draw is rejected (single use).
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['o-0'], 0, 1), 'a second draw is rejected (single use)', $failures, $checks);

    // 2b. A mix: 1 offer + 1 from the deck (power 2). The offer is NOT refilled
    // after the draw (the per-turn refresh is at turn end, in NextPlayer).
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1', 'd-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 2);
    (new RecruitAction($g))->actDrawFollowers(['o-0'], 1, 1);
    assert_true(in_array('o-0', $g->followerHandCardIds(1), true), 'the picked offer card is in the hand', $failures, $checks);
    assert_true(in_array('d-0', $g->followerHandCardIds(1), true), 'the top deck card (d-0) is drawn into the hand', $failures, $checks);
    assert_true(!in_array('d-0', $g->followerOfferCardIds(), true) && Table::$followerDeck['d-0']['location'] === 'hand',
        'the drawn deck card left the draw deck', $failures, $checks);
    // The offer is NOT refilled (p.9 / §7): the 3 untouched cards (o-1, o-2, o-3)
    // keep their slots (1, 2, 3), leaving a gap at slot 0. The deck lost only d-0
    // to the hand (d-1, d-2 remain; nothing was drawn to the offer).
    assert_true($g->countDeckCards() === 2, 'the deck lost only d-0 to the hand (3 -> 2; nothing drawn to the offer)', $failures, $checks);
    assert_true($g->followerOfferCardIds() === ['o-1', 'o-2', 'o-3'],
        'the offer is NOT refilled: the untouched cards keep their slots (o-1 at 1, o-2 at 2, o-3 at 3), leaving a gap at slot 0', $failures, $checks);

    // 2c. All from the deck (power 3, deckCount 3): the three top cards, in order.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1', 'd-2', 'd-3']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 3);
    (new RecruitAction($g))->actDrawFollowers([], 3, 1);
    assert_true($g->followerHandCardIds(1) === ['h-0', 'd-0', 'd-1', 'd-2'], 'all three deck cards are drawn in deck order (top first)', $failures, $checks);
    assert_true($g->countDeckCards() === 1, 'the draw deck lost its 3 top cards (4 -> 1)', $failures, $checks);

    // 2d. Validation: the offer + deck count must equal the power.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1', 'd-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 2);
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers([], 1, 1), 'a draw short of the power (1 of 2) is rejected', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['o-0', 'o-1', 'o-2'], 0, 1), 'a draw over the power (3 of 2) is rejected', $failures, $checks);
    assert_true($g->countHandCards(1) === 1, 'a rejected draw does not touch the hand', $failures, $checks);

    // 2e. A picked card must be in the offer (a hand / deck / unknown card is rejected).
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1', 'd-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['h-0'], 0, 1), 'a hand card cannot be "drawn" (not in the offer)', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['d-0'], 0, 1), 'a deck card cannot be "drawn" as an offer pick', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['zzz'], 0, 1), 'an unknown card id is rejected', $failures, $checks);
    assert_true($g->countHandCards(1) === 1, 'a rejected offer pick does not touch the hand', $failures, $checks);

    // 2e'. Duplicates are de-duplicated (array_unique): ['o-0','o-0'] is one card,
    // so at power 2 (which needs 2) it is short and rejected.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1', 'd-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 2);
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['o-0', 'o-0'], 0, 1), 'a duplicated offer pick de-dupes to one card (1 of 2 power) and is rejected', $failures, $checks);
    assert_true($g->countHandCards(1) === 1, 'a rejected duplicated pick does not touch the hand', $failures, $checks);

    // 2f. Reshuffle: a deck count the deck cannot supply reshuffles the discard first.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], [], ['r-0', 'r-1'], ['x-0', 'x-1', 'x-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 3);
    (new RecruitAction($g))->actDrawFollowers([], 3, 1);
    // The 3 discard cards reshuffled into the deck and were all drawn to the hand.
    $hand = $g->followerHandCardIds(1);
    assert_true(in_array('x-0', $hand, true) && in_array('x-1', $hand, true) && in_array('x-2', $hand, true),
        'a too-short deck is reshuffled from the discard, then drawn (x-0..x-2 in the hand)', $failures, $checks);
    assert_true(count($hand) === 4, 'the hand gained the 3 reshuffled cards (1 -> 4)', $failures, $checks);
    assert_true($g->countDeckCards() === 0, 'the reshuffled deck is now empty (all 3 drawn)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 3. actDiscardFollowerRow: discard a played Follower (8th-follower room-maker).
    // -----------------------------------------------------------------------
    echo "\n[3] actDiscardFollowerRow discards a row Follower and repacks the row\n";

    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0'], ['r-0', 'r-1', 'r-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 1);
    (new RecruitAction($g))->actDiscardFollowerRow('r-1', 1);

    assert_true(Table::$followerDeck['r-1']['location'] === 'discard' && (int) Table::$followerDeck['r-1']['owner_player_id'] === 0 && (int) Table::$followerDeck['r-1']['location_arg'] === 0,
        'the discarded row card is in the shared discard pile (owner 0, arg 0)', $failures, $checks);
    assert_true($g->followerRowCount(1) === 2, 'the row shrank by 1 (3 -> 2)', $failures, $checks);
    assert_true($g->followerRowCardIds(1) === ['r-0', 'r-2'], 'the row is repacked in order (r-0, r-2)', $failures, $checks);
    assert_true((int) Table::$followerDeck['r-0']['location_arg'] === 0 && (int) Table::$followerDeck['r-2']['location_arg'] === 1,
        'the remaining row cards are repacked to indexes 0 and 1', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'actDiscardFollowerRow marks a sub-action taken', $failures, $checks);

    // A card not in the row is rejected.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0'], ['r-0', 'r-1', 'r-2']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardFollowerRow('h-0', 1), 'a hand card cannot be discarded from the row', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardFollowerRow('zzz', 1), 'an unknown card id is rejected', $failures, $checks);
    assert_true($g->followerRowCount(1) === 3, 'a rejected row-discard does not touch the row', $failures, $checks);

    // -----------------------------------------------------------------------
    // 4. actPlayFollower: play one Follower, paying the cost by power (+ Influence).
    // -----------------------------------------------------------------------
    echo "\n[4] actPlayFollower plays one Follower for the power-dependent cost\n";

    // 4a. Power 1, 1st Follower: 2 Coins, no Influence.
    $g = make_game();
    seed_deck(['h-0', 'h-1'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 3, 'power 1 spends 2 Coins (5 -> 3)', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 3, 'the 1st Follower pays no Influence (3 -> 3)', $failures, $checks);
    assert_true(Table::$followerDeck['h-0']['location'] === 'row' && (int) Table::$followerDeck['h-0']['owner_player_id'] === 1,
        'the played Follower is face up in the Follower Row (owner = the player)', $failures, $checks);
    assert_true($g->followerRowCount(1) === 1, 'the row grew by 1 (0 -> 1)', $failures, $checks);
    assert_true($g->followerHandCardIds(1) === ['h-1'], 'the played Follower left the hand (repacked to [h-1])', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'actPlayFollower marks a sub-action taken', $failures, $checks);

    // 4b. Power 2, 1st Follower: 1 Coin.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 4, 'influence' => 3]];
    make_recruit_turn($g, 2);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 3, 'power 2 spends 1 Coin (4 -> 3)', $failures, $checks);

    // 4c. Power 3, 1st Follower: free (no Coins).
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 4, 'influence' => 3]];
    make_recruit_turn($g, 3);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 4, 'power 3 plays for free (no Coins spent, 4 -> 4)', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 3, 'a free power-3 play still pays no Influence (1st Follower)', $failures, $checks);

    // 4d. The 4th Follower (row already has 3): +1 Influence on top of the Coins.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0'], ['r-0', 'r-1', 'r-2']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 3, 'the 4th Follower at power 1 still costs 2 Coins (5 -> 3)', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 2, 'the 4th Follower pays +1 Influence (3 -> 2)', $failures, $checks);
    assert_true($g->followerRowCount(1) === 4, 'the row grew to 4 (the 4th Follower)', $failures, $checks);

    // 4e. The 4th Follower at power 3 (free): the +1 Influence is STILL paid.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0'], ['r-0', 'r-1', 'r-2']);
    Table::$playerResources = [1 => ['coins' => 4, 'influence' => 1]];
    make_recruit_turn($g, 3);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 4, 'a free power-3 play spends no Coins even for the 4th Follower', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 0, 'the 4th Follower pays +1 Influence even when the play is otherwise free (1 -> 0)', $failures, $checks);

    // 4f. A full row (7) rejects the 8th until a row-discard frees a slot.
    $g = make_game();
    seed_deck(['h-0'], ['o-0'], ['d-0'], ['r-0', 'r-1', 'r-2', 'r-3', 'r-4', 'r-5', 'r-6']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('h-0', 1), 'a full row (7) rejects an 8th Follower', $failures, $checks);
    // After discarding from the row, the 8th (now the 7th) is playable.
    (new RecruitAction($g))->actDiscardFollowerRow('r-0', 1);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);
    assert_true($g->followerRowCount(1) === 7, 'after a row-discard, the row holds 7 again (the new Follower replaces the discarded)', $failures, $checks);
    assert_true(Table::$followerDeck['h-0']['location'] === 'row', 'the new Follower is in the row', $failures, $checks);
    assert_true(Table::$followerDeck['r-0']['location'] === 'discard', 'the discarded Follower is in the discard pile', $failures, $checks);

    // 4g. A card not in the hand is rejected.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('o-0', 1), 'an offer card cannot be played (not in the hand)', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('zzz', 1), 'an unknown card id is rejected', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 5, 'a rejected play spends no Coins', $failures, $checks);
    assert_true($g->followerRowCount(1) === 0, 'a rejected play does not touch the row', $failures, $checks);

    // 4h. Unaffordable Coins / Influence are rejected.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 1, 'influence' => 3]]; // power 1 needs 2 Coins
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('h-0', 1), 'playing with too few Coins is rejected', $failures, $checks);

    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0'], ['r-0', 'r-1', 'r-2']); // 4th Follower needs +1 Influence
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 0]];
    make_recruit_turn($g, 3); // free (no Coins) but the 4th needs 1 Influence
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('h-0', 1), 'the 4th Follower is rejected with no Influence to pay', $failures, $checks);
    assert_true($g->followerRowCount(1) === 3, 'a rejected play (no Influence) does not touch the row', $failures, $checks);

    // 4i. The play is single-use (rulebook p.9 step 2: "exactly 1 Follower Card"):
    // a second play this action is rejected even while the player can still afford
    // it and the row still has room, and the row / resources / hand are untouched
    // by the rejected second play.
    $g = make_game();
    seed_deck(['h-0', 'h-1'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    (new RecruitAction($g))->actPlayFollower('h-0', 1); // first play (succeeds): 5 -> 3 Coins
    assert_true($g->followerRowCount(1) === 1, 'the first play fills the row (0 -> 1)', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('h-1', 1), 'a second Follower play this action is rejected (single use)', $failures, $checks);
    assert_true((Table::$playerResources[1]['coins'] ?? 0) === 3, 'a rejected second play spends no Coins (still 3)', $failures, $checks);
    assert_true((Table::$playerResources[1]['influence'] ?? 0) === 3, 'a rejected second play spends no Influence (still 3)', $failures, $checks);
    assert_true($g->followerRowCount(1) === 1, 'a rejected second play does not touch the row (still 1)', $failures, $checks);
    assert_true($g->followerHandCardIds(1) === ['h-1'], 'a rejected second play does not touch the hand (still [h-1])', $failures, $checks);
    // The recruit_played flag is set after a successful play.
    assert_true(($g->getCurrentTurn()['recruit_played'] ?? 0) === 1, 'actPlayFollower sets the per-turn single-use flag', $failures, $checks);

    // 4j. A REJECTED play (the row is full) does not set the flag, so the play is
    // still available once a row-discard frees a slot (mirrors 4f): only a
    // successful play is single-use.
    $g = make_game();
    seed_deck(['h-0'], ['o-0'], ['d-0'], ['r-0', 'r-1', 'r-2', 'r-3', 'r-4', 'r-5', 'r-6']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('h-0', 1), 'a full row rejects the play (as before)', $failures, $checks);
    assert_true(($g->getCurrentTurn()['recruit_played'] ?? 0) === 0, 'a rejected play (full row) does not set the flag', $failures, $checks);
    (new RecruitAction($g))->actDiscardFollowerRow('r-0', 1); // a row-discard does NOT set the flag
    assert_true(($g->getCurrentTurn()['recruit_played'] ?? 0) === 0, 'a row-discard (a sub-action) does not set the play flag', $failures, $checks);
    (new RecruitAction($g))->actPlayFollower('h-0', 1); // now succeeds (room made)
    assert_true(($g->getCurrentTurn()['recruit_played'] ?? 0) === 1, 'the play sets the flag once it succeeds', $failures, $checks);

    // -----------------------------------------------------------------------
    // 5. actDiscardToSix: discard the excess down to 6.
    // -----------------------------------------------------------------------
    echo "\n[5] actDiscardToSix discards the excess down to 6\n";

    // 5a. A hand of 8 discards exactly 2 (the excess).
    $g = make_game();
    seed_deck(['h-0', 'h-1', 'h-2', 'h-3', 'h-4', 'h-5', 'h-6', 'h-7'], ['o-0'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 1);
    (new RecruitAction($g))->actDiscardToSix(['h-0', 'h-7'], 1);
    assert_true(Table::$followerDeck['h-0']['location'] === 'discard' && Table::$followerDeck['h-7']['location'] === 'discard',
        'the 2 excess cards are in the discard pile', $failures, $checks);
    assert_true($g->countHandCards(1) === 6, 'the hand is trimmed to 6 (8 -> 6)', $failures, $checks);
    assert_true($g->followerHandCardIds(1) === ['h-1', 'h-2', 'h-3', 'h-4', 'h-5', 'h-6'], 'the remaining hand is repacked to 0..5', $failures, $checks);
    assert_true($g->hasActionSubActionTaken(), 'actDiscardToSix marks a sub-action taken', $failures, $checks);

    // 5b. A hand at the cap (6) has nothing to discard.
    $g = make_game();
    seed_deck(['h-0', 'h-1', 'h-2', 'h-3', 'h-4', 'h-5'], ['o-0'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardToSix([], 1), 'a hand at the cap (6) has nothing to discard', $failures, $checks);

    // 5c. The wrong count / a non-hand card is rejected.
    $g = make_game();
    seed_deck(['h-0', 'h-1', 'h-2', 'h-3', 'h-4', 'h-5', 'h-6', 'h-7'], ['o-0'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 1);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardToSix(['h-0'], 1), 'discarding fewer than the excess (1 of 2) is rejected', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardToSix(['h-0', 'h-1', 'h-2'], 1), 'discarding more than the excess (3 of 2) is rejected', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardToSix(['h-0', 'o-0'], 1), 'a non-hand card cannot be discarded', $failures, $checks);
    assert_true($g->countHandCards(1) === 8, 'a rejected discard does not touch the hand', $failures, $checks);

    // -----------------------------------------------------------------------
    // 6. reshuffleFollowerDeck: an empty deck reshuffles the discard into a deck.
    // -----------------------------------------------------------------------
    echo "\n[6] reshuffleFollowerDeck reshuffles the discard into a new draw deck\n";

    $g = make_game();
    seed_deck(['h-0'], ['o-0'], [], ['r-0'], ['x-0', 'x-1']); // empty deck, 2 discard cards
    $g->reshuffleFollowerDeck();
    assert_true(Table::$followerDeck['x-0']['location'] === 'deck' && (int) Table::$followerDeck['x-0']['owner_player_id'] === 0,
        'a discarded card is moved into the draw deck (owner 0)', $failures, $checks);
    assert_true(Table::$followerDeck['x-1']['location'] === 'deck', 'the second discarded card is in the deck', $failures, $checks);
    assert_true($g->countDeckCards() === 2, 'the reshuffled deck holds the 2 cards (2)', $failures, $checks);
    // The new positions do not collide with the cards that stayed (h-0 pos 0, o-0 pos 1, r-0 pos 2).
    assert_true(Table::$followerDeck['x-0']['deck_position'] >= 3 && Table::$followerDeck['x-1']['deck_position'] >= 3,
        'the reshuffled positions start above the existing maximum (no unique-key collision)', $failures, $checks);

    // An empty discard pile is a no-op.
    $g = make_game();
    seed_deck(['h-0'], ['o-0'], ['d-0']); // no discard cards
    $before = Table::$followerDeck;
    $g->reshuffleFollowerDeck();
    assert_true(Table::$followerDeck === $before, 'an empty discard pile is a no-op (nothing reshuffled)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 7. The Forfeit / End-Action gate + the per-turn draw flag lifecycle.
    // -----------------------------------------------------------------------
    echo "\n[7] End Action / Forfeit gate and the per-turn draw flag lifecycle\n";

    // A fresh Recruit action: End Action (actFinish) is NOT available yet; Forfeit IS.
    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 0]];
    make_recruit_turn($g, 1);
    assert_true(!$g->hasActionSubActionTaken(), 'a fresh Recruit action starts with no sub-action taken', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actFinish(1), 'End Action (actFinish) is rejected before any sub-action', $failures, $checks);

    // Taking a sub-action (the draw) flips the gate: Forfeit closes, End Action opens.
    (new RecruitAction($g))->actDrawFollowers(['o-0'], 0, 1);
    assert_true($g->hasActionSubActionTaken(), 'actDrawFollowers marks a sub-action taken (opens End Action)', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actForfeit(1), 'Forfeit (actForfeit) is rejected once a sub-action has been taken', $failures, $checks);
    $next = (new RecruitAction($g))->actFinish(1);
    assert_true($next === ForumTurn::class, 'actFinish (End Action) returns ForumTurn', $failures, $checks);
    assert_true($g->getCurrentTurn()['col_action_status'] === Game::TURN_ACTION_PERFORMED, 'actFinish marks the Recruit action performed', $failures, $checks);
    assert_true($g->getActiveAction() === null, 'actFinish clears the active action', $failures, $checks);

    // A fresh turn resets the per-turn draw flag.
    $g = make_game();
    (new ForumTurn($g))->onEnteringState(1);
    $turn = $g->getCurrentTurn();
    assert_true(array_key_exists('recruit_drawn', $turn), 'a fresh turn carries the recruit_drawn flag', $failures, $checks);
    assert_true($turn['recruit_drawn'] === 0, 'a fresh turn starts with the draw flag reset (0)', $failures, $checks);
    assert_true(array_key_exists('recruit_played', $turn), 'a fresh turn carries the recruit_played flag', $failures, $checks);
    assert_true($turn['recruit_played'] === 0, 'a fresh turn starts with the play flag reset (0)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 8. The notifications (recruitChanged gates, recruitDeckChanged public+private,
    //    resourcesChanged for a play).
    // -----------------------------------------------------------------------
    echo "\n[8] Recruit notifications (recruitChanged / recruitDeckChanged / resourcesChanged)\n";

    // A play: resourcesChanged + recruitDeckChanged (public + private) + recruitChanged.
    $g = make_game();
    seed_deck(['h-0', 'h-1'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
    make_recruit_turn($g, 1);
    (new RecruitAction($g))->actPlayFollower('h-0', 1);

    $resourcesChanged = find_notify($g, 'resourcesChanged');
    assert_true($resourcesChanged !== null, 'actPlayFollower emits resourcesChanged (the spent Coins / Influence)', $failures, $checks);
    assert_true((int) ($resourcesChanged[1]['id'] ?? 0) === 1 && (int) ($resourcesChanged[1]['coins'] ?? 0) === 3,
        'resourcesChanged carries the acting player with 3 coins', $failures, $checks);

    // The PUBLIC deck change (all players): the public deck (hands blanked) + counts +
    // the log keys; no card identities of the acting player's hand leak.
    $publicDeck = find_notify($g, 'recruitDeckChanged');
    assert_true($publicDeck !== null, 'actPlayFollower emits a public recruitDeckChanged (all players)', $failures, $checks);
    $pubArgs = $publicDeck[1];
    assert_true((int) ($pubArgs['playerId'] ?? 0) === 1 && (int) ($pubArgs['rowCount'] ?? 0) === 1,
        'the public recruitDeckChanged carries the acting player + the new row count', $failures, $checks);
    assert_true(array_key_exists('player_id', $pubArgs) && array_key_exists('player_name', $pubArgs),
        'the public recruitDeckChanged carries the log keys (player_id + player_name)', $failures, $checks);
    assert_true(is_array($pubArgs['followerDeck'] ?? null), 'the public recruitDeckChanged carries the follower_deck', $failures, $checks);
    // The public deck shows the played Follower (public row) but blanks the hand.
    $pubByLoc = [];
    $pubHasHiddenHand = false;
    foreach ($pubArgs['followerDeck'] as $row) {
        $pubByLoc[$row['id']] = $row;
        if ($row['id'] === Game::FOLLOWER_HIDDEN_ID && $row['location'] === 'hand') {
            $pubHasHiddenHand = true;
        }
    }
    assert_true(($pubByLoc['h-0']['location'] ?? '') === 'row', 'the public deck shows the played Follower in the row (public)', $failures, $checks);
    assert_true($pubHasHiddenHand, 'the public deck blanks the acting player\'s remaining hand card (id = follower-hidden, location = hand)', $failures, $checks);

    // The PRIVATE deck change (the acting player only): their full deck (hand face-up).
    $privateDeck = find_notify($g, 'recruitDeckChanged', true);
    assert_true($privateDeck !== null, 'actPlayFollower emits a private recruitDeckChanged (notify->player)', $failures, $checks);
    assert_true($privateDeck[0] === 1, 'the private recruitDeckChanged is sent to the acting player only', $failures, $checks);
    $privByLoc = [];
    foreach ($privateDeck[2]['followerDeck'] as $row) {
        $privByLoc[$row['id']] = $row;
    }
    assert_true(($privByLoc['h-1']['location'] ?? '') === 'hand' && (int) ($privByLoc['h-1']['locationArg'] ?? -1) === 0,
        'the private deck shows the owner\'s remaining hand card (h-1 at index 0)', $failures, $checks);

    // recruitChanged carries the fresh gates.
    $recruitChanged = find_notify($g, 'recruitChanged');
    assert_true($recruitChanged !== null, 'actPlayFollower emits recruitChanged (button re-render)', $failures, $checks);
    $rc = $recruitChanged[1];
    assert_true($rc['playerId'] === 1 && $rc['power'] === 1 && $rc['rowCount'] === 1 && $rc['handCount'] === 1 && $rc['coins'] === 3 && $rc['influence'] === 3,
        'recruitChanged carries the fresh gates (power/rowCount/handCount/coins/influence)', $failures, $checks);
    assert_true($rc['subactionTaken'] === true, 'recruitChanged carries subactionTaken = true', $failures, $checks);
    assert_true($rc['played'] === true, 'recruitChanged after a play carries played = true (the play gate is now closed)', $failures, $checks);

    // A draw emits recruitDeckChanged + recruitChanged (no resourcesChanged — drawing
    // changes no Coins / Influence).
    $g = make_game();
    seed_deck(['h-0', 'h-1'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0', 'd-1']);
    Table::$playerResources = [1 => ['coins' => 5]];
    make_recruit_turn($g, 2);
    (new RecruitAction($g))->actDrawFollowers(['o-0', 'o-1'], 0, 1);
    assert_true(find_notify($g, 'recruitDeckChanged') !== null, 'actDrawFollowers emits recruitDeckChanged', $failures, $checks);
    assert_true(find_notify($g, 'recruitChanged') !== null, 'actDrawFollowers emits recruitChanged', $failures, $checks);
    assert_true(find_notify($g, 'resourcesChanged') === null, 'actDrawFollowers emits no resourcesChanged (drawing changes no resources)', $failures, $checks);
    $rc = find_notify($g, 'recruitChanged')[1];
    assert_true($rc['drawn'] === true && $rc['handCount'] === 4, 'recruitChanged after a draw reports drawn=true and the new hand count', $failures, $checks);
    assert_true($rc['played'] === false, 'recruitChanged after a draw reports played=false (a draw does not open the play gate)', $failures, $checks);

    // -----------------------------------------------------------------------
    // 9. Guarded: every sub-action throws when another action is active.
    // -----------------------------------------------------------------------
    echo "\n[9] All sub-actions are guarded (requireRecruitActive)\n";

    $g = make_game();
    seed_deck(['h-0'], ['o-0', 'o-1', 'o-2', 'o-3'], ['d-0'], ['r-0']);
    Table::$playerResources = [1 => ['coins' => 5, 'influence' => 3]];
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
        'trade_coins_gained'   => 0,
        'recruit_drawn'        => 0,
    ]);
    (new ForumTurn($g))->actPerformAction('action-race', 1); // RACE is active, not recruit
    assert_throws(static fn () => (new RecruitAction($g))->actDrawFollowers(['o-0'], 0, 1), 'actDrawFollowers rejects when another action is active', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardFollowerRow('r-0', 1), 'actDiscardFollowerRow rejects when another action is active', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actPlayFollower('h-0', 1), 'actPlayFollower rejects when another action is active', $failures, $checks);
    assert_throws(static fn () => (new RecruitAction($g))->actDiscardToSix(['h-0'], 1), 'actDiscardToSix rejects when another action is active', $failures, $checks);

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
