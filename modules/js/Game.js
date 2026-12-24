/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * NovaRoma implementation : © <Your name here> <Your email address here>
 *
 * This code has been produced on the BGA studio platform for use on http://boardgamearena.com.
 * See http://en.boardgamearena.com/#!doc/Studio for more information.
 * -----
 * 
 * In this file, you are describing the logic of your user interface, in Javascript language.
 *
 */

// To use the BGA libs, save their latest .d.ts files at the root of your game.
// Documentation and demos:
// https://doc.studio.boardgamearena.com/framework-documentation/front-end/libs/bga-animations/
// https://doc.studio.boardgamearena.com/framework-documentation/front-end/libs/bga-cards/
// Uncomment the following lines to load the libraries with their types:
// /** @type {typeof globalThis.BgaAnimations} */
// const BgaAnimations = await globalThis.importEsmLib('bga-animations', '1.x');
// /** @type {typeof globalThis.BgaCards} */
// const BgaCards = await globalThis.importEsmLib('bga-cards', '1.x');

/* resource tracker (player board), sent by getAllDatas: */
/**
 * @typedef {Player & {
 *   energy: number,
 *   wheat: number,
 *   wood: number,
 *   stone: number,
 *   wine: number,
 *   horse: number,
 *   coins: number,
 *   influence: number,
 *   artisans: number,
 *   achievements: number,
 *   buildingblocks: number,
 *   patricians: number,
 *   legionnaires: number
 * }} NovaRomaPlayer
 */
/**
 * One Forum action tile as produced by the backend (ForumArea::buildRandomPlacement).
 * The front end renders these verbatim, so this shape must match the PHP record.
 *
 * @typedef {Object} ForumActionPlacement
 * @property {string} actionId   DOM id, e.g. "action-recruit"
 * @property {string} actionName human readable action name
 * @property {number} slotId     Forum slot (0-7) the action occupies this game
 * @property {number} left       slot X position, % of board (0-100)
 * @property {number} top        slot Y position, % of board (0-100)
 * @property {number} bgPosX     sprite background-position X, % (cell in 4x2 sprite)
 * @property {number} bgPosY     sprite background-position Y, %
 */
/**
 * A piece placed on the Forum this round (a Patrician; a Legionnaire in the 2P /
 * Solo variants, later), as produced by the backend (Game::getForumPlacements,
 * from the forum_placement table). The front end renders these verbatim on a
 * PERSISTENT Forum layer (in setup, added live via the "patricianPlaced"
 * notification) so a placed Patrician stays on the board for the whole round
 * (until Cleanup recalls it) — it is NOT redrawn per turn.
 *
 * @typedef {Object} ForumPlacement
 * @property {number} playerId    the placing player's id
 * @property {number} col         Forum grid column 0-3
 * @property {number} row         Forum grid row 0-3
 * @property {number} kind        1 = patrician, 2 = legionnaire
 * @property {number} placedOrder the placement order within the round
 * @property {number} left        board X position, % of board
 * @property {number} top         board Y position, % of board
 */
/**
 * A Forum position where the Emperor may be placed, as produced by the backend
 * (ForumArea::emperorGridPosition, via Game::getEmperorTopTile /
 * EmperorPhase::getArgs). left/top are the board % coordinates of the grid cell.
 *
 * @typedef {Object} EmperorPosition
 * @property {number} gridX grid column 0-3
 * @property {number} gridY grid row 0-3
 * @property {number} left  board X position, % of board
 * @property {number} top   board Y position, % of board
 */
/**
 * The top Emperor tile as produced by the backend
 * (Game::getEmperorTopTile, derived from the persisted emperor_stack table).
 *
 * @typedef {Object} EmperorTopTile
 * @property {string} id       DOM id of the revealed tile, e.g. "emperor-3"
 * @property {number} left     stack X position, % of board
 * @property {number} top      stack Y position, % of board
 * @property {number} bgPosX   sprite background-position X, % (cell in 4x2 face sprite)
 * @property {number} bgPosY   sprite background-position Y, % (cell in 4x2 face sprite)
 * @property {number} count    number of Emperor tiles remaining in the stack
 * @property {EmperorPosition[]} positions the two Forum positions the Emperor
 *                           may be placed on for this tile (grid coordinates)
 */
/**
 * The Emperor currently placed on the Forum this round, as produced by the
 * backend (Game::getEmperorPlacement, from emperor_placement +
 * ForumArea::emperorPlacementRecord).
 *
 * @typedef {Object} EmperorPlacement
 * @property {string} emperorId DOM id of the revealed tile, e.g. "emperor-3"
 * @property {number} gridX     chosen grid column 0-3
 * @property {number} gridY     chosen grid row 0-3
 * @property {number} left      board X position, % of board
 * @property {number} top       board Y position, % of board
 */
/**
 * One cell of a player's 3x3 Estate grid (the Production Area), as produced by
 * the backend (Game::getEstateGrid / getEstateGridState). The grid columns are
 * labelled stone/wood/wheat (colLabel) and the rows coin/wine/horse
 * (rowLabel); `label` is "colLabel / rowLabel". A tile occupies the cell when
 * `occupied` is true (otherwise tile_id_str / tile_name are null). When a tile
 * is present the backend ALSO enriches the cell with the tile's sprite fields
 * (broadType / kind / singleUse / bgPosX / bgPosY, from the EstateTiles catalog)
 * so the front end can draw the placed tile's FACE (its sprite cell + sheet)
 * exactly like the shared Upgrade Offer tiles — EXCEPT for an unknown id (a
 * placeholder), where those fields are absent and only the name is shown. The
 * front end renders these verbatim.
 *
 * @typedef {Object} EstateGridCell
 * @property {number}       col         grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)
 * @property {number}       row         grid row 0-2 (0 = coin, 1 = wine, 2 = horse)
 * @property {string}       colLabel    the column resource label (stone/wood/wheat)
 * @property {string}       rowLabel    the row resource label (coin/wine/horse)
 * @property {string}       label       "colLabel / rowLabel"
 * @property {string|null}  tile_id_str DOM id of the tile, or null when the cell is empty
 * @property {string|null}  tile_name   human readable name, or null when the cell is empty
 * @property {number}       facing      0 = face-up, 1 = face-down (a used single-use tile)
 * @property {boolean}      occupied    whether a tile occupies the cell
 * @property {string}       [broadType] "basic" | "special" — which sprite sheet (only when occupied + known id)
 * @property {string}       [kind]      the tile kind (production/conversion/animal/…) (only when occupied + known id)
 * @property {boolean}      [singleUse] true for a single-use special tile (only when occupied + known id)
 * @property {number}       [bgPosX]    sprite background-position X, % (only when occupied + known id)
 * @property {number}       [bgPosY]    sprite background-position Y, % (only when occupied + known id)
 */
/**
 * One card of the Follower deck as produced by the backend
 * (Game::getFollowerDeckState, from the follower_deck table). The front end
 * renders it verbatim: a Follower-Row card's face uses the
 * img/follower-cards.jpg sprite cell (bgPosX/bgPosY) and its type (the corner
 * symbol); a card in a hand is PRIVATE, so a hand card not owned by the viewer
 * is sent with a blanked identity (id === "follower-hidden", empty name/type,
 * sprite cell 0/0, facing face-down) — the front end uses only the kept grouping
 * (location / ownerPlayerId) to COUNT the hand for the "hand (N)" badge, never
 * to read a hidden face.
 *
 * @typedef {Object} FollowerDeckCard
 * @property {string} id            DOM id, e.g. "follower-translator", or
 *                                  "follower-hidden" for a private hand card
 * @property {string} name          the card name (empty for a hidden card)
 * @property {string} type          reward type (end_game / once_per_round /
 *                                  permanent; empty for a hidden card)
 * @property {number} deckPosition  order in the shuffled draw deck (0 = top)
 * @property {string} location      deck / offer / hand / row / discard
 * @property {number} locationArg   offer slot 0-3, or the hand/row index
 * @property {number} ownerPlayerId the owning player's id (0 = not owned)
 * @property {number} facing        0 = face-up, 1 = face-down
 * @property {number} bgPosX        sprite background-position X, %
 * @property {number} bgPosY        sprite background-position Y, %
 */
/**
 * One Estate Tile of the shared Upgrade Offer on the main board (feature H,
 * bottom-right) as produced by the backend (Game::getEstateTileOfferState, from
 * the estate_tile_supply table, seeded by setupEstateTiles from EstateTiles,
 * rulebook setup step 7). All 30 tiles are sent: the 5 face-up offer tiles
 * (location = "offer", 4 basic + 1 special) and the 25 face-down supply tiles
 * (location = "stack", 19 basic + 6 special). The front end renders the offer
 * tiles face up (their sprite cell) in the fixed offer slots and the supply
 * tiles as 2 face-down stacks (one per broad type) with a count badge. This is a
 * SEPARATE concern from a player's 3x3 Production Area grid (EstateGridCell, the
 * per-player `estate_tile` table).
 *
 * @typedef {Object} EstateTileOfferTile
 * @property {string}  id           DOM id, e.g. "estate-basic-horse-0"
 * @property {string}  name         the tile name (e.g. "Horse")
 * @property {string}  broadType    "basic" | "special" (which pile / sprite sheet)
 * @property {string}  kind         production / conversion / animal / income /
 *                                  build / recruit / hippodrome / sail
 * @property {boolean} singleUse    true for the 6 single-use specials (flipped
 *                                  face down after use)
 * @property {number}  facing       0 = face-up (an offer tile), 1 = face-down
 *                                  (a supply stack tile)
 * @property {string}  location     "offer" (a face-up offer tile) | "stack"
 *                                  (a face-down supply tile)
 * @property {number}  locationArg  offer slot 0-3 (basic) or 0 (special) when
 *                                  location = "offer"; 0 when in a stack
 * @property {number}  supplyPosition order within the shuffled pile (0 = top,
 *                                  drawn first)
 * @property {number}  bgPosX       sprite background-position X, %
 * @property {number}  bgPosY       sprite background-position Y, %
 */
/**
 * One chariot token of the Hippodrome (the chariot-race area, above the Follower
 * area) as produced by the backend (Game::getHippodromeState, from the
 * hippodrome_chariot table, seeded by setupHippodrome from Hippodrome). The 5
 * in-play tokens are sent (the 4 returned to the box are not); the front end
 * renders them verbatim: the Favored and Upcoming tokens face up (their colour
 * visible), and the available tokens as a face-down stack (a count badge).
 *
 * @typedef {Object} HippodromeChariot
 * @property {string} id       DOM id, e.g. "chariot-red-0"
 * @property {string} color    the track colour (red / blue / white; selects the
 *                             token art, img/<color>-chariot.png)
 * @property {string} location favored / upcoming / available
 * @property {number} position order within the location group (favored/upcoming
 *                             = 0; available = stack order, 0 = top = next
 *                             Upcoming)
 * @property {number} left     location X position, % of board
 * @property {number} top      location Y position, % of board
 */
/**
 * One player wheel token of a Hippodrome race track (the player's race position
 * on a track) as produced by the backend (Game::getWheelsState, from the
 * hippodrome_wheel table, seeded by setupWheels from Hippodrome::wheels). Every
 * player has one wheel per track (3 tracks), all at position 0 at game start. A
 * player's standing on a track is the triple (track, position, stack_order):
 * stack_order 0 is the top of the stack, the highest is the bottom (the Favored
 * Chariot tie-break winner). Only the TOP of each stack (stack_order 0) is drawn
 * as a visible board token at its slot (left/top, the track position); the deeper
 * wheels are revealed in that token's hover pop-up (see setupWheels / renderWheel).
 *
 * NOTE the key names are SNAKE_CASE to match the backend (Game::getWheelsState):
 * the FE reads wheel.player_id and wheel.stack_order (NOT camelCase).
 *
 * @typedef {Object} HippodromeWheel
 * @property {string} id          DOM id, e.g. "wheel-1-red"
 * @property {number} player_id   the owning player id (the wheel is player+track)
 * @property {string} color       the player colour (hex, e.g. "800080"; selects
 *                               the token art img/<name>-wheel.png via the
 *                               playerBoardName hex->name map)
 * @property {string} track       the track (red / blue / white)
 * @property {number} position    the position on the track (0-7, 0 = start)
 * @property {number} stack_order the order in the stack at the position
 *                               (0 = top; the highest is the bottom)
 * @property {number} left        slot X position, % of board (the token is drawn
 *                               on this; the CSS centres it via translate(-50%,-50%))
 * @property {number} top         slot Y position, % of board (the token is drawn
 *                               on this; the CSS centres it via translate(-50%,-50%))
 */
/**
 * One player's UNCLAIMED Achievement-token stack in the Hippodrome (a per-player
 * supply) as produced by the backend (Game::getUnclaimedAchievementsState, from
 * the player table's `player_achievements`). Each player colour has
 * Hippodrome::ACHIEVEMENT_TOKENS_TOTAL (7) Achievement tokens: STARTING_ACHIEVEMENTS
 * (4) start on the player's board and the rest are unclaimed here. The unclaimed
 * count is the total minus the player's claimed tokens (floored at 0 — 3 at
 * setup, 0 once all 7 are claimed). The front end draws a stack only for a
 * POSITIVE count (a 0-count stack is omitted), as the player's coloured token
 * (img/<name>-achievement-token.png, resolved from the hex via playerBoardName)
 * with the count as a number badge inside it.
 *
 * @typedef {Object} UnclaimedAchievement
 * @property {string} id        DOM id, e.g. "nr-unclaimed-achievement-1"
 * @property {number} player_id the owning player id (the Nth player by id ascending
 *                              takes the Nth slot, like the wheels)
 * @property {string} color     the player colour (hex, e.g. "800080"; selects the
 *                              token art img/<name>-achievement-token.png via the
 *                              playerBoardName hex->name map)
 * @property {number} count     the unclaimed count (the number badge, 0..7; a stack
 *                              is drawn only when this is > 0)
 * @property {number} left      slot X position, % of board (the token is drawn on
 *                              this; the CSS centres it via translate(-50%,-50%))
 * @property {number} top       slot Y position, % of board (the token is drawn on
 *                              this; the CSS centres it via translate(-50%,-50%))
 */
/**
 * @typedef {Gamedatas<NovaRomaPlayer> & {
 *   me: number,
 *   forumActionPlacement: ForumActionPlacement[],
 *   emperorTopTile: EmperorTopTile | null,
 *   emperorPlacement: EmperorPlacement | null,
 *   forumPlacements: ForumPlacement[],
 *   estateGrids: { [playerId: number]: EstateGridCell[] },
 *   followerDeck: FollowerDeckCard[],
 *   hippodrome: HippodromeChariot[],
 *   wheels: HippodromeWheel[],
 *   unclaimedAchievements: UnclaimedAchievement[]
 * }} NovaRomaGamedatas
 */
/**
 * EmperorPhase arguments (EmperorPhase::getArgs): the revealed top tile and its
 * two valid placement positions, each with board coordinates.
 *
 * @typedef {Object} EmperorPhaseArgs
 * @property {string | null} topTileId DOM id of the revealed tile
 * @property {number}        count     Emperor tiles remaining in the stack
 * @property {EmperorPosition[]} positions the two valid placement positions
 */

/**
 * EmperorPhase: the first player of the round places the Emperor.
 *
 * onEnteringState / onLeavingState are called by the framework. The active
 * player (the first player of the round) is shown the two valid Forum positions
 * of the revealed top Emperor tile and may click one to place the Emperor.
 */
class EmperorPhase {
    /** @type {EmperorPhaseArgs} */
    args;

    /**
     * @param {Game} game
     * @param {Bga} bga
     */
    constructor(game, bga) {
        this.game = game;
        this.bga = bga;
        /** @type {HTMLElement[]} the highlighted position elements to remove */
        this._positionEls = [];
    }

    /**
     * @param {EmperorPhaseArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this.bga.statusBar.setTitle(
            isCurrentPlayerActive
                ? _('${you} must place the Emperor on one of the two positions of the top Emperor tile')
                : _('${actplayer} must place the Emperor')
        );

        if (isCurrentPlayerActive) {
            // Highlight the two valid Forum positions for the active (first)
            // player; clicking one places the Emperor there.
            this.renderEmperorPositions(args.positions || []);
        }
    }

    /**
     * @param {EmperorPhaseArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onLeavingState(args, isCurrentPlayerActive) {
        // Remove the highlighted positions (only the active player rendered them).
        this.removeEmperorPositions();
    }

    /**
     * Render the two valid placement positions as clickable, highlighted spots
     * on the Forum (active player only).
     *
     * @param {EmperorPosition[]} positions
     */
    renderEmperorPositions(positions) {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }

        positions.forEach((pos) => {
            const el = document.createElement('div');
            el.className = 'nr-emperor-position';
            el.title = _('Place Emperor here');
            el.dataset.gridX = String(pos.gridX);
            el.dataset.gridY = String(pos.gridY);
            // Position the spot on the Forum (from the grid cell the backend sent).
            el.style.left = `${pos.left}%`;
            el.style.top = `${pos.top}%`;
            el.addEventListener('click', () => this.onPositionClick(pos.gridX, pos.gridY));

            board.appendChild(el);
            this._positionEls.push(el);
        });
    }

    removeEmperorPositions() {
        this._positionEls.forEach((el) => el.remove());
        this._positionEls = [];
    }

    /**
     * @param {number} gridX
     * @param {number} gridY
     */
    onPositionClick(gridX, gridY) {
        console.log('onPositionClick', gridX, gridY);

        this.bga.actions.performAction('actPlaceEmperor', {
            gridX,
            gridY,
        }).then(() => {
            // The game reacts via notifications / state change, so nothing to do here.
        });
    }
}

/**
 * ForumTurn arguments (ForumTurn::getArgs): the active player's turn state.
 *
 * @typedef {Object} ForumTurnArgs
 * @property {number}           playerId             the active player's id
 * @property {number|null}      patricianCol         column of the placed Patrician (null before placement)
 * @property {number|null}      patricianRow         row of the placed Patrician (null before placement)
 * @property {string|null}      colActionId          the column action's id (null before placement)
 * @property {number|null}      colActionStatus      0 pending, 1 performed, 2 forfeited
 * @property {number|null}      colActionPower       the column action's power, rulebook p.7 (null before placement)
 * @property {string|null}      rowActionId          the row action's id (null before placement)
 * @property {number|null}      rowActionStatus      0 pending, 1 performed, 2 forfeited
 * @property {number|null}      rowActionPower       the row action's power, rulebook p.7 (null before placement)
 * @property {boolean}          achievementClaimed   whether an Achievement was claimed this turn
 * @property {Array<{col:number,row:number,left:number,top:number}>} unoccupiedCells unoccupied grid cells with board coords
 */

/**
 * The payload of an in-state ForumTurn action notification (place / claim), as
 * sent by ForumTurn::turnNotificationData. It is the turn view the front end
 * renders (the placed Patrician with board coords, the two unlocked actions and
 * their statuses, and whether an Achievement was claimed), plus the acting
 * player's id/name. (Forfeiting no longer sends this: it emits a
 * "resourcesChanged" notification carrying the player's fresh board row, see
 * notif_resourcesChanged.)
 *
 * @typedef {Object} ForumTurnNotification
 * @property {number}        player_id          the acting player's id
 * @property {string}        player_name        the acting player's name
 * @property {{col:number,row:number,left:number,top:number}|null} patrician the placed Patrician with board coords (null before placement)
 * @property {string|null}   colActionId        the column action's id (null before placement)
 * @property {number|null}   colActionStatus    0 pending, 1 performed, 2 forfeited
 * @property {number|null}   colActionPower     the column action's power, rulebook p.7 (null before placement)
 * @property {string|null}   rowActionId        the row action's id (null before placement)
 * @property {number|null}   rowActionStatus    0 pending, 1 performed, 2 forfeited
 * @property {number|null}   rowActionPower     the row action's power, rulebook p.7 (null before placement)
 * @property {boolean}       achievementClaimed whether an Achievement was claimed this turn
 */

/**
 * An action sub-state's args (ActionStateBase::getArgs): the action being
 * performed, the acting player, and the action's power. The placed Patrician is
 * NOT sent — it is a persistent Forum layer (gamedatas.forumPlacements, rendered
 * in setup() and added live via the "patricianPlaced" notification), so the
 * sub-state neither draws nor removes it. `subactionTaken` drives the Forfeit /
 * End-Action gate: Forfeit is shown while it is false, End Action while true.
 *
 * @typedef {Object} ActionSubStateArgs
 * @property {string|null}   actionId        the active action's id (e.g. "action-trade")
 * @property {number}        playerId        the acting player's id
 * @property {number|null}   power           the action's power, rulebook p.7 (null if unknown)
 * @property {boolean}       subactionTaken  whether a non-forfeit sub-action has been taken (gates Forfeit vs End Action)
 */

/**
 * Render a placed Patrician marker on its Forum grid cell, returning the created
 * element (or null when there is no placed Patrician). Used by the PERSISTENT
 * Forum layer (Game#renderForumPlacement, called from setup() and the
 * "patricianPlaced" notification): the marker is a board element that stays for
 * the whole round (until Cleanup recalls it), NOT a per-turn element. It uses the
 * placing player's coloured figure (img/<colour>-patrician.png), resolved the same
 * way as the player-board resource overlay (the image is chosen in CSS via
 * [data-board]).
 *
 * @param {Game} game
 * @param {{col:number,row:number,left:number,top:number}|null} patrician the placed Patrician with board coords (null before placement)
 * @param {number} playerId the placing player's id
 * @returns {HTMLElement|null} the marker element, or null when there is no placed Patrician
 */
function renderForumPatrician(game, patrician, playerId) {
    const board = document.getElementById('nr-board');
    if (!board || !patrician) {
        return null;
    }
    const el = document.createElement('div');
    el.className = 'nr-patrician';
    el.title = _('Patrician');
    const color = playerColorOf(game, playerId);
    if (color != null) {
        el.dataset.board = Game.playerBoardName(color);
    }
    el.style.left = `${patrician.left}%`;
    el.style.top = `${patrician.top}%`;
    board.appendChild(el);
    return el;
}

/**
 * The colour (6-digit hex, optional leading '#') of a player from the loaded
 * gamedatas, or null if the player is unknown (e.g. gamedatas not loaded).
 *
 * @param {Game} game
 * @param {number} playerId
 * @returns {string|null}
 */
function playerColorOf(game, playerId) {
    const players = game.gamedatas && game.gamedatas.players;
    if (!players) {
        return null;
    }
    for (const id of Object.keys(players)) {
        if (Number(id) === Number(playerId)) {
            return players[id].color;
        }
    }
    return null;
}

/**
 * ForumTurn: one player's turn in the Forum Phase.
 *
 * The active player places a Patrician on an unoccupied Forum cell (clicking a
 * highlighted cell), which unlocks two actions (the column and row actions); each
 * is performed or forfeited inside its action sub-state (which returns here —
 * forfeit = +1 coin; the "Forfeit" control lives in the sub-state, not here); one
 * Achievement may be claimed; then the turn ends.
 *
 * Unlike EmperorPhase (one action that always leaves the state), ForumTurn has
 * several in-state actions, each of which re-enters this state. So
 * onEnteringState is idempotent: it clears any previously rendered elements
 * before re-rendering, which also handles the return from an action sub-state
 * (BGA does not re-run setup on a state change, so the turn UI is drawn here).
 */
class ForumTurn {
    /**
     * @param {Game} game
     * @param {Bga} bga
     */
    constructor(game, bga) {
        this.game = game;
        this.bga = bga;
        /** @type {HTMLElement[]} highlighted unoccupied cells to remove */
        this._cellEls = [];
        /** @type {HTMLElement|null} the turn action bar to remove */
        this._barEl = null;
    }

    /**
     * @param {ForumTurnArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this.renderTurn(args, isCurrentPlayerActive);
    }

    /**
     * Render the whole turn UI (idempotent): clear any previous turn elements,
     * set the status-bar title, then draw the clickable grid (before the
     * Patrician is placed), the in-game turn bar (the per-action PROGRESS only),
     * and the turn's CONTROLS in the top status bar (Perform / Claim Achievement
     * / End Turn — see renderActionButtons).
     *
     * The placed Patrician is NOT drawn here: it is a persistent Forum layer
     * (gamedatas.forumPlacements, rendered in setup() and added live via the
     * "patricianPlaced" notification), so it stays on the board for the whole
     * round and is visible on every turn — not just the placing player's. Only
     * patricianCol/patricianRow (whether it is placed) gate the turn UI.
     *
     * Called by the framework on state entry, and (via
     * Game#renderTurnFromNotification) by the in-state action notifications
     * (place / claim), which do not change the state and so do not
     * re-run onEnteringState. (Forfeiting does change state — it returns to
     * ForumTurn — so it re-renders via onEnteringState, plus the board via the
     * "resourcesChanged" notification.)
     *
     * @param {ForumTurnArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    renderTurn(args, isCurrentPlayerActive) {
        // Idempotent re-render (in-state actions and action sub-states re-enter
        // this state without going through onLeavingState).
        this.clearElements();

        // The status-bar title depends on whether the Patrician is placed: before
        // it, the active player must place it (then resolve the two actions);
        // after it, only the two actions remain to resolve. Non-active viewers see
        // a generic "X is in their Forum turn".
        if (!isCurrentPlayerActive) {
            this.bga.statusBar.setTitle(_('${actplayer} is in their Forum turn'));
        } else if (args.patricianCol == null) {
            this.bga.statusBar.setTitle(
                _('${you} are in your Forum turn: place a Patrician, then resolve its two actions')
            );
        } else {
            this.bga.statusBar.setTitle(
                _('${you} are in your Forum turn: resolve the two actions')
            );
        }

        this.renderGrid(args, isCurrentPlayerActive);
        this.renderActionBar(args, isCurrentPlayerActive);
        this.renderActionButtons(args, isCurrentPlayerActive);
    }

    /**
     * @param {ForumTurnArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onLeavingState(args, isCurrentPlayerActive) {
        this.clearElements();
    }

    /**
     * Remove every element this state rendered (the clickable cells and the
     * in-game turn bar). The placed Patrician is NOT cleared here: it is a
     * persistent Forum layer that must survive the turn ending, so it is left on
     * the board (recalled only in Cleanup).
     */
    clearElements() {
        this._cellEls.forEach((el) => el.remove());
        this._cellEls = [];
        this._barEl?.remove();
        this._barEl = null;
    }

    /**
     * Render the unoccupied Forum grid cells as clickable spots. Only the active
     * player, and only before the Patrician is placed, can click a cell to place
     * the Patrician (actPlacePatrician). The board coords come from the backend.
     *
     * @param {ForumTurnArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    renderGrid(args, isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        if (args.patricianCol != null) {
            // The Patrician is already placed; no more cells are clickable.
            return;
        }

        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }

        (args.unoccupiedCells || []).forEach((cell) => {
            const el = document.createElement('div');
            el.className = 'nr-forum-cell';
            el.title = _('Place a Patrician here');
            el.style.left = `${cell.left}%`;
            el.style.top = `${cell.top}%`;
            el.addEventListener('click', () => this.onCellClick(cell.col, cell.row));

            board.appendChild(el);
            this._cellEls.push(el);
        });
    }

    /**
     * Render the in-game turn bar: the per-action PROGRESS — the two unlocked
     * actions, each its name with a "(performed)"/"(forfeited)" label once
     * resolved. Shown only to the active player, after the Patrician is placed.
     *
     * The turn's CONTROLS are NOT here: the "Perform" buttons (see
     * renderActionButtons), forfeiting (inside the action sub-state,
     * ActionStateBase), Claim Achievement and End Turn all live in the top status
     * bar. Keeping this bar informational means the player never has to look below
     * the board for a control — in particular End Turn appears in the status bar
     * as soon as both actions are resolved (when the "Perform" buttons vanish).
     *
     * @param {ForumTurnArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionBar(args, isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        if (args.patricianCol == null) {
            // No Patrician yet; there are no actions to resolve.
            return;
        }

        // The in-game turn bar now shows the per-action PROGRESS only: each
        // unlocked action's name, with a "(performed)"/"(forfeited)" label once it
        // is resolved. The turn's CONTROLS — Claim Achievement and End Turn — live
        // in the top status bar (renderActionButtons), the primary control area, so
        // the player always sees them (in particular an End Turn button once both
        // actions are resolved, when the status bar's "Perform" buttons have gone).
        const bar = document.createElement('div');
        bar.className = 'nr-turn-bar';

        this.appendActionButton(bar, args.colActionId, args.colActionStatus);
        this.appendActionButton(bar, args.rowActionId, args.rowActionStatus);

        // Place the bar just under the board (so it moves with the board).
        const board = document.getElementById('nr-board');
        if (board && board.parentElement) {
            board.parentElement.insertBefore(bar, board.nextSibling);
        }
        this._barEl = bar;
    }

    /**
     * Append one action's group (its name, plus a "(performed)"/"(forfeited)" label
     * once resolved) to the action bar. A pending action shows only its name here:
     * the "Perform" control is in the top status bar (renderActionButtons), and
     * forfeiting happens inside the action sub-state (ActionStateBase).
     *
     * @param {HTMLElement} bar the action bar container
     * @param {string|null} actionId the action id (e.g. "action-trade"); skip if null
     * @param {number|null} status 0 pending, 1 performed, 2 forfeited
     */
    appendActionButton(bar, actionId, status) {
        if (actionId == null) {
            return;
        }

        const group = document.createElement('span');
        group.className = 'nr-action-group';

        const name = document.createElement('span');
        name.className = 'nr-action-name';
        name.textContent = ForumTurn.actionLabel(actionId);
        group.appendChild(name);

        if (status === 1) {
            const done = document.createElement('span');
            done.className = 'nr-action-done';
            done.textContent = _('(performed)');
            group.appendChild(done);
        } else if (status === 2) {
            const done = document.createElement('span');
            done.className = 'nr-action-forfeited';
            done.textContent = _('(forfeited)');
            group.appendChild(done);
        }

        bar.appendChild(group);
    }

