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
 * @typedef {Gamedatas<NovaRomaPlayer> & {
 * }} NovaRomaGamedatas
 */
/**
* @typedef {Object} PlayerTurnArgs
* @property {number[]} playableCardsIds
*/

/**
 * We create one State class per declared state on the PHP side, to handle all state specific code here.
 * onEnteringState, onLeavingState and onPlayerActivationChange are predefined names that will be called by the framework.
 * When executing code in this state, you can access the args using this.args
 */
class PlayerTurn {
    /** @type {PlayerTurnArgs} */
    args;

    /**
     * @param {Game} game
     * @param {Bga} bga
     */
    constructor(game, bga) {
        this.game = game;
        this.bga = bga;
    }

    /**
     * This method is called each time we are entering the game state. You can use this method to perform some user interface changes at this moment.
     * 
     * @param {PlayerTurnArgs} args 
     * @param {boolean} isCurrentPlayerActive 
     */
    onEnteringState(args, isCurrentPlayerActive) {
        this.bga.statusBar.setTitle(isCurrentPlayerActive ? 
            _('${you} must play a card or pass') :
            _('${actplayer} must play a card or pass')
        );
      
        if (isCurrentPlayerActive) {
            const playableCardsIds = args.playableCardsIds; // returned by the PlayerTurn::getArgs

            // Add test action buttons in the action status bar, simulating a card click:
            playableCardsIds.forEach(
                cardId => this.bga.statusBar.addActionButton(_('Play card with id ${card_id}').replace('${card_id}', `${cardId}`), () => this.onCardClick(cardId))
            ); 

            this.bga.statusBar.addActionButton(_('Pass'), () => this.bga.actions.performAction("actPass"), { color: 'secondary' }); 
        }
    }

    /**
     * This method is called each time we are leaving the game state. You can use this method to perform some user interface changes at this moment.
     * 
     * @param {PlayerTurnArgs} args 
     * @param {boolean} isCurrentPlayerActive 
     */
    onLeavingState(args, isCurrentPlayerActive) {
    }

    /**
     * This method is called each time the current player becomes active or inactive in a MULTIPLE_ACTIVE_PLAYER state. You can use this method to perform some user interface changes at this moment.
     * on MULTIPLE_ACTIVE_PLAYER states, you may want to call this function in onEnteringState using `this.onPlayerActivationChange(args, isCurrentPlayerActive)` at the end of onEnteringState.
     * If your state is not a MULTIPLE_ACTIVE_PLAYER one, you can delete this function.
     * 
     * @param {PlayerTurnArgs} args 
     * @param {boolean} isCurrentPlayerActive 
     */
    onPlayerActivationChange(args, isCurrentPlayerActive) {
    }

    /**
     * @param {number} card_id 
     */
    onCardClick(card_id) {
        console.log('onCardClick', card_id);

        this.bga.actions.performAction("actPlayCard", { 
            card_id,
        }).then(() =>  {                
            // What to do after the server call if it succeeded
            // (most of the time, nothing, as the game will react to notifs / change of state instead, so you can delete the `then`)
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
        this.playerTurn = new PlayerTurn(this, bga);
        this.bga.states.register('PlayerTurn', this.playerTurn);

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

        // Setup game notifications to handle (see "setupNotifications" method below)
        this.setupNotifications();

        console.log( "Ending game setup" );
    }

    /**
     * Place action tiles in the Forum Area of the board
     * 8 tiles in 2 rows: Recruit, Build, Produce, Sail (top)
     *                    Race, Petition, Trade, Upgrade (bottom)
     */
    setupActionTiles() {
        const actionTiles = [
            { id: 'action-recruit', name: 'Recruit' },
            { id: 'action-build', name: 'Build' },
            { id: 'action-produce', name: 'Produce' },
            { id: 'action-sail', name: 'Sail' },
            { id: 'action-race', name: 'Race' },
            { id: 'action-petition', name: 'Petition' },
            { id: 'action-trade', name: 'Trade' },
            { id: 'action-upgrade', name: 'Upgrade' },
        ];

        actionTiles.forEach(tile => {
            const board = document.getElementById('nr-board');
            if (board) {
                board.insertAdjacentHTML('beforeend', `
                    <div id="${tile.id}" class="nr-action-tile" 
                         title="${tile.name}"></div>
                `);
                
                // Add click handler for each action tile
                document.getElementById(tile.id).addEventListener('click', () => {
                    console.log('Action tile clicked:', tile.id);
                    // TODO: Implement action handling when action tiles are clickable
                });
            }
        });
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
    
    /*
    Example:
    async notif_cardPlayed( args ) {
        // Note: args contains the arguments specified during you "notifyAllPlayers" / "notifyPlayer" PHP call
        
        // TODO: play the card in the user interface.
    }
    */
}
