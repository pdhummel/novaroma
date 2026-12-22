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
 * EstateTiles.php
 *
 * Single source of truth for the Estate Tiles of Nova Roma — the tiles a player
 * acquires and places on the 3x3 Estate grid (the Production Area) of their
 * Player Board. PlayerBoard owns the grid geometry and column/row labels and the
 * estate_tile table (Game::placeEstateTile / getEstateGrid) records which tile
 * occupies which cell for a given game; THIS class owns the CATALOG — which tiles
 * exist, what kind they are, what effect they have, and how they are drawn.
 *
 * There are two broad types, 30 physical tiles in all (rulebook p.20, the
 * "ESTATE TILE INDEX"), described by 21 distinct designs (14 basic + 7 special;
 * the basic production/conversion designs each exist twice):
 *
 *   - 23 BASIC tiles (img/basic-estate-tiles.png, a 4-col x 6-row sprite, the
 *     last row holding only 3). They fall into three categories:
 *       * 5 ANIMAL tiles (bear, giraffe, owl, cat, monkey) — an end-game
 *         scoring set; an Artisan may be placed on one only if the player has a
 *         Tamer in play.
 *       * 12 PRODUCTION tiles (2 copies each of horse, wood, wine, wheat, stone
 *         and influence) — each time you place an Artisan on one you collect the
 *         depicted bonus (1 of the Good, or 1 Influence).
 *       * 6 CONVERSION tiles (2 copies each of the 3 conversions) — each time you
 *         place an Artisan on one you MAY perform the depicted conversion, once
 *         per placement: pay 1 Coin for 1 Artisan; pay 1 Influence for 1 Good of
 *         your choice; or pay 1 Influence for 2 Coins.
 *   - 7 SPECIAL tiles (img/special-estate-tiles.png, a 4-col x 2-row sprite, the
 *     last row holding only 3): Income (4 Coins), Income (3 Goods of your
 *     choice), Build, Recruit, Hippodrome, Sail and the Lion (an Animal tile
 *     that counts as 2 Animals for end-game set collection). The six single-use
 *     ability tiles (the two Income tiles, Build, Recruit, Hippodrome and Sail)
 *     are SINGLE-USE: after
 *     their effect is resolved the tile is flipped face down (PlayerBoard::
 *     FACING_DOWN). The four action-mimicking ability tiles (Build, Recruit,
 *     Hippodrome, Sail) do NOT count as taking that Forum action when used via an
 *     Estate Tile, so Followers triggered by that action do not activate
 *     (rulebook p.20 note — see ACTION_LIKE_KINDS / mimicsAction).
 *
 * This class is pure data plus pure helpers: it never reads the database or the
 * board (mirroring ForumArea / FollowerCards / Hippodrome). The front end
 * (Game.js) renders each tile verbatim from the data produced here (the sprite
 * sheet + cell, the facing, and the type/category for styling), so the rendered
 * board can never diverge from this model.
 *
 * The sprite cell of each tile is its [col, row] in the sheet (row-major, 0,0 at
 * the top-left), read directly off the source images; the two sheets each leave
 * exactly one cell empty (basic (3,5); special (3,1)) because their last row
 * holds only three tiles.
 *
 * @see \Bga\Games\NovaRoma\PlayerBoard
 * @see \Bga\Games\NovaRoma\Game
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

class EstateTiles
{
    // -------------------------------------------------------------------------
    // Broad types (basic / special).
    // -------------------------------------------------------------------------

    /** A basic estate tile (one of the 23 in img/basic-estate-tiles.png). */
    public const TYPE_BASIC = 'basic';

    /** A special estate tile (one of the 7 in img/special-estate-tiles.png). */
    public const TYPE_SPECIAL = 'special';

    /**
     * The two broad types, in rulebook order. A tile's `broadType` is one of
     * these (asserted in the tests).
     *
     * @var string[]
     */
    public const TYPES = [self::TYPE_BASIC, self::TYPE_SPECIAL];

    // -------------------------------------------------------------------------
    // Tile kinds (the behaviour a tile performs).
    //
    // The `kind` is the discriminator of the effect schema (see the TILES
    // docblock): it tells the engine what the tile does when an Artisan is
    // placed on it. The five single-use special ability kinds are income / build
    // / recruit / hippodrome / sail; the Lion is an animal; the 23 basics are
    // production / conversion / animal.
    // -------------------------------------------------------------------------

    /** Collect the depicted bonus (a Good or Influence) each time an Artisan is placed. */
    public const KIND_PRODUCTION = 'production';

    /** Perform a depicted input->output conversion, once per placement. */
    public const KIND_CONVERSION = 'conversion';

    /** An end-game scoring animal (needs a Tamer in play to host an Artisan). */
    public const KIND_ANIMAL = 'animal';

    /** Single-use: collect the depicted income (Coins, or Goods of your choice). */
    public const KIND_INCOME = 'income';

    /** Single-use: place one of your building blocks in any Nova Roma zone. */
    public const KIND_BUILD = 'build';

    /** Single-use: play a Follower from hand without paying its Coin cost. */
    public const KIND_RECRUIT = 'recruit';

    /** Single-use: advance up to N spaces on a hippodrome track. */
    public const KIND_HIPPODROME = 'hippodrome';

    /** Single-use: spend up to N sail power to move your ship(s). */
    public const KIND_SAIL = 'sail';

    /**
     * The four kinds that mimic a Forum action (Build, Recruit, Hippodrome,
     * Sail). Using one of these via an Estate Tile does NOT count as taking that
     * action, so Followers triggered by the action do not activate (rulebook
     * p.20 note). See mimicsAction().
     *
     * @var string[]
     */
    public const ACTION_LIKE_KINDS = [
        self::KIND_BUILD,
        self::KIND_RECRUIT,
        self::KIND_HIPPODROME,
        self::KIND_SAIL,
    ];

