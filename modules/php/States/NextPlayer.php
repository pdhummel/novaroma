<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\GameState;
use Bga\Games\NovaRoma\Game;

/**
 * Turn-end router for the Forum Phase.
 *
 * After a player ends their turn (ForumTurn::actEndTurn), this state decides
 * what happens next:
 *   - per-turn offer refreshes (Follower / Shipping / Building / Basic Estate)
 *     for the player who just finished — TODO: those offers are not modelled yet
 *     (a later step; design doc §7);
 *   - if every player has placed all 3 Patricians this round, the Forum Phase
 *     ends and the game moves to the Cleanup Phase;
 *   - otherwise, activate the next player (clockwise) and start their turn.
 */
class NextPlayer extends GameState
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
     * Turn-end routing.
     *
     * @param int $activePlayerId the player who just finished their turn
     * @return class-string<GameState> the next state (ForumTurn or CleanupPhase)
     */
    function onEnteringState(int $activePlayerId)
    {
        // Give a little extra time to the player who just completed a turn
        // (matches the original NextPlayer behaviour).
        $this->game->giveExtraTime($activePlayerId);

        // Per-turn offer refreshes (Follower / Shipping / Building / Basic
        // Estate) for the player who just finished. TODO: these offers are not
        // modelled yet (a later step); see the design doc §7.

        // End the Forum Phase once every player has placed all 3 Patricians.
        $round = $this->game->getRound();
        $placed = $this->game->countPatriciansThisRound($round);
        $needed = Game::PATRICIANS_PER_ROUND * $this->game->playerCount();
        if ($placed >= $needed) {
            return CleanupPhase::class;
        }

        // Otherwise activate the next player (clockwise) and start their turn.
        $this->game->activeNextPlayer();
        return ForumTurn::class;
    }
}
