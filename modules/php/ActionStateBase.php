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
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ForumArea;
use Bga\Games\NovaRoma\States\ForumTurn;

/**
 * Base class for the eight Forum action sub-states (the orchestration skeleton).
 *
 * Each Forum action (rulebook pp.8-13) is its own ACTIVE_PLAYER state entered
 * from ForumTurn::actPerformAction, which marks the action the active one (in the
 * turn) and transitions here. Unlike the old stub (which returned to the turn on
 * entry), a sub-state now STAYS active and presents the action's sub-choices —
 * one of which is ALWAYS available: the forfeit (actForfeit, gain 1 Coin, no
 * Followers/powers, complete the action; rulebook p.7). The skeleton actions have
 * no other sub-choices yet, so the only controls are the always-available forfeit
 * and a finish (actFinish) that completes the action.
 *
 * Completing the action (finish or forfeit) clears the active action and returns
 * to ForumTurn, which offers the remaining action / End Turn. The real action
 * logic (mandatory + optional sub-actions) and the power calculation are a later
 * step (design doc §11); those sub-actions will live alongside actForfeit /
 * actFinish here or in the concrete subclass.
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
     * @var Game the game (supplied by each concrete subclass's promoted
     *   constructor parameter; declared here so the shared sub-actions below can
     *   reach the turn helpers).
     */
    protected Game $game;

    /**
     * The action sub-state does not auto-transition on entry: it stays active,
     * presenting the action's sub-choices (the always-available forfeit plus a
     * finish, and — for the real actions — their own mandatory/optional steps).
     * The skeleton resolves no mandatory step here.
     *
     * @param int $activePlayerId the acting player (the current player)
     * @return void
     */
    function onEnteringState(int $activePlayerId)
    {
        // No mandatory step in the skeleton; the sub-state waits for the player
        // to finish (actFinish) or forfeit (actForfeit).
    }

    /**
     * The sub-state's state args for the front end: the action id being performed
     * (the active action set by ForumTurn::actPerformAction), the acting player,
     * the action's power (rulebook p.7), and the placed Patrician with its board
     * coordinates. The Patrician is sent so the front end keeps it visible on the
     * Forum while the action is performed: ForumTurn drew it, but BGA does not
     * persist DOM elements across the transition, so the sub-state must redraw it
     * from this arg (the Patrician stays for the whole turn — it is only removed
     * in Cleanup, not when an action is selected). The real actions will add their
     * power-dependent sub-choices here (design doc §4.4).
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $turn = $this->game->getCurrentTurn();
        $playerId = (int) ($turn['player_id'] ?? 0);
        $activeAction = $this->game->getActiveAction();

        // The placed Patrician's cell with board coordinates (null before it is
        // placed — should not happen here, since an action is only entered after
        // the Patrician is placed). Mirrors ForumTurn::getArgs' `patrician`.
        $patrician = null;
        if (($turn['patrician_col'] ?? null) !== null && ($turn['patrician_row'] ?? null) !== null) {
            $cell = ForumArea::emperorGridPosition((int)$turn['patrician_col'], (int)$turn['patrician_row']);
            $patrician = [
                'col'  => (int)$turn['patrician_col'],
                'row'  => (int)$turn['patrician_row'],
                'left' => $cell['x'],
                'top'  => $cell['y'],
            ];
        }

        return [
            'actionId'  => $activeAction,
            'playerId'  => $playerId,
            'power'     => $this->game->actionPowerOrNull($playerId, $activeAction),
            'patrician' => $patrician,
        ];
    }

    /**
     * Finish the action: mark it performed and return to the turn, which offers
     * the remaining action / End Turn. Available in every action sub-state
     * alongside the always-available forfeit. The active action is cleared.
     *
     * @param int $activePlayerId the acting player
     * @return class-string<GameState> the next state (ForumTurn)
     * @throws UserException if no action is active (nothing to finish)
     */
    #[PossibleAction]
    public function actFinish(int $activePlayerId)
    {
        $actionId = $this->game->getActiveAction();
        if ($actionId === null) {
            throw new UserException('No action is in progress to finish');
        }
        $this->game->markActionPerformed($actionId);
        $this->game->setActiveAction(null);
        return ForumTurn::class;
    }

    /**
     * Forfeit the action: gain 1 Coin (no Followers/powers), complete the action,
     * and return to the turn (rulebook p.7). This is the sub-action that is
     * ALWAYS available in every action sub-state. The active action is cleared and
     * the turn is offered the remaining action / End Turn.
     *
     * @param int $activePlayerId the acting player
     * @return class-string<GameState> the next state (ForumTurn)
     * @throws UserException if no action is active (nothing to forfeit)
     */
    #[PossibleAction]
    public function actForfeit(int $activePlayerId)
    {
        $actionId = $this->game->getActiveAction();
        if ($actionId === null) {
            throw new UserException('No action is in progress to forfeit');
        }
        $this->game->forfeitAction($activePlayerId, $actionId);
        $this->game->setActiveAction(null);

        // The forfeit added a Coin (forfeitAction). The player board is drawn
        // once in setup() and BGA does not re-run setup() on a state change, so
        // notify with the player's fresh board row so the front end can redraw
        // the Coin (and any other changed resource) without a page refresh.
        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('An action was forfeited (gain 1 Coin)'),
            $this->game->playerResourceRow($activePlayerId)
        );

        return ForumTurn::class;
    }

    /**
     * Zombie mode (required for every ACTIVE_PLAYER state). The acting player has
     * quit, but the game must still advance. Forfeit the active action (the
     * simplest legal completion — +1 Coin, no powers) if one is in progress, then
     * return to the turn, whose zombie finishes the remaining turn.
     *
     * @param int $playerId the (quit) player
     * @return class-string<GameState> the next state (ForumTurn)
     */
    function zombie(int $playerId)
    {
        $actionId = $this->game->getActiveAction();
        if ($actionId !== null) {
            $this->game->forfeitAction($playerId, $actionId);
            $this->game->setActiveAction(null);
        }
        return ForumTurn::class;
    }
}