    // -------------------------------------------------------------------------
    // The two sprite sheets.
    // -------------------------------------------------------------------------

    /** The basic-estate-tiles.png sheet (23 tiles, 4 x 6 grid). */
    public const SHEET_BASIC = 'basic';

    /** The special-estate-tiles.png sheet (7 tiles, 4 x 2 grid). */
    public const SHEET_SPECIAL = 'special';

    /** Columns of the basic-estate-tiles.png sprite (a 4-col x 6-row grid). */
    public const BASIC_SPRITE_COLS = 4;

    /** Rows of the basic-estate-tiles.png sprite (a 4-col x 6-row grid). */
    public const BASIC_SPRITE_ROWS = 6;

    /** Columns of the special-estate-tiles.png sprite (a 4-col x 2-row grid). */
    public const SPECIAL_SPRITE_COLS = 4;

    /** Rows of the special-estate-tiles.png sprite (a 4-col x 2-row grid). */
    public const SPECIAL_SPRITE_ROWS = 2;

    // -------------------------------------------------------------------------
    // Rulebook counts (the lifecycle numbers the tests assert).
    // -------------------------------------------------------------------------

    /** Total basic estate tiles (img/basic-estate-tiles.png). */
    public const BASIC_TOTAL = 23;

    /** Total special estate tiles (img/special-estate-tiles.png). */
    public const SPECIAL_TOTAL = 7;

    /** Total estate tiles in the game (BASIC_TOTAL + SPECIAL_TOTAL = 30). */
    public const TOTAL = 30;

    /** Basic animal tiles (bear, giraffe, owl, cat, monkey). */
    public const BASIC_ANIMALS = 5;

    /** Basic production tiles (2 copies each of the 5 goods + influence = 12). */
    public const BASIC_PRODUCTION = 12;

    /** Basic conversion tiles (2 copies each of the 3 conversions = 6). */
    public const BASIC_CONVERSION = 6;

    /**
     * The basic production goods, in sprite order. These are exactly the five
     * tracked goods (PlayerBoard::GOODS) — the sixth production tile (influence)
     * produces Influence, not a Good, and is not in this list.
     *
     * @var string[]
     */
    public const PRODUCTION_GOODS = ['horse', 'wood', 'wine', 'wheat', 'stone'];

    /**
     * All animal tiles in the game (the 5 basic animals + the special Lion). For
     * end-game set collection each basic animal counts as 1 and the Lion counts
     * as 2 (its `value`); see animalTiles().
     */
    public const ANIMAL_TOTAL = 6;

    // -------------------------------------------------------------------------
    // The Upgrade Offer + supply (rulebook setup step 7).
    //
    // At game start the Basic and Special piles are shuffled SEPARATELY and the
    // top tiles of each are shown face up in the Upgrade Offer on the main board
    // (feature H, bottom-right) while the rest form the two face-down supply
    // stacks. OFFER_BASIC / OFFER_SPECIAL are how many are shown per pile; the
    // rest (BASIC_TOTAL - OFFER_BASIC = 19 basic, SPECIAL_TOTAL - OFFER_SPECIAL =
    // 6 special) are the face-down stacks.
    // -------------------------------------------------------------------------

    /** Number of Basic tiles shown face up in the Upgrade Offer (rulebook step 7). */
    public const OFFER_BASIC = 4;

    /** Number of Special tiles shown face up in the Upgrade Offer (rulebook step 7). */
    public const OFFER_SPECIAL = 1;

    /**
     * A tile shown face up in the Upgrade Offer (location = 'offer'). The offer
     * is the 4 Basic + 1 Special face-up tiles a player may take during an
     * Upgrade action.
     */
    public const LOCATION_OFFER = 'offer';

    /**
     * A tile in a face-down supply stack (location = 'stack'). The 19 remaining
     * Basic and 6 remaining Special tiles, drawn from to refill the offer.
     */
    public const LOCATION_STACK = 'stack';

    // -------------------------------------------------------------------------
    // The Upgrade Offer cost (rulebook p.8 step 3: "The cost for each tile is
    // shown above it (free, 1 Coin, or 1 Wine)").
    //
    // The cost is by offer SLOT, not by tile: the two leftmost Basic slots are
    // free, the two rightmost Basic slots cost 1 Coin each, and the single
    // Special slot costs 1 Wine. Because the cost follows the slot, it is a pure
    // function of (broadType, slot) — see offerCost() — and independent of which
    // tile currently sits in the slot (the offer is re-slotted after each take,
    // so a tile's cost can change between the time it is offered and the time it
    // is taken only by the slot it moves to).
    // -------------------------------------------------------------------------

    /** The tile costs nothing (the two leftmost Basic offer slots). */
    public const COST_FREE = 'free';

    /** The tile costs a number of Coins (the two rightmost Basic offer slots). */
    public const COST_COIN = 'coin';

    /** The tile costs a number of Wine (the single Special offer slot). */
    public const COST_WINE = 'wine';

    /** The two rightmost Basic offer slots (slot index >= this) cost a Coin. */
    public const BASIC_COSTLY_SLOT = 2;

