<?php
/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * NovaRoma implementation : © <Your name here> <Your email address here>
 *
 * This code has been produced on the BGA studio platform for use on http://boardgamearena.com.
 * See http://en.boardgamearena.com/#!doc/Studio for more information.
 * -----
 *
 * Game.php
 *
 * This is the main file for your game logic.
 *
 * In this PHP file, you are going to defines the rules of the game.
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

use Bga\Games\NovaRoma\ForumArea;
use Bga\Games\NovaRoma\States\EmperorPhase;
use Bga\GameFramework\Components\Counters\PlayerCounter;

class Game extends \Bga\GameFramework\Table
{
    public static array $CARD_TYPES;

    public PlayerCounter $playerEnergy;

    /**
     * The 8 Forum action tiles (name, DOM id, sprite cell, default slot), the
     * 8 fixed Forum slots, and the random-placement logic all live in
     * ForumArea. That class is the single source of truth for the Forum Area;
     * the front end renders its output verbatim.
     *
     * @see \Bga\Games\NovaRoma\ForumArea
     */
    private const FORUM_ACTION_COUNT = ForumArea::SPRITE_COLS * ForumArea::SPRITE_ROWS;

    /**
     * Emperor tiles shuffled into the stack for a standard (1-4 player,
     * including the 2-player) game: one per round, 5 rounds. The Solo variant
     * uses the full EMPEROR_TILES_TOTAL instead. See rulebook setup step 6
     * and the Solo rules.
     */
    private const EMPEROR_STACK_STANDARD = 5;

    /**
     * Number of rounds in a standard game (rulebook: "The game lasts 5 Rounds").
     */
    public const ROUND_COUNT = 5;

    /**
     * Patricians each player places per round (rulebook p.3 / p.7: "3
     * Patricians"). A round's Forum Phase ends once every player has placed all
     * of them (NextPlayer compares the placement count to
     * PATRICIANS_PER_ROUND x playerCount).
     */
    public const PATRICIANS_PER_ROUND = 3;

    /**
     * The three phases of each round, in order (rulebook gameplay section).
     * Stored as the "phase" global var and exposed via getAllDatas.
     */
    public const PHASE_EMPEROR = 'emperor';
    public const PHASE_FORUM   = 'forum';
    public const PHASE_CLEANUP = 'cleanup';

    /**
     * Status of one of the two actions a Patrician unlocks during a Forum turn
     * (stored per action in the "current_turn" global, see the turn helpers).
     */
    public const TURN_ACTION_PENDING   = 0;
    public const TURN_ACTION_PERFORMED = 1;
    public const TURN_ACTION_FORFEITED = 2;

    /**
     * Starting coins for the 1st/2nd/3rd/4th player (clockwise from the First
     * Player Token holder), rulebook setup step 19.
     */
    private const STARTING_COINS = [3, 4, 5, 6];

    /**
     * Setup the Forum board at game start.
     *
     * The 8 action tiles are placed in a random order across the 8 Forum slots
     * (a shuffled bijection, so every slot is filled exactly once and no two
     * tiles overlap). The random layout is computed and persisted here so the
     * front end can render it verbatim and it survives page refreshes.
     *
     * @return void
     */
    private function setupForumArea(): void
    {
        $placement = ForumArea::buildRandomPlacement();

        // Defensive guards: a bug here would corrupt the board for the whole
        // game, so fail loudly rather than persist a broken layout.
        if (count($placement) !== self::FORUM_ACTION_COUNT) {
            throw new \RuntimeException(
                sprintf('ForumArea produced %d placements, expected %d', count($placement), self::FORUM_ACTION_COUNT)
            );
        }

        $slotIds = array_map(static fn (array $p) => (int)$p['slotId'], $placement);
        if (count($slotIds) !== count(array_unique($slotIds))) {
            throw new \RuntimeException('ForumArea produced duplicate Forum slot ids');
        }

        static::DbQuery(
            sprintf(
                "INSERT INTO forum_action (action_id_str, action_name, slot_id, action_left, action_top, bg_pos_x, bg_pos_y) VALUES %s",
                ForumArea::buildInsertValues($placement)
            )
        );
    }

