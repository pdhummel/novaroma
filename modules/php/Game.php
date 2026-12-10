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

use Bga\Games\NovaRoma\ForumBoard;
use Bga\Games\NovaRoma\States\PlayerTurn;
use Bga\GameFramework\Components\Counters\PlayerCounter;

class Game extends \Bga\GameFramework\Table
{
    public static array $CARD_TYPES;

    public PlayerCounter $playerEnergy;

    /**
     * The 8 Forum action tiles (name, DOM id, sprite cell, default slot), the
     * 8 fixed Forum slots, and the random-placement logic all live in
     * ForumBoard. That class is the single source of truth for the Forum Area;
     * the front end renders its output verbatim.
     *
     * @see \Bga\Games\NovaRoma\ForumBoard
     */
    private const FORUM_ACTION_COUNT = ForumBoard::SPRITE_COLS * ForumBoard::SPRITE_ROWS;

    /**
     * Emperor tiles shuffled into the stack for a standard (1-4 player,
     * including the 2-player) game: one per round, 5 rounds. The Solo variant
     * uses the full EMPEROR_TILES_TOTAL instead. See rulebook setup step 6
     * and the Solo rules.
     */
    private const EMPEROR_STACK_STANDARD = 5;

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
    private function setupForumBoard(): void
    {
        $placement = ForumBoard::buildRandomPlacement();

        // Defensive guards: a bug here would corrupt the board for the whole
        // game, so fail loudly rather than persist a broken layout.
        if (count($placement) !== self::FORUM_ACTION_COUNT) {
            throw new \RuntimeException(
                sprintf('ForumBoard produced %d placements, expected %d', count($placement), self::FORUM_ACTION_COUNT)
            );
        }

        $slotIds = array_map(static fn (array $p) => (int)$p['slotId'], $placement);
        if (count($slotIds) !== count(array_unique($slotIds))) {
            throw new \RuntimeException('ForumBoard produced duplicate Forum slot ids');
        }

        static::DbQuery(
            sprintf(
                "INSERT INTO forum_action (action_id_str, action_name, slot_id, action_left, action_top, bg_pos_x, bg_pos_y) VALUES %s",
                ForumBoard::buildInsertValues($placement)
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
        $order = array_slice(ForumBoard::buildRandomEmperorOrder(), 0, $size);
        $placement = ForumBoard::emperorStackPlacement($order);

        static::DbQuery(
            sprintf(
                "INSERT INTO emperor_stack (stack_position, emperor_id_str, bg_pos_x, bg_pos_y) VALUES %s",
                ForumBoard::buildEmperorStackInsertValues($placement)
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
            ? ForumBoard::EMPEROR_TILES_TOTAL
            : self::EMPEROR_STACK_STANDARD;
    }

    /**
     * Get the current top Emperor tile placement for the front end.
     *
     * The top tile is the first (lowest stack_position) tile in the persisted
     * stack that has not yet been revealed; the count is how many tiles remain
     * unrevealed. Both are derived from the full stack (emperor_stack), so the
     * front-end contract (gamedatas.emperorTopTile) is unchanged while the
     * underlying storage holds the entire shuffled order.
     *
     * @return array{id: string, left: float, top: float, count: int, bgPosX: float, bgPosY: float}|null
     */
    public function getEmperorTopTile(): array
    {
        // The current top tile is the first (lowest stack_position) tile that
        // has not yet been revealed; `remaining` is how many tiles are still
        // unrevealed (the hover-text count). Both come from one query over the
        // full persisted stack (emperor_stack).
        $rows = $this->getCollectionFromDb(
            "SELECT s.emperor_id_str, s.bg_pos_x, s.bg_pos_y, " .
            "(SELECT COUNT(*) FROM emperor_stack WHERE revealed = 0) AS remaining " .
            "FROM emperor_stack s WHERE s.revealed = 0 " .
            "ORDER BY s.stack_position ASC LIMIT 1"
        );
        $row = $this->firstRow($rows);
        if ($row === null) {
            return null;
        }

        // The displayed tile sits at the fixed stack position
        // (EMPEROR_STACK_POSITION); only the sprite cell is per-tile. Coerce
        // numerics to floats so the JSON sent to the front end carries real
        // numbers, matching ForumBoard.
        return [
            'id'     => (string)$row['emperor_id_str'],
            'left'   => (float) ForumBoard::EMPEROR_STACK_POSITION['x'],
            'top'    => (float) ForumBoard::EMPEROR_STACK_POSITION['y'],
            'count'  => (int)$row['remaining'],
            'bgPosX' => (float)$row['bg_pos_x'],
            'bgPosY' => (float)$row['bg_pos_y'],
        ];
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
    public function getForumBoardState(): array
    {
        $rows = $this->getCollectionFromDb(
            "SELECT action_id_str, action_name, slot_id, action_left, action_top, bg_pos_x, bg_pos_y " .
            "FROM forum_action ORDER BY slot_id"
        );

        // Coerce numeric fields to floats (the DB returns strings) so the JSON
        // sent to the front end carries real numbers, matching ForumBoard.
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

        // Get information about players.
        // NOTE: you can retrieve some extra field you added for "player" table in `dbmodel.sql` if you need it.
        $result["players"] = $this->getCollectionFromDb(
            "SELECT `player_id` AS `id`, `player_score` AS `score` FROM `player`"
        );
        $this->playerEnergy->fillResult($result);

        // Get Forum board state (randomly placed action tiles)
        $result["forumActionPlacement"] = $this->getForumBoardState();

        // Get the top Emperor tile (randomly shuffled stack)
        $result["emperorTopTile"] = $this->getEmperorTopTile();

        // TODO: Gather all information about current game situation (visible by player $currentPlayerId).

        return $result;
    }

    /**
     * This method is called only once, when a new game is launched. In this method, you must setup the game
     *  according to the game rules, so that the game is ready to be played.
     */
    protected function setupNewGame($players, $options = [])
    {
        $this->playerEnergy->initDb(array_keys($players), initialValue: 2);

        // Set the colors of the players with HTML color code. The default below is red/green/blue/orange/brown. The
        // number of colors defined here must correspond to the maximum number of players allowed for the gams.
        $gameinfos = $this->getGameinfos();
        $default_colors = $gameinfos['player_colors'];

        foreach ($players as $player_id => $player) {
            // Now you can access both $player_id and $player array
            $query_values[] = vsprintf("(%s, '%s', '%s')", [
                $player_id,
                array_shift($default_colors),
                addslashes($player["player_name"]),
            ]);
        }

        // Create players based on generic information.
        //
        // NOTE: You can add extra field on player table in the database (see dbmodel.sql) and initialize
        // additional fields directly here.
        static::DbQuery(
            sprintf(
                "INSERT INTO `player` (`player_id`, `player_color`, `player_name`) VALUES %s",
                implode(",", $query_values)
            )
        );

        $this->reattributeColorsBasedOnPreferences($players, $gameinfos["player_colors"]);
        $this->reloadPlayersBasicInfos();

        // Init global values with their initial values.

        // Init game statistics.
        //
        // NOTE: statistics used in this file must be defined in your `stats.inc.php` file.

        // Dummy content.
        // $this->tableStats->init('table_teststat1', 0);
        // $this->playerStats->init('player_teststat1', 0);

        // Setup Forum board with random tile placement
        $this->setupForumBoard();

        // Setup the Emperor tile stack (full shuffled order, top shown at the stack position)
        $this->setupEmperorStack();

        // TODO: Setup the initial game situation here.

        // Activate first player once everything has been initialized and ready.
        $this->activeNextPlayer();

        return PlayerTurn::class;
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