    // -------------------------------------------------------------------------
    // The tile catalog (single source of truth).
    // -------------------------------------------------------------------------
    //
    // The catalog is written as a list of DISTINCT DESIGNS (14 basic + 7 special
    // = 21), each expanded by expand() into the physical tiles it represents (a
    // design with 2 copies becomes 2 tiles). A design defines:
    //   - slug:    the DOM id of the (single) tile, or the base of the ids of its
    //              copies (a 2-copy design `slug` yields `slug-0` and `slug-1`).
    //              The scheme is 'estate-<basic|special>-<...>' (lowercase,
    //              hyphenated), mirroring follower-<slug> and chariot-<color>-<n>.
    //   - name:    the human-readable name (stored as tile_name in estate_tile).
    //   - kind:    one of the KIND_* constants (discriminates the effect).
    //   - cells:   the [col, row] sprite cell(s) in the sheet (row-major, 0,0 at
    //              the top-left); one cell per physical copy.
    //   - effect:  the effect descriptor (see the schema below).
    //   - text:    the rulebook ability (p.20), verbatim where it is a special.
    //   - singleUse (optional, default false): the tile is flipped face down
    //              (PlayerBoard::FACING_DOWN) after its effect is resolved. Only
    //              the six single-use special ability tiles set this.
    //
    // EFFECT SCHEMA (a discriminated union on the design's `kind`):
    //   production:   [ 'resource' => 'good'|'influence',
    //                   'good'     => string|null, // the Good; null when resource = 'influence'
    //                   'amount'   => int ]
    //   conversion:   [ 'cost'  => array<string, int>,     // e.g. ['coins' => 1]
    //                   'gain'  => [ 'resource' => 'artisan'|'good'|'coin',
    //                                'amount'   => int,
    //                                'choice'   => bool,   // a Good of your choice
    //                                'good'     => string|null ],
    //                   'uses'  => int ]                  // conversions usable per placement (1)
    //   animal:       [ 'animal' => string,               // e.g. 'lion'
    //                   'value'  => int ]                  // Animals it counts as (1; the Lion = 2)
    //   income:       [ 'resource' => 'coin'|'good',
    //                   'amount'   => int,
    //                   'choice'   => bool ]               // a Good of your choice
    //   build:        [ 'blocks'   => int ]
    //   recruit:      [ 'coinCost' => int ]                // 0: the Follower's Coin cost is waived
    //   hippodrome:   [ 'spaces'   => int ]
    //   sail:         [ 'power'    => int ]

    /**
     * The 14 basic tile designs (23 physical tiles; the production and
     * conversion designs each exist twice). Ordered for readability:
     * animals, then conversions, then production — but the physical order (and
     * the sprite cells) is what matters; expand() lays them out row-major over
     * the 4x6 sprite.
     *
     * @var array<int, array{slug: string, name: string, kind: string, cells: array<int, array{0: int, 1: int}>, effect: array<string, mixed>, text: string, singleUse?: bool}>
     */
    public const BASIC_TILES = [
        // --- Animal tiles (line-art heads on a tan background, each with a paw
        //     print): an end-game scoring set, an Artisan needs a Tamer. ---
        [
            'slug' => 'estate-basic-bear', 'name' => 'Bear', 'kind' => self::KIND_ANIMAL,
            'cells' => [[0, 0]],
            'effect' => ['animal' => 'bear', 'value' => 1],
            'text' => 'Animal: place an Artisan here only if you have a Tamer in play; counts as 1 Animal for end-game scoring.',
        ],
        [
            'slug' => 'estate-basic-giraffe', 'name' => 'Giraffe', 'kind' => self::KIND_ANIMAL,
            'cells' => [[1, 0]],
            'effect' => ['animal' => 'giraffe', 'value' => 1],
            'text' => 'Animal: place an Artisan here only if you have a Tamer in play; counts as 1 Animal for end-game scoring.',
        ],
        [
            'slug' => 'estate-basic-owl', 'name' => 'Owl', 'kind' => self::KIND_ANIMAL,
            'cells' => [[2, 0]],
            'effect' => ['animal' => 'owl', 'value' => 1],
            'text' => 'Animal: place an Artisan here only if you have a Tamer in play; counts as 1 Animal for end-game scoring.',
        ],
        [
            'slug' => 'estate-basic-cat', 'name' => 'Cat', 'kind' => self::KIND_ANIMAL,
            'cells' => [[3, 0]],
            'effect' => ['animal' => 'cat', 'value' => 1],
            'text' => 'Animal: place an Artisan here only if you have a Tamer in play; counts as 1 Animal for end-game scoring.',
        ],
        [
            'slug' => 'estate-basic-monkey', 'name' => 'Monkey', 'kind' => self::KIND_ANIMAL,
            'cells' => [[3, 4]],
            'effect' => ['animal' => 'monkey', 'value' => 1],
            'text' => 'Animal: place an Artisan here only if you have a Tamer in play; counts as 1 Animal for end-game scoring.',
        ],

        // --- Conversion tiles (input crossed out -> output, once per placement). ---
        [
            'slug' => 'estate-basic-coin-to-artisan', 'name' => 'Coin for Artisan', 'kind' => self::KIND_CONVERSION,
            'cells' => [[0, 1], [1, 1]],
            'effect' => ['cost' => ['coins' => 1], 'gain' => ['resource' => 'artisan', 'amount' => 1, 'choice' => false, 'good' => null], 'uses' => 1],
            'text' => 'Conversion (once per placement): pay 1 Coin to gain 1 Artisan.',
        ],
        [
            'slug' => 'estate-basic-influence-to-good', 'name' => 'Influence for Good', 'kind' => self::KIND_CONVERSION,
            'cells' => [[2, 1], [3, 1]],
            'effect' => ['cost' => ['influence' => 1], 'gain' => ['resource' => 'good', 'amount' => 1, 'choice' => true, 'good' => null], 'uses' => 1],
            'text' => 'Conversion (once per placement): pay 1 Influence to gain 1 Good of your choice.',
        ],
        [
            'slug' => 'estate-basic-influence-to-coins', 'name' => 'Influence for Coins', 'kind' => self::KIND_CONVERSION,
            'cells' => [[0, 4], [0, 5]],
            'effect' => ['cost' => ['influence' => 1], 'gain' => ['resource' => 'coin', 'amount' => 2, 'choice' => false, 'good' => null], 'uses' => 1],
            'text' => 'Conversion (once per placement): pay 1 Influence to gain 2 Coins.',
        ],

        // --- Production tiles (collect the depicted bonus each placement). Two
        //     copies of each: the 5 goods + Influence. ---
        [
            'slug' => 'estate-basic-horse', 'name' => 'Horse', 'kind' => self::KIND_PRODUCTION,
            'cells' => [[0, 2], [0, 3]],
            'effect' => ['resource' => 'good', 'good' => 'horse', 'amount' => 1],
            'text' => 'Production: each time you place an Artisan here, collect 1 Horse.',
        ],
        [
            'slug' => 'estate-basic-wood', 'name' => 'Wood', 'kind' => self::KIND_PRODUCTION,
            'cells' => [[1, 2], [1, 3]],
            'effect' => ['resource' => 'good', 'good' => 'wood', 'amount' => 1],
            'text' => 'Production: each time you place an Artisan here, collect 1 Wood.',
        ],
        [
            'slug' => 'estate-basic-wine', 'name' => 'Wine', 'kind' => self::KIND_PRODUCTION,
            'cells' => [[2, 2], [2, 3]],
            'effect' => ['resource' => 'good', 'good' => 'wine', 'amount' => 1],
            'text' => 'Production: each time you place an Artisan here, collect 1 Wine.',
        ],
        [
            'slug' => 'estate-basic-wheat', 'name' => 'Wheat', 'kind' => self::KIND_PRODUCTION,
            'cells' => [[3, 2], [3, 3]],
            'effect' => ['resource' => 'good', 'good' => 'wheat', 'amount' => 1],
            'text' => 'Production: each time you place an Artisan here, collect 1 Wheat.',
        ],
        [
            'slug' => 'estate-basic-stone', 'name' => 'Stone', 'kind' => self::KIND_PRODUCTION,
            'cells' => [[1, 4], [1, 5]],
            'effect' => ['resource' => 'good', 'good' => 'stone', 'amount' => 1],
            'text' => 'Production: each time you place an Artisan here, collect 1 Stone.',
        ],
        [
            'slug' => 'estate-basic-influence', 'name' => 'Influence', 'kind' => self::KIND_PRODUCTION,
            'cells' => [[2, 4], [2, 5]],
            'effect' => ['resource' => 'influence', 'good' => null, 'amount' => 1],
            'text' => 'Production: each time you place an Artisan here, collect 1 Influence.',
        ],
    ];