    /**
     * Setup the Emperor tile stack at game start.
     *
     * The Emperor tiles are shuffled (buildRandomEmperorOrder) and the top
     * $size tiles of the shuffle become this game's stack (a random $size
     * subset in random order); the rest return to the box. The whole shuffled
     * order is persisted (emperor_stack) so the game can reveal one tile per
     * round and show the next top tile as the stack shrinks (Emperor Phase).
     *
     * The stack size is variant-aware (startingEmperorStackSize): 5 for a
     * standard game (one tile per round, 5 rounds), all 8 for Solo (reshuffled
     * when exhausted). Every tile starts unrevealed; the remaining-stack count
     * shown in the top-tile hover text is the number of unrevealed rows.
     *
     * @return void
     */
    private function setupEmperorStack(): void
    {
        $size = $this->startingEmperorStackSize();
        $order = array_slice(ForumArea::buildRandomEmperorOrder(), 0, $size);
        $placement = ForumArea::emperorStackPlacement($order);

        static::DbQuery(
            sprintf(
                "INSERT INTO emperor_stack (stack_position, emperor_id_str, bg_pos_x, bg_pos_y) VALUES %s",
                ForumArea::buildEmperorStackInsertValues($placement)
            )
        );
    }

    /**
     * Number of Emperor tiles shuffled into the stack at game start.
     *
     * The starting stack size depends on the variant:
     *   - standard (1-4 player, incl. 2-player): 5 tiles, one per round
     *     (the game lasts 5 rounds, see rulebook setup step 6);
     *   - Solo                                  : all EMPEROR_TILES_TOTAL
     *     (8) tiles, reshuffled when exhausted (see rulebook Solo rules).
     *
     * The returned value is the number of tiles placed in the stack at game
     * start. All tiles start unrevealed in emperor_stack; the remaining-stack
     * count shown in the top-tile hover text is the number of unrevealed rows,
     * which decreases one per round as the Emperor Phase reveals a new tile.
     *
     * @return int
     */
    private function startingEmperorStackSize(): int
    {
        return $this->isSoloGame()
            ? ForumArea::EMPEROR_TILES_TOTAL
            : self::EMPEROR_STACK_STANDARD;
    }

    /**
     * Get the current top Emperor tile for the front end (the one revealed at
     * the start of the round).
     *
     * The top tile is the first (lowest stack_position) tile in the persisted
     * stack that has not yet been revealed; the count is how many tiles remain
     * unrevealed (the stack shrinks one each round). `positions` are the two
     * Forum cells (grid coordinates) the Emperor may be placed on for this tile,
     * so the front end can highlight them for the first player. Both the tile
     * and its positions are derived from the persisted stack (emperor_stack) and
     * the tile's definition (ForumArea::EMPEROR_TILES).
     *
     * `bgPosX`/`bgPosY` are the sprite cell of this tile (img/emperor-tiles-8.png),
     * so the front end can draw the tile face-up at the stack position until the
     * Emperor is placed (then it shows the back of the shorter stack).
     *
     * @return array{
     *     id: string, left: float, top: float, bgPosX: float, bgPosY: float,
     *     count: int, positions: array<int, array{gridX: int, gridY: int}>
     * }|null
     */
    public function getEmperorTopTile(): ?array
    {
        // The current top tile is the first (lowest stack_position) tile that
        // has not yet been revealed; `remaining` is how many tiles are still
        // unrevealed (the hover-text count). Both come from one query over the
        // full persisted stack (emperor_stack).
        $rows = $this->getCollectionFromDb(
            "SELECT s.emperor_id_str, " .
            "(SELECT COUNT(*) FROM emperor_stack WHERE revealed = 0) AS remaining " .
            "FROM emperor_stack s WHERE s.revealed = 0 " .
            "ORDER BY s.stack_position ASC LIMIT 1"
        );
        $row = $this->firstRow($rows);
        if ($row === null) {
            return null;
        }

        // The displayed tile sits at the fixed stack position
        // (EMPEROR_STACK_POSITION). Coerce numerics to real types so the JSON
        // sent to the front end carries real numbers, matching ForumArea.
        $id = (string)$row['emperor_id_str'];
        // The revealed top tile is shown face-up at the stack position; its
        // sprite cell (bgPosX/bgPosY) comes from the tile definition via
        // ForumArea::emperorPlacement (single source of truth for the stack
        // position + the sprite cell).
        $tile = ForumArea::emperorPlacement($id);
        return [
            'id'        => $tile['id'],
            'left'      => $tile['left'],
            'top'       => $tile['top'],
            'bgPosX'    => $tile['bgPosX'],
            'bgPosY'    => $tile['bgPosY'],
            'count'     => (int)$row['remaining'],
            'positions' => ForumArea::emperorTilePositions($id),
        ];
    }

