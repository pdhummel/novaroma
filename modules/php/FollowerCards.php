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
 * FollowerCards.php
 *
 * Single source of truth for the 40 Follower Cards of Nova Roma.
 *
 * A Follower Card has a name, a reward TYPE, a cell in the
 * img/follower-cards.jpg sprite, and an EFFECT. This class owns:
 *
 *   - the 3 reward types (End-Game, Once-Per-Round, Permanent);
 *   - the 40 cards (name, DOM id, type, sprite cell, effect, rulebook text);
 *   - the sprite -> CSS background-position formula (shared with the front end);
 *   - the rulebook counts (40 cards, 4 in the offer, 2 dealt at start, 6 in hand
 *     max, 7 in the Follower Row max);
 *   - the deck-shuffle generator and the DB insert builder.
 *
 * The front end (Game.js) renders the card faces/backs verbatim from the data
 * produced here (the card's sprite cell + the back image), so the rendered board
 * can never diverge from this model — mirroring ForumArea for the Forum Area and
 * PlayerBoard for the per-player board.
 *
 * The EFFECT schema (see the CARDS docblock) is a small discriminated union that
 * the later Recruit action, the per-action power calculation and the End-Game
 * scoring switch on. It is intentionally data-only: this class never reads the
 * database or the board — it is pure data plus pure helpers.
 *
 * Source of truth for the rules: the rulebook "FOLLOWER CARD INDEX" (pp.18-19);
 * the card faces/backs are img/follower-cards.jpg (faces) and
 * img/follower-card-back.png (back).
 *
 * @see \Bga\Games\NovaRoma\ForumArea
 * @see \Bga\Games\NovaRoma\PlayerBoard
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

class FollowerCards
{
    // -------------------------------------------------------------------------
    // Reward types (the corner symbol on each card face).
    // -------------------------------------------------------------------------

    /**
     * End-Game card: the corner shows an hourglass. Scores Victory Points at the
     * end of the game according to its effect (a metric, or a threshold).
     */
    public const TYPE_END_GAME = 'end_game';

    /**
     * Once-Per-Round card: the corner shows a "1x" symbol. May be activated at
     * most once per round when its trigger action is taken, then flips face-down
     * (ready for the next round). It has an effect and may have a cost.
     */
    public const TYPE_ONCE_PER_ROUND = 'once_per_round';

    /**
     * Permanent card: the corner shows an infinity (∞) symbol. Stays active for
     * the whole game and may be activated every time its trigger action is taken.
     */
    public const TYPE_PERMANENT = 'permanent';

    /**
     * The three reward types, in rulebook order. Used by the type helpers and
     * asserted in the tests.
     *
     * @var string[]
     */
    public const TYPES = [self::TYPE_END_GAME, self::TYPE_ONCE_PER_ROUND, self::TYPE_PERMANENT];

    // -------------------------------------------------------------------------
    // The sprite (img/follower-cards.jpg).
    // -------------------------------------------------------------------------

    /**
     * The follower-cards sprite is a 9-column x 5-row grid (45 cells). Only 40
     * are used: the first four rows are full (9 each) and the last row holds the
     * remaining 4 (columns 0-3); columns 4-8 of row 4 are unused. See CARDS.
     */
    public const SPRITE_COLS = 9;

    public const SPRITE_ROWS = 5;

    // -------------------------------------------------------------------------
    // Rulebook counts (the lifecycle numbers the deck mechanics use).
    // -------------------------------------------------------------------------

    /** Total Follower Cards in the game (and in the sprite). */
    public const TOTAL = 40;

    /** Cards face up in the Follower Offer at any time (rulebook p.3 / p.15). */
    public const OFFER_SIZE = 4;

    /** Follower Cards each player is dealt at game start (rulebook setup 18). */
    public const START_IN_HAND = 2;

    /** Maximum Follower Cards a player may hold in hand (rulebook p.9 step 3). */
    public const HAND_MAX = 6;

    /**
     * Maximum Follower Cards a player may have played in the Follower Row at once
     * (rulebook p.9 step 2; an 8th requires discarding a played Follower).
     */
    public const ROW_MAX = 7;

    /**
     * The 1-based ordinal of the Follower Card from which the +1 Influence play
     * cost begins (rulebook p.9 step 2: "Starting with your 4th Follower Card,
     * you must pay an additional cost of 1 Influence each time you play a new
     * Follower"). The 4th card — and every card after it — costs the extra
     * Influence, even when the play was otherwise free (power 3); the 3rd card is
     * the last free one. See playInfluenceCost().
     */
    public const PLAY_COST_INFLUENCE_FROM = 4;

    // -------------------------------------------------------------------------
    // Action triggers (the action a card is activated by).
    // -------------------------------------------------------------------------
    //
    // These are the 8 Forum action names (lower-cased) and MUST match the
    // `action_name` values in ForumArea::TILES. A card's `trigger` is one of
    // these (or null for a card that is not action-triggered, e.g. the Tamer).

    public const ACTION_TRADE   = 'trade';
    public const ACTION_UPGRADE = 'upgrade';
    public const ACTION_PETITION = 'petition';
    public const ACTION_RECRUIT = 'recruit';
    public const ACTION_SAIL    = 'sail';
    public const ACTION_BUILD   = 'build';
    public const ACTION_RACE    = 'race';
    public const ACTION_PRODUCE = 'produce';

    /**
     * The 8 action triggers, in rulebook action order. The `trigger` of a
     * triggered card is always one of these (asserted in the tests).
     *
     * @var string[]
     */
    public const ACTIONS = [
        self::ACTION_TRADE,
        self::ACTION_UPGRADE,
        self::ACTION_PETITION,
        self::ACTION_RECRUIT,
        self::ACTION_SAIL,
        self::ACTION_BUILD,
        self::ACTION_RACE,
        self::ACTION_PRODUCE,
    ];

    // -------------------------------------------------------------------------
    // Named follower ids (a specific card the rules reference by name rather than
    // by trigger — the others are addressed by their trigger action above).
    // -------------------------------------------------------------------------

    /**
     * The DOM id of the Tamer card (rulebook p.13 / p.20): the ONLY card that
     * lets a player place an Artisan on an Animal Estate Tile (Game::hasTamerInRow
     * checks for it). It is a Permanent (∞) card with no action trigger
     * (effect['trigger'] = null — see EFFECT_ALLOW_ANIMAL_ARTISAN).
     */
    public const FOLLOWER_TAMER_ID = 'follower-tamer';

    // -------------------------------------------------------------------------
    // End-Game scoring metrics (the thing an End-Game card counts).
    // -------------------------------------------------------------------------
    //
    // The goods (wood/wine/wheat/stone/horse) share their names with
    // PlayerBoard::GOODS so a good metric and the resource tracker line up.

    public const METRIC_WOOD        = 'wood';
    public const METRIC_WINE        = 'wine';
    public const METRIC_WHEAT       = 'wheat';
    public const METRIC_STONE       = 'stone';
    public const METRIC_HORSE       = 'horse';
    public const METRIC_COINS       = 'coins';
    public const METRIC_INFLUENCE   = 'influence';
    public const METRIC_ESTATE_TILES = 'estate_tiles';
    public const METRIC_ANIMAL_TILES = 'animal_tiles';
    public const METRIC_FOLLOWER_ROW = 'follower_row';
    public const METRIC_BUILDING_CONTRACTS = 'building_contracts';
    public const METRIC_SHIPPING_CONTRACTS = 'shipping_contracts';
    public const METRIC_HIPPODROME_STEPS = 'hippodrome_steps';

    /**
     * The goods, as End-Game metrics (a subset of PlayerBoard::GOODS in the same
     * order). Convenience for the "1 + 1 per <good>" End-Game cards.
     *
     * @var string[]
     */
    public const METRIC_GOODS = [
        self::METRIC_WOOD,
        self::METRIC_WINE,
        self::METRIC_WHEAT,
        self::METRIC_STONE,
        self::METRIC_HORSE,
    ];

    // -------------------------------------------------------------------------
    // Effect kinds (the discriminated-union `kind` of an effect).
    // -------------------------------------------------------------------------

    /** "+N power for the triggering action" (N = args['amount']). */
    public const EFFECT_GAIN_POWER = 'gain_power';

    /** "Gain N Coins" (N = args['amount']). */
    public const EFFECT_GAIN_COIN = 'gain_coin';

    /** "Gain N Influence" (N = args['amount']). */
    public const EFFECT_GAIN_INFLUENCE = 'gain_influence';

    /** "Gain N of a specific Good" (args['good'], args['amount']). */
    public const EFFECT_GAIN_GOOD = 'gain_good';

    /** "Gain N Good of your choice" (args['amount']). */
    public const EFFECT_GAIN_GOOD_CHOICE = 'gain_good_choice';

    /**
     * "Place 1 of your available Artisans in the Production Area" (args['source']).
     * Used by the pay-1-coin cards; the cost lives in effect['cost'].
     */
    public const EFFECT_PLACE_ARTISAN = 'place_artisan';

    /** "You do not have to pay Artisan costs on a Building Contract" (Physician). */
    public const EFFECT_WAIVE_ARTISAN_COST = 'waive_artisan_cost';

    /**
     * "You may place Artisans on Animal Tiles; when you do, gain N Coins" (Tamer).
     * This card is not action-triggered (trigger = null).
     */
    public const EFFECT_ALLOW_ANIMAL_ARTISAN = 'allow_animal_artisan';

    /**
     * End-Game: "base + per * floor(metric / divisor)" VP
     * (args: base, per, metric, divisor, round).
     */
    public const EFFECT_END_GAME_PER = 'end_game_per';

    /**
     * End-Game: "award VP if metric >= min" (args: metric, min, award).
     */
    public const EFFECT_END_GAME_THRESHOLD = 'end_game_threshold';

    // -------------------------------------------------------------------------
    // The 40 Follower Cards (single source of truth).
    // -------------------------------------------------------------------------
    //
    // The list is ordered row-major over the sprite: row 0 (spriteRow 0) columns
    // 0-8, then row 1, ... , then row 4 columns 0-3. `spriteCol`/`spriteRow`
    // give each card's cell in img/follower-cards.jpg (a 9x5 grid, 40 used).
    //
    // Each card:
    //   - id:       DOM id used by the front end ('follower-' + slug of the name)
    //   - name:     the rulebook name
    //   - type:     one of TYPES (the corner symbol)
    //   - spriteCol / spriteRow: the card's cell in the sprite (0-8, 0-4)
    //   - effect:   the effect descriptor (see the schema below)
    //   - text:     the verbatim rulebook ability (Follower Card Index, pp.18-19)
    //
    // EFFECT SCHEMA (a discriminated union on `kind`):
    //   - `trigger` (string|null): the action that activates the card (one of
    //       ACTIONS), or null for a card that is not action-triggered (End-Game
    //       cards and the Tamer).
    //   - `kind` (string): one of the EFFECT_* constants.
    //   - `args` (array): kind-specific parameters:
    //       gain_power / gain_coin / gain_influence  : ['amount' => int]
    //       gain_good                                 : ['good' => string, 'amount' => int]
    //       gain_good_choice                          : ['amount' => int]
    //       place_artisan                             : ['source' => 'available']
    //       waive_artisan_cost / allow_animal_artisan: (allow_animal_artisan also
    //                                                  ['reward' => 'coins', 'amount' => int])
    //       end_game_per                              : ['base' => int, 'per' => int,
    //                                                    'metric' => string, 'divisor' => int,
    //                                                    'round' => 'down'|'up']
    //       end_game_threshold                        : ['metric' => string, 'min' => int, 'award' => int]
    //   - `cost` (array|null): the optional cost to take the effect, e.g.
    //       ['coins' => 1]. Only the four pay-1-coin cards have a cost.
    //
    /** @var array<int, array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}> */
    public const CARDS = [
        // --- Row 0 (spriteRow 0), columns 0-8 ---
        [
            'id' => 'follower-translator', 'name' => 'Translator',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 0, 'spriteRow' => 0,
            'effect' => ['trigger' => self::ACTION_RECRUIT, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Recruit action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-gambler', 'name' => 'Gambler',
            'type' => self::TYPE_PERMANENT, 'spriteCol' => 1, 'spriteRow' => 0,
            'effect' => ['trigger' => self::ACTION_RACE, 'kind' => self::EFFECT_GAIN_COIN, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Race action, gain 1 Coin.',
        ],
        [
            'id' => 'follower-messenger', 'name' => 'Messenger',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 2, 'spriteRow' => 0,
            'effect' => ['trigger' => self::ACTION_UPGRADE, 'kind' => self::EFFECT_GAIN_GOOD_CHOICE, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Upgrade action, gain 1 Good of your choice.',
        ],
        [
            'id' => 'follower-tamer', 'name' => 'Tamer',
            'type' => self::TYPE_PERMANENT, 'spriteCol' => 3, 'spriteRow' => 0,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_ALLOW_ANIMAL_ARTISAN, 'args' => ['reward' => 'coins', 'amount' => 1], 'cost' => null],
            'text' => 'You may place your Artisans on Animal Tiles in your Estate. When you do, gain 1 Coin.',
        ],
        [
            'id' => 'follower-senator', 'name' => 'Senator',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 4, 'spriteRow' => 0,
            'effect' => ['trigger' => self::ACTION_UPGRADE, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Upgrade action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-princeps', 'name' => 'Princeps',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 5, 'spriteRow' => 0,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 0, 'per' => 1, 'metric' => self::METRIC_HIPPODROME_STEPS, 'divisor' => 2, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1 VP for each 2 steps you completed on all Hippodrome tracks, rounded down.',
        ],
        [
            'id' => 'follower-procurator', 'name' => 'Procurator',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 6, 'spriteRow' => 0,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_BUILDING_CONTRACTS, 'divisor' => 2, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1 VP plus 1 VP for each 2 Building Contracts you have, rounded down.',
        ],
        [
            'id' => 'follower-legatus', 'name' => 'Legatus',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 7, 'spriteRow' => 0,
            'effect' => ['trigger' => self::ACTION_RACE, 'kind' => self::EFFECT_PLACE_ARTISAN, 'args' => ['source' => 'available'], 'cost' => ['coins' => 1]],
            'text' => 'When you take the Race action, you may pay 1 coin to place 1 of your available Artisans in your Estate Production Area.',
        ],
        [
            'id' => 'follower-marble-dealer', 'name' => 'Marble Dealer',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 8, 'spriteRow' => 0,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_STONE, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1VP plus 1 VP for each Stone you have left.',
        ],

        // --- Row 1 (spriteRow 1), columns 0-8 ---
        [
            'id' => 'follower-grape-grower', 'name' => 'Grape Grower',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 0, 'spriteRow' => 1,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_WINE, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1VP plus 1 VP for each Wine you have left.',
        ],
        [
            'id' => 'follower-wheat-dealer', 'name' => 'Wheat Dealer',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 1, 'spriteRow' => 1,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_WHEAT, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1VP plus 1 VP for each Wheat you have left.',
        ],
        [
            'id' => 'follower-vintner', 'name' => 'Vintner',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 2, 'spriteRow' => 1,
            'effect' => ['trigger' => self::ACTION_TRADE, 'kind' => self::EFFECT_GAIN_GOOD, 'args' => ['good' => self::METRIC_WINE, 'amount' => 1], 'cost' => null],
            'text' => 'When you take the Trade action, gain 1 Wine.',
        ],
        [
            'id' => 'follower-carpenter', 'name' => 'Carpenter',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 3, 'spriteRow' => 1,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_WOOD, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1VP plus 1 VP for each Wood you have left.',
        ],
        [
            'id' => 'follower-horse-breeder', 'name' => 'Horse Breeder',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 4, 'spriteRow' => 1,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_HORSE, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1VP plus 1 VP for each Horse you have left.',
        ],
        [
            'id' => 'follower-cook', 'name' => 'Cook',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 5, 'spriteRow' => 1,
            'effect' => ['trigger' => self::ACTION_RECRUIT, 'kind' => self::EFFECT_GAIN_INFLUENCE, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Recruit action, gain 1 Influence.',
        ],
        [
            'id' => 'follower-stable-master', 'name' => 'Stable Master',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 6, 'spriteRow' => 1,
            'effect' => ['trigger' => self::ACTION_TRADE, 'kind' => self::EFFECT_GAIN_GOOD, 'args' => ['good' => self::METRIC_HORSE, 'amount' => 1], 'cost' => null],
            'text' => 'When you take the Trade action, gain 1 Horse.',
        ],
        [
            'id' => 'follower-singer', 'name' => 'Singer',
            'type' => self::TYPE_PERMANENT, 'spriteCol' => 7, 'spriteRow' => 1,
            'effect' => ['trigger' => self::ACTION_PETITION, 'kind' => self::EFFECT_GAIN_COIN, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Petition action, gain 1 Coin.',
        ],
        [
            'id' => 'follower-noblewoman', 'name' => 'Noblewoman',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 8, 'spriteRow' => 1,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_THRESHOLD, 'args' => ['metric' => self::METRIC_INFLUENCE, 'min' => 6, 'award' => 4], 'cost' => null],
            'text' => 'Score 4 VP if you have 6 or more Influence at the end of the game.',
        ],

        // --- Row 2 (spriteRow 2), columns 0-8 ---
        [
            'id' => 'follower-priestess', 'name' => 'Priestess',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 0, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_PETITION, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Petition action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-oracle', 'name' => 'Oracle',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 1, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_PETITION, 'kind' => self::EFFECT_GAIN_INFLUENCE, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Petition action, gain 1 Influence.',
        ],
        [
            'id' => 'follower-tutor', 'name' => 'Tutor',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 2, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_PRODUCE, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Production action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-physician', 'name' => 'Physician',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 3, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_BUILD, 'kind' => self::EFFECT_WAIVE_ARTISAN_COST, 'args' => [], 'cost' => null],
            'text' => 'When you take the Build action, you do not have to pay Artisan costs on a Building Contract.',
        ],
        [
            'id' => 'follower-minter', 'name' => 'Minter',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 4, 'spriteRow' => 2,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_THRESHOLD, 'args' => ['metric' => self::METRIC_COINS, 'min' => 6, 'award' => 4], 'cost' => null],
            'text' => 'Score 4 VP if you have 6 or more coins at the end of the game.',
        ],
        [
            'id' => 'follower-cartographer', 'name' => 'Cartographer',
            'type' => self::TYPE_PERMANENT, 'spriteCol' => 5, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_SAIL, 'kind' => self::EFFECT_GAIN_COIN, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Sail action, gain 1 Coin.',
        ],
        [
            'id' => 'follower-baker', 'name' => 'Baker',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 6, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_TRADE, 'kind' => self::EFFECT_GAIN_GOOD, 'args' => ['good' => self::METRIC_WHEAT, 'amount' => 1], 'cost' => null],
            'text' => 'When you take the Trade action, gain 1 Wheat.',
        ],
        [
            'id' => 'follower-shopkeeper', 'name' => 'Shopkeeper',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 7, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_TRADE, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Trade action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-jeweler', 'name' => 'Jeweler',
            'type' => self::TYPE_PERMANENT, 'spriteCol' => 8, 'spriteRow' => 2,
            'effect' => ['trigger' => self::ACTION_PRODUCE, 'kind' => self::EFFECT_GAIN_COIN, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Production action, gain 1 Coin.',
        ],

        // --- Row 3 (spriteRow 3), columns 0-8 ---
        [
            'id' => 'follower-sculptor', 'name' => 'Sculptor',
            'type' => self::TYPE_PERMANENT, 'spriteCol' => 0, 'spriteRow' => 3,
            'effect' => ['trigger' => self::ACTION_BUILD, 'kind' => self::EFFECT_GAIN_COIN, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Build action, gain 1 Coin.',
        ],
        [
            'id' => 'follower-architect', 'name' => 'Architect',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 1, 'spriteRow' => 3,
            'effect' => ['trigger' => self::ACTION_BUILD, 'kind' => self::EFFECT_PLACE_ARTISAN, 'args' => ['source' => 'available'], 'cost' => ['coins' => 1]],
            'text' => 'When you take the Build action, you may pay 1 Coin to place 1 of your available Artisans in your Estate Production Area.',
        ],
        [
            'id' => 'follower-engineer', 'name' => 'Engineer',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 2, 'spriteRow' => 3,
            'effect' => ['trigger' => self::ACTION_BUILD, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take a Build action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-wood-cutter', 'name' => 'Wood Cutter',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 3, 'spriteRow' => 3,
            'effect' => ['trigger' => self::ACTION_TRADE, 'kind' => self::EFFECT_GAIN_GOOD, 'args' => ['good' => self::METRIC_WOOD, 'amount' => 1], 'cost' => null],
            'text' => 'When you take the Trade action, gain 1 Wood.',
        ],
        [
            'id' => 'follower-stone-cutter', 'name' => 'Stone Cutter',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 4, 'spriteRow' => 3,
            'effect' => ['trigger' => self::ACTION_TRADE, 'kind' => self::EFFECT_GAIN_GOOD, 'args' => ['good' => self::METRIC_STONE, 'amount' => 1], 'cost' => null],
            'text' => 'When you take the Trade action, gain 1 Stone.',
        ],
        [
            'id' => 'follower-musician', 'name' => 'Musician',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 5, 'spriteRow' => 3,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 0, 'per' => 1, 'metric' => self::METRIC_FOLLOWER_ROW, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1 VP for each Follower you have in your Follower Row.',
        ],
        [
            'id' => 'follower-recruiter', 'name' => 'Recruiter',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 6, 'spriteRow' => 3,
            'effect' => ['trigger' => self::ACTION_UPGRADE, 'kind' => self::EFFECT_PLACE_ARTISAN, 'args' => ['source' => 'available'], 'cost' => ['coins' => 1]],
            'text' => 'When you take the Upgrade action, you may pay 1 Coin to place 1 of your available Artisans in your Estate Production Area.',
        ],
        [
            'id' => 'follower-historian', 'name' => 'Historian',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 7, 'spriteRow' => 3,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 0, 'per' => 1, 'metric' => self::METRIC_ESTATE_TILES, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1 VP for each Estate Tile you have.',
        ],
        [
            'id' => 'follower-veterinarian', 'name' => 'Veterinarian',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 8, 'spriteRow' => 3,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 1, 'per' => 1, 'metric' => self::METRIC_ANIMAL_TILES, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1 VP plus 1 VP for each Animal Tile you have in your Estate.',
        ],

        // --- Row 4 (spriteRow 4), columns 0-3 (the last row holds only 4 cards) ---
        [
            'id' => 'follower-ship-captain', 'name' => 'Ship Captain',
            'type' => self::TYPE_END_GAME, 'spriteCol' => 0, 'spriteRow' => 4,
            'effect' => ['trigger' => null, 'kind' => self::EFFECT_END_GAME_PER, 'args' => ['base' => 0, 'per' => 1, 'metric' => self::METRIC_SHIPPING_CONTRACTS, 'divisor' => 1, 'round' => 'down'], 'cost' => null],
            'text' => 'Score 1 VP for each Shipping Contract you have.',
        ],
        [
            'id' => 'follower-harbor-master', 'name' => 'Harbor Master',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 1, 'spriteRow' => 4,
            'effect' => ['trigger' => self::ACTION_SAIL, 'kind' => self::EFFECT_PLACE_ARTISAN, 'args' => ['source' => 'available'], 'cost' => ['coins' => 1]],
            'text' => 'When you take a Sail action, you may pay 1 coin to place 1 of your available Artisans in your Estate Production Area.',
        ],
        [
            'id' => 'follower-mercenary', 'name' => 'Mercenary',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 2, 'spriteRow' => 4,
            'effect' => ['trigger' => self::ACTION_RACE, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Race action, gain 1 power for that action.',
        ],
        [
            'id' => 'follower-shipwright', 'name' => 'Shipwright',
            'type' => self::TYPE_ONCE_PER_ROUND, 'spriteCol' => 3, 'spriteRow' => 4,
            'effect' => ['trigger' => self::ACTION_SAIL, 'kind' => self::EFFECT_GAIN_POWER, 'args' => ['amount' => 1], 'cost' => null],
            'text' => 'When you take the Sail action, gain 1 power for that action.',
        ],
    ];

    // -------------------------------------------------------------------------
    // Sprite helper (shared front/back contract, mirrors ForumArea).
    // -------------------------------------------------------------------------

    /**
     * Compute the CSS background-position (%) for a sprite cell.
     *
     * The sprite has SPRITE_COLS columns and SPRITE_ROWS rows. Each visible card
     * is one cell of that grid, sized with `background-size: 900% 500%`
     * (9 x 100% width, 5 x 100% height). CSS background-position aligns a
     * percentage point of the image with the matching percentage point of the
     * element, so to show column C of N columns we use C * 100 / (N - 1).
     *
     * @param int $col sprite column (0-based, 0-8)
     * @param int $row sprite row (0-based, 0-4)
     * @return array{x: float, y: float} percentage positions, e.g. ['x' => 87.5, 'y' => 100.0]
     * @throws \InvalidArgumentException if the cell is outside the sprite
     */
    public static function spritePosition(int $col, int $row): array
    {
        $cols = max(1, self::SPRITE_COLS);
        $rows = max(1, self::SPRITE_ROWS);
        if ($col < 0 || $col >= $cols || $row < 0 || $row >= $rows) {
            throw new \InvalidArgumentException(
                sprintf('Follower sprite position out of range: (%d, %d)', $col, $row)
            );
        }
        $x = round($col * 100 / ($cols - 1), 2);
        $y = round($row * 100 / ($rows - 1), 2);

        return ['x' => $x, 'y' => $y];
    }

    // -------------------------------------------------------------------------
    // Lookup helpers.
    // -------------------------------------------------------------------------

    /**
     * All cards keyed by DOM id, for O(1) lookup. The keys are the card ids and
     * the values are the full card definitions (copied, not references).
     *
     * @return array<string, array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}>
     */
    public static function cardsById(): array
    {
        $map = [];
        foreach (self::CARDS as $card) {
            $map[$card['id']] = $card;
        }
        return $map;
    }

    /**
     * The full definition of the card with the given DOM id, or null if unknown.
     *
     * @return array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}|null
     */
    public static function byId(string $id): ?array
    {
        foreach (self::CARDS as $card) {
            if ($card['id'] === $id) {
                return $card;
            }
        }
        return null;
    }

    /**
     * Whether $id is a known Follower Card id.
     */
    public static function isValidId(string $id): bool
    {
        return self::byId($id) !== null;
    }

    /**
     * The card definitions of the given reward type, in sprite order.
     *
     * @param string $type one of TYPES
     * @return array<int, array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}>
     */
    public static function byType(string $type): array
    {
        return array_values(array_filter(
            self::CARDS,
            static fn (array $card): bool => $card['type'] === $type
        ));
    }

    /**
     * Whether the card with the given id has the given reward type.
     */
    public static function isType(string $id, string $type): bool
    {
        $card = self::byId($id);
        return $card !== null && $card['type'] === $type;
    }

    /** The 13 End-Game cards (hourglass). */
    public static function endGameCards(): array
    {
        return self::byType(self::TYPE_END_GAME);
    }

    /** The 21 Once-Per-Round cards (1x). */
    public static function oncePerRoundCards(): array
    {
        return self::byType(self::TYPE_ONCE_PER_ROUND);
    }

    /** The 6 Permanent cards (∞). */
    public static function permanentCards(): array
    {
        return self::byType(self::TYPE_PERMANENT);
    }

    /**
     * The cards activated by a given action (trigger === $action), in sprite
     * order. Includes both Once-Per-Round and Permanent cards for that action.
     *
     * @param string $action one of ACTIONS
     * @return array<int, array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}>
     */
    public static function triggeredByAction(string $action): array
    {
        return array_values(array_filter(
            self::CARDS,
            static fn (array $card): bool => $card['effect']['trigger'] === $action
        ));
    }

    /**
     * The "+1 power for that action" cards (EFFECT_GAIN_POWER). There is exactly
     * one per action (the 8 actions each have one power Follower). This is the
     * data the per-action power calculation (rulebook p.7) sums.
     *
     * @return array<int, array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}>
     */
    public static function powerFollowers(): array
    {
        return array_values(array_filter(
            self::CARDS,
            static fn (array $card): bool => $card['effect']['kind'] === self::EFFECT_GAIN_POWER
        ));
    }

    /**
     * The single "+1 power" card for a given action, or null if none. Each of the
     * 8 actions has exactly one (Translator/Recruit, Shopkeeper/Trade,
     * Senator/Upgrade, Priestess/Petition, Shipwright/Sail, Engineer/Build,
     * Mercenary/Race, Tutor/Produce).
     *
     * @param string $action one of ACTIONS
     * @return array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}|null
     */
    public static function powerFollowerForAction(string $action): ?array
    {
        foreach (self::powerFollowers() as $card) {
            if ($card['effect']['trigger'] === $action) {
                return $card;
            }
        }
        return null;
    }

    /**
     * The cards whose trigger is the Petition action (Priestess, Singer, Oracle).
     *
     * Rulebook p.9: when performing another action through Petition, only these
     * Follower Cards may be activated.
     *
     * @return array<int, array{id: string, name: string, type: string, spriteCol: int, spriteRow: int, effect: array<string, mixed>, text: string}>
     */
    public static function petitionFollowers(): array
    {
        return self::triggeredByAction(self::ACTION_PETITION);
    }

    // -------------------------------------------------------------------------
    // Recruit play cost (rulebook p.9 step 2). Pure data, no DB.
    // -------------------------------------------------------------------------

    /**
     * The Coin cost to play a Follower at a given power (rulebook p.9 step 2):
     * power 1 → 2 Coins, power 2 → 1 Coin, power 3 → free. A power outside 1..3
     * (it cannot happen — power is capped at 3) falls back to the nearest rule
     * (≤ 1 → 2 Coins, ≥ 3 → free).
     *
     * @param int $power the Recruit action's power (1..3)
     * @return int the Coins to pay to play a Follower at that power (0/1/2)
     */
    public static function playCoinCost(int $power): int
    {
        if ($power <= 1) {
            return 2;
        }
        if ($power >= 3) {
            return 0;
        }
        return 1; // power 2
    }

    /**
     * The extra Influence cost of playing a Follower (rulebook p.9 step 2:
     * "Starting with your 4th Follower Card, you must pay an additional cost of
     * 1 Influence each time you play a new Follower. You must pay this even if
     * your Follower was otherwise free to play").
     *
     * The cost applies when the card being played is the
     * PLAY_COST_INFLUENCE_FROM-th (4th) or later, i.e. when the number of
     * followers already in the row ($rowCount) is at least
     * PLAY_COST_INFLUENCE_FROM - 1 (3). The 1st, 2nd and 3rd followers cost no
     * Influence; the 4th and every card after it cost 1 (regardless of power).
     *
     * @param int $rowCount followers already in the player's Follower Row
     * @return int 1 (pay +1 Influence) if the next play is the 4th+ follower, else 0
     */
    public static function playInfluenceCost(int $rowCount): int
    {
        return $rowCount + 1 >= self::PLAY_COST_INFLUENCE_FROM ? 1 : 0;
    }

    /**
     * The full cost of playing a Follower at a given power with $rowCount
     * followers already in the row: the Coins (by power) plus the extra
     * Influence (from the 4th onward). This is the single source of truth the
     * Recruit action's play sub-action (RecruitAction::actPlayFollower) reads so
     * the cost cannot diverge from the rules.
     *
     * @param int $power    the Recruit action's power (1..3)
     * @param int $rowCount followers already in the player's Follower Row
     * @return array{coins: int, influence: int}
     */
    public static function totalPlayCost(int $power, int $rowCount): array
    {
        return [
            'coins'     => self::playCoinCost($power),
            'influence' => self::playInfluenceCost($rowCount),
        ];
    }

    // -------------------------------------------------------------------------
    // Deck shuffle + DB insert (mirrors ForumArea's Emperor stack builders).
    // -------------------------------------------------------------------------

    /**
     * Produce a random order of the 40 Follower Card ids (the shuffled draw
     * deck, top of the deck first). This is the deck the Recruit action draws
     * from and the offer refills from.
     *
     * @return array<int, string>
     */
    public static function buildRandomFollowerOrder(): array
    {
        $ids = [];
        foreach (self::CARDS as $card) {
            $ids[] = $card['id'];
        }
        shuffle($ids);
        return $ids;
    }

    /**
     * Build the full shuffled deck placement from a card order.
     *
     * One entry per card, top of the deck first, each carrying:
     *   - position: its order in the deck (0 = top, drawn first);
     *   - id / name / type: from the card definition;
     *   - bgPosX / bgPosY: the sprite cell for the background-position.
     *
     * @param array<int, string> $order shuffled card ids, top of the deck first
     *   (e.g. buildRandomFollowerOrder())
     * @return array<int, array{position: int, id: string, name: string, type: string, bgPosX: float, bgPosY: float}>
     */
    public static function followerDeckPlacement(array $order): array
    {
        $placement = [];
        $position = 0;
        foreach ($order as $id) {
            $card = self::byId((string)$id);
            if ($card === null) {
                throw new \RuntimeException(sprintf('Unknown follower id in deck order: %s', $id));
            }
            $sprite = self::spritePosition((int)$card['spriteCol'], (int)$card['spriteRow']);
            $placement[] = [
                'position' => $position++,
                'id'       => (string)$card['id'],
                'name'     => (string)$card['name'],
                'type'     => (string)$card['type'],
                'bgPosX'   => (float)$sprite['x'],
                'bgPosY'   => (float)$sprite['y'],
            ];
        }
        return $placement;
    }

    /**
     * Plan the Follower Offer (rulebook setup step 8): the top OFFER_SIZE cards
     * of the shuffled deck are placed face up in the 4 offer slots (slot 0-3,
     * left to right). The offer is PUBLIC to all players. The remaining cards
     * (positions OFFER_SIZE .. TOTAL-1) form the draw deck, from which the
     * starting hands are dealt (startingHandDeal, at offset OFFER_SIZE) and the
     * Recruit action draws.
     *
     * It is a pure function (no DB): given the shuffled deck order (top first, so
     * the list index IS the deck_position), it returns one entry per offer card,
     * each carrying its deck position, card id, and the offer slot (location_arg)
     * it fills. The caller (Game::setupFollowerDeck) folds this into the
     * follower_deck INSERT, so the whole initial state (offer + draw deck +
     * hands) is one atomic write.
     *
     * @param array<int, string> $deckOrder shuffled deck ids, top first
     *   (deck_position 0 = top; the list index is the deck_position)
     * @return array<int, array{position: int, id: string, slot: int}>
     */
    public static function followerOffer(array $deckOrder): array
    {
        $offer = [];
        for ($slot = 0; $slot < self::OFFER_SIZE; $slot++) {
            $position = $slot;
            if (!isset($deckOrder[$position])) {
                // Out of cards (defensive: OFFER_SIZE must be <= TOTAL; this
                // guards a misconfigured game rather than building a short offer).
                break;
            }
            $offer[] = [
                'position' => $position,
                'id'       => (string) $deckOrder[$position],
                'slot'     => $slot,
            ];
        }
        return $offer;
    }

    /**
     * Plan the starting-hand deal (rulebook setup step 18): deal each player
     * START_IN_HAND Follower Cards from the draw deck, going around the table in
     * player order. The deal starts at $offset into the shuffled deck so it can be
     * placed AFTER the cards already taken off the top (the Follower Offer, which
     * is the top OFFER_SIZE cards — see followerOffer). The cards below the deal
     * stay in the draw deck (for the Recruit action and the Follower-offer
     * refills).
     *
     * It is a pure function (no DB): given the shuffled deck order (top first, so
     * the list index IS the deck_position), the players in deal order (ascending
     * id), and the starting offset, it returns one entry per dealt card, each
     * carrying its deck position, card id, the owning player, and the hand index
     * (0-based slot in that player's hand, which the front end sorts on). The
     * caller (Game::setupFollowerDeck) folds this into the follower_deck INSERT,
     * so the whole initial state (draw deck + hands) is one atomic write.
     *
     * @param array<int, string> $deckOrder shuffled deck ids, top first
     *   (deck_position 0 = top; the list index is the deck_position)
     * @param array<int, int> $playerIds the players in deal order (ascending id)
     * @param int $offset how many cards sit above the deal in the deck order
     *   (the Follower Offer, OFFER_SIZE at game start); 0 deals from the very top
     * @return array<int, array{position: int, id: string, playerId: int, handIndex: int}>
     */
    public static function startingHandDeal(array $deckOrder, array $playerIds, int $offset = 0): array
    {
        $deal = [];
        $position = $offset;
        foreach ($playerIds as $playerId) {
            for ($slot = 0; $slot < self::START_IN_HAND; $slot++) {
                if (!isset($deckOrder[$position])) {
                    // Out of cards to deal (defensive: OFFSET + START_IN_HAND *
                    // playerCount must be <= TOTAL; this guards a misconfigured
                    // game rather than silently dealing a short hand).
                    break 2;
                }
                $deal[] = [
                    'position'  => $position,
                    'id'        => (string) $deckOrder[$position],
                    'playerId'  => (int) $playerId,
                    'handIndex' => $slot,
                ];
                $position++;
            }
        }
        return $deal;
    }

    /**
     * Build the SQL VALUES list for the `follower_deck` table from a deck
     * placement (followerDeckPlacement) plus the optional Follower Offer
     * (followerOffer) and starting-hand deal (startingHandDeal): one 9-field
     * tuple per card, in deck order.
     *
     * Column order MUST match the INSERT in Game::setupFollowerDeck():
     *   deck_position, follower_id_str, follower_name, type, bg_pos_x, bg_pos_y,
     *   location, owner_player_id, location_arg
     * (facing is omitted; it defaults to 0 = face-up, correct for an offer card,
     * a deck card, and a card dealt into a hand). A card NOT in the offer or the
     * deal is a draw-deck card (location = 'deck', owner_player_id = 0,
     * location_arg = 0); a card in the offer is face up in an offer slot
     * (location = 'offer', owner_player_id = 0, location_arg = its slot 0-3); a
     * card in the deal is moved to its player's hand (location = 'hand', its
     * owner, and its hand index).
     *
     * @param array<int, array{position: int, id: string, name: string, type: string, bgPosX: float, bgPosY: float}> $placement
     * @param array<int, array{position: int, id: string, playerId: int, handIndex: int}> $deal the starting-hand deal (startingHandDeal); empty for a deck-only INSERT
     * @param array<int, array{position: int, id: string, slot: int}> $offer the Follower Offer (followerOffer); empty for a deck-only / deal-only INSERT
     * @return string e.g. "(0,'follower-translator','Translator','once_per_round',0,0,'offer',0,0),(...)"
     */
    public static function buildFollowerDeckInsertValues(array $placement, array $deal = [], array $offer = []): string
    {
        // Index the offer and the deal by deck position so each card can be
        // marked offer / hand / deck + owner + slot (see the column list above).
        // The offer is the top OFFER_SIZE cards; the deal starts just below it,
        // so their positions never overlap (a hand position is never also an
        // offer position).
        $byPos = [];
        foreach ($offer as $entry) {
            $byPos[(int) $entry['position']] = [
                'location' => 'offer',
                'owner'    => 0,
                'arg'      => (int) $entry['slot'],
            ];
        }
        foreach ($deal as $entry) {
            $byPos[(int) $entry['position']] = [
                'location' => 'hand',
                'owner'    => (int) $entry['playerId'],
                'arg'      => (int) $entry['handIndex'],
            ];
        }

        $values = [];
        foreach ($placement as $p) {
            $pos = (int) $p['position'];
            $assigned = $byPos[$pos] ?? null;
            $location = $assigned !== null ? $assigned['location'] : 'deck';
            $owner = $assigned !== null ? (int) $assigned['owner'] : 0;
            $arg = $assigned !== null ? (int) $assigned['arg'] : 0;
            $values[] = sprintf(
                "(%d, '%s', '%s', '%s', %s, %s, '%s', %d, %d)",
                $pos,
                $p['id'],
                $p['name'],
                $p['type'],
                self::num((float)$p['bgPosX']),
                self::num((float)$p['bgPosY']),
                $location,
                $owner,
                $arg,
            );
        }
        return implode(',', $values);
    }

    /**
     * Format a float without trailing zeros (87.5 not 87.50000000000001).
     */
    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        return $s === '' ? '0' : $s;
    }
}