    /**
     * The 7 special tile designs (7 physical tiles, one copy each). Ordered for
     * readability; expand() lays them out over the 4x2 sprite. The six
     * single-use ability tiles (the two Income tiles, Build, Recruit, Hippodrome
     * and Sail) are flipped face down after use; the Lion is a permanent animal
     * (value 2).
     *
     * @var array<int, array{slug: string, name: string, kind: string, cells: array<int, array{0: int, 1: int}>, effect: array<string, mixed>, text: string, singleUse?: bool}>
     */
    public const SPECIAL_TILES = [
        [
            'slug' => 'estate-special-income-coins', 'name' => 'Income: 4 Coins', 'kind' => self::KIND_INCOME, 'singleUse' => true,
            'cells' => [[0, 0]],
            'effect' => ['resource' => 'coin', 'amount' => 4, 'choice' => false],
            'text' => 'Single-use: when you place an Artisan here, collect 4 Coins, then flip it face down.',
        ],
        [
            'slug' => 'estate-special-income-goods', 'name' => 'Income: 3 Goods', 'kind' => self::KIND_INCOME, 'singleUse' => true,
            'cells' => [[1, 1]],
            'effect' => ['resource' => 'good', 'amount' => 3, 'choice' => true],
            'text' => 'Single-use: when you place an Artisan here, collect any 3 Goods of your choice, then flip it face down.',
        ],
        [
            'slug' => 'estate-special-build', 'name' => 'Build', 'kind' => self::KIND_BUILD, 'singleUse' => true,
            'cells' => [[1, 0]],
            'effect' => ['blocks' => 1],
            'text' => 'Single-use: when you place an Artisan here, place 1 building block of your color in any Nova Roma Zone. Do not complete a Build Contract; collect Build rewards as usual. Then flip it face down. Does not count as taking the Build action.',
        ],
        [
            'slug' => 'estate-special-recruit', 'name' => 'Recruit', 'kind' => self::KIND_RECRUIT, 'singleUse' => true,
            'cells' => [[2, 0]],
            'effect' => ['coinCost' => 0],
            'text' => 'Single-use: when you place an Artisan here, play a Follower card from your hand without paying its Coin cost (you still pay any applicable Influence cost), then flip it face down. Does not count as taking the Recruit action.',
        ],
        [
            'slug' => 'estate-special-hippodrome', 'name' => 'Hippodrome', 'kind' => self::KIND_HIPPODROME, 'singleUse' => true,
            'cells' => [[3, 0]],
            'effect' => ['spaces' => 2],
            'text' => 'Single-use: when you place an Artisan here, advance up to 2 spaces on a hippodrome track. You may not spend an Artisan to boost this movement; you still pay any Horse costs and collect rewards as usual. Then flip it face down. Does not count as taking the Race action.',
        ],
        [
            'slug' => 'estate-special-sail', 'name' => 'Sail', 'kind' => self::KIND_SAIL, 'singleUse' => true,
            'cells' => [[0, 1]],
            'effect' => ['power' => 2],
            'text' => 'Single-use: when you place an Artisan here, spend up to 2 sail power to move your ship(s). Do not complete a Shipping Contract; collect Harbor bonuses as usual. Then flip it face down. Does not count as taking the Sail action.',
        ],
        [
            'slug' => 'estate-special-lion', 'name' => 'Lion', 'kind' => self::KIND_ANIMAL,
            'cells' => [[2, 1]],
            'effect' => ['animal' => 'lion', 'value' => 2],
            'text' => 'Animal: counts as 2 Animals for end-game set collection; otherwise functions like any Animal tile (an Artisan may be placed here only if you have a Tamer in play).',
        ],
    ];

