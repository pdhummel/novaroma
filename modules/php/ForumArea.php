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
 * ForumArea.php
 *
 * Single source of truth for the Forum Area of the board.
 *
 * The Forum Area holds 8 action tiles that are placed in a random order at the
 * start of every game. This class owns:
 *
 *   - the 8 action tiles (name, id, sprite column / row, board-slot id);
 *   - the 8 fixed board slots (the physical % coordinates of each cell);
 *   - the sprite -> CSS background-position formula (shared with the front end);
 *   - the random-placement generator and the DB insert builder.
 *
 * The front end (Game.js setupActionTiles) is a pure renderer: it applies the
 * values produced here, so the rendered board can never diverge from this model.
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

class ForumArea
{
    /**
     * The 8 Forum action tiles.
     *
     * Each tile defines:
     *  - name:     human readable action name
     *  - id:       DOM id used by the front end (must match Game.js)
     *  - spriteCol / spriteRow: cell of img/action-tiles.png (a 4-col x 2-row
     *                           sprite) that this action's art lives in
     *  - slotId:   the board slot this action occupies when the Forum is laid out
     *              in its default (canonical, unshuffled) reading order.
     *
     * The default order matches the physical Forum layout: the first four tiles
     * fill the top row of the Forum (slots 0-3), the next four fill the column
     * below the Emperor area (slots 4-7). At game start the slots are shuffled so
     * each action lands on a random slot.
     */
    public const TILES = [
        ['name' => 'Recruit',  'id' => 'action-recruit',  'spriteCol' => 0, 'spriteRow' => 0, 'slotId' => 0],
        ['name' => 'Build',    'id' => 'action-build',    'spriteCol' => 1, 'spriteRow' => 0, 'slotId' => 1],
        ['name' => 'Produce',  'id' => 'action-produce',  'spriteCol' => 2, 'spriteRow' => 0, 'slotId' => 2],
        ['name' => 'Sail',     'id' => 'action-sail',     'spriteCol' => 3, 'spriteRow' => 0, 'slotId' => 3],
        ['name' => 'Race',     'id' => 'action-race',     'spriteCol' => 0, 'spriteRow' => 1, 'slotId' => 4],
        ['name' => 'Petition', 'id' => 'action-petition', 'spriteCol' => 1, 'spriteRow' => 1, 'slotId' => 5],
        ['name' => 'Trade',    'id' => 'action-trade',    'spriteCol' => 2, 'spriteRow' => 1, 'slotId' => 6],
        ['name' => 'Upgrade',  'id' => 'action-upgrade',  'spriteCol' => 3, 'spriteRow' => 1, 'slotId' => 7],
    ];

    /**
     * The 8 fixed board slots of the Forum Area, expressed as percentage
     * coordinates relative to the board (board is a 1000x1000 unit square,
     * so values run 0-100).
     *
     * Slots 0-3 are the top row of the Forum.
     * Slots 4-7 are the column below the Emperor area.
     *
     * NOTE: slotId here must stay in lock-step with the `slotId` values in TILES.
     */
    public const SLOTS = [
        // Top row of the Forum (left to right)
        ['slotId' => 0, 'x' => 41.7, 'y' => 37.6],
        ['slotId' => 1, 'x' => 47.3, 'y' => 37.6],
        ['slotId' => 2, 'x' => 52.9, 'y' => 37.6],
        ['slotId' => 3, 'x' => 58.4, 'y' => 37.6],
        // Column below the Emperor area (top to bottom)
        ['slotId' => 4, 'x' => 64.0, 'y' => 43.1],
        ['slotId' => 5, 'x' => 64.0, 'y' => 48.6],
        ['slotId' => 6, 'x' => 64.0, 'y' => 54.2],
        ['slotId' => 7, 'x' => 64.0, 'y' => 59.7],
    ];