    /**
     * Render the turn's controls in the top BGA status bar (the banner). These are
     * the player's primary controls (the in-game turn bar below the board is
     * informational only — see renderActionBar):
     *   - one "Perform <action> (<power>)" button per unlocked action that is still
     *     pending, each performing that action on click (actPerformAction); a
     *     resolved action (performed or forfeited) shows no button here;
     *   - a "Claim Achievement" button while it is still available (once per turn);
     *   - an "End Turn" button once both actions are resolved (actEndTurn). It is
     *     added only then — the "Perform" buttons have gone by then and BGA
     *     status-bar buttons are always clickable, so adding it earlier (disabled)
     *     is not possible.
     *
     * Only the active player, after the Patrician is placed, gets the buttons.
     * BGA clears the status-bar buttons automatically on a state transition, but
     * an in-state action (place / claim) re-renders here without a
     * transition, so we clear them first to avoid stacking duplicates. The
     * buttons persist across the turn: each re-render (onEnteringState on a
     * perform, or the notification handlers on place / claim) re-adds
     * the still-pending ones, until both actions are resolved.
     *
     * @param {ForumTurnArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionButtons(args, isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        if (args.patricianCol == null) {
            // No Patrician yet; there are no actions to perform.
            return;
        }

        // Clear any buttons from a previous render (see the method's note on
        // BGA's auto-clear on state transition vs. the in-state re-renders).
        this.bga.statusBar.removeActionButtons();
        this.addPerformButton(args.colActionId, args.colActionStatus, args.colActionPower);
        this.addPerformButton(args.rowActionId, args.rowActionStatus, args.rowActionPower);

        // The turn's other controls live here too: the top status bar is the
        // primary control area (where the player acts from), so they must be seen
        // there — not only in the in-game turn bar below the board. In particular
        // once both actions are resolved the two "Perform" buttons above vanish
        // (addPerformButton only adds a still-pending one), which would otherwise
        // leave the status bar empty and the End Turn control hidden:
        //   - Claim Achievement, while it is still available (once per turn);
        //   - End Turn, once both actions are resolved. BGA status-bar buttons are
        //     always clickable, so it is added only when the turn is complete.
        if (!args.achievementClaimed) {
            this.bga.statusBar.addActionButton(_( 'Claim Achievement' ), () => this.onClaimAchievement());
        }
        const bothResolved = [args.colActionStatus, args.rowActionStatus].every(
            (s) => Number(s) === 1 || Number(s) === 2
        );
        if (bothResolved) {
            this.bga.statusBar.addActionButton(_( 'End Turn' ), () => this.onEndTurn());
        }
    }

    /**
     * Add a single "Perform <action> (<power>)" button to the top status bar for
     * one still-pending unlocked action. A resolved action (status performed or
     * forfeited) adds nothing.
     *
     * @param {string|null} actionId the action id (e.g. "action-trade"); skip if null
     * @param {number|null} status 0 pending, 1 performed, 2 forfeited
     * @param {number|null} power the action's power, rulebook p.7 (null -> no parenthetical)
     */
    addPerformButton(actionId, status, power) {
        // Only a still-pending action gets a button.
        if (actionId == null || status !== 0) {
            return;
        }
        this.bga.statusBar.addActionButton(
            ForumTurn.actionLabelWithPower(actionId, power),
            () => this.onPerformAction(actionId)
        );
    }

    /**
     * Map an action id (e.g. "action-trade") to a display label ("Trade").
     *
     * @param {string} actionId
     * @returns {string}
     */
    static actionLabel(actionId) {
        return (actionId || '')
            .replace(/^action-/, '')
            .replace(/\b\w/g, (c) => c.toUpperCase());
    }

    /**
     * The action's display label with its power in parentheses, e.g. "Trade (2)"
     * (rulebook p.7). When the power is unknown (null) only the name is shown,
     * e.g. "Trade".
     *
     * @param {string} actionId the action id (e.g. "action-trade")
     * @param {number|null} power the action's power (null -> no parenthetical)
     * @returns {string}
     */
    static actionLabelWithPower(actionId, power) {
        const label = ForumTurn.actionLabel(actionId);
        return power == null ? label : `${label} (${power})`;
    }

    /**
     * @param {number} col grid column 0-3
     * @param {number} row grid row 0-3
     */
    onCellClick(col, row) {
        this.bga.actions.performAction('actPlacePatrician', { col, row }).then(() => {});
    }

    /**
     * @param {string} actionId the action id to perform (e.g. "action-trade")
     */
    onPerformAction(actionId) {
        this.bga.actions.performAction('actPerformAction', { actionId }).then(() => {});
    }

    onClaimAchievement() {
        // The skeleton records the claim without the real Mosaic logic.
        this.bga.actions.performAction('actClaimAchievement', { mosaicCell: '' }).then(() => {});
    }

    onEndTurn() {
        this.bga.actions.performAction('actEndTurn', {}).then(() => {});
    }
}

/**
 * Base class for the eight Forum action sub-states.
 *
 * Each action is an ACTIVE_PLAYER sub-state entered from
 * ForumTurn::actPerformAction (which marks the action the active one and
 * transitions here) and left by its completion, which returns to the turn. The
 * two completions are mutually exclusive (rulebook p.7: forfeit OR take
 * sub-actions, not both):
 *   - Forfeit (actForfeit): gain 1 coin (no Followers/powers), complete the
 *     action — available only while no non-forfeit sub-action has been taken.
 *   - End Action (actFinish): complete the action — available only after at
 *     least one non-forfeit sub-action has been taken.
 * A concrete subclass's non-forfeit sub-actions record progress on the backend
 * (Game::markActionSubActionPerformed), which the sub-state's args /
 * notifications carry as `subactionTaken`; this class uses it to switch the
 * control from Forfeit to End Action. In the skeleton (no other sub-choices)
 * only Forfeit is ever available (End Action is never reached).
 *
 * The control(s) live in the top status bar (like ForumTurn's "Perform"
 * buttons), not an in-game bar at the bottom of the page. Each concrete action
 * subclass overrides actionLabel() to name itself and, for the real actions,
 * adds its own sub-choices alongside the Forfeit / End Action.
 *
 * The sub-state does NOT draw or remove the placed Patrician: it is a persistent
 * Forum layer (gamedatas.forumPlacements, rendered in setup() and added live via
 * the "patricianPlaced" notification) that stays on the board for the whole round,
 * so it is simply left untouched across the transition to and from the sub-state.
 */
class ActionStateBase {
    /**
     * Whether a non-forfeit sub-action has been taken in the active action (set
     * from the sub-state args in onEnteringState and refreshed by the action's
     * notification handlers). Drives the Forfeit / End-Action gate in
     * renderActionButtons: Forfeit is shown only while this is false, End Action
     * only while it is true.
     *
     * @type {boolean}
     */
    _subactionTaken = false;

    /**
     * @param {Game} game
     * @param {Bga} bga
     */
    constructor(game, bga) {
        this.game = game;
        this.bga = bga;
    }

    /**
     * @param {ActionSubStateArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        // The Forfeit / End-Action gate (from the sub-state args).
        this._subactionTaken = !!args.subactionTaken;
        // (The action name is not a standard clienttranslate placeholder, so it is
        // interpolated into a plain string rather than a _() template.)
        const who = isCurrentPlayerActive ? _('You') : _('${actplayer}');
        // The action's power (rulebook p.7) is shown in parentheses, like the
        // ForumTurn "Perform" buttons (e.g. "Trade (2) action — You"); the power
        // is null only for an unknown action (should not happen here).
        const name = this.actionLabel();
        const label = args.power == null ? name : `${name} (${args.power})`;
        this.bga.statusBar.setTitle(`${label} action — ${who}`);

        this.renderActionButtons(isCurrentPlayerActive);
    }

    /**
     * Render the action sub-state's control in the top status bar. The two
     * completions are mutually exclusive (rulebook p.7: forfeit OR take
     * sub-actions, not both): the Forfeit (actForfeit: +1 coin, completes the
     * action) is shown only while no non-forfeit sub-action has been taken, and
     * the End Action (actFinish: completes the action) only once one has. Shown
     * only to the active player. BGA auto-clears the status-bar buttons on a state
     * transition (the return to ForumTurn), but we clear them first so a re-entry
     * does not stack duplicates. The real per-action sub-choices are added
     * alongside this later (see the concrete subclasses).
     *
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionButtons(isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        this.bga.statusBar.removeActionButtons();
        if (!this._subactionTaken) {
            this.bga.statusBar.addActionButton(_('Forfeit'), () => this.onForfeit());
        } else {
            this.bga.statusBar.addActionButton(_('End Action'), () => this.onEndAction());
        }
    }

    /**
     * Forfeit the active action: gain 1 coin (no Followers/powers), complete the
     * action, return to the turn (actForfeit). Available only before any
     * non-forfeit sub-action (see renderActionButtons).
     */
    onForfeit() {
        this.bga.actions.performAction('actForfeit', {}).then(() => {});
    }

    /**
     * End the active action (actFinish, the inherited completion): mark it
     * performed and return to the turn. Available only after at least one
     * non-forfeit sub-action (see renderActionButtons).
     */
    onEndAction() {
        this.bga.actions.performAction('actFinish', {}).then(() => {});
    }

    /**
     * The human-readable name of this action, overridden by each subclass.
     *
     * @returns {string}
     */
    actionLabel() {
        return 'Action';
    }
}

/**
 * Trade action (rulebook p.8).
 *
 * The active player may, in any order, take these sub-actions (each an in-state
 * action — no state transition — so the status-bar buttons are re-rendered by the
 * "tradeChanged" notification, NOT by onEnteringState):
 *   - Gain N Coins (actGainCoins): the action's power, once per Trade action
 *     (hidden by the `gained` gate once used).
 *   - Discard 2 Followers (actDiscardFollowers): 2 hand cards → the SHARED
 *     discard pile for +1 Coin, repeatable while the hand holds ≥ 2 (the
 *     `handCount` gate). The discard pile is not visualized.
 *   - Purchase a Resource (actBuyGood): 1 Coin → 1 Good of choice, repeatable
 *     while a Coin is held (the `coins` gate).
 * The two completions from the base are mutually exclusive (rulebook p.7:
 * forfeit OR take sub-actions, not both):
 *   - Forfeit (actForfeit): +1 Coin, no powers, complete the action — shown only
 *     while no sub-action above has been taken (the `_subactionTaken` gate).
 *   - End Action (actFinish): complete the action, return to the turn — shown
 *     only once at least one sub-action above has been taken.
 * Each sub-action (gain / discard / purchase) records progress on the backend,
 * which flips the gate from Forfeit to End Action via the `subactionTaken`
 * field the "tradeChanged" notification re-sends.
 *
 * The two choices that need the player's input open a full-screen overlay (a
 * body element, like the hand-reveal popup): the discard popup (pick 2 of the
 * hand, which is face-up to its owner) and the purchase popup (pick 1 of the 5
 * goods). Both reuse the hand-reveal popup's styling.
 *
 * Front-end args (TradeAction::getArgs / the "tradeChanged" notification): the
 * shared action args (actionId / playerId / power / subactionTaken) plus the
 * three button gates `gained` / `coins` / `handCount`.
 */
class TradeAction extends ActionStateBase {
    /**
     * The Trade sub-state's button gates (TradeAction::getArgs / the
     * "tradeChanged" notification): `power` (the "Gain N Coins" amount),
     * `gained` (hide "Gain N Coins" once used), `coins` (gate "Purchase a
     * Resource", ≥ 1), `handCount` (gate "Discard 2 Followers", ≥ 2). Kept on
     * the instance so the status-bar buttons re-render (via "tradeChanged")
     * without a state transition.
     *
     * @type {{power: number|null, gained: boolean, coins: number, handCount: number}}
     */
    _gates = { power: null, gained: false, coins: 0, handCount: 0 };

    /**
     * The open Trade overlay (the discard or the purchase popup) and its Escape
     * handler (null when no popup is open). One popup at a time.
     *
     * @type {HTMLElement | null}
     */
    _popup = null;
    /** @type {((e: KeyboardEvent) => void) | null} */
    _popupKeydown = null;

    actionLabel() {
        return 'Trade';
    }

    /**
     * Store the button gates (from the shared action args) before the base sets
     * the title and calls renderActionButtons (which reads them).
     *
     * @param {ActionSubStateArgs & {gained: boolean, coins: number, handCount: number}} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this._gates = this._gatesFromArgs(args);
        super.onEnteringState(args, isCurrentPlayerActive);
    }

    /**
     * Close any open Trade overlay when the sub-state is left (Forfeit / End
     * Action / a zombie advance). BGA clears the status-bar buttons on a state
     * transition but NOT the body overlay, so it is removed here.
     *
     * @param {ActionSubStateArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onLeavingState(args, isCurrentPlayerActive) {
        this.closePopup();
    }

    /**
     * Render the Trade sub-state's controls in the top status bar, gated by the
     * button gates (see _gates). Shown only to the active player. Order: the
     * optional sub-actions first (Gain / Discard / Purchase), then the single
     * completion — Forfeit or End Action, mutually exclusive (the `_subactionTaken`
     * gate): Forfeit while no sub-action has been taken, End Action once one has.
     *
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionButtons(isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        this.bga.statusBar.removeActionButtons();

        // 1. Gain the action's power in Coins (once per Trade action). Hidden
        //    once `gained`. The power is a number, so (like the action title in
        //    ActionStateBase) it is interpolated into a plain string rather than
        //    a _() template.
        if (!this._gates.gained) {
            const power = this._gates.power;
            const gainLabel = power == null
                ? _('Gain Coins')
                : `Gain ${power} ${power === 1 ? 'Coin' : 'Coins'}`;
            this.bga.statusBar.addActionButton(gainLabel, () => this.onGainCoins());
        }

        // 2. Discard 2 Followers for a Coin (repeatable while the hand holds ≥ 2).
        if (this._gates.handCount >= 2) {
            this.bga.statusBar.addActionButton(_('Discard 2 Followers'), () => this.onDiscardFollowers());
        }

        // 3. Purchase a Resource (1 Coin → 1 Good of choice, repeatable).
        if (this._gates.coins >= 1) {
            this.bga.statusBar.addActionButton(_('Purchase a Resource'), () => this.onBuyGood());
        }

        // 4/5. The completion is mutually exclusive (rulebook p.7: forfeit OR take
        //       sub-actions, not both): Forfeit is shown only while no sub-action
        //       has been taken, End Action only once one has.
        if (!this._subactionTaken) {
            // Forfeit: +1 Coin, no powers, complete the action.
            this.bga.statusBar.addActionButton(_('Forfeit'), () => this.onForfeit());
        } else {
            // End Action: complete the action, return to the turn.
            this.bga.statusBar.addActionButton(_('End Action'), () => this.onEndAction());
        }
    }

    // ---- Sub-action handlers (status-bar buttons) -------------------------

    /**
     * Gain the action's power in Coins (actGainCoins, once per Trade action).
     */
    onGainCoins() {
        this.bga.actions.performAction('actGainCoins', {}).then(() => {});
    }

    /**
     * Open the discard-selection overlay (actDiscardFollowers): the player picks
     * 2 of their hand (face-up to them) and confirms to discard them for a Coin.
     */
    onDiscardFollowers() {
        this.openDiscardSelectionPopup();
    }

    /**
     * Open the purchase overlay (actBuyGood): the player picks one of the 5
     * goods to buy for a Coin.
     */
    onBuyGood() {
        this.openBuyGoodPopup();
    }

    // (Forfeit / End Action are inherited from ActionStateBase: onForfeit /
    // onEndAction. The completion is chosen in renderActionButtons via the
    // _subactionTaken gate.)

    // ---- Overlays (discard selection + purchase) --------------------------

    /**
     * Build the full-screen Trade overlay scaffolding (reusing the hand-reveal
     * popup's styling): a backdrop (click to close), a panel with a title and a
     * close button. The caller appends its content (and, for the discard popup,
     * a confirm footer) to the returned panel. Wires the close-on-backdrop /
     * close-on-Escape behaviour and tracks the overlay on the instance so
     * closePopup() can remove it. Any already-open Trade overlay or hand-reveal
     * popup is closed first (one overlay at a time, so they never stack).
     *
     * @param {string} title the popup's title
     * @returns {HTMLElement} the panel element (append content to it)
     */
    _buildTradePopup(title) {
        this.closePopup();
        // Also close the hand-reveal popup if open, so the two body overlays
        // never stack.
        this.game.closeFollowerHandPopup();

        const popup = document.createElement('div');
        popup.className = 'nr-follower-hand-popup';

        // The backdrop (clicking it closes the popup).
        const backdrop = document.createElement('div');
        backdrop.className = 'nr-follower-hand-popup-backdrop';
        backdrop.addEventListener('click', () => this.closePopup());
        popup.appendChild(backdrop);

        const panel = document.createElement('div');
        panel.className = 'nr-follower-hand-popup-panel';

        const header = document.createElement('div');
        header.className = 'nr-follower-hand-popup-header';
        const titleEl = document.createElement('span');
        titleEl.className = 'nr-follower-hand-popup-title';
        titleEl.textContent = title;
        header.appendChild(titleEl);
        const close = document.createElement('button');
        close.className = 'nr-follower-hand-popup-close';
        close.type = 'button';
        close.textContent = '×';
        close.title = _('Close');
        close.addEventListener('click', () => this.closePopup());
        header.appendChild(close);
        panel.appendChild(header);

        popup.appendChild(panel);
        document.body.appendChild(popup);

        // Escape closes the popup (only while it is open); keep the handler so
        // closePopup() can remove it.
        const onKeydown = (e) => {
            if (e.key === 'Escape') {
                this.closePopup();
            }
        };
        document.addEventListener('keydown', onKeydown);
        this._popup = popup;
        this._popupKeydown = onKeydown;

        return panel;
    }

    /**
     * Close the open Trade overlay (the discard / the purchase popup) if any,
     * removing the overlay and its Escape listener. Idempotent.
     */
    closePopup() {
        if (this._popup) {
            this._popup.remove();
            this._popup = null;
        }
        if (this._popupKeydown) {
            document.removeEventListener('keydown', this._popupKeydown);
            this._popupKeydown = null;
        }
    }

    /**
     * Open the discard-selection overlay (actDiscardFollowers). The player's own
     * hand (face-up — the backend never blanks the owner's hand) is rendered as
     * clickable cards; the player toggles exactly 2 (a selected card gains a
     * highlight ring and a 1./2. order badge, a third click is ignored, the
     * confirm button stays disabled until 2 are chosen), then confirms to
     * discard them for a Coin. Closes (cancels) on the backdrop, the close
     * button, or Escape.
     */
    openDiscardSelectionPopup() {
        const meId = Number((this.game.gamedatas && this.game.gamedatas.me) || 0);
        // The hand is the player's own (face-up); a hidden card is never in the
        // owner's hand, but filter defensively (mirrors the hand-reveal popup).
        const cards = this.game.followerHandCards(meId).filter(
            (c) => c.id !== Game.FOLLOWER_HIDDEN_ID
        );
        if (cards.length < 2) {
            // The status-bar button is already gated by handCount ≥ 2; be
            // defensive if a refresh left the gate stale.
            return;
        }

        const panel = this._buildTradePopup(_('Discard 2 Followers for a Coin'));

        // The selectable cards (the player's own hand, face-up).
        const content = document.createElement('div');
        content.className = 'nr-follower-hand-popup-cards';
        panel.appendChild(content);

        // The confirm footer (enabled only when exactly 2 cards are selected).
        const footer = document.createElement('div');
        footer.className = 'nr-trade-popup-footer';
        const confirm = document.createElement('button');
        confirm.className = 'nr-trade-popup-confirm';
        confirm.type = 'button';
        confirm.textContent = _('Discard these 2 Followers');
        footer.appendChild(confirm);
        panel.appendChild(footer);

        // The selection (a Set, in selection order) and the rendered card
        // elements, keyed by card id.
        const selected = new Set();
        const cardEls = new Map();

        // Re-sync the visual selection (the 1./2. badges + the highlight ring)
        // and the confirm button's enabled state after every toggle.
        const refresh = () => {
            confirm.disabled = selected.size !== 2;
            cardEls.forEach((el) => {
                el.querySelector('.nr-trade-select-badge')?.remove();
                el.classList.remove('nr-trade-selected');
            });
            let n = 1;
            selected.forEach((id) => {
                const el = cardEls.get(id);
                if (!el) {
                    return;
                }
                el.classList.add('nr-trade-selected');
                const badge = document.createElement('span');
                badge.className = 'nr-trade-select-badge';
                badge.textContent = String(n++);
                el.appendChild(badge);
            });
        };

        // Confirm: send the 2 chosen cards (selection order) as a JSON string
        // (the backend's #[JsonParam] decodes it to an array) and close. The
        // backend validates they are distinct hand cards; on success the
        // "tradeFollowersDiscarded" / "tradeChanged" / "resourcesChanged"
        // notifications re-render the hand, the board and the buttons.
        confirm.addEventListener('click', () => {
            if (selected.size !== 2) {
                return;
            }
            const chosen = [...selected];
            this.closePopup();
            this.bga.actions.performAction('actDiscardFollowers', { cards: JSON.stringify(chosen) });
        });

        cards.forEach((card) => {
            const el = this.game.createFollowerCard(card, 'nr-follower-card nr-trade-selectable');
            el.addEventListener('click', () => {
                if (selected.has(card.id)) {
                    selected.delete(card.id);
                } else if (selected.size < 2) {
                    selected.add(card.id);
                }
                refresh();
            });
            cardEls.set(card.id, el);
            content.appendChild(el);
        });

        refresh();
    }

    /**
     * Open the purchase overlay (actBuyGood): the 5 goods (wheat / wood / stone /
     * wine / horse) as clickable icon buttons. Clicking one spends a Coin to gain
     * that Good (1 Coin = 1 Good; the goods track is capped at 5, excess wasted)
     * and closes the popup — repeatable while a Coin is held (the status-bar
     * button is gated by the `coins` gate; this re-checks defensively). Closes
     * (cancels) on the backdrop, the close button, or Escape.
     */
    openBuyGoodPopup() {
        if ((this._gates.coins || 0) < 1) {
            // The status-bar button is already gated by coins ≥ 1; be defensive
            // if a refresh left the gate stale.
            return;
        }

        const panel = this._buildTradePopup(_('Purchase a Resource (1 Coin)'));

        const grid = document.createElement('div');
        grid.className = 'nr-trade-buy-grid';
        panel.appendChild(grid);

        Game.GOODS.forEach((good) => {
            const el = document.createElement('button');
            el.className = 'nr-trade-good';
            el.type = 'button';
            // Hover text (a plain string: the good name is a variable, so it is
            // interpolated rather than passed through a _() template).
            el.title = `Buy ${Game.goodLabel(good)}`;

            const icon = document.createElement('span');
            icon.className = 'nr-trade-good-icon';
            icon.dataset.good = good;
            el.appendChild(icon);

            const label = document.createElement('span');
            label.className = 'nr-trade-good-label';
            label.textContent = Game.goodLabel(good);
            el.appendChild(label);

            // Click: buy this good (1 Coin → 1 Good) and close. On success the
            // "resourcesChanged" / "tradeChanged" notifications redraw the board
            // and re-check the gates (the purchase is repeatable while a Coin is
            // held).
            el.addEventListener('click', () => {
                this.closePopup();
                this.bga.actions.performAction('actBuyGood', { good });
            });

            grid.appendChild(el);
        });
    }

    /**
     * The Trade sub-state's button gates from an args object (getArgs / the
     * "tradeChanged" notification). Shared by onEnteringState and
     * notif_tradeChanged.
     *
     * @param {{power: number|null, gained: boolean, coins: number, handCount: number}} args
     * @returns {{power: number|null, gained: boolean, coins: number, handCount: number}}
     */
    _gatesFromArgs(args) {
        return {
            power: args.power == null ? null : Number(args.power),
            gained: !!args.gained,
            coins: Number(args.coins) || 0,
            handCount: Number(args.handCount) || 0,
        };
    }
}

/**
 * Upgrade action (rulebook p.8).
 *
 * The active player may, in any order, take these sub-actions (each an in-state
 * action — no state transition — so the status-bar buttons are re-rendered by the
 * "upgradeChanged" notification, NOT by onEnteringState):
 *   - Gain N Influence (actGainInfluence, step 1): the action's power in
 *     Influence, once per Upgrade action (hidden by the `influenceGained` gate
 *     once used). If the gain pushes Influence over the cap of 8, each extra point
 *     becomes a Coin (the backend applies the over-8-to-coins rule via
 *     addInfluence / PlayerBoard::splitInfluence).
 *   - Spend Wine for Influence (actSpendWineForInfluence, step 2): spend 1 Wine
 *     to gain +1 Influence, repeatable while the player holds Wine (the `wine`
 *     gate; the button re-checks its gate after each spend). A Wine spent at 8
 *     Influence again yields a Coin (the same over-8-to-coins rule).
 *   - Take an Estate Tile (actTakeEstateTile, step 3): take 1 tile from the
 *     shared Upgrade Offer into the player's 3x3 Production Area, into an empty
 *     cell OR replacing an existing tile there (the replaced tile is discarded).
 *     The cost is by offer slot (free / 1 Coin / 1 Wine — see
 *     estateOfferCost, mirroring EstateTiles::offerCost). Single use (the
 *     `tileTaken` gate). The choice is a full-screen popup
 *     (openTakeEstateTilePopup): the 5 offer tiles (with their slot cost) plus
 *     the player's 3x3 grid (9 clickable cells), then a confirm that sends
 *     {tileIdStr, col, row}.
 *
 * The two completions from the base are mutually exclusive (rulebook p.7:
 * forfeit OR take sub-actions, not both):
 *   - Forfeit (actForfeit): +1 Coin, no powers, complete the action — shown only
 *     while no sub-action above has been taken (the `_subactionTaken` gate).
 *   - End Action (actFinish): complete the action, return to the turn — shown
 *     only once at least one sub-action above has been taken.
 * Each sub-action (gain / spend) records progress on the backend, which flips the
 * gate from Forfeit to End Action via the `subactionTaken` field the
 * "upgradeChanged" notification re-sends; the player board (the gained Influence
 * and any overflow Coins, the spent Wine) is redrawn by the "resourcesChanged"
 * notification.
 *
 * Front-end args (UpgradeAction::getArgs / the "upgradeChanged" notification): the
 * shared action args (actionId / playerId / power / subactionTaken) plus the three
 * button gates `influenceGained` / `wine` / `tileTaken`.
 */
class UpgradeAction extends ActionStateBase {
    /**
     * The Upgrade sub-state's button gates (UpgradeAction::getArgs / the
     * "upgradeChanged" notification): `power` (the "Gain N Influence" amount),
     * `influenceGained` (hide "Gain N Influence" once used — single use, like
     * Trade's `gained`), `wine` (gate "Spend Wine for Influence", ≥ 1 — it is
     * repeatable, so the button re-checks after each spend), `tileTaken` (hide
     * "Take an Estate Tile" once used — single use). Kept on the instance so the
     * status-bar buttons re-render (via "upgradeChanged") without a state
     * transition.
     *
     * @type {{power: number|null, influenceGained: boolean, wine: number, tileTaken: boolean}}
     */
    _gates = { power: null, influenceGained: false, wine: 0, tileTaken: false };

    /**
     * The open Take-an-Estate-Tile popup (the offer-tile + Production-Area-cell
     * picker) and its Escape handler (null when no popup is open). One popup at a
     * time.
     *
     * @type {HTMLElement | null}
     */
    _popup = null;
    /** @type {((e: KeyboardEvent) => void) | null} */
    _popupKeydown = null;

    actionLabel() {
        return 'Upgrade';
    }

    /**
     * Store the button gates (from the shared action args) before the base sets
     * the title and calls renderActionButtons (which reads them).
     *
     * @param {ActionSubStateArgs & {influenceGained: boolean, wine: number, tileTaken: boolean}} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this._gates = this._gatesFromArgs(args);
        super.onEnteringState(args, isCurrentPlayerActive);
    }

    /**
     * Close any open Take-an-Estate-Tile popup when the sub-state is left (Forfeit
     * / End Action / a zombie advance). BGA clears the status-bar buttons on a
     * state transition but NOT the body overlay, so it is removed here.
     *
     * @param {ActionSubStateArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onLeavingState(args, isCurrentPlayerActive) {
        this.closePopup();
    }

    /**
     * Render the Upgrade sub-state's controls in the top status bar, gated by the
     * button gates (see _gates). Shown only to the active player. Order: the
     * optional sub-actions first (Gain Influence / Spend Wine / Take an Estate
     * Tile), then the single completion — Forfeit or End Action, mutually
     * exclusive (the `_subactionTaken` gate): Forfeit while no sub-action has been
     * taken, End Action once one has.
     *
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionButtons(isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        this.bga.statusBar.removeActionButtons();

        // 1. Gain the action's power in Influence (step 1, once per Upgrade
        //    action). Hidden once `influenceGained`. The power is a number, so
        //    (like the action title in ActionStateBase) it is interpolated into a
        //    plain string rather than a _() template; "Influence" has no plural
        //    form, so only the amount varies.
        if (!this._gates.influenceGained) {
            const power = this._gates.power;
            const gainLabel = power == null
                ? _('Gain Influence')
                : `Gain ${power} Influence`;
            this.bga.statusBar.addActionButton(gainLabel, () => this.onGainInfluence());
        }

        // 2. Spend 1 Wine for +1 Influence (step 2, repeatable while Wine is held).
        //    The button re-checks its gate (the `wine` count) after each spend via
        //    the "upgradeChanged" notification, so it vanishes once Wine is gone.
        if (this._gates.wine >= 1) {
            this.bga.statusBar.addActionButton(
                _('Spend Wine for Influence'),
                () => this.onSpendWineForInfluence()
            );
        }

        // 3. Take an Estate Tile (step 3, once per Upgrade action — the `tileTaken`
        //    gate hides it once used): take 1 tile from the shared Upgrade Offer
        //    into the player's 3x3 Production Area, into an empty cell OR replacing
        //    an existing tile there (the replaced tile is discarded). Opens the
        //    picker popup.
        if (!this._gates.tileTaken) {
            this.bga.statusBar.addActionButton(
                _('Take an Estate Tile'),
                () => this.onTakeEstateTile()
            );
        }

        // 4/5. The completion is mutually exclusive (rulebook p.7: forfeit OR take
        //       sub-actions, not both): Forfeit is shown only while no sub-action
        //       has been taken, End Action only once one has.
        if (!this._subactionTaken) {
            // Forfeit: +1 Coin, no powers, complete the action.
            this.bga.statusBar.addActionButton(_('Forfeit'), () => this.onForfeit());
        } else {
            // End Action: complete the action, return to the turn.
            this.bga.statusBar.addActionButton(_('End Action'), () => this.onEndAction());
        }
    }

    // ---- Sub-action handlers (status-bar buttons) -------------------------

    /**
     * Gain the action's power in Influence (actGainInfluence, step 1, once per
     * Upgrade action). On success the "resourcesChanged" notification redraws the
     * gained Influence (and any overflow Coins) and "upgradeChanged" re-gates the
     * buttons (the "Gain N Influence" button disappears, the Forfeit / End-Action
     * switch flips).
     */
    onGainInfluence() {
        this.bga.actions.performAction('actGainInfluence', {}).then(() => {});
    }

    /**
     * Spend 1 Wine for +1 Influence (actSpendWineForInfluence, step 2, repeatable
     * while Wine is held). On success the "resourcesChanged" notification redraws
     * the spent Wine + the gained Influence (or an overflow Coin) and
     * "upgradeChanged" re-checks the `wine` gate (the button vanishes once Wine is
     * exhausted) and the Forfeit / End-Action switch.
     */
    onSpendWineForInfluence() {
        this.bga.actions.performAction('actSpendWineForInfluence', {}).then(() => {});
    }

