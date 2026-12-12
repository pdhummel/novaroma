<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Upgrade Action (Forum Phase) — skeleton stub.
 *
 * The Upgrade action (rulebook p.8):
 *   1. (mandatory) gain power in influence (over 8 -> 1 coin each);
 *   2. optionally spend wine for +1 influence each;
 *   3. optionally take 1 Estate Tile from the offer (free / 1 coin / 1 wine)
 *      into the Production Area (empty space or replace an existing tile).
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class UpgradeAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 41,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