    /**
     * The 8 Emperor tiles.
     *
     * Each tile defines:
     *  - id:        DOM id used by the front end
     *  - spriteCol / spriteRow: cell of img/emperor-tiles-8.png (a 4-col x
     *                          2-row sprite) that this tile's art lives in
     *  - positions: the two Forum positions where the Emperor may be placed for
     *               this tile, each as [gridX, gridY] in the 4x4 placement grid
     *               (0,0 at the top-left of the grid; see emperorGridPosition)
     *
     * The sprite is a clean 4x2 grid (4 tiles in the first row, 4 in the
     * second row). The tile ids are assigned in row-major order:
     * emperor-0..3 in sprite row 0, emperor-4..7 in sprite row 1.
     *
     * The tiles are shuffled at setup; the top of the stack (first in the
     * shuffled order) is the one revealed at the start of each round, and the
     * first player places the Emperor on one of its two positions.
     */
    public const EMPEROR_TILES = [
        ['id' => 'emperor-0', 'spriteCol' => 0, 'spriteRow' => 0, 'positions' => [[0, 0], [1, 2]]],
        ['id' => 'emperor-1', 'spriteCol' => 1, 'spriteRow' => 0, 'positions' => [[3, 0], [2, 2]]],
        ['id' => 'emperor-2', 'spriteCol' => 2, 'spriteRow' => 0, 'positions' => [[0, 3], [1, 1]]],
        ['id' => 'emperor-3', 'spriteCol' => 3, 'spriteRow' => 0, 'positions' => [[0, 2], [2, 0]]],
        ['id' => 'emperor-4', 'spriteCol' => 0, 'spriteRow' => 1, 'positions' => [[2, 1], [3, 3]]],
        ['id' => 'emperor-5', 'spriteCol' => 1, 'spriteRow' => 1, 'positions' => [[0, 1], [2, 3]]],
        ['id' => 'emperor-6', 'spriteCol' => 2, 'spriteRow' => 1, 'positions' => [[3, 1], [1, 3]]],
        ['id' => 'emperor-7', 'spriteCol' => 3, 'spriteRow' => 1, 'positions' => [[1, 0], [3, 2]]],
    ];

    /**
     * Side of the 4x4 Emperor placement grid. The grid is square, so one
     * constant documents both axes (gridX and gridY both run 0..EMPEROR_GRID_SIDE-1).
     */
    public const EMPEROR_GRID_SIDE = 4;

    /**
     * Total number of Emperor tiles in the game (and in the
     * emperor-tiles-8.png sprite). This must stay in lock-step with
     * EMPEROR_TILES (see the test that asserts
     * EMPEROR_TILES_TOTAL === count(EMPEROR_TILES)).
     *
     * NOTE: this is the total tile count, NOT the starting stack size. The
     * number of tiles shuffled into the stack at game start depends on the
     * variant (see Game::startingEmperorStackSize): 5 for a standard game,
     * all EMPEROR_TILES_TOTAL for Solo (which reshuffles when exhausted).
     */
    public const EMPEROR_TILES_TOTAL = 8;

    /**
     * Position of the Emperor tile stack: the top right corner of the
     * Forum Area, beside the Action tiles.
     *
     * The board graphic is 2048x2048. The pixel coordinates (1310, 750)
     * convert to x=64.0, y=36.6 (% of board).
     */
    public const EMPEROR_STACK_POSITION = ['x' => 64.0, 'y' => 36.6];

    /** Columns of the action-tiles sprite. */
    public const SPRITE_COLS = 4;
    /** Rows of the action-tiles sprite. */
    public const SPRITE_ROWS = 2;