    /**
     * Take an Estate Tile (actTakeEstateTile, step 3, once per Upgrade action):
     * open the picker popup (openTakeEstateTilePopup) — the player picks 1 tile
     * from the shared Upgrade Offer and 1 cell of their 3x3 Production Area (empty
     * OR an occupied cell to replace), then confirms.
     */
    onTakeEstateTile() {
        this.openTakeEstateTilePopup();
    }

    // (Forfeit / End Action are inherited from ActionStateBase: onForfeit /
    //  onEndAction. The completion is chosen in renderActionButtons via the
    //  _subactionTaken gate.)

    // ---- The take-tile cost (rulebook p.8 step 3) — mirrors EstateTiles ------

    /**
     * The cost of taking an Estate Tile from offer slot `slot` of broad type
     * `broadType` (rulebook p.8 step 3): the special tile (broad type "special")
     * costs 1 Wine; the two rightmost basic offer slots (locationArg 2, 3) each
     * cost 1 Coin; the remaining basic slots (0, 1) are free. Mirrors
     * EstateTiles::offerCost (the single source of truth on the backend) so the
     * front-end cost label cannot diverge from the cost the backend charges.
     *
     * @param {string} broadType "basic" | "special"
     * @param {number} slot the offer slot (locationArg: 0-3 basic, 0 special)
     * @returns {{kind: string, amount: number}} the cost — `kind` is "free" /
     *   "coin" / "wine" and `amount` the number of that resource (0 for free, 1
     *   for a Coin or a Wine)
     */
    static estateOfferCost(broadType, slot) {
        if (broadType === 'special') {
            return { kind: 'wine', amount: 1 };
        }
        // Basic: the two rightmost slots (2, 3) cost a Coin; the rest are free.
        if (slot >= 2) {
            return { kind: 'coin', amount: 1 };
        }
        return { kind: 'free', amount: 0 };
    }

    /**
     * The human-readable take-tile cost for a popup label (e.g. "free", "1 Coin",
     * "1 Wine"). A plain string (the numbers are variables, so they are
     * interpolated rather than passed through a _() template).
     *
     * @param {{kind: string, amount: number}} cost
     * @returns {string}
     */
    static estateOfferCostLabel(cost) {
        if (cost.kind === 'free' || cost.amount <= 0) {
            return 'free';
        }
        const noun = cost.kind === 'wine' ? 'Wine' : 'Coin';
        return cost.amount === 1 ? `1 ${noun}` : `${cost.amount} ${noun}s`;
    }

    // ---- The take-tile popup (actTakeEstateTile, step 3) ------------------

    /**
     * Build the full-screen Take-an-Estate-Tile popup scaffolding (reusing the
     * hand-reveal popup's styling, exactly like RecruitAction._buildRecruitPopup):
     * a backdrop (click to close), a panel with a title and a close button. The
     * caller appends its content (and a confirm footer) to the returned panel.
     * Wires the close-on-backdrop / close-on-Escape behaviour and tracks the
     * overlay on the instance so closePopup() can remove it. Any already-open
     * Upgrade overlay or hand-reveal popup is closed first (one overlay at a
     * time, so they never stack).
     *
     * @param {string} title the popup's title
     * @returns {HTMLElement} the panel element (append content to it)
     */
    _buildUpgradePopup(title) {
        this.closePopup();
        // Also close the hand-reveal popup if open, so the two body overlays
        // never stack.
        this.game.closeFollowerHandPopup();

        const popup = document.createElement('div');
        popup.className = 'nr-follower-hand-popup';

        // The backdrop (clicking it closes the popup).
        const backdrop = document.createElement('div');
        backdrop.className = 'nr-follower-hand-popup-backdrop';
        backdrop.addEventListener('click', () => this.closePopup());
        popup.appendChild(backdrop);

        const panel = document.createElement('div');
        panel.className = 'nr-follower-hand-popup-panel';

        const header = document.createElement('div');
        header.className = 'nr-follower-hand-popup-header';
        const titleEl = document.createElement('span');
        titleEl.className = 'nr-follower-hand-popup-title';
        titleEl.textContent = title;
        header.appendChild(titleEl);
        const close = document.createElement('button');
        close.className = 'nr-follower-hand-popup-close';
        close.type = 'button';
        close.textContent = '×';
        close.title = _('Close');
        close.addEventListener('click', () => this.closePopup());
        header.appendChild(close);
        panel.appendChild(header);

        popup.appendChild(panel);
        document.body.appendChild(popup);

        // Escape closes the popup (only while it is open); keep the handler so
        // closePopup() can remove it.
        const onKeydown = (e) => {
            if (e.key === 'Escape') {
                this.closePopup();
            }
        };
        document.addEventListener('keydown', onKeydown);
        this._popup = popup;
        this._popupKeydown = onKeydown;

        return panel;
    }

    /**
     * Close the open Take-an-Estate-Tile popup if any, removing the overlay and
     * its Escape listener. Idempotent.
     */
    closePopup() {
        if (this._popup) {
            this._popup.remove();
            this._popup = null;
        }
        if (this._popupKeydown) {
            document.removeEventListener('keydown', this._popupKeydown);
            this._popupKeydown = null;
        }
    }

    /**
     * Open the Take-an-Estate-Tile popup (actTakeEstateTile, rulebook p.8 step 3):
     * pick 1 tile from the shared Upgrade Offer (gamedatas.estateTileOffer, the 5
     * face-up offer tiles, 4 basic + 1 special, each with its slot cost) and 1 cell
     * of the acting player's 3x3 Production Area (gamedatas.estateGrids[me]) — an
     * empty cell (place the tile) OR an occupied cell (replace the tile there,
     * which is discarded from the game). The offer is shown in TWO labeled groups
     * (Basic / Special) so the single Special tile (the 1-Wine offer) is
     * unmistakably a Special Estate Tile — its artwork (e.g. the Lion, a
     * non-single-use animal worth 2) can look like a basic tile: a gold "Special"
     * group title plus a "Special" corner badge on the tile. The two selections
     * are independent; the confirm button is disabled until BOTH are chosen, then
     * it sends actTakeEstateTile({ tileIdStr, col, row }) with the chosen tile's
     * DOM id and the chosen cell's col/row. On success the "estateGridChanged"
     * (the placed tile / the cell left empty), "estateOfferChanged" (the taken
     * tile is gone from the offer, the supply refilled) and "upgradeChanged" (the
     * `tileTaken` gate hides "Take an Estate Tile", the Forfeit / End-Action
     * switch flips) notifications re-render the board, the offer and the buttons.
     * Closes (cancels) on the backdrop, the close button, or Escape.
     */
    openTakeEstateTilePopup() {
        const meId = Number((this.game.gamedatas && this.game.gamedatas.me) || 0);
        const { basic, special } = this.game.estateOfferTiles();
        const offer = [...basic, ...special];
        const grid = (this.game.gamedatas && this.game.gamedatas.estateGrids
            && this.game.gamedatas.estateGrids[meId]) || [];
        if (offer.length === 0 || grid.length === 0) {
            // No offer tiles or no grid (a stale gate); nothing to pick.
            return;
        }

        const panel = this._buildUpgradePopup(_('Take an Estate Tile'));

        // The running selection line (the chosen tile's name + the chosen cell's
        // col/row label + the slot cost).
        const info = document.createElement('div');
        info.className = 'nr-upgrade-popup-info';
        panel.appendChild(info);

        // The selectable offer tiles, grouped by broad type (Basic / Special) so
        // the single Special tile (the 1-Wine offer) is unmistakably marked as a
        // Special Estate Tile — its artwork (notably the Lion, a non-single-use
        // animal worth 2) can look like a Basic tile. The two groups sit SIDE BY
        // SIDE (horizontally, as before), separated by a vertical "bar" (the
        // divider); each group has a title (just the broad type — "Basic" /
        // "Special" — since the per-tile cost is shown on each tile's own cost
        // badge) and each special tile ALSO carries a "Special" corner badge
        // (opposite the slot-cost badge).
        const offerEl = document.createElement('div');
        offerEl.className = 'nr-upgrade-popup-offer';
        panel.appendChild(offerEl);

        // Build a labeled group (a title + a flex row of its tiles); return the
        // row so the caller can append the group's tiles to it. The title is just
        // the broad type ("Basic" / "Special") — the per-tile cost (free / 1 Coin
        // / 1 Wine) is shown on each tile's own cost badge, so the header need not
        // repeat it.
        const addOfferGroup = (broadType, title) => {
            const group = document.createElement('div');
            group.className = 'nr-upgrade-popup-offer-group'
                + (broadType === 'special' ? ' nr-upgrade-popup-offer-group-special' : '');
            const gTitle = document.createElement('div');
            gTitle.className = 'nr-upgrade-popup-offer-group-title';
            gTitle.textContent = title;
            group.appendChild(gTitle);
            const row = document.createElement('div');
            row.className = 'nr-upgrade-popup-offer-group-row';
            group.appendChild(row);
            offerEl.appendChild(group);
            return row;
        };
        // Basic group (the 4 free / 1-Coin slots) then a vertical bar, then the
        // Special group (the 1-Wine slot) — the sections sit left-to-right.
        const basicRow = addOfferGroup('basic', _('Basic'));
        // The vertical "bar" separating the Basic and Special sections.
        const divider = document.createElement('div');
        divider.className = 'nr-upgrade-popup-offer-divider';
        offerEl.appendChild(divider);
        const specialRow = addOfferGroup('special', _('Special'));

        // The acting player's 3x3 Production Area grid (clickable cells).
        const gridWrap = document.createElement('div');
        gridWrap.className = 'nr-upgrade-popup-grid-wrap';
        const gridTitle = document.createElement('div');
        gridTitle.className = 'nr-upgrade-popup-grid-title';
        gridTitle.textContent = _('Your Production Area — pick a cell (empty to place, occupied to replace)');
        gridWrap.appendChild(gridTitle);
        const gridEl = document.createElement('div');
        gridEl.className = 'nr-upgrade-popup-grid';
        gridWrap.appendChild(gridEl);
        panel.appendChild(gridWrap);

        // The confirm footer (enabled while both a tile and a cell are chosen).
        const footer = document.createElement('div');
        footer.className = 'nr-trade-popup-footer';
        const confirm = document.createElement('button');
        confirm.className = 'nr-trade-popup-confirm';
        confirm.type = 'button';
        confirm.textContent = _('Take the Estate Tile');
        footer.appendChild(confirm);
        panel.appendChild(footer);

        // The two independent selections + their rendered elements (parallel
        // arrays, indexed by position in `offer` / `grid`).
        let selectedTile = null;
        let selectedCell = null;
        const offerEls = [];
        const gridEls = [];

        // Re-sync the running line, the visual selection (the highlight rings) and
        // the confirm button's enabled state after every toggle.
        const refresh = () => {
            const tileName = selectedTile ? selectedTile.name : '—';
            const cellLabel = selectedCell ? selectedCell.label : '—';
            let costLabel = '—';
            if (selectedTile) {
                const cost = UpgradeAction.estateOfferCost(
                    selectedTile.broadType,
                    Number(selectedTile.locationArg)
                );
                costLabel = UpgradeAction.estateOfferCostLabel(cost);
            }
            info.textContent = selectedTile && selectedCell
                ? `Take "${tileName}" (${costLabel}) into cell ${cellLabel}`
                : 'Pick an offer tile and a Production Area cell';
            // The confirm is enabled only when both are chosen.
            confirm.disabled = !(selectedTile && selectedCell);
            // The visual selection (a highlight ring on each chosen element).
            offerEls.forEach((el) => el.classList.remove('nr-trade-selected'));
            gridEls.forEach((el) => el.classList.remove('nr-estate-grid-cell-selected'));
            if (selectedTile) {
                const i = offer.indexOf(selectedTile);
                if (i >= 0 && offerEls[i]) {
                    offerEls[i].classList.add('nr-trade-selected');
                }
            }
            if (selectedCell) {
                const j = grid.indexOf(selectedCell);
                if (j >= 0 && gridEls[j]) {
                    gridEls[j].classList.add('nr-estate-grid-cell-selected');
                }
            }
        };

        // Confirm: send the chosen tile (its DOM id / tile_id_str) + cell (col /
        // row). On success the "estateGridChanged" / "estateOfferChanged" /
        // "upgradeChanged" notifications re-render the board, the offer and the
        // buttons.
        confirm.addEventListener('click', () => {
            if (confirm.disabled || !selectedTile || !selectedCell) {
                return;
            }
            const args = {
                tileIdStr: selectedTile.id,
                col: Number(selectedCell.col),
                row: Number(selectedCell.row),
            };
            this.closePopup();
            this.bga.actions.performAction('actTakeEstateTile', args);
        });

        // The offer tiles (click to select; each shows its slot cost as a badge).
        // Basic tiles go in the Basic row, the special tile(s) in the Special row,
        // so the Special (1-Wine) tile is set apart and clearly marked.
        offer.forEach((tile, i) => {
            const el = this.game.createEstateTile(tile, 'nr-estate-offer-tile nr-trade-selectable');
            // The slot cost (free / 1 Coin / 1 Wine) shown on the tile (top-right).
            const cost = UpgradeAction.estateOfferCost(tile.broadType, Number(tile.locationArg));
            const costBadge = document.createElement('span');
            costBadge.className = 'nr-upgrade-offer-cost';
            costBadge.textContent = UpgradeAction.estateOfferCostLabel(cost);
            el.appendChild(costBadge);
            // A "Special" corner badge (top-left) on the special tile(s) — its
            // artwork (e.g. the Lion) can look like a basic tile.
            if (tile.broadType === 'special') {
                const specialBadge = document.createElement('span');
                specialBadge.className = 'nr-upgrade-offer-special';
                specialBadge.textContent = _('Special');
                el.appendChild(specialBadge);
            }
            el.addEventListener('click', () => {
                selectedTile = tile;
                refresh();
            });
            offerEls[i] = el;
            (tile.broadType === 'special' ? specialRow : basicRow).appendChild(el);
        });

        // The 3x3 grid cells (click to select: empty = place, occupied = replace).
        grid.forEach((cell, j) => {
            const el = this.game.createEstateGridCell(cell);
            el.addEventListener('click', () => {
                selectedCell = cell;
                refresh();
            });
            gridEls[j] = el;
            gridEl.appendChild(el);
        });

        refresh();
    }

    /**
     * The Upgrade sub-state's button gates from an args object (getArgs / the
     * "upgradeChanged" notification). Shared by onEnteringState and
     * notif_upgradeChanged.
     *
     * @param {{power: number|null, influenceGained: boolean, wine: number, tileTaken: boolean}} args
     * @returns {{power: number|null, influenceGained: boolean, wine: number, tileTaken: boolean}}
     */
    _gatesFromArgs(args) {
        return {
            power: args.power == null ? null : Number(args.power),
            influenceGained: !!args.influenceGained,
            wine: Number(args.wine) || 0,
            tileTaken: !!args.tileTaken,
        };
    }
}

/** Petition action (skeleton stub; the nested action in the real game). */
class PetitionAction extends ActionStateBase {
    actionLabel() {
        return 'Petition';
    }
}

/**
 * Recruit action (rulebook p.9).
 *
 * The active player draws Follower Cards equal to the action's power, may play
 * one to their Follower Row, and trims an overfull hand. The sub-actions (any
 * order; each an in-state action — no state transition — so the status-bar
 * buttons are re-rendered by the "recruitChanged" notification, NOT
 * onEnteringState):
 *   - Draw N Follower Cards (actDrawFollowers, step 1, single use): pick the
 *     specific Offer cards to take PLUS a count from the face-down draw deck; the
 *     two must sum to the power (the deck cards are the top of the deck — the
 *     player picks only the Offer cards, the rest is the deck count). The offer is
 *     NOT refilled (the per-turn refill is at turn end, p.9). Hidden by the `drawn`
 *     gate once used.
 *   - Play a Follower (actPlayFollower, step 2): play one hand card face up into
 *     the Follower Row, paying the cost by power (p1 → 2 Coins, p2 → 1 Coin,
 *     p3 → free) plus +1 Influence from the 4th Follower onward (even when the
 *     play is otherwise free). Gated on the Row having room (< ROW_MAX), the hand
 *     holding a card (≥ 1), and the cost being affordable (the cost is shown in
 *     the label; an unaffordable play is omitted, like an unaffordable Race
 *     advance step). Single use: hidden by the `played` gate once a Follower has
 *     been played this action (rulebook p.9 step 2 is "exactly 1 Follower Card",
 *     like the draw's `drawn` gate).
 *   - Discard a Follower (from Row) (actDiscardFollowerRow, the 8th-follower
 *     room-maker, step 2): discard one of the player's played Followers from the
 *     Follower Row to the shared discard pile (and repack the Row). Shown while
 *     the Row is full (≥ ROW_MAX), so the player can free a slot before an 8th
 *     play.
 *   - Discard down to 6 (actDiscardToSix, step 3): discard the excess (handCount -
 *     HAND_MAX) from the hand to the shared discard pile (the hand is repacked).
 *     Shown while the hand is over the cap (> HAND_MAX).
 *
 * The two completions from the base are mutually exclusive (rulebook p.7: forfeit
 * OR take sub-actions, not both): Forfeit (actForfeit) while no sub-action has
 * been taken, End Action (actFinish) once at least one has.
 *
 * Each sub-action (draw / play / discard) is an in-state action, so the board is
 * redrawn by the "recruitDeckChanged" notification (the offer / Row / deck /
 * discard changed) and the player board by the "resourcesChanged" notification (a
 * play spends Coins / Influence). The status-bar buttons by "recruitChanged".
 *
 * The draw / play / row-discard / discard-to-six choices that need the player's
 * input open a full-screen overlay (a body element, like the hand-reveal popup);
 * the draw and discard-to-six popups select cards then confirm, the play and
 * row-discard popups act on a single click (one card each). All reuse the
 * hand-reveal popup's styling (the .nr-follower-hand-popup* classes) and the
 * card-select classes (.nr-trade-selectable / .nr-trade-selected /
 * .nr-trade-select-badge / .nr-trade-popup-footer / .nr-trade-popup-confirm — the
 * generic card-select UI the Trade action first defined).
 *
 * Front-end args (RecruitAction::getArgs / the "recruitChanged" notification): the
 * shared action args (actionId / playerId / power / subactionTaken) plus the
 * button gates `handCount` / `rowCount` / `coins` / `influence` / `drawn` /
 * `played`.
 */
class RecruitAction extends ActionStateBase {
    /**
     * The Recruit sub-state's button gates (RecruitAction::getArgs / the
     * "recruitChanged" notification): `power` (the "Draw N" amount and the play
     * cost), `handCount` (gate "Play a Follower" ≥ 1 and "Discard to 6" >
     * HAND_MAX), `rowCount` (gate "Play" < ROW_MAX and "Discard from Row" ≥
     * ROW_MAX, and the 4th-onward Influence), `coins` / `influence` (the play
     * affordability), `drawn` (hide "Draw N" once used), `played` (hide "Play a
     * Follower" once a Follower has been played this action — single use). Kept on
     * the instance so
     * the status-bar buttons re-render (via "recruitChanged") without a state
     * transition.
     *
     * @type {{power: number|null, handCount: number, rowCount: number, coins: number, influence: number, drawn: boolean, played: boolean}}
     */
    _gates = { power: null, handCount: 0, rowCount: 0, coins: 0, influence: 0, drawn: false, played: false };

    /**
     * The open Recruit overlay (the draw / play / row-discard / discard-to-six
     * popup) and its Escape handler (null when no popup is open). One popup at a
     * time.
     *
     * @type {HTMLElement | null}
     */
    _popup = null;
    /** @type {((e: KeyboardEvent) => void) | null} */
    _popupKeydown = null;

    /**
     * Maximum Follower Cards in a Follower Row (rulebook p.9 step 2: "You may have
     * a maximum of 7 Follower Cards in your Follower Row. If you wish to play your
     * 8th Follower Card, you must first place one of your other played Followers in
     * the Follower discard pile"). Mirrors FollowerCards::ROW_MAX so the gate and
     * the cost cannot diverge from the backend.
     *
     * @type {number}
     */
    static ROW_MAX = 7;

    /**
     * Maximum Follower Cards a player may hold in hand (rulebook p.9 step 3: "If
     * you have more than 6 Follower Cards in your hand, discard down to 6").
     * Mirrors FollowerCards::HAND_MAX.
     *
     * @type {number}
     */
    static HAND_MAX = 6;

    actionLabel() {
        return 'Recruit';
    }

    /**
     * Store the Recruit button gates (from the shared action args) before the base
     * sets the title and calls renderActionButtons (which reads them).
     *
     * @param {ActionSubStateArgs & {handCount: number, rowCount: number, coins: number, influence: number, drawn: boolean}} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this._gates = this._gatesFromArgs(args);
        super.onEnteringState(args, isCurrentPlayerActive);
    }

    /**
     * Close any open Recruit overlay when the sub-state is left (Forfeit / End
     * Action / a zombie advance). BGA clears the status-bar buttons on a state
     * transition but NOT the body overlay, so it is removed here.
     *
     * @param {ActionSubStateArgs} args
     * @param {boolean} isCurrentPlayerActive
     */
    onLeavingState(args, isCurrentPlayerActive) {
        this.closePopup();
    }

    /**
     * Render the Recruit sub-state's controls in the top status bar, gated by the
     * button gates (see _gates). Shown only to the active player. Order: the
     * sub-actions (Draw / Play / Discard-from-Row / Discard-to-6), then the single
     * completion — Forfeit or End Action, mutually exclusive (the `_subactionTaken`
     * gate): Forfeit while no sub-action has been taken, End Action once one has.
     *
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionButtons(isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        this.bga.statusBar.removeActionButtons();
        const g = this._gates;

        // 1. Draw N Follower Cards (step 1, single use; hidden once `drawn`). The
        //    power is a number, so (like the action title in ActionStateBase) it is
        //    interpolated into a plain string rather than a _() template.
        if (!g.drawn) {
            const power = g.power;
            const label = power == null
                ? _('Draw Follower Cards')
                : `Draw ${power} ${power === 1 ? 'Follower Card' : 'Follower Cards'}`;
            this.bga.statusBar.addActionButton(label, () => this.onDrawFollowers());
        }

        // 2. Play a Follower (step 2): one hand card to the Row, paying the cost
        //    (by power + the 4th-onward Influence). Shown while no Follower has
        //    been played yet this action (single use — the `played` gate hides it
        //    once used, like the draw's `drawn` gate), the Row has room (< ROW_MAX),
        //    the hand holds a card (≥ 1), and the cost is affordable — an
        //    unaffordable play is omitted (like an unaffordable Race advance
        //    step). The cost is shown in the label so the player knows before
        //    opening the popup.
        if (!g.played && g.rowCount < RecruitAction.ROW_MAX && g.handCount >= 1) {
            const cost = this._playCost();
            if (g.coins >= cost.coins && g.influence >= cost.influence) {
                this.bga.statusBar.addActionButton(
                    `Play a Follower (${this._playCostLabel(cost)})`,
                    () => this.onPlayFollower()
                );
            }
        }

        // 3. Discard a Follower from the Row (the 8th-follower room-maker, step
        //    2): shown while the Row is full (≥ ROW_MAX), so the player can free a
        //    slot before an 8th play.
        if (g.rowCount >= RecruitAction.ROW_MAX) {
            this.bga.statusBar.addActionButton(
                _('Discard a Follower (from Row)'),
                () => this.onDiscardFollowerRow()
            );
        }

        // 4. Discard down to 6 (step 3): shown while the hand is over the cap
        //    (> HAND_MAX). The excess (handCount - HAND_MAX) is a number, so it is
        //    interpolated into a plain string rather than a _() template.
        if (g.handCount > RecruitAction.HAND_MAX) {
            const excess = g.handCount - RecruitAction.HAND_MAX;
            this.bga.statusBar.addActionButton(
                `Discard ${excess} down to ${RecruitAction.HAND_MAX}`,
                () => this.onDiscardToSix()
            );
        }

        // 5/6. The completion is mutually exclusive (rulebook p.7: forfeit OR take
        //       sub-actions, not both): Forfeit is shown only while no sub-action
        //       has been taken, End Action only once one has.
        if (!this._subactionTaken) {
            this.bga.statusBar.addActionButton(_('Forfeit'), () => this.onForfeit());
        } else {
            this.bga.statusBar.addActionButton(_('End Action'), () => this.onEndAction());
        }
    }

    // ---- Sub-action handlers (status-bar buttons) -------------------------

    /**
     * Open the draw-selection overlay (actDrawFollowers, step 1).
     */
    onDrawFollowers() {
        this.openDrawPopup();
    }

    /**
     * Open the play overlay (actPlayFollower, step 2): pick a hand card to play.
     */
    onPlayFollower() {
        this.openPlayPopup();
    }

    /**
     * Open the row-discard overlay (actDiscardFollowerRow, the 8th room-maker).
     */
    onDiscardFollowerRow() {
        this.openRowDiscardPopup();
    }

    /**
     * Open the discard-to-six overlay (actDiscardToSix, step 3).
     */
    onDiscardToSix() {
        this.openDiscardToSixPopup();
    }

    // (Forfeit / End Action are inherited from ActionStateBase: onForfeit /
    //  onEndAction. The completion is chosen in renderActionButtons via the
    //  _subactionTaken gate.)

    // ---- The play cost (rulebook p.9 step 2) — mirrors FollowerCards -------

    /**
     * The cost of playing a Follower at the current power with `rowCount`
     * followers already in the Row (rulebook p.9 step 2): the Coins by power (p1 →
     * 2, p2 → 1, p3 → free) plus the +1 Influence from the 4th Follower onward
     * (even when the play is otherwise free). Mirrors FollowerCards::totalPlayCost
     * (the single source of truth on the backend) so the front-end label / gate
     * cannot diverge from the cost the backend charges.
     *
     * @returns {{coins: number, influence: number}}
     */
    _playCost() {
        return {
            coins: RecruitAction.playCoinCost(this._gates.power),
            influence: RecruitAction.playInfluenceCost(this._gates.rowCount),
        };
    }

    /**
     * The Coin cost to play a Follower at a given power (rulebook p.9 step 2):
     * power 1 → 2 Coins, power 2 → 1 Coin, power 3 → free. A null / sub-1 power
     * falls back to the 2-Coin cost and an over-3 power to the free cost (power is
     * capped at 3, so these are defensive). Mirrors FollowerCards::playCoinCost.
     *
     * @param {number|null} power the Recruit action's power (1..3)
     * @returns {number} the Coins to pay to play a Follower at that power (0/1/2)
     */
    static playCoinCost(power) {
        if (power == null || power <= 1) {
            return 2;
        }
        if (power >= 3) {
            return 0;
        }
        return 1; // power 2
    }

    /**
     * The extra Influence cost of playing a Follower when `rowCount` followers are
     * already in the Row (rulebook p.9 step 2: "Starting with your 4th Follower
     * Card, you must pay an additional cost of 1 Influence each time you play a new
     * Follower. You must pay this even if your Follower was otherwise free to
     * play"). The 1st / 2nd / 3rd Follower cost no Influence; the 4th (and every
     * card after) costs 1, regardless of power. Mirrors
     * FollowerCards::playInfluenceCost.
     *
     * @param {number} rowCount followers already in the player's Follower Row
     * @returns {number} 1 (pay +1 Influence) if the next play is the 4th+ Follower, else 0
     */
    static playInfluenceCost(rowCount) {
        return rowCount + 1 >= 4 ? 1 : 0;
    }

    /**
     * The human-readable play cost for a status-bar label (e.g. "2 Coins", "1
     * Coin + 1 Influence", "free"). A plain string (the numbers are variables, so
     * they are interpolated rather than passed through a _() template).
     *
     * @param {{coins: number, influence: number}} cost
     * @returns {string}
     */
    _playCostLabel(cost) {
        const parts = [];
        if (cost.coins > 0) {
            parts.push(cost.coins === 1 ? '1 Coin' : cost.coins + ' Coins');
        }
        if (cost.influence > 0) {
            parts.push(cost.influence === 1 ? '1 Influence' : cost.influence + ' Influence');
        }
        return parts.length ? parts.join(' + ') : 'free';
    }

    // ---- Overlays (draw / play / row-discard / discard-to-six) -------------

    /**
     * Build the full-screen Recruit overlay scaffolding (reusing the hand-reveal
     * popup's styling, exactly like TradeAction._buildTradePopup): a backdrop
     * (click to close), a panel with a title and a close button. The caller
     * appends its content (and, for the select-then-confirm popups, a confirm
     * footer) to the returned panel. Wires the close-on-backdrop / close-on-Escape
     * behaviour and tracks the overlay on the instance so closePopup() can remove
     * it. Any already-open Recruit overlay or hand-reveal popup is closed first
     * (one overlay at a time, so they never stack).
     *
     * @param {string} title the popup's title
     * @returns {HTMLElement} the panel element (append content to it)
     */
    _buildRecruitPopup(title) {
        this.closePopup();
        // Also close the hand-reveal popup if open, so the two body overlays
        // never stack.
        this.game.closeFollowerHandPopup();

        const popup = document.createElement('div');
        popup.className = 'nr-follower-hand-popup';

        // The backdrop (clicking it closes the popup).
        const backdrop = document.createElement('div');
        backdrop.className = 'nr-follower-hand-popup-backdrop';
        backdrop.addEventListener('click', () => this.closePopup());
        popup.appendChild(backdrop);

        const panel = document.createElement('div');
        panel.className = 'nr-follower-hand-popup-panel';

        const header = document.createElement('div');
        header.className = 'nr-follower-hand-popup-header';
        const titleEl = document.createElement('span');
        titleEl.className = 'nr-follower-hand-popup-title';
        titleEl.textContent = title;
        header.appendChild(titleEl);
        const close = document.createElement('button');
        close.className = 'nr-follower-hand-popup-close';
        close.type = 'button';
        close.textContent = '×';
        close.title = _('Close');
        close.addEventListener('click', () => this.closePopup());
        header.appendChild(close);
        panel.appendChild(header);

        popup.appendChild(panel);
        document.body.appendChild(popup);

        // Escape closes the popup (only while it is open); keep the handler so
        // closePopup() can remove it.
        const onKeydown = (e) => {
            if (e.key === 'Escape') {
                this.closePopup();
            }
        };
        document.addEventListener('keydown', onKeydown);
        this._popup = popup;
        this._popupKeydown = onKeydown;

        return panel;
    }

    /**
     * Close the open Recruit overlay (the draw / play / row-discard /
     * discard-to-six popup) if any, removing the overlay and its Escape listener.
     * Idempotent.
     */
    closePopup() {
        if (this._popup) {
            this._popup.remove();
            this._popup = null;
        }
        if (this._popupKeydown) {
            document.removeEventListener('keydown', this._popupKeydown);
            this._popupKeydown = null;
        }
    }

    // ---- Draw popup (actDrawFollowers, step 1) ---------------------------

