<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\Game;

/**
 * Forum Phase (second phase of each round) — NOT YET IMPLEMENTED.
 *
 * After the Emperor is placed (EmperorPhase), the round's Forum Phase begins:
 * players take turns placing Patricians and performing the eight Forum actions
 * (Trade, Upgrade, Petition, Recruit, Sail, Build, Race, Produce). That logic
 * is not implemented yet, so this state is a stub that only marks the
 * transition point out of the Emperor Phase.
 *
 * When implemented, onEnteringState should activate the first player and
 * transition to a per-turn state (e.g. a PlayerTurn/NextPlayer pair), and the
 * `phase` global var should be set to "forum".
 */
class ForumPhase extends \Bga\GameFramework\States\GameState
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 20,
            type: StateType::GAME,
        );
    }

    /**
     * Forum Phase entry point (stub).
     *
     * The Forum Phase is not implemented yet. Until then the game rests here
     * with no active player; a TODO marks where the per-turn logic will go.
     */
    function onEnteringState(int $activePlayerId)
    {
        // TODO: implement the Forum Phase.
        // 1. Set the `phase` global var to "forum".
        // 2. Activate the first player and transition to the per-turn state.
        // 3. End the round (and advance to Cleanup / the next round's Emperor
        //    Phase) once the round's actions are complete.
    }
}