    /**
     * Compute the CSS background-position (%) for a sprite cell.
     *
     * The sprite has SPRITE_COLS columns and SPRITE_ROWS rows. Each visible tile
     * is one cell of that grid, sized with `background-size: 400% 200%`
     * (4 x 100% width, 2 x 100% height). CSS background-position aligns a
     * percentage point of the image with the matching percentage point of the
     * element, so to show column C of N columns we use C * 100 / (N - 1).
     *
     * @param int $col sprite column (0-based)
     * @param int $row sprite row (0-based)
     * @return array{x: float, y: float} percentage positions, e.g. ['x' => 33.33, 'y' => 100.0]
     */
    public static function spritePosition(int $col, int $row): array
    {
        $cols = max(1, self::SPRITE_COLS);
        $rows = max(1, self::SPRITE_ROWS);

        // 1 / (1) = 1.0 => *100 = 100; 0 / (1) = 0.0 => 0. Round to 2 decimals.
        $x = round($col * 100 / ($cols - 1), 2);
        $y = round($row * 100 / ($rows - 1), 2);

        return ['x' => $x, 'y' => $y];
    }

    /**
     * Map of slotId => slot definition, for O(1) lookup.
     *
     * @return array<int, array{slotId: int, x: float, y: float}>
     */
    public static function slotsById(): array
    {
        $map = [];
        foreach (self::SLOTS as $slot) {
            $map[$slot['slotId']] = $slot;
        }
        return $map;
    }

    /**
     * Produce a random placement of the 8 action tiles into the 8 Forum slots.
     *
     * The 8 slot ids are shuffled (a bijection), so every action receives a
     * distinct slot: no two tiles overlap and no slot is left empty. Each entry
     * carries everything the front end needs to render the tile:
     *
     *   - actionId:       DOM id
     *   - actionName:     action name
     *   - slotId:         which board slot it lands on
     *   - left, top:      % coordinates of that slot (from SLOTS)
     *   - bgPosX, bgPosY: % background-position of the tile's sprite cell
     *
     * @return array<int, array{
     *     actionId: string, actionName: string, slotId: int,
     *     left: float, top: float, bgPosX: float, bgPosY: float}>
     */
    public static function buildRandomPlacement(): array
    {
        $slotIds = array_map(
            static fn (array $slot) => (int)$slot['slotId'],
            self::SLOTS
        );
        shuffle($slotIds); // random permutation of the 8 slot ids

        $slots = self::slotsById();
        $placement = [];

        foreach (self::TILES as $i => $tile) {
            $slotId = (int)$slotIds[$i];
            $slot = $slots[$slotId];
            $sprite = self::spritePosition((int)$tile['spriteCol'], (int)$tile['spriteRow']);

            $placement[] = [
                'actionId'   => (string)$tile['id'],
                'actionName' => (string)$tile['name'],
                'slotId'     => $slotId,
                'left'       => (float)$slot['x'],
                'top'        => (float)$slot['y'],
                'bgPosX'     => $sprite['x'],
                'bgPosY'     => $sprite['y'],
            ];
        }

        return $placement;
    }

    /**
     * Build the SQL VALUES list for the `forum_action` table from a placement.
     *
     * @param array<int, array> $placement result of buildRandomPlacement()
     * @return string e.g. "('action-recruit',0,41.7,37.6,0.0,100.0),(...)"
     */
    public static function buildInsertValues(array $placement): string
    {
        // Column order MUST match the INSERT in Game::setupForumArea():
        //   action_id_str, action_name, slot_id, action_left, action_top, bg_pos_x, bg_pos_y
        $values = [];
        foreach ($placement as $p) {
            $values[] = sprintf(
                "('%s', '%s', %d, %s, %s, %s, %s)",
                $p['actionId'],
                $p['actionName'],
                (int)$p['slotId'],
                self::num($p['left']),
                self::num($p['top']),
                self::num($p['bgPosX']),
                self::num($p['bgPosY']),
            );
        }
        return implode(',', $values);
    }

    /**
     * Produce a random order of the 8 Emperor tiles.
     *
     * The order is the stack order (top first). Each entry is the tile id.
     *
     * @return array<int, string>
     */
    public static function buildRandomEmperorOrder(): array
    {
        $ids = [];
        foreach (self::EMPEROR_TILES as $tile) {
            $ids[] = (string)$tile['id'];
        }
        shuffle($ids);
        return $ids;
    }

