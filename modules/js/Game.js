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

/**
 * @typedef {Player & {
 *   energy: number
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
 * @typedef {Gamedatas<NovaRomaPlayer> & {
 *   forumActionPlacement: ForumActionPlacement[],
 *   emperorTopTile: EmperorTopTile | null,
 *   emperorPlacement: EmperorPlacement | null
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

export class Game {
    /**
     * @param {Bga} bga
     */
    constructor(bga) {
        console.log('novaroma constructor');
        this.bga = bga;

        // Declare the State classes
        this.emperorPhase = new EmperorPhase(this, bga);
        this.bga.states.register('EmperorPhase', this.emperorPhase);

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

        // Example to add a div on the game area
        this.bga.gameArea.getElement().insertAdjacentHTML('beforeend', `
            <div id="nr-board"></div>
        `);
        
        this.bga.gameArea.getElement().insertAdjacentHTML('beforeend', `
            <div id="player-tables"></div>
        `);

        // Setting up player boards
        Object.values(gamedatas.players).forEach(player => {
            // example of setting up players boards
            this.bga.playerPanels.getElement(Number(player.id)).insertAdjacentHTML('beforeend', `
                <span id="energy-player-counter-${player.id}"></span> Energy
            `);
            const counter = new ebg.counter();
            counter.create(`energy-player-counter-${player.id}`, {
                value: player.energy,
                playerCounter: 'energy',
                playerId: Number(player.id)
            });

            // example of adding a div for each player
            document.getElementById('player-tables').insertAdjacentHTML('beforeend', `
                <div id="player-table-${player.id}">
                    <strong>${player.name}</strong>
                    <div>Player zone content goes here</div>
                </div>
            `);
        });
        
        // Set up action tiles in the Forum Area
        this.setupActionTiles();

        // Set up the Emperor tile at its stack position (face-up until the
        // Emperor is placed, then face-down) and the placed Emperor figure.
        this.setupEmperorStack();
        this.setupEmperorPlacement();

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

    ///////////////////////////////////////////////////
    //// Utility methods
    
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
}
