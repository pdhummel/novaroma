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
use Bga\Games\NovaRoma\FollowerCards;
use Bga\Games\NovaRoma\EstateTiles;
use Bga\Games\NovaRoma\Hippodrome;
use Bga\Games\NovaRoma\PlayerBoard;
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
     * The total number of chariot tokens in the Hippodrome (3 per track colour:
     * red / blue / white). At game start IN_PLAY of them are chosen at random and
     * the rest return to the box (Hippodrome::buildRandomChariotSelection). Used
     * by setupHippodrome as a defensive count guard (a bug would corrupt the
     * whole game, so it fails loudly rather than persist a broken set).
     */
    private const HIPP_ODROME_CHARIOT_COUNT = Hippodrome::TOTAL;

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
     * Legionnaires each player has in a 2-player game (rulebook 2P variant: each
     * player has 2 Legionnaires, placed on the Forum after the 1st and 2nd
     * Patrician and recalled in Cleanup). 0 in every other variant. This drives
     * the per-player starting count (setupNewGame) and the 2P Forum/Cleanup
     * branches (later). A round has no Legionnaires unless isTwoPlayerGame().
     */
    public const LEGIONNAIRES_PER_PLAYER = 2;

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
     * The DOM id sent for a Follower Card that is private to a player and not
     * viewable by the current player (a card in another player's hand, see
     * getFollowerDeckState). The front end uses it as the "this is a hidden
     * card" marker (its name / type / sprite cell are blanked so the face
     * cannot be read); it is the mirror of the 'follower-hidden' literal the
     * front end checks.
     */
    public const FOLLOWER_HIDDEN_ID = 'follower-hidden';

    /**
     * Starting coins for the 1st/2nd/3rd/4th player (clockwise from the First
     * Player Token holder), rulebook setup step 19.
     */
    private const STARTING_COINS = [3, 4, 5, 6];

    /**
     * Starting count for each resource good, influence and artisan every player
     * receives at game start (rulebook setup): 1 of each (see
     * startingResources). The coin bundle is per-position (see startingCoins).
     */
    private const STARTING_RESOURCE = 1;

    /**
     * The number of Achievement tokens each player starts the game with
     * (rulebook setup: 4; more are earned via the Race, up to a max of 7).
     * Set per player in startingResources().
     */
    private const STARTING_ACHIEVEMENTS = 4;

    /**
     * The number of colored building blocks each player starts the game with
     * (rulebook setup: 20). They are spent on the Nova Roma Map via the Build
     * action (placing blocks in a zone). Set per player in startingResources().
     */
    private const STARTING_BUILDING_BLOCKS = 20;

    /**
     * The SELECT column list for a player's board row (id, name, colour, score
     * and the resource trackers), with the JS-facing aliases. Shared by
     * getAllDatas (every player) and playerResourceRow (one player) so the two
     * can never diverge: this is the single source of truth for the player-board
     * data sent to the front end.
     */
    private const PLAYER_RESOURCE_SELECT_COLUMNS =
        '`player_id` AS `id`, `player_name` AS `name`, `player_color` AS `color`, `player_score` AS `score`, ' .
        '`player_wheat` AS `wheat`, `player_wine` AS `wine`, ' .
        '`player_stone` AS `stone`, `player_wood` AS `wood`, ' .
        '`player_horse` AS `horse`, `player_coins` AS `coins`, ' .
        '`player_influence` AS `influence`, `player_artisans` AS `artisans`, ' .
        '`player_achievements` AS `achievements`, `player_patricians` AS `patricians`, ' .
        '`player_legionnaires` AS `legionnaires`, ' .
        '`player_buildingblocks` AS `buildingblocks`';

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
     * Setup the Estate Tiles Offer + supply (rulebook setup step 7).
     *
     * The 23 Basic and 7 Special Estate Tiles are shuffled SEPARATELY (EstateTiles
     * ::randomBasicOrder / randomSpecialOrder), and from each shuffled pile the top
     * tiles are shown face up in the Upgrade Offer (OFFER_BASIC = 4 Basic,
     * OFFER_SPECIAL = 1 Special) while the rest form the two face-down supply
     * stacks (19 Basic, 6 Special). The whole set of 30 (offer + both stacks) is
     * persisted to estate_tile_supply in one INSERT, so the Upgrade action's later
     * refill (take an offer tile, slide the Basic offer left and draw a new one
     * from the Basic stack, and likewise for the Special) can be tracked from this
     * one table.
     *
     * This is a SEPARATE table from the per-player `estate_tile` Production Area
     * grid (getEstateGridState); this is the shared supply/offer on the main
     * board, owned by no player.
     *
     * It mirrors setupFollowerDeck (the whole shuffled deck is persisted, with the
     * top cards as the offer) and setupEmperorStack (a count guard fails loudly
     * rather than persist a broken set). The tile catalog, the shuffle and the SQL
     * VALUES list all come from EstateTiles (single source of truth).
     *
     * @return void
     */
    private function setupEstateTiles(): void
    {
        $basicOrder = EstateTiles::randomBasicOrder();
        $specialOrder = EstateTiles::randomSpecialOrder();
        $placement = EstateTiles::supplyPlacement($basicOrder, $specialOrder);

        // Defensive guard: a bug here would corrupt the offer for the whole game,
        // so fail loudly rather than persist a broken set.
        if (count($placement) !== EstateTiles::TOTAL) {
            throw new \RuntimeException(
                sprintf(
                    'EstateTiles produced %d placements, expected %d',
                    count($placement),
                    EstateTiles::TOTAL
                )
            );
        }

        static::DbQuery(
            sprintf(
                "INSERT INTO `estate_tile_supply` (`supply_position`, `broad_type`, `tile_id_str`, `tile_name`, `kind`, `single_use`, `facing`, `location`, `location_arg`, `bg_pos_x`, `bg_pos_y`) VALUES %s",
                EstateTiles::buildSupplyInsertValues($placement)
            )
        );
    }

    /**
     * Setup the Follower draw deck, the Follower Offer and the starting hands at
     * game start (rulebook setup steps 8 + 18).
     *
     * All 40 Follower Cards are shuffled (buildRandomFollowerOrder) and the full
     * order is persisted (follower_deck, top first) so the game can draw from it
     * as the Recruit action and the Follower offer refill take place. From the
     * top of that shuffled order:
     *   - the top OFFER_SIZE (4) cards are placed face up in the Follower Offer
     *     (followerOffer, location = 'offer', slot 0-3);
     *   - the next 2 cards per player are dealt as each player's starting hand
     *     (startingHandDeal at offset OFFER_SIZE, location = 'hand');
     *   - the rest stay in the draw deck (location = 'deck', owner 0, face-up).
     * All three are folded into the SAME INSERT, so the whole initial
     * follower_deck state (offer + draw deck + hands) is one atomic write.
     *
     * This mirrors setupEmperorStack (the whole shuffled order is persisted, top
     * first) and setupForumArea (a count guard fails loudly rather than persist
     * a broken deck). The card catalog, the offer, the deal plan and the SQL
     * VALUES list all come from FollowerCards (single source of truth).
     *
     * @param array<int, int> $playerIds the players to deal to (in any order;
     *   they are sorted ascending for a deterministic deal)
     * @return void
     */
    private function setupFollowerDeck(array $playerIds): void
    {
        $order = FollowerCards::buildRandomFollowerOrder();
        $placement = FollowerCards::followerDeckPlacement($order);

        // Defensive guard: a bug here would corrupt the whole game, so fail
        // loudly rather than persist a broken deck.
        if (count($placement) !== FollowerCards::TOTAL) {
            throw new \RuntimeException(
                sprintf(
                    'FollowerCards produced %d placements, expected %d',
                    count($placement),
                    FollowerCards::TOTAL
                )
            );
        }

        // The Follower Offer (rulebook setup step 8): the top OFFER_SIZE (4)
        // cards, face up, in the 4 offer slots.
        $offer = FollowerCards::followerOffer($order);

        // Deal each player their starting hand (rulebook setup step 18): 2 cards
        // each, from the top of the draw deck (which starts just below the
        // offer), in ascending player order.
        $playerIds = array_values(array_map('intval', $playerIds));
        sort($playerIds);
        $deal = FollowerCards::startingHandDeal($order, $playerIds, FollowerCards::OFFER_SIZE);

        static::DbQuery(
            sprintf(
                "INSERT INTO follower_deck (deck_position, follower_id_str, follower_name, type, bg_pos_x, bg_pos_y, location, owner_player_id, location_arg) VALUES %s",
                FollowerCards::buildFollowerDeckInsertValues($placement, $deal, $offer)
            )
        );
    }

    /**
     * Setup the Hippodrome (the chariot-race area) at game start (rulebook setup
     * step 9).
     *
     * 5 of the 9 chariot tokens are chosen at random (the remaining 4 return to
     * the box). Of the 5 in play, 1 is the Favored Chariot (face up on the
     * Favored space 9B), 1 is the Upcoming Favored Chariot (face up, the top of
     * the stack) and the other 3 are face down in the stack (9A), available for
     * the subsequent rounds. The whole set of 9 (with its in-play/box split and
     * the Favored/Upcoming/available assignment) is persisted to
     * hippodrome_chariot so the Favored/Upcoming rotation (Cleanup step 2) is
     * tracked from the table. The token catalog, the board positions and the SQL
     * VALUES list all come from Hippodrome (single source of truth).
     *
     * This mirrors setupEmperorStack (a count guard fails loudly rather than
     * persist a broken set) and setupForumArea (the catalog + positions come from
     * the dedicated area class).
     *
     * @return void
     */
    private function setupHippodrome(): void
    {
        $placement = Hippodrome::buildRandomChariotSelection();

        // Defensive guards: a bug here would corrupt the board for the whole
        // game, so fail loudly rather than persist a broken chariot set.
        if (count($placement) !== self::HIPP_ODROME_CHARIOT_COUNT) {
            throw new \RuntimeException(
                sprintf(
                    'Hippodrome produced %d chariots, expected %d',
                    count($placement),
                    self::HIPP_ODROME_CHARIOT_COUNT
                )
            );
        }

        // Exactly one Favored and one Upcoming, and IN_PLAY in play (the rest
        // box) — the invariant the Favored/Upcoming rotation relies on.
        $locations = array_map(
            static fn (array $p): string => (string) $p['location'],
            $placement
        );
        $favored = count(array_filter($locations, static fn (string $l): bool => $l === Hippodrome::LOCATION_FAVORED));
        $upcoming = count(array_filter($locations, static fn (string $l): bool => $l === Hippodrome::LOCATION_UPCOMING));
        if ($favored !== 1 || $upcoming !== 1) {
            throw new \RuntimeException(
                sprintf('Hippodrome produced %d Favored / %d Upcoming, expected 1 / 1', $favored, $upcoming)
            );
        }

        static::DbQuery(
            sprintf(
                "INSERT INTO hippodrome_chariot (chariot_id_str, color, location, position, `left`, `top`) VALUES %s",
                Hippodrome::buildInsertValues($placement)
            )
        );
    }

    /**
     * Setup the Hippodrome wheel tokens (the player race positions) at game start
     * (rulebook setup step 10: "Place 1 Hippodrome Tracker from each player on the
     * starting spaces of the 3 hippodrome tracks. Stack them in any order.").
     *
     * Each player places one wheel token of their colour on the starting space
     * (position 0) of every track (3 tracks), so a N-player game has 3N wheels. The
     * wheel set is built by Hippodrome::wheels (single source of truth for the
     * track geometry and the initial stack order, player id ascending: the smallest
     * id is the top of the stack) and persisted to hippodrome_wheel — mirroring
     * setupHippodrome (the chariots) and setupForumArea (the catalog + positions
     * come from the dedicated area class).
     *
     * The players (id + colour) are read from the player table, which the player
     * INSERT above has already populated after reattributeColorsBasedOnPreferences
     * has finalised the colours, so the wheels always match the actual players.
     *
     * A defensive guard fails loudly if the produced wheel count is not (players x
     * tracks) — a bug here would corrupt the board for the whole game.
     *
     * @return void
     */
    private function setupWheels(): void
    {
        $rows = $this->getCollectionFromDb(
            "SELECT player_id, player_color FROM player ORDER BY player_id"
        );
        $players = array_map(
            static fn (array $p): array => [
                'player_id'    => (int) $p['player_id'],
                'player_color' => (string) $p['player_color'],
            ],
            (array) $rows
        );

        $wheels = Hippodrome::wheels($players);

        // Defensive guard: exactly one wheel per player per track (players x
        // tracks). A bug in the catalog or the read would corrupt the board for
        // the whole game, so fail loudly rather than persist a broken wheel set.
        $expected = count($players) * count(Hippodrome::TRACK_COLORS);
        if (count($wheels) !== $expected) {
            throw new \RuntimeException(
                sprintf('Hippodrome produced %d wheels, expected %d', count($wheels), $expected)
            );
        }

        static::DbQuery(
            sprintf(
                "INSERT INTO hippodrome_wheel (wheel_id_str, player_id, color, track, position, stack_order, `left`, `top`) VALUES %s",
                Hippodrome::buildWheelInsertValues($wheels)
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
     * Get the Hippodrome (chariot-race area) state for the front end: the chariot
     * tokens currently in play (location != box), projected from the persisted
     * hippodrome_chariot table.
     *
     * The 5 in-play tokens are returned, each with its DOM id, colour, location
     * (favored / upcoming / available) and position, plus the board % coordinates
     * (left/top) of its location (from Hippodrome::chariotPosition, the single
     * source of truth for the Hippodrome geometry). The 4 tokens returned to the
     * box (location = box) are NOT sent — they are not rendered and are irrelevant
     * to the UI (rulebook: returned to the box without being looked at).
     *
     * The front end renders these verbatim (Game.js setupHippodrome): the Favored
     * and Upcoming tokens face up (their colour visible), and the available
     * tokens as a face-down stack (a count badge). Ordered by location then
     * position so the front end can group the Favored / Upcoming / available stably
     * (the available position is the stack order, 0 = top = next Upcoming).
     *
     * @return array<int, array{
     *     id: string, color: string, location: string, position: int,
     *     left: float, top: float}>
     */
    public function getHippodromeState(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT chariot_id_str, color, location, position, `left`, `top` " .
            "FROM hippodrome_chariot WHERE location <> 'box' " .
            "ORDER BY location, position"
        );

        // Coerce numeric fields to floats (the DB returns strings) so the JSON
        // sent to the front end carries real numbers, matching Hippodrome.
        $state = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $state[] = [
                    'id'       => (string)$row['chariot_id_str'],
                    'color'    => (string)$row['color'],
                    'location' => (string)$row['location'],
                    'position' => (int)$row['position'],
                    'left'     => (float)$row['left'],
                    'top'      => (float)$row['top'],
                ];
            }
        }

        return $state;
    }

    /**
     * Get the Hippodrome wheel state for the front end: the player race positions
     * (one wheel per player per track), projected from the persisted
     * hippodrome_wheel table.
     *
     * Every wheel is returned (unlike the chariots, there is no "box" to filter —
     * every player has a wheel on every track), each with its DOM id, owning player
     * id, colour (the hex as stored; the FE resolves the token art
     * img/<name>-wheel.png from it, like the player board), track (red / blue /
     * white), position on the track (0-7), stack order (0 = top of the stack) and
     * the slot's board % coordinates (left/top, from Hippodrome::trackPosition, the
     * single source of truth). The front end (setupWheels) draws each wheel at its
     * slot plus a small diagonal fan offset per stack order, so the DOM always
     * matches this model.
     *
     * Ordered by (track, position, stack_order) so the front end can group a stack
     * stably (all wheels of one position together, top of the stack first).
     *
     * @return array<int, array{
     *     id: string, player_id: int, color: string, track: string,
     *     position: int, stack_order: int, left: float, top: float}>
     */
    public function getWheelsState(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT wheel_id_str, player_id, color, track, position, stack_order, `left`, `top` " .
            "FROM hippodrome_wheel ORDER BY track, position, stack_order"
        );

        // Coerce numeric fields to int/float (the DB returns strings) so the JSON
        // sent to the front end carries real numbers, matching Hippodrome.
        $state = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $state[] = [
                    'id'          => (string) $row['wheel_id_str'],
                    'player_id'   => (int) $row['player_id'],
                    'color'       => (string) $row['color'],
                    'track'       => (string) $row['track'],
                    'position'    => (int) $row['position'],
                    'stack_order' => (int) $row['stack_order'],
                    'left'        => (float) $row['left'],
                    'top'         => (float) $row['top'],
                ];
            }
        }

        return $state;
    }

    /**
     * Advance the given player's wheel on a track by one position (the Race
     * action's step advance, rulebook p.12): the wheel moves one step toward the
     * finish (clamped at the finish), stacking on top of any wheel already at the
     * new position, and the wheels it leaves behind shift up in their stack. The
     * geometry and the stack recompute come from Hippodrome::advanceWheel (the
     * single source of truth); this reads the track's wheels, folds the result
     * into the hippodrome_wheel rows (only the wheels whose position or stack
     * order changed are written), so the persisted board matches the model.
     *
     * @param int $playerId the player whose wheel advances
     * @param string $track the track (red / blue / white)
     * @return void
     * @throws \InvalidArgumentException if the track is unknown
     * @throws \RuntimeException if the player has no wheel on the track
     */
    public function advanceWheel(int $playerId, string $track): void
    {
        // Read the track's wheels (the mover plus any it stacks onto or leaves
        // behind); Hippodrome::advanceWheel needs the whole track to recompute the
        // stacks at the new and the old position.
        $wheels = $this->getCollectionFromDb(
            "SELECT wheel_id_str, player_id, color, track, position, stack_order, `left`, `top` " .
            "FROM hippodrome_wheel WHERE track = '" . $track . "' ORDER BY stack_order"
        );

        // Normalise to the shape Hippodrome::advanceWheel expects (id / player_id
        // / track / position / stack_order), keeping every field so the result
        // carries the unchanged ones (color, the original left/top) back.
        $normalized = [];
        if (is_array($wheels)) {
            foreach ($wheels as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $normalized[] = [
                    'id'          => (string) $row['wheel_id_str'],
                    'player_id'   => (int) $row['player_id'],
                    'color'       => (string) $row['color'],
                    'track'       => (string) $row['track'],
                    'position'    => (int) $row['position'],
                    'stack_order' => (int) $row['stack_order'],
                    'left'        => (float) $row['left'],
                    'top'         => (float) $row['top'],
                ];
            }
        }

        // The new wheel set (positions + stack orders + left/top) from the model.
        $new = Hippodrome::advanceWheel($normalized, $playerId, $track);

        // Diff old vs new; write only the wheels whose position or stack order
        // changed (a move changes the mover plus the stacks it touches).
        $oldById = [];
        foreach ($normalized as $row) {
            $oldById[(string) $row['id']] = $row;
        }
        foreach ($new as $row) {
            $id = (string) $row['id'];
            $old = $oldById[$id] ?? null;
            if ($old === null
                || (int) $old['position'] !== (int) $row['position']
                || (int) $old['stack_order'] !== (int) $row['stack_order']
            ) {
                static::DbQuery(
                    sprintf(
                        "UPDATE hippodrome_wheel SET position = %d, stack_order = %d, `left` = %s, `top` = %s WHERE wheel_id_str = '%s'",
                        (int) $row['position'],
                        (int) $row['stack_order'],
                        self::num((float) $row['left']),
                        self::num((float) $row['top']),
                        $id
                    )
                );
            }
        }
    }

    /**
     * Format a float coordinate without trailing zeros (28 not 28.000000000000004)
     * for SQL INSERT/UPDATE strings — the same rule as the per-component `num`
     * helpers (ForumArea / FollowerCards / Hippodrome); kept here so the wheel
     * UPDATE (advanceWheel) carries clean coordinates.
     */
    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        return $s === '' ? '0' : $s;
    }

    /**
     * Get the unclaimed-Achievement-token state for the front end: one entry per
     * player, projected from the player table.
     *
     * Each player colour has Hippodrome::ACHIEVEMENT_TOKENS_TOTAL (7) Achievement
     * tokens: STARTING_ACHIEVEMENTS (4) start on the player's board (tracked as
     * `player_achievements`) and the rest are UNCLAIMED, stored in the Hippodrome
     * area (rulebook setup). A player's unclaimed count is the total minus their
     * claimed (held) tokens, floored at 0 (Hippodrome::unclaimedAchievements) —
     * 3 at setup, 0 once all 7 are claimed.
     *
     * Every player is returned (the projection is complete, like getWheelsState;
     * the "display only when > 0" rule is a front-end concern — Game.js
     * setupUnclaimedAchievements renders a stack only for a positive count). The
     * Nth player (by id ascending, like the wheels) takes the Nth unclaimed-stack
     * slot (Hippodrome::unclaimedAchievementPosition), and this slot is the
     * player's index in the FULL ascending list — so a player keeps their slot
     * even when their count drops to 0 and their stack disappears.
     *
     * Each entry carries the DOM id (nr-unclaimed-achievement-<player_id>), the
     * owning player id, the player colour (hex, as stored; the FE resolves the
     * token art img/<name>-achievement-token.png from it, like the player board
     * / wheels), the unclaimed count (the number badge, may be 0), and the board
     * % coordinates (left/top, from Hippodrome::unclaimedAchievementPosition, the
     * single source of truth for the slot geometry).
     *
     * @return array<int, array{
     *     id: string, player_id: int, color: string, count: int,
     *     left: float, top: float}>
     */
    public function getUnclaimedAchievementsState(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `player_id`, `player_color`, `player_achievements` " .
            "FROM `player` ORDER BY `player_id`"
        );

        // The Nth player (by id ascending) takes the Nth unclaimed-stack slot
        // (0-based); the slot is the index in the FULL list, independent of the
        // count, so a player's slot is stable as their count changes.
        $state = [];
        $slot = 0;
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int) $row['player_id'];
                $pos = Hippodrome::unclaimedAchievementPosition($slot);
                $slot++;
                $state[] = [
                    'id'        => 'nr-unclaimed-achievement-' . $pid,
                    'player_id' => $pid,
                    'color'     => (string) $row['player_color'],
                    'count'     => Hippodrome::unclaimedAchievements(
                        (int) ($row['player_achievements'] ?? 0)
                    ),
                    'left'      => (float) $pos['x'],
                    'top'       => (float) $pos['y'],
                ];
            }
        }

        return $state;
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
     * The fixed starting-resource bundle every player receives at game start
     * (rulebook setup): 1 of each good, 1 influence, 1 artisan and 4 Achievement
     * tokens. Unlike the coins, this bundle is identical for every player, so
     * the map is keyed by
     * player-column suffix (the column is `player_` . $suffix) rather than by
     * player id; the coin bundle is per-position and handled separately (see
     * startingCoins).
     *
     * @return array<string,int> map of column suffix (e.g. "wheat", "influence",
     *   "artisans", "achievements") => starting count
     */
    private function startingResources(): array
    {
        $resources = [];
        foreach (PlayerBoard::GOODS as $good) {
            $resources[$good] = self::STARTING_RESOURCE;
        }
        $resources['influence'] = self::STARTING_RESOURCE;
        $resources['artisans']  = self::STARTING_RESOURCE;
        // Achievement tokens: a fixed starting bundle (4, see
        // STARTING_ACHIEVEMENTS), like the goods/influence/artisans above.
        $resources['achievements'] = self::STARTING_ACHIEVEMENTS;
        // Building blocks: a fixed starting bundle (20, see
        // STARTING_BUILDING_BLOCKS), like the achievements above; spent on the
        // map via the Build action.
        $resources['buildingblocks'] = self::STARTING_BUILDING_BLOCKS;
        return $resources;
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
        $resources = ['wheat', 'wine', 'stone', 'wood', 'horse', 'coins', 'influence', 'artisans', 'achievements', 'patricians', 'legionnaires', 'buildingblocks'];
        foreach ($players as $id => $player) {
            foreach ($resources as $r) {
                $players[$id][$r] = (int) ($player[$r] ?? 0);
            }
        }
    }

    /**
     * Fetch one player's board row (id, name, colour, score and the resource
     * trackers) as the front end expects it — the same aliases getAllDatas uses
     * for every player (see PLAYER_RESOURCE_SELECT_COLUMNS, the single source of
     * truth).
     *
     * Used by the "resourcesChanged" notification so the front end can redraw a
     * player's board after a resource change (e.g. a forfeit's +1 Coin) without a
     * page refresh: BGA does not re-run setup() on a state change, so the player
     * board (drawn once in setup()) must be re-drawn from the fresh row here.
     *
     * @param int $playerId the player whose board row to fetch
     * @return array<string, mixed> the player's board row (resource fields
     *   coerced to int, like getAllDatas); empty when the player is unknown
     */
    public function playerResourceRow(int $playerId): array
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT " . self::PLAYER_RESOURCE_SELECT_COLUMNS .
                " FROM `player` WHERE `player_id` = " . (int) $playerId
            )
        );
        if ($row === null) {
            return [];
        }
        // Coerce the resource fields to int (getCollectionFromDb returns
        // strings), mirroring coercePlayerResources in getAllDatas.
        $players = [$playerId => $row];
        $this->coercePlayerResources($players);
        return $players[$playerId];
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

    /**
     * Whether this is a 2-player game (the Legionnaire variant). A 2-player game
     * is exactly two players (rulebook 2P variant: each player has 2 Legionnaires,
     * placed on the Forum after the 1st and 2nd Patrician and recalled in
     * Cleanup). This drives the per-player starting Legionnaire count
     * (setupNewGame) and the 2P Forum/Cleanup branches (a later step).
     *
     * @return bool
     */
    public function isTwoPlayerGame(): bool
    {
        return $this->playerCount() === 2;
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
     * Inserts a `forum_placement` row (kind = patrician) and decrements the
     * player's Patrician supply by one (the token is now on the Forum until it is
     * recalled in Cleanup).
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

        // Placing a Patrician on the Forum spends one from the player's personal
        // supply (3 at setup, recalled to 3 in Cleanup at the end of the round).
        $this->addPatricians($playerId, -1);
    }

    /**
     * Whether a Forum cell is occupied this round (by any piece).
     *
     * A cell is occupied if a Patrician or Legionnaire was placed there this
     * round (forum_placement) OR if the Emperor figure is on it this round
     * (emperor_placement) — the Emperor occupies a cell of the same 4x4 grid,
     * so a Patrician may not be placed on top of it.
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
        if ($this->firstRow($rows) !== null) {
            return true;
        }
        // The Emperor occupies a cell of the same 4x4 grid this round; a
        // Patrician may not be placed on top of it (emperor_placement).
        $rows = $this->getCollectionFromDb(
            "SELECT `id` FROM `emperor_placement` " .
            "WHERE `round` = " . (int) $round .
            " AND `grid_x` = " . (int) $col .
            " AND `grid_y` = " . (int) $row .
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
     * Every piece placed on the Forum this round (Patricians now; a Legionnaire in
     * the 2P / Solo variants, a later step), shaped for the front end from the
     * `forum_placement` table — the same single source of truth the placement
     * helper writes (placePatrician) and the occupancy / power helpers read
     * (isCellOccupied, actionPower). Each entry carries its board coordinates
     * (from ForumArea::emperorGridPosition, the shared 4x4 grid the Emperor also
     * occupies) so the front end can render it verbatim, and its placing player /
     * kind so the front end can colour the marker.
     *
     * This is what makes the placed Patricians persist on the Forum for the whole
     * round (until the Cleanup phase recalls them): the front end renders this
     * layer in setup() (from gamedatas.forumPlacements) and adds to it live via the
     * "patricianPlaced" notification — it is NOT redrawn per turn, so a Patrician
     * stays visible once placed rather than vanishing when its turn ends.
     *
     * Ordered by `placed_order` (the placement order within the round).
     *
     * @return array<int, array{playerId:int,col:int,row:int,kind:int,placedOrder:int,left:float,top:float}>
     */
    public function getForumPlacements(): array
    {
        $round = (int) $this->bga->globals->get('round', 1);
        $rows = $this->getCollectionFromDb(
            "SELECT `player_id`, `col`, `row`, `kind`, `placed_order` " .
            "FROM `forum_placement` WHERE `round` = " . (int) $round .
            " ORDER BY `placed_order`"
        );

        // Coerce numeric fields (the DB returns strings) and attach the board
        // coordinates, mirroring getForumAreaState / getEmperorPlacement.
        $placements = [];
        foreach ($rows as $row) {
            $col = (int) $row['col'];
            $gridRow = (int) $row['row'];
            $cell = ForumArea::emperorGridPosition($col, $gridRow);
            $placements[] = [
                'playerId'    => (int) $row['player_id'],
                'col'         => $col,
                'row'         => $gridRow,
                'kind'        => (int) $row['kind'],
                'placedOrder' => (int) $row['placed_order'],
                'left'        => $cell['x'],
                'top'         => $cell['y'],
            ];
        }

        return $placements;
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

    /**
     * The action id occupying a Forum slot, given the action id — the inverse of
     * getActionIdForSlot. Used to resolve which line (column or row) an action
     * governs, for the power calculation (actionPower).
     *
     * @param string $actionId the action id, e.g. "action-trade"
     * @return int|null the slot (0-7), or null if the action is not on the Forum
     */
    public function getSlotForAction(string $actionId): ?int
    {
        $rows = $this->getCollectionFromDb(
            sprintf(
                "SELECT `slot_id` FROM `forum_action` WHERE `action_id_str` = '%s' LIMIT 1",
                addslashes($actionId)
            )
        );
        $row = $this->firstRow($rows);
        return $row === null ? null : (int) $row['slot_id'];
    }

    /**
     * The two actions a Patrician placed at (col, row) unlocks on the Forum
     * (rulebook p.7: "actions at the end of that row and column"; docs §5):
     *
     *   - the column action = the action tile in slot `col` (the top row, slots
     *     0-3) — it governs column `col`;
     *   - the row action    = the action tile in slot `4 + row` (the right
     *     column, slots 4-7) — it governs row `row`.
     *
     * This is the single source of truth for that mapping; the Forum turn
     * (ForumTurn::actPlacePatrician) records the result in the turn. The action
     * ids come from the shuffled `forum_action` table (getActionIdForSlot), so a
     * slot that is somehow unfilled yields null (defensive; all slots are filled
     * at setup).
     *
     * @param int $col Forum grid column 0-3 (the column action's slot)
     * @param int $row Forum grid row 0-3 (the row action is at slot 4 + row)
     * @return array{colActionId: string|null, rowActionId: string|null} the two
     *   unlocked action ids
     */
    public function actionsForPatrician(int $col, int $row): array
    {
        return [
            'colActionId' => $this->getActionIdForSlot($col),
            'rowActionId' => $this->getActionIdForSlot(ForumArea::SPRITE_COLS + $row),
        ];
    }

    /**
     * The power of an action for a player, given the current Forum (rulebook p.7;
     * docs §5 "Power calculation"). An action governs exactly one line — the
     * column or row whose end it sits on, resolved from its slot — and its power
     * is:
     *
     *   power = min(3,
     *       (this player's Patricians in that line this round)
     *     + (the Emperor token in that line this round ? 1 : 0)
     *   )
     *
     * - The cap of 3 (excess wasted) and the "+1 if the Emperor is in the line"
     *   come from p.7; active-Follower power bonuses are added later by the
     *   action sub-states (a Follower lives on the player board, not the Forum,
     *   so it is not part of the Forum-area state here).
     * - Only Patricians (kind = 1) count toward the power; Legionnaires
     *   (kind = 2, 2P/Solo) block a cell but give no power.
     * - The line comes from the action's slot (top row 0-3 -> a column action on
     *   that column; right column 4-7 -> a row action on row slot-4), and the
     *   placements from `forum_placement` / `emperor_placement` for the current
     *   round.
     *
     * @param int    $playerId the player whose power is computed
     * @param string $actionId the action id, e.g. "action-trade"
     * @return int the power, 0..3 (0 when the line is empty and the Emperor is
     *   not in it; at least 1 when the player has a Patrician in the line)
     * @throws \RuntimeException if the action id is not on the Forum
     */
    public function actionPower(int $playerId, string $actionId): int
    {
        $slot = $this->getSlotForAction($actionId);
        if ($slot === null) {
            throw new \RuntimeException("Unknown Forum action: $actionId");
        }
        // A slot in the top row (0..SPRITE_COLS-1) is a column action governing
        // that column; a slot in the right column (SPRITE_COLS..) is a row action
        // governing row slot - SPRITE_COLS.
        $column = $slot < ForumArea::SPRITE_COLS;
        $index = $column ? $slot : $slot - ForumArea::SPRITE_COLS;
        $round = $this->getRound();

        $power = $this->patricianCountInLine($playerId, $round, $column, $index);
        if ($this->emperorInLine($round, $column, $index)) {
            $power++;
        }
        return min(3, $power);
    }

    /**
     * The power of an action for a player, or null when it cannot be computed —
     * the action is not a Forum action (its slot is unknown) or the player is
     * unknown (0 / null). A safe wrapper over {@see self::actionPower} (which
     * throws for an action id not on the Forum) for callers that render an
     * optional power label, e.g. the "Trade (2)" action buttons / the action
     * sub-state title. Before a Patrician is placed the action ids are null, so
     * the power is null too.
     *
     * @param int|null    $playerId the player whose power is computed (null / 0 -> null)
     * @param string|null $actionId the action id, e.g. "action-trade" (null -> null)
     * @return int|null the power 0..3, or null when the action / player is unknown
     */
    public function actionPowerOrNull(?int $playerId, ?string $actionId): ?int
    {
        if ($playerId === null || $playerId <= 0 || $actionId === null) {
            return null;
        }
        // actionPower throws for an action id not on the Forum; guard so a
        // rendering caller never has to (e.g. a slot that is somehow unfilled).
        if ($this->getSlotForAction($actionId) === null) {
            return null;
        }
        return $this->actionPower($playerId, $actionId);
    }

    /**
     * The number of a player's Patricians (kind = 1) in a Forum line this round.
     * A column line counts Patricians with `col = $index`; a row line counts
     * `row = $index`. Legionnaires (kind = 2) are excluded — they give no power.
     *
     * @param int  $playerId the player whose Patricians are counted
     * @param int  $round    the round the placements belong to
     * @param bool $column   true for a column line, false for a row line
     * @param int  $index    the line index (0-3): the column or the row
     * @return int the count of the player's Patricians in that line
     */
    private function patricianCountInLine(int $playerId, int $round, bool $column, int $index): int
    {
        $cell = $column ? 'col' : 'row';
        $rows = $this->getCollectionFromDb(
            "SELECT COUNT(*) AS n FROM `forum_placement` " .
            "WHERE `round` = " . (int) $round .
            " AND `player_id` = " . (int) $playerId .
            " AND `kind` = 1" .
            " AND `$cell` = " . (int) $index
        );
        $row = $this->firstRow($rows);
        return $row === null ? 0 : (int) ($row['n'] ?? 0);
    }

    /**
     * Whether the Emperor token sits in a Forum line this round (the +1 power
     * bonus, p.7). The Emperor occupies one cell of the 4x4 grid
     * (emperor_placement); it is "in a line" if that line is the column of that
     * cell (`grid_x`) or the row of that cell (`grid_y`). False when no Emperor
     * has been placed this round.
     *
     * @param int  $round  the round the placement belongs to
     * @param bool $column true for a column line, false for a row line
     * @param int  $index  the line index (0-3): the column or the row
     * @return bool
     */
    private function emperorInLine(int $round, bool $column, int $index): bool
    {
        $cell = $column ? 'grid_x' : 'grid_y';
        $rows = $this->getCollectionFromDb(
            "SELECT `id` FROM `emperor_placement` " .
            "WHERE `round` = " . (int) $round .
            " AND `$cell` = " . (int) $index .
            " LIMIT 1"
        );
        return $this->firstRow($rows) !== null;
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
     * Set the action currently being performed in an action sub-state (the one
     * whose sub-actions are on screen), or null to clear it when the sub-state
     * completes and returns to the turn.
     *
     * The turn holds both unlocked actions (column + row), so which one the
     * sub-state is resolving must be tracked here: BGA state args do not persist
     * across a transition, and the sub-state (actFinish / actForfeit) reads this
     * to know which of the two to mark. Set by ForumTurn::actPerformAction before
     * entering the sub-state, cleared on the sub-state's completion.
     *
     * Beginning a (non-null) action also resets the "a non-forfeit sub-action has
     * been taken" flag (see markActionSubActionPerformed / hasActionSubActionTaken):
     * each action starts fresh, so its Forfeit / End-Action gating re-opens.
     * Clearing the active action (null, on completion) leaves the flag as-is — it
     * is only read while a sub-state is active, and the next actPerformAction
     * resets it.
     *
     * @param string|null $actionId the action id, e.g. "action-trade", or null
     * @return void
     */
    public function setActiveAction(?string $actionId): void
    {
        $turn = $this->getCurrentTurn();
        $turn['active_action_id_str'] = $actionId;
        if ($actionId !== null) {
            $turn['action_subaction_taken'] = 0;
        }
        $this->setCurrentTurn($turn);
    }

    /**
     * The action currently being performed in an action sub-state (see
     * setActiveAction), or null when no sub-state is active (e.g. in the turn
     * itself).
     *
     * @return string|null the active action id, or null
     */
    public function getActiveAction(): ?string
    {
        $action = $this->getCurrentTurn()['active_action_id_str'] ?? null;
        return $action === null ? null : (string) $action;
    }

    /**
     * Whether a non-forfeit sub-action has been taken in the active action (the
     * "progress" flag that drives the Forfeit / End-Action gating in the action
     * sub-states — see ActionStateBase). Set by markActionSubActionPerformed,
     * reset to 0 whenever an action begins (via setActiveAction). Read only while
     * a sub-state is active.
     *
     * @return bool true once a non-forfeit sub-action has been taken
     */
    public function hasActionSubActionTaken(): bool
    {
        return !empty($this->getCurrentTurn()['action_subaction_taken']);
    }

    /**
     * Record that a non-forfeit sub-action has been taken in the active action
     * (e.g. a Trade "Gain Coins" / "Discard 2 Followers" / "Purchase a Resource").
     * This closes the action's Forfeit (a player may forfeit OR take sub-actions,
     * not both — rulebook p.7) and opens its End Action (actFinish becomes
     * available only once a sub-action has been taken). Idempotent; the flag lives
     * in the current turn so it survives a mid-action page refresh.
     *
     * @return void
     */
    public function markActionSubActionPerformed(): void
    {
        $turn = $this->getCurrentTurn();
        $turn['action_subaction_taken'] = 1;
        $this->setCurrentTurn($turn);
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
     * Add (positive) or remove (negative) coins from a player's pile (coins are
     * not capped, unlike goods / influence). This is the coin mutator for the
     * action sub-states: e.g. Trade gains the power coins (positive) and buys
     * goods (negative, 1 per good).
     *
     * @return void
     */
    public function addCoins(int $playerId, int $amount): void
    {
        static::DbQuery(
            "UPDATE `player` SET `player_coins` = `player_coins` + " . (int) $amount .
            " WHERE `player_id` = " . (int) $playerId
        );
    }

    // -------------------------------------------------------------------------
    // Player board: resource trackers.
    //
    // The player board's goods (0-5), influence (0-8, over 8 -> 1 coin each),
    // Available Artisan Area (any number during the round; capped at 3 in
    // Cleanup) and held Achievement tokens (4 at setup) live as columns on the
    // `player` table. The caps come from PlayerBoard (single source of truth);
    // these helpers read and write them, clamping the goods / influence to their
    // caps and applying the over-8-to-coins rule. Coins, Achievements and the
    // Artisans are never capped in play (a count is only floored at 0) — the
    // Artisans' cap of 3 is a Cleanup concern (PlayerBoard::clampArtisans),
    // because "you may have any number of Artisans during the round" (rulebook
    // p.13); it is enforced only when Cleanup returns the extras to the supply.
    // -------------------------------------------------------------------------

    /**
     * Read the Available Artisan Area count (the Artisans the player has hired
     * and not yet placed; rulebook p.13). Any number is allowed during the round
     * (the cap of 3 is a Cleanup concern, PlayerBoard::clampArtisans); the count
     * is floored at 0 in play.
     *
     * @param int $playerId
     * @return int
     */
    public function getArtisans(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'artisans');
    }

    /**
     * Read a player's coins (uncapped).
     *
     * @param int $playerId
     * @return int
     */
    public function getCoins(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'coins');
    }

    /**
     * Read a player's held Achievement tokens (uncapped; 4 at setup, more are
     * earned via the Race, up to a max of 7).
     *
     * @param int $playerId
     * @return int
     */
    public function getAchievements(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'achievements');
    }

    /**
     * Read a player's influence level (0..INFLUENCE_MAX).
     *
     * @param int $playerId
     * @return int
     */
    public function getInfluence(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'influence');
    }

    /**
     * Read a good's count for a player (0..GOOD_MAX).
     *
     * @param int    $playerId
     * @param string $good one of PlayerBoard::GOODS (wheat/wood/stone/wine/horse)
     * @return int
     * @throws \InvalidArgumentException if $good is not one of the five goods
     */
    public function getGood(int $playerId, string $good): int
    {
        if (!PlayerBoard::isGood($good)) {
            throw new \InvalidArgumentException("Unknown good: $good");
        }
        return (int) $this->getPlayerResource($playerId, $good);
    }

    /**
     * Read one raw resource column for a player (returns 0 when the player has
     * no row). This is the shared read for getGood / getInfluence /
     * getArtisans / getCoins / getAchievements; the column name is
     * `player_` . $resource.
     *
     * @param int    $playerId
     * @param string $resource a resource column suffix, e.g. "wheat" or "coins"
     * @return int
     */
    private function getPlayerResource(int $playerId, string $resource): int
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `player_" . $resource . "` AS `value` FROM `player` " .
            "WHERE `player_id` = " . (int) $playerId . " LIMIT 1"
        );
        $row = $this->firstRow($rows);
        return $row === null ? 0 : (int) ($row['value'] ?? 0);
    }

    /**
     * Set a good's count, clamped to 0..GOOD_MAX (excess over the cap is wasted,
     * p.3). A value below 0 is floored at 0.
     *
     * @param int    $playerId
     * @param string $good one of PlayerBoard::GOODS
     * @param int    $value the requested count (may be out of range; it is clamped)
     * @return int the count actually stored
     * @throws \InvalidArgumentException if $good is not one of the five goods
     */
    public function setGood(int $playerId, string $good, int $value): int
    {
        if (!PlayerBoard::isGood($good)) {
            throw new \InvalidArgumentException("Unknown good: $good");
        }
        $clamped = PlayerBoard::clampGood($value);
        static::DbQuery(
            "UPDATE `player` SET `player_" . $good . "` = " . $clamped .
            " WHERE `player_id` = " . (int) $playerId
        );
        return $clamped;
    }

    /**
     * Change a good's count by $delta (positive to gain, negative to spend),
     * clamped to 0..GOOD_MAX.
     *
     * @param int    $playerId
     * @param string $good one of PlayerBoard::GOODS
     * @param int    $delta the change (e.g. +2 to gain, -1 to spend)
     * @return int the count actually stored
     * @throws \InvalidArgumentException if $good is not one of the five goods
     */
    public function addGood(int $playerId, string $good, int $delta): int
    {
        return $this->setGood($playerId, $good, $this->getGood($playerId, $good) + $delta);
    }

    /**
     * Set a player's influence, clamped to 0..INFLUENCE_MAX; any point over the
     * cap becomes 1 coin each (rulebook p.8). A value below 0 is floored at 0.
     *
     * @param int $playerId
     * @param int $value the requested influence (may exceed 8)
     * @return array{influence: int, coins: int} the influence stored and the
     *   coins added from the overflow (0 when $value <= INFLUENCE_MAX)
     */
    public function setInfluence(int $playerId, int $value): array
    {
        $resolved = PlayerBoard::splitInfluence($value);
        static::DbQuery(
            "UPDATE `player` SET `player_influence` = " . (int) $resolved['influence'] .
            " WHERE `player_id` = " . (int) $playerId
        );
        if ($resolved['coins'] > 0) {
            $this->addCoins($playerId, (int) $resolved['coins']);
        }
        return $resolved;
    }

    /**
     * Change a player's influence by $delta (positive to gain, negative to
     * spend), applying the over-8-to-coins rule to the resulting total.
     *
     * @param int $playerId
     * @param int $delta the change (e.g. +3 to gain, -2 to spend)
     * @return array{influence: int, coins: int}
     */
    public function addInfluence(int $playerId, int $delta): array
    {
        return $this->setInfluence($playerId, $this->getInfluence($playerId) + $delta);
    }

    /**
     * Set the Available Artisan Area count, floored at 0 (rulebook p.13: "you
     * may have any number of Artisans during the round"). A value below 0 is
     * floored at 0; a value above the in-play count is stored as-is — the cap of
     * 3 is a Cleanup concern (PlayerBoard::clampArtisans), NOT enforced here
     * (Cleaning returns any over 3 to the supply). This is why the Produce
     * hire (ProduceAction::actHireArtisan) can grow the count past 3: power can
     * be 3 and the player starts with 1, so 4+ Artisans are reachable.
     *
     * @param int $playerId
     * @param int $value the requested count (may be negative; it is floored at 0)
     * @return int the count actually stored
     */
    public function setArtisans(int $playerId, int $value): int
    {
        $count = max(0, $value);
        static::DbQuery(
            "UPDATE `player` SET `player_artisans` = " . $count .
            " WHERE `player_id` = " . (int) $playerId
        );
        return $count;
    }

    /**
     * Change the Available Artisan Area count by $delta (positive to hire / add,
     * negative to spend / place), floored at 0. The cap of 3 is a Cleanup
     * concern (PlayerBoard::clampArtisans), not enforced here (you may have any
     * number of Artisans during the round — rulebook p.13).
     *
     * @param int $playerId
     * @param int $delta the change (e.g. +1 to hire, -1 to spend for a Race step)
     * @return int the count actually stored
     */
    public function addArtisans(int $playerId, int $delta): int
    {
        return $this->setArtisans($playerId, $this->getArtisans($playerId) + $delta);
    }

    /**
     * Set a player's held Achievement tokens. Like coins the count is not capped
     * (up to 7 in play: 4 at setup + 3 earned via the Race), but a negative
     * value is floored at 0 (you cannot hold fewer than zero tokens).
     *
     * @param int $playerId
     * @param int $value the requested count (may be negative; it is floored at 0)
     * @return int the count actually stored
     */
    public function setAchievements(int $playerId, int $value): int
    {
        $count = max(0, $value);
        static::DbQuery(
            "UPDATE `player` SET `player_achievements` = " . (int) $count .
            " WHERE `player_id` = " . (int) $playerId
        );
        return $count;
    }

    /**
     * Change a player's held Achievement tokens by $delta (positive to earn,
     * negative to place on the Mosaic), floored at 0.
     *
     * @param int $playerId
     * @param int $delta the change (e.g. +1 to earn, -1 to place)
     * @return int the count actually stored
     */
    public function addAchievements(int $playerId, int $delta): int
    {
        return $this->setAchievements($playerId, $this->getAchievements($playerId) + $delta);
    }

    /**
     * Read a player's remaining colored building blocks (uncapped; 20 at setup,
     * spent on the map via the Build action).
     *
     * @param int $playerId
     * @return int
     */
    public function getBuildingBlocks(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'buildingblocks');
    }

    /**
     * Set a player's remaining colored building blocks. Like coins and
     * achievements the count is not capped, but a negative value is floored at
     * 0 (you cannot hold fewer than zero blocks).
     *
     * @param int $playerId
     * @param int $value the requested count (may be negative; it is floored at 0)
     * @return int the count actually stored
     */
    public function setBuildingBlocks(int $playerId, int $value): int
    {
        $count = max(0, $value);
        static::DbQuery(
            "UPDATE `player` SET `player_buildingblocks` = " . (int) $count .
            " WHERE `player_id` = " . (int) $playerId
        );
        return $count;
    }

    /**
     * Change a player's remaining colored building blocks by $delta (positive to
     * gain, negative to spend on the map), floored at 0.
     *
     * @param int $playerId
     * @param int $delta the change (e.g. +1 to gain, -1 to place a block)
     * @return int the count actually stored
     */
    public function addBuildingBlocks(int $playerId, int $delta): int
    {
        return $this->setBuildingBlocks($playerId, $this->getBuildingBlocks($playerId) + $delta);
    }

    /**
     * Read a player's Legionnaire tokens still in supply (uncapped; 2 at setup
     * in a 2-player game, placed on the Forum after each Patrician and recalled
     * in Cleanup each round, so the count returns to 2 at the start of every
     * round). 0 in every non-2-player variant.
     *
     * @param int $playerId
     * @return int
     */
    public function getLegionnaires(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'legionnaires');
    }

    /**
     * Set a player's Legionnaire tokens still in supply. Like coins and building
     * blocks the count is not capped, but a negative value is floored at 0 (you
     * cannot hold fewer than zero Legionnaires).
     *
     * @param int $playerId
     * @param int $value the requested count (may be negative; it is floored at 0)
     * @return int the count actually stored
     */
    public function setLegionnaires(int $playerId, int $value): int
    {
        $count = max(0, $value);
        static::DbQuery(
            "UPDATE `player` SET `player_legionnaires` = " . (int) $count .
            " WHERE `player_id` = " . (int) $playerId
        );
        return $count;
    }

    /**
     * Change a player's Legionnaire tokens still in supply by $delta (positive to
     * gain/refresh, negative to place on the Forum), floored at 0.
     *
     * @param int $playerId
     * @param int $delta the change (e.g. +2 to refresh in Cleanup, -1 to place one)
     * @return int the count actually stored
     */
    public function addLegionnaires(int $playerId, int $delta): int
    {
        return $this->setLegionnaires($playerId, $this->getLegionnaires($playerId) + $delta);
    }

    /**
     * Read a player's Patrician tokens still in supply (uncapped; 3 at setup,
     * placed on the Forum one per turn and recalled in Cleanup each round, so the
     * count returns to 3 at the start of every round).
     *
     * @param int $playerId
     * @return int
     */
    public function getPatricians(int $playerId): int
    {
        return (int) $this->getPlayerResource($playerId, 'patricians');
    }

    /**
     * Set a player's Patrician tokens still in supply. Like coins and building
     * blocks the count is not capped, but a negative value is floored at 0 (you
     * cannot hold fewer than zero Patricians).
     *
     * @param int $playerId
     * @param int $value the requested count (may be negative; it is floored at 0)
     * @return int the count actually stored
     */
    public function setPatricians(int $playerId, int $value): int
    {
        $count = max(0, $value);
        static::DbQuery(
            "UPDATE `player` SET `player_patricians` = " . (int) $count .
            " WHERE `player_id` = " . (int) $playerId
        );
        return $count;
    }

    /**
     * Change a player's Patrician tokens still in supply by $delta (positive to
     * gain/refresh, negative to place one on the Forum), floored at 0.
     *
     * @param int $playerId
     * @param int $delta the change (e.g. +3 to refresh in Cleanup, -1 to place one)
     * @return int the count actually stored
     */
    public function addPatricians(int $playerId, int $delta): int
    {
        return $this->setPatricians($playerId, $this->getPatricians($playerId) + $delta);
    }

    // -------------------------------------------------------------------------
    // Player board: the 3x3 Estate tile grid (the Production Area).
    //
    // Geometry and labels come from PlayerBoard (single source of truth); these
    // methods record which tile occupies which cell (estate_tile table) and read
    // the grid for the front end. A cell holds at most one tile.
    // -------------------------------------------------------------------------

    /**
     * The player ids in the game, ascending (from the player table).
     *
     * @return int[]
     */
    public function playerIds(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `player_id` AS `id` FROM `player` ORDER BY `player_id`"
        );
        $ids = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                // getCollectionFromDb may return a list of rows, rows keyed by
                // the first column, or a single row; accept all three.
                $ids[] = (int) (is_array($row) ? ($row['id'] ?? $row) : $row);
            }
        }
        return $ids;
    }

    /**
     * Whether a player's Estate grid cell is occupied (has a tile).
     *
     * @param int $playerId
     * @param int $col grid column 0-2
     * @param int $row grid row 0-2
     * @return bool
     */
    public function isEstateCellOccupied(int $playerId, int $col, int $row): bool
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `id` FROM `estate_tile` " .
            "WHERE `player_id` = " . (int) $playerId .
            " AND `grid_x` = " . (int) $col .
            " AND `grid_y` = " . (int) $row .
            " LIMIT 1"
        );
        return $this->firstRow($rows) !== null;
    }

    /**
     * Place an Estate tile in a grid cell (the Production Area).
     *
     * @param int    $playerId the owner
     * @param int    $col      grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)
     * @param int    $row      grid row 0-2 (0 = coin, 1 = wine, 2 = horse)
     * @param string $tileId   DOM id of the tile, e.g. 'estate-basic-1'
     * @param string $tileName human readable name (optional, defaults to '')
     * @param int    $facing   PlayerBoard::FACING_UP (default) or FACING_DOWN
     * @return array{col: int, row: int, tile_id_str: string, tile_name: string, facing: int}
     * @throws \RuntimeException if the cell is out of range or already occupied
     */
    public function placeEstateTile(
        int $playerId,
        int $col,
        int $row,
        string $tileId,
        string $tileName = '',
        int $facing = PlayerBoard::FACING_UP
    ): array {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        if ($this->isEstateCellOccupied($playerId, $col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell (%d, %d) is already occupied', $col, $row));
        }
        // Normalise the facing to a valid value (any non-DOWN value is face-up).
        $facing = $facing === PlayerBoard::FACING_DOWN
            ? PlayerBoard::FACING_DOWN
            : PlayerBoard::FACING_UP;

        static::DbQuery(
            sprintf(
                "INSERT INTO `estate_tile` (`player_id`, `grid_x`, `grid_y`, `tile_id_str`, `tile_name`, `facing`) " .
                "VALUES (%d, %d, %d, '%s', '%s', %d)",
                (int) $playerId,
                (int) $col,
                (int) $row,
                addslashes($tileId),
                addslashes($tileName),
                $facing
            )
        );

        return [
            'col'         => $col,
            'row'         => $row,
            'tile_id_str' => $tileId,
            'tile_name'   => $tileName,
            'facing'      => $facing,
        ];
    }

    /**
     * Remove the Estate tile from a grid cell (the tile is discarded).
     *
     * @param int $playerId
     * @param int $col grid column 0-2
     * @param int $row grid row 0-2
     * @return void
     * @throws \RuntimeException if the cell is out of range or empty
     */
    public function removeEstateTile(int $playerId, int $col, int $row): void
    {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        if (!$this->isEstateCellOccupied($playerId, $col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell (%d, %d) is empty', $col, $row));
        }
        static::DbQuery(
            "DELETE FROM `estate_tile` " .
            "WHERE `player_id` = " . (int) $playerId .
            " AND `grid_x` = " . (int) $col .
            " AND `grid_y` = " . (int) $row
        );
    }

    /**
     * Replace the Estate tile in a grid cell (the old tile is discarded and the
     * new one placed), as the Upgrade action allows. The cell need not be empty.
     *
     * @param int    $playerId
     * @param int    $col grid column 0-2
     * @param int    $row grid row 0-2
     * @param string $tileId   DOM id of the new tile
     * @param string $tileName human readable name (optional)
     * @param int    $facing   PlayerBoard::FACING_UP (default) or FACING_DOWN
     * @return array{col: int, row: int, tile_id_str: string, tile_name: string, facing: int}
     * @throws \RuntimeException if the cell is out of range
     */
    public function replaceEstateTile(
        int $playerId,
        int $col,
        int $row,
        string $tileId,
        string $tileName = '',
        int $facing = PlayerBoard::FACING_UP
    ): array {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        // Remove any existing tile in the cell first, then place the new one.
        static::DbQuery(
            "DELETE FROM `estate_tile` " .
            "WHERE `player_id` = " . (int) $playerId .
            " AND `grid_x` = " . (int) $col .
            " AND `grid_y` = " . (int) $row
        );
        return $this->placeEstateTile($playerId, $col, $row, $tileId, $tileName, $facing);
    }

    /**
     * The Production Area cell keys (PlayerBoard::cellKey) that hold an Artisan
     * for a player, read from the `estate_artisan` table (the source of truth for
     * the occupancy rule and the "+1 extra" bonus — see
     * countEstateArtisansInLine / isEstateArtisanCellOccupied). Returned as an
     * associative array keyed by cellKey so a caller tests an occupancy with
     * `isset($keys[PlayerBoard::cellKey($col, $row)])`. A player with no placed
     * Artisans gets an empty array.
     *
     * @param int $playerId
     * @return array<int, true> cellKey => true for each cell holding an Artisan
     */
    private function artisanCellKeys(int $playerId): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `grid_x`, `grid_y` FROM `estate_artisan` " .
            "WHERE `player_id` = " . (int) $playerId
        );
        $keys = [];
        foreach ($rows as $row) {
            $keys[PlayerBoard::cellKey((int) $row['grid_x'], (int) $row['grid_y'])] = true;
        }
        return $keys;
    }

    /**
     * The 3x3 Estate grid for a player: the 9 cells (PlayerBoard::gridCells
     * order, row-major), each carrying its indices and resource labels, the
     * Estate Tile occupying it (null for an empty cell — the `occupied` flag) and
     * whether it holds a placed Artisan (the `artisan` flag, from the
     * `estate_artisan` table — the two layers are independent: an Artisan may sit
     * in a cell that holds no tile, and a tile may sit in a cell that holds no
     * Artisan). An OCCUPIED cell is also enriched with the tile's sprite fields
     * (broadType / kind / singleUse / bgPosX / bgPosY, from estateGridCellSprite —
     * the EstateTiles catalog, the single source of truth for a tile's art) so the
     * front end can draw the placed tile's FACE (its sprite cell + sheet) exactly
     * like the shared Upgrade Offer tiles. An unknown tile_id_str (e.g. a test
     * placeholder not in the catalog) yields a cell with just the base fields (the
     * sprite fields are optional; the front end then shows only the tile name).
     *
     * The tile SELECT that loads the cells is unchanged (only the returned array
     * is enriched with the `artisan` flag and the sprite fields), so the grid's
     * tile-SQL contract and its tests are untouched.
     *
     * @param int $playerId
     * @return array<int, array{
     *     col: int, row: int, colLabel: string, rowLabel: string, label: string,
     *     tile_id_str: string|null, tile_name: string|null,
     *     facing: int, occupied: bool, artisan: bool,
     *     broadType?: string, kind?: string, singleUse?: bool,
     *     bgPosX?: float, bgPosY?: float}>
     */
    public function getEstateGrid(int $playerId): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT `grid_x`, `grid_y`, `tile_id_str`, `tile_name`, `facing` " .
            "FROM `estate_tile` WHERE `player_id` = " . (int) $playerId .
            " ORDER BY `grid_y`, `grid_x`"
        );

        // Index the occupied cells by key for O(1) lookup against the grid.
        $byKey = [];
        foreach ($rows as $row) {
            $key = PlayerBoard::cellKey((int) $row['grid_x'], (int) $row['grid_y']);
            $byKey[$key] = [
                'tile_id_str' => (string) $row['tile_id_str'],
                'tile_name'   => (string) ($row['tile_name'] ?? ''),
                'facing'      => (int) ($row['facing'] ?? PlayerBoard::FACING_UP),
            ];
        }

        // The cells that hold a placed Artisan (a layer independent of the tiles).
        $artisanKeys = $this->artisanCellKeys($playerId);

        $grid = [];
        foreach (PlayerBoard::gridCells() as $cell) {
            $key = PlayerBoard::cellKey($cell['col'], $cell['row']);
            $tile = $byKey[$key] ?? null;
            $gridCell = [
                'col'         => $cell['col'],
                'row'         => $cell['row'],
                'colLabel'    => $cell['colLabel'],
                'rowLabel'    => $cell['rowLabel'],
                'label'       => $cell['label'],
                'tile_id_str' => $tile['tile_id_str'] ?? null,
                'tile_name'   => $tile['tile_name'] ?? null,
                'facing'      => $tile['facing'] ?? PlayerBoard::FACING_UP,
                'occupied'    => $tile !== null,
                // Whether the cell holds a placed Artisan (the Production Area
                // layer; independent of `occupied`, the tile layer).
                'artisan'     => isset($artisanKeys[$key]),
            ];
            // An occupied cell carries the tile's sprite (the front end draws the
            // placed tile's face from it); skipped for an unknown id.
            if ($tile !== null) {
                $sprite = $this->estateGridCellSprite((string) $tile['tile_id_str']);
                if ($sprite !== null) {
                    $gridCell += $sprite;
                }
            }
            $grid[] = $gridCell;
        }
        return $grid;
    }

    /**
     * The sprite fields for an occupied Estate grid cell, looked up from the
     * EstateTiles catalog (the single source of truth for a tile's art): the
     * broad type (which sprite sheet), the kind / single-use flag (for styling)
     * and the sprite cell's CSS background-position (bgPosX/bgPosY, from
     * EstateTiles::spritePosition). This is the pure-data half the front end
     * (Game.js renderEstateGrid) renders verbatim, so a placed tile's face always
     * matches the offer tiles.
     *
     * Returns null for an unknown tile_id_str (a placeholder not in the catalog,
     * e.g. a test's fake id) — the caller then sends only the cell's base fields
     * (the sprite fields are optional), and the front end shows just the name.
     *
     * @param string $tileIdStr the cell's tile_id_str
     * @return array{broadType: string, kind: string, singleUse: bool, bgPosX: float, bgPosY: float}|null
     */
    private function estateGridCellSprite(string $tileIdStr): ?array
    {
        $def = EstateTiles::byId($tileIdStr);
        if ($def === null) {
            return null;
        }
        $pos = EstateTiles::spritePosition(
            (int) $def['spriteCol'],
            (int) $def['spriteRow'],
            (string) $def['sprite']
        );
        return [
            'broadType' => (string) $def['broadType'],
            'kind'      => (string) $def['kind'],
            'singleUse' => (bool) $def['singleUse'],
            'bgPosX'    => (float) $pos['x'],
            'bgPosY'    => (float) $pos['y'],
        ];
    }

    /**
     * Every player's 3x3 Estate grid, keyed by player id (for getAllDatas). A
     * player with no tiles still gets a full 9-cell grid (every cell empty), so
     * the front end always renders a complete board. Each grid has the
     * getEstateGrid shape (an occupied cell is enriched with the tile's sprite
     * fields — broadType / kind / singleUse / bgPosX / bgPosY — from the
     * EstateTiles catalog, so the front end draws the placed tile's face; every
     * cell also carries the `artisan` flag for the independent Artisan layer).
     *
     * @return array<int, array> player_id => grid (getEstateGrid shape)
     */
    public function getEstateGridState(): array
    {
        // One query for all tiles, grouped by player, then expanded into a full
        // 9-cell grid per player (empty cells included).
        $rows = $this->getCollectionFromDb(
            "SELECT `player_id`, `grid_x`, `grid_y`, `tile_id_str`, `tile_name`, `facing` " .
            "FROM `estate_tile` ORDER BY `player_id`, `grid_y`, `grid_x`"
        );
        $byPlayer = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int) $row['player_id'];
                $key = PlayerBoard::cellKey((int) $row['grid_x'], (int) $row['grid_y']);
                $byPlayer[$pid][$key] = [
                    'tile_id_str' => (string) $row['tile_id_str'],
                    'tile_name'   => (string) ($row['tile_name'] ?? ''),
                    'facing'      => (int) ($row['facing'] ?? PlayerBoard::FACING_UP),
                ];
            }
        }

        // One query for all placed Artisans, grouped by player (the independent
        // Artisan layer; a cell may hold an Artisan with or without a tile).
        $artisanByPlayer = [];
        $artisanRows = $this->getCollectionFromDb(
            "SELECT `player_id`, `grid_x`, `grid_y` FROM `estate_artisan` " .
            "ORDER BY `player_id`"
        );
        if (is_array($artisanRows)) {
            foreach ($artisanRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = (int) $row['player_id'];
                $artisanByPlayer[$pid][PlayerBoard::cellKey((int) $row['grid_x'], (int) $row['grid_y'])] = true;
            }
        }

        $cells = PlayerBoard::gridCells();
        $state = [];
        foreach ($this->playerIds() as $pid) {
            $tiles = $byPlayer[$pid] ?? [];
            $artisanKeys = $artisanByPlayer[$pid] ?? [];
            $grid = [];
            foreach ($cells as $cell) {
                $key = PlayerBoard::cellKey($cell['col'], $cell['row']);
                $tile = $tiles[$key] ?? null;
                $gridCell = [
                    'col'         => $cell['col'],
                    'row'         => $cell['row'],
                    'colLabel'    => $cell['colLabel'],
                    'rowLabel'    => $cell['rowLabel'],
                    'label'       => $cell['label'],
                    'tile_id_str' => $tile['tile_id_str'] ?? null,
                    'tile_name'   => $tile['tile_name'] ?? null,
                    'facing'      => $tile['facing'] ?? PlayerBoard::FACING_UP,
                    'occupied'    => $tile !== null,
                    // Whether the cell holds a placed Artisan (the Production Area
                    // layer; independent of `occupied`, the tile layer).
                    'artisan'     => isset($artisanKeys[$key]),
                ];
                // An occupied cell carries the tile's sprite (the front end draws
                // the placed tile's face from it); skipped for an unknown id.
                if ($tile !== null) {
                    $sprite = $this->estateGridCellSprite((string) $tile['tile_id_str']);
                    if ($sprite !== null) {
                        $gridCell += $sprite;
                    }
                }
                $grid[] = $gridCell;
            }
            $state[$pid] = $grid;
        }
        return $state;
    }

    // -------------------------------------------------------------------------
    // The Production Area Artisans (rulebook p.13, the Produce action's
    // "place an Artisan" sub-action).
    //
    // The 3x3 Production Area grid (PlayerBoard) holds Estate Tiles (estate_tile)
    // and Artisans (this section, estate_artisan) — two independent layers: an
    // Artisan may sit in a cell that holds NO tile, and a tile may sit in a cell
    // that holds no Artisan. The `estate_artisan` table records which cells hold
    // an Artisan (the source of truth for the occupancy rule and the "+1 extra"
    // bonus); `player_artisans` (the Available Artisan Area) is a separate count.
    // -------------------------------------------------------------------------

    /**
     * The Estate Tile occupying a player's grid cell, or null if the cell is
     * empty. Returns the tile's DOM id and its facing (PlayerBoard::FACING_UP /
     * FACING_DOWN) so the caller can tell an ACTIVE (face-up) tile — whose reward
     * is collectable (see collectProduceArtisanRewards) — from a face-down
     * single-use tile that has already been used.
     *
     * @param int $playerId
     * @param int $col grid column 0-2
     * @param int $row grid row 0-2
     * @return array{tile_id_str: string, facing: int}|null the tile, or null
     *   if the cell is empty
     * @throws \RuntimeException if the cell is out of range
     */
    public function getEstateTile(int $playerId, int $col, int $row): ?array
    {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT `tile_id_str`, `facing` FROM `estate_tile` " .
                "WHERE `player_id` = " . (int) $playerId .
                " AND `grid_x` = " . (int) $col .
                " AND `grid_y` = " . (int) $row .
                " LIMIT 1"
            )
        );
        if ($row === null) {
            return null;
        }
        return [
            'tile_id_str' => (string) $row['tile_id_str'],
            'facing'      => (int) ($row['facing'] ?? PlayerBoard::FACING_UP),
        ];
    }

    /**
     * Whether a player's grid cell already holds an Artisan (rulebook p.13:
     * "the Artisan may be placed on a space not already occupied by another
     * Artisan"). Reads the `estate_artisan` table (the source of truth for the
     * occupancy rule).
     *
     * @param int $playerId
     * @param int $col grid column 0-2
     * @param int $row grid row 0-2
     * @return bool true if an Artisan already sits in the cell
     * @throws \RuntimeException if the cell is out of range
     */
    public function isEstateArtisanCellOccupied(int $playerId, int $col, int $row): bool
    {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        $rows = $this->getCollectionFromDb(
            "SELECT `id` FROM `estate_artisan` " .
            "WHERE `player_id` = " . (int) $playerId .
            " AND `grid_x` = " . (int) $col .
            " AND `grid_y` = " . (int) $row .
            " LIMIT 1"
        );
        return $this->firstRow($rows) !== null;
    }

    /**
     * Record that a player has placed an Artisan in a grid cell (the Production
     * Area). The cell must be in range and not already hold an Artisan (the
     * occupancy rule — the UNIQUE key on player+cell backstops it). The caller
     * (ProduceAction::actPlaceArtisan) validates the rest (the power budget, an
     * available Artisan, and the Tamer precondition for an Animal tile).
     *
     * @param int $playerId
     * @param int $col grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)
     * @param int $row grid row 0-2 (0 = coin, 1 = wine, 2 = horse)
     * @return array{player_id: int, grid_x: int, grid_y: int} the placed Artisan
     * @throws \RuntimeException if the cell is out of range or already holds an
     *   Artisan
     */
    public function placeEstateArtisan(int $playerId, int $col, int $row): array
    {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        if ($this->isEstateArtisanCellOccupied($playerId, $col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell (%d, %d) already holds an Artisan', $col, $row));
        }
        static::DbQuery(
            sprintf(
                "INSERT INTO `estate_artisan` (`player_id`, `grid_x`, `grid_y`) " .
                "VALUES (%d, %d, %d)",
                (int) $playerId,
                (int) $col,
                (int) $row
            )
        );
        return [
            'player_id' => $playerId,
            'grid_x'    => $col,
            'grid_y'    => $row,
        ];
    }

    /**
     * The number of Artisans a player already has in the same ROW or COLUMN as a
     * cell (rulebook p.13: "collect 1 extra Good from the row and column ... for
     * every other Artisan already present in that row or column"). The count is
     * taken over the `estate_artisan` table and EXCLUDES the Artisan being placed
     * (the caller reads it BEFORE placing, so the just-placed Artisan is not yet
     * recorded — see ProduceAction::actPlaceArtisan). An Artisan in the same row
     * (grid_y = $row) or the same column (grid_x = $col) counts; the two sets are
     * disjoint (no cell is both the same row and the same column as the target —
     * that would be the target cell itself, which is empty), so there is no double
     * counting.
     *
     * @param int $playerId
     * @param int $col the target grid column 0-2
     * @param int $row the target grid row 0-2
     * @return int the number of other Artisans in that row or column (>= 0)
     * @throws \RuntimeException if the cell is out of range
     */
    public function countEstateArtisansInLine(int $playerId, int $col, int $row): int
    {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT COUNT(*) AS n FROM `estate_artisan` " .
                "WHERE `player_id` = " . (int) $playerId .
                " AND (`grid_x` = " . (int) $col . " OR `grid_y` = " . (int) $row . ")"
            )
        );
        return $row === null ? 0 : (int) ($row['n'] ?? 0);
    }

    /**
     * Collect the Produce placement's row + column rewards (rulebook p.13:
     * "immediately collect the Goods shown in the row and column where the Artisan
     * was placed" plus "1 extra Good from the row and column ... for every other
     * Artisan already present in that row or column"). The cell's column (the
     * PlayerBoard::ESTATE_COLUMNS label, always a Good — stone/wood/wheat) and row
     * (PlayerBoard::ESTATE_ROWS, a Good — wine/horse — or a Coin for the coin row)
     * each yield 1 of their resource, plus 1 extra of each for every OTHER Artisan
     * already in that row or column: the multiplier is (1 + $otherArtisans), where
     * $otherArtisans is countEstateArtisansInLine read BEFORE the new Artisan is
     * placed (so the new one is not counted). Goods are clamped to 0..GOOD_MAX by
     * addGood (excess wasted, p.3); the coin row is uncapped (addCoins).
     *
     * This is the column/row half of the reward; the Estate-Tile reward (if the
     * cell holds an active tile) is a separate concern — see
     * estateTilePlacementReward / collectProduceArtisanRewards.
     *
     * @param int $playerId the placing player
     * @param int $col      the grid column 0-2
     * @param int $row      the grid row 0-2
     * @param int $otherArtisans the count of OTHER Artisans already in the row or
     *   column (countEstateArtisansInLine, read before placing); floored at 0
     * @return array{colReward: array, rowReward: array, multiplier: int} the two
     *   rewards applied (each `type` is 'good' or 'coin', `name` the resource,
     *   `amount` the count collected, 1 + $otherArtisans) and the multiplier
     */
    public function applyProduceRowColumnRewards(int $playerId, int $col, int $row, int $otherArtisans): array
    {
        $multiplier = 1 + max(0, (int) $otherArtisans);

        // The column is always a Good (stone/wood/wheat).
        $colLabel = PlayerBoard::columnLabel($col);
        $this->addGood($playerId, $colLabel, $multiplier);
        $colReward = ['type' => 'good', 'name' => $colLabel, 'amount' => $multiplier];

        // The row is a Good (wine/horse) or a Coin (the coin row).
        $rowLabel = PlayerBoard::rowLabel($row);
        if ($rowLabel === 'coin') {
            $this->addCoins($playerId, $multiplier);
            $rowReward = ['type' => 'coin', 'name' => 'coin', 'amount' => $multiplier];
        } else {
            $this->addGood($playerId, $rowLabel, $multiplier);
            $rowReward = ['type' => 'good', 'name' => $rowLabel, 'amount' => $multiplier];
        }

        return [
            'colReward'  => $colReward,
            'rowReward'  => $rowReward,
            'multiplier' => $multiplier,
        ];
    }

    /**
     * Classify the reward of an Estate Tile when an Artisan is placed on it
     * (rulebook p.13: "if you placed your Artisan on an Estate Tile, you may also
     * collect the reward shown on that tile"). The result is a discriminated union
     * on `type`:
     *   - 'resource' — a collectable resource the caller applies immediately
     *     (a `reward` of `type` 'good'/'coin'/'influence', `name`, `amount`). The
     *     PRODUCTION tiles yield their Good/Influence; the 4-Coin INCOME tile
     *     yields 4 Coins.
     *   - 'action'   — NOT a collectable resource: the tile grants a choice the
     *     player makes, so it is returned PENDING (a `reward` describing the
     *     choice) for the caller to flag, not applied here. These are the
     *     goods-of-choice INCOME tile (3 Goods of your choice), the CONVERSION
     *     tiles (a cost -> a gain, optional), and the four single-use ACTION-like
     *     tiles (build/recruit/hippodrome/sail — the "ability to perform an
     *     additional action" caveat of rulebook p.13; EstateTiles::ACTION_LIKE_
     *     KINDS / mimicsAction).
     *   - 'none'     — no collectable reward: the ANIMAL tiles (the 5 basics + the
     *     Lion) score at end game only; placing an Artisan on one (legal only with
     *     a Tamer in play — checked separately) collects nothing.
     *
     * An unknown tile id yields `type` 'none' (defensive; the caller only passes
     * ids that exist on the grid).
     *
     * @param string $tileIdStr the tile's DOM id (an active, face-up tile)
     * @return array{kind: string, type: 'resource'|'action'|'none', reward?: array}
     */
    public function estateTilePlacementReward(string $tileIdStr): array
    {
        $tile = EstateTiles::byId($tileIdStr);
        if ($tile === null) {
            return ['kind' => 'unknown', 'type' => 'none'];
        }
        $kind = (string) $tile['kind'];
        $effect = $tile['effect'];

        // Production: collect the depicted Good or Influence, each placement.
        if ($kind === EstateTiles::KIND_PRODUCTION) {
            $isInfluence = (string) ($effect['resource'] ?? 'good') === 'influence';
            return [
                'kind' => $kind,
                'type' => 'resource',
                'reward' => [
                    'type'   => $isInfluence ? 'influence' : 'good',
                    'name'   => $isInfluence ? 'influence' : (string) $effect['good'],
                    'amount' => (int) $effect['amount'],
                ],
            ];
        }

        // Income: the 4-Coin tile yields Coins (a resource); the 3-Goods-of-choice
        // tile needs a player choice (pending).
        if ($kind === EstateTiles::KIND_INCOME) {
            $isCoin = (string) ($effect['resource'] ?? 'good') === 'coin';
            if ($isCoin) {
                return [
                    'kind'   => $kind,
                    'type'   => 'resource',
                    'reward' => ['type' => 'coin', 'name' => 'coin', 'amount' => (int) $effect['amount']],
                ];
            }
            return [
                'kind'   => $kind,
                'type'   => 'action',
                'reward' => ['type' => 'good_choice', 'amount' => (int) $effect['amount']],
            ];
        }

        // Conversion: the player MAY perform the depicted conversion (a cost -> a
        // gain), once per placement — a choice (the cost must be paid), so pending.
        if ($kind === EstateTiles::KIND_CONVERSION) {
            return [
                'kind'   => $kind,
                'type'   => 'action',
                'reward' => [
                    'type' => 'conversion',
                    'cost' => $effect['cost'] ?? [],
                    'gain' => $effect['gain'] ?? null,
                ],
            ];
        }

        // The four single-use action tiles (build/recruit/hippodrome/sail): the
        // reward is the "ability to perform an additional action" (rulebook p.13
        // caveat — EstateTiles::ACTION_LIKE_KINDS), a choice the player makes, so
        // pending (the full action resolution is a later step).
        if (in_array($kind, EstateTiles::ACTION_LIKE_KINDS, true)) {
            return [
                'kind'   => $kind,
                'type'   => 'action',
                'reward' => ['type' => 'action', 'action' => $kind],
            ];
        }

        // Animal tiles (the 5 basics + the Lion): end-game scoring only — placing
        // an Artisan on one (legal only with a Tamer in play, checked separately)
        // collects nothing.
        return ['kind' => $kind, 'type' => 'none'];
    }

    /**
     * Collect the full reward of placing an Artisan in a grid cell (rulebook p.13):
     * the column + row rewards (base + the "+1 extra" per other Artisan — see
     * applyProduceRowColumnRewards) applied immediately, plus the active Estate
     * Tile's reward (if the cell holds a face-up tile): a resource reward is
     * applied here, an action/choice reward is returned PENDING (not applied — the
     * player makes the choice, a later step), and an animal tile yields nothing.
     *
     * The $otherArtisans count is read by the caller BEFORE placing the new
     * Artisan (countEstateArtisansInLine), so the just-placed Artisan is not
     * counted in the "+1 extra" bonus. The tile reward
     * is read from the cell's current tile (an Artisan and a tile are independent
     * layers, so reading the tile before or after placing the Artisan is
     * equivalent).
     *
     * @param int $playerId the placing player
     * @param int $col      the grid column 0-2
     * @param int $row      the grid row 0-2
     * @param int $otherArtisans the count of OTHER Artisans already in the row or
     *   column (countEstateArtisansInLine, read before placing); floored at 0
     * @return array{
     *   col: int, row: int, multiplier: int, otherArtisans: int,
     *   colReward: array, rowReward: array,
     *   tile: array{tile_id_str: string, kind: string, type: string, reward: array}|null
     * } the rewards applied (colReward/rowReward; tile for the tile's reward,
     *   null when the cell holds no active tile or the tile yields no reward),
     *   with the tile's `type` distinguishing a resource (applied) from an action
     *   (pending — see estateTilePlacementReward)
     * @throws \RuntimeException if the cell is out of range
     */
    public function collectProduceArtisanRewards(int $playerId, int $col, int $row, int $otherArtisans): array
    {
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }

        // 1. The column + row rewards (base + "+1 extra" per other Artisan), applied.
        $rc = $this->applyProduceRowColumnRewards($playerId, $col, $row, $otherArtisans);

        // 2. The active Estate Tile's reward (if the cell holds a face-up tile).
        //    A face-down (used single-use) tile is not active: no reward.
        $tileReward = null;
        $cell = $this->getEstateTile($playerId, $col, $row);
        if ($cell !== null && (int) $cell['facing'] === PlayerBoard::FACING_UP) {
            $classified = $this->estateTilePlacementReward((string) $cell['tile_id_str']);
            if ($classified['type'] === 'resource') {
                // Apply the resource reward (a Good / Coin / Influence).
                $this->applyTileResourceReward($playerId, (array) $classified['reward']);
            }
            $tileReward = [
                'tile_id_str' => (string) $cell['tile_id_str'],
                'kind'        => (string) $classified['kind'],
                'type'        => (string) $classified['type'],
                'reward'      => $classified['reward'] ?? null,
            ];
        }

        return [
            'col'           => $col,
            'row'           => $row,
            'multiplier'    => $rc['multiplier'],
            'otherArtisans' => max(0, (int) $otherArtisans),
            'colReward'     => $rc['colReward'],
            'rowReward'     => $rc['rowReward'],
            'tile'          => $tileReward,
        ];
    }

    /**
     * Apply an estate-tile RESOURCE reward (the `reward` half of
     * estateTilePlacementReward when its `type` is 'resource'): a Good (addGood,
     * clamped to 0..GOOD_MAX), a Coin (addCoins, uncapped) or Influence
     * (addInfluence, with the over-8-to-coins rule). The action/choice rewards
     * (estateTilePlacementReward `type` 'action') are NOT applied here — they are
     * returned pending for the player to resolve.
     *
     * @param int    $playerId
     * @param array  $reward the reward (`type` 'good'/'coin'/'influence', `name`,
     *   `amount`)
     * @return void
     */
    private function applyTileResourceReward(int $playerId, array $reward): void
    {
        $type = (string) ($reward['type'] ?? 'good');
        $amount = (int) ($reward['amount'] ?? 0);
        if ($amount <= 0) {
            return;
        }
        if ($type === 'coin') {
            $this->addCoins($playerId, $amount);
        } elseif ($type === 'influence') {
            $this->addInfluence($playerId, $amount);
        } else {
            // A Good (addGood clamps to 0..GOOD_MAX, excess wasted, p.3).
            $this->addGood($playerId, (string) ($reward['name'] ?? 'wheat'), $amount);
        }
    }

    /**
     * Get the Estate Tiles Offer + supply state for the front end: all 30 estate
     * tiles (the 5 face-up offer tiles and the 25 face-down supply tiles, split
     * into the 19 Basic and 6 Special stacks) projected from the persisted
     * estate_tile_supply table (seeded by setupEstateTiles, rulebook setup step
     * 7). Each entry carries the tile identity (id / name / broadType / kind /
     * singleUse), its facing (0 face-up / 1 face-down), its location (offer /
     * stack) and location_arg (the offer slot 0-3 for a basic offer tile, 0 for
     * the special offer tile, 0 in a stack), its order within the shuffled pile
     * (supplyPosition, 0 = top) and the sprite cell (bgPosX/bgPosY, from
     * img/basic-estate-tiles.png or img/special-estate-tiles.png).
     *
     * This is a SEPARATE concern from the per-player `estate_tile` Production Area
     * grid (getEstateGridState); this is the shared Upgrade Offer on the main
     * board. The front end (Game.js setupEstateTilesOffer) renders the 5 offer
     * tiles face up (from the sprite) in the fixed offer slots and the 25 supply
     * tiles as 2 face-down stacks (19 basic + 6 special) with a count badge each.
     *
     * Ordered by location then broad type then supply position so the front end
     * can group the offer and the two stacks stably. The sprite cell comes from
     * the persisted supply (estate_tile_supply, seeded by setupEstateTiles from
     * EstateTiles), so the DOM always matches the backend representation
     * (mirroring getFollowerDeckState / getForumAreaState).
     *
     * @return array<int, array{
     *     id: string, name: string, broadType: string, kind: string, singleUse: bool,
     *     facing: int, location: string, locationArg: int,
     *     supplyPosition: int, bgPosX: float, bgPosY: float}>
     */
    public function getEstateTileOfferState(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT tile_id_str, tile_name, broad_type, kind, single_use, facing, location, " .
            "location_arg, supply_position, bg_pos_x, bg_pos_y " .
            "FROM estate_tile_supply ORDER BY location, broad_type, supply_position"
        );

        // Coerce numerics to real types (the DB returns strings) so the JSON sent
        // to the front end carries real numbers/booleans, matching EstateTiles.
        $state = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $state[] = [
                    'id'             => (string) $row['tile_id_str'],
                    'name'           => (string) ($row['tile_name'] ?? ''),
                    'broadType'      => (string) $row['broad_type'],
                    'kind'           => (string) $row['kind'],
                    'singleUse'      => (int) $row['single_use'] === 1,
                    'facing'         => (int) $row['facing'],
                    'location'       => (string) $row['location'],
                    'locationArg'    => (int) $row['location_arg'],
                    'supplyPosition' => (int) $row['supply_position'],
                    'bgPosX'         => (float) $row['bg_pos_x'],
                    'bgPosY'         => (float) $row['bg_pos_y'],
                ];
            }
        }

        return $state;
    }

    // -------------------------------------------------------------------------
    // The Upgrade Offer take + refill (rulebook p.8 step 3).
    //
    // The Upgrade action takes one offer tile into a player's Production Area and,
    // at the end of the turn, the Basic offer slides left and a new Basic tile is
    // drawn from the top of the Basic stack (a Special tile is not replaced until
    // the Cleanup Phase). These helpers own that: the take (offer -> grid,
    // discarding a replaced tile), and the per-broad-type slide+refill. The cost
    // of a take (free / 1 Coin / 1 Wine by slot) comes from
    // EstateTiles::offerCost (the single source of truth); the caller
    // (UpgradeAction::actTakeEstateTile) validates and pays it.
    // -------------------------------------------------------------------------

    /**
     * The offer row for an estate tile currently in the Upgrade Offer (location =
     * 'offer'), or null if the tile is not in the offer (it is in a supply stack,
     * already on a board, or unknown). Returns the broad type, the offer slot
     * (location_arg, 0-3 for a Basic tile / 0 for the Special) and the tile name,
     * so the caller can compute the take cost (EstateTiles::offerCost) and
     * validate the tile is a legal take.
     *
     * @param string $tileIdStr the tile's DOM id (tile_id_str)
     * @return array{broadType: string, slot: int, name: string}|null
     */
    public function getEstateOfferTile(string $tileIdStr): ?array
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT broad_type, location_arg, tile_name FROM estate_tile_supply " .
                "WHERE tile_id_str = '" . addslashes($tileIdStr) . "' AND location = 'offer' LIMIT 1"
            )
        );
        if ($row === null) {
            return null;
        }
        return [
            'broadType' => (string) $row['broad_type'],
            'slot'      => (int) $row['location_arg'],
            'name'      => (string) ($row['tile_name'] ?? ''),
        ];
    }

    /**
     * Remove an estate tile from the shared Upgrade Offer / supply
     * (estate_tile_supply) after it has been taken into a player's Production
     * Area (the Upgrade action, rulebook p.8 step 3). The tile now belongs to the
     * player and lives in the estate_tile grid; its supply row is deleted so the
     * offer and stack counts (and the front end's estateTileOffer) stay correct.
     * The per-turn Basic refill (NextPlayer) or the Cleanup Phase (Special) later
     * slides the offer and draws a replacement from the matching stack.
     *
     * @param string $tileIdStr the tile's DOM id (a tile in the offer)
     * @return void
     */
    public function removeEstateTileFromOffer(string $tileIdStr): void
    {
        static::DbQuery(
            "DELETE FROM estate_tile_supply WHERE tile_id_str = '" . addslashes($tileIdStr) . "'"
        );
    }

    /**
     * Take an estate tile from the Upgrade Offer into a player's Production Area
     * (rulebook p.8 step 3): the tile leaves the shared offer (estate_tile_supply)
     * and is placed on the player's 3x3 grid (estate_tile), replacing — and thus
     * discarding from the game — any tile already in the target cell (a cell need
     * not be empty). The caller (UpgradeAction::actTakeEstateTile) validates the
     * tile is in the offer and pays its cost (EstateTiles::offerCost); this does
     * the move.
     *
     * @param int    $playerId  the player taking the tile
     * @param string $tileIdStr the tile's DOM id (a tile currently in the offer)
     * @param int    $col       grid column 0-2 (the target cell)
     * @param int    $row       grid row 0-2 (the target cell)
     * @return array{broadType: string, name: string, col: int, row: int, replaced: bool}
     *   the taken tile's broad type + name, the cell it was placed in, and whether
     *   it replaced (and discarded) a tile already there
     * @throws \RuntimeException if the tile is not in the offer, or the target
     *   cell is out of range
     */
    public function takeEstateTileFromOffer(int $playerId, string $tileIdStr, int $col, int $row): array
    {
        $offer = $this->getEstateOfferTile($tileIdStr);
        if ($offer === null) {
            throw new \RuntimeException(sprintf('Estate tile %s is not in the offer', $tileIdStr));
        }
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new \RuntimeException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }

        // Whether the target cell already holds a tile (which is discarded from
        // the game when the new tile replaces it).
        $replaced = $this->isEstateCellOccupied($playerId, $col, $row);

        // The tile leaves the shared offer/supply (it is now owned by the player
        // and lives in the grid), then is placed on the grid — replaceEstateTile
        // discards (deletes) any tile in the cell before placing, so it is the
        // single call for both the "empty cell" and the "replace" cases.
        $this->removeEstateTileFromOffer($tileIdStr);
        $this->replaceEstateTile($playerId, $col, $row, $tileIdStr, $offer['name']);

        return [
            'broadType' => $offer['broadType'],
            'name'      => $offer['name'],
            'col'       => $col,
            'row'       => $row,
            'replaced'  => $replaced,
        ];
    }

    /**
     * Slide the Basic Upgrade Offer left to close the gap a taken Basic tile left,
     * then draw a new Basic tile from the top of the Basic supply stack into the
     * emptied slot(s) (rulebook p.8 step 3: "At the end of your turn, if you took
     * a Basic Tile, slide all the Basic Tiles in the offer to the left. Refill the
     * empty space with a new tile from the top of the stack."). The Basic offer has
     * OFFER_BASIC (4) slots; after a single take there is exactly one gap, so the
     * slide closes it and one stack tile is drawn. A no-op (returns false) when
     * the Basic offer is already full (no Basic tile was taken this turn); the
     * caller (NextPlayer) uses the return value to decide whether to re-render.
     *
     * @return bool true if the offer was gapped (a Basic tile was taken) and the
     *   refill ran, false if the offer was full (nothing to refill)
     */
    public function refillEstateBasicOffer(): bool
    {
        return $this->refillEstateOffer(EstateTiles::TYPE_BASIC, EstateTiles::OFFER_BASIC);
    }

    /**
     * Draw a new Special tile into the emptied Special offer slot from the top of
     * the Special supply stack (the Special half of the Cleanup Phase's Estate
     * offer refresh, rulebook p.15 step 7). The Special offer has OFFER_SPECIAL
     * (1) slot; after a take it is empty until the Cleanup Phase, so the Cleanup
     * Phase (not the per-turn NextPlayer, which must leave the Special untouched —
     * rulebook p.8) calls this. A no-op (returns false) when the Special offer is
     * already full.
     *
     * @return bool true if the offer was gapped (a Special tile was taken) and
     *   the refill ran, false if the offer was full (nothing to refill)
     */
    public function refillEstateSpecialOffer(): bool
    {
        return $this->refillEstateOffer(EstateTiles::TYPE_SPECIAL, EstateTiles::OFFER_SPECIAL);
    }

    /**
     * Slide the offer of one broad type left to close the gaps taken tiles left,
     * then draw from the top of that broad type's supply stack to fill the emptied
     * slots (the shared body of refillEstateBasicOffer / refillEstateSpecialOffer).
     * A no-op (returns false) when the offer is already full (nothing was taken);
     * a slot is left empty only when the matching stack has run out.
     *
     * @param string $broadType one of EstateTiles::TYPES
     * @param int    $offerSize how many slots the offer of this broad type holds
     *   (EstateTiles::OFFER_BASIC or EstateTiles::OFFER_SPECIAL)
     * @return bool true if the offer was gapped and the refill ran
     */
    private function refillEstateOffer(string $broadType, int $offerSize): bool
    {
        // 1. The offer tiles of this broad type, in slot order. If the offer is
        //    full, nothing was taken this turn — a no-op (like refillFollowerOffer).
        $filled = count($this->estateOfferSlots($broadType));
        if ($filled >= $offerSize) {
            return false;
        }

        // 2. Slide the remaining offer tiles left to close the gaps (repack
        //    location_arg to 0..filled-1, preserving slot order).
        $this->repackEstateOfferSlots($broadType);

        // 3. Fill every still-empty slot (filled .. offerSize-1) from the top of
        //    the matching stack (the lowest supply_position), leaving a slot empty
        //    only when the stack has run out (defensive; the stack is large).
        for ($slot = $filled; $slot < $offerSize; $slot++) {
            $id = $this->nextEstateStackTileId($broadType);
            if ($id === null) {
                break;
            }
            $this->moveEstateTileToOffer($id, $slot);
        }

        return true;
    }

    /**
     * The DOM ids of the offer tiles of one broad type, in offer-slot order
     * (location_arg ascending). Used by refillEstateOffer to count the filled
     * slots and by repackEstateOfferSlots to slide them left.
     *
     * @param string $broadType one of EstateTiles::TYPES
     * @return array<int, string> the offer tile ids in slot order
     */
    private function estateOfferSlots(string $broadType): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT tile_id_str FROM estate_tile_supply " .
            "WHERE location = 'offer' AND broad_type = '" . addslashes($broadType) . "' " .
            "ORDER BY location_arg ASC"
        );
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ids[] = (string) $row['tile_id_str'];
        }
        return $ids;
    }

    /**
     * Slide the offer tiles of one broad type left: repack their location_arg to a
     * contiguous 0..n-1 (preserving slot order) so the gaps taken tiles left close.
     * The new index is an explicit counter — NOT the foreach key (getCollectionFromDb
     * may key the rows by the first column, tile_id_str, which would produce an
     * "Unknown column" SQL error — mirroring the follower_deck repackIndexes gotcha).
     *
     * @param string $broadType one of EstateTiles::TYPES
     * @return void
     */
    private function repackEstateOfferSlots(string $broadType): void
    {
        $rows = $this->getCollectionFromDb(
            "SELECT tile_id_str, location_arg FROM estate_tile_supply " .
            "WHERE location = 'offer' AND broad_type = '" . addslashes($broadType) . "' " .
            "ORDER BY location_arg ASC"
        );
        $index = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((int) $row['location_arg'] !== $index) {
                static::DbQuery(
                    "UPDATE estate_tile_supply SET location_arg = " . $index .
                    " WHERE tile_id_str = '" . addslashes((string) $row['tile_id_str']) . "'"
                );
            }
            $index++;
        }
    }

    /**
     * The DOM id of the top tile of one broad type's supply stack (location =
     * 'stack', the lowest supply_position — the top of the shuffled pile, drawn
     * first), or null when the stack is empty. Used by refillEstateOffer to draw
     * into an emptied offer slot.
     *
     * @param string $broadType one of EstateTiles::TYPES
     * @return string|null the top stack tile's DOM id, or null if the stack is empty
     */
    private function nextEstateStackTileId(string $broadType): ?string
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT tile_id_str FROM estate_tile_supply " .
                "WHERE location = 'stack' AND broad_type = '" . addslashes($broadType) . "' " .
                "ORDER BY supply_position ASC LIMIT 1"
            )
        );
        return $row === null ? null : (string) $row['tile_id_str'];
    }

    /**
     * Draw a supply-stack tile into an offer slot (location = 'offer', slot =
     * location_arg, face up): the offer-side move the refill performs. The tile
     * keeps its supply_position (it still orders the stack behind it); only its
     * location / slot / facing change (the stack -> offer mirror of a take).
     *
     * @param string $tileIdStr the tile's DOM id (a tile in the supply stack)
     * @param int    $slot      the offer slot (0 .. offerSize-1)
     * @return void
     */
    private function moveEstateTileToOffer(string $tileIdStr, int $slot): void
    {
        static::DbQuery(
            "UPDATE estate_tile_supply SET location = 'offer', location_arg = " . (int) $slot .
            ", facing = " . PlayerBoard::FACING_UP .
            " WHERE tile_id_str = '" . addslashes($tileIdStr) . "'"
        );
    }

    /**
     * The "estateOfferChanged" notification: the Upgrade Offer + supply changed —
     * a tile was taken (UpgradeAction::actTakeEstateTile) or the offer was
     * refilled (NextPlayer / CleanupPhase). It lives on the Table (the single
     * source of truth) so both callers send the identical payload: the fresh
     * estate_tile_supply state (getEstateTileOfferState), which the front end
     * (notif_estateOfferChanged) replaces into gamedatas.estateTileOffer and
     * re-renders via setupEstateTilesOffer. The log message names the acting
     * player (the args carry the BGA log keys player_id + player_name).
     *
     * @param int    $playerId the player the change is about (the acting player for
     *   a take; the player who ended their turn for the per-turn Basic refill)
     * @param string $message  the log message (may use ${player_name})
     * @return void
     */
    public function notifyEstateOfferChanged(int $playerId, string $message): void
    {
        $this->bga->notify->all(
            'estateOfferChanged',
            $message,
            [
                'playerId'        => $playerId,
                'player_id'       => $playerId,
                'player_name'     => $this->getPlayerNameById($playerId),
                'estateTileOffer' => $this->getEstateTileOfferState(),
            ]
        );
    }

    /**
     * Get the Follower deck state for the front end: all 40 cards with their
     * current location (deck / offer / hand / row / discard), owner and facing,
     * projected from the persisted follower_deck table.
     *
     * A player's hand is PRIVATE: a Follower Card in a hand can only be seen by
     * its owner (rulebook p.9 — the Follower Row is public, the hand is not).
     * So for a hand card not owned by the viewing player ($currentPlayerId), the
     * identity is blanked (id -> FOLLOWER_HIDDEN_ID, name/type empty, sprite cell
     * 0/0, facing face-down) while the grouping fields (location / location_arg
     * / owner_player_id / deck_position) are kept, so the front end can still
     * count the hand (a "hand (N)" badge on the card back) without ever reading
     * the card's face. Cards in every other location (offer / row / deck /
     * discard) are public and sent in full. $currentPlayerId = 0 is the "no
     * viewer" case (the unit tests and a god view): everything is shown.
     *
     * Ordered by location then deck position so the front end can group the
     * offer, hands, Follower row and draw deck stably. The card face
     * (bgPosX/bgPosY) comes from the persisted deck (follower_deck, seeded by
     * setupFollowerDeck from FollowerCards), so the DOM always matches the
     * backend representation (mirroring getForumAreaState / getEstateGridState).
     *
     * @param int $currentPlayerId the viewing player's id; 0 shows every card
     *   (no viewer / tests), otherwise a hand not owned by this player is hidden
     * @return array<int, array{
     *     id: string, name: string, type: string, deckPosition: int,
     *     location: string, locationArg: int, ownerPlayerId: int, facing: int,
     *     bgPosX: float, bgPosY: float}>
     */
    public function getFollowerDeckState(int $currentPlayerId = 0): array
    {
        return $this->buildFollowerDeckState($currentPlayerId, false);
    }

    /**
     * The follower_deck state with EVERY player's hand blanked — the offer, the
     * Follower Rows, the draw deck and the discard pile are public (the Follower
     * Row is visible to all players, p.9), but no player's hand is. This is the
     * payload a Recruit sub-action sends to ALL players (a live "recruitDeckChanged"
     * notification), so other players redraw the public board without ever seeing
     * a hand. The acting player gets their own full state (hands face-up) through
     * a separate private follow-up (notify->player, see
     * RecruitAction::notifyRecruitDeckChanged).
     *
     * @return array<int, array{
     *     id: string, name: string, type: string, deckPosition: int,
     *     location: string, locationArg: int, ownerPlayerId: int, facing: int,
     *     bgPosX: float, bgPosY: float}>
     */
    public function getPublicFollowerDeckState(): array
    {
        return $this->buildFollowerDeckState(0, true);
    }

    /**
     * The shared projection of the follower_deck table into the front-end shape
     * (see getFollowerDeckState). When $hideAllHands is true, every player's hand
     * is blanked (the getPublicFollowerDeckState case); otherwise only the hands a
     * particular viewer ($currentPlayerId) does not own are blanked ($currentPlayerId
     * = 0 shows everything — the unit tests / god view).
     *
     * @param int  $currentPlayerId the viewing player's id (0 = no viewer / god view)
     * @param bool $hideAllHands    when true, blank every player's hand regardless of viewer
     * @return array<int, array{
     *     id: string, name: string, type: string, deckPosition: int,
     *     location: string, locationArg: int, ownerPlayerId: int, facing: int,
     *     bgPosX: float, bgPosY: float}>
     */
    private function buildFollowerDeckState(int $currentPlayerId, bool $hideAllHands): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT follower_id_str, follower_name, type, deck_position, location, " .
            "location_arg, owner_player_id, facing, bg_pos_x, bg_pos_y " .
            "FROM follower_deck ORDER BY location, deck_position"
        );

        // Coerce numerics to real types (the DB returns strings) so the JSON
        // sent to the front end carries real numbers, matching FollowerCards.
        $state = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $location = (string) $row['location'];
                $owner = (int) $row['owner_player_id'];
                // Only a HAND card can be hidden (the offer, row, deck and discard
                // pile are public — the Follower Row is visible to all players,
                // p.9). A hand card is hidden when $hideAllHands is true (the public
                // deck, getPublicFollowerDeckState — every hand blanked) or when it
                // is a private hand the viewer does not own ($currentPlayerId !== 0
                // and the card is someone else's); $currentPlayerId = 0 is the no
                // viewer / god-view case (everything shown).
                $hidden = $location === 'hand'
                    && ($hideAllHands
                        || ($currentPlayerId !== 0 && $owner !== 0 && $owner !== $currentPlayerId));

                if ($hidden) {
                    // Keep the grouping fields so the front end can count the
                    // hand, but blank the identity so the face cannot be read.
                    $state[] = [
                        'id'            => self::FOLLOWER_HIDDEN_ID,
                        'name'          => '',
                        'type'          => '',
                        'deckPosition'  => (int)$row['deck_position'],
                        'location'      => $location,
                        'locationArg'   => (int)$row['location_arg'],
                        'ownerPlayerId' => $owner,
                        'facing'        => PlayerBoard::FACING_DOWN,
                        'bgPosX'        => 0.0,
                        'bgPosY'        => 0.0,
                    ];
                } else {
                    $state[] = [
                        'id'            => (string)$row['follower_id_str'],
                        'name'          => (string)$row['follower_name'],
                        'type'          => (string)$row['type'],
                        'deckPosition'  => (int)$row['deck_position'],
                        'location'      => $location,
                        'locationArg'   => (int)$row['location_arg'],
                        'ownerPlayerId' => $owner,
                        'facing'        => (int)$row['facing'],
                        'bgPosX'        => (float)$row['bg_pos_x'],
                        'bgPosY'        => (float)$row['bg_pos_y'],
                    ];
                }
            }
        }

        return $state;
    }

    /**
     * The DOM ids (follower_id_str) of the cards currently in one player's hand
     * (location = 'hand', owner_player_id = the player), in hand-index order
     * (location_arg). Used by the Trade action to validate that a 2-card
     * discard comes from the player's hand.
     *
     * @param int $playerId
     * @return string[]
     */
    public function followerHandCardIds(int $playerId): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT follower_id_str FROM follower_deck " .
            "WHERE location = 'hand' AND owner_player_id = " . (int) $playerId .
            " ORDER BY location_arg"
        );
        return array_map(
            static fn (array $row): string => (string) ($row['follower_id_str'] ?? ''),
            is_array($rows) ? $rows : []
        );
    }

    /**
     * The number of cards in one player's hand (location = 'hand'). Shown as
     * the hand-size gate for the Trade action's "Discard 2 Followers" control
     * (and the "Hand (N)" badge count).
     *
     * @param int $playerId
     * @return int
     */
    public function countHandCards(int $playerId): int
    {
        return count($this->followerHandCardIds($playerId));
    }

    /**
     * Move the player's named hand cards to the SHARED Follower discard pile
     * (location = 'discard', owner 0, location_arg 0) and repack the remaining
     * hand's location_arg indexes to 0..n-1 (hand-index order preserved). The
     * discard pile is shared by all players and is persisted (it feeds the
     * Recruit action's reshuffle when the deck empties) but deliberately NOT
     * rendered — no visualization is required, and the discarded cards'
     * identities are therefore never broadcast in notifications.
     *
     * The caller validates ownership/location separately (see
     * TradeAction::actDiscardFollowers, which pairs this with
     * followerHandCardIds).
     *
     * @param int    $playerId
     * @param string[] $followerIdStrs the hand card ids to discard
     * @return void
     */
    public function discardFollowerCards(int $playerId, array $followerIdStrs): void
    {
        $ids = array_values(array_unique(array_map(
            static fn ($id): string => (string) $id,
            $followerIdStrs
        )));
        if ($ids === []) {
            return;
        }
        $list = implode(',', array_map(
            static fn (string $id): string => "'" . addslashes($id) . "'",
            $ids
        ));

        // Move the cards to the shared discard pile (no owner, no index).
        static::DbQuery(
            "UPDATE follower_deck SET location = 'discard', owner_player_id = 0, location_arg = 0 " .
            "WHERE location = 'hand' AND owner_player_id = " . (int) $playerId .
            " AND follower_id_str IN ($list)"
        );

        // Repack the remaining hand's indexes to 0..n-1 (order preserved).
        $this->repackIndexes($playerId, 'hand');
    }

    // -------------------------------------------------------------------------
    // Follower Row + draw-deck mechanics (the Recruit action, rulebook p.9).
    //
    // A Follower Card lives in the follower_deck table at one of five locations
    // (deck / offer / hand / row / discard); these helpers move it between them
    // for the Recruit action's sub-actions. The Follower Row (location = 'row',
    // owner = the player) is the public strip above the Estate board; the hand
    // (location = 'hand') is private; the offer (location = 'offer', owner 0) and
    // the draw deck (location = 'deck', owner 0) and the shared discard pile
    // (location = 'discard', owner 0) are public/owner-less. location_arg is the
    // in-location index (hand 0..n-1, row 0..ROW_MAX-1, offer slot 0-3, else 0);
    // it is repacked to 0..n-1 whenever a card leaves a hand or a row.
    // -------------------------------------------------------------------------

    /**
     * Repack the in-location indexes (location_arg) of a player's cards at
     * $location to 0..n-1, preserving order (by the current location_arg). Used
     * after a card leaves a hand or a row, so the remaining cards stay contiguous
     * (the front end sorts the hand / row by location_arg). A card whose current
     * index already matches its new one is left alone (the UPDATE is skipped to
     * keep the query log minimal).
     *
     * @param int    $playerId
     * @param string $location the location to repack ('hand' or 'row')
     * @return void
     */
    private function repackIndexes(int $playerId, string $location): void
    {
        $rows = $this->getCollectionFromDb(
            "SELECT follower_id_str, location_arg FROM follower_deck " .
            "WHERE location = '$location' AND owner_player_id = " . (int) $playerId .
            " ORDER BY location_arg"
        );
        // getCollectionFromDb may return the rows as a numerically-indexed list
        // OR keyed by the first column (follower_id_str), so the new index is an
        // explicit counter (NOT the foreach key — in the keyed case the key is the
        // card id, which would produce "SET location_arg = follower-senator", an
        // "Unknown column 'follower'" SQL error).
        $index = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((int) $row['location_arg'] !== $index) {
                static::DbQuery(
                    "UPDATE follower_deck SET location_arg = " . $index .
                    " WHERE follower_id_str = '" . addslashes((string) $row['follower_id_str']) . "'"
                );
            }
            $index++;
        }
    }

    /**
     * Move one Follower Card (from the offer or the draw deck) into a player's
     * hand, assigning it the next free hand index (the current hand count, so the
     * hand stays contiguous 0..n-1) and facing it up. The caller validates that
     * the card is a legal draw (an offer card the player picked, or the top of the
     * deck) — see RecruitAction::actDrawFollowers.
     *
     * @param int    $playerId
     * @param string $followerIdStr the card's DOM id (follower_id_str)
     * @return void
     */
    public function moveFollowerToHand(int $playerId, string $followerIdStr): void
    {
        $index = $this->countHandCards($playerId);
        static::DbQuery(
            "UPDATE follower_deck SET location = 'hand', owner_player_id = " . (int) $playerId .
            ", location_arg = " . $index . ", facing = 0 " .
            "WHERE follower_id_str = '" . addslashes($followerIdStr) . "'"
        );
    }

    /**
     * Draw the top card of the draw deck (location = 'deck', owner 0, the lowest
     * deck_position — the top of the shuffled deck) into a player's hand, and
     * return its DOM id. The card keeps its deck_position (it still orders the
     * deck behind it); only its location/owner/index change (moveFollowerToHand).
     *
     * @param int $playerId
     * @return string the drawn card's DOM id
     * @throws \RuntimeException if the draw deck is empty (call
     *   reshuffleFollowerDeck first when the deck runs out, p.9)
     */
    public function drawFollowerFromDeckToHand(int $playerId): string
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT follower_id_str FROM follower_deck " .
                "WHERE location = 'deck' AND owner_player_id = 0 " .
                "ORDER BY deck_position ASC LIMIT 1"
            )
        );
        if ($row === null) {
            throw new \RuntimeException('The Follower draw deck is empty (reshuffle the discard pile first)');
        }
        $id = (string) $row['follower_id_str'];
        $this->moveFollowerToHand($playerId, $id);
        return $id;
    }

    /**
     * Move one Follower Card (from the draw deck) into the Follower Offer at the
     * given slot (location = 'offer', owner 0, location_arg = the slot, face up),
     * so the offer stays a contiguous strip. This is the offer-side mirror of
     * moveFollowerToHand: it is the only way a card reaches an offer slot (the
     * Recruit draw removes cards from the offer, and refillFollowerOffer draws
     * fresh ones back into the empty slots at the end of the turn).
     *
     * @param int    $slot the offer slot (0 .. OFFER_SIZE-1)
     * @param string $followerIdStr the card's DOM id (follower_id_str)
     * @return void
     */
    private function moveFollowerToOffer(int $slot, string $followerIdStr): void
    {
        static::DbQuery(
            "UPDATE follower_deck SET location = 'offer', owner_player_id = 0, " .
            "location_arg = " . (int) $slot . ", facing = 0 " .
            "WHERE follower_id_str = '" . addslashes($followerIdStr) . "'"
        );
    }

    /**
     * Draw the top card of the draw deck (location = 'deck', owner 0, the lowest
     * deck_position) into the Follower Offer at the given slot, and return its DOM
     * id (the offer-side mirror of drawFollowerFromDeckToHand: into the offer
     * rather than a hand). The card keeps its deck_position (it still orders the
     * deck behind it); only its location/owner/index change (moveFollowerToOffer).
     * Used by refillFollowerOffer to top up the offer at the end of the turn.
     *
     * @param int $slot the offer slot (0 .. OFFER_SIZE-1)
     * @return string the drawn card's DOM id
     * @throws \RuntimeException if the draw deck is empty (the caller reshuffles
     *   the discard pile first — see refillFollowerOffer / reshuffleFollowerDeck)
     */
    private function drawFollowerFromDeckToOffer(int $slot): string
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT follower_id_str FROM follower_deck " .
                "WHERE location = 'deck' AND owner_player_id = 0 " .
                "ORDER BY deck_position ASC LIMIT 1"
            )
        );
        if ($row === null) {
            throw new \RuntimeException('The Follower draw deck is empty (reshuffle the discard pile first)');
        }
        $id = (string) $row['follower_id_str'];
        $this->moveFollowerToOffer($slot, $id);
        return $id;
    }

    /**
     * Play one Follower Card from a player's hand face up into their Follower Row
     * (location = 'row', owner = the player), assigning it the next free row index
     * (the current row count, so the row stays contiguous 0..ROW_MAX-1). The card
     * then leaves the hand, whose indexes are repacked. The caller validates the
     * card is in the hand, that the row has room (< ROW_MAX), and that the player
     * can afford the play cost (Coins by power + Influence from the 4th onward) —
     * see RecruitAction::actPlayFollower.
     *
     * @param int    $playerId
     * @param string $followerIdStr the card's DOM id (a card in the player's hand)
     * @return void
     */
    public function playFollowerToRow(int $playerId, string $followerIdStr): void
    {
        $index = $this->followerRowCount($playerId);
        static::DbQuery(
            "UPDATE follower_deck SET location = 'row', owner_player_id = " . (int) $playerId .
            ", location_arg = " . $index . ", facing = 0 " .
            "WHERE location = 'hand' AND owner_player_id = " . (int) $playerId .
            " AND follower_id_str = '" . addslashes($followerIdStr) . "'"
        );
        // The played card leaves the hand; repack the remaining hand's indexes.
        $this->repackIndexes($playerId, 'hand');
    }

    /**
     * Discard one Follower Card from a player's Follower Row to the SHARED discard
     * pile (location = 'discard', owner 0, index 0). This is the room-maker for an
     * 8th follower (rulebook p.9 step 2: "If you wish to play your 8th Follower
     * Card, you must first place one of your other played Followers in the Follower
     * discard pile"). The row's indexes are then repacked. The caller validates the
     * card is in the player's row — see RecruitAction::actDiscardFollowerRow.
     *
     * @param int    $playerId
     * @param string $followerIdStr the card's DOM id (a card in the player's row)
     * @return void
     */
    public function discardFollowerFromRow(int $playerId, string $followerIdStr): void
    {
        static::DbQuery(
            "UPDATE follower_deck SET location = 'discard', owner_player_id = 0, location_arg = 0 " .
            "WHERE location = 'row' AND owner_player_id = " . (int) $playerId .
            " AND follower_id_str = '" . addslashes($followerIdStr) . "'"
        );
        // The discarded card leaves the row; repack the remaining row's indexes.
        $this->repackIndexes($playerId, 'row');
    }

    /**
     * The number of Follower Cards in one player's Follower Row (location = 'row',
     * owner = the player). The play cost's Influence surcharge (from the 4th
     * onward) and the ROW_MAX room check (an 8th requires a discard first) both
     * read this.
     *
     * @param int $playerId
     * @return int
     */
    public function followerRowCount(int $playerId): int
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT COUNT(*) AS n FROM follower_deck " .
                "WHERE location = 'row' AND owner_player_id = " . (int) $playerId
            )
        );
        return $row === null ? 0 : (int) ($row['n'] ?? 0);
    }

    /**
     * The DOM ids (follower_id_str) of the cards in one player's Follower Row, in
     * row-index order (location_arg). The Follower Row is public, so this is used
     * both to validate a discard-from-row and to show the row on the board.
     *
     * @param int $playerId
     * @return string[]
     */
    public function followerRowCardIds(int $playerId): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT follower_id_str FROM follower_deck " .
            "WHERE location = 'row' AND owner_player_id = " . (int) $playerId .
            " ORDER BY location_arg"
        );
        return array_map(
            static fn (array $row): string => (string) ($row['follower_id_str'] ?? ''),
            is_array($rows) ? $rows : []
        );
    }

    /**
     * Whether the player has the Tamer Follower in their Follower Row (rulebook
     * p.13 / p.20): the ONLY card that lets a player place an Artisan on an Animal
     * Estate Tile (see ProduceAction::actPlaceArtisan, which checks this before
     * allowing an Artisan onto an animal tile — EstateTiles::requiresTamer). The
     * Follower Row is public (followerRowCardIds), so this is a plain membership
     * test for the Tamer's DOM id (FollowerCards::FOLLOWER_TAMER_ID).
     *
     * @param int $playerId
     * @return bool true if the Tamer is in the player's Follower Row
     */
    public function hasTamerInRow(int $playerId): bool
    {
        return in_array(
            FollowerCards::FOLLOWER_TAMER_ID,
            $this->followerRowCardIds($playerId),
            true
        );
    }

    /**
     * The DOM ids (follower_id_str) of the cards currently face up in the Follower
     * Offer (location = 'offer', owner 0), in slot order (location_arg). The offer
     * is public; the Recruit action's draw (actDrawFollowers) validates the player
     * picked cards that are actually in the offer; the offer is then refilled at
     * the end of the turn (refillFollowerOffer: slide the rest left and draw from
     * the deck, p.9).
     *
     * @return string[]
     */
    public function followerOfferCardIds(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT follower_id_str FROM follower_deck " .
            "WHERE location = 'offer' AND owner_player_id = 0 " .
            "ORDER BY location_arg"
        );
        return array_map(
            static fn (array $row): string => (string) ($row['follower_id_str'] ?? ''),
            is_array($rows) ? $rows : []
        );
    }

    /**
     * The number of cards still in the draw deck (location = 'deck', owner 0).
     * The Recruit action's draw uses it to know how many cards a deck draw can
     * supply (and to decide when to reshuffle the discard pile, p.9).
     *
     * @return int
     */
    public function countDeckCards(): int
    {
        $row = $this->firstRow(
            $this->getCollectionFromDb(
                "SELECT COUNT(*) AS n FROM follower_deck " .
                "WHERE location = 'deck' AND owner_player_id = 0"
            )
        );
        return $row === null ? 0 : (int) ($row['n'] ?? 0);
    }

    /**
     * Reshuffle the SHARED Follower discard pile into a new draw deck (rulebook
     * p.9: "If you ever run out of Follower cards, shuffle all the discarded
     * Followers to form a new draw deck"). Every discard card (location =
     * 'discard', owner 0) is shuffled and moved to the draw deck (location =
     * 'deck', owner 0, face up) with a fresh deck_position starting just above the
     * current maximum, so the unique deck_position key never collides with a card
     * that has left the deck (hands / rows / the offer keep their original
     * positions; the reshuffled cards slot in below them). Doing nothing when the
     * discard pile is empty (no cards to reshuffle).
     *
     * @return void
     */
    public function reshuffleFollowerDeck(): void
    {
        $rows = $this->getCollectionFromDb(
            "SELECT follower_id_str FROM follower_deck " .
            "WHERE location = 'discard' AND owner_player_id = 0 " .
            "ORDER BY deck_position"
        );
        $discardIds = array_values(array_filter(
            array_map(
                static fn (array $row): string => (string) ($row['follower_id_str'] ?? ''),
                is_array($rows) ? $rows : []
            ),
            static fn (string $id): bool => $id !== ''
        ));
        if ($discardIds === []) {
            // Nothing to reshuffle; the draw deck is left as-is.
            return;
        }
        shuffle($discardIds);

        // Fresh positions start just above the current maximum deck_position (the
        // highest of all cards, 0..39 at setup), so they never collide with the
        // cards that stayed put.
        $maxRow = $this->firstRow(
            $this->getCollectionFromDb("SELECT MAX(deck_position) AS m FROM follower_deck")
        );
        $position = ($maxRow === null ? 0 : (int) ($maxRow['m'] ?? 0)) + 1;
        foreach ($discardIds as $id) {
            static::DbQuery(
                "UPDATE follower_deck SET location = 'deck', owner_player_id = 0, location_arg = 0, " .
                "facing = 0, deck_position = " . $position .
                " WHERE follower_id_str = '" . addslashes($id) . "'"
            );
            $position++;
        }
    }

    /**
     * Refill the Follower Offer at the end of a turn (rulebook p.9: replace the
     * Follower Cards taken from the Follower Offer). The per-turn refresh of
     * design doc §7, in two steps:
     *   1. Slide the remaining offer cards LEFT to close the gaps the draw left
     *      (repack their location_arg to 0..k-1, preserving slot order);
     *   2. Fill every still-empty slot (k .. OFFER_SIZE-1) with the next card from
     *      the TOP of the draw deck (in slot order, left to right).
     *
     * This is the per-TURN refresh: it slides and refills but does NOT discard the
     * leftmost card (that is the per-round Cleanup Phase step-6 refresh, distinct —
     * see CleanupPhase). It reshuffles the shared discard pile into a new deck
     * first if the deck runs out mid-refill (p.9: "If you ever run out of Follower
     * cards, shuffle all the discarded Followers to form a new draw deck"). A slot
     * is left empty only if the deck AND the discard are both empty — the sole way
     * the offer can end short; in practice 40 cards are never all in hands/rows.
     * A full offer (OFFER_SIZE cards) is a no-op (the slide is a no-op and the fill
     * loop does not run).
     *
     * @return bool true if the offer was gapped before the refill (a Follower Card
     *   was taken from it this turn, so it changed and the front end must be re-
     *   rendered; the caller sends the "recruitDeckChanged" notification); false if
     *   the offer was already full (a no-op, nothing to re-render).
     */
    public function refillFollowerOffer(): bool
    {
        // 1. Slide the remaining offer cards left to close the gaps the draw left
        //    (repack location_arg to 0..k-1, preserving slot order). The offer is
        //    owner-less (owner 0), so repackIndexes(0, 'offer') is the slide.
        $this->repackIndexes(0, 'offer');

        // 2. Fill every still-empty slot (k .. OFFER_SIZE-1) from the top of the
        //    draw deck, reshuffling the discard into a new deck first if the deck
        //    runs out (p.9). A slot is left empty only when the deck AND the
        //    discard are both empty (defensive; the offer is otherwise always full).
        $filled = count($this->followerOfferCardIds());
        for ($slot = $filled; $slot < FollowerCards::OFFER_SIZE; $slot++) {
            if ($this->countDeckCards() === 0) {
                $this->reshuffleFollowerDeck();
            }
            if ($this->countDeckCards() === 0) {
                break;
            }
            $this->drawFollowerFromDeckToOffer($slot);
        }

        // The offer was gapped (a card was taken this turn) iff it had fewer than
        // OFFER_SIZE cards after the slide (the slide repacks; it does not add or
        // remove cards, so this is also the count before the refill). The caller
        // uses this to decide whether to re-render the front end.
        return $filled < FollowerCards::OFFER_SIZE;
    }

    /**
     * The "recruitDeckChanged" notification: the follower_deck changed — a Recruit
     * sub-action (a draw, a play, a row-discard or a hand-discard) OR the per-turn
     * Follower Offer refill at the end of a turn (NextPlayer::onEnteringState ->
     * refillFollowerOffer). It lives on the Table (the single source of truth) so
     * both callers send the identical two-part payload (mirroring TradeAction's
     * discard), differing only in the log message:
     *   - PUBLIC (notify->all, every player): the player's id + the new hand / row
     *     counts + the PUBLIC deck (getPublicFollowerDeckState, the offer, the
     *     Follower Rows, the draw deck and the discard pile, with EVERY player's
     *     hand blanked). The Follower Row is public (p.9), so other players redraw
     *     it from here without ever seeing a hand; the log message names the
     *     player (the args carry the BGA log keys player_id + player_name).
     *   - PRIVATE (notify->player, that player only): their fresh full
     *     follower_deck state (getFollowerDeckState for themselves, their own hand
     *     face-up), keeping their hand popup and the "Hand (N)" badge current.
     *
     * The front end re-renders the Follower Offer from this (notif_recruitDeckChanged
     * -> setupFollowerOffer): BGA does not re-run setup() on a state change, so the
     * turn-end refill (which only mutates the follower_deck) must be pushed. The
     * turn-end caller is the player who just ended their turn; their hand is already
     * up-to-date, so the private part is a harmless no-op re-render for them.
     *
     * @param int    $playerId       the player the change is about (the acting
     *   player for a Recruit sub-action; the player who just ended their turn for
     *   the turn-end refill)
     * @param string $publicMessage  the public log message (may use ${player_name})
     * @param string $privateMessage the private log message (that player only)
     * @return void
     */
    public function notifyFollowerDeckChanged(int $playerId, string $publicMessage, string $privateMessage): void
    {
        $handCount = $this->countHandCards($playerId);
        $rowCount = $this->followerRowCount($playerId);

        // PUBLIC part (all players): the public deck (hands blanked) + counts.
        $this->bga->notify->all(
            'recruitDeckChanged',
            $publicMessage,
            [
                'playerId'     => $playerId,
                'handCount'    => $handCount,
                'rowCount'     => $rowCount,
                'followerDeck' => $this->getPublicFollowerDeckState(),
                'player_id'    => $playerId,
                'player_name'  => $this->getPlayerNameById($playerId),
            ]
        );
        // PRIVATE part (that player only): their own full deck (hand face-up).
        $this->bga->notify->player(
            $playerId,
            'recruitDeckChanged',
            $privateMessage,
            [
                'playerId'     => $playerId,
                'handCount'    => $handCount,
                'rowCount'     => $rowCount,
                'followerDeck' => $this->getFollowerDeckState($playerId),
            ]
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

        // Which player is viewing this page: the "self" board goes at the top of
        // the screen and the others are rendered below the main board. BGA calls
        // getAllDatas with the viewing player's id, so this is "me".
        $result['me'] = (int) $currentPlayerId;

        // Get information about players, including each player's resources
        // (goods, coins, influence, artisans, achievements, patricians,
        // building blocks) added in dbmodel.sql.
        $result["players"] = $this->getCollectionFromDb(
            "SELECT " . self::PLAYER_RESOURCE_SELECT_COLUMNS . " FROM `player`"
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

        // The pieces placed on the Forum this round (Patricians now; a Legionnaire
        // in the 2P / Solo variants, later). This persistent layer is what keeps a
        // placed Patrician visible for the whole round — it is rendered in setup()
        // and added live via the "patricianPlaced" notification, not redrawn per
        // turn — so it survives the trip through NextPlayer to the next player's
        // turn (it is only cleared in Cleanup). See getForumPlacements.
        $result["forumPlacements"] = $this->getForumPlacements();

        // The 3x3 Estate tile grid (the Production Area) on each player's board,
        // keyed by player id (every player gets a full 9-cell grid, even when
        // empty). The row/column resource labels come from PlayerBoard.
        $result["estateGrids"] = $this->getEstateGridState();

        // The Estate Tiles Offer + supply on the main board (feature H, bottom-
        // right): the 5 face-up offer tiles (4 Basic + 1 Special) and the 25
        // face-down supply tiles (19 Basic + 6 Special, forming the two Upgrade-
        // Offer stacks). A separate table (estate_tile_supply) from the per-player
        // Production Area grid above (estate_tile). Seeded by setupEstateTiles
        // (rulebook setup step 7); refilled by the later Upgrade action.
        $result["estateTileOffer"] = $this->getEstateTileOfferState();

        // The full Follower deck state: all 40 cards with their current
        // location (deck / offer / hand / row / discard), owner and facing
        // (seeded by setupFollowerDeck — the draw deck + each player's 2-card
        // starting hand — then moved by the later Recruit / offer logic). The
        // card face sprite cell comes from FollowerCards. A hand is private:
        // getFollowerDeckState hides (blanks the identity of) any hand card not
        // owned by the viewing player ($currentPlayerId), so only the owner can
        // read their own hand.
        $result["followerDeck"] = $this->getFollowerDeckState($currentPlayerId);

        // The Hippodrome (chariot-race area) state: the chariot tokens in play
        // (the Favored, the Upcoming, and the face-down available stack; the 4
        // returned to the box are not sent). Seed by setupHippodrome — the 5
        // random tokens of the 9 — then rotated by the Cleanup phase's Favored
        // Chariot step.
        $result["hippodrome"] = $this->getHippodromeState();

        // The Hippodrome wheel state: the player race positions (one wheel per
        // player per track, at position 0 at game start). Seed by setupWheels
        // (rulebook setup step 10); moved live by the Race action (a later step).
        $result["wheels"] = $this->getWheelsState();

        // The Hippodrome unclaimed-Achievement stacks: one per player (one entry
        // per player, like the wheels), each the player's unclaimed count (the
        // total 7 minus the player-board `player_achievements`, floored at 0 — 3
        // at setup, 0 once all 7 are claimed) at its board slot (the Nth player by
        // id ascending takes the Nth slot). The front end (Game.js
        // setupUnclaimedAchievements) draws a stack only for a positive count.
        // See getUnclaimedAchievementsState.
        $result["unclaimedAchievements"] = $this->getUnclaimedAchievementsState();

        // TODO: ships and the Mosaic board (plus the per-turn action state) are
        // not modelled yet.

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

        // Every player also starts with the fixed resource bundle (rulebook
        // setup): 1 of each good, 1 influence and 1 artisan (see
        // startingResources). The coin count is per-position (see
        // startingCoins), so it is the only value that differs between players.
        $startingResources = $this->startingResources();
        $resourceColumns = array_map(
            static fn (string $suffix): string => '`player_' . $suffix . '`',
            array_keys($startingResources)
        );
        $resourceValues = array_values($startingResources);

        // Legionnaires: 2 per player in a 2-player game (rulebook 2P variant),
        // 0 in every other variant. The count is the same for every player in
        // the game (unlike the per-position coins), so it is added as one more
        // fixed column to the INSERT rather than per player.
        $legionnaires = count($players) === 2 ? self::LEGIONNAIRES_PER_PLAYER : 0;

        // Each row: (player_id, color, name, coins, legionnaires, ...resources).
        $valueFormat = "(%s, '%s', '%s', %s, %s" . str_repeat(', %s', count($resourceValues)) . ')';

        foreach ($players as $player_id => $player) {
            // Now you can access both $player_id and $player array
            $query_values[] = vsprintf(
                $valueFormat,
                array_merge([
                    $player_id,
                    array_shift($default_colors),
                    addslashes($player["player_name"]),
                    (int) $startingCoins[$player_id],
                    (int) $legionnaires,
                ], $resourceValues)
            );
        }

        // Create players based on generic information, including the starting
        // coins, the fixed starting-resource bundle (goods, influence, artisans,
        // achievements) and the per-player Legionnaire count (2 in a 2-player
        // game, 0 otherwise). The patricians column keeps its dbmodel default (3).
        static::DbQuery(
            sprintf(
                "INSERT INTO `player` (`player_id`, `player_color`, `player_name`, `player_coins`, `player_legionnaires`, %s) VALUES %s",
                implode(', ', $resourceColumns),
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

        // Setup the Estate Tiles Offer + supply (rulebook setup step 7): the 23
        // Basic and 7 Special tiles are shuffled separately and the top tiles of
        // each are shown face up in the Upgrade Offer (4 Basic + 1 Special) while
        // the rest form the two face-down supply stacks (19 Basic, 6 Special).
        $this->setupEstateTiles();

        // Setup the Follower draw deck (all 40 cards shuffled, top first) and
        // deal each player their 2-card starting hand (rulebook setup step 18).
        $this->setupFollowerDeck(array_keys($players));

        // Setup the Hippodrome (the 5 chariot tokens in play: 1 Favored, 1
        // Upcoming, 3 in the face-down stack; the other 4 return to the box).
        // Rulebook setup step 9.
        $this->setupHippodrome();

        // Setup the Hippodrome wheel tokens (one wheel per player per track, at
        // position 0, stacked by player id). Rulebook setup step 10.
        $this->setupWheels();

        // Activate the first player (First Player Token holder) once everything
        // has been initialized and ready. The first player is the active player
        // when the Emperor Phase starts, so they are the one who places the
        // Emperor; the Forum Phase then re-activates them (changeActivePlayer) so
        // the SAME player is also the first to place a Patrician.
        //
        // Use changeActivePlayer($firstPlayerId), NOT activeNextPlayer($firstPlayerId):
        // activeNextPlayer activates the player *after* $firstPlayerId, which would
        // let the successor place the Emperor while the first player places the
        // Patrician (the Emperor and the first Patrician must be the same player).
        $this->gamestate->changeActivePlayer($firstPlayerId);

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
