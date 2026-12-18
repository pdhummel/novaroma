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
 * Hippodrome.php
 *
 * Single source of truth for the Hippodrome (the chariot-race area) of the
 * board. The Hippodrome sits above the Follower area on the main board and
 * holds the chariot tokens used by the Race action and the Favored Chariot
 * scoring (rulebook p.3-4, p.12, p.15).
 *
 * The board holds 9 Chariot Tokens (3 per track colour: red, blue, white). At
 * game start 5 of them are chosen at random (the remaining 4 return to the box
 * without being looked at, rulebook setup step 9). Of the 5 in play:
 *
 *   - 1 is flipped face up onto the Favored Chariot space (9B) — the chariot
 *     whose track's furthest token wins the Chariot Token (3 VP) at the end of
 *     the round;
 *   - 1 is the Upcoming Favored Chariot (the top of the stack, flipped face up)
 *     — it becomes the Favored Chariot next round;
 *   - the other 3 stay face down in the stack (9A), available for the
 *     subsequent rounds (each round the Upcoming becomes Favored and the top of
 *     the remaining stack becomes the new Upcoming).
 *
 * This class owns:
 *
 *   - the 9 chariot tokens (id, colour, index-within-colour);
 *   - the 3 fixed board positions (favored / upcoming / stack);
 *   - the random 5-of-9 selection and the location/position assignment;
 *   - the DB insert builder.
 *
 * The front end (Game.js setupHippodrome) is a pure renderer: it applies the
 * values produced here, so the rendered board can never diverge from this model.
 *
 * @see \Bga\Games\NovaRoma\ForumArea
 * @see \Bga\Games\NovaRoma\Game
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

class Hippodrome
{
    // -------------------------------------------------------------------------
    // The chariot tokens.
    // -------------------------------------------------------------------------

    /**
     * The three track colours (and the colours of the chariot tokens that race
     * on them). A chariot of colour C races on track C (rulebook: "3 per each
     * track with matching colors"). The colour also selects the token art
     * (img/<color>-chariot.png, see the front-end / CSS [data-color] map).
     *
     * @var string[]
     */
    public const COLORS = ['red', 'blue', 'white'];

    /**
     * How many chariot tokens there are per colour (3 red, 3 blue, 3 white).
     */
    public const CHARIOTS_PER_COLOR = 3;

    /**
     * Total number of chariot tokens in the game (COLORS x CHARIOTS_PER_COLOR =
     * 9). This is the full physical set, not the number in play.
     */
    public const TOTAL = 9;

    /**
     * The number of chariot tokens in play at game start (rulebook setup step 9:
     * "place 5 random tokens in a face down stack"). The remaining TOTAL -
     * IN_PLAY (4) return to the box without being looked at.
     */
    public const IN_PLAY = 5;

    /**
     * The number of chariot tokens that return to the box at game start (the 4
     * not chosen for play). Documented, not asserted, since it is a derived
     * value (TOTAL - IN_PLAY).
     */
    public const TO_BOX = 4;

    // -------------------------------------------------------------------------
    // Charot locations (where an in-play token sits on the board).
    // -------------------------------------------------------------------------

    /**
     * The Favored Chariot (rulebook 9B): the single face-up token on the Favored
     * Chariot space. Its track's furthest token wins the Chariot Token (3 VP) at
     * the end of the round. Exactly one chariot has this location at any time.
     */
    public const LOCATION_FAVORED = 'favored';

    /**
     * The Upcoming Favored Chariot: the single face-up token that is the top of
     * the face-down stack, flipped up. At the end of the round it becomes the
     * new Favored Chariot. Exactly one chariot has this location at any time.
     */
    public const LOCATION_UPCOMING = 'upcoming';

    /**
     * The face-down stack (rulebook 9A): the chariots in play that are neither
     * Favored nor Upcoming. They wait for the subsequent rounds (each round the
     * top of the stack becomes the new Upcoming). The `position` is the stack
     * order, 0 = top (the next to become Upcoming), increasing downward.
     */
    public const LOCATION_AVAILABLE = 'available';

    /**
     * The box: the chariots that were NOT chosen for play at game start. They
     * are not rendered (returned to the box without being looked at) and are not
     * part of the rotation. Documented so the `location` values form a complete
     * set (favored / upcoming / available / box).
     */
    public const LOCATION_BOX = 'box';

    /**
     * The 9 chariot token definitions, in a stable canonical order (colour, then
     * index within the colour): red-0/1/2, blue-0/1/2, white-0/1/2. Each entry
     * defines:
     *   - id:    DOM id used by the front end (and persisted), e.g. 'chariot-red-0'
     *   - color: the track colour (one of COLORS)
     *   - index: the token's index within its colour (0-2); the colour and index
     *            together make the id unique, so identical-looking same-colour
     *            tokens can each be tracked individually (for the rotation and
     *            the later Race action).
     *
     * @return array<int, array{id: string, color: string, index: int}>
     */
    public static function chariots(): array
    {
        $chariots = [];
        foreach (self::COLORS as $color) {
            for ($index = 0; $index < self::CHARIOTS_PER_COLOR; $index++) {
                $chariots[] = [
                    'id'    => 'chariot-' . $color . '-' . $index,
                    'color' => $color,
                    'index' => $index,
                ];
            }
        }
        return $chariots;
    }

