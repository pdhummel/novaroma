<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Sail Action (Forum Phase) — skeleton stub.
 *
 * The Sail action (rulebook p.10):
 *   1. take 1 Shipping Contract from the offer by power (power 1 -> 2 leftmost,
 *      power 2 -> 3, power 3 -> all); pay its goods/coins; a contract may be
 *      completed even if no ship can sail;
 *   2. move ships along the two routes with sails = power (split across the two
 *      ships, no backwards); collect Harbor rewards entered/passed; Victory
 *      Ports score 14 / 12 / 10 VP by order of arrival.
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class SailAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 44,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