    // -------------------------------------------------------------------------
    // The expanded inventory (one entry per physical tile).
    // -------------------------------------------------------------------------

    /**
     * Expand the two design lists into the full physical inventory: 23 basic +
     * 7 special = 30 tiles, each with a unique DOM id and its own sprite cell.
     *
     * A design with a single cell keeps its `slug` as the id; a design with N
     * cells (a tile that exists N times, e.g. the two Horse tiles) yields ids
     * `slug-0` .. `slug-(N-1)`. The `copy` field is the 0-based index within the
     * design (0 for a single tile), so the colour/identity of an identical
     * looking pair can still be tracked individually (like Hippodrome's
     * per-colour chariot index).
     *
     * @return array<int, array{
     *   id: string, name: string, broadType: string, kind: string, singleUse: bool,
     *   effect: array<string, mixed>, text: string, copy: int,
     *   sprite: string, spriteCol: int, spriteRow: int}>
     */
    public static function tiles(): array
    {
        $tiles = [];
        foreach (self::BASIC_TILES as $design) {
            $tiles = array_merge($tiles, self::expand($design, self::TYPE_BASIC));
        }
        foreach (self::SPECIAL_TILES as $design) {
            $tiles = array_merge($tiles, self::expand($design, self::TYPE_SPECIAL));
        }
        return $tiles;
    }

