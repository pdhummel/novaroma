<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Trade Action (Forum Phase) — skeleton stub.
 *
 * The Trade action (rulebook p.8):
 *   1. (mandatory) gain power in coins;
 *   2. optionally discard Followers from hand for +1 coin per 2 discarded;
 *   3. optionally spend coins to buy goods (1 coin = 1 good of choice).
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class TradeAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 40,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
