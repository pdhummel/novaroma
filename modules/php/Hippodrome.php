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

    // -------------------------------------------------------------------------
    // The race tracks + the player wheel tokens (the Hippodrome's race area).
    // -------------------------------------------------------------------------
    //
    // The Hippodrome's race area is three parallel tracks (red / blue / white —
    // the same colours as the chariot tokens; a chariot of colour C races on
    // track C, rulebook p.3-4). Each track has TRACK_POSITIONS (8) positions,
    // numbered 0 (the starting space, left) to 7 (the finish, right).
    //
    // Each player places one wheel token of their colour (img/<color>-wheel.png,
    // the player's colour name) on the starting space of every track at game
    // start (rulebook setup step 10). During the Race action (p.12) a player
    // advances their wheels power spaces (split across the tracks as they like);
    // when a wheel lands on a position already holding another player's wheel it
    // is placed ON TOP of theirs. A player's standing on a track is therefore a
    // triple: (track, position, stack order) — and the stack order matters: at
    // the end of the round, the Favored Chariot goes to the player furthest along
    // the Favored Chariot track, and "in case of a tie, the player on the BOTTOM
    // of the stack is further ahead" (p.15).
    //
    // This class owns the track geometry (the single source of truth for where a
    // wheel is drawn, like the chariot positions) and the initial wheel set
    // (one per player per track at position 0, stacked in a deterministic order).
    // The front end (Game.js setupWheels) is a pure renderer: it applies the
    // values produced here (the slot position) plus a small diagonal fan offset
    // per stack order, so the rendered board can never diverge from this model.

    /**
     * The three race track colours (top to bottom on the board). A chariot of
     * colour C races on track C, so these mirror the chariot COLORS. Kept as a
     * separate constant (documented equal to COLORS) so the track geometry is
     * self-contained; the test asserts they are in fact the same set/order.
     *
     * @var string[]
     */
    public const TRACK_COLORS = ['red', 'blue', 'white'];

    /**
     * The number of positions on each race track, numbered 0 (the starting
     * space, left) to TRACK_POSITIONS - 1 (the finish, right). Rulebook p.12:
     * the tracks have 8 positions.
     */
    public const TRACK_POSITIONS = 8;

    /**
     * The board Y position (% of the board) of each track, keyed by track colour
     * (top to bottom on the board: red, blue, white). The three tracks are drawn
     * as horizontal rows; the X positions (POSITION_X) are shared by all of them.
     *
     * Measured against img/NR_Main_board_assembly_TTS.jpg; may need fine-tuning
     * against the final board art (like the chariot positions).
     *
     * @var array<string, float>
     */
    public const TRACK_Y = [
        'red'   => 53.42,
        'blue'  => 57.13,
        'white' => 61.04,
    ];

    /**
     * The board X position (% of the board) of each of the TRACK_POSITIONS (8)
     * positions, left (index 0, the starting space) to right (index 7, the
     * finish). Shared by all three tracks (the tracks are horizontal rows at the
     * same X). Measured against the board art; may need fine-tuning.
     *
     * @var float[]
     */
    public const POSITION_X = [
        10.69, 13.92, 17.24, 21.48, 24.80, 29.05, 32.32, 35.60,
    ];

    /**
     * The board position (% of the board) of a wheel at the given track and
     * position (0-7): the shared X (POSITION_X[position]) and the per-track Y
     * (TRACK_Y[track]). This is the single source of truth for where a wheel is
     * drawn; the per-wheel left/top sent to the front end come from here (see
     * wheels / getWheelsState). The front end then applies a small diagonal fan
     * offset per stack order on top of this slot position.
     *
     * @param string $track one of TRACK_COLORS (red / blue / white)
     * @param int $position the position on the track (0-7)
     * @return array{x: float, y: float} the % board coordinates of the slot
     * @throws \InvalidArgumentException if the track is unknown or the position is
     *   out of range (0 to TRACK_POSITIONS - 1)
     */
    public static function trackPosition(string $track, int $position): array
    {
        if (!isset(self::TRACK_Y[$track])) {
            throw new \InvalidArgumentException(sprintf('Unknown track: %s', $track));
        }
        if ($position < 0 || $position >= self::TRACK_POSITIONS) {
            throw new \InvalidArgumentException(sprintf('Position out of range: %d (0-%d)', $position, self::TRACK_POSITIONS - 1));
        }
        return [
            'x' => (float) self::POSITION_X[$position],
            'y' => (float) self::TRACK_Y[$track],
        ];
    }

    /**
     * Build the initial wheel tokens: one per player per track, all at position 0
     * (the starting space). Rulebook setup step 10: "Place 1 Hippodrome Tracker
     * from each player on the starting spaces of the 3 hippodrome tracks. Stack
     * them in any order."
     *
     * A wheel is identified by (player, track); its DOM id is wheel-<player_id>-
     * <track> (e.g. 'wheel-1-red'). The colour is the player's colour (the hex as
     * stored in the player table); the front end resolves the token art
     * (img/<name>-wheel.png) from it, via the same hex->name map as the player
     * board / Patrician (Game.js playerBoardName), so the PHP only carries the
     * raw colour here.
     *
     * The stack order within a track's starting position is "any order" per the
     * rules; this deterministic default is player id ascending: the smallest id
     * is order 0 (the TOP of the stack, the one the front end draws on top) and
     * the largest id is at the bottom. The bottom of the stack is "further
     * ahead" in a Favored Chariot tie (rulebook p.15), so the largest player id
     * has the tie advantage at the start — an arbitrary but deterministic choice.
     *
     * It is a pure function (no DB): the caller (Game::setupWheels) reads the
     * players and folds the result into the hippodrome_wheel INSERT. The order of
     * $players is irrelevant (the stack order is by player id ascending).
     *
     * @param array<int, array{player_id: int, player_color: string}> $players the
     *   players, each with a player_id and player_color (hex). Player id and
     *   colour are coerced to int / string defensively (the DB returns strings).
     * @return array<int, array{
     *     id: string, player_id: int, color: string, track: string,
     *     position: int, stack_order: int, left: float, top: float}>
     *   one entry per (player, track), in track-then-player order
     */
    public static function wheels(array $players): array
    {
        // Sort by player id ascending so the stack order (and the emitted order)
        // is deterministic regardless of the order the players are passed in.
        $sorted = $players;
        usort($sorted, static fn (array $a, array $b): int => (int) $a['player_id'] <=> (int) $b['player_id']);

        $wheels = [];
        foreach (self::TRACK_COLORS as $track) {
            // The stack order is the sorted player index within the track (0 = top
            // of the stack, increasing downward = the bottom). All tracks share the
            // same player order, so player N has the same stack order on every track.
            foreach ($sorted as $order => $p) {
                $playerId = (int) $p['player_id'];
                $pos = self::trackPosition($track, 0);
                $wheels[] = [
                    'id'          => 'wheel-' . $playerId . '-' . $track,
                    'player_id'   => $playerId,
                    'color'       => (string) $p['player_color'],
                    'track'       => $track,
                    'position'    => 0,
                    'stack_order' => (int) $order,
                    'left'        => (float) $pos['x'],
                    'top'         => (float) $pos['y'],
                ];
            }
        }
        return $wheels;
    }

    /**
     * Build the SQL VALUES list for the `hippodrome_wheel` table from a wheel set
     * (wheels()): one tuple per wheel.
     *
     * Column order MUST match the INSERT in Game::setupWheels():
     *   wheel_id_str, player_id, color, track, position, stack_order, left, top
     *
     * @param array<int, array{id: string, player_id: int, color: string, track: string, position: int, stack_order: int, left: float, top: float}> $wheels
     * @return string e.g. "('wheel-1-red', 1, '800080', 'red', 0, 0, 10.69, 53.42),(...)"
     */
    public static function buildWheelInsertValues(array $wheels): string
    {
        $values = [];
        foreach ($wheels as $w) {
            $values[] = sprintf(
                "('%s', %d, '%s', '%s', %d, %d, %s, %s)",
                $w['id'],
                (int) $w['player_id'],
                (string) $w['color'],
                (string) $w['track'],
                (int) $w['position'],
                (int) $w['stack_order'],
                self::num((float) $w['left']),
                self::num((float) $w['top']),
            );
        }
        return implode(',', $values);
    }

    /**
     * Advance one player's wheel on a track by one position (rulebook p.12, the
     * Race action): the wheel moves one step toward the finish (position
     * TRACK_POSITIONS - 1), clamped at the finish; when it lands on a position
     * already holding other wheels it is placed ON TOP of them (rulebook p.12:
     * "stack on occupied spaces") and the wheels it leaves behind shift up in
     * their stack. Within a position the stack order is the arrival order (the
     * existing stack_order ascending), so the wheels that were already there keep
     * their relative order and the mover takes order 0 (the top of the stack).
     *
     * This is the single source of truth for the move (like {@see wheels} for the
     * setup): the caller (Game::advanceWheel) reads the track's wheels from the
     * DB, folds the result into the hippodrome_wheel UPDATE, so the persisted
     * board can never diverge from this model. The line-crossing horse cost, the
     * golden-wheel reward and the finish are a later step; here a wheel at the
     * finish stays put (the step is still consumed by the caller).
     *
     * @param array<int, array{id: string, player_id: int, track: string, position: int, stack_order: int}> $wheels
     *   the current wheels on the track (the mover plus any it stacks onto or
     *   leaves behind), each with at least id / player_id / track / position /
     *   stack_order
     * @param int $playerId the player whose wheel advances
     * @param string $track the track (one of TRACK_COLORS)
     * @return array<int, array{id: string, player_id: int, track: string, position: int, stack_order: int, left: float, top: float}>
     *   the same wheels with the mover's position and every wheel's stack_order
     *   recomputed, and left/top set from trackPosition (the slot geometry)
     * @throws \InvalidArgumentException if the track is unknown
     * @throws \RuntimeException if the player has no wheel on the track
     */
    public static function advanceWheel(array $wheels, int $playerId, string $track): array
    {
        if (!isset(self::TRACK_Y[$track])) {
            throw new \InvalidArgumentException(sprintf('Unknown track: %s', $track));
        }
        // The mover (the player's wheel on this track).
        $mover = null;
        foreach ($wheels as $w) {
            if ((int) $w['player_id'] === $playerId && (string) $w['track'] === $track) {
                $mover = $w;
                break;
            }
        }
        if ($mover === null) {
            throw new \RuntimeException(
                sprintf('Player %d has no wheel on the %s track', $playerId, $track)
            );
        }

        $oldPos = (int) $mover['position'];
        $newPos = min($oldPos + 1, self::TRACK_POSITIONS - 1);
        // Already at the finish: the move is a no-op (the caller still consumes
        // the step). The line-crossing / finish reward (p.12) is a later step;
        // for now a wheel at the finish stays put, unchanged.
        if ($newPos === $oldPos) {
            return $wheels;
        }

        // The new position of each wheel: the mover to $newPos, the rest as-is.
        $newPosById = [];
        foreach ($wheels as $w) {
            $id = (string) $w['id'];
            $newPosById[$id] = (
                (int) $w['player_id'] === $playerId && (string) $w['track'] === $track
            ) ? $newPos : (int) $w['position'];
        }

        // Group by the new position, preserving arrival order (stack_order
        // ascending) within each group.
        $byPos = [];
        foreach ($wheels as $w) {
            $id = (string) $w['id'];
            $byPos[$newPosById[$id]][] = $w;
        }

        // Recompute each position's stack order: the mover (if in the group) goes
        // to order 0 (the top — "stacked on top of theirs"), the others keep
        // their relative order after it.
        $newOrderById = [];
        foreach ($byPos as $group) {
            usort($group, static fn (array $a, array $b): int => (int) $a['stack_order'] <=> (int) $b['stack_order']);
            $order = 0;
            $others = [];
            foreach ($group as $w) {
                if ((int) $w['player_id'] === $playerId && (string) $w['track'] === $track) {
                    $newOrderById[(string) $w['id']] = $order++;
                } else {
                    $others[] = $w;
                }
            }
            foreach ($others as $w) {
                $newOrderById[(string) $w['id']] = $order++;
            }
        }

        // The result: the same rows (same order, every other field preserved)
        // with position / stack_order / left / top set from the recompute.
        $result = [];
        foreach ($wheels as $w) {
            $id = (string) $w['id'];
            $pos = $newPosById[$id];
            $slot = self::trackPosition($track, $pos);
            $row = $w;
            $row['position']    = $pos;
            $row['stack_order'] = $newOrderById[$id];
            $row['left']        = (float) $slot['x'];
            $row['top']         = (float) $slot['y'];
            $result[] = $row;
        }
        return $result;
    }

    /**
     * The Horse cost of advancing the wheel one step FROM the given position
     * (0-based, the position being left) — rulebook p.12. Most steps cost
     * nothing; three "line crossings" cost Horses, and a player must hold the
     * resource to take such a step:
     *   - from step 3 to 4 (position 2 -> 3): 1 horse;
     *   - from step 5 to 6 (position 4 -> 5): 1 horse;
     *   - from step 7 to 8 (position 6 -> 7): 2 horses.
     *
     * The rulebook numbers the 8 positions 1..8 (step 1 = the start, step 8 = the
     * finish); "from step N to N+1" is the advancement leaving position N - 1
     * (0-based), so the costs fall on the 0-based positions 2, 4 and 6. A position
     * at or beyond the finish costs 0 (the step is a no-op — see advanceWheel,
     * which clamps at the finish).
     *
     * This is the single source of truth for a step's Horse cost (like
     * trackPosition for the geometry): RaceAction reads it to gate an advance
     * (a player cannot take a step they cannot afford) and to deduct the Horses
     * from the player's board when the step is taken.
     *
     * @param int $position the 0-based position being left (0 = start, 7 = finish)
     * @return int the Horse cost of the next step (0, 1 or 2)
     */
    public static function stepHorseCost(int $position): int
    {
        return match ($position) {
            2 => 1, // step 3 -> 4
            4 => 1, // step 5 -> 6
            6 => 2, // step 7 -> 8
            default => 0,
        };
    }

    // -------------------------------------------------------------------------
    // The golden-wheel reward (the line-crossing positions, rulebook p.12).
    // -------------------------------------------------------------------------
    //
    // When a player's wheel LANDS on a golden-wheel position (it "reaches step 4
    // or step 6") the player must claim a reward: either one of their UNCLAIMED
    // Achievement tokens (the Hippodrome supply, see the unclaimed section below)
    // or +1 Influence (rulebook p.12). The two reward positions are exactly the
    // two "line crossings" whose entry costs a Horse (step 3 -> 4 and 5 -> 6, see
    // stepHorseCost): the rulebook numbers the 8 positions 1..8, so step 4 is
    // 0-based position 3 and step 6 is 0-based position 5.

    /**
     * The 0-based race-track positions that award the golden-wheel reward when a
     * wheel lands on them (rulebook p.12): step 4 (position 3) and step 6
     * (position 5) — the two "line crossings" (the same positions whose entry
     * costs a Horse, see stepHorseCost). This is the single source of truth for
     * the reward trigger: RaceAction reads {@see isRewardPosition} after an
     * advance to decide whether the player must claim a reward (an unclaimed
     * Achievement token or +1 Influence).
     *
     * @var int[]
     */
    public const REWARD_POSITIONS = [3, 5];

    /**
     * Whether the given position (0-based, 0 = start, 7 = finish) is a golden-wheel
     * reward position (step 4 or step 6). Used by the Race action to detect a
     * reward after an advance; see REWARD_POSITIONS.
     *
     * @param int $position the 0-based position the wheel landed on
     * @return bool true if landing on this position awards the golden-wheel reward
     */
    public static function isRewardPosition(int $position): bool
    {
        return in_array($position, self::REWARD_POSITIONS, true);
    }

    // -------------------------------------------------------------------------
    // Unclaimed Achievement tokens (the per-player supply in the Hippodrome).
    // -------------------------------------------------------------------------
    //
    // Each player colour has ACHIEVEMENT_TOKENS_TOTAL (7) Achievement tokens. At
    // setup STARTING_ACHIEVEMENTS (4, Game::STARTING_ACHIEVEMENTS) are placed on
    // the player's board (tracked there as `player_achievements`) and the other
    // 3 are UNCLAIMED, stored in the Hippodrome area of the board (rulebook
    // setup). As a player earns/claims more (via the Race, up to the max of 7),
    // the player-board count rises and the unclaimed supply here shrinks, so the
    // unclaimed count is the simple difference:
    //
    //     unclaimed = max(0, ACHIEVEMENT_TOKENS_TOTAL - player_achievements)
    //
    // (3 at setup, 0 once all 7 are claimed). The front end draws one stack per
    // player WITH a positive unclaimed count (a stack of count 0 is omitted — see
    // Game::getUnclaimedAchievementsState / Game.js setupUnclaimedAchievements),
    // each as the player's coloured token (img/<name>-achievement-token.png) with
    // the unclaimed count as a number badge.
    //
    // The stacks sit in a single horizontal row in the Hippodrome: above the race
    // tracks, to the left of the Favored Chariot, and below the Race Action
    // printed on the board. The Nth player (by player id ascending, like the
    // wheels) gets the Nth slot; the slot's X reuses POSITION_X[N] so the row
    // lines up directly above the first N track positions, and the Y is the
    // dedicated UNCLAIMED_ACHIEVEMENT_Y (independently tunable). These positions
    // are measured against the board art and may need fine-tuning (like the
    // chariot / wheel positions).
    //
    // This class owns the token count (ACHIEVEMENT_TOKENS_TOTAL), the per-player
    // slot geometry (UNCLAIMED_ACHIEVEMENT_Y + POSITION_X) and the unclaimed
    // computation (unclaimedAchievements / unclaimedAchievementPosition); the
    // front end (Game.js setupUnclaimedAchievements) is a pure renderer of the
    // values produced here, so the rendered board can never diverge from this
    // model.

    /**
     * The total number of Achievement tokens each player colour has (7): the
     * STARTING_ACHIEVEMENTS (4) placed on the player's board at setup plus the
     * 3 that start UNCLAIMED in the Hippodrome. The unclaimed count (see
     * unclaimedAchievements) is this total minus the player's claimed tokens
     * (`player_achievements`).
     */
    public const ACHIEVEMENT_TOKENS_TOTAL = 7;

    /**
     * The number of unclaimed-Achievement stacks (one per player). It is the
     * maximum number of players (the game supports 1-4), so the Nth player (by
     * player id ascending) gets the Nth slot (0-based); a 2-player game uses
     * slots 0-1, a 4-player game all 4. The slot's X reuses POSITION_X[N] (the
     * first N track positions, so the row lines up above the tracks).
     */
    public const ACHIEVEMENT_STACK_SLOTS = 4;

    /**
     * The board Y position (% of the board) of the unclaimed-Achievement stack
     * row: a single horizontal row in the Hippodrome, above the race tracks
     * (the red track, TRACK_Y['red'] = 53.42) and below the chariots / the Race
     * Action. Measured against the board art; may need fine-tuning. The slot's
     * X comes from POSITION_X (see unclaimedAchievementPosition).
     */
    public const UNCLAIMED_ACHIEVEMENT_Y = 49.0;

    /**
     * The number of UNCLAIMED Achievement tokens a player still holds in the
     * Hippodrome, given how many they have claimed (on their board,
     * `player_achievements`): the total minus the claimed, floored at 0 (a
     * player who has claimed all 7 has none left unclaimed). This is the count
     * drawn as the stack's number badge (and, when > 0, the reason a stack is
     * drawn at all).
     *
     * @param int $claimed the tokens claimed (0..ACHIEVEMENT_TOKENS_TOTAL); a
     *   value over the total yields 0 unclaimed, a negative value is treated as
     *   0 claimed (so all tokens are unclaimed)
     * @return int the unclaimed count, 0..ACHIEVEMENT_TOKENS_TOTAL
     */
    public static function unclaimedAchievements(int $claimed): int
    {
        // Clamp the result to [0, ACHIEVEMENT_TOKENS_TOTAL]: a claimed over the
        // total yields 0 unclaimed (all claimed), and a negative claimed is
        // treated as 0 claimed (so all tokens are unclaimed, never more than the
        // total). Both are floored at the total / at 0.
        $claimed = max(0, $claimed);
        return max(0, self::ACHIEVEMENT_TOKENS_TOTAL - $claimed);
    }

    /**
     * The board position (% of the board) of the unclaimed-Achievement stack for
     * the Nth player (0-based, by player id ascending, like the wheels): the Nth
     * slot in the single horizontal row. The X reuses POSITION_X[N] (so the row
     * lines up directly above the first N track positions) and the Y is the
     * dedicated UNCLAIMED_ACHIEVEMENT_Y.
     *
     * @param int $playerIndex the 0-based player index (0..ACHIEVEMENT_STACK_SLOTS-1)
     * @return array{x: float, y: float} the % board coordinates of the slot
     * @throws \InvalidArgumentException if $playerIndex is out of range
     *   (0..ACHIEVEMENT_STACK_SLOTS-1)
     */
    public static function unclaimedAchievementPosition(int $playerIndex): array
    {
        if ($playerIndex < 0 || $playerIndex >= self::ACHIEVEMENT_STACK_SLOTS) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Achievement stack index out of range: %d (0-%d)',
                    $playerIndex,
                    self::ACHIEVEMENT_STACK_SLOTS - 1
                )
            );
        }
        return [
            'x' => (float) self::POSITION_X[$playerIndex],
            'y' => (float) self::UNCLAIMED_ACHIEVEMENT_Y,
        ];
    }
}
