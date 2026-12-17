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
use Bga\Games\NovaRoma\States\ForumTurn;

/**
 * Base class for the eight Forum action sub-states (the orchestration skeleton).
 *
 * Each Forum action (rulebook pp.8-13) is its own ACTIVE_PLAYER state entered
 * from ForumTurn::actPerformAction, which marks the action the active one (in the
 * turn) and transitions here. A sub-state now STAYS active and presents the
 * action's sub-choices. The two completions are mutually exclusive (rulebook
 * p.7: you may forfeit an action OR take sub-actions, not both):
 *   - the forfeit (actForfeit, gain 1 Coin, no Followers/powers, complete the
 *     action) is available only while NO non-forfeit sub-action has been taken;
 *   - the finish / End Action (actFinish, complete the action) is available only
 *     AFTER at least one non-forfeit sub-action has been taken.
 * A non-forfeit sub-action (in the concrete subclass) records progress in the
 * turn (Game::markActionSubActionPerformed), which flips the gate from Forfeit to
 * End Action. The skeleton actions have no other sub-choices yet, so for them
 * only the forfeit is ever available (End Action is never reached).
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
     * presenting the action's sub-choices (the forfeit, available while no
     * non-forfeit sub-action has been taken, plus a finish / End Action, available
     * once one has — the two mutually exclusive, rulebook p.7 — and, for the real
     * actions, their own mandatory/optional steps). The skeleton resolves no
     * mandatory step here.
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
     * and the action's power (rulebook p.7). The placed Patrician is NOT sent
     * here: it is a persistent Forum layer (gamedatas.forumPlacements, rendered in
     * setup() and added live via the "patricianPlaced" notification), so it stays
     * on the board on its own — the sub-state neither draws nor removes it, and it
     * is never lost when the turn ends (it is recalled only in Cleanup). The real
     * actions will add their power-dependent sub-choices here (design doc §4.4).
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $turn = $this->game->getCurrentTurn();
        $playerId = (int) ($turn['player_id'] ?? 0);
        $activeAction = $this->game->getActiveAction();

        return [
            'actionId'  => $activeAction,
            'playerId'  => $playerId,
            'power'     => $this->game->actionPowerOrNull($playerId, $activeAction),
            // Whether a non-forfeit sub-action has been taken yet (drives the
            // Forfeit / End-Action gating on the front end: Forfeit is shown only
            // while this is false, End Action only while it is true).
            'subactionTaken' => $this->game->hasActionSubActionTaken(),
        ];
    }

    /**
     * Finish the action: mark it performed and return to the turn, which offers
     * the remaining action / End Turn. Available in every action sub-state, but
     * only AFTER a non-forfeit sub-action has been taken — you may forfeit an
     * action OR take sub-actions, not both (rulebook p.7); a fresh action has no
     * End Action (only the forfeit, available until the first sub-action). The
     * active action is cleared.
     *
     * @param int $activePlayerId the acting player
     * @return class-string<GameState> the next state (ForumTurn)
     * @throws UserException if no action is active (nothing to finish) or if no
     *   non-forfeit sub-action has been taken yet (End Action is not available)
     */
    #[PossibleAction]
    public function actFinish(int $activePlayerId)
    {
        $actionId = $this->game->getActiveAction();
        if ($actionId === null) {
            throw new UserException('No action is in progress to finish');
        }
        // End Action is available only once a non-forfeit sub-action has been
        // taken (forfeit OR sub-actions, not both — rulebook p.7).
        if (!$this->game->hasActionSubActionTaken()) {
            throw new UserException('Take a sub-action before ending the action');
        }
        $this->game->markActionPerformed($actionId);
        $this->game->setActiveAction(null);
        return ForumTurn::class;
    }

    /**
     * Forfeit the action: gain 1 Coin (no Followers/powers), complete the action,
     * and return to the turn (rulebook p.7). This is the sub-action available at
     * the start of every action sub-state — but ONLY while no non-forfeit
     * sub-action has been taken: you may forfeit an action OR take sub-actions,
     * not both (rulebook p.7), so once a sub-action has been taken the forfeit
     * closes (End Action, actFinish, becomes the only completion). The active
     * action is cleared and the turn is offered the remaining action / End Turn.
     *
     * @param int $activePlayerId the acting player
     * @return class-string<GameState> the next state (ForumTurn)
     * @throws UserException if no action is active (nothing to forfeit), or if a
     *   non-forfeit sub-action has already been taken (the forfeit is no longer
     *   available)
     */
    #[PossibleAction]
    public function actForfeit(int $activePlayerId)
    {
        $actionId = $this->game->getActiveAction();
        if ($actionId === null) {
            throw new UserException('No action is in progress to forfeit');
        }
        // Forfeit is available only before any non-forfeit sub-action: you may
        // forfeit an action OR take sub-actions, not both (rulebook p.7).
        if ($this->game->hasActionSubActionTaken()) {
            throw new UserException('You cannot forfeit an action once a sub-action has been taken');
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
     * quit, but the game must still advance. Complete the active action (if one is
     * in progress) in the simplest legal way — forfeit it (+1 Coin, no powers)
     * when no non-forfeit sub-action has been taken, or mark it performed (no
     * extra Coin) when a sub-action already was, since Forfeit is then no longer
     * legal — then return to the turn, whose zombie finishes the remaining turn.
     *
     * @param int $playerId the (quit) player
     * @return class-string<GameState> the next state (ForumTurn)
     */
    function zombie(int $playerId)
    {
        $actionId = $this->game->getActiveAction();
        if ($actionId !== null) {
            // A (quit) player must still complete the active action. If a
            // non-forfeit sub-action was already taken, Forfeit is no longer
            // legal (you cannot forfeit after acting) — complete the action as
            // performed instead (no extra Coin). Otherwise forfeit it (+1 Coin,
            // the simplest legal completion).
            if ($this->game->hasActionSubActionTaken()) {
                $this->game->markActionPerformed($actionId);
            } else {
                $this->game->forfeitAction($playerId, $actionId);
            }
            $this->game->setActiveAction(null);
        }
        return ForumTurn::class;
    }
}
