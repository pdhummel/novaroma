<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Build Action (Forum Phase) — skeleton stub.
 *
 * The Build action (rulebook p.11):
 *   1. take 1 Building Contract from the offer by power (power 1 -> 2 leftmost,
 *      power 2 -> 3, power 3 -> all); pay its goods/coins (and 1 Artisan from the
 *      Available area if the contract requires it); a contract may be completed
 *      even if no building can be placed;
 *   2. place your-color building blocks matching the contract's shape/size in a
 *      zone by power (power 1 -> A, power 2 -> A/B, power 3 -> A/B/C); rotate /
 *      flip; unoccupied spaces only; if a Building Reward Token becomes fully
 *      surrounded (orthogonal + diagonal) by blocks, the adjacent players collect
 *      its reward.
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class BuildAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 45,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