    /**
     * Get the Emperor currently placed on the Forum this round, if any.
     *
     * The Emperor is placed once per round (in the Emperor Phase) and is shown
     * as a figure on the Forum until the next round. This returns the placed
     * Emperor for the current round: the revealed tile, the chosen grid cell,
     * and the board % coordinates to render the figure at. Returns null before
     * the Emperor has been placed this round.
     *
     * @return array{emperorId: string, gridX: int, gridY: int, left: float, top: float}|null
     */
    public function getEmperorPlacement(): ?array
    {
        $round = (int)$this->bga->globals->get('round', 1);
        $rows = $this->getCollectionFromDb(
            "SELECT emperor_id_str, grid_x, grid_y " .
            "FROM emperor_placement WHERE round = " . $round . " LIMIT 1"
        );
        $row = $this->firstRow($rows);
        if ($row === null) {
            return null;
        }

        return ForumArea::emperorPlacementRecord(
            (string)$row['emperor_id_str'],
            (int)$row['grid_x'],
            (int)$row['grid_y']
        );
    }

    /**
     * Place the Emperor on the Forum for the current round.
     *
     * Persists the placement (emperor_placement, one row per round) and discards
     * the revealed top tile by marking it revealed (so the next tile surfaces and
     * the remaining-stack count drops by one, see getEmperorTopTile). The chosen
     * cell must be one of the tile's two positions; this is validated again here
     * (defensively) so a placement the rules would reject can never be persisted.
     *
     * @param string $tileId the revealed top Emperor tile id, e.g. 'emperor-3'
     * @param int    $gridX  chosen grid column 0-3
     * @param int    $gridY  chosen grid row 0-3
     * @return array{emperorId: string, gridX: int, gridY: int, left: float, top: float} the placement
     * @throws \RuntimeException if the placement is invalid for the tile
     */
    public function placeEmperor(string $tileId, int $gridX, int $gridY): array
    {
        if (!ForumArea::validateEmperorPlacement($tileId, $gridX, $gridY)) {
            throw new \RuntimeException(
                sprintf('Invalid Emperor placement (%d, %d) for tile %s', $gridX, $gridY, $tileId)
            );
        }

        $round = (int)$this->bga->globals->get('round', 1);
        $record = ForumArea::emperorPlacementRecord($tileId, $gridX, $gridY);
        $record['round'] = $round;

        static::DbQuery(
            sprintf(
                "INSERT INTO emperor_placement (round, emperor_id_str, grid_x, grid_y) VALUES %s",
                ForumArea::buildEmperorPlacementInsertValues($record)
            )
        );

        // Discard the revealed top tile: marking it revealed removes it from the
        // "top unrevealed tile" query, so the next round's tile surfaces and the
        // remaining-stack count (number of revealed = 0 rows) decreases by one.
        static::DbQuery(
            sprintf("UPDATE emperor_stack SET revealed = 1 WHERE emperor_id_str = '%s'", $tileId)
        );

        return $record;
    }

    /**
     * Normalize a getCollectionFromDb result to its first row (or null).
     *
     * getCollectionFromDb may return a numerically-indexed list of rows, an
     * associative array of rows keyed by the first column, or a single
     * associative row. This returns the first row in all cases, or null when
     * the result is empty.
     *
     * @param mixed $rows
     * @return array<string, mixed>|null
     */
    private function firstRow($rows): ?array
    {
        if (!is_array($rows)) {
            return null;
        }
        if (array_is_list($rows)) {
            return $rows[0] ?? null;
        }
        // Associative: either a map of rows (values are arrays) or a single row.
        foreach ($rows as $v) {
            if (is_array($v)) {
                return $v;
            }
        }
        return $rows;
    }