    /**
     * Open the draw-selection overlay (actDrawFollowers, rulebook p.9 step 1):
     * draw `power` Follower Cards, the player picking the specific Offer cards to
     * take (face up, the 4 offer slots) and the REST from the face-down draw deck
     * (drawn from the top — the player does not choose which deck cards). The two
     * must sum to the power; the offer is NOT refilled (the per-turn refill is at
     * turn end, p.9). The player toggles 0..power Offer cards (a click beyond the
     * power is ignored), a running line shows "Take X from the Offer, (power - X)
     * from the deck", and the confirm button (disabled until 0 ≤ X ≤ power and the
     * deck + discard can supply the rest) sends the picked Offer cards as a JSON
     * string (the backend's #[JsonParam] decodes it to an array) with deckCount =
     * power - X. Closes (cancels) on the backdrop, the close button, or Escape.
     */
    openDrawPopup() {
        const power = this._gates.power;
        if (power == null) {
            // Defensive: the status-bar button is only shown with a real power; a
            // null power here would make the gate uncomputable.
            return;
        }
        const offer = this.game.followerOfferCards();
        // The cards available from the deck (the face-down deck PLUS the shared
        // discard pile, which the backend reshuffles into a new deck when the
        // deck is short — rulebook p.9). The confirm is disabled when the rest
        // (power - X) exceeds this, so the player cannot request an impossible draw.
        const deckAvailable = this.game.followerDeckCount() + this.game.followerDiscardCount();

        const drawLabel = power === 1
            ? 'Draw 1 Follower Card'
            : `Draw ${power} Follower Cards`;
        const panel = this._buildRecruitPopup(_(drawLabel));

        // The running "Take X from the Offer, Y from the deck" line (the deck
        // count is face-down, so it is shown so the player can plan the split).
        const info = document.createElement('div');
        info.className = 'nr-recruit-popup-info';
        panel.appendChild(info);

        // The selectable Offer cards (the player's view: face up, the 4 slots).
        const content = document.createElement('div');
        content.className = 'nr-follower-hand-popup-cards';
        panel.appendChild(content);

        // The confirm footer (enabled while the selection sums to a valid draw).
        const footer = document.createElement('div');
        footer.className = 'nr-trade-popup-footer';
        const confirm = document.createElement('button');
        confirm.className = 'nr-trade-popup-confirm';
        confirm.type = 'button';
        confirm.textContent = _(drawLabel);
        footer.appendChild(confirm);
        panel.appendChild(footer);

        // The selection (a Set, in selection order) and the rendered card
        // elements, keyed by card id.
        const selected = new Set();
        const cardEls = new Map();

        // Re-sync the running line, the visual selection (the highlight ring + the
        // 1./2./… badges) and the confirm button's enabled state after every toggle.
        const refresh = () => {
            const fromOffer = selected.size;
            const fromDeck = power - fromOffer;
            const deckCount = this.game.followerDeckCount();
            info.textContent =
                `Take ${fromOffer} from the Offer, ${fromDeck} from the deck ` +
                `(deck has ${deckCount} ${deckCount === 1 ? 'card' : 'cards'})`;
            // The selection is always ≤ power (a click beyond it is ignored), so
            // the only gate is that the deck can supply the rest.
            confirm.disabled = fromDeck > deckAvailable;
            cardEls.forEach((el) => {
                el.querySelector('.nr-trade-select-badge')?.remove();
                el.classList.remove('nr-trade-selected');
            });
            let n = 1;
            selected.forEach((id) => {
                const el = cardEls.get(id);
                if (!el) {
                    return;
                }
                el.classList.add('nr-trade-selected');
                const badge = document.createElement('span');
                badge.className = 'nr-trade-select-badge';
                badge.textContent = String(n++);
                el.appendChild(badge);
            });
        };

        // Confirm: send the picked Offer cards (selection order) as a JSON string
        // (the backend's #[JsonParam] decodes it to an array) with deckCount =
        // power - X. On success the "recruitDeckChanged" / "recruitChanged"
        // notifications re-render the offer / deck / hand and the buttons.
        confirm.addEventListener('click', () => {
            if (confirm.disabled) {
                return;
            }
            const chosen = [...selected];
            const deckCount = power - chosen.length;
            this.closePopup();
            this.bga.actions.performAction('actDrawFollowers', {
                offerCards: JSON.stringify(chosen),
                deckCount,
            });
        });

        offer.forEach((card) => {
            const el = this.game.createFollowerCard(card, 'nr-follower-card nr-trade-selectable');
            el.addEventListener('click', () => {
                if (selected.has(card.id)) {
                    selected.delete(card.id);
                } else if (selected.size < power) {
                    // A click beyond the power is ignored (the draw is exactly
                    // `power` cards).
                    selected.add(card.id);
                }
                refresh();
            });
            cardEls.set(card.id, el);
            content.appendChild(el);
        });

        if (offer.length === 0) {
            // An empty offer (all 4 taken by earlier Recruits): draw all from the
            // deck. The confirm is still usable (X = 0, the rest from the deck).
            const empty = document.createElement('div');
            empty.className = 'nr-follower-hand-popup-empty';
            empty.textContent = _('The Follower Offer is empty — draw all from the deck');
            content.appendChild(empty);
        }

        refresh();
    }

    // ---- Play popup (actPlayFollower, step 2) ---------------------------

    /**
     * Open the play overlay (actPlayFollower, rulebook p.9 step 2): the player's
     * own hand (face up — the backend never blanks the owner's hand) as clickable
     * cards; clicking one plays it face up into the Follower Row, paying the cost
     * (by power + the 4th-onward Influence, shown in the title). Click-to-play
     * (like the Trade purchase popup — one card, the cost is uniform, so a single
     * click plays it and closes the popup). On success the "resourcesChanged" (the
     * spent Coins / Influence), "recruitDeckChanged" (the hand → row move) and
     * "recruitChanged" notifications redraw the board, the deck and the buttons.
     * Closes (cancels) on the backdrop, the close button, or Escape.
     */
    openPlayPopup() {
        const meId = Number((this.game.gamedatas && this.game.gamedatas.me) || 0);
        // The hand is the player's own (face-up); a hidden card is never in the
        // owner's hand, but filter defensively (mirrors the hand-reveal popup).
        const cards = this.game.followerHandCards(meId).filter(
            (c) => c.id !== Game.FOLLOWER_HIDDEN_ID
        );
        if (cards.length === 0) {
            // The status-bar button is already gated by handCount ≥ 1; be
            // defensive if a refresh left the gate stale.
            return;
        }

        const cost = this._playCost();
        const panel = this._buildRecruitPopup(
            `Play a Follower (${this._playCostLabel(cost)})`
        );

        const content = document.createElement('div');
        content.className = 'nr-follower-hand-popup-cards';
        panel.appendChild(content);

        cards.forEach((card) => {
            const el = this.game.createFollowerCard(card, 'nr-follower-card nr-trade-selectable');
            // Click-to-play: play this card and close (the cost is shown in the
            // title, so the player knows before clicking).
            el.addEventListener('click', () => {
                this.closePopup();
                this.bga.actions.performAction('actPlayFollower', { followerId: card.id });
            });
            content.appendChild(el);
        });
    }

    // ---- Row-discard popup (actDiscardFollowerRow, the 8th room-maker) ---

    /**
     * Open the row-discard overlay (actDiscardFollowerRow, rulebook p.9 step 2:
     * "If you wish to play your 8th Follower Card, you must first place one of your
     * other played Followers in the Follower discard pile"): the player's Follower
     * Row (face up, public to all players) as clickable cards; clicking one
     * discards it to the shared discard pile (and repacks the Row), freeing a slot
     * for an 8th play. Click-to-discard (like the play popup — one card). Shown
     * while the Row is full (≥ ROW_MAX) — the status-bar button is gated there. On
     * success the "recruitDeckChanged" (the row shrank / repacked) and
     * "recruitChanged" notifications redraw the Row and the buttons (the Row now
     * has room, so "Play a Follower" re-opens). Closes (cancels) on the backdrop,
     * the close button, or Escape.
     */
    openRowDiscardPopup() {
        const meId = Number((this.game.gamedatas && this.game.gamedatas.me) || 0);
        const cards = this.game.followerRowCards(meId);
        if (cards.length === 0) {
            // The status-bar button is already gated by rowCount ≥ ROW_MAX; be
            // defensive if a refresh left the gate stale.
            return;
        }

        const panel = this._buildRecruitPopup(_('Discard a Follower from your Row'));

        const content = document.createElement('div');
        content.className = 'nr-follower-hand-popup-cards';
        panel.appendChild(content);

        cards.forEach((card) => {
            const el = this.game.createFollowerCard(card, 'nr-follower-card nr-trade-selectable');
            // Click-to-discard: discard this Row card and close.
            el.addEventListener('click', () => {
                this.closePopup();
                this.bga.actions.performAction('actDiscardFollowerRow', { followerId: card.id });
            });
            content.appendChild(el);
        });
    }

    // ---- Discard-to-six popup (actDiscardToSix, step 3) ------------------

    /**
     * Open the discard-to-six overlay (actDiscardToSix, rulebook p.9 step 3: "If
     * you have more than 6 Follower Cards in your hand, discard down to 6 by
     * placing excess cards in the discard pile"): the player's own hand (face up)
     * as SELECTABLE cards; the player toggles exactly the excess (handCount -
     * HAND_MAX — a selected card gains a highlight ring + a 1./2./… order badge, a
     * click beyond the excess is ignored, the confirm button stays disabled until
     * exactly the excess is chosen), then confirms to discard them to the shared
     * discard pile (the hand is repacked). The excess is sent as a JSON string (the
     * backend's #[JsonParam]). Shown while the hand is over the cap (> HAND_MAX) —
     * the status-bar button is gated there. On success the "recruitDeckChanged" (
     * the hand shrank) and "recruitChanged" notifications redraw the hand and the
     * buttons. Closes (cancels) on the backdrop, the close button, or Escape.
     */
    openDiscardToSixPopup() {
        const meId = Number((this.game.gamedatas && this.game.gamedatas.me) || 0);
        const cards = this.game.followerHandCards(meId).filter(
            (c) => c.id !== Game.FOLLOWER_HIDDEN_ID
        );
        const excess = this._gates.handCount - RecruitAction.HAND_MAX;
        if (excess <= 0 || cards.length === 0) {
            // The status-bar button is already gated by handCount > HAND_MAX; be
            // defensive if a refresh left the gate stale.
            return;
        }

        const panel = this._buildRecruitPopup(
            `Discard ${excess} down to ${RecruitAction.HAND_MAX}`
        );

        // The selectable cards (the player's own hand, face-up).
        const content = document.createElement('div');
        content.className = 'nr-follower-hand-popup-cards';
        panel.appendChild(content);

        // The confirm footer (enabled only when exactly the excess is selected).
        const footer = document.createElement('div');
        footer.className = 'nr-trade-popup-footer';
        const confirm = document.createElement('button');
        confirm.className = 'nr-trade-popup-confirm';
        confirm.type = 'button';
        confirm.textContent =
            `Discard ${excess} Follower Card${excess === 1 ? '' : 's'}`;
        footer.appendChild(confirm);
        panel.appendChild(footer);

        // The selection (a Set, in selection order) and the rendered card
        // elements, keyed by card id.
        const selected = new Set();
        const cardEls = new Map();

        // Re-sync the visual selection (the 1./2./… badges + the highlight ring)
        // and the confirm button's enabled state after every toggle.
        const refresh = () => {
            confirm.disabled = selected.size !== excess;
            cardEls.forEach((el) => {
                el.querySelector('.nr-trade-select-badge')?.remove();
                el.classList.remove('nr-trade-selected');
            });
            let n = 1;
            selected.forEach((id) => {
                const el = cardEls.get(id);
                if (!el) {
                    return;
                }
                el.classList.add('nr-trade-selected');
                const badge = document.createElement('span');
                badge.className = 'nr-trade-select-badge';
                badge.textContent = String(n++);
                el.appendChild(badge);
            });
        };

        // Confirm: send the excess chosen cards (selection order) as a JSON string
        // (the backend's #[JsonParam] decodes it to an array) and close. On
        // success the "recruitDeckChanged" / "recruitChanged" notifications
        // re-render the hand and the buttons.
        confirm.addEventListener('click', () => {
            if (selected.size !== excess) {
                return;
            }
            const chosen = [...selected];
            this.closePopup();
            this.bga.actions.performAction('actDiscardToSix', { cards: JSON.stringify(chosen) });
        });

        cards.forEach((card) => {
            const el = this.game.createFollowerCard(card, 'nr-follower-card nr-trade-selectable');
            el.addEventListener('click', () => {
                if (selected.has(card.id)) {
                    selected.delete(card.id);
                } else if (selected.size < excess) {
                    // A click beyond the excess is ignored (discard exactly the
                    // excess down to the cap).
                    selected.add(card.id);
                }
                refresh();
            });
            cardEls.set(card.id, el);
            content.appendChild(el);
        });

        refresh();
    }

    /**
     * The Recruit button gates from an args object (getArgs / the
     * "recruitChanged" notification). Shared by onEnteringState and
     * notif_recruitChanged.
     *
     * @param {{power: number|null, handCount: number, rowCount: number, coins: number, influence: number, drawn: boolean, played: boolean}} args
     * @returns {{power: number|null, handCount: number, rowCount: number, coins: number, influence: number, drawn: boolean, played: boolean}}
     */
    _gatesFromArgs(args) {
        return {
            power: args.power == null ? null : Number(args.power),
            handCount: Number(args.handCount) || 0,
            rowCount: Number(args.rowCount) || 0,
            coins: Number(args.coins) || 0,
            influence: Number(args.influence) || 0,
            drawn: !!args.drawn,
            played: !!args.played,
        };
    }
}

/** Sail action (skeleton stub). */
class SailAction extends ActionStateBase {
    actionLabel() {
        return 'Sail';
    }
}

/** Build action (skeleton stub). */
class BuildAction extends ActionStateBase {
    actionLabel() {
        return 'Build';
    }
}

/**
 * Race action (rulebook p.12).
 *
 * The active player advances their Hippodrome wheel tokens by the action's power
 * (rulebook p.7): each power is one step, splittable across the 3 tracks. A
 * power-1 action gives 1 step (advance one track's wheel once); a power-2 action
 * gives 2 steps (advance one track twice, or two tracks once each). Each
 * "Advance <track>" button moves that track's wheel one step toward the finish
 * (stacking on occupied positions — the backend recomputes the stack), consuming
 * one of the `stepsRemaining` (the power plus the Artisan-bonus steps minus the
 * steps already advanced this action). The steps remaining are shown in the
 * status-bar title ("N steps remaining") and the log; the advance buttons are
 * enabled only while > 0.
 *
 * Some steps cost Horse resources (rulebook p.12): step 3->4 and 5->6 cost 1
 * Horse, step 7->8 costs 2 Horses (the cost is the position being left, from the
 * backend's Hippodrome::stepHorseCost). A step the player cannot afford is not
 * taken, so its "Advance" button is omitted (gated on `horses >=
 * stepHorseCost[track]`, the same gate the backend enforces in actAdvanceWheel);
 * an affordable costly step names its cost in the button label (e.g. "Advance Red
 * (1 horse)"). Taking a costly step deducts the Horses from the player's board
 * (the "resourcesChanged" notification redraws it).
 *
 * In addition to the power steps the player may, any number of times while they
 * hold available Artisans (the `artisans` gate), spend one for an extra step
 * ("Spend Artisan (+1 step)" → actSpendArtisanForStep, rulebook p.12 step 2:
 * "discard 1 Artisan from the Available Artisan Area to advance 1 extra space —
 * they become charioteers"): the backend removes one Artisan from the board and
 * raises the step budget, which the player then spends with the advance buttons.
 * The button is enabled only while `artisans` > 0 and re-gates after each spend.
 *
 * Each sub-action (advance or Artisan-spend) is an in-state action (no state
 * transition), so the status-bar buttons + title are re-rendered by the
 * "raceChanged" notification (NOT onEnteringState); the board wheels by the
 * "wheelMoved" notification (an advance) and the player board by the
 * "resourcesChanged" notification (an Artisan-spend, or a step that spent Horses). The two completions from the
 * base are mutually exclusive (rulebook p.7: forfeit OR take sub-actions, not
 * both): Forfeit (actForfeit) while no advance OR Artisan-spend has been taken,
 * End Action (actFinish) once at least one has.
 *
 * The golden-wheel reward (rulebook p.12) is implemented: when a wheel LANDS on
 * step 4 or step 6 (0-based positions 3 or 5 — the same "line crossings" whose
 * entry costs a Horse, Hippodrome::isRewardPosition), the backend sets the
 * rewardPending flag and the front end shows TWO choice buttons (and hides the
 * advance / Artisan / completion buttons): "Take Achievement Token" (one of the
 * player's unclaimed tokens — shown only while unclaimed > 0, performing
 * actClaimRaceRewardAchievement) and "Gain +1 Influence" (always shown, performing
 * actClaimRaceRewardInfluence; the over-8 overflow becomes a Coin on the backend).
 * Claiming the reward clears rewardPending (via "raceChanged"), re-opening the
 * advance / End Action buttons; the unclaimed stacks are redrawn by the
 * "unclaimedAchievementsChanged" notification (the player board by "resourcesChanged").
 */
class RaceAction extends ActionStateBase {
    /** The action's power (rulebook p.7), from getArgs / raceChanged. */
    _power = null;
    /** The steps not yet spent this action (the power plus the Artisan-bonus
     *  steps minus the steps advanced); gates the advance buttons (> 0) and the
     *  title's "N steps remaining". */
    _stepsRemaining = 0;
    /** The player's available Artisans (the "Spend Artisan (+1 step)" button is
     *  enabled while > 0); from getArgs / raceChanged. */
    _artisans = 0;
    /** The player's Horse resource count; gates the advance buttons that cost
     *  Horses (a track's advance is enabled only while `horses >=
     *  stepHorseCost[track]`); from getArgs / raceChanged. */
    _horses = 0;
    /** The per-track Horse cost of the NEXT step (the cost of advancing that
     *  track's wheel one step from its current position, from the backend's
     *  Hippodrome::stepHorseCost); from getArgs / raceChanged. */
    _stepHorseCost = {};
    /** Whether a golden-wheel reward is still pending (a wheel just landed on step
     *  4 or step 6 and the player has not yet claimed it); from getArgs /
     *  raceChanged. When true the status bar shows the two reward-choice buttons
     *  (and hides the advance / completion buttons) until it is claimed. */
    _rewardPending = false;
    /** The player's unclaimed-Achievement count (the "Take Achievement Token"
     *  reward button is shown only while > 0; the "Gain +1 Influence" button is
     *  always available); from getArgs / raceChanged. */
    _unclaimed = 0;

    actionLabel() {
        return 'Race';
    }

    /**
     * Store the Race button gates (power + stepsRemaining) and the Forfeit /
     * End-Action gate from the sub-state args, then set the title (with the steps
     * remaining) and render the buttons. Overrides the base onEnteringState (which
     * sets a plain "<name> (<power>) action" title) to show the steps remaining.
     *
     * @param {ActionSubStateArgs & {stepsRemaining: number, artisans: number}} args
     * @param {boolean} isCurrentPlayerActive
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this._applyRaceArgs(args);
        this._subactionTaken = !!args.subactionTaken;
        this._setRaceTitle(isCurrentPlayerActive);
        this.renderActionButtons(isCurrentPlayerActive);
    }

    /**
     * Render the Race sub-state's controls in the top status bar: the three
     * "Advance <track>" buttons (one per track, red / blue / white top-to-bottom),
     * each enabled while steps remain; the "Spend Artisan (+1 step)" button
     * (enabled while the player holds available Artisans, independent of the steps
     * remaining); then the single completion — Forfeit or End Action, mutually
     * exclusive (the `_subactionTaken` gate). Shown only to the active player.
     *
     * @param {boolean} isCurrentPlayerActive
     */
    renderActionButtons(isCurrentPlayerActive) {
        if (!isCurrentPlayerActive) {
            return;
        }
        this.bga.statusBar.removeActionButtons();

        // 0. Golden-wheel reward (rulebook p.12): a wheel just landed on step 4 or
        //    step 6, so the player must claim a reward BEFORE advancing again or
        //    ending the action. Show ONLY the two choice buttons (and hide the
        //    advance / Artisan / completion buttons, which are gated off by
        //    requireNoPendingReward on the backend):
        //      - "Take Achievement Token": one of the player's UNCLAIMED Achievement
        //        tokens (the Hippodrome supply drops by 1, the player's held tokens
        //        rise by 1); shown only while the player still holds unclaimed
        //        tokens (`_unclaimed > 0`).
        //      - "Gain +1 Influence": +1 Influence (always available; the over-8
        //        overflow becomes a Coin, handled on the backend).
        if (this._rewardPending) {
            if (this._unclaimed > 0) {
                this.bga.statusBar.addActionButton(_('Take Achievement Token'), () => this.onClaimRewardAchievement());
            }
            this.bga.statusBar.addActionButton(_('Gain +1 Influence'), () => this.onClaimRewardInfluence());
            return;
        }

        // 1. One "Advance <track>" button per track, enabled while steps remain AND
        //    the step's Horse cost can be met (rulebook p.12 — step 3->4 / 5->6 cost
        //    1 Horse, step 7->8 costs 2 Horses; a step the player cannot afford is
        //    not taken, so its button is omitted — the same gate the backend
        //    enforces in actAdvanceWheel). Each advances that track's wheel one step
        //    (consuming one step); the steps remaining are shown in the title (see
        //    _setRaceTitle). When the step costs Horses the label names the cost
        //    (e.g. "Advance Red (1 horse)") so the player knows before clicking.
        if (this._stepsRemaining > 0) {
            for (const track of Game.RACE_TRACKS) {
                // The Horse cost of this track's next step (0 when the step is free
                // or the backend sent no cost map). An unaffordable step is skipped
                // (no button): the player cannot take it.
                const cost = Number(this._stepHorseCost[track]) || 0;
                if (cost > this._horses) {
                    continue;
                }
                const label = cost > 0
                    ? _('Advance ' + Game.trackLabel(track) + ' (' + (cost === 1 ? '1 horse' : cost + ' horses') + ')')
                    : _('Advance ' + Game.trackLabel(track));
                this.bga.statusBar.addActionButton(label, () => this.onAdvance(track));
            }
        }

        // 2. "Spend Artisan (+1 step)": spend one available Artisan for an extra
        //    step (actSpendArtisanForStep, rulebook p.12 step 2). Enabled while
        //    the player holds available Artisans — independent of stepsRemaining
        //    (spending an Artisan can buy a step even after the power is spent).
        if (this._artisans > 0) {
            this.bga.statusBar.addActionButton(_('Spend Artisan (+1 step)'), () => this.onSpendArtisan());
        }

        // 3/4. The completion is mutually exclusive (rulebook p.7: forfeit OR take
        //       sub-actions, not both): Forfeit is shown only while no advance OR
        //       Artisan-spend has been taken, End Action only once one has (or all
        //       steps are spent).
        if (!this._subactionTaken) {
            this.bga.statusBar.addActionButton(_('Forfeit'), () => this.onForfeit());
        } else {
            this.bga.statusBar.addActionButton(_('End Action'), () => this.onEndAction());
        }
    }

    /**
     * Advance the given track's wheel one step (actAdvanceWheel): spend one of the
     * action's steps. On success the "wheelMoved" / "raceChanged" notifications
     * redraw the board and re-render the buttons + title.
     *
     * @param {string} track one of Game.RACE_TRACKS (red / blue / white)
     */
    onAdvance(track) {
        this.bga.actions.performAction('actAdvanceWheel', { track }).then(() => {});
    }

    /**
     * Spend one available Artisan for an extra step (actSpendArtisanForStep,
     * rulebook p.12 step 2). On success the "resourcesChanged" / "raceChanged"
     * notifications redraw the player board (the spent Artisan) and re-render the
     * buttons + title (the extra step raises stepsRemaining; the button re-gates on
     * the new Artisan count; Forfeit closes, End Action opens).
     */
    onSpendArtisan() {
        this.bga.actions.performAction('actSpendArtisanForStep', {}).then(() => {});
    }

    /**
     * Claim the golden-wheel reward as an Achievement token (actClaimRaceReward
     * Achievement, rulebook p.12): one of the player's unclaimed tokens. On success
     * the "resourcesChanged" notification redraws the player board (the held token
     * +1), the "unclaimedAchievementsChanged" notification redraws the Hippodrome
     * unclaimed stacks (the count -1), and the "raceChanged" notification re-renders
     * the buttons + title (the reward is cleared, so the advance / End Action
     * buttons re-open).
     */
    onClaimRewardAchievement() {
        this.bga.actions.performAction('actClaimRaceRewardAchievement', {}).then(() => {});
    }

    /**
     * Claim the golden-wheel reward as +1 Influence (actClaimRaceRewardInfluence,
     * rulebook p.12): +1 Influence (the over-8 overflow becomes a Coin, handled on
     * the backend). On success the "resourcesChanged" notification redraws the
     * player board (the +1 Influence, or the Coin on overflow), and the
     * "raceChanged" notification re-renders the buttons + title (the reward is
     * cleared, so the advance / End Action buttons re-open).
     */
    onClaimRewardInfluence() {
        this.bga.actions.performAction('actClaimRaceRewardInfluence', {}).then(() => {});
    }

    /**
     * Parse the Race button gates from an args object (getArgs / the
     * "raceChanged" notification). Shared by onEnteringState and notif_raceChanged.
     *
     * @param {{power: number|null, stepsRemaining: number, artisans: number, horses: number, stepHorseCost: Record<string, number>}} args
     */
    _applyRaceArgs(args) {
        this._power = args.power == null ? null : Number(args.power);
        this._stepsRemaining = Number(args.stepsRemaining) || 0;
        this._artisans = Number(args.artisans) || 0;
        // The Horse gate (rulebook p.12): the player's Horse count + the per-track
        // cost of the NEXT step (a missing map is treated as no cost on any track).
        this._horses = Number(args.horses) || 0;
        this._stepHorseCost = (args.stepHorseCost && typeof args.stepHorseCost === 'object')
            ? args.stepHorseCost
            : {};
        // The golden-wheel-reward gate (rulebook p.12): whether a wheel just landed
        // on step 4 / step 6 and the reward is still unresolved (drives the two
        // reward-choice buttons), and the player's unclaimed-Achievement count
        // (gates the "Take Achievement Token" button on > 0).
        this._rewardPending = !!args.rewardPending;
        this._unclaimed = Number(args.unclaimed) || 0;
    }

    /**
     * Set the status-bar title for the Race action, including the steps remaining
     * (the "message to the player"): e.g. "Race (2) action — You · 2 steps
     * remaining" (singular/plural), or "… · all steps used" once spent.
     *
     * @param {boolean} isCurrentPlayerActive
     */
    _setRaceTitle(isCurrentPlayerActive) {
        const who = isCurrentPlayerActive ? _('You') : _('${actplayer}');
        const name = this.actionLabel();
        const powerLabel = this._power == null ? name : `${name} (${this._power})`;
        const steps = this._stepsRemaining;
        const stepsText = steps === 0
            ? 'all steps used'
            : `${steps} ${steps === 1 ? 'step' : 'steps'} remaining`;
        let title = `${powerLabel} action — ${who} · ${stepsText}`;
        // When a golden-wheel reward is pending (a wheel just landed on step 4 /
        // step 6), append a prompt so the player knows to claim it (the two choice
        // buttons are shown by renderActionButtons).
        if (this._rewardPending) {
            title += ' · claim the golden-wheel reward';
        }
        this.bga.statusBar.setTitle(title);
    }
}


/** Produce action (skeleton stub). */
class ProduceAction extends ActionStateBase {
    actionLabel() {
        return 'Produce';
    }
}

// The size of a chariot token (and the face-down stack), in % of the board.
// This MUST match the width/height of .nr-chariot / .nr-chariot-stack in
// novaroma.css; it is used to place the stack's count badge at the pile's
// top-right corner (see renderChariotStack).
const CHARIOT_SIZE = 3.0;

// The size of a wheel token (a player's race position on a track), in % of the
// board. Only the TOP wheel of each stack (stack order 0) is a visible board
// token; the deeper wheels (order 1..) are revealed in that token's hover pop-up
// (renderWheel / .nr-wheel-stack-popup in novaroma.css), so a stack of up to 4
// wheels (every player at position 0 at game start) is a single token that
// expands on hover. This MUST match the width/height of .nr-wheel in novaroma.css.
const WHEEL_SIZE = 2.5;

// The z-index of a wheel token: above the board's other layers (the chariots at
// 5-7, the board at 1-10) and far below the hand-reveal popup (10000). Each slot
// has a single visible token (the top of the stack), so a single z-index
// suffices; on hover the token is lifted (and its pop-up sits above it — see
// .nr-wheel-stack-popup in novaroma.css).
const WHEEL_Z_BASE = 15;

// The size of an unclaimed-Achievement-token stack (one per player, the player's
// unclaimed supply in the Hippodrome), in % of the board. Only the stack is a
// visible board token (with the unclaimed count as a number badge inside it, like
// the player-board achievement token); this MUST match the width/height of
// .nr-unclaimed-achievement in novaroma.css (which is only a fallback — render
// UnclaimedAchievement sets it inline).
const UNCLAIMED_ACHIEVEMENT_SIZE = 2.6;

export class Game {
    /**
     * @param {Bga} bga
     */
    constructor(bga) {
        console.log('novaroma constructor');
        this.bga = bga;

        // The hand-reveal popup (see openFollowerHandPopup /
        // closeFollowerHandPopup): the open overlay element and its Escape
        // keydown handler (null when no popup is open).
        /** @type {HTMLElement | null} */
        this._followerHandPopup = null;
        /** @type {((e: KeyboardEvent) => void) | null} */
        this._followerHandPopupKeydown = null;

        // Declare the State classes
        this.emperorPhase = new EmperorPhase(this, bga);
        this.bga.states.register('EmperorPhase', this.emperorPhase);

        // Forum Phase: the per-player turn (place Patrician, resolve 2 actions,
        // claim an Achievement, end turn) and its eight action sub-states.
        this.forumTurn = new ForumTurn(this, bga);
        this.bga.states.register('ForumTurn', this.forumTurn);

        this.tradeAction = new TradeAction(this, bga);
        this.bga.states.register('TradeAction', this.tradeAction);
        this.upgradeAction = new UpgradeAction(this, bga);
        this.bga.states.register('UpgradeAction', this.upgradeAction);
        this.petitionAction = new PetitionAction(this, bga);
        this.bga.states.register('PetitionAction', this.petitionAction);
        this.recruitAction = new RecruitAction(this, bga);
        this.bga.states.register('RecruitAction', this.recruitAction);
        this.sailAction = new SailAction(this, bga);
        this.bga.states.register('SailAction', this.sailAction);
        this.buildAction = new BuildAction(this, bga);
        this.bga.states.register('BuildAction', this.buildAction);
        this.raceAction = new RaceAction(this, bga);
        this.bga.states.register('RaceAction', this.raceAction);
        this.produceAction = new ProduceAction(this, bga);
        this.bga.states.register('ProduceAction', this.produceAction);
        // NOTE: the GAME states (ForumPhase, CleanupPhase, NextPlayer, EndScore)
        // have no JS counterpart — the framework runs them server-side.

        // Uncomment the next line to show debug informations about state changes in the console. Remove before going to production!
        // this.bga.states.logger = console.log;
            
        // Here, you can init the global variables of your user interface
        // Example:
        // this.myGlobalValue = 0;
    }
    
