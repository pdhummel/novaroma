<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Produce Action (Forum Phase) — skeleton stub.
 *
 * The Produce action (rulebook p.13): perform any combination of the following,
 * up to power times (once per power, any order):
 *   - hire 1 Artisan (cost 1 Wheat) into the Available Artisan Area; or
 *   - place 1 Artisan in the Production Area, immediately collecting the goods in
 *     that row and column (+1 of each good for every other Artisan already in that
 *     row/column, plus the Estate Tile reward if placed on one).
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class ProduceAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 47,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