    /**
     * Get the current Forum board state: the action tile occupying each slot.
     *
     * Ordered by slot so the front end renders tiles in a stable order.
     *
     * @return array<int, array{
     *     actionId: string, actionName: string, slotId: int,
     *     left: float, top: float, bgPosX: float, bgPosY: float}>
     */
    public function getForumAreaState(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT action_id_str, action_name, slot_id, action_left, action_top, bg_pos_x, bg_pos_y " .
            "FROM forum_action ORDER BY slot_id"
        );

        // Coerce numeric fields to floats (the DB returns strings) so the JSON
        // sent to the front end carries real numbers, matching ForumArea.
        $placement = [];
        foreach ($rows as $row) {
            $placement[] = [
                'actionId'   => (string)$row['action_id_str'],
                'actionName' => (string)$row['action_name'],
                'slotId'     => (int)$row['slot_id'],
                'left'       => (float)$row['action_left'],
                'top'        => (float)$row['action_top'],
                'bgPosX'     => (float)$row['bg_pos_x'],
                'bgPosY'     => (float)$row['bg_pos_y'],
            ];
        }

        return $placement;
    }

    /**
     * Your global variables labels:
     *
     * Here, you can assign labels to global variables you are using for this game. You can use any number of global
     * variables with IDs between 10 and 99. If you want to store any type instead of int, use $this->globals instead.
     *
     * NOTE: afterward, you can get/set the global variables with `getGameStateValue`, `setGameStateInitialValue` or
     * `setGameStateValue` functions.
     */
    public function __construct()
    {
        parent::__construct();

        $this->playerEnergy = $this->bga->counterFactory->createPlayerCounter('energy');

        self::$CARD_TYPES = [
            1 => [
                "card_name" => clienttranslate('Troll'), // ...
            ],
            2 => [
                "card_name" => clienttranslate('Goblin'), // ...
            ],
            // ...
        ];

        /* example of notification decorator.
        // automatically complete notification args when needed
        $this->bga->notify->addDecorator(function(string $message, array $args) {
            if (isset($args['player_id']) && !isset($args['player_name']) && str_contains($message, '${player_name}')) {
                $args['player_name'] = $this->getPlayerNameById($args['player_id']);
            }
        
            if (isset($args['card_id']) && !isset($args['card_name']) && str_contains($message, '${card_name}')) {
                $args['card_name'] = self::$CARD_TYPES[$args['card_id']]['card_name'];
                $args['i18n'][] = ['card_name'];
            }
            
            return $args;
        });*/
    }

    /**
     * Initialise the global game state (round, phase, first player, ...) once
     * at game start.
     *
     * Values are stored in the modern BGA globals store ($this->bga->globals),
     * a typed JSON-backed key/value store that persists across the whole game
     * and can hold ints, strings, booleans or arrays (unlike the legacy int-only
     * state variables). No constructor registration is required.
     *
     * @param array<string, int|string|array> $vars
     * @return void
     */
    private function initGameGlobalVars(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $this->bga->globals->set((string) $key, $value);
        }
    }

    /**
     * Read the global game state initialised by initGameGlobalVars.
     *
     * @return array{round: int, phase: string, first_player: int}
     */
    private function getGameGlobalVars(): array
    {
        return [
            'round'        => (int) $this->bga->globals->get('round', 0),
            'phase'        => (string) $this->bga->globals->get('phase', self::PHASE_EMPEROR),
            'first_player' => (int) $this->bga->globals->get('first_player', 0),
        ];
    }

    /**
     * Compute and return the current game progression.
     *
     * The number returned must be an integer between 0 and 100.
     *
     * This method is called each time we are in a game state with the "updateGameProgression" property set to true.
     *
     * @return int
     */
    public function getGameProgression()
    {
        // TODO: compute and return the game progression

        return 0;
    }

    /**
     * Migrate database.
     *
     * You don't have to care about this until your game has been published on BGA. Once your game is on BGA, this
     * method is called everytime the system detects a game running with your old database scheme. In this case, if you
     * change your database scheme, you just have to apply the needed changes in order to update the game database and
     * allow the game to continue to run with your new version.
     *
     * @param int $from_version
     * @return void
     */
    public function upgradeTableDb($from_version)
    {
//       if ($from_version <= 1404301345)
//       {
//            // ! important ! Use `DBPREFIX_<table_name>` for all tables
//
//            $sql = "ALTER TABLE `DBPREFIX_xxxxxxx` ....";
//            $this->applyDbUpgradeToAllDB( $sql );
//       }
//
//       if ($from_version <= 1405061421)
//       {
//            // ! important ! Use `DBPREFIX_<table_name>` for all tables
//
//            $sql = "CREATE TABLE `DBPREFIX_xxxxxxx` ....";
//            $this->applyDbUpgradeToAllDB( $sql );
//       }
    }

    /**
     * Compute each player's starting coin amount.
     *
     * The First Player Token holder (the first player) takes 3 coins, and each
     * following player in clockwise (ascending player_id) order takes one more:
     * 4, 5, 6 for the 2nd, 3rd, 4th players (rulebook setup step 19).
     *
     * @param int[] $playerIds     player ids in ascending order
     * @param int   $firstPlayerId the First Player Token holder
     * @return array<int,int> map of player_id => starting coin count
     */
    private function startingCoins(array $playerIds, int $firstPlayerId): array
    {
        $firstIdx = array_search($firstPlayerId, $playerIds);
        $n = count($playerIds);
        $coins = [];
        for ($i = 0; $i < $n; $i++) {
            $pid = (int) $playerIds[($firstIdx + $i) % $n];
            $coins[$pid] = self::STARTING_COINS[$i];
        }
        return $coins;
    }

    /**
     * Coerce the player resource counts to integers for the front end.
     *
     * getCollectionFromDb returns every value as a string; the resource fields
     * are counts, so convert them to ints. The `id` and `score` fields are left
     * as returned by the query.
     *
     * @param array<int,array<string,mixed>> $players (by reference)
     * @return void
     */
    private function coercePlayerResources(array &$players): void
    {
        $resources = ['wheat', 'wine', 'stone', 'wood', 'horse', 'coins', 'influence', 'artisans', 'patricians'];
        foreach ($players as $id => $player) {
            foreach ($resources as $r) {
                $players[$id][$r] = (int) ($player[$r] ?? 0);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Public global-state accessors for the states (thin wrappers over the
    // modern $this->bga->globals typed store; see initGameGlobalVars /
    // getGameGlobalVars).
    // -------------------------------------------------------------------------

    /**
     * The current round (1..ROUND_COUNT).
     *
     * @return int
     */
    public function getRound(): int
    {
        return (int) $this->bga->globals->get('round', 1);
    }

    /**
     * @return void
     */
    public function setRound(int $round): void
    {
        $this->bga->globals->set('round', $round);
    }

    /**
     * The current phase (one of the PHASE_* constants).
     *
     * @return string
     */
    public function getPhase(): string
    {
        return (string) $this->bga->globals->get('phase', self::PHASE_EMPEROR);
    }

    /**
     * @param string $phase one of the PHASE_* constants
     * @return void
     */
    public function setPhase(string $phase): void
    {
        $this->bga->globals->set('phase', $phase);
    }

    /**
     * The round's first player (the First Player Token holder).
     *
     * @return int
     */
    public function getFirstPlayer(): int
    {
        return (int) $this->bga->globals->get('first_player', 0);
    }

    /**
     * Number of players in the game (from the player table).
     *
     * @return int
     */
    public function playerCount(): int
    {
        $rows = $this->getCollectionFromDb("SELECT COUNT(*) AS n FROM `player`");
        $row = $this->firstRow($rows);
        return $row === null ? 0 : (int) ($row['n'] ?? 0);
    }

    // -------------------------------------------------------------------------
    // Forum placement helpers (skeleton). Durable board state for the current
    // round lives in the `forum_placement` table: a cell is occupied if it has a
    // row, and the count of patrician rows this round drives the "all placed"
    // check that ends the Forum Phase. Power calculation (the design doc's power
    // formula) is a later step; these helpers only record placements and answer
    // occupancy / count / slot questions.
    // -------------------------------------------------------------------------

    /**
     * Clear this round's Forum placements (a fresh Forum for the round). The
     * skeleton's equivalent of Cleanup step 3 ("recall Patricians"); the full
     * Cleanup Phase will also do this.
     *
     * @return void
     */
    public function resetForumPlacements(): void
    {
        static::DbQuery(
            "DELETE FROM `forum_placement` WHERE `round` = " . (int) $this->getRound()
        );
    }

    /**
     * Record a Patrician placement on the Forum for the current round.
     *
     * @param int $playerId the placing player
     * @param int $col      Forum grid column 0-3 (ForumArea::EMPEROR_GRID_SIDE)
     * @param int $row      Forum grid row 0-3
     * @return void
     * @throws \RuntimeException if the cell is out of range or already occupied
     */
    public function placePatrician(int $playerId, int $col, int $row): void
    {
        $side = ForumArea::EMPEROR_GRID_SIDE;
        if ($col < 0 || $col >= $side || $row < 0 || $row >= $side) {
            throw new \RuntimeException(
                sprintf('Forum cell out of range: (%d, %d)', $col, $row)
            );
        }
        $round = $this->getRound();
        if ($this->isCellOccupied($round, $col, $row)) {
            throw new \RuntimeException(
                sprintf('Forum cell (%d, %d) is already occupied', $col, $row)
            );
        }
        $placedOrder = $this->countPatriciansThisRound($round) + 1;
        static::DbQuery(
            sprintf(
                "INSERT INTO `forum_placement` (`round`, `player_id`, `col`, `row`, `kind`, `placed_order`) " .
                "VALUES (%d, %d, %d, %d, 1, %d)",
                $round,
                $playerId,
                $col,
                $row,
                $placedOrder
            )
        );
    }

    /**
     * Whether a Forum cell is occupied this round (by any piece).
     *
     * @return bool
     */
    public function isCellOccupied(int $round, int $col, int $row): bool
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `id` FROM `forum_placement` " .
            "WHERE `round` = " . (int) $round .
            " AND `col` = " . (int) $col .
            " AND `row` = " . (int) $row .
            " LIMIT 1"
        );
        return $this->firstRow($rows) !== null;
    }

    /**
     * Number of Patrician placements this round (drives the "all 3xPlayers
     * placed" check that ends the Forum Phase).
     *
     * @return int
     */
    public function countPatriciansThisRound(int $round): int
    {
        $rows = $this->getCollectionFromDb(
            "SELECT COUNT(*) AS n FROM `forum_placement` " .
            "WHERE `round` = " . (int) $round . " AND `kind` = 1"
        );
        $row = $this->firstRow($rows);
        return $row === null ? 0 : (int) ($row['n'] ?? 0);
    }

    /**
     * The action id occupying a given Forum slot (from the shuffled forum_action
     * table laid down at setup). All 8 slots are filled at setup, so this should
     * never be null in play; null is returned defensively.
     *
     * @param int $slotId Forum slot 0-7 (top row 0-3, right column 4-7)
     * @return string|null the action id, e.g. "action-trade"
     */
    public function getActionIdForSlot(int $slotId): ?string
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `action_id_str` FROM `forum_action` WHERE `slot_id` = " . (int) $slotId . " LIMIT 1"
        );
        $row = $this->firstRow($rows);
        return $row === null ? null : (string) $row['action_id_str'];
    }

    // -------------------------------------------------------------------------
    // In-progress turn helpers (skeleton). The current turn's progress lives in
    // the "current_turn" global (a JSON blob) so it survives the trip through the
    // action sub-states (BGA state args do not persist across a transition). The
    // turn records the placed Patrician, the two actions it unlocked and their
    // status (see the TURN_ACTION_* constants), and whether an Achievement was
    // claimed.
    // -------------------------------------------------------------------------

    /**
     * The current turn's progress (an empty array before a turn starts).
     *
     * @return array<string, mixed>
     */
    public function getCurrentTurn(): array
    {
        $turn = $this->bga->globals->get('current_turn', []);
        return is_array($turn) ? $turn : [];
    }

    /**
     * @param array<string, mixed> $turn
     * @return void
     */
    public function setCurrentTurn(array $turn): void
    {
        $this->bga->globals->set('current_turn', $turn);
    }

    /**
     * Clear the in-progress turn (called when a turn ends).
     *
     * @return void
     */
    public function clearCurrentTurn(): void
    {
        $this->bga->globals->set('current_turn', []);
    }

    /**
     * Mark the action identified by $actionId as performed in the current turn
     * (matching it against the column or row action the Patrician unlocked).
     *
     * @param string $actionId the action id, e.g. "action-trade"
     * @return void
     */
    public function markActionPerformed(string $actionId): void
    {
        $turn = $this->getCurrentTurn();
        if (($turn['col_action_id_str'] ?? null) === $actionId) {
            $turn['col_action_status'] = self::TURN_ACTION_PERFORMED;
        } elseif (($turn['row_action_id_str'] ?? null) === $actionId) {
            $turn['row_action_status'] = self::TURN_ACTION_PERFORMED;
        }
        $this->setCurrentTurn($turn);
    }

    /**
     * Forfeit one of the two actions a Patrician unlocked: mark it forfeited and
     * give the player 1 Coin (rulebook p.7). No Followers/powers may be used on a
     * forfeited action.
     *
     * @param int    $playerId the acting player
     * @param string $actionId the action id, e.g. "action-trade"
     * @return void
     */
    public function forfeitAction(int $playerId, string $actionId): void
    {
        $turn = $this->getCurrentTurn();
        if (($turn['col_action_id_str'] ?? null) === $actionId) {
            $turn['col_action_status'] = self::TURN_ACTION_FORFEITED;
        } elseif (($turn['row_action_id_str'] ?? null) === $actionId) {
            $turn['row_action_status'] = self::TURN_ACTION_FORFEITED;
        }
        $this->setCurrentTurn($turn);
        $this->addCoins($playerId, 1);
    }

    /**
     * Record that the player claimed an Achievement this turn (rulebook p.14,
     * once per turn). Skeleton stub: the real Mosaic logic (validating the
     * requirement, instant rewards, line completion) is a later step.
     *
     * @param int    $playerId   the acting player
     * @param string $mosaicCell the claimed mosaic cell (unused by the skeleton)
     * @return void
     */
    public function claimAchievement(int $playerId, string $mosaicCell = ''): void
    {
        $turn = $this->getCurrentTurn();
        $turn['achievement_claimed'] = 1;
        $this->setCurrentTurn($turn);
    }

    /**
     * Add coins to a player's pile (coins are not capped, unlike goods /
     * influence).
     *
     * @return void
     */
    private function addCoins(int $playerId, int $amount): void
    {
        static::DbQuery(
            "UPDATE `player` SET `player_coins` = `player_coins` + " . (int) $amount .
            " WHERE `player_id` = " . (int) $playerId
        );
    }

    /*
     * Gather all information about current game situation (visible by the current player).
     *
     * The method is called each time the game interface is displayed to a player, i.e.:
     *
     * - when the game starts
     * - when a player refreshes the game page (F5)
     */
    protected function getAllDatas(int $currentPlayerId): array
    {
        $result = [];
        // WARNING: We must only return information visible by the current player (using $currentPlayerId).

        // Get information about players, including each player's resources
        // (goods, coins, influence, artisans, patricians) added in dbmodel.sql.
        $result["players"] = $this->getCollectionFromDb(
            "SELECT `player_id` AS `id`, `player_score` AS `score`, " .
            "`player_wheat` AS `wheat`, `player_wine` AS `wine`, " .
            "`player_stone` AS `stone`, `player_wood` AS `wood`, " .
            "`player_horse` AS `horse`, `player_coins` AS `coins`, " .
            "`player_influence` AS `influence`, `player_artisans` AS `artisans`, " .
            "`player_patricians` AS `patricians` FROM `player`"
        );
        $this->coercePlayerResources($result["players"]);
        $this->playerEnergy->fillResult($result);

        // Global game state: round, phase, and the first player (token holder).
        $globals = $this->getGameGlobalVars();
        $result["global"] = [
            'round'        => (int) ($globals['round'] ?? 0),
            'phase'        => $globals['phase'] ?? self::PHASE_EMPEROR,
            'first_player' => (int) ($globals['first_player'] ?? 0),
        ];

        // Get Forum board state (randomly placed action tiles)
        $result["forumActionPlacement"] = $this->getForumAreaState();

        // Get the top Emperor tile (randomly shuffled stack)
        $result["emperorTopTile"] = $this->getEmperorTopTile();

        // Get the Emperor currently placed on the Forum this round, if any.
        $result["emperorPlacement"] = $this->getEmperorPlacement();

        // TODO: Followers, ships, hippodrome tokens, mosaic and estate tiles
        // (plus the per-turn action state) are not modelled yet.

        return $result;
    }

    /**
     * This method is called only once, when a new game is launched. In this method, you must setup the game
     *  according to the game rules, so that the game is ready to be played.
     */
    protected function setupNewGame($players, $options = [])
    {
        $this->playerEnergy->initDb(array_keys($players), initialValue: 2);

        // Randomly determine the starting (first) player, holder of the First
        // Player Token (rulebook setup step 19). Their turn order sets the
        // starting coins (3/4/5/6 for the 1st-4th players, clockwise).
        $playerIds = array_keys($players);
        $firstPlayerId = (int) $playerIds[array_rand($playerIds)];
        $startingCoins = $this->startingCoins($playerIds, $firstPlayerId);

        // Set the colors of the players with HTML color code. The default below is red/green/blue/orange/brown. The
        // number of colors defined here must correspond to the maximum number of players allowed for the gams.
        $gameinfos = $this->getGameinfos();
        $default_colors = $gameinfos['player_colors'];

        foreach ($players as $player_id => $player) {
            // Now you can access both $player_id and $player array
            $query_values[] = vsprintf("(%s, '%s', '%s', %s)", [
                $player_id,
                array_shift($default_colors),
                addslashes($player["player_name"]),
                (int) $startingCoins[$player_id],
            ]);
        }

        // Create players based on generic information, including the starting
        // coins. The other resources (goods, influence, artisans, patricians)
        // take their column defaults from dbmodel.sql (0, except patricians=3).
        static::DbQuery(
            sprintf(
                "INSERT INTO `player` (`player_id`, `player_color`, `player_name`, `player_coins`) VALUES %s",
                implode(",", $query_values)
            )
        );

        $this->reattributeColorsBasedOnPreferences($players, $gameinfos["player_colors"]);
        $this->reloadPlayersBasicInfos();

        // Init global values with their initial values: round, phase, and the
        // first player (the First Player Token holder).
        $this->initGameGlobalVars([
            'round'        => 1,
            'phase'        => self::PHASE_EMPEROR,
            'first_player' => $firstPlayerId,
        ]);

        // Setup Forum board with random tile placement
        $this->setupForumArea();

        // Setup the Emperor tile stack (full shuffled order, top shown at the stack position)
        $this->setupEmperorStack();

        // Activate the first player (First Player Token holder) once everything
        // has been initialized and ready.
        $this->activeNextPlayer($firstPlayerId);

        return EmperorPhase::class;
    }

    /**
     * Example of debug function.
     * Here, jump to a state you want to test (by default, jump to next player state)
     * You can trigger it on Studio using the Debug button on the right of the top bar.
     */
    public function debug_goToState(int $state = 3) {
        $this->gamestate->jumpToState($state);
    }

    /*
    Another example of debug function, to easily create situations you want to test.
    Here, put a card you want to test in your hand (assuming you use the Deck component).

    public function debug_setCardInHand(int $cardType, int $playerId) {
        $card = array_values($this->cards->getCardsOfType($cardType))[0];
        $this->cards->moveCard($card['id'], 'hand', $playerId);
    }
    */
}
