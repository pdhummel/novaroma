<?php
/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * NovaRoma implementation : © <Your name here> <Your email address here>
 *
 * This code has been produced on the BGA studio platform for use on
 * http://boardgamearena.com.
 * See http://en.boardgamearena.com/#!doc/Studio for more information.
 * -----
 *
 * PlayerBoard.php
 *
 * Single source of truth for the per-player "Player Board" of Nova Roma.
 *
 * A player board has four sections:
 *   1. the resource goods tracker (5 goods, each 0-5);
 *   2. the influence tracker (0-8, with the over-8 -> 1 coin each rule);
 *   3. the Available Artisan Area (any number during the round; the cap of 3 is
 *      a Cleanup concern);
 *   4. the 3x3 Estate Tile grid (the Production Area), whose columns and rows
 *      are labelled by resources.
 *
 * This class owns the constants and the pure helpers for those sections: the
 * goods list and caps, the influence cap (with the overflow-to-coins split),
 * the Artisan cap (a Cleanup concern — the Available Artisan Area holds any
 * number during the round), and the Estate grid geometry and labels. Game.php
 * reads and
 * writes these through the database; the front end renders the board from the
 * data the backend sends, so the rendered board can never diverge from this
 * model — mirroring ForumArea for the Forum Area.
 *
 * NOTE: the Estate grid is modelled as (column, row) indices plus their
 * resource labels only. Board % coordinates (for rendering the grid on the
 * player-board image) are added later, when the board is rendered. The
 * Estate-tile mechanics (tile types, effects, sprite) are also a later step;
 * this class only defines the grid shape and labels.
 *
 * @see \Bga\Games\NovaRoma\ForumArea
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

class PlayerBoard
{
    // -------------------------------------------------------------------------
    // Section 1: resource goods tracker.
    // -------------------------------------------------------------------------

    /**
     * The five goods tracked on the player board, in tracker order
     * (rulebook: Wheat, Wood, Stone, Wine, Horse). Each is capped at GOOD_MAX;
     * any excess is wasted (p.3). The DB column for a good $g is
     * `player_` . $g (see dbmodel.sql).
     *
     * @var string[]
     */
    public const GOODS = ['wheat', 'wood', 'stone', 'wine', 'horse'];

    /** Each good is capped at 5 (excess over the cap is wasted). */
    public const GOOD_MAX = 5;

    // -------------------------------------------------------------------------
    // Section 2: influence tracker.
    // -------------------------------------------------------------------------

    /**
     * Influence is capped at 8; any point over the cap becomes 1 coin each
     * (rulebook p.8). See splitInfluence() for the overflow-to-coins split.
     */
    public const INFLUENCE_MAX = 8;

    // -------------------------------------------------------------------------
    // Section 3: the Available Artisan Area (the cap of 3 is a Cleanup concern).
    // -------------------------------------------------------------------------

    /**
     * The Cleanup cap: at most 3 Artisans may be kept (Cleanup returns the rest
     * to the general supply). The Available Artisan Area holds any number during
     * the round (rulebook p.13: "you may have any number of Artisans during the
     * round"), so this cap is NOT enforced in play — see Game::setArtisans /
     * addArtisans, which floor at 0 but do not cap. This constant (and
     * clampArtisans) is used only when Cleanup trims the extras.
     */
    public const ARTISAN_MAX = 3;

    // -------------------------------------------------------------------------
    // Section 4: the 3x3 Estate Tile grid (the Production Area).
    // -------------------------------------------------------------------------

    /** Side of the square Estate grid (3 columns x 3 rows = 9 cells). */
    public const ESTATE_GRID_SIDE = 3;

    /**
     * The Estate grid columns, left to right (column index 0, 1, 2): Stone,
     * Wood, Wheat. A cell's column index selects one of these labels.
     *
     * @var string[]
     */
    public const ESTATE_COLUMNS = ['stone', 'wood', 'wheat'];

    /**
     * The Estate grid rows, top to bottom (row index 0, 1, 2): Coin, Wine,
     * Horse. A cell's row index selects one of these labels.
     *
     * @var string[]
     */
    public const ESTATE_ROWS = ['coin', 'wine', 'horse'];

    /** A tile is face-up (active, in play). */
    public const FACING_UP = 0;

    /**
     * A tile is face-down: a single-use tile that has been resolved and flipped
     * down (the tile still occupies its cell but is no longer active).
     */
    public const FACING_DOWN = 1;

    // -------------------------------------------------------------------------
    // Section 1 helpers: goods.
    // -------------------------------------------------------------------------

    /**
     * Whether $good is one of the five tracked goods.
     *
     * @param string $good
     * @return bool
     */
    public static function isGood(string $good): bool
    {
        return in_array($good, self::GOODS, true);
    }

    /**
     * Clamp a good count to 0..GOOD_MAX. A negative value is floored at 0; a
     * value over the cap is reduced to GOOD_MAX (the excess is wasted, p.3).
     *
     * @param int $value the requested count (may be out of range)
     * @return int the count that fits on the tracker (0..GOOD_MAX)
     */
    public static function clampGood(int $value): int
    {
        if ($value < 0) {
            return 0;
        }
        return min($value, self::GOOD_MAX);
    }

    // -------------------------------------------------------------------------
    // Section 2 helpers: influence.
    // -------------------------------------------------------------------------

