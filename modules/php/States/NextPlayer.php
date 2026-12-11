<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\Game;

class NextPlayer extends \Bga\GameFramework\States\GameState
{

    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 90,
            type: StateType::GAME,
            updateGameProgression: true,
        );
    }

    /**
     * Game state action, example content.
     *
     * The onEnteringState method of state `nextPlayer` is called everytime the current game state is set to `nextPlayer`.
     */
    function onEnteringState(int $activePlayerId) {

        // Give some extra time to the active player when he completed an action
        $this->game->giveExtraTime($activePlayerId);
        
        $this->game->activeNextPlayer();

        // Go to another gamestate.
        //
        // NOTE: this "advance to the next player" helper belongs to the Forum
        // Phase (per-player turns), which is not implemented yet. Until then it
        // is unreached; it returns to the ForumPhase stub so the reference stays
        // valid. When the Forum Phase is implemented, return its per-turn state.
        $gameEnd = false; // Here, we would detect if the game is over to make the appropriate transition
        if ($gameEnd) {
            return EndScore::class;
        } else {
            return ForumPhase::class;
        }
    }
}