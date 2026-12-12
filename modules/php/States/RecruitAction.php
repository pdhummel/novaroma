<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Recruit Action (Forum Phase) — skeleton stub.
 *
 * The Recruit action (rulebook p.9):
 *   1. draw power Follower Cards into hand (from the offer and/or the draw deck,
 *      any mix; the offer is NOT refilled until the end of the turn);
 *   2. optionally play exactly 1 Follower from hand (cost by power: 2 coins at
 *      power 1, 1 coin at power 2, free at power 3; +1 Influence from the 4th
 *      Follower onward even if free; max 7 in the Follower Row);
 *   3. discard down to 6 if the hand exceeds 6.
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class RecruitAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 43,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