    /*
        setup:
        
        This method must set up the game user interface according to current game situation specified
        in parameters.
        
        The method is called each time the game interface is displayed to a player, ie:
        _ when the game starts
        _ when a player refreshes the game page (F5)
        
        "gamedatas" argument contains all datas retrieved by your "getAllDatas" PHP method.
    */
    
    /**
     * @param {NovaRomaGamedatas} gamedatas
     */
    setup(gamedatas) {
        console.log("Starting game setup", gamedatas);
        this.gamedatas = gamedatas;

        // Layout, top to bottom (see the CSS for #nr-top / #nr-board /
        // #nr-other-players):
        //   1. #nr-top            — the viewing player's own board, with an empty
        //                           Mosaic slot beside it (the Mosaic board is
        //                           added later; the slot is reserved now so the
        //                           side-by-side layout is already in place).
        //   2. #nr-board          — the main game board (the Forum + Emperor area).
        //   3. #nr-other-players  — the other players' boards, stacked.
        const gameArea = this.bga.gameArea.getElement();
        gameArea.insertAdjacentHTML('beforeend', `
            <div id="nr-top">
                <div id="nr-self-board"></div>
                <div id="nr-self-mosaic"></div>
            </div>
            <div id="nr-board"></div>
            <div id="nr-other-players"></div>
        `);

        // Which player is viewing this page: their board goes at the top (self);
        // everyone else goes below the main board. The backend sends `me`
        // (the viewing player's id) in gamedatas.
        const meId = Number((this.gamedatas && this.gamedatas.me) || 0);

        // Render each player's board and put it in the right region.
        Object.values(gamedatas.players).forEach((player) => {
            const playerId = Number(player.id);

            // BGA-native per-player panel (the energy counter, wired to the
            // backend playerEnergy counter). Kept as the framework example.
            this.bga.playerPanels.getElement(playerId).insertAdjacentHTML('beforeend', `
                <span id="energy-player-counter-${playerId}"></span> Energy
            `);
            const counter = new ebg.counter();
            counter.create(`energy-player-counter-${playerId}`, {
                value: player.energy,
                playerCounter: 'energy',
                playerId: playerId,
            });

            // The viewing player's board goes in the top region; the others go
            // below the main board.
            const container = (meId && playerId === meId)
                ? document.getElementById('nr-self-board')
                : document.getElementById('nr-other-players');
            if (container) {
                container.appendChild(this.createPlayerBoard(player));
            }
        });

        // Set up action tiles in the Forum Area
        this.setupActionTiles();

        // Set up the Emperor tile at its stack position (face-up until the
        // Emperor is placed, then face-down) and the placed Emperor figure.
        this.setupEmperorStack();
        this.setupEmperorPlacement();

        // Set up the pieces already placed on the Forum this round (Patricians; a
        // Legionnaire in the 2P / Solo variants, later). This persistent layer is
        // what keeps a placed Patrician on the board for the whole round (until
        // Cleanup) — it is NOT redrawn per turn, so it survives the trip through
        // NextPlayer to the next player's turn. New placements are added live via
        // the "patricianPlaced" notification.
        this.setupForumPlacements();

        // Set up the Follower Offer (4 face-up cards in the bottom-left slots)
        // and the face-down draw-deck pile above it. A persistent board layer,
        // like the action tiles and the Emperor figure. The Recruit action draws
        // from the offer via a popup (RecruitAction::openDrawPopup, not by clicking
        // these board cards, so they stay display-only), and the offer / deck are
        // re-rendered after a Recruit by the "recruitDeckChanged" notification
        // (notif_recruitDeckChanged → setupFollowerOffer). The per-turn Follower
        // Offer refill is at turn end (rulebook p.9; NextPlayer::onEnteringState
        // → refillFollowerOffer), so the offer can be gapped mid-turn and is
        // topped up by the next notif_recruitDeckChanged.
        this.setupFollowerOffer();

        // Set up the Estate Tiles Offer + supply (rulebook setup step 7, feature
        // H, bottom-right): the 5 face-up offer tiles (4 basic in the upper row,
        // 1 special in the lower row) and the 2 face-down supply stacks (19 basic
        // + 6 special) with a count badge each. A persistent board layer, like the
        // Follower Offer and the action tiles. The Upgrade action's "Take an
        // Estate Tile" sub-action takes from the offer and refills from the
        // matching stack; the offer / stacks are then re-rendered by the
        // "estateOfferChanged" notification (notif_estateOfferChanged).
        this.setupEstateTilesOffer();

        // Set up the Hippodrome (the chariot-race area, above the Follower area):
        // the Favored and Upcoming chariots face up, and the available chariots
        // as a face-down stack. A persistent board layer, like the action tiles
        // and the Emperor figure. The 5 in-play tokens come from the backend
        // (gamedatas.hippodrome, seeded by setupHippodrome — the random 5 of 9 —
        // then rotated by the Cleanup phase's Favored Chariot step).
        this.setupHippodrome();

        // Set up the Hippodrome wheel tokens (the player race positions on the 3
        // tracks): one wheel per player per track, all at position 0 at game start
        // (rulebook setup step 10), fanned out per stack order. A persistent board
        // layer, like the chariots. The wheels come from the backend (gamedatas.
        // wheels, seeded by setupWheels — one per player per track — then moved
        // live by the Race action).
        this.setupWheels();

        // Set up the Hippodrome unclaimed-Achievement stacks (one per player with
        // a positive unclaimed count): each is the player's coloured token at its
        // board slot (the Nth player by id ascending takes the Nth slot), with the
        // unclaimed count as a number badge. A persistent board layer, like the
        // chariots and the wheels. The stacks come from the backend
        // (gamedatas.unclaimedAchievements, from the player table's
        // `player_achievements` — 3 unclaimed at setup, 0 once all 7 are claimed);
        // a stack with a 0 count is not drawn.
        this.setupUnclaimedAchievements();

        // Setup game notifications to handle (see "setupNotifications" method below)
        this.setupNotifications();

        console.log( "Ending game setup" );
    }