    /**
     * Build the full shuffled Emperor stack placement.
     *
     * One entry per tile in the stack, top first, each carrying:
     *   - position: its order in the stack (0 = top, revealed first);
     *   - id:       the tile's DOM id;
     *   - bgPosX / bgPosY: the sprite cell for its background-position.
     *
     * All tiles start unrevealed (the `revealed` flag in the emperor_stack
     * table defaults to 0); the Emperor Phase later flips it as it reveals the
     * next tile, and the remaining-stack count is the number of unrevealed rows.
     *
     * @param array<int, string> $order shuffled tile ids, top of the stack first
     *   (e.g. array_slice(buildRandomEmperorOrder(), 0, $stackSize))
     * @return array<int, array{position: int, id: string, bgPosX: float, bgPosY: float}>
     */
    public static function emperorStackPlacement(array $order): array
    {
        $placement = [];
        $position = 0;
        foreach ($order as $id) {
            $tile = self::emperorPlacement((string)$id);
            $placement[] = [
                'position' => $position++,
                'id'       => $tile['id'],
                'bgPosX'   => $tile['bgPosX'],
                'bgPosY'   => $tile['bgPosY'],
            ];
        }
        return $placement;
    }

    /**
     * Placement record of a single Emperor tile: displayed at the stack
     * position, with the sprite cell of the tile for the background-position.
     *
     * @param string $id Emperor tile id, e.g. 'emperor-3'
     * @return array{id: string, left: float, top: float, bgPosX: float, bgPosY: float}
     */
    public static function emperorPlacement(string $id): array
    {
        foreach (self::EMPEROR_TILES as $tile) {
            if ((string)$tile['id'] === $id) {
                $sprite = self::spritePosition((int)$tile['spriteCol'], (int)$tile['spriteRow']);
                return [
                    'id'     => $id,
                    'left'   => (float)self::EMPEROR_STACK_POSITION['x'],
                    'top'    => (float)self::EMPEROR_STACK_POSITION['y'],
                    'bgPosX' => (float)$sprite['x'],
                    'bgPosY' => (float)$sprite['y'],
                ];
            }
        }
        throw new \RuntimeException(sprintf('Unknown Emperor tile id: %s', $id));
    }

    /**
     * Build the SQL VALUES list for the `emperor_stack` table from a full
     * stack placement (emperorStackPlacement): one tuple per tile, in stack
     * order.
     *
     * Column order MUST match the INSERT in Game::setupEmperorStack():
     *   stack_position, emperor_id_str, bg_pos_x, bg_pos_y
     * (the `revealed` flag is omitted; it defaults to 0 in the schema, so
     * every tile starts unrevealed.)
     *
     * @param array<int, array{position: int, id: string, bgPosX: float, bgPosY: float}> $placement
     * @return string e.g. "(0,'emperor-3',33.33,0),(1,'emperor-1',66.67,0)"
     */
    public static function buildEmperorStackInsertValues(array $placement): string
    {
        $values = [];
        foreach ($placement as $p) {
            $values[] = sprintf(
                "(%d, '%s', %s, %s)",
                (int)$p['position'],
                $p['id'],
                self::num((float)$p['bgPosX']),
                self::num((float)$p['bgPosY']),
            );
        }
        return implode(',', $values);
    }

    // -------------------------------------------------------------------------
    // Emperor placement grid (the 4x4 inner area of the Forum).
    // -------------------------------------------------------------------------

    /**
     * The two Forum positions where the Emperor may be placed for a given tile.
     *
     * Each Emperor tile specifies exactly two positions in the 4x4 placement
     * grid (see emperorGridPosition), each as [gridX, gridY] with 0,0 at the
     * top-left of the grid. At the start of a round the first player reveals the
     * top tile and places the Emperor on one of these two positions.
     *
     * @param string $id Emperor tile id, e.g. 'emperor-3'
     * @return array<int, array{gridX: int, gridY: int}> the two [gridX, gridY] pairs
     */
    public static function emperorTilePositions(string $id): array
    {
        foreach (self::EMPEROR_TILES as $tile) {
            if ((string)$tile['id'] === $id) {
                return $tile['positions'];
            }
        }
        throw new \RuntimeException(sprintf('Unknown Emperor tile id: %s', $id));
    }

