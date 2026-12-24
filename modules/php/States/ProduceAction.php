<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;

/**
 * Produce Action (Forum Phase) — rulebook p.13.
 *
 * The Produce action lets the player generate rewards with Artisans: for each
 * power the player has, they may perform one sub-action, in any order (rulebook
 * p.13: "You may perform this action once for each power you have. You may
 * perform them in any order"). The two sub-actions (an example with power 2):
 *   - hire an Artisan (actHireArtisan): cost 1 Wheat, take a new Artisan from
 *     the general supply into the Available Artisan Area 1; OR
 *   - place an Artisan (a later step): move an Artisan from the Available Artisan
 *     Area 1 into a cell of the Production Area 2 (the 3x3 Estate grid),
 *     immediately collecting the goods in that row and column (+1 of each good
 *     for every other Artisan already in that row/column, plus the Estate Tile
 *     reward if the cell holds one).
 *
 * So the powers form a BUDGET shared by the hire and (later) place sub-actions:
 * power 2 -> hire 2, or place 2, or hire 1 then place 1. Each sub-action spends
 * one power (the `produce_power_used` flag in the current turn, like the Race's
 * `race_steps_advanced`), so a sub-action is available only while a power remains
 * (`producePowerRemaining > 0`). The flag lives in the current turn (reset per
 * turn in ForumTurn::newTurn), so it survives a mid-action page refresh.
 *
 * This step implements the HIRE sub-action (actHireArtisan); the PLACE sub-action
 * (and the row/column goods collection) is a later step.
 *
 * The two completions (inherited from ActionStateBase) are mutually exclusive —
 * you may forfeit an action OR take sub-actions, not both (rulebook p.7):
 *   - Forfeit (actForfeit): +1 Coin, no powers, complete the action — available
 *     only while no hire has been taken;
 *   - End Action (actFinish): mark the action performed and return to the turn —
 *     available only after at least one hire has been taken.
 * Each hire (actHireArtisan) records progress (Game::markActionSubActionPerformed),
 * which flips the gate from Forfeit to End Action (carried to the front end by
 * the "produceChanged" notification's `subactionTaken` field).
 *
 * Front end: each sub-action is an in-state action (no state transition), so BGA
 * does not re-run onEnteringState; each therefore emits:
 *   - "resourcesChanged" (the player's fresh board row): the board is drawn once
 *     in setup() and is redrawn live so the spent Wheat and the new Artisan show
 *     without a page refresh (the log message names the acting player);
 *   - "produceChanged" (the fresh button gates, see getArgs): the status-bar
 *     buttons re-render — the "Hire Artisan" button re-gates on powerRemaining
 *     and wheat, and the Forfeit / End-Action switch flips the moment the first
 *     hire is taken.
 *
 * All sub-actions are guarded by requireProduceActive (the active action must be
 * the Produce action), so they can never run under a different action sub-state.
 */
class ProduceAction extends ActionStateBase
{
    /**
     * The Produce action id (the ForumArea action tile "action-produce"). Used
     * by requireProduceActive to guard the sub-actions and by the guards to
     * resolve the action's power (Game::actionPower).
     */
    public const ACTION_ID = 'action-produce';

    /** The cost to hire 1 Artisan (rulebook p.13): 1 Wheat. */
    public const HIRE_WHEAT_COST = 1;

    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 47,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * The Produce sub-state's front-end args: the shared action sub-state args
     * (action id / acting player / power / subactionTaken) plus the hire button
     * gates:
     *   - powerRemaining: the powers not yet spent this action (power minus the
     *                     `produce_power_used` flag) — the "Hire Artisan" button
     *                     is enabled only while > 0 (and it is shown in the title
     *                     as "N powers remaining");
     *   - wheat:          the acting player's Wheat — the "Hire Artisan" button
     *                     is enabled only while >= HIRE_WHEAT_COST (1);
     *   - artisans:       the acting player's Available Artisan Area count (drawn
     *                     on the player board; re-sent so the count redraws after
     *                     a hire, mirroring the Race's "artisans" gate).
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $args = parent::getArgs();
        $turn = $this->game->getCurrentTurn();
        $playerId = (int) ($turn['player_id'] ?? 0);

        $args['powerRemaining'] = $this->producePowerRemaining($playerId);
        $args['wheat']          = $this->game->getGood($playerId, 'wheat');
        $args['artisans']       = $this->game->getArtisans($playerId);

