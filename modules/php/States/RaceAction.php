<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;
use Bga\Games\NovaRoma\Hippodrome;

/**
 * Race Action (Forum Phase) — rulebook p.12 (the core advance mechanic).
 *
 * The active player advances their Hippodrome wheel tokens by the action's power
 * (rulebook p.7): each power is one step, and the steps are split across the 3
 * tracks as the player chooses. Concretely:
 *   - power 1 → advance 1 wheel token 1 step;
 *   - power 2 → advance 1 wheel token 2 steps, OR 2 tokens 1 step each;
 *   - power 3 → the 3 steps split any way the player likes.
 * A step is spent per "Advance <track>" sub-action (actAdvanceWheel), which moves
 * that track's wheel one position toward the finish and (when it lands on a
 * position another wheel occupies) stacks it on top of them (Game::advanceWheel /
 * Hippodrome::advanceWheel, the single source of truth). The steps the player has
 * not yet spent are the power plus the Artisan-bonus steps (actSpendArtisanForStep,
 * below) minus the steps already advanced this action; the front end gates the
 * three advance buttons on that count and the log / status bar show it ("N steps
 * remaining").
 *
 * In addition to the power steps the player may, any number of times while they
 * hold available Artisans, spend one for an extra step (actSpendArtisanForStep,
 * rulebook p.12 step 2: "You may discard 1 Artisan to advance 1 extra space on
 * any Hippodrome track — they become charioteers; it must come from the Available
 * Artisan Area"): it removes one Artisan from the board's artisan pool
 * (Game::addArtisans(-1)) and raises the step budget by one, which the player
 * then spends with the advance buttons (so the bonus step can go to any track,
 * exactly like a power step).
 *
 * The two completions (inherited from ActionStateBase) are mutually exclusive —
 * you may forfeit an action OR take sub-actions, not both (rulebook p.7):
 *   - Forfeit (actForfeit): +1 Coin, no powers, complete the action — available
 *     only while no advance OR Artisan-spend has been taken (the
 *     `_subactionTaken` gate).
 *   - End Action (actFinish): mark the action performed and return to the turn —
 *     available only once at least one advance OR Artisan-spend has been taken
 *     (either is a sub-action; both call markActionSubActionPerformed).
 *
 * Front end: each sub-action is an in-state action (no state transition), so BGA
 * does not re-run onEnteringState; each therefore emits:
 *   - "wheelMoved" (an advance: the fresh full wheel state, so the board redraws
 *     the moved wheel — the board is drawn once in setup() and kept in sync live
 *     here) with a log message naming the track and the steps remaining;
 *   - "resourcesChanged" (an Artisan-spend: the player's fresh board row, so the
 *     board redraws the spent Artisan) with a log message naming the player;
 *   - "raceChanged" (every sub-action: the fresh gates — power / stepsRemaining /
 *     artisans / subactionTaken, like the Trade action's "tradeChanged") so the
 *     status-bar advance buttons, the "Spend Artisan" button and the Forfeit /
 *     End-Action switch re-render (a spent step shrinks the count, at 0 the
 *     advance buttons vanish; a spent Artisan raises the count and re-gates the
 *     button on the new Artisan count).
 *
 * The line-crossing horse cost and the golden-wheel reward (take a set-aside
 * Achievement token or +1 Influence) are later steps (p.12); a wheel at the
 * finish stays put here (the step is still consumed).
 *
 * All sub-actions are guarded by requireRaceActive (the active action must be the
 * Race action), so they can never run under a different action sub-state.
 */