    /**
     * Resolve a total influence amount into the influence kept
     * (0..INFLUENCE_MAX) and the coins gained from the overflow (1 coin per
     * point over the cap, rulebook p.8). A total below 0 keeps 0 influence and
     * 0 coins. This is the pure rule behind Game::setInfluence / addInfluence.
     *
     * @param int $total the influence amount to resolve
     * @return array{influence: int, coins: int}
     */
    public static function splitInfluence(int $total): array
    {
        if ($total < 0) {
            return ['influence' => 0, 'coins' => 0];
        }
        if ($total > self::INFLUENCE_MAX) {
            return [
                'influence' => self::INFLUENCE_MAX,
                'coins'     => $total - self::INFLUENCE_MAX,
            ];
        }
        return ['influence' => $total, 'coins' => 0];
    }

    // -------------------------------------------------------------------------
    // Section 3 helpers: the Available Artisan Area (the Cleanup cap).
    // -------------------------------------------------------------------------

    /**
     * Trim an Artisan count to the Cleanup cap 0..ARTISAN_MAX: a negative value
     * is floored at 0; a value over the cap is reduced to ARTISAN_MAX (the excess
     * is returned to the general supply in Cleanup). This is the Cleanup-only
     * trim — the Available Artisan Area holds any number during the round
     * (rulebook p.13), so Game's in-play mutators (setArtisans / addArtisans)
     * floor at 0 but do NOT call this.
     *
     * @param int $value the requested count (may be out of range)
     * @return int the count that fits in the kept pool (0..ARTISAN_MAX)
     */
    public static function clampArtisans(int $value): int
    {
        if ($value < 0) {
            return 0;
        }
        return min($value, self::ARTISAN_MAX);
    }

    // -------------------------------------------------------------------------
    // Section 4 helpers: the 3x3 Estate grid geometry and labels.
    // -------------------------------------------------------------------------

    /**
     * Whether $col is a valid Estate grid column (0..ESTATE_GRID_SIDE-1).
     *
     * @param int $col
     * @return bool
     */
    public static function isColumn(int $col): bool
    {
        return $col >= 0 && $col < self::ESTATE_GRID_SIDE;
    }

    /**
     * Whether $row is a valid Estate grid row (0..ESTATE_GRID_SIDE-1).
     *
     * @param int $row
     * @return bool
     */
    public static function isRow(int $row): bool
    {
        return $row >= 0 && $row < self::ESTATE_GRID_SIDE;
    }

    /**
     * Whether (col, row) is a valid Estate grid cell.
     *
     * @param int $col
     * @param int $row
     * @return bool
     */
    public static function validateCell(int $col, int $row): bool
    {
        return self::isColumn($col) && self::isRow($row);
    }

    /**
     * The resource label of an Estate grid column (0 = Stone, 1 = Wood,
     * 2 = Wheat).
     *
     * @param int $col column index 0-2
     * @return string e.g. "stone"
     * @throws \InvalidArgumentException if the column is out of range
     */
    public static function columnLabel(int $col): string
    {
        if (!self::isColumn($col)) {
            throw new \InvalidArgumentException(sprintf('Estate column out of range: %d', $col));
        }
        return self::ESTATE_COLUMNS[$col];
    }

    /**
     * The resource label of an Estate grid row (0 = Coin, 1 = Wine, 2 = Horse).
     *
     * @param int $row row index 0-2
     * @return string e.g. "coin"
     * @throws \InvalidArgumentException if the row is out of range
     */
    public static function rowLabel(int $row): string
    {
        if (!self::isRow($row)) {
            throw new \InvalidArgumentException(sprintf('Estate row out of range: %d', $row));
        }
        return self::ESTATE_ROWS[$row];
    }

    /**
     * The combined "column / row" label of a cell (e.g. "stone / coin").
     *
     * @param int $col column index 0-2
     * @param int $row row index 0-2
     * @return string
     * @throws \InvalidArgumentException if the cell is out of range
     */
    public static function cellLabel(int $col, int $row): string
    {
        return self::columnLabel($col) . ' / ' . self::rowLabel($row);
    }

    /**
     * A stable integer key for a cell (row-major over the square grid). Two
     * cells share a key only if they are the same cell, which makes the key a
     * safe array index for the 9-cell grid (0..ESTATE_GRID_SIDE^2-1).
     *
     * @param int $col column index 0-2
     * @param int $row row index 0-2
     * @return int
     */
    public static function cellKey(int $col, int $row): int
    {
        return self::ESTATE_GRID_SIDE * $row + $col;
    }

    /**
     * The nine Estate grid cells in row-major order (row 0..2, then col 0..2),
     * each carrying its indices and resource labels. This is the canonical cell
     * order the backend (Game::getEstateGrid) and the front end use together.
     *
     * @return array<int, array{col: int, row: int, colLabel: string, rowLabel: string, label: string}>
     */
    public static function gridCells(): array
    {
        $cells = [];
        for ($row = 0; $row < self::ESTATE_GRID_SIDE; $row++) {
            for ($col = 0; $col < self::ESTATE_GRID_SIDE; $col++) {
                $cells[] = [
                    'col'      => $col,
                    'row'      => $row,
                    'colLabel' => self::columnLabel($col),
                    'rowLabel' => self::rowLabel($row),
                    'label'    => self::cellLabel($col, $row),
                ];
            }
        }
        return $cells;
    }
}