    // -------------------------------------------------------------------------
    // Board positions (the two printed chariot graphics of the Hippodrome).
    // -------------------------------------------------------------------------
    //
    // The board is a 1000x1000 unit square, so positions are % (0-100) of the
    // board. There are exactly TWO printed chariot graphics on the board, stacked
    // vertically (measured against img/NR_Main_board_assembly_TTS.jpg):
    //
    //   - the FIRST (upper) graphic is the face-down STACK (9A): the available
    //     chariots wait here as a face-down pile, and the Upcoming Favored
    //     Chariot is shown face up ON TOP of this pile (it is the top of the
    //     stack, flipped up — at the end of the round it becomes the Favored
    //     Chariot). See STACK_POSITION / UPCOMING_POSITION.
    //   - the SECOND (lower) graphic is the Favored Chariot space (9B): the
    //     single face-up Favored Chariot sits here. See FAVORED_POSITION.
    //
    // These are the single source of truth for where the front end draws the
    // tokens; the per-token `left`/`top` sent to the front end come from here
    // (see chariotPosition / getHippodromeState). The front image (img/<color>-
    // chariot.png) is used for both the Favored and the Upcoming chariot; only
    // the face-down stack uses the back image (img/chariot-back.png).
    //
    // NOTE: these coordinates are measured against img/NR_Main_board_assembly_
    // TTS.jpg and may need fine-tuning against the final board art.

    /**
     * The Favored Chariot space (9B), % of the board: the SECOND (lower) printed
     * chariot graphic, below the stack. The single face-up Favored Chariot sits
     * here (its colour visible, the front image). Nudged slightly to the right
     * so it is centred on the printed chariot.
     *
     * @var array{x: float, y: float}
     */
    public const FAVORED_POSITION = ['x' => 27.9, 'y' => 46.0];

    /**
     * The Upcoming Favored Chariot space, % of the board: the Upcoming is shown
     * face up ON TOP of the face-down stack (9A). It sits at exactly the same
     * position as the stack (UPCOMING_POSITION === STACK_POSITION by design), so
     * the face-up Upcoming COMPLETELY covers the face-down pile beneath it (the
     * front image, its colour visible; only the pile's count badge peeks at its
     * top-right corner, at a higher z-index). It is the top of the stack, flipped
     * up — at the end of the round it becomes the Favored Chariot.
     *
     * @var array{x: float, y: float}
     */
    public const UPCOMING_POSITION = ['x' => 27.9, 'y' => 40.0];

    /**
     * The face-down stack (9A), % of the board: the FIRST (upper) printed
     * chariot graphic. The available (face-down) chariots are shown as a
     * face-down pile here (the back image). The Upcoming Favored Chariot is drawn
     * exactly on top of it at the same position (see UPCOMING_POSITION — equal by
     * design), so the pile is fully hidden beneath the face-up Upcoming, with only
     * its count badge peeking at the top-right corner.
     *
     * @var array{x: float, y: float}
     */
    public const STACK_POSITION = ['x' => 27.9, 'y' => 40.0];

    /**
     * Board position of one of the three fixed chariot locations, by location
     * name. Used to project a token's location onto board coordinates for the
     * front end.
     *
     * @param string $location one of LOCATION_FAVORED / LOCATION_UPCOMING /
     *   LOCATION_AVAILABLE / LOCATION_BOX
     * @return array{x: float, y: float} the % board coordinates, or ['x' => 0,
     *   'y' => 0] for LOCATION_BOX (not rendered) / an unknown location
     */
    public static function chariotPosition(string $location): array
    {
        return match ($location) {
            self::LOCATION_FAVORED   => self::FAVORED_POSITION,
            self::LOCATION_UPCOMING  => self::UPCOMING_POSITION,
            self::LOCATION_AVAILABLE => self::STACK_POSITION,
            default                  => ['x' => 0.0, 'y' => 0.0],
        };
    }

    // -------------------------------------------------------------------------
    // Lookup helpers.
    // -------------------------------------------------------------------------

    /**
     * All chariot definitions keyed by DOM id, for O(1) lookup.
     *
     * @return array<string, array{id: string, color: string, index: int}>
     */
    public static function chariotsById(): array
    {
        $map = [];
        foreach (self::chariots() as $chariot) {
            $map[$chariot['id']] = $chariot;
        }
        return $map;
    }

    /**
     * The definition of the chariot with the given DOM id, or null if unknown.
     *
     * @return array{id: string, color: string, index: int}|null
     */
    public static function byId(string $id): ?array
    {
        return self::chariotsById()[$id] ?? null;
    }