class RaceAction extends ActionStateBase
{
    /**
     * The Race action id (the ForumArea action tile "action-race"). Used by
     * requireRaceActive to guard the sub-actions and to resolve the action's
     * power (Game::actionPower).
     */
    public const ACTION_ID = 'action-race';

    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 46,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * The Race sub-state's front-end args: the shared action args (action id /
     * acting player / power) plus `stepsRemaining` — the steps the player has not
     * yet spent this action (the power plus the Artisan-bonus steps minus the
     * steps already advanced), and `artisans` — the player's available Artisans
     * (the "Spend Artisan (+1 step)" button is enabled while > 0). The front end
     * uses `power` for the title and `stepsRemaining` to gate the three advance
     * buttons (one per track, enabled while > 0) and to show "N steps remaining".
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $args = parent::getArgs();
        $playerId = (int) ($args['playerId'] ?? 0);
        $args['stepsRemaining'] = $this->raceStepsRemaining($playerId);
        // The available Artisans gate the "Spend Artisan (+1 step)" button: one
        // Artisan per extra step, repeatable while the pool is non-empty.
        $args['artisans'] = $this->game->getArtisans($playerId);
        return $args;
    }

    /**
     * Advance the given track's wheel one step (rulebook p.12): spend one of the
     * action's steps, move the track's wheel one position toward the finish (stack
     * on occupied), and re-render. Stays in the sub-state while steps remain (the
     * advance buttons re-check via "raceChanged"); when the last step is spent the
     * advance buttons vanish and End Action is the only completion.
     *
     * @param string $track the track to advance (red / blue / white)
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Race action is not the active one, the track is
     *   unknown, or no steps remain (all power already spent)
     */
    #[PossibleAction]
    public function actAdvanceWheel(string $track, int $activePlayerId): void
    {
        $this->requireRaceActive();
        if (!isset(Hippodrome::TRACK_Y[$track])) {
            throw new UserException('Unknown race track');
        }

        $remaining = $this->raceStepsRemaining($activePlayerId);
        if ($remaining <= 0) {
            throw new UserException('You have no Race steps remaining');
        }

        // Move the wheel one position (the geometry + stacking come from
        // Hippodrome; Game persists the changed rows).
        $this->game->advanceWheel($activePlayerId, $track);

        // One step consumed — regardless of whether the wheel actually moved (a
        // wheel at the finish stays put, the step is still spent). The flag lives
        // in the current turn, so it survives a mid-action page refresh.
        $this->markStepAdvanced();

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        // Two in-state notifications (BGA does not re-run onEnteringState without a
        // state transition): "wheelMoved" redraws the board (the moved wheel),
        // "raceChanged" re-renders the status-bar buttons + title (the spent step
        // shrinks the remaining count; at 0 the advance buttons vanish).
        $this->notifyWheelMoved($activePlayerId, $track, $remaining - 1);
        $this->notifyRaceChanged($activePlayerId);
    }

    /**
     * Spend one available Artisan for an extra Race step (rulebook p.12 step 2:
     * "You may discard 1 Artisan to advance 1 extra space on any Hippodrome track
     * — they become charioteers"). It removes one Artisan from the player's
     * Available Artisan Area (the board's artisan pool, Game::addArtisans(-1)) and
     * raises the step budget by one (the `race_steps_bonus` flag in the current
     * turn), which the player then spends with the advance buttons
     * (actAdvanceWheel — the bonus step can go to any track, exactly like a power
     * step). Repeatable while the player holds available Artisans (the front end
     * re-gates the button via "raceChanged"). Stays in the sub-state; emits
     * "resourcesChanged" (the spent Artisan) and "raceChanged" (the extra step
     * raises stepsRemaining — the advance buttons reappear; the "Spend Artisan"
     * button re-gates on the new Artisan count; and the Forfeit / End-Action gate
     * flips: this is a non-forfeit sub-action, so Forfeit closes and End Action
     * opens).
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Race action is not the active one, or if the
     *   player holds no available Artisans to spend
     */
    #[PossibleAction]
    public function actSpendArtisanForStep(int $activePlayerId): void
    {
        $this->requireRaceActive();
        // The Artisan must come from the Available Artisan Area (the board's
        // pool, not the Estate Production Area — rulebook p.12). One per extra
        // step; repeatable while the pool is non-empty.
        if ($this->game->getArtisans($activePlayerId) < 1) {
            throw new UserException('You have no available Artisans to spend for an extra Race step');
        }

        // Spend one Artisan (it becomes a charioteer) and raise the step budget by
        // one. The bonus lives in the current turn (reset per turn), so it
        // survives a mid-action page refresh.
        $this->game->addArtisans($activePlayerId, -1);
        $this->markArtisanBonusTaken();

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens) — the same
        // gate an advance (actAdvanceWheel) flips.
        $this->game->markActionSubActionPerformed();

        // Two in-state notifications (BGA does not re-run onEnteringState without a
        // state transition): "resourcesChanged" redraws the board (the spent
        // Artisan), "raceChanged" re-renders the status-bar buttons + title (the
        // extra step raises stepsRemaining — the advance buttons reappear; the
        // "Spend Artisan" button re-gates on the new Artisan count; Forfeit
        // closes, End Action opens).
        $this->notifyArtisanSpent($activePlayerId);
        $this->notifyRaceChanged($activePlayerId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Guard: the active action (the one the turn is resolving, see
     * Game::getActiveAction) must be the Race action. The sub-state class and the
     * active action are independent in the skeleton (a sub-state's shared methods
     * read the active action from the turn), so each Race sub-action re-checks it
     * instead of trusting which class dispatched it.
     */
    private function requireRaceActive(): void
    {
        if ($this->game->getActiveAction() !== self::ACTION_ID) {
            throw new UserException('These sub-actions are only available during the Race action');
        }
    }

    /**
     * The steps the player has not yet spent this Race action: the action's power
     * (rulebook p.7) plus the Artisan-bonus steps (the `race_steps_bonus` flag in
     * the current turn, one per Artisan spent via actSpendArtisanForStep) minus
     * the steps already advanced (the `race_steps_advanced` flag, reset per turn).
     * Floored at 0 (once the power + bonus is spent, no steps remain). The power is
     * null only for an unknown action / player (should not happen here — the
     * action is active), in which case 0 steps remain.
     *
     * @param int $playerId the acting player
     * @return int the remaining steps, 0..(power + bonus)
     */
    private function raceStepsRemaining(int $playerId): int
    {
        $power = $this->game->actionPowerOrNull($playerId, self::ACTION_ID);
        if ($power === null) {
            return 0;
        }
        $turn = $this->game->getCurrentTurn();
        $advanced = (int) ($turn['race_steps_advanced'] ?? 0);
        // The Artisan-bonus steps (actSpendArtisanForStep): one extra step per
        // Artisan spent this action, added to the power before subtracting the
        // steps already advanced.
        $bonus = (int) ($turn['race_steps_bonus'] ?? 0);
        return max(0, $power + $bonus - $advanced);
    }

    /**
     * Record one spent step in the current turn (the `race_steps_advanced` flag).
     * The flag lives in the current turn (reset per turn in
     * ForumTurn::newTurn), so it survives a mid-action page refresh; the remaining
     * steps are `power + bonus - advanced` (see raceStepsRemaining).
     */
    private function markStepAdvanced(): void
    {
        $turn = $this->game->getCurrentTurn();
        $turn['race_steps_advanced'] = (int) ($turn['race_steps_advanced'] ?? 0) + 1;
        $this->game->setCurrentTurn($turn);
    }

    /**
     * Record one Artisan-bonus step in the current turn (the `race_steps_bonus`
     * flag): +1 to the step budget (rulebook p.12 step 2, actSpendArtisanForStep).
     * The flag lives in the current turn (reset per turn in ForumTurn::newTurn), so
     * it survives a mid-action page refresh; the remaining steps are
     * `power + bonus - advanced` (see raceStepsRemaining).
     */
    private function markArtisanBonusTaken(): void
    {
        $turn = $this->game->getCurrentTurn();
        $turn['race_steps_bonus'] = (int) ($turn['race_steps_bonus'] ?? 0) + 1;
        $this->game->setCurrentTurn($turn);
    }

    /**
     * The "wheelMoved" notification: the fresh FULL wheel state (all tracks), so
     * the front end replaces gamedatas.wheels wholesale and redraws the board
     * (idempotent setupWheels) after an in-state advance — the board is drawn
     * once in setup() and BGA does not re-run it on a state change. The log
     * message is the "message to the player": it names the track advanced and the
     * steps remaining (the ${steps} placeholder carries a pre-formatted
     * singular/plural label, e.g. "2 steps remaining" / "1 step remaining").
     *
     * @param int  $playerId  the acting player
     * @param string $track   the track advanced (for the log message)
     * @param int  $remaining the steps left after this advance (for the log message)
     */
    private function notifyWheelMoved(int $playerId, string $track, int $remaining): void
    {
        // The full fresh wheel state (all tracks) for the board redraw.
        $wheels = $this->game->getWheelsState();

        // The steps-remaining label (singular/plural) for the log message.
        $stepsLabel = $remaining . ($remaining === 1 ? ' step remaining' : ' steps remaining');

        // The log message names the advancing player, so the args carry the BGA
        // log keys (player_id + player_name, for colour formatting) in addition
        // to the front-end key (playerId, read by notif_wheelMoved to redraw the
        // board). Mirrors the Trade action's public discard notification.
        $this->bga->notify->all(
            'wheelMoved',
            clienttranslate('${player_name} advances the ${track} track — ${steps}'),
            [
                'playerId'    => $playerId,
                'player_id'   => $playerId,
                'player_name' => $this->game->getPlayerNameById($playerId),
                'track'       => $track,
                'steps'       => $stepsLabel,
                'wheels'      => $wheels,
            ]
        );
    }

    /**
     * The "resourcesChanged" notification for an Artisan-spend (mirrors
     * ActionStateBase::actForfeit / TradeAction::notifyResourcesChanged): the
     * player's fresh board row, so the player board (drawn once in setup()) redraws
     * the spent Artisan without a page refresh. The log message names the player,
     * so the args also carry the BGA log keys (player_id + player_name, for colour
     * formatting) alongside the board row — harmless to the front end, which reads
     * only the row's id + resource fields (see the "wheelMoved" notification and
     * the Trade action's public discard notification).
     *
     * @param int $playerId the acting player
     */
    private function notifyArtisanSpent(int $playerId): void
    {
        // The fresh board row (id + resource fields) redraws the player board;
        // the log keys (player_id + player_name) name the player in the message.
        $row = $this->game->playerResourceRow($playerId);
        $row['player_id'] = $playerId;
        $row['player_name'] = $this->game->getPlayerNameById($playerId);

        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('${player_name} spends an Artisan for an extra Race step'),
            $row
        );
    }

    /**
     * The "raceChanged" notification: the fresh button gates (the same race fields
     * getArgs sends — power / stepsRemaining / artisans, plus the acting player's
     * id and the Forfeit / End-Action gate), so the front end re-renders the Race
     * sub-state's status-bar buttons after an in-state sub-action (BGA does not
     * re-run onEnteringState without a state transition). Mirrors the Trade
     * action's "tradeChanged".
     *
     * @param int $playerId the acting player
     */
    private function notifyRaceChanged(int $playerId): void
    {
        $this->bga->notify->all(
            'raceChanged',
            clienttranslate('The Race action was updated'),
            [
                'playerId'       => $playerId,
                'power'          => $this->game->actionPowerOrNull($playerId, self::ACTION_ID),
                'stepsRemaining' => $this->raceStepsRemaining($playerId),
                // The available Artisans gate the "Spend Artisan (+1 step)" button
                // (re-sent after an Artisan-spend so the button re-gates; after an
                // advance it is unchanged).
                'artisans'       => $this->game->getArtisans($playerId),
                'subactionTaken' => $this->game->hasActionSubActionTaken(),
            ]
        );
    }
}