    /**
     * Board position of one cell of the 4x4 Emperor placement grid.
     *
     * The Forum Area is a 5x5 grid; the top row (action tiles 0-3) and the right
     * column (action tiles 4-7) are reserved for action tiles, leaving the inner
     * 4x4 (grid rows 1-4, grid columns 0-3) for the Emperor. A grid cell
     * (gridX, gridY) shares its x with the top-row action slot at column gridX
     * (SLOTS[gridX]) and its y with the right-column action slot at row
     * gridY+1 (SLOTS[gridY+4]), so the grid lines up exactly with the action
     * tiles and SLOTS stays the single source of truth for the Forum geometry.
     *
     * @param int $gridX grid column, 0-3 (0 = left)
     * @param int $gridY grid row, 0-3 (0 = top)
     * @return array{gridX: int, gridY: int, x: float, y: float}
     * @throws \InvalidArgumentException if the cell is outside the 4x4 grid
     */
    public static function emperorGridPosition(int $gridX, int $gridY): array
    {
        $side = self::EMPEROR_GRID_SIDE;
        if ($gridX < 0 || $gridX >= $side || $gridY < 0 || $gridY >= $side) {
            throw new \InvalidArgumentException(
                sprintf('Emperor grid position out of range: (%d, %d)', $gridX, $gridY)
            );
        }

        $slots = self::slotsById();
        $col = $slots[$gridX];      // top-row action slot, supplies the x
        $row = $slots[$gridY + 4];  // right-column action slot, supplies the y

        return [
            'gridX' => $gridX,
            'gridY' => $gridY,
            'x'     => (float)$col['x'],
            'y'     => (float)$row['y'],
        ];
    }

    /**
     * Whether the Emperor may be placed at (gridX, gridY) for the given tile.
     *
     * @param string $id Emperor tile id
     * @param int    $gridX grid column 0-3
     * @param int    $gridY grid row 0-3
     * @return bool
     */
    public static function validateEmperorPlacement(string $id, int $gridX, int $gridY): bool
    {
        foreach (self::emperorTilePositions($id) as $p) {
            if ((int)$p[0] === $gridX && (int)$p[1] === $gridY) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build the placement record for a placed Emperor.
     *
     * This is the data both the front end renders (the figure on the Forum) and
     * the database persists (emperor_placement). left/top are the board %
     * coordinates of the chosen grid cell (from emperorGridPosition).
     *
     * @param string $id Emperor tile id that was revealed
     * @param int    $gridX chosen grid column 0-3
     * @param int    $gridY chosen grid row 0-3
     * @return array{emperorId: string, gridX: int, gridY: int, left: float, top: float}
     */
    public static function emperorPlacementRecord(string $id, int $gridX, int $gridY): array
    {
        $pos = self::emperorGridPosition($gridX, $gridY);
        return [
            'emperorId' => $id,
            'gridX'     => $gridX,
            'gridY'     => $gridY,
            'left'      => $pos['x'],
            'top'       => $pos['y'],
        ];
    }

    /**
     * Build the SQL VALUES tuple for the `emperor_placement` table from a
     * placement record (emperorPlacementRecord, plus the round it belongs to).
     *
     * Column order MUST match the INSERT in Game::placeEmperor():
     *   round, emperor_id_str, grid_x, grid_y
     *
     * @param array{round: int, emperorId: string, gridX: int, gridY: int} $record
     * @return string e.g. "(1,'emperor-3',0,2)"
     */
    public static function buildEmperorPlacementInsertValues(array $record): string
    {
        return sprintf(
            "(%d, '%s', %d, %d)",
            (int)$record['round'],
            $record['emperorId'],
            (int)$record['gridX'],
            (int)$record['gridY'],
        );
    }

    /**
     * Format a float without trailing zeros (41.7 not 41.700000000000003).
     */
    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        return $s === '' ? '0' : $s;
    }
}
