<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Petition Action (Forum Phase) — skeleton stub (the nested action).
 *
 * The Petition action (rulebook p.9) has two paths:
 *   1. claim the First Player Token by spending 2 Influence (only if unclaimed
 *      this round, and not on the starter's first turn); or
 *   2. pay Influence (up to the Petition power) to perform any one of the other
 *      seven actions at the power level paid. Only Priestess, Singer and Oracle
 *      Followers may be activated through a Petition.
 *
 * When path 2 is chosen, this state transitions to the chosen action's
 * sub-state; that action must return here (not to ForumTurn) so the Petition is
 * marked performed before the turn continues (design doc §4.4.3).
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class PetitionAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 42,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
