<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Race Action (Forum Phase) — skeleton stub.
 *
 * The Race action (rulebook p.12):
 *   1. advance your Hippodrome Tokens power spaces across the 3 tracks (split;
 *      stack on occupied spaces);
 *   2. optionally discard 1 Artisan (from the Available area) for +1 space on a
 *      track;
 *   3. crossing a line costs the horses shown (or the token may not cross);
 *   4. each crossing onto a golden-wheel space: take 1 set-aside Achievement
 *      token OR +1 Influence.
 *
 * Skeleton: entering the action immediately returns to the player's turn (via
 * ActionStateBase::onEnteringState). The real logic and the power calculation
 * are a later step (design doc §11).
 */
class RaceAction extends ActionStateBase
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 46,
            type: StateType::ACTIVE_PLAYER,
        );
    }
}
