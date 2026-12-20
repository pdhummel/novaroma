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
 *     artisans / subactionTaken, plus the Horse gate: the player's Horse count and
 *     the per-track Horse cost of the NEXT step, so the advance buttons re-gate on
 *     affordability) like the Trade action's "tradeChanged".
 *
 * The line-crossing Horse cost is implemented (p.12): some step advancements cost
 * Horse resources — step 3->4 and 5->6 cost 1 Horse, step 7->8 costs 2 Horses (the
 * cost is the position being left, via Hippodrome::stepHorseCost, the single source
 * of truth). A player cannot take a step they cannot afford (the advance is
 * rejected, the wheel does not move and no step is spent); a step taken deducts
 * its Horses from the player's board (the "resourcesChanged" notification redraws
 * it). A wheel at the finish stays put here (the step is still consumed).
 *
 * The golden-wheel reward is implemented (p.12): when a wheel LANDS on step 4 or
 * step 6 (0-based positions 3 or 5 — Hippodrome::isRewardPosition, the same
 * "line crossings" whose entry costs a Horse), the player must claim a reward
 * BEFORE continuing: either one of their UNCLAIMED Achievement tokens
 * (actClaimRaceRewardAchievement — the unclaimed count drops by 1 and the player's
 * held Achievement tokens rise by 1) or +1 Influence (actClaimRaceRewardInfluence —
 * +1 Influence, with the over-8-to-coins rule, so a player at 8 Influence gains a
 * Coin instead). The pending reward is a per-turn flag (`race_reward_pending`, reset
 * per turn) that blocks a further advance / Artisan-spend / End Action until it is
 * resolved; the front end shows the two choice buttons (and hides the advance /
 * completion buttons) while it is set, re-rendering via the "raceChanged"
 * notification. The "Take Achievement Token" button is gated on the player still
 * holding unclaimed tokens (the "Gain +1 Influence" button is always available).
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
     * It also carries the Horse gate (rulebook p.12): `horses` — the player's
     * Horse count — and `stepHorseCost` — the per-track cost of the NEXT step
     * (read from the current wheel positions, via Hippodrome::stepHorseCost). A
     * step that costs Horses (step 3->4 / 5->6 cost 1, step 7->8 costs 2) cannot
     * be taken without the required Horses, so the front end enables a track's
     * advance button only while `horses >= stepHorseCost[track]`.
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
        // The Horse gate (rulebook p.12): a step that costs Horses (step 3->4 /
        // 5->6 / 7->8) cannot be taken without the required Horses. `horses` is the
        // player's Horse count; `stepHorseCost` is the per-track cost of the NEXT
        // step (read from the current wheel positions via Hippodrome::stepHorseCost,
        // the single source of truth), so the front end enables a track's advance
        // button only while `horses >= stepHorseCost[track]`.
        $args['horses'] = $this->game->getGood($playerId, 'horse');
        $args['stepHorseCost'] = $this->stepHorseCosts($playerId);
        // The golden-wheel reward (rulebook p.12): whether a wheel just landed on
        // a reward position (step 4 / step 6) and the reward is still unresolved —
        // the front end shows the two choice buttons (and hides the advance /
        // completion buttons) while this is true. `unclaimed` is the player's
        // unclaimed-Achievement count (the "Take Achievement Token" button is shown
        // only while > 0; the "Gain +1 Influence" button is always available).
        $args['rewardPending'] = $this->isRewardPending();
        $args['unclaimed'] = $this->unclaimedCount($playerId);
        return $args;
    }

    /**
     * Advance the given track's wheel one step (rulebook p.12): spend one of the
     * action's steps, move the track's wheel one position toward the finish (stack
     * on occupied), and re-render. Stays in the sub-state while steps remain (the
     * advance buttons re-check via "raceChanged"); when the last step is spent the
     * advance buttons vanish and End Action is the only completion.
     *
     * The step's Horse cost (rulebook p.12 — step 3->4 / 5->6 cost 1 Horse, step
     * 7->8 costs 2 Horses; the cost is the position being left, via
     * Hippodrome::stepHorseCost) is paid from the player's Horse resource: a step
     * the player cannot afford is rejected (the wheel does not move and no step is
     * spent); a step taken deducts its Horses, reflected on the player's board by
     * the "resourcesChanged" notification.
     *
     * @param string $track the track to advance (red / blue / white)
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Race action is not the active one, the track is
     *   unknown, no steps remain (all power already spent), or the step's Horse
     *   cost cannot be met (the player holds too few Horses)
     */
    #[PossibleAction]
    public function actAdvanceWheel(string $track, int $activePlayerId): void
    {
        $this->requireRaceActive();
        // A pending golden-wheel reward (a wheel just landed on step 4 / step 6)
        // must be claimed before advancing again — see requireNoPendingReward.
        $this->requireNoPendingReward();
        if (!isset(Hippodrome::TRACK_Y[$track])) {
            throw new UserException('Unknown race track');
        }

        $remaining = $this->raceStepsRemaining($activePlayerId);
        if ($remaining <= 0) {
            throw new UserException('You have no Race steps remaining');
        }

        // The Horse cost of this step (rulebook p.12): the cost of advancing the
        // track's wheel one position from its CURRENT position (the position being
        // left, read before the move). The rest of the steps cost nothing.
        $cost = $this->stepHorseCosts($activePlayerId)[$track];
        $horses = $this->game->getGood($activePlayerId, 'horse');

        // A player cannot take a step they cannot afford: if the step costs Horses
        // and the player holds fewer than the cost, the advance is rejected before
        // anything changes (the wheel does not move and no step is spent).
        if ($cost > 0 && $horses < $cost) {
            throw new UserException(sprintf(
                'You cannot advance the %s track: that step costs %d %s but you have only %d',
                $track,
                $cost,
                $cost === 1 ? 'horse' : 'horses',
                $horses
            ));
        }

        // Move the wheel one position (the geometry + stacking come from
        // Hippodrome; Game persists the changed rows).
        $this->game->advanceWheel($activePlayerId, $track);

        // Deduct the Horses the step cost (the rest cost nothing). The deduction is
        // reflected on the player's board by the "resourcesChanged" notification
        // below (the board is drawn once in setup() and kept in sync live here).
        if ($cost > 0) {
            $this->game->addGood($activePlayerId, 'horse', -$cost);
        }

        // One step consumed — regardless of whether the wheel actually moved (a
        // wheel at the finish stays put, the step is still spent). The flag lives
        // in the current turn, so it survives a mid-action page refresh.
        $this->markStepAdvanced();

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        // The golden-wheel reward (rulebook p.12): if the wheel just landed on a
        // reward position (step 4 or step 6, 0-based 3 or 5 — Hippodrome::
        // isRewardPosition, the single source of truth), the player must claim a
        // reward before continuing. The fresh position is read AFTER the move (the
        // advance persisted it); a wheel at the finish (clamped) or on any other
        // position awards nothing, so the flag stays clear and the advance / End
        // Action buttons remain available.
        $newPos = $this->wheelPosition($activePlayerId, $track);
        if ($newPos !== null && Hippodrome::isRewardPosition($newPos)) {
            $this->markRewardPending();
        }

        // In-state notifications (BGA does not re-run onEnteringState without a
        // state transition): "wheelMoved" redraws the board (the moved wheel);
        // "raceChanged" re-renders the status-bar buttons + title (the spent step
        // shrinks the remaining count; at 0 the advance buttons vanish; the
        // per-track Horse cost is re-read from the moved wheel, so the next
        // advance's affordability re-gates; and — if the move landed on a reward
        // position — the rewardPending flag opens the two reward-choice buttons);
        // and "resourcesChanged" — only when Horses were spent — redraws the player
        // board (the reduced Horse count).
        $this->notifyWheelMoved($activePlayerId, $track, $remaining - 1);
        if ($cost > 0) {
            $this->notifyHorsesSpent($activePlayerId, $cost);
        }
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
        // A pending golden-wheel reward must be claimed before any further
        // sub-action — see requireNoPendingReward.
        $this->requireNoPendingReward();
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

    /**
     * Claim the golden-wheel reward as an Achievement token (rulebook p.12 — the
     * reward when a wheel lands on step 4 or step 6): take one of the player's
     * UNCLAIMED Achievement tokens. The held count (player_achievements) rises by
     * 1 (drawn on the player board), so the unclaimed count (the total 7 minus the
     * held, Hippodrome::unclaimedAchievements) drops by 1 (drawn in the Hippodrome).
     *
     * Only available while a golden-wheel reward is pending (a wheel just landed on
     * a reward position — actAdvanceWheel sets the flag) AND the player still holds
     * unclaimed tokens; once all 7 are held (unclaimed 0) only the Influence reward
     * (actClaimRaceRewardInfluence) remains. Resolving it clears the pending-reward
     * flag (so a further advance / Artisan-spend / End Action re-opens) and marks a
     * sub-action taken (the Forfeit / End-Action gate, like an advance). Stays in
     * the sub-state; emits "resourcesChanged" (the player board: the held token +1),
     * "unclaimedAchievementsChanged" (the Hippodrome stacks: the unclaimed count -1)
     * and "raceChanged" (the fresh button gates: rewardPending cleared, so the
     * advance / End Action buttons re-open).
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Race action is not active, if no reward is
     *   pending, or if the player holds no unclaimed Achievement tokens
     */
    #[PossibleAction]
    public function actClaimRaceRewardAchievement(int $activePlayerId): void
    {
        $this->requireRaceActive();
        // The reward must be pending (a wheel just landed on a reward position);
        // otherwise there is nothing to claim.
        if (!$this->isRewardPending()) {
            throw new UserException('No golden-wheel reward to claim');
        }
        // The reward is an UNCLAIMED Achievement token: the player must still hold
        // unclaimed tokens (the total 7 minus the held — Hippodrome::
        // unclaimedAchievements, the single source of truth). When 0, only the
        // Influence reward remains.
        if ($this->unclaimedCount($activePlayerId) < 1) {
            throw new UserException('You have no unclaimed Achievement tokens to claim');
        }

        // Take one unclaimed token: the held count rises by 1 (drawn on the player
        // board), so the unclaimed count (7 - held) drops by 1 (drawn in the
        // Hippodrome). Coins are not capped; a count is only floored at 0.
        $this->game->addAchievements($activePlayerId, 1);

        // The reward is resolved: clear the pending flag (re-opens advances /
        // Artisan-spends / End Action) and mark a sub-action taken (the Forfeit /
        // End-Action gate — like an advance, this is a non-forfeit sub-action).
        $this->clearRewardPending();
        $this->game->markActionSubActionPerformed();

        // In-state notifications (BGA does not re-run onEnteringState without a
        // state transition): "resourcesChanged" redraws the player board (the held
        // Achievement token +1); "unclaimedAchievementsChanged" redraws the
        // Hippodrome unclaimed stacks (the unclaimed count -1); "raceChanged"
        // re-renders the status-bar buttons + title (the rewardPending flag is now
        // cleared, so the advance / End Action buttons re-open and the "Take
        // Achievement Token" button re-gates on the new unclaimed count).
        $this->notifyResourcesChanged($activePlayerId, '${player_name} claims an Achievement token (golden-wheel reward)');
        $this->notifyUnclaimedAchievementsChanged($activePlayerId);
        $this->notifyRaceChanged($activePlayerId);
    }

    /**
     * Claim the golden-wheel reward as +1 Influence (rulebook p.12 — the other
     * half of the reward when a wheel lands on step 4 or step 6): raise the
     * player's Influence by 1. If that would push Influence over the cap of 8, the
     * overflow becomes a Coin each (PlayerBoard::splitInfluence, applied by
     * Game::addInfluence — so a player at 8 Influence gains a Coin instead). Always
     * available (unlike the Achievement-token choice, which needs an unclaimed
     * token); drawn on the player board.
     *
     * Only available while a golden-wheel reward is pending (a wheel just landed on
     * a reward position — actAdvanceWheel sets the flag). Resolving it clears the
     * pending-reward flag (so a further advance / Artisan-spend / End Action
     * re-opens) and marks a sub-action taken (the Forfeit / End-Action gate, like
     * an advance). Stays in the sub-state; emits "resourcesChanged" (the player
     * board: the +1 Influence, or the Coin on overflow) and "raceChanged" (the
     * fresh button gates: rewardPending cleared, so the advance / End Action buttons
     * re-open).
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Race action is not active, or if no reward is
     *   pending
     */
    #[PossibleAction]
    public function actClaimRaceRewardInfluence(int $activePlayerId): void
    {
        $this->requireRaceActive();
        // The reward must be pending (a wheel just landed on a reward position);
        // otherwise there is nothing to claim.
        if (!$this->isRewardPending()) {
            throw new UserException('No golden-wheel reward to claim');
        }

        // +1 Influence; the over-8-to-coins rule (PlayerBoard::splitInfluence, via
        // Game::addInfluence) turns any point over 8 into a Coin — so a player at 8
        // Influence gains a Coin instead of a 9th Influence point.
        $this->game->addInfluence($activePlayerId, 1);

        // The reward is resolved: clear the pending flag (re-opens advances /
        // Artisan-spends / End Action) and mark a sub-action taken (the Forfeit /
        // End-Action gate — like an advance, this is a non-forfeit sub-action).
        $this->clearRewardPending();
        $this->game->markActionSubActionPerformed();

        // In-state notifications (BGA does not re-run onEnteringState without a
        // state transition): "resourcesChanged" redraws the player board (the +1
        // Influence, or the Coin on overflow); "raceChanged" re-renders the
        // status-bar buttons + title (the rewardPending flag is now cleared, so the
        // advance / End Action buttons re-open).
        $this->notifyResourcesChanged($activePlayerId, '${player_name} gains +1 Influence (golden-wheel reward)');
        $this->notifyRaceChanged($activePlayerId);
    }

    /**
     * Finish the Race action (End Action): only when no golden-wheel reward is
     * still pending — the player must claim a reward that a wheel just landed on
     * (step 4 / step 6) before ending the action. Otherwise behaves like the base
     * (require a sub-action taken, mark the action performed, clear the active
     * action, return to the turn). The pending-reward gate is checked first, so a
     * malicious call to End Action cannot skip an unresolved reward.
     *
     * @param int $activePlayerId the acting player
     * @return class-string<GameState> the next state (ForumTurn)
     * @throws UserException if no action is active, if no sub-action has been
     *   taken yet, or if a golden-wheel reward is still pending
     */
    #[PossibleAction]
    public function actFinish(int $activePlayerId)
    {
        $this->requireNoPendingReward();
        return parent::actFinish($activePlayerId);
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
     * Guard: no golden-wheel reward may still be pending. When a wheel lands on a
     * reward position (step 4 / step 6) the player must claim the reward (an
     * unclaimed Achievement token or +1 Influence, see
     * actClaimRaceRewardAchievement / actClaimRaceRewardInfluence) BEFORE any
     * further advance, Artisan-spend or End Action — so each of those sub-actions
     * re-checks this. The pending flag (race_reward_pending, the per-turn flag set
     * by actAdvanceWheel and cleared by a reward claim) is read from the current
     * turn, so the guard survives a mid-action page refresh.
     */
    private function requireNoPendingReward(): void
    {
        if ($this->isRewardPending()) {
            throw new UserException('Claim the golden-wheel reward before continuing');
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
     * The Horse cost of the NEXT step on each track (rulebook p.12 — step 3->4 /
     * 5->6 cost 1 Horse, step 7->8 costs 2 Horses; the cost is the position being
     * left, via Hippodrome::stepHorseCost, the single source of truth). Read from
     * the current wheel state (getWheelsState): for each of the player's three
     * wheels (one per track) the cost is the function of its current position. A
     * track the player has no wheel on (should not happen — every player has a
     * wheel on every track) costs 0. Used to gate the three advance buttons
     * (getArgs / notifyRaceChanged) and to check / deduct the Horses in
     * actAdvanceWheel.
     *
     * @param int $playerId the acting player
     * @return array{red: int, blue: int, white: int} the per-track next-step cost
     */
    private function stepHorseCosts(int $playerId): array
    {
        $costs = ['red' => 0, 'blue' => 0, 'white' => 0];
        foreach ($this->game->getWheelsState() as $wheel) {
            if ((int) $wheel['player_id'] === $playerId) {
                $track = (string) $wheel['track'];
                if (isset($costs[$track])) {
                    $costs[$track] = Hippodrome::stepHorseCost((int) $wheel['position']);
                }
            }
        }
        return $costs;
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

    // -------------------------------------------------------------------------
    // The golden-wheel reward (rulebook p.12: a wheel lands on step 4 or step 6).
    // -------------------------------------------------------------------------

    /**
     * Whether a golden-wheel reward is still pending this action (a wheel landed on
     * step 4 / step 6 and the player has not yet claimed it). Reads the
     * `race_reward_pending` flag in the current turn (set by actAdvanceWheel,
     * cleared by a reward claim, reset per turn in ForumTurn::newTurn), so it
     * survives a mid-action page refresh.
     */
    private function isRewardPending(): bool
    {
        return !empty($this->game->getCurrentTurn()['race_reward_pending']);
    }

    /**
     * Mark a golden-wheel reward pending in the current turn (the
     * `race_reward_pending` flag, 1). Called by actAdvanceWheel when a wheel lands
     * on a reward position (step 4 / step 6, Hippodrome::isRewardPosition). The flag
     * lives in the current turn (reset per turn), so it survives a mid-action page
     * refresh; cleared by clearRewardPending when the player claims the reward.
     */
    private function markRewardPending(): void
    {
        $turn = $this->game->getCurrentTurn();
        $turn['race_reward_pending'] = 1;
        $this->game->setCurrentTurn($turn);
    }

    /**
     * Clear the pending golden-wheel reward in the current turn (the
     * `race_reward_pending` flag, back to 0). Called by the reward-choice actions
     * (actClaimRaceRewardAchievement / actClaimRaceRewardInfluence) once the
     * reward is claimed, so a further advance / Artisan-spend / End Action re-opens
     * (the requireNoPendingReward guard passes again).
     */
    private function clearRewardPending(): void
    {
        $turn = $this->game->getCurrentTurn();
        $turn['race_reward_pending'] = 0;
        $this->game->setCurrentTurn($turn);
    }

    /**
     * The current position (0-based, 0 = start, 7 = finish) of one player's wheel
     * on a track, read from the fresh wheel state (getWheelsState) — i.e. AFTER a
     * move the advance just persisted. Used by actAdvanceWheel to detect a golden-
     * wheel reward (the wheel's NEW position, see Hippodrome::isRewardPosition).
     *
     * @param int    $playerId the player whose wheel is read
     * @param string $track    the track (red / blue / white)
     * @return int|null the wheel's position, or null if the player has no wheel on
     *   the track (should not happen — every player has a wheel on every track)
     */
    private function wheelPosition(int $playerId, string $track): ?int
    {
        foreach ($this->game->getWheelsState() as $wheel) {
            if ((int) $wheel['player_id'] === $playerId && (string) $wheel['track'] === $track) {
                return (int) $wheel['position'];
            }
        }
        return null;
    }

    /**
     * The number of UNCLAIMED Achievement tokens the player still holds in the
     * Hippodrome (the total 7 minus the held tokens on their board, floored at 0 —
     * Hippodrome::unclaimedAchievements, the single source of truth). Drives the
     * "Take Achievement Token" reward button (shown only while > 0) and the
     * actClaimRaceRewardAchievement guard (the player must hold an unclaimed token
     * to claim one).
     *
     * @param int $playerId the player
     * @return int the unclaimed count, 0..ACHIEVEMENT_TOKENS_TOTAL
     */
    private function unclaimedCount(int $playerId): int
    {
        return Hippodrome::unclaimedAchievements($this->game->getAchievements($playerId));
    }

    /**
     * The "resourcesChanged" notification (mirrors notifyArtisanSpent /
     * notifyHorsesSpent and TradeAction::notifyResourcesChanged): the acting
     * player's fresh board row, so the player board (drawn once in setup()) redraws
     * the changed resource (the +1 held Achievement token, or the +1 Influence / the
     * Coin on overflow) without a page refresh. The log message names the player, so
     * the args also carry the BGA log keys (player_id + player_name, for colour
     * formatting) alongside the board row — harmless to the front end, which reads
     * only the row's id + resource fields.
     *
     * @param int    $playerId the acting player
     * @param string $message  the log message (a clienttranslate string; may carry
     *   the ${player_name} placeholder, which the args supply)
     */
    private function notifyResourcesChanged(int $playerId, string $message): void
    {
        // The fresh board row (id + resource fields) redraws the player board; the
        // log keys (player_id + player_name) name the player in the message.
        $row = $this->game->playerResourceRow($playerId);
        $row['player_id'] = $playerId;
        $row['player_name'] = $this->game->getPlayerNameById($playerId);

        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate($message),
            $row
        );
    }

    /**
     * The "unclaimedAchievementsChanged" notification: the fresh FULL unclaimed-
     * Achievement state (all players, Game::getUnclaimedAchievementsState), so the
     * front end replaces gamedatas.unclaimedAchievements wholesale and redraws the
     * Hippodrome stacks (idempotent setupUnclaimedAchievements) after an
     * Achievement-token reward — the player board is drawn once in setup() and BGA
     * does not re-run it on a state change, and the unclaimed stacks are a separate
     * board layer (gamedatas.unclaimedAchievements) from the player board
     * (gamedatas.players). The log message names the claiming player.
     *
     * @param int $playerId the acting player (for the log message)
     */
    private function notifyUnclaimedAchievementsChanged(int $playerId): void
    {
        // The log message names the claiming player, so the args carry the BGA log
        // keys (player_id + player_name, for colour formatting) in addition to the
        // front-end keys (playerId + unclaimedAchievements, read by
        // notif_unclaimedAchievementsChanged to redraw the Hippodrome stacks).
        $this->bga->notify->all(
            'unclaimedAchievementsChanged',
            clienttranslate('${player_name} claims an unclaimed Achievement token from the Hippodrome'),
            [
                'playerId'              => $playerId,
                'player_id'             => $playerId,
                'player_name'           => $this->game->getPlayerNameById($playerId),
                'unclaimedAchievements' => $this->game->getUnclaimedAchievementsState(),
            ]
        );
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
     * The "resourcesChanged" notification for a Horse-spend (mirrors
     * notifyArtisanSpent): the player's fresh board row, so the player board (drawn
     * once in setup()) redraws the reduced Horse count without a page refresh. The
     * log message names the player, so the args also carry the BGA log keys
     * (player_id + player_name, for colour formatting) alongside the board row —
     * harmless to the front end, which reads only the row's id + resource fields.
     *
     * @param int $playerId the acting player
     * @param int $cost     the Horses spent (1 or 2)
     */
    private function notifyHorsesSpent(int $playerId, int $cost): void
    {
        // The fresh board row (id + resource fields, the reduced Horse count)
        // redraws the player board; the log keys (player_id + player_name) name the
        // player in the message. The amount is pre-formatted (singular / plural) so
        // the log message's ${amount} placeholder needs no client-side plural rule.
        $row = $this->game->playerResourceRow($playerId);
        $row['player_id'] = $playerId;
        $row['player_name'] = $this->game->getPlayerNameById($playerId);
        $amount = $cost === 1 ? '1 horse' : $cost . ' horses';

        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('${player_name} spends ${amount} to advance the wheel'),
            // The log message's ${amount} placeholder (the pre-formatted singular /
            // plural amount) must be in the args; merge it into the board row.
            array_merge($row, ['amount' => $amount])
        );
    }

    /**
     * The "raceChanged" notification: the fresh button gates (the same race fields
     * getArgs sends — power / stepsRemaining / artisans, plus the acting player's
     * id, the Forfeit / End-Action gate, the Horse gate: the player's Horse count
     * and the per-track cost of the NEXT step, and the golden-wheel-reward gate:
     * whether a reward is pending and the player's unclaimed-Achievement count), so
     * the front end re-renders the Race sub-state's status-bar buttons after an
     * in-state sub-action (BGA does not re-run onEnteringState without a state
     * transition). Mirrors the Trade action's "tradeChanged".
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
                // The Horse gate (rulebook p.12): the player's Horse count + the
                // per-track cost of the NEXT step (re-read after the move, so the
                // next advance's affordability re-gates), so the front end enables a
                // track's advance button only while horses >= stepHorseCost[track].
                'horses'         => $this->game->getGood($playerId, 'horse'),
                'stepHorseCost'  => $this->stepHorseCosts($playerId),
                // The golden-wheel-reward gate (rulebook p.12): whether a wheel just
                // landed on a reward position (step 4 / step 6) and the reward is
                // still unresolved — the front end shows the two reward-choice
                // buttons (and hides the advance / completion buttons) while this is
                // true; `unclaimed` is the player's unclaimed-Achievement count (the
                // "Take Achievement Token" button is shown only while > 0).
                'rewardPending'  => $this->isRewardPending(),
                'unclaimed'      => $this->unclaimedCount($playerId),
            ]
        );
    }
}