    /**
     * Expand one design into its physical tiles (one per sprite cell).
     *
     * @param array{slug: string, name: string, kind: string, cells: array<int, array{0: int, 1: int}>, effect: array<string, mixed>, text: string, singleUse?: bool} $design
     * @param string $broadType one of TYPES (selects the sprite sheet)
     * @return array<int, array{id: string, name: string, broadType: string, kind: string, singleUse: bool, effect: array<string, mixed>, text: string, copy: int, sprite: string, spriteCol: int, spriteRow: int}>
     */
    private static function expand(array $design, string $broadType): array
    {
        $cells = $design['cells'];
        $count = count($cells);
        $sprite = $broadType === self::TYPE_BASIC ? self::SHEET_BASIC : self::SHEET_SPECIAL;
        $singleUse = !empty($design['singleUse']);

        $out = [];
        foreach ($cells as $i => $cell) {
            [$col, $row] = $cell;
            // A single-copy tile keeps its slug; a multi-copy tile gets an index.
            $id = $count === 1 ? $design['slug'] : $design['slug'] . '-' . $i;
            $out[] = [
                'id'        => $id,
                'name'      => (string) $design['name'],
                'broadType' => $broadType,
                'kind'      => (string) $design['kind'],
                'singleUse' => $singleUse,
                'effect'    => $design['effect'],
                'text'      => (string) $design['text'],
                'copy'      => $i,
                'sprite'    => $sprite,
                'spriteCol' => (int) $col,
                'spriteRow' => (int) $row,
            ];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Lookup helpers.
    // -------------------------------------------------------------------------

    /**
     * All tiles keyed by DOM id, for O(1) lookup. The keys are the tile ids and
     * the values are the full tile definitions (copied, not references).
     *
     * @return array<string, array{id: string, name: string, broadType: string, kind: string, singleUse: bool, effect: array<string, mixed>, text: string, copy: int, sprite: string, spriteCol: int, spriteRow: int}>
     */
    public static function tilesById(): array
    {
        $map = [];
        foreach (self::tiles() as $tile) {
            $map[$tile['id']] = $tile;
        }
        return $map;
    }

    /**
     * The full definition of the tile with the given DOM id, or null if unknown.
     *
     * @return array{id: string, name: string, broadType: string, kind: string, singleUse: bool, effect: array<string, mixed>, text: string, copy: int, sprite: string, spriteCol: int, spriteRow: int}|null
     */
    public static function byId(string $id): ?array
    {
        return self::tilesById()[$id] ?? null;
    }

    /**
     * Whether $id is a known estate tile id.
     */
    public static function isValidId(string $id): bool
    {
        return self::byId($id) !== null;
    }

    /**
     * The tiles of a given broad type (basic / special), in catalog order.
     *
     * @param string $broadType one of TYPES
     * @return array<int, array>
     */
    public static function byBroadType(string $broadType): array
    {
        return array_values(array_filter(
            self::tiles(),
            static fn (array $t): bool => $t['broadType'] === $broadType
        ));
    }

    /**
     * The tiles of a given kind (one of the KIND_* constants), in catalog order.
     *
     * @param string $kind e.g. self::KIND_PRODUCTION
     * @return array<int, array>
     */
    public static function byKind(string $kind): array
    {
        return array_values(array_filter(
            self::tiles(),
            static fn (array $t): bool => $t['kind'] === $kind
        ));
    }

    /** The 12 basic production tiles (2 each of the 5 goods + influence). */
    public static function productionTiles(): array
    {
        return self::byKind(self::KIND_PRODUCTION);
    }

    /** The 6 basic conversion tiles (2 each of the 3 conversions). */
    public static function conversionTiles(): array
    {
        return self::byKind(self::KIND_CONVERSION);
    }

    /**
     * All 6 animal tiles (the 5 basic animals + the special Lion), each carrying
     * its `value` (1 for the basics, 2 for the Lion). This is the single source
     * of truth for end-game set-collection scoring (the Veterinarian Follower
     * scores "1 + 1 per Animal Tile"; the Lion counts as 2).
     *
     * @return array<int, array>
     */
    public static function animalTiles(): array
    {
        return self::byKind(self::KIND_ANIMAL);
    }

    /** The 7 special tiles, in catalog order. */
    public static function specialTiles(): array
    {
        return self::byBroadType(self::TYPE_SPECIAL);
    }

    /**
     * The 6 single-use tiles (the two Income tiles, Build, Recruit, Hippodrome
     * and Sail): the ones flipped face down (PlayerBoard::FACING_DOWN) after
     * their effect is resolved. The Lion (an animal) and every basic tile are NOT
     * single-use.
     *
     * @return array<int, array>
     */
    public static function singleUseTiles(): array
    {
        return array_values(array_filter(
            self::tiles(),
            static fn (array $t): bool => $t['singleUse']
        ));
    }

    /**
     * Whether an Artisan may be placed on the tile only if the player has a Tamer
     * in play (rulebook p.20): exactly the animal tiles (the 5 basics + the
     * Lion).
     *
     * @param string $id the tile id
     * @return bool true if the tile is an animal tile that needs a Tamer
     */
    public static function requiresTamer(string $id): bool
    {
        $tile = self::byId($id);
        return $tile !== null && $tile['kind'] === self::KIND_ANIMAL;
    }

    /**
     * Whether using the tile mimics a Forum action (Build, Recruit, Hippodrome,
     * Sail). Using such a tile via the Estate does NOT count as taking that
     * action, so Followers triggered by it do not activate (rulebook p.20 note).
     *
     * @param string $id the tile id
     * @return bool true for the four action-mimicking special tiles
     */
    public static function mimicsAction(string $id): bool
    {
        $tile = self::byId($id);
        return $tile !== null && in_array($tile['kind'], self::ACTION_LIKE_KINDS, true);
    }

    // -------------------------------------------------------------------------
    // Sprite -> CSS background-position (the front/back shared contract).
    // -------------------------------------------------------------------------

    /**
     * The [columns, rows] of a sprite sheet.
     *
     * @param string $sheet one of SHEET_BASIC / SHEET_SPECIAL
     * @return array{0: int, 1: int} [cols, rows]
     * @throws \InvalidArgumentException if the sheet is unknown
     */
    public static function spriteDims(string $sheet): array
    {
        return match ($sheet) {
            self::SHEET_BASIC   => [self::BASIC_SPRITE_COLS, self::BASIC_SPRITE_ROWS],
            self::SHEET_SPECIAL => [self::SPECIAL_SPRITE_COLS, self::SPECIAL_SPRITE_ROWS],
            default             => throw new \InvalidArgumentException(sprintf('Unknown estate-tile sprite sheet: %s', $sheet)),
        };
    }

    /**
     * Compute the CSS background-position (%) for a sprite cell on a sheet.
     *
     * The sheet has SPRITE_COLS columns and SPRITE_ROWS rows. Each visible tile
     * is one cell of that grid, sized on the front end with
     * `background-size: <cols*100>% <rows*100>%` (basic = 400% 600%, special =
     * 400% 200%). CSS background-position aligns a percentage point of the image
     * with the matching percentage point of the element, so to show column C of N
     * columns we use C * 100 / (N - 1) (and likewise for the row).
     *
     * @param int $col sprite column (0-based)
     * @param int $row sprite row (0-based)
     * @param string $sheet the sheet (SHEET_BASIC default, or SHEET_SPECIAL)
     * @return array{x: float, y: float} percentage positions, e.g. ['x' => 50.0, 'y' => 33.33]
     * @throws \InvalidArgumentException if the sheet is unknown or the cell is outside it
     */
    public static function spritePosition(int $col, int $row, string $sheet = self::SHEET_BASIC): array
    {
        [$cols, $rows] = self::spriteDims($sheet);
        if ($col < 0 || $col >= $cols || $row < 0 || $row >= $rows) {
            throw new \InvalidArgumentException(
                sprintf('Estate-tile sprite position out of range on %s: (%d, %d)', $sheet, $col, $row)
            );
        }
        $x = round($col * 100 / ($cols - 1), 2);
        $y = round($row * 100 / ($rows - 1), 2);

        return ['x' => $x, 'y' => $y];
    }

    /**
     * The image path of a sheet (the face-up tiles), relative to the module.
     *
     * @param string $sheet one of SHEET_BASIC / SHEET_SPECIAL
     * @return string e.g. 'img/basic-estate-tiles.png'
     * @throws \InvalidArgumentException if the sheet is unknown
     */
    public static function sheetImage(string $sheet): string
    {
        $name = match ($sheet) {
            self::SHEET_BASIC   => 'basic-estate-tiles.png',
            self::SHEET_SPECIAL => 'special-estate-tiles.png',
            default             => throw new \InvalidArgumentException(sprintf('Unknown estate-tile sprite sheet: %s', $sheet)),
        };
        return 'img/' . $name;
    }

    /**
     * The image path of a sheet's back (the face-down single-use tile), relative
     * to the module.
     *
     * @param string $sheet one of SHEET_BASIC / SHEET_SPECIAL
     * @return string e.g. 'img/basic-estate-tile-back.png'
     * @throws \InvalidArgumentException if the sheet is unknown
     */
    public static function backImage(string $sheet): string
    {
        $name = match ($sheet) {
            self::SHEET_BASIC   => 'basic-estate-tile-back.png',
            self::SHEET_SPECIAL => 'special-estate-tile-back.png',
            default             => throw new \InvalidArgumentException(sprintf('Unknown estate-tile sprite sheet: %s', $sheet)),
        };
        return 'img/' . $name;
    }

    /**
     * The render data the front end needs to draw a single tile: its id/name and
     * broad type + kind (for styling), the facing, the sprite sheet + cell and
     * the precomputed background-position. This is the pure-data half of the
     * future front-end render (the estate_tile table supplies the cell and facing
     * per game; this supplies the art), so the DOM can never diverge from this
     * model (mirroring the follower/chariot projections).
     *
     * @param string $id the tile id
     * @return array{
     *   id: string, name: string, broadType: string, kind: string, singleUse: bool,
     *   effect: array<string, mixed>, text: string,
     *   sprite: string, image: string, backImage: string,
     *   spriteCol: int, spriteRow: int, bgPosX: float, bgPosY: float}
     * @throws \RuntimeException if the id is unknown
     */
    public static function frontEndTile(string $id): array
    {
        $tile = self::byId($id);
        if ($tile === null) {
            throw new \RuntimeException(sprintf('Unknown estate-tile id: %s', $id));
        }
        $sprite = self::spritePosition((int) $tile['spriteCol'], (int) $tile['spriteRow'], (string) $tile['sprite']);
        return [
            'id'        => (string) $tile['id'],
            'name'      => (string) $tile['name'],
            'broadType' => (string) $tile['broadType'],
            'kind'      => (string) $tile['kind'],
            'singleUse' => (bool) $tile['singleUse'],
            'effect'    => $tile['effect'],
            'text'      => (string) $tile['text'],
            'sprite'    => (string) $tile['sprite'],
            'image'     => self::sheetImage((string) $tile['sprite']),
            'backImage' => self::backImage((string) $tile['sprite']),
            'spriteCol' => (int) $tile['spriteCol'],
            'spriteRow' => (int) $tile['spriteRow'],
            'bgPosX'    => (float) $sprite['x'],
            'bgPosY'    => (float) $sprite['y'],
        ];
    }

    // -------------------------------------------------------------------------
    // The Upgrade Offer + supply placement (rulebook setup step 7).
    //
    // Pure functions (no DB, mirroring FollowerCards): they turn a shuffled order
    // of each pile into the per-tile placement the front end renders, and the SQL
    // VALUES list Game::setupEstateTiles folds into one INSERT. The shuffle itself
    // is random (randomBasicOrder / randomSpecialOrder); the placement and INSERT
    // builders are deterministic from a given order, so the tests can pin a fixed
    // order (the same split as FollowerCards::buildRandomFollowerOrder vs
    // ::followerDeckPlacement).
    // -------------------------------------------------------------------------

    /**
     * Shuffle the ids of the 23 Basic tiles (a random order, top first). The top
     * OFFER_BASIC of the returned order become the face-up Basic offer; the rest
     * are the Basic supply stack. Mirrors FollowerCards::buildRandomFollowerOrder.
     *
     * @return array<int, string> the 23 basic tile ids, shuffled
     */
    public static function randomBasicOrder(): array
    {
        $ids = array_map(
            static fn (array $t): string => (string) $t['id'],
            self::byBroadType(self::TYPE_BASIC)
        );
        shuffle($ids);
        return $ids;
    }

    /**
     * Shuffle the ids of the 7 Special tiles (a random order, top first). The top
     * OFFER_SPECIAL of the returned order becomes the face-up Special offer; the
     * rest are the Special supply stack. Mirrors randomBasicOrder.
     *
     * @return array<int, string> the 7 special tile ids, shuffled
     */
    public static function randomSpecialOrder(): array
    {
        $ids = array_map(
            static fn (array $t): string => (string) $t['id'],
            self::byBroadType(self::TYPE_SPECIAL)
        );
        shuffle($ids);
        return $ids;
    }

    /**
     * Build the full estate-tile supply placement (rulebook setup step 7): from
     * each shuffled pile the top tiles are the face-up Upgrade Offer and the rest
     * form the face-down supply stack. One entry per tile (30 total, basic pile
     * first then special), each carrying its broad type, its order within the
     * shuffled pile (supplyPosition, 0 = top), its identity + kind + single-use
     * flag, its facing (face-up for an offer tile, face-down for a stack tile),
     * its location (LOCATION_OFFER / LOCATION_STACK), its offer slot (locationArg,
     * 0-3 for the basic offer, 0 for the special offer, 0 in a stack), and the
     * sprite cell (bgPosX/bgPosY from frontEndTile).
     *
     * It is a pure function (no DB): given the two shuffled orders (top first, so
     * the list index IS the supplyPosition), it returns the placement. The caller
     * (Game::setupEstateTiles) folds this into the estate_tile_supply INSERT, so
     * the whole initial supply state (offer + both stacks) is one atomic write.
     *
     * @param array<int, string> $basicOrder  shuffled basic tile ids, top first
     * @param array<int, string> $specialOrder shuffled special tile ids, top first
     * @return array<int, array{
     *   broadType: string, supplyPosition: int, id: string, name: string,
     *   kind: string, singleUse: bool, facing: int, location: string,
     *   locationArg: int, bgPosX: float, bgPosY: float}>
     */
    public static function supplyPlacement(array $basicOrder, array $specialOrder): array
    {
        // Facing values are literal here (0 = face-up, 1 = face-down), matching
        // PlayerBoard::FACING_UP / FACING_DOWN; kept as literals so this class
        // stays free of a PlayerBoard dependency (its unit test loads it alone).
        $placement = [];
        $placement = array_merge(
            $placement,
            self::pilePlacement(self::TYPE_BASIC, $basicOrder, self::OFFER_BASIC, 0, 1)
        );
        $placement = array_merge(
            $placement,
            self::pilePlacement(self::TYPE_SPECIAL, $specialOrder, self::OFFER_SPECIAL, 0, 1)
        );
        return $placement;
    }

    /**
     * Place one shuffled pile (basic or special): the top $offerCount tiles are
     * the face-up offer (LOCATION_OFFER, facing face-up, locationArg = their 0-
     * based slot within the offer), the rest are the face-down supply stack
     * (LOCATION_STACK, facing face-down, locationArg 0).
     *
     * @param string $broadType one of TYPES (selects the pile + its sprite sheet)
     * @param array<int, string> $order shuffled tile ids, top first
     * @param int $offerCount how many top tiles are the face-up offer (OFFER_BASIC
     *   or OFFER_SPECIAL)
     * @param int $facingUp the facing value for an offer tile (0 = face-up)
     * @param int $facingDown the facing value for a stack tile (1 = face-down)
     * @return array<int, array{broadType: string, supplyPosition: int, id: string, name: string, kind: string, singleUse: bool, facing: int, location: string, locationArg: int, bgPosX: float, bgPosY: float}>
     */
    private static function pilePlacement(
        string $broadType,
        array $order,
        int $offerCount,
        int $facingUp,
        int $facingDown
    ): array {
        $tilesById = self::tilesById();
        $out = [];
        $position = 0;
        foreach ($order as $id) {
            $id = (string) $id;
            $tile = $tilesById[$id] ?? null;
            if ($tile === null) {
                throw new \RuntimeException(sprintf('Unknown estate-tile id in supply: %s', $id));
            }
            $isOffer = $position < $offerCount;
            $fe = self::frontEndTile($id);
            $out[] = [
                'broadType'      => $broadType,
                'supplyPosition' => $position,
                'id'             => $id,
                'name'           => (string) $tile['name'],
                'kind'           => (string) $tile['kind'],
                'singleUse'      => (bool) $tile['singleUse'],
                'facing'         => $isOffer ? $facingUp : $facingDown,
                'location'       => $isOffer ? self::LOCATION_OFFER : self::LOCATION_STACK,
                'locationArg'    => $isOffer ? $position : 0,
                'bgPosX'         => (float) $fe['bgPosX'],
                'bgPosY'         => (float) $fe['bgPosY'],
            ];
            $position++;
        }
        return $out;
    }

    /**
     * Build the SQL VALUES list for the `estate_tile_supply` table from a supply
     * placement (supplyPlacement): one 11-field tuple per tile, in pile order
     * (basic pile first, then special pile).
     *
     * Column order MUST match the INSERT in Game::setupEstateTiles():
     *   supply_position, broad_type, tile_id_str, tile_name, kind, single_use,
     *   facing, location, location_arg, bg_pos_x, bg_pos_y
     *
     * @param array<int, array{broadType: string, supplyPosition: int, id: string, name: string, kind: string, singleUse: bool, facing: int, location: string, locationArg: int, bgPosX: float, bgPosY: float}> $placement
     * @return string e.g. "(0,'basic','estate-basic-bear','Bear','animal',0,0,'offer',0,0,0),(...)"
     */
    public static function buildSupplyInsertValues(array $placement): string
    {
        $values = [];
        foreach ($placement as $p) {
            $values[] = sprintf(
                "(%d, '%s', '%s', '%s', '%s', %d, %d, '%s', %d, %s, %s)",
                (int) $p['supplyPosition'],
                (string) $p['broadType'],
                addslashes((string) $p['id']),
                addslashes((string) $p['name']),
                (string) $p['kind'],
                $p['singleUse'] ? 1 : 0,
                (int) $p['facing'],
                (string) $p['location'],
                (int) $p['locationArg'],
                self::num((float) $p['bgPosX']),
                self::num((float) $p['bgPosY']),
            );
        }
        return implode(',', $values);
    }

    /**
     * Format a float without trailing zeros (33.3333 not 33.33330000000001).
     */
    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        return $s === '' ? '0' : $s;
    }

    // -------------------------------------------------------------------------
    // The Upgrade Offer cost (rulebook p.8 step 3).
    // -------------------------------------------------------------------------

    /**
     * The cost of taking the offer tile in the given slot (rulebook p.8 step 3:
     * "The cost for each tile is shown above it (free, 1 Coin, or 1 Wine)").
     *
     *   - Basic offer: the two leftmost slots (0, 1) are FREE; the two rightmost
     *     slots (2, 3) cost 1 Coin each.
     *   - Special offer: the single slot (0) costs 1 Wine.
     *
     * The cost follows the SLOT (not the tile): when a tile is taken the rest
     * slide left and a new one is drawn into the emptied slot, so a given tile's
     * cost is whatever its current slot costs. This is the single source of truth
     * for the take cost (Game::takeEstateTileFromOffer / UpgradeAction::
     * actTakeEstateTile read it to validate and pay).
     *
     * @param string $broadType one of TYPES (basic / special)
     * @param int    $slot      the offer slot (location_arg): 0-3 for basic, 0
     *                          for special
     * @return array{kind: string, amount: int} the cost — `kind` is one of
     *   COST_FREE / COST_COIN / COST_WINE and `amount` the number of that resource
     *   (0 for free, 1 for a Coin or a Wine)
     * @throws \InvalidArgumentException if the broad type is unknown
     */
    public static function offerCost(string $broadType, int $slot): array
    {
        if ($broadType === self::TYPE_SPECIAL) {
            return ['kind' => self::COST_WINE, 'amount' => 1];
        }
        if ($broadType !== self::TYPE_BASIC) {
            throw new \InvalidArgumentException(sprintf('Unknown estate broad type: %s', $broadType));
        }
        // Basic: the two rightmost slots (2, 3) cost a Coin; the rest are free.
        if ($slot >= self::BASIC_COSTLY_SLOT) {
            return ['kind' => self::COST_COIN, 'amount' => 1];
        }
        return ['kind' => self::COST_FREE, 'amount' => 0];
    }

    /**
     * Whether a take cost is free (no resource to pay). Convenience for callers
     * that only need the yes/no (see offerCost for the full cost).
     *
     * @param string $broadType one of TYPES
     * @param int    $slot      the offer slot
     * @return bool true when the slot costs nothing
     */
    public static function offerCostIsFree(string $broadType, int $slot): bool
    {
        return self::offerCost($broadType, $slot)['kind'] === self::COST_FREE;
    }
}
