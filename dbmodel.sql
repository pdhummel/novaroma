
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


-- Top Emperor tile (the top of the shuffled Emperor tile stack).
-- The 8 Emperor tiles are shuffled at setup; the top of the stack
-- (first in the shuffled order) is the one displayed in the top right
-- corner of the Forum Area (beside the Action tiles).
--
-- Columns match ForumBoard::topEmperorPlacement():
--   emperor_id_str: DOM id of the tile, e.g. 'emperor-3'
--   emperor_left / emperor_top: stack position, % of board (EMPEROR_STACK_POSITION)
--   emperor_stack_count: tiles left in the stack, shown in the top tile hover text
--   bg_pos_x / bg_pos_y: sprite background-position of the tile's cell
CREATE TABLE IF NOT EXISTS `emperor_top` (
  `emperor_id`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `emperor_id_str` VARCHAR(32) NOT NULL COMMENT 'DOM id, e.g. emperor-3',
  `emperor_left` FLOAT NOT NULL COMMENT 'Stack X position, % of board',
  `emperor_top`  FLOAT NOT NULL COMMENT 'Stack Y position, % of board',
  `emperor_stack_count` INT UNSIGNED NOT NULL DEFAULT 8 COMMENT 'Number of Emperor tiles remaining in the stack (shown in the top tile hover text)',
  `bg_pos_x`    FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position X, %',
  `bg_pos_y`    FLOAT NOT NULL DEFAULT 0 COMMENT 'Sprite background-position Y, %',
  PRIMARY KEY (`emperor_id`),
  UNIQUE KEY `uq_emperor_top_id_str` (`emperor_id_str`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1;
