
-- ------
-- BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
-- NovaRoma implementation : © <Your name here> <Your email address here>
-- 
-- This code has been produced on the BGA studio platform for use on http://boardgamearena.com.
-- See http://en.boardgamearena.com/#!doc/Studio for more information.
-- -----

-- This is the file where you are describing the database schema of your game
-- Basically, you just have to export from PhpMyAdmin your table structure and copy/paste
-- this export here.
-- Note that the database itself and the standard tables ("global", "stats", "gamelog" and "player") are
-- already created and must not be created here

-- Note: The database schema is created from this file when the game starts. If you modify this file,
--       you have to restart a game to see your changes in database.

-- Example 1: create a standard "card" table to be used with the "Deck" tools (see example game "hearts"):

-- CREATE TABLE IF NOT EXISTS `card` (
--   `card_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
--   `card_type` VARCHAR(16) NOT NULL,
--   `card_type_arg` INT NOT NULL,
--   `card_location` VARCHAR(16) NOT NULL,
--   `card_location_arg` INT NOT NULL,
--   PRIMARY KEY (`card_id`)
-- ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Example 2: add a custom field to the standard "player" table
-- ALTER TABLE `player` ADD `player_my_custom_field` INT UNSIGNED NOT NULL DEFAULT 0;

-- Forum action tiles (the 8 actions placed randomly each game)
--
-- The board layout / placement is computed by Bga\Games\NovaRoma\ForumArea:
--   - each action is assigned a random board slot (0-7) at game start
--   - left/top are the % coordinates of that slot (from ForumArea::SLOTS)
--   - bg_pos_x/bg_pos_y are the % background-position of the action's cell in the
--     4x2 action-tiles sprite (from ForumArea::spritePosition())
-- The front end (Game.js) renders these values directly, so the DOM always
-- matches the backend representation exactly.
CREATE TABLE IF NOT EXISTS `forum_action` (
  `action_id`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `action_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id, e.g. action-recruit',
  `action_name` VARCHAR(32) NOT NULL,
  `slot_id`     TINYINT UNSIGNED NOT NULL COMMENT 'Forum slot 0-7 the action occupies',
  `action_left` FLOAT NOT NULL COMMENT 'Slot X position, % of board (0-100)',
  `action_top`  FLOAT NOT NULL COMMENT 'Slot Y position, % of board (0-100)',
  `bg_pos_x`    FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position X, %',
  `bg_pos_y`    FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position Y, %',
  PRIMARY KEY (`action_id`),
  UNIQUE KEY `uq_forum_action_id_str` (`action_id_str`),
  UNIQUE KEY `uq_forum_action_slot` (`slot_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Full shuffled Emperor tile stack.
-- The Emperor tiles are shuffled at setup. This table persists the ENTIRE
-- stack order (top first) so the game can reveal one tile per round and show
-- the next top tile as the stack shrinks (see the Emperor Phase).
--
-- Standard / 2-player games store 5 tiles (one per round, 5 rounds). The Solo
-- variant stores all 8 and reshuffles when exhausted (see
-- Game::setupEmperorStack and Game::startingEmperorStackSize).
--
-- Columns match ForumArea::emperorStackPlacement() and the INSERT in
-- Game::setupEmperorStack():
--   stack_position: order in the stack (0 = top, revealed first)
--   emperor_id_str: DOM id of the tile, e.g. 'emperor-3'
--   bg_pos_x / bg_pos_y: sprite background-position of the tile's cell
--   revealed: 1 once the tile has been revealed as the Emperor for a round
--     (0 at setup, set later by the Emperor Phase). The remaining-stack count
--     shown in the top-tile hover text is the number of rows with revealed = 0.
CREATE TABLE IF NOT EXISTS `emperor_stack` (
  `emperor_id`     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stack_position` TINYINT UNSIGNED NOT NULL COMMENT 'Order in the shuffled stack (0 = top, revealed first)',
  `emperor_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id, e.g. emperor-3',
  `bg_pos_x`       FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position X, %',
  `bg_pos_y`       FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position Y, %',
  `revealed`       TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 once revealed as the Emperor tile for a round',
  PRIMARY KEY (`emperor_id`),
  UNIQUE KEY `uq_emperor_stack_position` (`stack_position`),
  UNIQUE KEY `uq_emperor_stack_id_str` (`emperor_id_str`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Placed Emperor (the figure on the Forum for the current round).
--
-- At the start of each round (Emperor Phase) the first player reveals the top
-- Emperor tile and places the Emperor on one of the two Forum positions that
-- tile specifies. One row is inserted per round. The placed Emperor is shown on
-- the Forum until the next round. See Game::placeEmperor and
-- ForumArea::emperorPlacementRecord / ::buildEmperorPlacementInsertValues.
--
-- Columns match ForumArea::buildEmperorPlacementInsertValues() and the INSERT in
-- Game::placeEmperor():
--   round:          the round the Emperor was placed in (one row per round)
--   emperor_id_str: DOM id of the revealed tile, e.g. 'emperor-3'
--   grid_x / grid_y: the chosen cell of the 4x4 placement grid (0-3, 0-3,
--     0,0 at the top-left). The board % coordinates to render the figure are
--     derived from these by ForumArea::emperorGridPosition.
CREATE TABLE IF NOT EXISTS `emperor_placement` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `round`          TINYINT UNSIGNED NOT NULL COMMENT 'Round the Emperor was placed in',
  `emperor_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id of the revealed tile, e.g. emperor-3',
  `grid_x`         TINYINT UNSIGNED NOT NULL COMMENT 'Chosen placement grid column 0-3',
  `grid_y`         TINYINT UNSIGNED NOT NULL COMMENT 'Chosen placement grid row 0-3',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_emperor_placement_round` (`round`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Player resources (each player's Estate Board state).
--
-- Every player tracks the resources on their Estate Board: the five goods
-- (each capped at 5, excess is wasted), a coin pile, an influence level (capped
-- at 8, anything over 8 is converted to 1 coin each), the Artisans currently
-- held, the Achievement tokens held (4 at setup, placed on the Mosaic and
-- earned via the Race), the Patrician tokens still in their personal supply
-- (3 at setup, placed on the Forum and recalled in Cleanup each round), and the
-- Legionnaire tokens still in supply (0 normally, 2 at setup in a 2-player game,
-- placed on the Forum after each Patrician and recalled in Cleanup each round).
--
-- Defaults: goods/coins/influence/artisans/legionnaires start at 0,
-- Achievements start at 4, Patricians start at 3.
-- The starting coin amounts depend on turn order and are set per player in
-- Game::setupNewGame (rulebook setup step 19: 3/4/5/6 coins for the 1st through
-- 4th players, clockwise from the First Player Token holder).
ALTER TABLE `player` ADD `player_wheat`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Wheat goods (0-5)';
ALTER TABLE `player` ADD `player_wine`       TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Wine goods (0-5)';
ALTER TABLE `player` ADD `player_stone`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Stone goods (0-5)';
ALTER TABLE `player` ADD `player_wood`       TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Wood goods (0-5)';
ALTER TABLE `player` ADD `player_horse`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Horse goods (0-5)';
ALTER TABLE `player` ADD `player_coins`      SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Coins in the player pile';
ALTER TABLE `player` ADD `player_influence`  TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Influence level (0-8, over 8 becomes 1 coin each)';
ALTER TABLE `player` ADD `player_artisans`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Artisans currently held';
ALTER TABLE `player` ADD `player_patricians` TINYINT UNSIGNED NOT NULL DEFAULT 3 COMMENT 'Patrician tokens in supply (3 at setup)';
ALTER TABLE `player` ADD `player_legionnaires` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Legionnaire tokens in supply (0 normally, 2 at setup in a 2-player game, placed on the Forum after each Patrician and recalled in Cleanup each round)';
ALTER TABLE `player` ADD `player_achievements` TINYINT UNSIGNED NOT NULL DEFAULT 4 COMMENT 'Achievement tokens held (4 at setup)';
ALTER TABLE `player` ADD `player_buildingblocks` TINYINT UNSIGNED NOT NULL DEFAULT 20 COMMENT 'Colored building blocks remaining (20 at setup, spent to place on the map)';


-- Forum placements for the current round (Patricians, and later Legionnaires in
-- the 2P / Solo variants). This is the durable board state the Forum turn loop
-- needs: a cell is occupied if it has a row here, and the count of patrician
-- rows this round drives the "all 3 per player placed" check that ends the Forum
-- Phase (see NextPlayer). Rows are recalled (deleted) at the start of the next
-- round.
--
-- A Patrician on the Forum inner 4x4 grid (col/row 0-3) unlocks the action in the
-- slot at the end of its column (top row, slot = col) and its row (right column,
-- slot = 4 + row). See ForumArea and docs/game-states.md.
--
-- Columns:
--   round        : the round the piece was placed in
--   player_id    : the player who placed the piece
--   col / row    : the Forum grid cell (0-3 each, see ForumArea::EMPEROR_GRID_SIDE)
--   kind         : 1 = patrician, 2 = legionnaire (2P / Solo only, a later step)
--   placed_order : the order within the round (1..3xPlayers among patricians)
CREATE TABLE IF NOT EXISTS `forum_placement` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `round`        TINYINT UNSIGNED NOT NULL COMMENT 'Round the piece was placed in',
  `player_id`    INT UNSIGNED NOT NULL COMMENT 'Player who placed the piece',
  `col`          TINYINT UNSIGNED NOT NULL COMMENT 'Forum grid column 0-3',
  `row`          TINYINT UNSIGNED NOT NULL COMMENT 'Forum grid row 0-3',
  `kind`         TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 = patrician, 2 = legionnaire',
  `placed_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Order within the round (1..3xPlayers)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_forum_placement_cell` (`round`, `col`, `row`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Estate tiles placed on a player's board (the 3x3 Production Area grid).
--
-- Each player's board has a 3x3 grid of Estate-tile slots (the Production
-- Area). The columns are labelled Stone, Wood, Wheat (left to right) and the
-- rows are labelled Coin, Wine, Horse (top to bottom), so a cell is identified
-- by (grid_x = column, grid_y = row). A cell holds at most one tile, and a
-- tile (tile_id_str) sits in at most one cell (the two UNIQUE keys).
--
-- The geometry and labels come from Bga\Games\NovaRoma\PlayerBoard (single
-- source of truth for the grid); the tile CATALOG — which tiles exist (23 basic
-- + 7 special = 30), their broad type (basic/special), kind (production /
-- conversion / animal / income / build / recruit / hippodrome / sail), effect,
-- and sprite cell — comes from Bga\Games\NovaRoma\EstateTiles (single source of
-- truth). This table only records which tile occupies which cell for a given
-- player and its facing. See Game::getEstateGrid / placeEstateTile /
-- removeEstateTile / replaceEstateTile.
--
-- Columns:
--   player_id   : the owner of the tile
--   grid_x      : the Estate grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)
--   grid_y      : the Estate grid row 0-2 (0 = coin, 1 = wine, 2 = horse)
--   tile_id_str : DOM id of the tile, from EstateTiles, e.g. 'estate-basic-horse-0'
--   tile_name   : human readable tile name (from EstateTiles, optional)
--   facing      : 0 = face-up (active), 1 = face-down (a used single-use tile)
CREATE TABLE IF NOT EXISTS `estate_tile` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `player_id`   INT UNSIGNED NOT NULL COMMENT 'Owner of the tile',
  `grid_x`      TINYINT UNSIGNED NOT NULL COMMENT 'Estate grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)',
  `grid_y`      TINYINT UNSIGNED NOT NULL COMMENT 'Estate grid row 0-2 (0 = coin, 1 = wine, 2 = horse)',
  `tile_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id of the estate tile, from EstateTiles, e.g. estate-basic-horse-0',
  `tile_name`   VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'Human readable tile name (optional)',
  `facing`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = face-up (active), 1 = face-down (used single-use)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_estate_tile_cell` (`player_id`, `grid_x`, `grid_y`),
  UNIQUE KEY `uq_estate_tile_id_str` (`tile_id_str`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Artisans placed in a player's 3x3 Production Area (the Estate grid).
--
-- During the Produce action (rulebook p.13) a player may place an Artisan from
-- their Available Artisan Area into a cell of the Production Area. This table
-- records WHICH cells hold an Artisan — the source of truth for two Produce-
-- placement rules the per-player `player_artisans` count (the Available Area)
-- cannot express:
--   - the OCCUPANCY rule ("an Artisan may be placed on a space not already
--     occupied by another Artisan") — a cell holds at most one Artisan (the
--     UNIQUE key on player+cell);
--   - the "+1 extra" bonus ("collect 1 extra Good from the row and column ... for
--     every other Artisan already present in that row or column") — the count of
--     Artisans in the same row or column (Game::countEstateArtisansInLine).
--
-- An Artisan can sit in a cell that holds NO Estate Tile (a tile is a separate
-- table, estate_tile), so this is its own table, not a column on estate_tile.
-- The geometry mirrors estate_tile (PlayerBoard owns the grid: grid_x = column
-- 0-2 = stone/wood/wheat, grid_y = row 0-2 = coin/wine/horse).
--
-- The Artisans are recalled to the Available Area in the Cleanup Phase (step 4, a
-- later step), which clears this table — there is no round column because the
-- Produce placement is the only writer and Cleanup empties it wholesale. See
-- Game::placeEstateArtisan / isEstateArtisanCellOccupied /
-- countEstateArtisansInLine.
--
-- Columns:
--   player_id : the owner of the Artisan
--   grid_x    : the Estate grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)
--   grid_y    : the Estate grid row 0-2 (0 = coin, 1 = wine, 2 = horse)
CREATE TABLE IF NOT EXISTS `estate_artisan` (
  `id`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `player_id` INT UNSIGNED NOT NULL COMMENT 'Owner of the Artisan',
  `grid_x`    TINYINT UNSIGNED NOT NULL COMMENT 'Estate grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)',
  `grid_y`    TINYINT UNSIGNED NOT NULL COMMENT 'Estate grid row 0-2 (0 = coin, 1 = wine, 2 = horse)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_estate_artisan_cell` (`player_id`, `grid_x`, `grid_y`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Estate Tiles Offer + supply (the shared "Upgrade Offer" on the main board,
-- feature H, bottom-right).
--
-- At game start (rulebook setup step 7) the 23 Basic and 7 Special Estate Tiles
-- are shuffled SEPARATELY. From each shuffled pile the top tiles are shown face
-- up in the Upgrade Offer (4 Basic in the upper row, 1 Special in the bottom
-- row) and the rest form two face-down supply stacks (19 Basic, 6 Special).
-- This table persists the WHOLE set of 30 tiles (offer + both stacks, one row
-- per tile, like follower_deck persists all 40 Follower Cards) so the Upgrade
-- action's later refill (take an offer tile, slide the Basic offer left and draw
-- a new one from the Basic stack, and likewise for the Special) is tracked from
-- this one table.
--
-- This is a SEPARATE concern from the per-player `estate_tile` table above
-- (that one is a player's 3x3 Production Area grid on their Player Board); this
-- one is the shared supply/offer on the main board, owned by no player.
--
-- The tile CATALOG (which tiles exist — 23 basic + 7 special = 30, their broad
-- type (basic/special), kind (production / conversion / animal / income / build
-- / recruit / hippodrome / sail), single-use flag, name and sprite cell) is the
-- single source of truth in Bga\Games\NovaRoma\EstateTiles; this table only
-- records the per-game placement of each tile. The front end (Game.js
-- setupEstateTilesOffer) renders the 5 face-up offer tiles from the persisted
-- bg_pos_x/bg_pos_y (img/basic-estate-tiles.png / img/special-estate-tiles.png)
-- and the 2 face-down supply stacks from img/basic-estate-tile-back.png /
-- img/special-estate-tile-back.png (with a count badge), so the DOM always
-- matches the backend representation (mirroring follower_deck / emperor_stack).
--
-- Columns match EstateTiles::buildSupplyInsertValues() and the INSERT in
-- Game::setupEstateTiles():
--   supply_position : order in the shuffled pile (0 = top, drawn first);
--                     0-22 within the basic pile, 0-6 within the special pile
--   broad_type      : 'basic' / 'special' (which pile the tile was shuffled in)
--   tile_id_str     : DOM id of the tile, e.g. 'estate-basic-horse-0'
--   tile_name       : human readable tile name (from EstateTiles)
--   kind            : the tile kind (production / conversion / animal / income /
--                     build / recruit / hippodrome / sail)
--   single_use      : 1 for the 6 single-use specials (flipped face down after
--                     use), 0 otherwise
--   facing          : 0 = face-up (an offer tile), 1 = face-down (a supply tile)
--   location        : 'offer' (a face-up offer tile) / 'stack' (a face-down
--                     supply tile)
--   location_arg    : the offer slot 0-3 for a basic offer tile, 0 for the
--                     special offer tile, 0 when the tile is in a stack
--   bg_pos_x / bg_pos_y : sprite background-position of the tile's cell
CREATE TABLE IF NOT EXISTS `estate_tile_supply` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `supply_position` TINYINT UNSIGNED NOT NULL COMMENT 'Order in the shuffled pile (0 = top, drawn first). 0-22 within basic, 0-6 within special',
  `broad_type`      VARCHAR(8) NOT NULL COMMENT 'basic / special (which pile the tile was shuffled in)',
  `tile_id_str`     VARCHAR(48) NOT NULL COMMENT 'DOM id, e.g. estate-basic-horse-0',
  `tile_name`       VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'Human readable tile name (from EstateTiles)',
  `kind`            VARCHAR(16) NOT NULL COMMENT 'Tile kind: production / conversion / animal / income / build / recruit / hippodrome / sail',
  `single_use`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 = flipped face down after use (the 6 single-use specials), 0 otherwise',
  `facing`          TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = face-up (an offer tile), 1 = face-down (a supply tile)',
  `location`        VARCHAR(8) NOT NULL DEFAULT 'stack' COMMENT 'offer (a face-up offer tile) / stack (a face-down supply tile)',
  `location_arg`    TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Offer slot 0-3 (basic) or 0 (special) when location = offer. 0 in a stack',
  `bg_pos_x`        FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position X, %',
  `bg_pos_y`        FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position Y, %',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_estate_tile_supply_id_str` (`tile_id_str`),
  UNIQUE KEY `uq_estate_tile_supply_position` (`broad_type`, `supply_position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Follower draw deck (all 40 Follower Cards).
--
-- The Follower Cards are shuffled at game start. This table persists the ENTIRE
-- shuffled deck (all 40, top first) plus each card's current location, so the
-- game can draw from it (Recruit action), refill the Follower offer, deal the
-- starting hands, and track which player holds which card and whether a
-- once-per-round card is face-up or has been flipped face-down after use.
--
-- The card catalog (name, id, reward type, sprite cell, effect, rulebook text)
-- is the single source of truth in Bga\Games\NovaRoma\FollowerCards; this table
-- only records the per-game placement of each card. The front end renders the
-- card face from the persisted bg_pos_x/bg_pos_y (img/follower-cards.jpg) and
-- the back from img/follower-card-back.png, so the DOM always matches the
-- backend representation (mirroring forum_action / emperor_stack).
--
-- Columns match FollowerCards::buildFollowerDeckInsertValues() and the INSERT
-- in Game::setupFollowerDeck():
--   deck_position   : order in the shuffled draw deck (0 = top, drawn first)
--   follower_id_str : DOM id of the card, e.g. 'follower-translator'
--   follower_name   : the card name, e.g. 'Translator'
--   type            : the reward type, end_game / once_per_round / permanent
--   bg_pos_x / bg_pos_y : sprite background-position of the card's cell
--
-- The remaining columns support the card's use through the game (they default at
-- setup, when every card is in the draw deck; the Recruit / offer / deal logic
-- that moves them is a later step):
--   location        : where the card is, deck / offer / hand / row / discard
--   location_arg    : the offer slot 0-3 (when location = offer) or the
--                     hand / row index (0 when the card is in the deck/discard)
--   owner_player_id : the player who holds the card (0 = not in a player's
--                     possession, i.e. in the deck / offer / discard)
--   facing          : 0 = face-up (active), 1 = face-down (a used
--                     once-per-round card, flipped in Cleanup)
CREATE TABLE IF NOT EXISTS `follower_deck` (
  `follower_id`     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `deck_position`   TINYINT UNSIGNED NOT NULL COMMENT 'Order in the shuffled draw deck (0 = top, drawn first)',
  `follower_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id of the card, e.g. follower-translator',
  `follower_name`   VARCHAR(32) NOT NULL COMMENT 'Card name, e.g. Translator',
  `type`            VARCHAR(16) NOT NULL COMMENT 'Reward type, end_game / once_per_round / permanent',
  `bg_pos_x`        FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position X, %',
  `bg_pos_y`        FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position Y, %',
  `location`        VARCHAR(16) NOT NULL DEFAULT 'deck' COMMENT 'Where the card is, deck / offer / hand / row / discard',
  `location_arg`    TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Offer slot 0-3 (location = offer) or hand / row index',
  `owner_player_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Player who holds the card (0 = deck / offer / discard)',
  `facing`          TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = face-up (active), 1 = face-down (used once-per-round)',
  PRIMARY KEY (`follower_id`),
  UNIQUE KEY `uq_follower_deck_position` (`deck_position`),
  UNIQUE KEY `uq_follower_deck_id_str` (`follower_id_str`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Hippodrome chariot tokens (the 9 chariots of the chariot-race area, above the
-- Follower area on the main board).
--
-- At game start 5 of the 9 are chosen at random and the remaining 4 return to
-- the box (rulebook setup step 9). Of the 5 in play: 1 is the Favored Chariot
-- (face up on the Favored space 9B), 1 is the Upcoming Favored Chariot (face up,
-- the top of the stack), and the other 3 are face down in the stack (9A),
-- available for the subsequent rounds. The full set of 9 is persisted (like the
-- follower_deck) so the in-play/box split and the Favored/Upcoming/available
-- rotation (Cleanup step 2) are all tracked from this one table.
--
-- The token catalog (id, colour) and the board positions (Favored / Upcoming /
-- stack) come from Bga\Games\NovaRoma\Hippodrome (single source of truth); this
-- table only records the per-game selection. The front end renders the 5 in
-- play from this table (the 4 `box` rows are returned to the box and not drawn),
-- so the DOM always matches the backend representation (mirroring
-- forum_action / follower_deck).
--
-- Columns match Hippodrome::buildRandomChariotSelection() and the INSERT in
-- Game::setupHippodrome():
--   chariot_id_str : DOM id of the token, e.g. 'chariot-red-0'
--   color          : the track colour (red / blue / white; the token races on
--                    the matching track)
--   location       : favored / upcoming / available / box
--   position       : order within the location group (favored/upcoming = 0;
--                    available = stack order, 0 = top = next Upcoming; box = 0)
--   left / top     : the % board coordinates of the location (from Hippodrome,
--                    0/0 for the box which is not rendered)
CREATE TABLE IF NOT EXISTS `hippodrome_chariot` (
  `chariot_id`     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `chariot_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id, e.g. chariot-red-0',
  `color`          VARCHAR(8) NOT NULL COMMENT 'red / blue / white (the track colour)',
  `location`       VARCHAR(12) NOT NULL DEFAULT 'box' COMMENT 'favored / upcoming / available / box',
  `position`       TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Order within the location group (available = stack order, 0 = top)',
  `left`           FLOAT NOT NULL DEFAULT 0 COMMENT 'Location X position, % of board (0-100, 0 for the box)',
  `top`            FLOAT NOT NULL DEFAULT 0 COMMENT 'Location Y position, % of board (0-100, 0 for the box)',
  PRIMARY KEY (`chariot_id`),
  UNIQUE KEY `uq_hippodrome_chariot_id_str` (`chariot_id_str`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;


-- Hippodrome wheel tokens (the player race positions on the 3 tracks).
--
-- Each player has ONE wheel token per track (rulebook setup step 10: "Place 1
-- Hippodrome Tracker from each player on the starting spaces of the 3 hippodrome
-- tracks"). So a 4-player game has 12 wheels (4 players x 3 tracks); a 2-player
-- game has 6. At game start every wheel is at position 0 (the starting space, the
-- leftmost of the 8 positions per track), stacked one on another.
--
-- A player's standing on a track is a TRIPLE: (track, position, stack_order). The
-- stack order matters: when a wheel lands on a position already holding another
-- player's wheel it is placed ON TOP of theirs (rulebook p.12), and at the end of
-- the round the Favored Chariot goes to the player furthest along the Favored
-- Chariot track, "in case of a tie, the player on the BOTTOM of the stack is
-- further ahead" (rulebook p.15). stack_order 0 is the TOP of the stack; the
-- highest stack_order is the bottom (the tie-break winner).
--
-- The track geometry (8 X positions shared by all tracks, 3 track Y rows) and the
-- initial wheel set (one per player per track at position 0, stacked by player id
-- ascending) come from Bga\Games\NovaRoma\Hippodrome (single source of truth);
-- this table only records the per-game state. The front end renders each wheel
-- from this table (Game.js setupWheels): the slot (left/top, from
-- Hippodrome::trackPosition) plus a small diagonal fan offset per stack_order, so
-- the DOM always matches the backend representation (mirroring hippodrome_chariot).
--
-- Columns match Hippodrome::wheels() and the INSERT in Game::setupWheels():
--   wheel_id_str : DOM id of the token, e.g. 'wheel-1-red'
--   player_id    : the owning player id (the wheel is identified by player+track)
--   color        : the player colour (hex, e.g. 800080; the FE resolves the
--                  art img/<name>-wheel.png from it, like the player board)
--   track        : red / blue / white (the track the wheel is on)
--   position     : the position on the track (0-7, 0 = the starting space)
--   stack_order  : the order in the stack at that position (0 = top; the highest
--                  is the bottom = the Favored Chariot tie-break winner)
--   left / top   : the % board coordinates of the SLOT (from Hippodrome,
--                  trackPosition); the fan offset is applied on the front end
CREATE TABLE IF NOT EXISTS `hippodrome_wheel` (
  `wheel_id`     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wheel_id_str` VARCHAR(40) NOT NULL COMMENT 'DOM id, e.g. wheel-1-red',
  `player_id`    INT UNSIGNED NOT NULL COMMENT 'the owning player id',
  `color`        VARCHAR(8) NOT NULL COMMENT 'the player colour (hex, e.g. 800080)',
  `track`        VARCHAR(8) NOT NULL COMMENT 'red / blue / white',
  `position`     TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'position on the track (0-7)',
  `stack_order`  TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'order in the stack (0 = top, highest = bottom = the Favored Chariot tie-break winner)',
  `left`         FLOAT NOT NULL DEFAULT 0 COMMENT 'Slot X position, % of board (the fan offset is applied on the FE)',
  `top`          FLOAT NOT NULL DEFAULT 0 COMMENT 'Slot Y position, % of board (the fan offset is applied on the FE)',
  PRIMARY KEY (`wheel_id`),
  UNIQUE KEY `uq_hippodrome_wheel_id_str` (`wheel_id_str`),
  KEY `k_hippodrome_wheel_player_track` (`player_id`, `track`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;