    /**
     * Whether $id is a known chariot id.
     */
    public static function isValidId(string $id): bool
    {
        return self::byId($id) !== null;
    }

    /**
     * The token art (image file) for a chariot colour: the face-up token is
     * img/<color>-chariot.png; the face-down pile is img/chariot-back.png. The
     * front-end CSS maps [data-color] / [data-facing] to these files (like the
     * Patrician [data-board] map), so the PHP only names the colour and the
     * front end resolves the URL.
     *
     * @param string $color one of COLORS
     * @return string the image path relative to the module, e.g. 'img/red-chariot.png'
     * @throws \InvalidArgumentException if the colour is not one of COLORS
     */
    public static function chariotImage(string $color): string
    {
        if (!in_array($color, self::COLORS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown chariot colour: %s', $color));
        }
        return 'img/' . $color . '-chariot.png';
    }

    // -------------------------------------------------------------------------
    // Random 5-of-9 selection + location assignment (rulebook setup step 9).
    // -------------------------------------------------------------------------

    /**
     * Produce a random selection of IN_PLAY (5) of the TOTAL (9) chariot tokens
     * and assign each a location and position for the start of the game:
     *
     *   - 1 Favored (face up on the Favored space 9B);
     *   - 1 Upcoming (face up, the top of the stack);
     *   - IN_PLAY - 2 (3) available (face down in the stack, 9A), positions 0..2
     *     (0 = top = the next to become Upcoming);
     *   - TO_BOX (4) returned to the box (location = box, not rendered).
     *
     * The 5 in-play tokens come from a random shuffle of the 9, so which 5 (and
     * in which order) is random each game. The in-play order is the FAVOURING
     * order: position 0 is the Favored chariot of round 1, position 1 the
     * Upcoming (Favored of round 2), and positions 2..4 the remaining stack. As
     * each round ends (Cleanup step 2), the Favored is awarded, the Upcoming
     * becomes Favored, and the top of the stack becomes the new Upcoming — so the
     * 5 in-play tokens are consumed one per round over the 5 rounds.
     *
     * It is a pure function (no DB): the caller (Game::setupHippodrome) folds
     * the result into the hippodrome_chariot INSERT.
     *
     * @return array<int, array{
     *     id: string, color: string, location: string, position: int,
     *     left: float, top: float}>
     */
    public static function buildRandomChariotSelection(): array
    {
        $all = self::chariots();
        $ids = array_map(static fn (array $c): string => $c['id'], $all);
        shuffle($ids); // random permutation of the 9 chariot ids

        // The first IN_PLAY ids (in shuffle order) are in play; the rest go to
        // the box. $byId gives each id its colour/index.
        $byId = self::chariotsById();

        $placement = [];
        foreach ($ids as $i => $id) {
            $def = $byId[$id];
            if ($i < self::IN_PLAY) {
                // In play: position 0 = Favored, 1 = Upcoming, 2.. = available
                // (stack order, 0 = top).
                $location = match ($i) {
                    0             => self::LOCATION_FAVORED,
                    1             => self::LOCATION_UPCOMING,
                    default       => self::LOCATION_AVAILABLE,
                };
                // The position is the order WITHIN the location group: Favored and
                // Upcoming are each alone (position 0); the 3 available are the
                // stack order (0 = top = the next to become Upcoming, increasing
                // downward).
                $position = $location === self::LOCATION_AVAILABLE ? $i - 2 : 0;
            } else {
                // Not in play: returned to the box (position 0, not rendered).
                $location = self::LOCATION_BOX;
                $position = 0;
            }

            $pos = self::chariotPosition($location);
            $placement[] = [
                'id'       => (string) $def['id'],
                'color'    => (string) $def['color'],
                'location' => $location,
                'position' => (int) $position,
                'left'     => (float) $pos['x'],
                'top'      => (float) $pos['y'],
            ];
        }

        return $placement;
    }

    /**
     * Build the SQL VALUES list for the `hippodrome_chariot` table from a
     * selection (buildRandomChariotSelection): one tuple per chariot (all 9).
     *
     * Column order MUST match the INSERT in Game::setupHippodrome():
     *   chariot_id_str, color, location, position, left, top
     *
     * @param array<int, array{id: string, color: string, location: string, position: int, left: float, top: float}> $placement
     * @return string e.g. "('chariot-red-0','red','favored',0,28.0,40.5),(...)"
     */
    public static function buildInsertValues(array $placement): string
    {
        $values = [];
        foreach ($placement as $p) {
            $values[] = sprintf(
                "('%s', '%s', '%s', %d, %s, %s)",
                $p['id'],
                $p['color'],
                $p['location'],
                (int) $p['position'],
                self::num((float) $p['left']),
                self::num((float) $p['top']),
            );
        }
        return implode(',', $values);
    }

    /**
     * Format a float without trailing zeros (28.0 not 28.000000000000004).
     */
    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        return $s === '' ? '0' : $s;
    }
}
