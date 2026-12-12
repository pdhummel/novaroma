<?php
/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * NovaRoma implementation : © <Your name here> <Your email address here>
 *
 * This code has been produced on the BGA studio platform for use on
 * http://boardgamearena.com. See http://en.boardgamearena.com/#!doc/Studio for
 * more information.
 * -----
 *
 * ActionStateBase.php
 *
 * Base class for the eight Forum action sub-states (Trade, Upgrade, Petition,
 * Recruit, Sail, Build, Race, Produce) during the orchestration skeleton.
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

use Bga\GameFramework\States\GameState;
use Bga\Games\NovaRoma\States\ForumTurn;

/**
 * Base class for the eight Forum action sub-states (the orchestration skeleton).
 *
 * Each Forum action (rulebook pp.8-13) is its own ACTIVE_PLAYER state. In this
 * skeleton they are all stubs: entering one immediately returns to the player's
 * turn (ForumTurn). The real action logic (and the power calculation, and moving
 * the "performed" marking out of ForumTurn::actPerformAction and into each
 * action's completion) is a later step (design doc §11).
 *
 * This class is intentionally NOT a discoverable state: it lives outside the
 * States/ directory (so the framework's state auto-discovery does not pick it up)
 * and it is abstract (so it can never be instantiated as a state). Concrete
 * subclasses in States/ supply their own state id and, later, their own
 * onEnteringState / PossibleActions.
 */
abstract class ActionStateBase extends GameState
{
    /**
     * Skeleton: an action sub-state does nothing but return to the turn. The
     * "performed" marking is currently done by ForumTurn::actPerformAction; a
     * later step moves it here (into each action's completion).
     *
     * @param int $activePlayerId the acting player (unused by the skeleton)
     * @return class-string<GameState> the next state (ForumTurn)
     */
    function onEnteringState(int $activePlayerId)
    {
        return ForumTurn::class;
    }

    /**
     * Zombie mode (required for every ACTIVE_PLAYER state). The acting player has
     * quit, but the game must still advance. Since the action is a no-op stub that
     * immediately returns to the turn (see onEnteringState), the zombie simply
     * advances the game to the next state, ForumTurn.
     *
     * @param int $playerId the (quit) player
     * @return class-string<GameState> the next state (ForumTurn)
     */
    function zombie(int $playerId)
    {
        return ForumTurn::class;
    }
}