        return $args;
    }

    /**
     * Hire 1 Artisan (rulebook p.13): pay 1 Wheat and take a new Artisan from the
     * general supply into the Available Artisan Area 1. Available any number of
     * times, but each hire spends one of the action's powers (the budget, see
     * producePowerRemaining), so the hire is enabled only while a power remains;
     * it also needs a Wheat to pay the cost (the front end re-gates both via
     * "produceChanged"). "You may have any number of Artisans during the round"
     * (the cap of 3 is a Cleanup concern — PlayerBoard::clampArtisans), so the
     * Available Artisan Area is NOT capped here (a power-3 hire can grow it past 3:
     * the player starts with 1, so 4+ Artisans are reachable).
     *
     * Stays in the sub-state; as a (non-forfeit) sub-action it flips the Forfeit /
     * End-Action gate (Forfeit closes, End Action opens). Emits "resourcesChanged"
     * (the spent Wheat + the new Artisan, the board redraw) and "produceChanged"
     * (the fresh button gates).
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Produce action is not the active one, if no
     *   power remains in the budget, or if the player cannot afford the 1 Wheat
     */
    #[PossibleAction]
    public function actHireArtisan(int $activePlayerId): void
    {
        $this->requireProduceActive();

        // Each hire spends one of the action's powers (rulebook p.13: "perform
        // this action once for each power you have"); a power must remain in the
        // budget (producePowerRemaining floors at 0, so 0 means exhausted — or the
        // power is unresolvable, which should not happen while the action is
        // active, but the same guard rejects it).
        if ($this->producePowerRemaining($activePlayerId) <= 0) {
            throw new UserException('You have no Produce power left to hire an Artisan');
        }
        // The hire costs 1 Wheat (rulebook p.13).
        if ($this->game->getGood($activePlayerId, 'wheat') < self::HIRE_WHEAT_COST) {
            throw new UserException('You need 1 Wheat to hire an Artisan');
        }

        // Pay the cost (1 Wheat) and take a new Artisan from the general supply
        // into the Available Artisan Area (addArtisans is unclamped in play — see
        // the class docblock: any number during the round).
        $this->game->addGood($activePlayerId, 'wheat', -self::HIRE_WHEAT_COST);
        $this->game->addArtisans($activePlayerId, 1);

        // Spend one power of the budget and mark the (non-forfeit) sub-action
        // taken: this flips the action's Forfeit / End-Action gate (Forfeit
        // closes, End Action opens).
        $this->markPowerUsed();
        $this->game->markActionSubActionPerformed();

        // Two in-state notifications (BGA does not re-run onEnteringState without a
        // state transition): "resourcesChanged" redraws the board (the spent Wheat
        // + the new Artisan), "produceChanged" re-renders the status-bar buttons
        // (the spent power shrinks powerRemaining; the Wheat re-gates; the
        // subactionTaken gate flips).
        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyProduceChanged($activePlayerId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Guard: the active action (the one the turn is resolving, see
     * Game::getActiveAction) must be the Produce action. The sub-state class and
     * the active action are independent in the skeleton (a sub-state's shared
     * methods read the active action from the turn), so each Produce sub-action
     * re-checks it instead of trusting which class dispatched it.
     */
    private function requireProduceActive(): void
    {
        if ($this->game->getActiveAction() !== self::ACTION_ID) {
            throw new UserException('These sub-actions are only available during the Produce action');
        }
    }

    /**
     * The powers the player has not yet spent this Produce action: the action's
     * power (rulebook p.7) minus the powers already spent (the `produce_power_used`
     * flag in the current turn, reset per turn in ForumTurn::newTurn). Floored at 0
     * (once the power is spent, no power remains — the last hire throws). The power
     * is null only for an unknown action / player (should not happen here — the
     * action is active), in which case 0 powers remain. This is the budget shared
     * by the hire and (later) place sub-actions (each spends one power).
     *
     * @param int $playerId the acting player
     * @return int the remaining powers, 0..power
     */
    private function producePowerRemaining(int $playerId): int
    {
        $power = $this->game->actionPowerOrNull($playerId, self::ACTION_ID);
        if ($power === null) {
            return 0;
        }
        $turn = $this->game->getCurrentTurn();
        $used = (int) ($turn['produce_power_used'] ?? 0);
        return max(0, $power - $used);
    }

    /**
     * Record one spent power in the current turn (the `produce_power_used` flag):
     * +1 to the count of powers spent on the hire (and later the place) sub-actions
     * this action. The flag lives in the current turn (reset per turn in
     * ForumTurn::newTurn), so it survives a mid-action page refresh; the powers
     * remaining are `power - produce_power_used` (see producePowerRemaining).
     */
    private function markPowerUsed(): void
    {
        $turn = $this->game->getCurrentTurn();
        $turn['produce_power_used'] = (int) ($turn['produce_power_used'] ?? 0) + 1;
        $this->game->setCurrentTurn($turn);
    }

    /**
     * The "resourcesChanged" notification (mirrors ActionStateBase::actForfeit /
     * RaceAction::notifyArtisanSpent): the acting player's fresh board row, so the
     * player board (drawn once in setup()) redraws the spent Wheat and the new
     * Artisan without a page refresh. The log message names the player, so the args
     * also carry the BGA log keys (player_id + player_name, for colour formatting)
     * alongside the board row — harmless to the front end, which reads only the row's
     * id + resource fields.
     *
     * @param int $playerId the acting player
     */
    private function notifyResourcesChanged(int $playerId): void
    {
        // The fresh board row (id + resource fields) redraws the player board; the
        // log keys (player_id + player_name) name the player in the message.
        $row = $this->game->playerResourceRow($playerId);
        $row['player_id']   = $playerId;
        $row['player_name'] = $this->game->getPlayerNameById($playerId);

        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('${player_name} hires an Artisan (Produce)'),
            $row
        );
    }

    /**
     * The "produceChanged" notification: the fresh button gates (the same Produce
     * fields getArgs sends — power / powerRemaining / wheat / artisans, plus the
     * acting player's id and the Forfeit / End-Action gate), so the front end
     * re-renders the Produce sub-state's status-bar buttons after an in-state
     * sub-action (BGA does not re-run onEnteringState without a state transition).
     * Mirrors the Trade action's "tradeChanged" and the Race action's "raceChanged".
     *
     * @param int $playerId the acting player
     */
    private function notifyProduceChanged(int $playerId): void
    {
        $this->bga->notify->all(
            'produceChanged',
            clienttranslate('The Produce action was updated'),
            [
                'playerId'       => $playerId,
                'power'          => $this->game->actionPowerOrNull($playerId, self::ACTION_ID),
                'powerRemaining' => $this->producePowerRemaining($playerId),
                // The Wheat re-gates the "Hire Artisan" button (>= 1 to hire); the
                // Artisan count redraws on the player board (the new Artisan).
                'wheat'          => $this->game->getGood($playerId, 'wheat'),
                'artisans'       => $this->game->getArtisans($playerId),
                'subactionTaken' => $this->game->hasActionSubActionTaken(),
            ]
        );
    }
}
