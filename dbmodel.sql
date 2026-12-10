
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
-- The board layout / placement is computed by Bga\Games\NovaRoma\ForumBoard:
--   - each action is assigned a random board slot (0-7) at game start
--   - left/top are the % coordinates of that slot (from ForumBoard::SLOTS)
--   - bg_pos_x/bg_pos_y are the % background-position of the action's cell in the
--     4x2 action-tiles sprite (from ForumBoard::spritePosition())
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
-- Columns match ForumBoard::emperorStackPlacement() and the INSERT in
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