    /**
     * Render the Forum Area action tiles.
     *
     * This is a pure renderer: it does not decide where any tile goes. The
     * backend (ForumArea::buildRandomPlacement, persisted in setupNewGame)
     * decides the random layout and sends it in `gamedatas.forumActionPlacement`,
     * one entry per action with the exact CSS values needed to draw it:
     *
     *   { actionId, actionName, slotId, left, top, bgPosX, bgPosY }
     *
     * left/top       -> position of the tile on the board (% of board)
     * bgPosX/bgPosY  -> background-position of the tile's cell in the 4x2
     *                   action-tiles sprite (so the right art shows for each action)
     *
     * Because both position and sprite cell come from the same backend record,
     * the rendered board always matches the backend representation exactly.
     */
    setupActionTiles() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }

        const placements = (this.gamedatas && this.gamedatas.forumActionPlacement) || [];

        if (placements.length === 0) {
            // No placement yet (e.g. the forum_action table has not been created
            // for this table). Log so it is visible during development; the rest
            // of the board still renders.
            console.warn('setupActionTiles: no forumActionPlacement in gamedatas; Forum Area left empty.');
            return;
        }

        // Render one tile per backend record, in backend (slot) order.
        placements.forEach((placement) => {
            const el = document.createElement('div');
            el.id = placement.actionId;
            el.className = 'nr-action-tile';
            el.title = placement.actionName;

            // Bookkeeping for debugging / inspection.
            el.dataset.actionName = placement.actionName;
            el.dataset.slotId = String(placement.slotId);

            // Position the tile on the board (from the slot the backend assigned).
            el.style.left = `${placement.left}%`;
            el.style.top = `${placement.top}%`;

            // Select this action's cell in the 4x2 sprite. This is what makes
            // each tile show the correct art instead of all showing cell (0,0).
            el.style.backgroundPosition = `${placement.bgPosX}% ${placement.bgPosY}%`;

            el.addEventListener('click', () => {
                console.log('Action tile clicked:', placement.actionId, placement.actionName);
                // TODO: dispatch the action (e.g. performAction('actXxx')) when
                //       action tiles become clickable.
            });

            board.appendChild(el);
        });
    }

    /**
     * Render the placed Emperor figure (img/emperor.png) on the Forum, at the
     * grid cell the first player chose this round.
     *
     * @param {EmperorPlacement | null} placement the placed Emperor (from
     *   Game::getEmperorPlacement / emperor_placement), or null before the
     *   Emperor has been placed this round (renders nothing).
     */
    renderEmperorFigure(placement) {
        const board = document.getElementById('nr-board');
        if (!board || !placement) {
            return;
        }

        const el = document.createElement('div');
        el.id = 'nr-emperor';
        el.className = 'nr-emperor';
        el.title = _('Emperor');

        // Remove any previously rendered figure so a re-render (e.g. a live
        // placement notification followed by a setup re-run) does not create a
        // duplicate element with the same id.
        document.getElementById('nr-emperor')?.remove();

        // Bookkeeping for debugging / inspection.
        el.dataset.emperorId = placement.emperorId;
        el.dataset.gridX = String(placement.gridX);
        el.dataset.gridY = String(placement.gridY);

        // Position the figure on the Forum (from the grid cell the backend sent).
        el.style.left = `${placement.left}%`;
        el.style.top = `${placement.top}%`;

        board.appendChild(el);
    }

    /**
     * Render the top Emperor tile at its stack position (top right of the Forum).
     *
     * The tile is drawn face-up (its two placement positions visible on the tile)
     * until the Emperor has been placed this round, then face-down (the back of a
     * tile) once the revealed tile is discarded and the stack has shrunk by one.
     * The number of tiles remaining is shown as hover text in both cases.
     *
     * The face uses the 4x2 sprite (img/emperor-tiles-8.png); the correct cell is
     * selected by the inline background-position (bgPosX/bgPosY) sent by the
     * backend. Hovering the face enlarges it 3x (see .nr-emperor-tile:hover in
     * novaroma.css). The back uses img/emperor-tile-back.png (no sprite cell).
     *
     * @param {EmperorTopTile | null} tile the current top tile, or null when the
     *   stack is empty (renders nothing).
     * @param {boolean} showFace draw the face (true, before placement) or the
     *   back (false, after placement).
     */
    renderEmperorTile(tile, showFace) {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }

        if (!tile) {
            // No emperor top tile (e.g. the emperor_stack table has not been
            // created for this table, or the stack is exhausted). Log so it is
            // visible during development.
            console.warn('renderEmperorTile: no emperorTopTile; Emperor stack left empty.');
            return;
        }

        // Remove any previously rendered stack element so a re-render (e.g. the
        // live placement notification) does not leave a stale face/back behind.
        document.getElementById('nr-emperor-stack')?.remove();

        const el = document.createElement('div');
        el.id = 'nr-emperor-stack';
        // Face (before placement) uses the 4x2 sprite; back (after) uses the tile back.
        el.className = showFace ? 'nr-emperor-tile' : 'nr-emperor-tile-back';
        // Hover text shows how many Emperor tiles are left in the stack.
        el.title = `${tile.count} Emperor ${tile.count === 1 ? 'Tile' : 'Tiles'}`;

        // Position the tile on the board (stack position from the backend).
        el.style.left = `${tile.left}%`;
        el.style.top = `${tile.top}%`;

        // For the face, select this tile's cell in the 4x2 sprite.
        if (showFace) {
            el.style.backgroundPosition = `${tile.bgPosX}% ${tile.bgPosY}%`;
        }

        board.appendChild(el);
    }

    /**
     * Remove the rendered Emperor figure and stack (before re-rendering after a
     * placement, so the live notification does not leave a stale element).
     */
    removeEmperorElements() {
        document.getElementById('nr-emperor')?.remove();
        document.getElementById('nr-emperor-stack')?.remove();
    }

    /**
     * Set up the placed Emperor figure from gamedatas.emperorPlacement.
     */
    setupEmperorPlacement() {
        this.renderEmperorFigure((this.gamedatas && this.gamedatas.emperorPlacement) || null);
    }

    /**
     * Set up the Emperor tile at its stack position from gamedatas.
     *
     * Until the Emperor is placed this round (gamedatas.emperorPlacement is null)
     * the top tile is shown face-up (its two positions visible, hover to enlarge);
     * after placement the revealed tile is discarded and the (shorter) stack is
     * shown face-down.
     */
    setupEmperorStack() {
        const gd = this.gamedatas || {};
        const tile = gd.emperorTopTile || null;
        const placed = gd.emperorPlacement || null;
        // Face up before the Emperor is placed this round; face-down afterwards.
        this.renderEmperorTile(tile, placed === null);
    }

    // -------------------------------------------------------------------------
    // Forum placements (the persistent Patrician / Legionnaire layer).
    // -------------------------------------------------------------------------

    /**
     * Render the pieces already placed on the Forum this round (Patricians now;
     * a Legionnaire in the 2P / Solo variants, later) from gamedatas.forumPlacements
     * (Game::getForumPlacements, the forum_placement table).
     *
     * This is a PERSISTENT board layer, like the action tiles and the Emperor
     * figure: it is drawn once here in setup() and then kept in sync live — a new
     * Patrician is added by the "patricianPlaced" notification
     * (notif_patricianPlaced), and the whole layer is cleared + redrawn here on a
     * page refresh (setup re-runs). Crucially it is NOT tied to a turn, so a placed
     * Patrician stays on the Forum for the whole round (until Cleanup recalls it)
     * and is visible on every player's turn — this is the fix for the marker
     * vanishing when its placing player's turn ended.
     *
     * Idempotent: clearForumPlacements() first, so a setup re-run (or a future
     * "recall" notification) does not leave a stale element behind.
     */
    setupForumPlacements() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Clear any previously rendered placements (idempotent across setup re-runs).
        this.clearForumPlacements();

        const placements = (this.gamedatas && this.gamedatas.forumPlacements) || [];
        placements.forEach((placement) => this.renderForumPlacement(placement));
    }

    /**
     * Render one Forum placement (a piece placed this round) on its grid cell.
     * Only a Patrician (kind 1) is drawn in the standard game; a Legionnaire
     * (kind 2, the 2P / Solo variant) is a later step and is skipped for now.
     *
     * The marker carries an extra `nr-forum-placement` class (on top of the
     * colour-specific `.nr-patrician` from renderForumPatrician) so
     * clearForumPlacements can find and remove every placement (e.g. on a setup
     * re-run, or later a Cleanup "recall" notification) without tracking each
     * element.
     *
     * @param {ForumPlacement} placement the placement (from gamedatas / the notification)
     * @returns {HTMLElement|null} the marker element, or null when not drawn
     */
    renderForumPlacement(placement) {
        if (!placement || placement.kind !== 1) {
            // Only Patricians (kind 1) are placed in the standard game; a
            // Legionnaire (kind 2) is rendered later (2P / Solo variants).
            return null;
        }
        const el = renderForumPatrician(this, placement, placement.playerId);
        if (el) {
            // Tag it as a Forum-layer placement so clearForumPlacements can find it.
            el.classList.add('nr-forum-placement');
        }
        return el;
    }

    /**
     * Remove every Forum placement marker currently on the board (the persistent
     * Patrician / Legionnaire layer). Used to make setupForumPlacements idempotent
     * (so a setup re-run does not stack duplicates) and, later, to recall all
     * pieces in the Cleanup phase.
     */
    clearForumPlacements() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        board.querySelectorAll('.nr-forum-placement').forEach((el) => el.remove());
    }

    // -------------------------------------------------------------------------
    // Player boards.
    // -------------------------------------------------------------------------

    /**
     * Player colour -> player-board image base name. The four game colours
     * (gameinfos.jsonc `player_colors`) map to the four board images:
     *   800080 -> purple, ffff00 -> yellow, add8e6 (light) -> blue, ffc0cb -> pink.
     *
     * @type {Record<string, string>}
     */
    static PLAYER_BOARD_IMAGES = {
        '800080': 'purple',
        'ffff00': 'yellow',
        'add8e6': 'blue',
        'ffc0cb': 'pink',
    };

    /**
     * Resolve the player-board image base name for a player colour, e.g.
     * "800080" -> "purple". The colour is normalised (an optional leading '#'
     * is dropped and it is lower-cased) so the match is robust to how BGA
     * stores it; an unknown colour falls back to the first entry of
     * PLAYER_BOARD_IMAGES.
     *
     * The image file itself (img/<name>-player-board.jpg) is set in CSS via a
     * [data-board="<name>"] rule on the art element — exactly like the action
     * and Emperor tiles (whose background-image lives in CSS and JS only picks
     * the sprite cell). That keeps the URL resolved relative to the stylesheet,
     * not the page base URL.
     *
     * @param {string} color the player's colour (6-digit hex, optional '#')
     * @returns {string} the image base name, e.g. "purple"
     */
    static playerBoardName(color) {
        const key = String(color == null ? '' : color).replace('#', '').toLowerCase();
        return Game.PLAYER_BOARD_IMAGES[key] || Object.values(Game.PLAYER_BOARD_IMAGES)[0];
    }

    /**
     * The five tracked goods, in the player-board's left-to-right order
     * (rulebook / PlayerBoard::GOODS: wheat, wood, stone, wine, horse). Each
     * is a column on the `player` table (`player_<good>`) and a field on the
     * gamedatas player, and one column of the goods tracker (a 5x6 grid: 5
     * goods x 6 levels). The token image (img/<good>.png) is chosen in CSS via
     * [data-good]; the column X (GOOD_COLUMN_X) and the level Y (goodTrackY,
     * from the count) are set in JS. This list only drives the render order.
     *
     * @type {string[]}
     */
    static GOODS = ['wheat', 'wood', 'stone', 'wine', 'horse'];

    /**
     * Capitalise a good key for hover text, e.g. "wheat" -> "Wheat".
     *
     * @param {string} good
     * @returns {string}
     */
    static goodLabel(good) {
        return good.charAt(0).toUpperCase() + good.slice(1);
    }

    /**
     * The three race tracks, in board order (top to bottom): red, blue, white.
     * Matches Hippodrome::TRACK_COLORS (the TRACK_Y order), so the Race action's
     * "Advance <track>" buttons (Game.js RaceAction::renderActionButtons) line up
     * with the tracks as they are drawn. Each player has one wheel per track.
     *
     * @type {string[]}
     */
    static RACE_TRACKS = ['red', 'blue', 'white'];

    /**
     * Capitalise a track name for a button / hover label, e.g. "red" -> "Red".
     *
     * @param {string} track one of RACE_TRACKS
     * @returns {string}
     */
    static trackLabel(track) {
        return track.charAt(0).toUpperCase() + track.slice(1);
    }

    /**
     * The X position (%) of each good's column on the goods tracker, in
     * left-to-right order. The tracker is a 5x6 grid (5 good columns x 6
     * levels); these are the column centres, measured on the board art. The
     * token's row (Y) is its count (see goodTrackY), so the CSS only picks the
     * image (via [data-good]) and the JS sets the position.
     *
     * @type {Record<string, number>}
     */
    static GOOD_COLUMN_X = {
        wheat: 5.0,
        wood:  8.3,
        stone: 12.6,
        wine:  16.5,
        horse: 20.2,
    };

    /** Y (%) of the bottom row (level 0) of the goods tracker. */
    static GOOD_TRACK_Y_BOTTOM = 83.8;

    /** Y (%) gap between two consecutive rows of the goods tracker. */
    static GOOD_TRACK_STEP = 14.45;

    /**
     * The Y (%) of level `count` (0-5) on the goods tracker: level 0 is the
     * bottom row and level 5 the top row, evenly spaced by GOOD_TRACK_STEP.
     * This is the row the good's token sits at (the count is the level), so the
     * token climbs the tracker as the good increases — no count badge needed.
     *
     * @param {number} count the good's count (0-5)
     * @returns {number} Y position, % of board
     */
    static goodTrackY(count) {
        return Game.GOOD_TRACK_Y_BOTTOM - count * Game.GOOD_TRACK_STEP;
    }

    /**
     * Player colour -> cell of the influence-tokens.png 2x2 sprite, in
     * left-to-right, top-to-bottom order (the sprite is purple / blue / yellow
     * / pink). With CSS `background-size: 200% 200%`, the cell's {x, y} are the
     * background-position percentages. The colour is normalised like
     * playerBoardName; an unknown colour falls back to purple.
     *
     * @type {Record<string, {x: number, y: number}>}
     */
    static INFLUENCE_SPRITE_CELLS = {
        '800080': { x: 0, y: 0 },   // purple (top-left)
        'add8e6': { x: 50, y: 0 },  // blue   (top-right)
        'ffff00': { x: 0, y: 50 },  // yellow (bottom-left)
        'ffc0cb': { x: 50, y: 50 }, // pink   (bottom-right)
    };

    /**
     * The sprite cell of the influence token for a player colour (see
     * INFLUENCE_SPRITE_CELLS).
     *
     * @param {string} color the player's colour (6-digit hex, optional '#')
     * @returns {{x: number, y: number}} background-position percentages
     */
    static influenceSpriteCell(color) {
        const key = String(color == null ? '' : color).replace('#', '').toLowerCase();
        return Game.INFLUENCE_SPRITE_CELLS[key] || Game.INFLUENCE_SPRITE_CELLS['800080'];
    }

    /**
     * X (%) of influence square 1 on the board (bottom-centre track), measured
     * on the board art. The eight squares 1-8 sit INFLUENCE_TRACK_STEP apart;
     * square N is at INFLUENCE_TRACK_X0 + (N-1) * INFLUENCE_TRACK_STEP.
     */
    static INFLUENCE_TRACK_X0 = 32.2;

    /** X (%) gap between two consecutive influence squares (measured on the art). */
    static INFLUENCE_TRACK_STEP = 5.54;

    /**
     * Y (%) of the influence track. The 1-8 squares and the level-0 influence
     * indicator (the red shield) share one row; 88.0 is their common centre on
     * the board art.
     */
    static INFLUENCE_TRACK_Y = 88.0;

    /**
     * X (%) of the printed influence indicator — the red shield / eagle to the
     * left of square 1 — where the token sits when influence is 0. It is one
     * track step left of square 1 (INFLUENCE_TRACK_X0 - INFLUENCE_TRACK_STEP),
     * measured on the board art.
     */
    static INFLUENCE_INDICATOR_X = 26.6;

    /**
     * The X (%) of the influence token for a given influence level (0-8):
     *   - level 1-8 sits on the square matching the level (square 1 at
     *     INFLUENCE_TRACK_X0, each further level one square to the right);
     *   - level 0 sits on the printed influence indicator (the red shield to the
     *     left of square 1, INFLUENCE_INDICATOR_X).
     *
     * @param {number} level the influence level (0-8)
     * @returns {number} X position, % of board
     */
    static influenceSlotX(level) {
        if (level <= 0) {
            return Game.INFLUENCE_INDICATOR_X;
        }
        return Game.INFLUENCE_TRACK_X0 + (level - 1) * Game.INFLUENCE_TRACK_STEP;
    }

    /**
     * Build the DOM for one player's board: the player's name, then the player's
     * Follower area (the private "hand" card back + the public Follower row, see
     * renderFollowerArea), then the coloured player-board art, with the player's
     * current resources (goods, influence, artisans, coins, achievements)
     * overlaid on the board's printed slots, and the player's 3x3 Estate grid (the Production Area,
      * renderEstateGrid, from gamedatas.estateGrids) overlaid on the board's
      * right side. The Follower area sits ABOVE the
     * board art (a child of this board, between the name and the art), so it
     * reads as the player's active Follower line (rulebook p.9). The colour ->
     * image name is resolved here (the single source of truth for which art shows
     * for which colour, mirroring ForumArea / PlayerBoard); the image file is set
     * in CSS via the art's data-board attribute (so the URL resolves relative to
     * the stylesheet, like every other background image in this game).
     *
     * @param {NovaRomaPlayer} player
     * @returns {HTMLElement}
     */
    createPlayerBoard(player) {
        const playerId = Number(player.id);

        const board = document.createElement('div');
        board.className = 'nr-player-board';
        board.id = `player-board-${playerId}`;

        const name = document.createElement('div');
        name.className = 'nr-player-board-name';
        name.textContent = player.name;
        board.appendChild(name);

        // The player's Follower area: the private "hand" card back at the far
        // left and the public Follower row (the up-to-7 played cards) to its
        // right. It sits ABOVE the board art, so the row reads as the player's
        // active Follower line (rulebook p.9).
        board.appendChild(this.renderFollowerArea(playerId));

        const art = document.createElement('div');
        art.className = 'nr-player-board-art';
        art.dataset.board = Game.playerBoardName(player.color);
        board.appendChild(art);

        // Overlay the player's current resources on the board's printed slots
        // (goods tracker, influence track, artisan pool).
        this.renderPlayerResources(art, player);

        // Overlay the player's 3x3 Estate grid (the Production Area) on the
        // board's right side (renderEstateGrid, from gamedatas.estateGrids).
        this.renderEstateGrid(art, playerId);

        return board;
    }

    /**
     * Overlay a player's current resources on the board art's printed slots.
     * The art (img/<colour>-player-board.jpg) already prints the slot markers
     * (five goods icons bottom-left, the 1-8 influence track bottom-centre, and
     * the "≤3" Artisan pool lower-left); this adds the player's live values on
     * top, so the rendered board can never diverge from the backend player data:
     *
     *   - Goods: one token per good (img/<good>.png, image chosen in CSS via
     *     [data-good]) placed at the level = its count on the goods tracker
     *     (column X from GOOD_COLUMN_X, row Y from goodTrackY) — the token's
     *     position on the track is the value, so there is no count badge.
     *   - Influence: the player's coloured token (influence-tokens.png, cell
     *     chosen from the colour) on the square matching the level — always
     *     shown; at level 0 it sits on the printed influence indicator (the red
     *     shield to the left of square 1).
     *   - Artisans: a single artisan.png above the printed artisan when the
     *     count > 0, with the count shown as a number badge inside the figure
     *     (and as hover text); no figure / badge at 0.
     *   - Coins: a single coin (the silver head, img/silver-coin-head.png)
     *     above the printed artisan pool when the player has money, with the
     *     total coin count as a number badge inside the coin (and as hover
     *     text); no coin / badge at 0.
     *   - Achievements: a single token (img/<colour>-achievement-token.png, the
     *     player's coloured achievement) next to the coins when the player holds
     *     any, with the total count as a number badge inside the token (and as
     *     hover text); no token / badge at 0. The token image is colour-specific,
     *     so the colour -> image name is resolved here (playerBoardName) and the
     *     file is chosen in CSS via [data-board], like the board art.
     *   - Building blocks: a single colored cube (a plain square filled with the
     *     player's own colour, set inline from player.color) to the right of the
     *     achievement token when the player holds any, with the remaining count
     *     as a number badge inside the cube (and as hover text); no cube / badge
     *     at 0. The colour is the player's own (player.color), so there is no
     *     colour-specific image to resolve — only the box style is in CSS.
     *   - Patricians: a single figure (img/<colour>-patrician.png, the player's
     *     coloured patrician) next to the artisan pool (to its right, on the
     *     artisan's row) when the player holds any, with the available count as
     *     a number badge inside the figure (and as hover text); no figure / badge
     *     at 0. Each round a player has 3 Patricians (placed on the Forum and
     *     recalled in Cleanup); the count is the number the player still holds
     *     (player.patricians, 3 at setup). The image is colour-specific, so the
     *     colour -> image name is resolved here (playerBoardName) and the file is
     *     chosen in CSS via [data-board], like the board art / achievement token.
     *
     * @param {HTMLElement} art the .nr-player-board-art element (positioned
     *   relative, so the children's percentages are relative to the board image)
     * @param {NovaRomaPlayer} player the player whose resources to render
     * @returns {void}
     */
    renderPlayerResources(art, player) {
        // --- Goods: one token per good, at the level = its count. ---
        // The goods tracker is a 1x6 vertical grid (level 0 at the bottom row,
        // level 5 at the top). Each good is a column (its X, GOOD_COLUMN_X); the
        // token's row (Y) is its count (goodTrackY). No count badge: the token's
        // position on the track is the value.
        Game.GOODS.forEach((good) => {
            const count = Number(player[good] ?? 0);
            const el = document.createElement('div');
            el.className = 'nr-good';
            el.dataset.good = good;
            el.style.left = `${Game.GOOD_COLUMN_X[good]}%`;
            el.style.top = `${Game.goodTrackY(count)}%`;
            el.title = `${Game.goodLabel(good)}: ${count}`;
            art.appendChild(el);
        });

        // --- Influence: the player's coloured token, always shown. For levels
        // 1-8 it sits on the square matching the level; at 0 it sits on the
        // printed influence indicator (the red shield to the left of square 1).
        // The token image is the player's cell of influence-tokens.png (chosen
        // from the colour); the square X comes from influenceSlotX. ---
        const influence = Number(player.influence ?? 0);
        const cell = Game.influenceSpriteCell(player.color);
        const el = document.createElement('div');
        el.className = 'nr-influence';
        el.style.left = `${Game.influenceSlotX(influence)}%`;
        el.style.top = `${Game.INFLUENCE_TRACK_Y}%`;
        el.style.backgroundPosition = `${cell.x}% ${cell.y}%`;
        el.title = `Influence: ${influence}`;
        art.appendChild(el);

        // --- Artisans: one figure above the printed artisan when the count > 0,
        // with the count as a number badge inside the figure (no badge at 0). ---
        const artisans = Number(player.artisans ?? 0);
        if (artisans > 0) {
            const el = document.createElement('div');
            el.className = 'nr-artisan';
            const badge = document.createElement('span');
            badge.className = 'nr-artisan-count';
            badge.textContent = String(artisans);
            el.appendChild(badge);
            el.title = `${artisans} ${artisans === 1 ? 'Artisan' : 'Artisans'}`;
            art.appendChild(el);
        }

        // --- Coins (money): a single coin (the silver head, a generic "coins"
        // icon) above the printed artisan pool when the player has money, with
        // the total coin count as a number badge inside the coin (no coin /
        // badge at 0). The count comes from player.coins (getCoins / addCoins on
        // the backend). ---
        const coins = Number(player.coins ?? 0);
        if (coins > 0) {
            const el = document.createElement('div');
            el.className = 'nr-coin';
            const badge = document.createElement('span');
            badge.className = 'nr-coin-count';
            badge.textContent = String(coins);
            el.appendChild(badge);
            el.title = `${coins} ${coins === 1 ? 'Coin' : 'Coins'}`;
            art.appendChild(el);
        }

        // --- Achievements: a single token (img/<colour>-achievement-token.png,
        // the player's coloured achievement) placed next to the coins when the
        // player holds any, with the total count as a number badge inside the
        // token (no token / badge at 0). The token image is colour-specific, so
        // the colour -> image name is resolved here (playerBoardName, the same
        // map as the board art) and the file is chosen in CSS via [data-board].
        // The count comes from player.achievements (getAchievements /
        // addAchievements on the backend; 4 at setup). ---
        const achievements = Number(player.achievements ?? 0);
        if (achievements > 0) {
            const el = document.createElement('div');
            el.className = 'nr-achievement';
            el.dataset.board = Game.playerBoardName(player.color);
            const badge = document.createElement('span');
            badge.className = 'nr-achievement-count';
            badge.textContent = String(achievements);
            el.appendChild(badge);
            el.title = `${achievements} ${achievements === 1 ? 'Achievement token' : 'Achievement tokens'}`;
            art.appendChild(el);
        }

        // --- Building blocks: a single colored cube (the player's own color)
        // to the right of the achievement token when the player holds any, with
        // the remaining count as a number badge inside the cube (and as hover
        // text); no cube / badge at 0. The color is the player's own
        // (player.color), set inline; the count comes from player.buildingblocks
        // (getBuildingBlocks / addBuildingBlocks on the backend; 20 at setup).
        const buildingBlocks = Number(player.buildingblocks ?? 0);
        if (buildingBlocks > 0) {
            const el = document.createElement('div');
            el.className = 'nr-buildingblock';
            el.style.backgroundColor = '#' + String(player.color ?? '').replace('#', '');
            const badge = document.createElement('span');
            badge.className = 'nr-buildingblock-count';
            badge.textContent = String(buildingBlocks);
            el.appendChild(badge);
            el.title = `${buildingBlocks} ${buildingBlocks === 1 ? 'Building Block' : 'Building Blocks'}`;
            art.appendChild(el);
        }

        // --- Patricians: a single figure (img/<colour>-patrician.png, the
        // player's coloured patrician) next to the artisan pool (to its right,
        // on the artisan's row) when the player holds any, with the available
        // count as a number badge inside the figure (no figure / badge at 0).
        // Each round a player has 3 Patricians (placed on the Forum and recalled
        // in Cleanup); the count is the number the player still holds
        // (player.patricians, 3 at setup). The image is colour-specific, so the
        // colour -> image name is resolved here (playerBoardName, the same map as
        // the board art / achievement token) and the file is chosen in CSS via
        // [data-board].
        const patricians = Number(player.patricians ?? 0);
        if (patricians > 0) {
            const el = document.createElement('div');
            el.className = 'nr-patrician-resource';
            el.dataset.board = Game.playerBoardName(player.color);
            const badge = document.createElement('span');
            badge.className = 'nr-patrician-resource-count';
            badge.textContent = String(patricians);
            el.appendChild(badge);
            el.title = `${patricians} ${patricians === 1 ? 'Patrician' : 'Patricians'}`;
            art.appendChild(el);
        }

        // --- Legionnaires: a single figure (img/legionnaire.png, one shared
        // image, NOT colour-specific) to the right of the patrician (on the
        // patrician's row) when the player holds any, with the available count
        // as a number badge inside the figure (no figure / badge at 0). Each
        // round a 2-player game gives every player 2 Legionnaires (placed on the
        // Forum after each Patrician and recalled in Cleanup); the count is the
        // number the player still holds (player.legionnaires, 2 at setup in a
        // 2-player game, 0 in every other variant). The image is the same for
        // every player, so it is a fixed CSS file (no colour -> image resolve,
        // no [data-board]).
        const legionnaires = Number(player.legionnaires ?? 0);
        if (legionnaires > 0) {
            const el = document.createElement('div');
            el.className = 'nr-legionnaire-resource';
            const badge = document.createElement('span');
            badge.className = 'nr-legionnaire-resource-count';
            badge.textContent = String(legionnaires);
            el.appendChild(badge);
            el.title = `${legionnaires} ${legionnaires === 1 ? 'Legionnaire' : 'Legionnaires'}`;
            art.appendChild(el);
        }
    }

    // -------------------------------------------------------------------------
    // Follower row / hand (per player, above the player board).
    // -------------------------------------------------------------------------
    //
    // Each player's Follower row (the up-to-7 played Follower Cards, public to
    // everyone) is rendered above their board art, with the private "hand" card
    // back at the far left and the row to its right (rulebook p.9). The hand is
    // PRIVATE: the backend
    // (Game::getFollowerDeckState) blanks the identity of any hand card not
    // owned by the viewer, so a player only ever sees their OWN hand's faces.
    // The hand card back (img/follower-card-back.png, labelled "Hand") is the
    // reveal mechanism: the owner clicks it to open a popup overlay of their
    // hand (openFollowerHandPopup); a non-owner sees the back (with the count)
    // but it is not clickable.
    //
    // The Follower-Row faces and the hand faces are the img/follower-cards.jpg
    // sprite cells (a 9x5 grid, background-size 900% 500%); the hand back is the
    // single img/follower-card-back.png. Both are data-only renders of
    // gamedatas.followerDeck (the single source of truth on the backend), so the
    // DOM can never diverge from it.

    /**
     * The DOM id the backend sends for a Follower Card that is private to a
     * player and not viewable by the current player (a card in another player's
     * hand; see Game::FOLLOWER_HIDDEN_ID). A hidden card's name / type / sprite
     * cell are blanked, so it is never rendered as a face — it is used only to
     * COUNT a non-owner's hand for the "Hand (N)" badge.
     *
     * @type {string}
     */
    static FOLLOWER_HIDDEN_ID = 'follower-hidden';

    // ---- Follower Offer + draw-deck geometry (main board, bottom-left) -------
    //
    // The Follower Offer (rulebook setup step 8) is 4 face-up cards in the 4
    // fixed slots printed at the bottom-left of the main board, and the Follower
    // draw deck is the face-down pile shown just above and to the left of it.
    //
    // The SLOTS are a fixed part of the printed board (NOT shuffled — only WHICH
    // card sits in each slot is random, decided by the backend
    // FollowerCards::followerOffer and sent in gamedatas.followerDeck as
    // location = "offer"), so their positions are constants here, exactly like the
    // player-board resource slots (GOOD_COLUMN_X / INFLUENCE_TRACK_*). Positions
    // are % of the square #nr-board (2048x2048), measured from the slot outlines.
    // Measured slot centres x = [13.38, 25.15, 37.01, 48.83], y = 84.30; a slot is
    // 10.74% wide x 14.99% tall (aspect 993/1386, the card's natural size).
    /** Top of the offer band, % of the board (left/top corner of a slot). */
    static FOLLOWER_OFFER_TOP = 76.81;
    /** Height of an offer slot, % of the board. */
    static FOLLOWER_OFFER_HEIGHT = 14.99;
    /** Width of an offer slot, % of the board. */
    static FOLLOWER_OFFER_WIDTH = 10.74;
    /**
     * The left edge of each of the 4 offer slots, % of the board (slot 0 =
     * leftmost). The 4 slots share the same top/width/height above; only the
     * left edge differs.
     *
     * @type {number[]}
     */
    static FOLLOWER_OFFER_LEFT = [8.01, 19.78, 31.62, 43.46];
    /**
     * The draw-deck pile is drawn a little smaller than an offer card (a single
     * img/follower-card-back.png). 0.85 = "a little smaller".
     */
    static FOLLOWER_DECK_SCALE = 0.85;

    // ---- Estate Tiles Offer + supply geometry (main board, bottom-right) -----
    //
    // The Estate Tiles Offer (rulebook setup step 7, feature H) is 5 face-up
    // Upgrade-Offer tiles in fixed slots printed at the bottom-right of the main
    // board, plus the 2 face-down supply stacks (19 basic + 6 special) shown as a
    // single back graphic each with a count badge. Only WHICH tile sits in each
    // offer slot is random (decided by the backend EstateTiles::supplyPlacement
    // and sent in gamedatas.estateTileOffer as location = "offer"); the SLOTS are
    // a fixed part of the printed board, so their positions are constants here
    // (like the FOLLOWER_OFFER_* slots / the player-board resource slots).
    //
    // LAYOUT (measured from img/NR_Main_board_assembly_TTS.jpg): a 5-slot UPPER
    // row (the 4 basic offer tiles, left to right, then the basic supply stack at
    // the far right — the 4 left-pointing arrows on the board show the basic
    // offer sliding left to refill from that stack) and a 2-slot LOWER row (the
    // 1 special offer tile on the left, then the special supply stack on the
    // right). A slot is ~4.4% square.
    //
    // POSITIONING: the constants below are the CENTRE of each slot (% of the
    // square #nr-board, 2048x2048); the CSS centres each tile/stack on its point
    // via transform: translate(-50%, -50%) (like the chariots / the unclaimed-
    // achievement stacks, whose board position is a printed point, not a grid
    // corner).
    /** Size of an estate-tile slot, % of the board (the tiles are square). */
    static ESTATE_OFFER_SIZE = 4.4;
    /** Centre Y of the upper offer row, % of the board (4 basic offer + the basic stack). */
    static ESTATE_UPPER_ROW_Y = 83.0;
    /** Centre Y of the lower offer row, % of the board (the special offer + the special stack). */
    static ESTATE_LOWER_ROW_Y = 89.1;
    /**
     * Centre X of each of the 4 basic offer slots, % of the board (slot 0 =
     * leftmost). The 4 slots share the same centre Y (ESTATE_UPPER_ROW_Y) and
     * size (ESTATE_OFFER_SIZE); only the centre X differs.
     *
     * @type {number[]}
     */
    static ESTATE_BASIC_OFFER_X = [63.9, 69.5, 75.1, 80.6];
    /** Centre X of the basic supply stack (upper row, far right), % of the board. */
    static ESTATE_BASIC_STACK_X = 86.2;
    /** Centre X of the special offer tile (lower row, left), % of the board. */
    static ESTATE_SPECIAL_OFFER_X = 72.4;
    /** Centre X of the special supply stack (lower row, right), % of the board. */
    static ESTATE_SPECIAL_STACK_X = 77.9;

    // ---- Estate grid (the 3x3 Production Area on each player's board) --------
    //
    // The 3x3 grid (PlayerBoard::ESTATE_GRID_SIDE = 3) sits in the RIGHT portion
    // of the player-board art (img/<colour>-player-board.jpg, 3025x1607, ~1.88:1
    // wide), to the right of the resource trackers (goods / influence / coins /
    // artisans / achievements / building blocks / patricians / legionnaires, which
    // occupy the left ~51%). It is a fixed part of the printed board, so its
    // position is a constant here (like the offer slots on the main board), NOT
    // sent by the backend (getEstateGrid sends only the cell indices + labels +
    // the tile occupying each cell). The container is a square 3x3 CSS grid
    // (.nr-estate-grid in the CSS: aspect-ratio 1, grid-template repeat(3,1fr));
    // these constants set its left/top/width in % of the board art (the height
    // follows from the square aspect-ratio). The PRINTED Production Area on the
    // art is slightly taller than it is wide (~33.6% wide x ~67.6% tall, i.e.
    // ~1.07:1), so the square overlay is INScribed on the printed width (33.6% ->
    // 63.3% tall) and centred vertically, leaving a small even gap above and
    // below — that keeps the placed tiles inside the printed slots with no
    // spill-over (the old 37% square was too tall and spilled over the top).
    // Measured on the art; tune visually.
    /** Left edge of the estate grid, % of the player-board art width. */
    static ESTATE_GRID_LEFT = 57.9;
    /** Top edge of the estate grid, % of the player-board art height. */
    static ESTATE_GRID_TOP = 17.1;
    /** Width of the estate grid (the square container), % of the art width. */
    static ESTATE_GRID_WIDTH = 33.6;
    /** Side of the square estate grid (3 columns x 3 rows = 9 cells). */
    static ESTATE_GRID_SIDE = 3;

    /**
     * Build the Follower area for one player: the private "hand" card back at
     * the far left, with the public Follower row (the played cards) to its
     * right. It is appended above the player's board art (see createPlayerBoard)
     * so it reads as the player's active Follower line.
     *
     * @param {number} playerId the player whose Follower area to build
     * @returns {HTMLElement} the .nr-follower-area element
     */
    renderFollowerArea(playerId) {
        const area = document.createElement('div');
        area.className = 'nr-follower-area';
        area.dataset.playerId = String(playerId);

        // The private "hand" card back, at the far left of the area.
        area.appendChild(this.renderFollowerHandBack(playerId));

        // The public Follower row (the played cards), to the right of the hand.
        area.appendChild(this.renderFollowerRow(playerId));

        return area;
    }

    /**
     * Build the Follower row for one player: the up-to-7 played Follower Cards
     * (location = "row"), face-up and public to every player, in row-index order
     * (locationArg). A hand card is never in a row, so no hidden card can appear
     * here; the guard in createFollowerCard is purely defensive.
     *
     * @param {number} playerId the player whose Follower row to build
     * @returns {HTMLElement} the .nr-follower-row element
     */
    renderFollowerRow(playerId) {
        const row = document.createElement('div');
        row.className = 'nr-follower-row';
        row.dataset.playerId = String(playerId);

        const cards = this.followerRowCards(playerId);
        if (cards.length === 0) {
            // An empty row still renders a placeholder so the area keeps its
            // height and reads as "no Follower played yet".
            const empty = document.createElement('div');
            empty.className = 'nr-follower-row-empty';
            empty.textContent = _('no Follower played');
            row.appendChild(empty);
        }
        cards.forEach((card) => row.appendChild(this.createFollowerCard(card)));

        return row;
    }

    /**
     * The Follower-Row cards for one player (location = "row"), ordered by their
     * row index (locationArg). The Follower Row is public, so these are never
     * hidden (the backend hides only hand cards).
     *
     * @param {number} playerId
     * @returns {FollowerDeckCard[]}
     */
    followerRowCards(playerId) {
        const deck = (this.gamedatas && this.gamedatas.followerDeck) || [];
        return deck
            .filter((c) => c.location === 'row' && Number(c.ownerPlayerId) === Number(playerId))
            .sort((a, b) => Number(a.locationArg) - Number(b.locationArg));
    }

    /**
     * The hand cards for one player (location = "hand"), ordered by their hand
     * index (locationArg). For the viewer this is their own hand (real faces);
     * for a non-owner the backend blanks every card's identity (id =
     * FOLLOWER_HIDDEN_ID), so a non-owner only ever uses this list to COUNT the
     * hand (the "Hand (N)" badge), never to read a face.
     *
     * @param {number} playerId
     * @returns {FollowerDeckCard[]}
     */
    followerHandCards(playerId) {
        const deck = (this.gamedatas && this.gamedatas.followerDeck) || [];
        return deck
            .filter((c) => c.location === 'hand' && Number(c.ownerPlayerId) === Number(playerId))
            .sort((a, b) => Number(a.locationArg) - Number(b.locationArg));
    }

    /**
     * The Follower Offer cards (location = "offer"), ordered by their offer slot
     * (locationArg 0-3, left to right). The offer is PUBLIC to every player, so
     * (unlike a hand) every viewer sees every offer card's face.
     *
     * @returns {FollowerDeckCard[]}
     */
    followerOfferCards() {
        const deck = (this.gamedatas && this.gamedatas.followerDeck) || [];
        return deck
            .filter((c) => c.location === 'offer')
            .sort((a, b) => Number(a.locationArg) - Number(b.locationArg));
    }

    /**
     * The number of cards in the Follower draw deck (location = "deck") — the
     * face-down pile shown above the offer. This is the count badge on the deck
     * pile and its hover text; the Recruit action draws from it (see
     * RecruitAction::openDrawPopup).
     *
     * @returns {number}
     */
    followerDeckCount() {
        const deck = (this.gamedatas && this.gamedatas.followerDeck) || [];
        return deck.filter((c) => c.location === 'deck').length;
    }

    /**
     * The number of Follower Cards in the shared discard pile (location =
     * "discard"). The Recruit draw (actDrawFollowers) reshuffles this pile into a
     * new draw deck when the deck is short (rulebook p.9: "If you ever run out of
     * Follower cards, shuffle all the discarded Followers to form a new draw
     * deck"), so the front end's draw popup gates its confirm on deck + discard ≥
     * the cards to draw from the deck. The discard pile itself is not visualized
     * (it feeds the reshuffle only).
     *
     * @returns {number}
     */
    followerDiscardCount() {
        const deck = (this.gamedatas && this.gamedatas.followerDeck) || [];
        return deck.filter((c) => c.location === 'discard').length;
    }

    // ---- Follower Offer + draw-deck pile (main board, bottom-left) ----------
    //
    // Rendered on the main board (#nr-board), a persistent board layer like the
    // action tiles and the Emperor figure: drawn once in setup() and (in a later
    // step) kept in sync live.
    //
    //   - renderFollowerOffer: the 4 face-up offer cards (gamedatas.followerDeck,
    //     location = "offer") placed in the 4 fixed slots at the bottom-left of
    //     the board (FOLLOWER_OFFER_* geometry). Each card's FACE comes from the
    //     backend (which card, via its sprite cell); the slot POSITION is a fixed
    //     part of the printed board (a constant here).
    //   - renderFollowerDeck: the face-down draw-deck pile (a single
    //     img/follower-card-back.png) shown above and to the left of the offer,
    //     scaled a little smaller (FOLLOWER_DECK_SCALE), with a count badge.
    //
    // The Recruit action (now implemented, RecruitAction) draws from the offer via
    // a popup (openDrawPopup — it does NOT click these board cards, so they stay
    // display-only) and the deck, and the offer / deck (and the affected player's
    // row / hand) are re-rendered after a Recruit by the "recruitDeckChanged"
    // notification (notif_recruitDeckChanged → setupFollowerOffer +
    // _rebuildPlayerBoard), not a "followerMoved" one. The per-turn Follower
    // Offer refill (rulebook p.9: at turn end, slide the offer left to fill gaps
    // and refill from the top of the deck) runs at turn end in the backend
    // (NextPlayer::onEnteringState → refillFollowerOffer) and arrives on the next
    // notif_recruitDeckChanged; the per-round refresh and the other per-turn
    // offers (Shipping / Building / Basic Estate) are still later steps.

    /**
     * Set up the Follower Offer (4 face-up cards) and the face-down draw-deck
     * pile on the main board, from gamedatas.followerDeck. Idempotent (each
     * render clears its own elements first), so a setup re-run does not duplicate
     * them. Mirrors setupEmperorStack / setupForumPlacements.
     */
    setupFollowerOffer() {
        this.renderFollowerOffer();
        this.renderFollowerDeck();
    }

    /**
     * Render the 4 face-up Follower Offer cards in the 4 fixed slots at the
     * bottom-left of the main board (#nr-board). Each card's face (the
     * img/follower-cards.jpg sprite cell) comes from the backend
     * (gamedatas.followerDeck, location = "offer", sorted by offer slot); the
     * slot position (FOLLOWER_OFFER_*) is a fixed part of the printed board.
     * Idempotent: any previously rendered offer cards are removed first, so a
     * setup re-run (or the "recruitDeckChanged" notification) does not leave a
     * stale card behind.
     *
     * These board offer cards are display-only: the Recruit action draws from the
     * offer via a popup (RecruitAction::openDrawPopup), not by clicking them.
     */
    renderFollowerOffer() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Idempotent: clear any previously rendered offer cards first.
        board.querySelectorAll('.nr-follower-offer-card').forEach((el) => el.remove());

        // Map each offer card to its slot by locationArg (0-3, left to right).
        const bySlot = new Map();
        this.followerOfferCards().forEach((card) => bySlot.set(Number(card.locationArg), card));

        Game.FOLLOWER_OFFER_LEFT.forEach((left, slot) => {
            const card = bySlot.get(slot);
            if (!card) {
                // An empty slot: a Follower was drawn from the offer this turn and
                // the per-turn refill is at turn end (p.9), so the offer can be
                // short mid-turn. Skipped defensively (it is full at game start and
                // after a turn-end refill).
                return;
            }
            const el = this.createFollowerCard(card, 'nr-follower-offer-card');
            el.dataset.slot = String(slot);
            // Position the card in its slot (a fixed part of the printed board).
            el.style.left = `${left}%`;
            el.style.top = `${Game.FOLLOWER_OFFER_TOP}%`;
            el.style.width = `${Game.FOLLOWER_OFFER_WIDTH}%`;
            el.style.height = `${Game.FOLLOWER_OFFER_HEIGHT}%`;
            board.appendChild(el);
        });
    }

    /**
     * Render the face-down Follower draw-deck pile (a single
     * img/follower-card-back.png) just above and to the left of the offer, scaled
     * a little smaller (FOLLOWER_DECK_SCALE). A count badge shows how many cards
     * remain (followerDeckCount); the hover text spells it out. The pile is a
     * display-only face-down stack (like the Emperor stack back): the Recruit
     * action draws from it via a popup (RecruitAction::openDrawPopup), not by
     * clicking it, and the pile is re-rendered by the "recruitDeckChanged"
     * notification (setupFollowerOffer).
     *
     * Idempotent: the previous deck element (id "nr-follower-deck") is removed
     * first, so a setup re-run (or the "recruitDeckChanged" notification) does not
     * leave a stale pile behind.
     */
    renderFollowerDeck() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        document.getElementById('nr-follower-deck')?.remove();

        const count = this.followerDeckCount();
        // The pile is a little smaller than an offer card; aligned with the
        // offer's left edge and placed just above it (its bottom touches the
        // offer's top).
        const deckW = Game.FOLLOWER_OFFER_WIDTH * Game.FOLLOWER_DECK_SCALE;
        const deckH = Game.FOLLOWER_OFFER_HEIGHT * Game.FOLLOWER_DECK_SCALE;

        const el = document.createElement('div');
        el.id = 'nr-follower-deck';
        el.className = 'nr-follower-deck';
        el.dataset.count = String(count);
        el.style.left = `${Game.FOLLOWER_OFFER_LEFT[0]}%`;
        el.style.top = `${Game.FOLLOWER_OFFER_TOP - deckH}%`;
        el.style.width = `${deckW}%`;
        el.style.height = `${deckH}%`;
        el.title = `Follower deck: ${count} ${count === 1 ? 'card' : 'cards'}`;

        // The count badge (top-right corner, like the hand count badge).
        const badge = document.createElement('span');
        badge.className = 'nr-follower-deck-count';
        badge.textContent = String(count);
        el.appendChild(badge);

        board.appendChild(el);
    }

    /**
     * Build a single Follower Card face (a cell of the img/follower-cards.jpg
     * 9x5 sprite). The sprite cell (background-position) comes from the backend
     * (bgPosX/bgPosY); the name is a hover title and a small label at the card
     * bottom so it reads even when the card is scaled down in the row. A hidden
     * card (id = FOLLOWER_HIDDEN_ID, a private hand card not owned by the viewer)
     * is never rendered as a face — the callers never pass one, and this guard is
     * defensive.
     *
     * The `className` selects the sizing context (the default is the row/hand
     * card, .nr-follower-card, sized in px; the Follower Offer passes
     * .nr-follower-offer-card, sized in % of the main board). The face art and the
     * name label are identical in both contexts.
     *
     * @param {FollowerDeckCard} card
     * @param {string} [className] the card element's class (default
     *   "nr-follower-card")
     * @returns {HTMLElement} the follower card face element
     */
    createFollowerCard(card, className = 'nr-follower-card') {
        if (card.id === Game.FOLLOWER_HIDDEN_ID) {
            // Defensive: a hidden card is never shown as a face.
            const el = document.createElement('div');
            el.className = `${className} nr-follower-card-hidden`;
            return el;
        }

        const el = document.createElement('div');
        el.className = className;
        el.dataset.cardId = card.id;
        el.dataset.cardType = card.type;
        el.title = card.name;

        // Select this card's cell in the 9x5 sprite (the backend's cell).
        el.style.backgroundPosition = `${card.bgPosX}% ${card.bgPosY}%`;

        // The name label (readable even when the card is small in the row).
        const name = document.createElement('span');
        name.className = 'nr-follower-card-name';
        name.textContent = card.name;
        el.appendChild(name);

        return el;
    }

    // ---- Estate Tiles Offer + supply (main board, bottom-right) -------------
    //
    // Rendered on the main board (#nr-board), a persistent board layer like the
    // Follower Offer and the action tiles: drawn once in setup() and (in a later
    // step) kept in sync live.
    //
    //   - renderEstateOffer: the 5 face-up offer tiles (gamedatas.estateTileOffer,
    //     location = "offer") placed in the fixed slots at the bottom-right of the
    //     board — 4 basic in the upper row (ESTATE_BASIC_OFFER_X *
    //     ESTATE_UPPER_ROW_Y) and 1 special in the lower row (ESTATE_SPECIAL_OFFER_
    //     X * ESTATE_LOWER_ROW_Y). Each tile's FACE comes from the backend (which
    //     tile, via its sprite cell); the slot POSITION is a fixed part of the
    //     printed board (a constant here).
    //   - renderEstateStacks: the 2 face-down supply stacks (19 basic + 6 special),
    //     one per broad type (a single back graphic each, img/basic-estate-tile-
    //     back.png / img/special-estate-tile-back.png, selected by data-broad-type),
    //     with a count badge. The basic stack is the upper row far right (ESTATE_
    //     BASIC_STACK_X * ESTATE_UPPER_ROW_Y); the special stack is the lower row
    //     right (ESTATE_SPECIAL_STACK_X * ESTATE_LOWER_ROW_Y).
    //
    // The Upgrade action's "Take an Estate Tile" sub-action takes an offer tile,
    // slides the basic offer left, and refills from the matching stack (the
    // backend); the offer + stacks are then re-rendered by the
    // "estateOfferChanged" notification (notif_estateOfferChanged), like the
    // Follower Offer after a Recruit. These board tiles/stacks are display-only
    // (the tile is chosen in the Take-an-Estate-Tile popup, not by clicking them).

    /**
     * The 5 face-up offer tiles (gamedatas.estateTileOffer, location = "offer"),
     * split into the 4 basic (upper row) and the 1 special (lower row), each
     * sorted by its offer slot (locationArg). Mirrors followerOfferCards.
     *
     * @returns {{basic: EstateTileOfferTile[], special: EstateTileOfferTile[]}}
     */
    estateOfferTiles() {
        const offer = (this.gamedatas && this.gamedatas.estateTileOffer) || [];
        const byLocation = (broadType) => offer
            .filter((t) => t.location === 'offer' && t.broadType === broadType)
            .sort((a, b) => Number(a.locationArg) - Number(b.locationArg));
        return {
            basic: byLocation('basic'),
            special: byLocation('special'),
        };
    }

    /**
     * The number of face-down supply tiles of a given broad type — the count
     * badge on that stack (the basic stack, 19 at game start, or the special
     * stack, 6 at game start). Mirrors followerDeckCount.
     *
     * @param {string} broadType "basic" | "special"
     * @returns {number}
     */
    estateStackCount(broadType) {
        const offer = (this.gamedatas && this.gamedatas.estateTileOffer) || [];
        return offer.filter((t) => t.location === 'stack' && t.broadType === broadType).length;
    }

    /**
     * Set up the Estate Tiles Offer + supply on the main board (rulebook setup
     * step 7): the 5 face-up offer tiles and the 2 face-down supply stacks (with
     * a count badge each). Idempotent (each render clears its own elements
     * first), so a setup re-run does not duplicate them. Mirrors
     * setupFollowerOffer.
     */
    setupEstateTilesOffer() {
        this.renderEstateOffer();
        this.renderEstateStacks();
    }

    /**
     * Render the 5 face-up Estate Tiles Offer in the fixed slots at the bottom-
     * right of the main board (#nr-board): 4 basic tiles in the upper row
     * (ESTATE_BASIC_OFFER_X * ESTATE_UPPER_ROW_Y) and 1 special tile in the lower
     * row (ESTATE_SPECIAL_OFFER_X * ESTATE_LOWER_ROW_Y). Each tile's face (the
     * img/basic-estate-tiles.png or img/special-estate-tiles.png sprite cell)
     * comes from the backend (gamedatas.estateTileOffer, location = "offer"); the
     * slot position is a fixed part of the printed board (a constant here). The
     * CSS centres each tile on its slot centre (transform: translate(-50%, -50%)).
     * Idempotent: any previously rendered offer tiles are removed first, so a
     * setup re-run (or a later "estateOfferChanged" notification) does not leave a
     * stale tile behind.
     *
     * These board offer tiles are display-only: the Upgrade action's "Take an
     * Estate Tile" sub-action takes from the offer via its popup, not by clicking
     * them here.
     */
    renderEstateOffer() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Idempotent: clear any previously rendered offer tiles first.
        board.querySelectorAll('.nr-estate-offer-tile').forEach((el) => el.remove());

        const { basic, special } = this.estateOfferTiles();

        // The 4 basic offer tiles (upper row), by offer slot (locationArg 0-3).
        const basicBySlot = new Map();
        basic.forEach((tile) => basicBySlot.set(Number(tile.locationArg), tile));
        Game.ESTATE_BASIC_OFFER_X.forEach((left, slot) => {
            const tile = basicBySlot.get(slot);
            if (!tile) {
                // An empty slot (should not happen at game start, where the offer
                // is always full); skipped defensively.
                return;
            }
            const el = this.createEstateTile(tile, 'nr-estate-offer-tile');
            el.dataset.slot = String(slot);
            // Centre the tile on its slot (the CSS centres it via translate).
            el.style.left = `${left}%`;
            el.style.top = `${Game.ESTATE_UPPER_ROW_Y}%`;
            el.style.width = `${Game.ESTATE_OFFER_SIZE}%`;
            el.style.height = `${Game.ESTATE_OFFER_SIZE}%`;
            board.appendChild(el);
        });

        // The 1 special offer tile (lower row).
        if (special.length > 0) {
            const tile = special[0];
            const el = this.createEstateTile(tile, 'nr-estate-offer-tile');
            el.dataset.slot = 'special';
            el.style.left = `${Game.ESTATE_SPECIAL_OFFER_X}%`;
            el.style.top = `${Game.ESTATE_LOWER_ROW_Y}%`;
            el.style.width = `${Game.ESTATE_OFFER_SIZE}%`;
            el.style.height = `${Game.ESTATE_OFFER_SIZE}%`;
            board.appendChild(el);
        }
    }

    /**
     * Render the 2 face-down Estate Tiles supply stacks (the 19 basic + 6
     * special) on the main board (#nr-board): one per broad type, a single back
     * graphic each (img/basic-estate-tile-back.png / img/special-estate-tile-
     * back.png, selected by data-broad-type in the CSS), at its fixed slot, with a
     * count badge. The basic stack is the upper row far right (ESTATE_BASIC_STACK_
     * X * ESTATE_UPPER_ROW_Y); the special stack is the lower row right (ESTATE_
     * SPECIAL_STACK_X * ESTATE_LOWER_ROW_Y). A display-only face-down pile (like
     * the Follower deck / the chariot stack); the Upgrade action's "Take an
     * Estate Tile" sub-action draws from it. Idempotent: any previously rendered
     * stacks are removed first
     * (the token AND its count badge — the badge is a child of the token, so
     * removing the token removes it too).
     */
    renderEstateStacks() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Idempotent: clear any previously rendered stacks first.
        board.querySelectorAll('.nr-estate-stack').forEach((el) => el.remove());

        // The 2 fixed stacks: the basic stack (upper row, far right) and the
        // special stack (lower row, right). Each is a face-down pile at its slot
        // centre; the count (estateStackCount) is the number badge.
        const stacks = [
            { broadType: 'basic', left: Game.ESTATE_BASIC_STACK_X, top: Game.ESTATE_UPPER_ROW_Y, label: 'Basic' },
            { broadType: 'special', left: Game.ESTATE_SPECIAL_STACK_X, top: Game.ESTATE_LOWER_ROW_Y, label: 'Special' },
        ];

        for (const stack of stacks) {
            const count = this.estateStackCount(stack.broadType);
            const el = document.createElement('div');
            el.className = 'nr-estate-stack';
            // data-broad-type selects the back PNG (img/<broadType>-estate-tile-
            // back.png) in the CSS (like the unclaimed-achievement [data-board]
            // map); the size is set inline (ESTATE_OFFER_SIZE).
            el.dataset.broadType = stack.broadType;
            el.dataset.count = String(count);
            // Centre the stack on its slot (the CSS centres it via translate).
            el.style.left = `${stack.left}%`;
            el.style.top = `${stack.top}%`;
            el.style.width = `${Game.ESTATE_OFFER_SIZE}%`;
            el.style.height = `${Game.ESTATE_OFFER_SIZE}%`;
            el.title = `${count} ${stack.label} estate ${count === 1 ? 'tile' : 'tiles'} (supply stack)`;

            // The count badge (top-right corner, like the Follower deck badge).
            const badge = document.createElement('span');
            badge.className = 'nr-estate-stack-count';
            badge.textContent = String(count);
            el.appendChild(badge);

            board.appendChild(el);
        }
    }

    /**
     * Build a single Estate Tile face (a cell of the img/basic-estate-tiles.png
     * or img/special-estate-tiles.png sprite). The sprite cell (background-
     * position) and the sheet (basic / special, which selects the background-size
     * in the CSS) come from the backend (gamedatas.estateTileOffer: broadType +
     * bgPosX/bgPosY). The name is a hover title and a small label at the tile
     * bottom so it reads even when the tile is small. Mirrors createFollowerCard.
     *
     * @param {EstateTileOfferTile} tile
     * @param {string} [extraClass] an additional class added on top of the base
     *   "nr-estate-tile" (default none); the board offer passes
     *   "nr-estate-offer-tile", which in the CSS only ADDS a hover lift.
     * @returns {HTMLElement} the estate tile face element
     */
    createEstateTile(tile, extraClass = '') {
        const el = document.createElement('div');
        // The base class (nr-estate-tile) supplies the sprite styling (position,
        // the background-image/background-size per data-broad-type, the centring
        // transform); the extra class (if any) is added on top (e.g. the board
        // offer's nr-estate-offer-tile, which only adds a hover lift). Both must
        // be present — the base for the position + image, the extra for the
        // variant — so the element must never carry only the extra: that would
        // leave the tile unstyled (no position, no image) and invisible.
        el.className = extraClass ? `nr-estate-tile ${extraClass}` : 'nr-estate-tile';
        el.dataset.tileId = tile.id;
        // data-broad-type selects the sprite sheet + its background-size in the
        // CSS (basic = img/basic-estate-tiles.png at 400% 600%; special =
        // img/special-estate-tiles.png at 400% 200%), like the unclaimed-
        // achievement [data-board] map.
        el.dataset.broadType = tile.broadType;
        el.dataset.kind = tile.kind;
        el.dataset.singleUse = tile.singleUse ? '1' : '0';
        el.title = tile.name;

        // Select this tile's cell in its sheet (the backend's cell).
        el.style.backgroundPosition = `${tile.bgPosX}% ${tile.bgPosY}%`;

        // The name label (readable even when the tile is small on the board).
        const name = document.createElement('span');
        name.className = 'nr-estate-tile-name';
        name.textContent = tile.name;
        el.appendChild(name);

        return el;
    }

    /**
     * Overlay a player's 3x3 Estate grid (the Production Area) on the right side of
     * the board art (img/<colour>-player-board.jpg). The grid columns are labelled
     * stone/wood/wheat and the rows coin/wine/horse (PlayerBoard: the columns are
     * the raw materials, the rows the goods they produce); each cell is the
     * intersection (createEstateGridCell), showing a placed tile's FACE (its
     * sprite, like the shared Upgrade Offer tiles) when occupied, or a faint
     * col/row label when empty. The cell data (col / row / labels / the occupying
     * tile + its sprite fields) comes from the backend (gamedatas.estateGrids,
     * Game::getEstateGrid); the grid's position is a fixed part of the printed
     * board, so it is a constant here (ESTATE_GRID_*), NOT sent by the backend.
     * Idempotent: any previously rendered grid for this art is removed first, so a
     * setup re-run (or a later "estateGridChanged" notification, which re-runs this
     * in place) does not leave a stale grid behind.
     *
     * @param {HTMLElement} art the .nr-player-board-art element (positioned
     *   relative, so the container's percentages are relative to the board image)
     * @param {number} playerId the player whose grid to render
     * @returns {void}
     */
    renderEstateGrid(art, playerId) {
        // Idempotent: clear any previously rendered grid for this art first.
        art.querySelectorAll('.nr-estate-grid').forEach((el) => el.remove());

        const cells = (this.gamedatas && this.gamedatas.estateGrids
            && this.gamedatas.estateGrids[playerId]) || [];
        if (cells.length === 0) {
            // No grid data (a stale gamedatas); skip (the board art still shows its
            // printed Production Area, just without the live overlay).
            return;
        }

        art.appendChild(this.createEstateGrid(cells));
    }

    /**
     * Build the 3x3 Production Area grid container for a player (a square CSS grid
     * of 9 cells, .nr-estate-grid), positioned on the board art's right side at the
     * fixed ESTATE_GRID_* constants (left / top / width, the height following from
     * the square aspect-ratio set in the CSS). Each cell (createEstateGridCell)
     * carries its col/row and, when occupied, the placed tile's face. Used by
     * renderEstateGrid (the board overlay); the Take-an-Estate-Tile popup builds
     * its own grid from the same cells but in a normal-flow .nr-upgrade-popup-grid
     * (no absolute positioning).
     *
     * @param {EstateGridCell[]} cells the 9 cells (gamedatas.estateGrids[playerId])
     * @returns {HTMLElement} the .nr-estate-grid container
     */
    createEstateGrid(cells) {
        const grid = document.createElement('div');
        grid.className = 'nr-estate-grid';
        // Fixed position on the board art (a constant, like the offer slots): the
        // left / top / width in % of the art; the height follows from the square
        // aspect-ratio in the CSS (.nr-estate-grid: aspect-ratio 1).
        grid.style.left = `${Game.ESTATE_GRID_LEFT}%`;
        grid.style.top = `${Game.ESTATE_GRID_TOP}%`;
        grid.style.width = `${Game.ESTATE_GRID_WIDTH}%`;

        cells.forEach((cell) => {
            grid.appendChild(this.createEstateGridCell(cell));
        });
        return grid;
    }

    /**
     * Build one cell of a player's 3x3 Production Area grid (a .nr-estate-grid-
     * cell, with its col / row as data-col / data-row). An OCCUPIED cell shows the
     * placed tile's FACE (the same sprite rendering as the shared Upgrade Offer
     * tiles — createEstateTile, from the cell's sprite fields broadType / kind /
     * singleUse / bgPosX / bgPosY that the backend enriches onto known tiles), OR,
     * for an unknown tile id (a placeholder not in the EstateTiles catalog, e.g. a
     * test's fake id), only the tile NAME (no sprite — the backend sent no
     * broadType). An EMPTY cell shows a faint col/row label so the grid's
     * structure reads (which raw material / which good each cell is). Shared by the
     * board overlay (renderEstateGrid via createEstateGrid) and the
     * Take-an-Estate-Tile popup (which adds a click handler + a selection ring on
     * top of the returned cell element).
     *
     * @param {EstateGridCell} cell
     * @returns {HTMLElement} the .nr-estate-grid-cell element
     */
    createEstateGridCell(cell) {
        const occupied = !!cell.occupied;
        const el = document.createElement('div');
        el.className = occupied
            ? 'nr-estate-grid-cell nr-estate-grid-cell-occupied'
            : 'nr-estate-grid-cell nr-estate-grid-cell-empty';
        el.dataset.col = String(Number(cell.col));
        el.dataset.row = String(Number(cell.row));
        el.title = cell.label || '';

        if (occupied) {
            if (cell.broadType) {
                // A known tile: draw its face exactly like the offer tiles, by
                // mapping the cell's sprite fields onto the offer-tile shape
                // (createEstateTile reads id / name / broadType / kind / singleUse /
                // bgPosX / bgPosY).
                const face = this.createEstateTile({
                    id: cell.tile_id_str,
                    name: cell.tile_name,
                    broadType: cell.broadType,
                    kind: cell.kind,
                    singleUse: cell.singleUse,
                    bgPosX: cell.bgPosX,
                    bgPosY: cell.bgPosY,
                }, 'nr-estate-grid-tile');
                el.appendChild(face);
            } else {
                // An unknown id (not in the catalog): show only the name (no sprite
                // — the backend sent no broadType for it).
                const name = document.createElement('span');
                name.className = 'nr-estate-grid-tile-name';
                name.textContent = cell.tile_name || '';
                el.appendChild(name);
            }
        } else {
            // An empty cell: a col/row label, the raw material (column) on the
            // top line and the good (row) below, so it wraps to two lines (a
            // single "stone / coin" line crowds the cell and is hard to read).
            // The combined label is kept as the hover title.
            const label = document.createElement('span');
            label.className = 'nr-estate-grid-cell-label';
            label.title = cell.label || '';
            // Prefer the column/row parts the backend sends (colLabel / rowLabel);
            // fall back to splitting the combined label on the " / " separator.
            const parts = (cell.colLabel || cell.rowLabel)
                ? [cell.colLabel || '', cell.rowLabel || '']
                : String(cell.label || '').split(' / ').slice(0, 2);
            parts.forEach((part) => {
                const line = document.createElement('span');
                line.className = 'nr-estate-grid-label-line';
                line.textContent = part;
                label.appendChild(line);
            });
            el.appendChild(label);
        }
        return el;
    }

    /**
     * Build the private "hand" card back for one player: a single
     * img/follower-card-back.png labelled "Hand", with a count badge (the number
     * of cards in the hand). It is the reveal mechanism: the OWNING player can
     * click it to open the popup overlay of their hand (openFollowerHandPopup);
     * a non-owner sees it (with the count) but it is not clickable.
     *
     * The hand is private, so the count is computed from the hand cards the
     * backend sent for this player — which, for a non-owner, are the blanked
     * (hidden) entries. The count is still correct (the entries are kept; only
     * the identity is blanked), so a non-owner sees "Hand (N)" without ever
     * reading a face.
     *
     * @param {number} playerId the player whose hand back to build
     * @returns {HTMLElement} a <button> for the owner (clickable), a plain
     *   <div> for a non-owner (not focusable / clickable)
     */
    renderFollowerHandBack(playerId) {
        const isMe = Number((this.gamedatas && this.gamedatas.me) || 0) === Number(playerId);
        const count = this.followerHandCards(playerId).length;

        // The owner gets a real <button> (clickable); a non-owner gets a plain
        // <div> (not focusable / clickable), so the hand is only revealable by
        // its owner.
        const el = document.createElement(isMe ? 'button' : 'div');
        el.className = 'nr-follower-hand';
        el.dataset.playerId = String(playerId);
        if (isMe) {
            el.type = 'button';
            el.dataset.clickable = '1';
        }

        // The "Hand" label inside the graphic (the requirement's wording).
        const label = document.createElement('span');
        label.className = 'nr-follower-hand-label';
        label.textContent = _('Hand');
        el.appendChild(label);

        // The count badge (how many cards are in this hand, 0-6).
        const badge = document.createElement('span');
        badge.className = 'nr-follower-hand-count';
        badge.textContent = String(count);
        el.appendChild(badge);

        el.title = isMe ? _('Click to reveal your hand') : _('Follower hand (private)');

        if (isMe) {
            el.addEventListener('click', () => this.openFollowerHandPopup(playerId));
        }

        return el;
    }

    // ---- The hand-reveal popup -------------------------------------------

    /**
     * Open the popup overlay showing the OWNING player's hand (the up-to-6 cards
     * in location = "hand"). This is the "reveal mechanism": only the owner may
     * open it (the hand back is only clickable for the owner, and this guards
     * again — a non-owner's hand would be all hidden). Any already-open popup is
     * closed first (one popup at a time).
     *
     * The popup is a full-screen overlay appended to document.body (so it sits
     * above the whole game UI). It closes on a backdrop click, the close button,
     * or the Escape key. The cards are rendered from the CURRENT
     * gamedatas.followerDeck, so they reflect the latest hand.
     *
     * @param {number} playerId the player whose hand to reveal (must be the
     *   viewer; otherwise nothing is shown)
     */
    openFollowerHandPopup(playerId) {
        // Only the owner may reveal a hand (defensive: the hand back is already
        // only clickable for the owner).
        const meId = Number((this.gamedatas && this.gamedatas.me) || 0);
        if (meId !== Number(playerId)) {
            return;
        }

        // One popup at a time.
        this.closeFollowerHandPopup();

        const cards = this.followerHandCards(playerId).filter(
            (c) => c.id !== Game.FOLLOWER_HIDDEN_ID
        );

        const popup = document.createElement('div');
        popup.className = 'nr-follower-hand-popup';
        popup.dataset.playerId = String(playerId);

        // The backdrop (clicking it closes the popup).
        const backdrop = document.createElement('div');
        backdrop.className = 'nr-follower-hand-popup-backdrop';
        backdrop.addEventListener('click', () => this.closeFollowerHandPopup());
        popup.appendChild(backdrop);

        // The panel (a header with a title + close button, then the cards).
        const panel = document.createElement('div');
        panel.className = 'nr-follower-hand-popup-panel';

        const header = document.createElement('div');
        header.className = 'nr-follower-hand-popup-header';
        const title = document.createElement('span');
        title.className = 'nr-follower-hand-popup-title';
        title.textContent = `${_('Your hand')} (${cards.length})`;
        header.appendChild(title);
        const close = document.createElement('button');
        close.className = 'nr-follower-hand-popup-close';
        close.type = 'button';
        close.textContent = '×';
        close.title = _('Close');
        close.addEventListener('click', () => this.closeFollowerHandPopup());
        header.appendChild(close);
        panel.appendChild(header);

        const cardsWrap = document.createElement('div');
        cardsWrap.className = 'nr-follower-hand-popup-cards';
        if (cards.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'nr-follower-hand-popup-empty';
            empty.textContent = _('Your hand is empty');
            cardsWrap.appendChild(empty);
        }
        cards.forEach((card) => cardsWrap.appendChild(this.createFollowerCard(card)));
        panel.appendChild(cardsWrap);

        popup.appendChild(panel);
        document.body.appendChild(popup);

        // Escape closes the popup (only while it is open); keep the handler so
        // closeFollowerHandPopup can remove it.
        const onKeydown = (e) => {
            if (e.key === 'Escape') {
                this.closeFollowerHandPopup();
            }
        };
        document.addEventListener('keydown', onKeydown);
        this._followerHandPopup = popup;
        this._followerHandPopupKeydown = onKeydown;
    }

    /**
     * Close the hand-reveal popup if one is open (removes the overlay and the
     * Escape listener). Idempotent.
     */
    closeFollowerHandPopup() {
        if (this._followerHandPopup) {
            this._followerHandPopup.remove();
            this._followerHandPopup = null;
        }
        if (this._followerHandPopupKeydown) {
            document.removeEventListener('keydown', this._followerHandPopupKeydown);
            this._followerHandPopupKeydown = null;
        }
    }

    // -------------------------------------------------------------------------
    // Hippodrome (the chariot-race area, above the Follower area).
    //
    // A persistent board layer on the main board (#nr-board), like the action
    // tiles and the Emperor figure: drawn once in setup() and (in a later step,
    // the Cleanup phase's Favored Chariot rotation) kept in sync live.
    //
    // The board has TWO printed chariot graphics, stacked vertically (see
    // Hippodrome::STACK_POSITION / FAVORED_POSITION). The 5 in-play chariot
    // tokens come from the backend (gamedatas.hippodrome, seeded by
    // setupHippodrome — the random 5 of 9 — then rotated by the Cleanup phase).
    // Each carries its board position (left/top, the CENTER of the printed
    // graphic; the CSS centres the element on it via
    // transform: translate(-50%, -50%)) and its colour (red / blue / white, which
    // selects the token art, img/<color>-chariot.png, in the CSS).
    //
    //   - the FIRST (upper) graphic is the face-down STACK (9A): the available
    //     chariots (location = "available", 3 at the start) are drawn as a single
    //     face-down pile (img/chariot-back.png) with a count badge, and the
    //     Upcoming Favored chariot (location = "upcoming") is drawn face up ON TOP
    //     of that pile at the SAME position, so it completely covers the face-down
    //     pile (only the count badge peeks at its top-right corner);
    //   - the SECOND (lower) graphic is the Favored Chariot space (9B): the
    //     Favored chariot (location = "favored") is drawn face up (its colour
    //     visible) here.
    //
    // Both the Favored and the Upcoming chariots use the FRONT (coloured) image;
    // only the face-down stack uses the back image (img/chariot-back.png).
    //
    // TODO (Race / Cleanup, a later step): move chariots onto the 3 tracks
    // (red / blue / white) as players race, and rotate Favored -> (awarded) /
    // Upcoming -> Favored / top-of-stack -> Upcoming in Cleanup.

    /**
     * Set up the Hippodrome (the chariot-race area) on the main board, from
     * gamedatas.hippodrome. Idempotent: the previously rendered chariot elements
     * are removed first, so a setup re-run (or a future rotation notification)
     * does not leave a stale element behind. Mirrors setupFollowerOffer /
     * setupEmperorStack.
     */
    setupHippodrome() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Idempotent: clear any previously rendered chariot elements first
        // (the two face-up chariots, the face-down pile, and its count badge).
        board.querySelectorAll('.nr-chariot, .nr-chariot-stack, .nr-chariot-stack-count').forEach((el) => el.remove());

        const chariots = (this.gamedatas && this.gamedatas.hippodrome) || [];
        if (chariots.length === 0) {
            // No tokens yet (e.g. the hippodrome_chariot table has not been
            // created for this table). Log so it is visible during development;
            // the rest of the board still renders.
            console.warn('setupHippodrome: no hippodrome tokens in gamedatas; Hippodrome left empty.');
            return;
        }

        // The Favored chariot (9B, the lower graphic) and the Upcoming Favored
        // chariot (9A, drawn on top of the pile) are each a single face-up
        // chariot, drawn with the FRONT (coloured) image. The z-index in the CSS
        // (.nr-chariot > .nr-chariot-stack) puts the upcoming chariot above the
        // face-down pile it sits on, so DOM order does not matter here.
        const favored = chariots.find((c) => c.location === 'favored');
        if (favored) {
            this.renderChariot(favored, 'nr-hippodrome-favored');
        }
        const upcoming = chariots.find((c) => c.location === 'upcoming');
        if (upcoming) {
            this.renderChariot(upcoming, 'nr-hippodrome-upcoming');
        }

        // The available chariots (the face-down stack, 9A) are drawn as a single
        // face-down pile with a count badge, in stack order (0 = top).
        const available = chariots
            .filter((c) => c.location === 'available')
            .sort((a, b) => Number(a.position) - Number(b.position));
        this.renderChariotStack(available);
    }

    /**
     * Render one face-up chariot token (the Favored or the Upcoming) at its board
     * position. left/top is the CENTER of the printed chariot space; the CSS
     * centres the element on it (transform: translate(-50%, -50%)). The token art
     * is selected by its colour (data-color -> img/<color>-chariot.png, in the
     * CSS, like the Patrician [data-board] map).
     *
     * @param {HippodromeChariot} chariot the chariot to render
     * @param {string} elementId the DOM id of the rendered element
     * @returns {HTMLElement|null} the chariot element (null if the board is absent)
     */
    renderChariot(chariot, elementId) {
        const board = document.getElementById('nr-board');
        if (!board) {
            return null;
        }
        // Idempotent: remove any previously rendered element with this id.
        document.getElementById(elementId)?.remove();

        const el = document.createElement('div');
        el.id = elementId;
        el.className = 'nr-chariot';
        el.dataset.chariotId = chariot.id;
        el.dataset.color = chariot.color;
        el.dataset.location = chariot.location;
        el.title = `${chariot.color.charAt(0).toUpperCase() + chariot.color.slice(1)} chariot (${chariot.location})`;

        // Position on the printed chariot space (the CSS centres the element on
        // this center point via transform: translate(-50%, -50%)).
        el.style.left = `${chariot.left}%`;
        el.style.top = `${chariot.top}%`;

        board.appendChild(el);
        return el;
    }

    /**
     * Render the available (face-down) chariot tokens as a single face-down
     * stack (img/chariot-back.png) at the stack space (9A, the UPPER graphic),
     * with a count badge (how many are in the pile). The Upcoming Favored
     * chariot is drawn on TOP of this pile by setupHippodrome (a separate
     * face-up element at a higher z-index, at the SAME position, so it completely
     * covers the pile). The stack is the "supply" for the subsequent rounds: each
     * round the Upcoming becomes Favored and the top of the stack becomes the new
     * Upcoming (Cleanup step 2), so the count drops one per round (3 at the start
     * of the game).
     *
     * The count badge is a SEPARATE board-level element (not a child of the
     * pile): it sits at the pile's top-right corner ABOVE the Upcoming Favored
     * chariot (higher z-index), so it stays visible even though the upcoming
     * chariot (drawn on top of the pile) would otherwise cover it.
     *
     * @param {HippodromeChariot[]} available the available tokens (stack order,
     *   0 = top), sorted by position
     * @returns {HTMLElement|null} the stack element (null if the board is absent)
     */
    renderChariotStack(available) {
        const board = document.getElementById('nr-board');
        if (!board) {
            return null;
        }
        // Idempotent: remove the previously rendered pile AND its count badge
        // (the badge is a separate board-level element now, not a child of the
        // pile, so it must be cleared on its own).
        document.getElementById('nr-hippodrome-stack')?.remove();
        document.getElementById('nr-hippodrome-stack-count')?.remove();

        const count = available.length;
        // All available tokens share the stack position; draw the pile at the
        // top (first) token's position, falling back to 0/0 if the stack is empty.
        const top = available[0];
        const left = top ? top.left : 0;
        const topY = top ? top.top : 0;

        // The face-down pile (img/chariot-back.png), centred on the stack space
        // (the CSS centres the element on this center point).
        const el = document.createElement('div');
        el.id = 'nr-hippodrome-stack';
        el.className = 'nr-chariot-stack';
        el.dataset.count = String(count);
        el.title = `Chariot stack: ${count} ${count === 1 ? 'token' : 'tokens'} available`;
        el.style.left = `${left}%`;
        el.style.top = `${topY}%`;
        board.appendChild(el);

        // The count badge (a separate board-level element): how many chariots are
        // in the face-down pile. Placed at the pile's top-right corner — the pile
        // centre plus half a token size (CHARIOT_SIZE) to the right and up — and
        // centred there (the CSS translate(-50%, -50%)). Its z-index sits above
        // the Upcoming Favored chariot, so it stays visible.
        const badge = document.createElement('span');
        badge.id = 'nr-hippodrome-stack-count';
        badge.className = 'nr-chariot-stack-count';
        badge.textContent = String(count);
        badge.style.left = `${left + CHARIOT_SIZE / 2}%`;
        badge.style.top = `${topY - CHARIOT_SIZE / 2}%`;
        board.appendChild(badge);

        return el;
    }

    /**
     * Set up the Hippodrome wheel tokens (the player race positions on the 3
     * tracks) on the main board, from gamedatas.wheels. A persistent board layer,
     * like the chariots (setupHippodrome): drawn once in setup() and, later, kept
     * in sync live by the Race action's "wheelMoved" notification.
     *
     * A player's standing on a track is the triple (track, position, stack order).
     * The backend (getWheelsState) sends each wheel's slot (left/top, the track
     * position from Hippodrome::trackPosition) and its stack order (0 = top of the
     * stack). Only the TOP wheel of each stack (order 0) is drawn as a visible
     * board token at its slot; the deeper wheels (order 1..) are revealed in that
     * token's hover pop-up (renderWheel), so a stack of up to 4 wheels (every
     * player at position 0 at game start) is a single token that expands on hover.
     * The CSS centres the token on its slot and selects the art by the player
     * colour (data-color -> img/<name>-wheel.png).
     *
     * Idempotent: the previously rendered wheel elements are removed first, so a
     * setup re-run (or a later "wheelMoved" notification) does not leave a stale
     * element behind. Mirrors setupHippodrome / setupFollowerOffer.
     */
    setupWheels() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Idempotent: clear any previously rendered wheel elements first.
        board.querySelectorAll('.nr-wheel').forEach((el) => el.remove());

        const wheels = (this.gamedatas && this.gamedatas.wheels) || [];
        if (wheels.length === 0) {
            // No wheels yet (e.g. the hippodrome_wheel table has not been created
            // for this table). Log so it is visible during development; the rest
            // of the board still renders.
            console.warn('setupWheels: no wheels in gamedatas; Hippodrome tracks left empty.');
            return;
        }

        // Render every wheel; renderWheel draws only the TOP of each stack (stack
        // order 0, snake_case 'stack_order' from the backend) as a visible token
        // and no-ops the deeper wheels (they are shown in the top wheel's hover
        // pop-up). Filtering here instead of relying on the backend's row order
        // keeps the render correct regardless of how the rows are ordered.
        for (const wheel of wheels) {
            this.renderWheel(wheel);
        }
    }

    /**
     * Render the TOP wheel of a stack (the only visible board token for that
     * stack) at its track slot, with a hover pop-up that reveals the whole stack.
     * left/top is the CENTER of the track position (the slot, from the backend);
     * the token is drawn there and the CSS centres it (transform: translate(-50%,
     * -50%)) and selects the art by the player colour name (data-color ->
     * img/<name>-wheel.png; the player's hex colour is resolved to its name via
     * playerBoardName, the same map as the player board / Patrician).
     *
     * The pop-up (a child, .nr-wheel-stack-popup) is a vertical column of one row
     * per wheel in the stack, in stack order — the top of the stack (order 0) at
     * the top, the bottom (order n-1, the Favored-Chariot tie-break winner) at the
     * bottom — revealed on hover (CSS .nr-wheel:hover .nr-wheel-stack-popup). It is
     * built here from gamedatas.wheels (every wheel on this track+position, sorted
     * by stack order) so it always matches the model. The token's own title (the
     * native tooltip) re-states the colour ordering too.
     *
     * Only the top of the stack (order 0) is drawn as a board token; a non-top
     * wheel is a no-op here (it is shown in the top wheel's pop-up instead), so a
     * stack of up to 4 wheels (every player at position 0 at game start) is a
     * single token that expands on hover.
     *
     * @param {HippodromeWheel} wheel the (top) wheel to render
     * @returns {HTMLElement|null} the wheel element (null if the board is absent or
     *   the wheel is not the top of its stack)
     */
    renderWheel(wheel) {
        const board = document.getElementById('nr-board');
        if (!board) {
            return null;
        }

        // Only the top of the stack (order 0) is a visible token; a deeper wheel
        // is shown in the top wheel's pop-up, so it is a no-op here. Remove any
        // stale element with this id first (idempotent) and return.
        const order = Number(wheel.stack_order) || 0;
        if (order !== 0) {
            document.getElementById(wheel.id)?.remove();
            return null;
        }

        // Idempotent: remove any previously rendered element with this id.
        document.getElementById(wheel.id)?.remove();

        // The player colour NAME (from the hex), used both for the art (the CSS
        // map) and the hover text — like the Patrician.
        const colorName = Game.playerBoardName(wheel.color);

        // The whole stack on this (track, position), in stack order (top of the
        // stack first): every wheel here, sorted by stack order. Drives the pop-up
        // (one row per wheel) and the hover text (the colour ordering, re-stated).
        const stack = (this.gamedatas && this.gamedatas.wheels) || [];
        const stackWheels = stack
            .filter((w) => String(w.track) === String(wheel.track)
                && Number(w.position) === Number(wheel.position))
            .sort((a, b) => (Number(a.stack_order) || 0) - (Number(b.stack_order) || 0));
        const colorOrder = stackWheels.map((w) => Game.playerBoardName(w.color));

        // Round to 2 decimals so the DOM carries clean values (left/top can be
        // floats from the backend).
        const round2 = (x) => Math.round(x * 100) / 100;
        const left = round2(Number(wheel.left));
        const topY = round2(Number(wheel.top));

        const el = document.createElement('div');
        el.id = wheel.id;
        el.className = 'nr-wheel';
        el.dataset.playerId = String(wheel.player_id);
        el.dataset.color = colorName;
        el.dataset.track = wheel.track;
        el.dataset.position = String(wheel.position);
        el.dataset.stackOrder = String(order);
        el.dataset.stackCount = String(stackWheels.length);
        el.style.zIndex = String(WHEEL_Z_BASE);
        // The size is set inline (WHEEL_SIZE); the .nr-wheel width/height in CSS is
        // only a fallback.
        el.style.width = `${WHEEL_SIZE}%`;
        el.style.height = `${WHEEL_SIZE}%`;
        // The native tooltip re-states the whole stack's colour ordering
        // (top -> bottom); the pop-up shows it visually on hover.
        el.title = `${colorName} wheel · ${wheel.track} track · position ${wheel.position} · ${stackWheels.length} in stack (top→bottom: ${colorOrder.join(' → ')})`;

        // Position on the track slot (the CSS centres the element on this center
        // point via transform: translate(-50%, -50%)).
        el.style.left = `${left}%`;
        el.style.top = `${topY}%`;

        // The hover pop-up: a vertical column of one row per wheel in the stack, in
        // stack order (top of the stack at the top, bottom at the bottom). Hidden by
        // CSS, revealed on :hover (see .nr-wheel-stack-popup in novaroma.css). Each
        // row shows the wheel's art (data-color) and a title naming it and its place
        // in the stack.
        const popup = document.createElement('div');
        popup.className = 'nr-wheel-stack-popup';
        for (let i = 0; i < stackWheels.length; i++) {
            const w = stackWheels[i];
            const wOrder = Number(w.stack_order) || 0;
            const wColor = Game.playerBoardName(w.color);
            const place = wOrder === 0 ? 'top of stack'
                : (wOrder === stackWheels.length - 1 ? 'bottom of stack' : `order ${wOrder}`);
            const row = document.createElement('div');
            row.className = 'nr-wheel-popup-row';
            row.dataset.color = wColor;
            row.dataset.playerId = String(w.player_id);
            row.dataset.stackOrder = String(wOrder);
            row.title = `${wColor} wheel · ${w.track} track · ${place}`;
            popup.appendChild(row);
        }
        el.appendChild(popup);

        // The stack count badge (how many wheels share this slot — i.e. how many
        // players are tied on this position): a small number in the token's
        // top-right corner, present ONLY when the stack has more than one wheel (a
        // single wheel needs no badge). It lets the player see at a glance that this
        // position is shared, before hovering to reveal the full stack. A child of
        // the token (like the coin / artisan count badges); pointer-events: none in
        // CSS so it never steals the token's :hover (the pop-up).
        if (stackWheels.length > 1) {
            const badge = document.createElement('span');
            badge.className = 'nr-wheel-count';
            badge.textContent = String(stackWheels.length);
            badge.title = `${stackWheels.length} wheels on this position (hover to reveal the stack)`;
            el.appendChild(badge);
        }

        board.appendChild(el);
        return el;
    }

    ///////////////////////////////////////////////////
    //// Hippodrome — the unclaimed Achievement-token stacks (the per-player
    //// supply in the Hippodrome area).
    //
    // A persistent board layer on the main board (#nr-board), like the chariots
    // (setupHippodrome) and the wheels (setupWheels): drawn once in setup() and,
    // later, kept in sync live by a notification when a player's achievement
    // count changes (a later step — the Race awards / the Mosaic spends them).
    //
    // Each player colour has ACHIEVEMENT_TOKENS_TOTAL (7) Achievement tokens
    // (Hippodrome): STARTING_ACHIEVEMENTS (4) start on the player's board and the
    // rest are UNCLAIMED here. The unclaimed count is the total minus the
    // player's claimed tokens (floored at 0 — 3 at setup, 0 once all 7 are
    // claimed); the backend (getUnclaimedAchievementsState) sends one entry per
    // player with the count and the board slot (left/top, the Nth player by id
    // ascending takes the Nth slot). This layer draws a stack ONLY for a positive
    // count: a player with 0 unclaimed (all 7 claimed) has no stack, and a stack
    // of count 0 is omitted (per the task: "If a player has >0 unclaimed
    // tokens, display the image ... with a number").
    //
    // Each stack is the player's coloured token (img/<name>-achievement-token.png,
    // selected by the colour name via playerBoardName — the same map as the player
    // board / wheels), with the unclaimed count as a number badge drawn inside the
    // token (the token art is a circular laurel wreath with a dark centre, so the
    // badge sits in the middle, like the player-board achievement token).
    //
    // Idempotent: the previously rendered stack elements are removed first, so a
    // setup re-run (or a later count-change notification) does not leave a stale
    // element behind. Mirrors setupHippodrome / setupWheels.

    /**
     * Set up the Hippodrome unclaimed-Achievement stacks on the main board, from
     * gamedatas.unclaimedAchievements. A stack is drawn only for a positive
     * unclaimed count (a 0-count stack is omitted); the Nth player (by id
     * ascending) sits in the Nth slot (the backend already assigns left/top).
     * Idempotent: the previously rendered stack elements are cleared first.
     */
    setupUnclaimedAchievements() {
        const board = document.getElementById('nr-board');
        if (!board) {
            return;
        }
        // Idempotent: clear any previously rendered stack elements first (the
        // token AND its count badge — the badge is a child of the token, so
        // removing the token removes it too).
        board.querySelectorAll('.nr-unclaimed-achievement').forEach((el) => el.remove());

        const stacks = (this.gamedatas && this.gamedatas.unclaimedAchievements) || [];
        if (stacks.length === 0) {
            // No stacks yet (e.g. the player table has not been created for this
            // table). Log so it is visible during development; the rest of the
            // board still renders.
            console.warn('setupUnclaimedAchievements: no unclaimedAchievements in gamedatas; Hippodrome achievement stacks left empty.');
            return;
        }

        // Render one stack per player with a positive unclaimed count (a 0-count
        // stack is omitted — see renderUnclaimedAchievement).
        for (const stack of stacks) {
            this.renderUnclaimedAchievement(stack);
        }
    }

    /**
     * Render one player's unclaimed-Achievement stack at its board slot, with the
     * unclaimed count as a number badge inside the token. A stack with a count of
     * 0 (or less) is NOT drawn (the task shows a stack only when the count is
     * > 0); it removes any stale element with this id and returns. left/top is the
     * CENTER of the slot (from the backend); the CSS centres the token on it
     * (transform: translate(-50%, -50%)) and selects the art by the colour name
     * (data-board -> img/<name>-achievement-token.png; the player's hex colour is
     * resolved to its name via playerBoardName, the same map as the player board
     * / wheels).
     *
     * @param {UnclaimedAchievement} stack the player's unclaimed stack to render
     * @returns {HTMLElement|null} the stack element (null if the board is absent or
     *   the count is not positive)
     */
    renderUnclaimedAchievement(stack) {
        const board = document.getElementById('nr-board');
        if (!board) {
            return null;
        }

        // The unclaimed count (the number badge). A stack is drawn ONLY for a
        // positive count (the task: "If a player has >0 unclaimed tokens, display
        // the image ... with a number"); a 0-count stack is omitted. Remove any
        // stale element with this id first (idempotent) and return.
        const count = Number(stack.count) || 0;
        if (count <= 0) {
            document.getElementById(stack.id)?.remove();
            return null;
        }

        // Idempotent: remove any previously rendered element with this id.
        document.getElementById(stack.id)?.remove();

        // The player colour NAME (from the hex), used both for the art (the CSS
        // [data-board] map) and the hover text — like the player-board
        // achievement token / the wheels.
        const colorName = Game.playerBoardName(stack.color);

        // Round to 2 decimals so the DOM carries clean values (left/top can be
        // floats from the backend).
        const round2 = (x) => Math.round(x * 100) / 100;
        const left = round2(Number(stack.left));
        const topY = round2(Number(stack.top));

        const el = document.createElement('div');
        el.id = stack.id;
        el.className = 'nr-unclaimed-achievement';
        el.dataset.playerId = String(stack.player_id);
        // data-board (NOT data-color): the CSS [data-board="..."] map (the same art
        // and the same attribute as the player-board achievement token) selects the
        // token art; setting data-color would leave no background-image (only the
        // badge + hover text would show).
        el.dataset.board = colorName;
        el.dataset.count = String(count);
        // The size is set inline (UNCLAIMED_ACHIEVEMENT_SIZE); the .nr-unclaimed-
        // achievement width/height in CSS is only a fallback.
        el.style.width = `${UNCLAIMED_ACHIEVEMENT_SIZE}%`;
        el.style.height = `${UNCLAIMED_ACHIEVEMENT_SIZE}%`;
        el.title = `${count} ${count === 1 ? 'unclaimed Achievement token' : 'unclaimed Achievement tokens'} (${colorName})`;

        // Position on the slot (the CSS centres the element on this center point
        // via transform: translate(-50%, -50%)).
        el.style.left = `${left}%`;
        el.style.top = `${topY}%`;

        // The count badge (the unclaimed count, drawn inside the token — the
        // token art is a circular wreath with a dark centre, so the badge sits in
        // the middle, like the player-board achievement token). A child of the
        // token; pointer-events: none in CSS so it never steals the token's hover.
        const badge = document.createElement('span');
        badge.className = 'nr-unclaimed-achievement-count';
        badge.textContent = String(count);
        el.appendChild(badge);

        board.appendChild(el);
        return el;
    }


    
    /*
    
        Here, you can defines some utility methods that you can use everywhere in your javascript
        script. Typically, functions that are used in multiple state classes or outside a state class.
    
    */

    
    ///////////////////////////////////////////////////
    //// Reaction to cometD notifications

    /*
        setupNotifications:
        
        In this method, you associate each of your game notifications with your local method to handle it.
        
        Note: game notification names correspond to "bga->notify->all" calls in your Game.php file.
    
    */
    setupNotifications() {
        console.log( 'notifications subscriptions setup' );
        
        // automatically listen to the notifications, based on the `notif_xxx` function on this class. 
        // Uncomment the logger param to see debug information in the console about notifications.
        this.bga.notifications.setupPromiseNotifications({
            // logger: console.log
        });
    }
    
    // TODO: from this point and below, you can write your game notifications handling methods

    /**
     * Handle the "emperorPlaced" notification: re-render the Emperor figure and
     * the (shrunk) face-down stack after the first player places the Emperor,
     * without a page refresh. BGA does not re-run setup() on a state change, so
     * the placement must be drawn here.
     *
     * @param {{
     *   emperorId: string, gridX: number, gridY: number,
     *   left: number, top: number,
     *   stackLeft: number | null, stackTop: number | null, stackCount: number
     * }} args
     */
    async notif_emperorPlaced(args) {
        // The top tile was discarded and the Emperor placed on the Forum: replace
        // the old figure/stack with the new state.
        this.removeEmperorElements();
        this.renderEmperorFigure({
            emperorId: args.emperorId,
            gridX: args.gridX,
            gridY: args.gridY,
            left: args.left,
            top: args.top,
        });
        // Re-draw the stack (now one tile shorter) face-down, unless it is
        // exhausted (null position from the backend). The revealed tile has been
        // discarded, so the next top tile shows its back.
        if (args.stackLeft != null && args.stackTop != null) {
            this.renderEmperorTile(
                {
                    left: args.stackLeft,
                    top: args.stackTop,
                    count: args.stackCount,
                },
                false
            );
        }
    }

    /**
     * Handle the "patricianPlaced" notification. Placing a Patrician stays in
     * ForumTurn (no state change), so the framework does not re-run onEnteringState
     * or setup(). Two things must happen without a refresh:
     *   1. Add the placed (coloured) Patrician to the PERSISTENT Forum layer — it is
     *      a board element that must stay for the whole round (recalled only in
     *      Cleanup), not a per-turn element, so it is drawn here (not by the turn
     *      UI). gamedatas.forumPlacements is only loaded at setup, so the payload
     *      carries the placement's own coordinates (its `patrician`).
     *   2. Re-render the turn UI (the action controls / progress the placement
     *      unlocks, in the top status bar and the in-game bar).
     *
     * @param {ForumTurnNotification} args
     */
    async notif_patricianPlaced(args) {
        if (args.patrician) {
            this.renderForumPlacement({
                playerId: args.player_id,
                kind: 1,
                col: args.patrician.col,
                row: args.patrician.row,
                left: args.patrician.left,
                top: args.patrician.top,
            });
        }
        this.renderTurnFromNotification(args);
    }

    /**
     * Handle the "resourcesChanged" notification: redraw the affected player's
     * board after a resource change (e.g. a forfeit's +1 Coin) without a page
     * refresh. BGA does not re-run setup() on a state change, and the player
     * board is drawn once in setup(), so the change must be re-drawn here. The
     * payload is the player's fresh board row (id, name, colour and the resource
     * trackers; Game::playerResourceRow). We merge the fresh row into gamedatas
     * (the single source of truth for the board render, which also keeps the
     * player's energy) and rebuild that player's board in place, preserving its
     * region (self vs others).
     *
     * @param {NovaRomaPlayer} args
     */
    async notif_resourcesChanged(args) {
        const playerId = Number(args.id);
        const players = this.gamedatas && this.gamedatas.players;
        const player = players && Object.values(players).find(
            (p) => Number(p.id) === playerId
        );
        if (!player) {
            return;
        }
        // Update only the resource trackers (name/colour are unchanged by a
        // resource change); the same list the backend coerces
        // (coercePlayerResources / PLAYER_RESOURCE_SELECT_COLUMNS).
        const resourceFields = [
            'wheat', 'wine', 'stone', 'wood', 'horse', 'coins', 'influence',
            'artisans', 'achievements', 'patricians', 'legionnaires', 'buildingblocks',
        ];
        for (const field of resourceFields) {
            if (field in args) {
                player[field] = args[field];
            }
        }
        const existing = document.getElementById(`player-board-${playerId}`);
        if (existing) {
            existing.replaceWith(this.createPlayerBoard(player));
        }
    }

    /**
     * Handle the "tradeChanged" notification: a Trade sub-action (gain / discard
     * / buy) STAYS in the Trade sub-state (no state transition), so the framework
     * does NOT re-run onEnteringState; the status-bar buttons must be re-rendered
     * here with the fresh gates the backend re-sends (power / gained / coins /
     * handCount, plus subactionTaken) — so a used "Gain N Coins" vanishes,
     * "Discard 2 Followers" / "Purchase a Resource" re-check their gates, and the
     * Forfeit / End-Action switch flips (Forfeit closes, End Action opens, the
     * moment the first sub-action is taken). The player board is redrawn
     * separately by the "resourcesChanged" notification (the same payload the
     * backend sends alongside this one).
     *
     * @param {{playerId: number, power: number|null, gained: boolean, coins: number, handCount: number, subactionTaken: boolean}} args
     */
    async notif_tradeChanged(args) {
        // The buttons are shown only to the acting player (the one whose Trade
        // action this is); a spectator re-renders nothing.
        const isActive = Number(this.gamedatas && this.gamedatas.me) === Number(args.playerId);
        // The fresh Forfeit / End-Action gate (a sub-action flips it), plus the
        // button gates.
        this.tradeAction._subactionTaken = !!args.subactionTaken;
        this.tradeAction._gates = this.tradeAction._gatesFromArgs(args);
        this.tradeAction.renderActionButtons(isActive);
    }

    /**
     * Handle the "upgradeChanged" notification: an Upgrade sub-action (gain / spend
     * wine) STAYS in the Upgrade sub-state (no state transition), so the framework
     * does NOT re-run onEnteringState; the status-bar buttons must be re-rendered
     * here with the fresh gates the backend re-sends (power / influenceGained /
     * wine / tileTaken, plus subactionTaken) — so a used "Gain N Influence" vanishes,
     * "Spend Wine for Influence" re-checks its `wine` gate (vanishing once Wine is
     * exhausted), "Take an Estate Tile" vanishes once `tileTaken`, and the
     * Forfeit / End-Action switch flips (Forfeit closes, End
     * Action opens, the moment the first sub-action is taken). The player board
     * (the gained Influence and any overflow Coins, the spent Wine) is redrawn
     * separately by the "resourcesChanged" notification (the same payload the
     * backend sends alongside this one).
     *
     * @param {{playerId: number, power: number|null, influenceGained: boolean, wine: number, tileTaken: boolean, subactionTaken: boolean}} args
     */
    async notif_upgradeChanged(args) {
        // The buttons are shown only to the acting player (the one whose Upgrade
        // action this is); a spectator re-renders nothing.
        const isActive = Number(this.gamedatas && this.gamedatas.me) === Number(args.playerId);
        // The fresh Forfeit / End-Action gate (a sub-action flips it), plus the
        // button gates.
        this.upgradeAction._subactionTaken = !!args.subactionTaken;
        this.upgradeAction._gates = this.upgradeAction._gatesFromArgs(args);
        this.upgradeAction.renderActionButtons(isActive);
    }

    /**
     * Handle the "estateGridChanged" notification (actTakeEstateTile only): an
     * Upgrade take placed (or replaced) a tile on the acting player's 3x3
     * Production Area. The backend sends the fresh 9-cell grid (getEstateGrid, an
     * enriched cell per slot — a placed tile carries its sprite fields so the face
     * renders), so the front end replaces gamedatas.estateGrids[playerId] and
     * redraws that player's grid in place (renderEstateGrid, idempotent — it
     * clears the old grid first). The board is drawn once in setup() and BGA does
     * NOT re-run it on an in-state action, so the live change must be pushed. The
     * taken tile's removal from the offer + the supply refill are pushed
     * separately by the "estateOfferChanged" notification; the status-bar buttons
     * by "upgradeChanged".
     *
     * @param {{playerId: number, grid: EstateGridCell[]}} args
     */
    async notif_estateGridChanged(args) {
        const playerId = Number(args.playerId);
        if (!Array.isArray(args.grid) || args.grid.length === 0) {
            return;
        }
        // Replace the acting player's grid wholesale (the backend re-sends the full
        // 9 cells, enriched), then redraw that player's grid in place.
        this.gamedatas.estateGrids = this.gamedatas.estateGrids || {};
        this.gamedatas.estateGrids[playerId] = args.grid;
        const board = document.getElementById(`player-board-${playerId}`);
        const art = board && board.querySelector('.nr-player-board-art');
        if (art) {
            this.renderEstateGrid(art, playerId);
        }
    }

    /**
     * Handle the "estateOfferChanged" notification (actTakeEstateTile only, via
     * Game::notifyEstateOfferChanged): a taken tile left the shared Upgrade Offer
     * and the face-down supply refilled it, so the backend re-sends the fresh
     * offer + supply state (getEstateTileOfferState). The front end replaces
     * gamedatas.estateTileOffer and re-renders the 5 offer tiles + the 2 supply
     * stacks (setupEstateTilesOffer, idempotent — it clears the old tiles first).
     * The placed tile on the acting player's board is pushed separately by the
     * "estateGridChanged" notification; the status-bar buttons by "upgradeChanged".
     *
     * @param {{playerId: number, estateTileOffer: EstateTileOfferTile[]}} args
     */
    async notif_estateOfferChanged(args) {
        if (!Array.isArray(args.estateTileOffer)) {
            return;
        }
        // Replace the offer + supply wholesale, then re-render the 5 offer tiles +
        // the 2 supply stacks (the board is not redrawn by BGA on an in-state
        // action).
        this.gamedatas.estateTileOffer = args.estateTileOffer;
        this.setupEstateTilesOffer();
    }

    /**
     * Handle the "recruitChanged" notification: a Recruit sub-action (draw / play
     * / row-discard / discard-to-six) STAYS in the Recruit sub-state (no state
     * transition), so the framework does NOT re-run onEnteringState; the status-bar
     * buttons must be re-rendered here with the fresh gates the backend re-sends
     * (power / handCount / rowCount / coins / influence / drawn / played, plus
     * subactionTaken) — so a used "Draw N" vanishes, "Play a Follower" (gone once
     * a Follower has been played, the `played` gate) / "Discard a Follower (from
     * Row)" / "Discard N down to 6" re-check their gates, and the
     * Forfeit / End-Action switch flips (Forfeit closes, End Action opens, the
     * moment the first sub-action is taken). The board / deck is redrawn separately
     * by the "recruitDeckChanged" notification; the player board (a play's spent
     * Coins / Influence) by the "resourcesChanged" notification (the same payloads
     * the backend sends alongside this one).
     *
     * @param {{playerId: number, power: number|null, handCount: number, rowCount: number, coins: number, influence: number, drawn: boolean, played: boolean, subactionTaken: boolean}} args
     */
    async notif_recruitChanged(args) {
        // The buttons are shown only to the acting player (the one whose Recruit
        // action this is); a spectator re-renders nothing.
        const isActive = Number(this.gamedatas && this.gamedatas.me) === Number(args.playerId);
        // The fresh Forfeit / End-Action gate (a sub-action flips it), plus the
        // button gates.
        this.recruitAction._subactionTaken = !!args.subactionTaken;
        this.recruitAction._gates = this.recruitAction._gatesFromArgs(args);
        this.recruitAction.renderActionButtons(isActive);
    }

    /**
     * Handle the "recruitDeckChanged" notification: a Recruit sub-action (draw /
     * play / row-discard / discard-to-six) changed the follower_deck (the offer
     * shrank, the draw deck shrank, a Follower moved hand → row, or cards went to
     * the shared discard pile). The backend sends it in TWO parts (mirroring
     * TradeAction's discard):
     *   - PUBLIC (notify->all, every player): the acting player's id + the new hand
     *     / row counts + the PUBLIC deck (getPublicFollowerDeckState — the offer,
     *     the Follower Rows, the draw deck and the discard pile, with EVERY player's
     *     hand blanked). A spectator redraws the public board from here, keeping
     *     their own hand (which is not in the public deck) — a spectator never sees
     *     a hand face.
     *   - PRIVATE (notify->player, the acting player only): their fresh full deck
     *     (getFollowerDeckState for themselves, their own hand face-up), so their
     *     hand popup and the "Hand (N)" badge stay current.
     *
     * The acting player receives BOTH parts (the public first, the private last),
     * so replacing gamedatas.followerDeck wholesale on each leaves their own hand
     * face-up (the private part wins). A spectator receives only the public part,
     * so the merge keeps their own hand (from the current gamedatas.followerDeck)
     * and replaces everything else (the offer / rows / deck / discard) with the
     * public part. Then the board (the offer + the face-down deck pile) and the
     * affected player's board (the Follower Row + the hand badge) are redrawn. The
     * spent Coins / Influence (a play) are redrawn by the "resourcesChanged"
     * notification; the status-bar buttons by "recruitChanged".
     *
     * @param {{playerId: number, handCount: number, rowCount: number, followerDeck: FollowerDeckCard[]}} args
     */
    async notif_recruitDeckChanged(args) {
        if (!Array.isArray(args.followerDeck)) {
            return;
        }
        const playerId = Number(args.playerId);
        const meId = Number(this.gamedatas && this.gamedatas.me) || 0;

        if (playerId === meId) {
            // The acting player: the private part (their own hand face-up) is the
            // authority and arrives last, so replace wholesale (the public part is
            // a transient that the private part overwrites in the same tick).
            this.gamedatas.followerDeck = args.followerDeck;
        } else {
            // A spectator: the public part blanks every hand, so keep their own
            // hand (face up, from the current deck — a spectator is never the
            // acting player, so their hand is unchanged by this action) and replace
            // everything else (the offer / rows / deck / discard) with the public
            // part.
            const myHand = (this.gamedatas.followerDeck || []).filter(
                (c) => c.location === 'hand' && Number(c.ownerPlayerId) === meId
            );
            this.gamedatas.followerDeck = args.followerDeck
                .filter((c) => !(c.location === 'hand' && Number(c.ownerPlayerId) === meId))
                .concat(myHand);
        }

        // Redraw the public board (the offer + the face-down deck pile) and the
        // affected player's board (the Follower Row + the hand badge). Both are
        // idempotent (setupFollowerOffer / _rebuildPlayerBoard clear before
        // re-adding), so the two-pass redraw for the acting player is harmless.
        this.setupFollowerOffer();
        this._rebuildPlayerBoard(playerId);
    }

    /**
     * Handle the "wheelMoved" notification: a Race advance (an in-state action)
     * moved a wheel, so replace gamedatas.wheels wholesale with the fresh full
     * wheel state (the backend's getWheelsState — every track, the moved wheel now
     * at its new position / stack order) and redraw the board (idempotent
     * setupWheels). The board is drawn once in setup() and BGA does not re-run it
     * on a state change, so the moved wheel must be redrawn here. The status-bar
     * buttons + title are re-rendered separately by the "raceChanged" notification
     * (the same payload the backend sends alongside this one).
     *
     * @param {{playerId: number, track: string, steps: string, wheels: HippodromeWheel[]}} args
     */
    async notif_wheelMoved(args) {
        if (Array.isArray(args.wheels)) {
            this.gamedatas.wheels = args.wheels;
            this.setupWheels();
        }
    }

    /**
     * Handle the "unclaimedAchievementsChanged" notification: an Achievement-token
     * golden-wheel reward (an in-state action) changed a player's unclaimed-Achievement
     * count (it dropped by 1 as the token moved from the Hippodrome onto their
     * player board), so replace gamedatas.unclaimedAchievements wholesale with the
     * fresh full state (the backend's getUnclaimedAchievementsState — every player,
     * each with its unclaimed count and board slot) and redraw the Hippodrome stacks
     * (idempotent setupUnclaimedAchievements). The unclaimed stacks are a separate
     * board layer from the player board (which the "resourcesChanged" notification
     * redraws), so the change must be re-drawn here — the board is drawn once in
     * setup() and BGA does not re-run it on a state change.
     *
     * @param {{playerId: number, unclaimedAchievements: UnclaimedAchievement[]}} args
     */
    async notif_unclaimedAchievementsChanged(args) {
        if (Array.isArray(args.unclaimedAchievements)) {
            this.gamedatas.unclaimedAchievements = args.unclaimedAchievements;
            this.setupUnclaimedAchievements();
        }
    }

    /**
     * Handle the "raceChanged" notification: a Race sub-action (an advance OR an
     * Artisan-spend, both in-state) re-sends the action gates (power /
     * stepsRemaining / artisans / subactionTaken), so re-render the status-bar
     * buttons + title — a spent step shrinks stepsRemaining (the advance buttons
     * vanish once it hits 0), a spent Artisan raises it (and the "Spend Artisan"
     * button re-gates on the new artisan count), and the Forfeit / End-Action
     * switch flips the moment the first sub-action is taken (Forfeit closes, End
     * Action opens). The board wheels are redrawn separately by the "wheelMoved"
     * notification; the player board (an Artisan-spend) by "resourcesChanged".
     * Shown only to the acting player (a spectator re-renders nothing).
     *
     * @param {{playerId: number, power: number|null, stepsRemaining: number, artisans: number, subactionTaken: boolean}} args
     */
    async notif_raceChanged(args) {
        // The buttons + title are shown only to the acting player (the one whose
        // Race action this is); a spectator re-renders nothing.
        const isActive = Number(this.gamedatas && this.gamedatas.me) === Number(args.playerId);
        this.raceAction._applyRaceArgs(args);
        this.raceAction._subactionTaken = !!args.subactionTaken;
        this.raceAction._setRaceTitle(isActive);
        this.raceAction.renderActionButtons(isActive);
    }

    /**
     * Handle the "tradeFollowersDiscarded" notification: a Trade "Discard 2
     * Followers" (an in-state action). The PUBLIC part (notify->all) carries the
     * discarding player's id + new hand count; the PRIVATE part (notify->one to
     * the discarding player, the same id) additionally carries their fresh
     * follower_deck state. The discard pile is not visualized, so no card
     * identity is broadcast in the public part.
     *
     *   - Owner (the private part, `followerDeck` present): replace
     *     gamedatas.followerDeck wholesale (the backend's fresh
     *     getFollowerDeckState, the owner's own hand face-up) so the "Hand (N)"
     *     badge + the Follower row reflect the new hand, then rebuild the board.
     *   - Spectator (the public part, no `followerDeck`): only the new count is
     *     public, so align the discarding player's HIDDEN hand to it (remove
     *     surplus hidden cards) and rebuild — the badge shows the right count
     *     without ever exposing a face.
     *
     * The +1 Coin is drawn by the "resourcesChanged" notification (the same
     * payload); the status-bar buttons by "tradeChanged".
     *
     * @param {{playerId: number, handCount: number, followerDeck?: FollowerDeckCard[]}} args
     */
    async notif_tradeFollowersDiscarded(args) {
        const playerId = Number(args.playerId);
        if (Array.isArray(args.followerDeck)) {
            // The owner's own view: replace the local follower_deck wholesale
            // (their own hand is face-up to them).
            this.gamedatas.followerDeck = args.followerDeck;
        } else {
            // A spectator: align the discarding player's hidden hand to the new
            // public count (the faces stay hidden).
            this._trimHiddenHandCount(playerId, Number(args.handCount));
        }
        this._rebuildPlayerBoard(playerId);
    }

    /**
     * Rebuild one player's board element in place (after their follower_deck or
     * resources changed), preserving their region (self vs others). Mirrors
     * notif_resourcesChanged's in-place rebuild; used by
     * notif_tradeFollowersDiscarded to redraw the hand badge + Follower row.
     *
     * @param {number} playerId
     */
    _rebuildPlayerBoard(playerId) {
        const players = this.gamedatas && this.gamedatas.players;
        const player = players && Object.values(players).find(
            (p) => Number(p.id) === playerId
        );
        if (!player) {
            return;
        }
        const existing = document.getElementById(`player-board-${playerId}`);
        if (existing) {
            existing.replaceWith(this.createPlayerBoard(player));
        }
    }

    /**
     * Align one player's HIDDEN hand (a spectator's view of another player's
     * hand) to a target count by removing surplus hidden hand cards. The discard
     * pile is not visualized, so a spectator only ever sees the hand COUNT (via
     * the "Hand (N)" badge), never a face — so trimming the blanked
     * (FOLLOWER_HIDDEN_ID) entries keeps the count correct without exposing
     * anything. A no-op for the owner (their own hand is face-up, never hidden).
     *
     * @param {number} playerId the discarding player
     * @param {number} targetCount the new (post-discard) hand count
     */
    _trimHiddenHandCount(playerId, targetCount) {
        const deck = this.gamedatas.followerDeck;
        if (!Array.isArray(deck)) {
            return;
        }
        const isHiddenHand = (card) =>
            card.location === 'hand'
            && Number(card.ownerPlayerId) === Number(playerId)
            && card.id === Game.FOLLOWER_HIDDEN_ID;
        let count = 0;
        for (const card of deck) {
            if (isHiddenHand(card)) {
                count++;
            }
        }
        const toRemove = count - targetCount;
        if (toRemove <= 0) {
            return;
        }
        // Remove from the end (order is irrelevant — the hidden cards are
        // indistinguishable).
        let removed = 0;
        for (let i = deck.length - 1; i >= 0 && removed < toRemove; i--) {
            if (isHiddenHand(deck[i])) {
                deck.splice(i, 1);
                removed++;
            }
        }
    }

    /**
     * Handle the "achievementClaimed" notification: re-render the turn after an
     * Achievement is claimed (claiming stays in ForumTurn). The "Claim Achievement"
     * control in the top status bar is dropped (it is only shown while still
     * available).
     *
     * @param {ForumTurnNotification} args
     */
    async notif_achievementClaimed(args) {
        this.renderTurnFromNotification(args);
    }

    /**
     * Re-render the ForumTurn UI from an in-state action's notification payload
     * (place / claim). The payload is the turn view (see
     * ForumTurn::turnNotificationData); we rebuild the ForumTurnArgs the render
     * methods expect and hand it to ForumTurn#renderTurn. The unoccupied cells
     * are not re-drawn: after the Patrician is placed there are none to show, and
     * the only time cells are drawn (before placement) is the placement itself,
     * which is not in-state.
     *
     * @param {ForumTurnNotification} args
     */
    renderTurnFromNotification(args) {
        // The viewer is the active player only when they are the one whose turn
        // this is (the placing / acting player).
        const isActive = Number(this.gamedatas && this.gamedatas.me) === Number(args.player_id);
        // The placed Patrician's cell gates the turn UI (patricianCol/patricianRow);
        // its marker itself is drawn separately on the persistent Forum layer (see
        // notif_patricianPlaced), so the turn args carry no `patrician` object.
        const patrician = args.patrician || null;
        const turnArgs = {
            playerId: args.player_id,
            patricianCol: patrician ? patrician.col : null,
            patricianRow: patrician ? patrician.row : null,
            colActionId: args.colActionId,
            colActionStatus: args.colActionStatus,
            colActionPower: args.colActionPower,
            rowActionId: args.rowActionId,
            rowActionStatus: args.rowActionStatus,
            rowActionPower: args.rowActionPower,
            achievementClaimed: args.achievementClaimed,
            unoccupiedCells: [],
        };
        this.forumTurn.renderTurn(turnArgs, isActive);
    }
}
