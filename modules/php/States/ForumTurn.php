<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\GameState;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ForumArea;
use Bga\Games\NovaRoma\Game;

/**
 * A player's turn in the Forum Phase (each player has 3 per round).
 *
 * On a turn the active player (rulebook p.7):
 *   - places ONE Patrician on an unoccupied Forum cell; that Patrician unlocks
 *     the two actions at the end of its column (the action in slot `col`, the
 *     top row) and its row (the action in slot `4 + row`, the right column);
 *   - performs or forfeits each of those two actions (any order; each fully
 *     resolved before the next; partial / forfeit allowed);
 *   - may claim one Achievement (before or after the Patrician);
 * then ends the turn.
 *
 * Turn progress is kept in the "current_turn" global (via Game helpers) so it
 * survives the trip through the action sub-states — BGA state args do not persist
 * across a transition. Each action is its own sub-state (TradeAction, ...);
 * performing one transitions to it (the active action is tracked in the turn so
 * the sub-state knows which of the two to resolve) and the sub-state returns here
 * once the action is finished or forfeited. The (stubbed) Achievement claim is
 * handled inline in this state.
 *
 * This is the orchestration skeleton: the eight action sub-states present the
 * action's sub-choices, with two mutually-exclusive completions (rulebook p.7 —
 * forfeit OR take sub-actions, not both): the forfeit (gain 1 Coin, complete the
 * action) is available while no non-forfeit sub-action has been taken, and the
 * finish / End Action only once one has. In the skeleton (no other sub-choices)
 * only the forfeit is ever available; the real action logic (and the power
 * calculation) is a later step.
 */
class ForumTurn extends GameState
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 25,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * The turn state for the front end: the active player, the placed Patrician
     * (if any) and the two actions it unlocked with their status, whether an
     * Achievement has been claimed, and the unoccupied Forum cells.
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $turn = $this->game->getCurrentTurn();
        $round = $this->game->getRound();

        // The active player is the one whose turn this is (stored in current_turn
        // when the turn started). 0 if the turn is uninitialised.
        $playerId = (int) ($turn['player_id'] ?? 0);

        // Unoccupied Forum cells (the 4x4 inner grid minus the occupied ones).
        // Each carries its board coordinates (from ForumArea) so the front end
        // can render the cell verbatim, exactly as EmperorPhase does for the
        // Emperor positions — the backend is the single source of truth for
        // geometry.
        $unoccupied = [];
        $side = ForumArea::EMPEROR_GRID_SIDE;
        for ($col = 0; $col < $side; $col++) {
            for ($row = 0; $row < $side; $row++) {
                if (!$this->game->isCellOccupied($round, $col, $row)) {
                    $cell = ForumArea::emperorGridPosition($col, $row);
                    $unoccupied[] = [
                        'col'  => $col,
                        'row'  => $row,
                        'left' => $cell['x'],
                        'top'  => $cell['y'],
                    ];
                }
            }
        }

        return [
            'playerId'           => $playerId,
            // The placed Patrician's cell (col/row only) gates the turn UI: the
            // clickable grid and the action controls appear only once it is placed.
            // The marker itself is NOT drawn here — it is a persistent Forum layer
            // (gamedatas.forumPlacements, rendered in setup() and added live via the
            // "patricianPlaced" notification), so it survives the turn ending and
            // is visible on every subsequent turn until the Cleanup phase.
            'patricianCol'       => $turn['patrician_col'] ?? null,
            'patricianRow'       => $turn['patrician_row'] ?? null,
            'colActionId'        => $turn['col_action_id_str'] ?? null,
            'colActionStatus'    => $turn['col_action_status'] ?? null,
            // The power of each unlocked action (rulebook p.7), so the front end
            // can label its buttons "Trade (2)". Null before the Patrician is
            // placed (the action ids are null then); see actionPowerOrNull.
            'colActionPower'     => $this->game->actionPowerOrNull($playerId, $turn['col_action_id_str'] ?? null),
            'rowActionId'        => $turn['row_action_id_str'] ?? null,
            'rowActionStatus'    => $turn['row_action_status'] ?? null,
            'rowActionPower'     => $this->game->actionPowerOrNull($playerId, $turn['row_action_id_str'] ?? null),
            'achievementClaimed' => (bool) ($turn['achievement_claimed'] ?? 0),
            'unoccupiedCells'    => $unoccupied,
        ];
    }

    /**
     * Forum turn entry: start a fresh turn for the active player on the first
     * entry (when no turn is in progress); leave an in-progress turn untouched
     * (this runs again each time an action sub-state returns here).
     *
     * @param int $activePlayerId the active player (the one whose turn this is)
     * @return void
     */
    public function onEnteringState(int $activePlayerId)
    {
        $turn = $this->game->getCurrentTurn();
        if (!empty($turn)) {
            // A turn is already in progress (we returned from an action
            // sub-state); leave it as-is.
            return;
        }
        // First entry: start a fresh turn for the active player.
        $this->game->setCurrentTurn($this->newTurn($activePlayerId));
    }

    /**
     * Place the player's Patrician on an unoccupied Forum cell (col, row). This
     * unlocks the two actions at the end of that column and row (any order, each
     * fully resolved before the next).
     *
     * @param int $col            Forum grid column 0-3
     * @param int $row            Forum grid row 0-3
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Patrician was already placed
     */
    #[PossibleAction]
    public function actPlacePatrician(int $col, int $row, int $activePlayerId): void
    {
        $turn = $this->game->getCurrentTurn();
        if ($turn['patrician_col'] !== null) {
            throw new UserException('You have already placed your Patrician this turn');
        }

        // Record the placement (validates range + occupancy) and compute the two
        // actions it unlocks: the column action (slot `col`, top row) and the row
        // action (slot `4 + row`, right column). The mapping is owned by Game
        // (actionsForPatrician) so this is the single source of truth.
        $this->game->placePatrician($activePlayerId, $col, $row);
        $actions = $this->game->actionsForPatrician($col, $row);
        $colActionId = $actions['colActionId'];
        $rowActionId = $actions['rowActionId'];

        $turn['patrician_col'] = $col;
        $turn['patrician_row'] = $row;
        $turn['col_action_id_str'] = $colActionId;
        $turn['col_action_status'] = Game::TURN_ACTION_PENDING;
        $turn['row_action_id_str'] = $rowActionId;
        $turn['row_action_status'] = Game::TURN_ACTION_PENDING;
        $this->game->setCurrentTurn($turn);

        // Notify so the front end can render the placed Patrician (coloured) and
        // the two action buttons the placement unlocked, without a state change
        // (placePatrician stays in ForumTurn). The payload carries the full turn
        // view (see turnNotificationData).
        $this->bga->notify->all(
            'patricianPlaced',
            clienttranslate('${player_name} places a Patrician'),
            $this->turnNotificationData($activePlayerId)
        );
    }

    /**
     * Perform one of the two actions the Patrician unlocked: mark it the active
     * action (not yet resolved — the sub-state resolves it) and transition to the
     * action's sub-state. The sub-state then offers two mutually-exclusive
     * completions (rulebook p.7 — forfeit OR take sub-actions, not both): the
     * forfeit (gain 1 Coin, complete the action) while no non-forfeit sub-action
     * has been taken, and the finish / End Action once one has; either returns
     * here with the action resolved. (The power calculation is a later step; the
     * skeleton ignores it.)
     *
     * @param string $actionId       the action id, e.g. "action-trade"
     * @param int    $activePlayerId the acting player
     * @return class-string<GameState> the action sub-state
     * @throws UserException if the action is not one of the two unlocked or is
     *   already resolved
     */
    #[PossibleAction]
    public function actPerformAction(string $actionId, int $activePlayerId)
    {
        $status = $this->pendingActionStatus($actionId);
        // A null status means the action is not one of the two unlocked this turn.
        if ($status === null) {
            throw new UserException('That action is not available this turn');
        }
        if ($status !== Game::TURN_ACTION_PENDING) {
            throw new UserException('That action has already been resolved');
        }

        // Mark this the active action (the sub-state resolves it — finishing or
        // forfeiting it — and clears the flag on completion). The marking moves
        // into the sub-state's completion (actFinish / actForfeit).
        $this->game->setActiveAction($actionId);

        return $this->actionStateFor($actionId);
    }

    /**
     * Claim one Achievement (rulebook p.14, once per turn, before or after the
     * Patrician). Skeleton stub: records the claim; the real Mosaic logic is a
     * later step.
     *
     * @param string $mosaicCell     the claimed mosaic cell (unused by the skeleton)
     * @param int    $activePlayerId the acting player
     * @return void
     * @throws UserException if an Achievement was already claimed this turn
     */
    #[PossibleAction]
    public function actClaimAchievement(string $mosaicCell, int $activePlayerId): void
    {
        $turn = $this->game->getCurrentTurn();
        if (!empty($turn['achievement_claimed'])) {
            throw new UserException('You have already claimed an Achievement this turn');
        }
        $this->game->claimAchievement($activePlayerId, $mosaicCell);

        // Claiming an Achievement stays in ForumTurn, so notify so the front end
        // can update the turn bar (the Claim control becomes disabled).
        $this->bga->notify->all(
            'achievementClaimed',
            clienttranslate('${player_name} claims an Achievement'),
            $this->turnNotificationData($activePlayerId)
        );
    }

    /**
     * End the turn: legal only after the Patrician is placed and both actions
     * are resolved (performed or forfeited). Then hand off to the turn-end router
     * (NextPlayer).
     *
     * @param int $activePlayerId the acting player
     * @return class-string<GameState> the next state (NextPlayer)
     * @throws UserException if the turn is not complete
     */
    #[PossibleAction]
    public function actEndTurn(int $activePlayerId)
    {
        $turn = $this->game->getCurrentTurn();
        if ($turn['patrician_col'] === null) {
            throw new UserException('You must place your Patrician before ending your turn');
        }
        $resolved = static fn (?int $status): bool =>
            $status === Game::TURN_ACTION_PERFORMED || $status === Game::TURN_ACTION_FORFEITED;
        if (!$resolved($turn['col_action_status'] ?? null)) {
            throw new UserException('You must resolve the column action (perform or forfeit) before ending your turn');
        }
        if (!$resolved($turn['row_action_status'] ?? null)) {
            throw new UserException('You must resolve the row action (perform or forfeit) before ending your turn');
        }

        // The turn is complete; clear it and hand off to the turn-end router.
        $this->game->clearCurrentTurn();
        return NextPlayer::class;
    }

    /**
     * Zombie mode: a (quit) active player still must place a Patrician and
     * resolve the turn. Place a random unoccupied Patrician, forfeit both
     * actions (the simplest legal completion), and end the turn. Forfeiting is
     * done directly through the Game helper (the turn-level actForfeitAction no
     * longer exists — the forfeit lives in the action sub-states).
     *
     * @param int $playerId the (quit) player
     * @return class-string<GameState> the next state
     */
    function zombie(int $playerId)
    {
        $turn = $this->game->getCurrentTurn();
        // Ensure a turn exists for this player (in case we enter mid-turn).
        if (empty($turn) || ($turn['player_id'] ?? 0) !== $playerId) {
            $this->game->setCurrentTurn($this->newTurn($playerId));
            $turn = $this->game->getCurrentTurn();
        }

        // Place a Patrician on a random unoccupied cell if not already placed.
        if ($turn['patrician_col'] === null) {
            $cells = $this->unoccupiedCells();
            if ($cells !== []) {
                [$col, $row] = $cells[array_rand($cells)];
                $this->actPlacePatrician($col, $row, $playerId);
            }
        }

        // Forfeit both actions if still pending (the active action, if the player
        // quit mid-sub-state, is still PENDING and is forfeited here too), then
        // end the turn.
        $turn = $this->game->getCurrentTurn();
        if (($turn['col_action_status'] ?? null) === Game::TURN_ACTION_PENDING) {
            $this->game->forfeitAction($playerId, (string) $turn['col_action_id_str']);
        }
        if (($turn['row_action_status'] ?? null) === Game::TURN_ACTION_PENDING) {
            $this->game->forfeitAction($playerId, (string) $turn['row_action_id_str']);
        }

        return $this->actEndTurn($playerId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * A fresh (unstarted) turn record for a player.
     *
     * @return array<string, mixed>
     */
    private function newTurn(int $playerId): array
    {
        return [
            'player_id'           => $playerId,
            'patrician_col'       => null,
            'patrician_row'       => null,
            'col_action_id_str'   => null,
            'col_action_status'   => null,
            'row_action_id_str'   => null,
            'row_action_status'   => null,
            'active_action_id_str' => null,
            // Whether a non-forfeit sub-action has been taken in the active action
            // (0/1). Drives the Forfeit / End-Action gating in the action
            // sub-states (ActionStateBase): Forfeit is available only before the
            // first sub-action; End Action only after. Reset to 0 whenever an
            // action begins (Game::setActiveAction) and per turn here.
            'action_subaction_taken' => 0,
            'achievement_claimed' => 0,
            // Whether the Trade action's power coins have been gained this turn
            // (0/1). The two actions a Patrician unlocks are always different,
            // so Trade can run at most once per turn and the flag is per-turn;
            // TradeAction reads/writes it (actGainCoins, "gained" gate).
            'trade_coins_gained'  => 0,
            // Whether the Recruit action's Follower draw has happened this turn
            // (0/1). The draw is a single step of `power` cards (rulebook p.9
            // step 1), so it is single-use: RecruitAction reads/writes it
            // (actDrawFollowers, the "drawn" gate). The two actions a Patrician
            // unlocks are always different, so Recruit runs at most once per turn
            // and the flag is per-turn.
            'recruit_drawn'       => 0,
            // Whether the Recruit action's Follower play has happened this turn
            // (0/1). "You may play exactly 1 Follower Card" (rulebook p.9 step 2),
            // so the play is single-use: RecruitAction reads/writes it
            // (actPlayFollower, the "played" gate). Like the draw flag, the two
            // actions a Patrician unlocks are always different, so Recruit runs at
            // most once per turn and the flag is per-turn.
            'recruit_played'      => 0,
            // The steps already advanced this turn's Race action (0..power +
            // bonus). The steps remaining are `power + race_steps_bonus -
            // race_steps_advanced`; RaceAction read/write it (actAdvanceWheel
            // spends one step). Reset per turn so a fresh turn re-opens the
            // Race's steps.
            'race_steps_advanced' => 0,
            // The extra steps bought this turn's Race action by spending
            // available Artisans (0..available Artisans): one Artisan per extra
            // step (rulebook p.12 step 2). Added to the power in
            // raceStepsRemaining; RaceAction read/write it (actSpendArtisanForStep
            // adds one). Reset per turn so a fresh turn re-opens the bonus.
            'race_steps_bonus' => 0,
            // Whether a golden-wheel reward (rulebook p.12: a wheel landed on step
            // 4 or step 6) is still pending this turn's Race action (0/1). Set by
            // RaceAction::actAdvanceWheel when a wheel lands on a reward position;
            // cleared when the player claims the reward (actClaimRaceReward
            // Achievement / actClaimRaceRewardInfluence). While set, further
            // advances / Artisan-spends / End Action are blocked (requireNoPending
            // Reward). Reset per turn so a fresh turn starts with no pending reward.
            'race_reward_pending' => 0,
            // Whether the Upgrade action's power Influence has been gained this
            // turn (0/1). The gain is a single step of `power` Influence (rulebook
            // p.8 step 1), so it is single-use: UpgradeAction reads/writes it
            // (actGainInfluence, the "influenceGained" gate). The two actions a
            // Patrician unlocks are always different, so Upgrade runs at most once
            // per turn and the flag is per-turn (like trade_coins_gained).
            'upgrade_influence_gained' => 0,
            // Whether the Upgrade action's Estate Tile has been taken this turn
            // (0/1). "You may take 1 Estate Tile from the offer" (rulebook p.8
            // step 3), so the take is single-use: UpgradeAction reads/writes it
            // (actTakeEstateTile, the "tileTaken" gate). Like the influence gain,
            // the two actions a Patrician unlocks are always different, so Upgrade
            // runs at most once per turn and the flag is per-turn. The per-turn
            // Basic offer refill (NextPlayer) and the Cleanup-Phase Special refill
            // are driven by the offer's gapped state, not this flag.
            'upgrade_tile_taken' => 0,
            // The Produce powers already spent this turn (0..power). The Produce
            // action (rulebook p.13) lets the player perform one sub-action per
            // power (hire 1 Artisan for 1 Wheat, OR place 1 Artisan in the
            // Production Area), in any order — so the powers form a BUDGET shared
            // by the hire and (later) place sub-actions. Each sub-action spends
            // one power (ProduceAction::actHireArtisan / markPowerUsed), and the
            // powers remaining are `power - produce_power_used`
            // (ProduceAction::producePowerRemaining). Reset per turn so a fresh
            // turn re-opens the budget.
            'produce_power_used' => 0,
            // The tile reward of a just-placed Artisan (this turn's Produce
            // action) that is a CHOICE — an action-like tile (build/recruit/
            // hippodrome/sail), a goods-of-choice tile, or a conversion — pending
            // the player's resolution (a later step, rulebook p.13). A placement
            // on such a tile flags it PENDING (ProduceAction::markPendingReward);
            // the front end's "resolve reward" control reads it (ProduceAction::
            // pendingReward, surfaced via getArgs / the "produceChanged"
            // notification). A resource reward (a Good / Coin / Influence — the
            // production and 4-Coin income tiles) is applied immediately and an
            // animal tile collects nothing (its score is end-game), so neither is
            // pending (the flag is null then). Reset per turn so a fresh turn
            // starts with no pending reward.
            'produce_pending_reward' => null,
        ];
    }

    /**
     * The in-progress turn, shaped for the front end as a notification payload —
     * the placed Patrician with board coordinates (now for the PERSISTENT Forum
     * layer, see below), the two unlocked actions and their statuses, and whether
     * an Achievement was claimed, plus the acting player's name.
     *
     * The in-state actions (place / claim) stay in ForumTurn, so they
     * notify the front end with this payload to re-render the turn without a
     * state transition (BGA does not re-run onEnteringState on a no-op action).
     *
     * The `patrician` here (with board coordinates) is what the "patricianPlaced"
     * notification adds to the persistent Forum layer (gamedatas.forumPlacements is
     * only loaded at setup, so a live placement must carry its own coordinates):
     * placing a Patrician stays in ForumTurn, and the marker is a board element
     * that must persist for the whole round, not a per-turn element.
     *
     * @param int $playerId the acting player (whose name is attached)
     * @return array<string, mixed>
     */
    private function turnNotificationData(int $playerId): array
    {
        $turn = $this->game->getCurrentTurn();

        // The placed Patrician's cell with board coordinates (null before it is
        // placed). The "patricianPlaced" notification uses this to add the marker
        // to the persistent Forum layer (gamedatas.forumPlacements is only loaded
        // at setup, so a live placement must carry its own coordinates).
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
            'player_id'          => $playerId,
            'player_name'        => $this->game->getPlayerNameById($playerId),
            'patrician'          => $patrician,
            'colActionId'        => $turn['col_action_id_str'] ?? null,
            'colActionStatus'    => $turn['col_action_status'] ?? null,
            // The power of each unlocked action (rulebook p.7), so the patrician
            // re-render labels the buttons "Trade (2)". Null before placement.
            'colActionPower'     => $this->game->actionPowerOrNull($playerId, $turn['col_action_id_str'] ?? null),
            'rowActionId'        => $turn['row_action_id_str'] ?? null,
            'rowActionStatus'    => $turn['row_action_status'] ?? null,
            'rowActionPower'     => $this->game->actionPowerOrNull($playerId, $turn['row_action_id_str'] ?? null),
            'achievementClaimed' => (bool) ($turn['achievement_claimed'] ?? 0),
        ];
    }

    /**
     * The status of the action $actionId in the current turn, if it is one of the
     * two the Patrician unlocked (column or row); null otherwise.
     *
     * @param string $actionId the action id, e.g. "action-trade"
     * @return int|null one of the TURN_ACTION_* statuses, or null if not unlocked
     */
    private function pendingActionStatus(string $actionId): ?int
    {
        $turn = $this->game->getCurrentTurn();
        if (($turn['col_action_id_str'] ?? null) === $actionId) {
            return $turn['col_action_status'] ?? null;
        }
        if (($turn['row_action_id_str'] ?? null) === $actionId) {
            return $turn['row_action_status'] ?? null;
        }
        return null;
    }

    /**
     * The unoccupied Forum cells (the 4x4 inner grid minus the occupied ones).
     *
     * @return array<int, array{col: int, row: int}>
     */
    private function unoccupiedCells(): array
    {
        $round = $this->game->getRound();
        $cells = [];
        $side = ForumArea::EMPEROR_GRID_SIDE;
        for ($col = 0; $col < $side; $col++) {
            for ($row = 0; $row < $side; $row++) {
                if (!$this->game->isCellOccupied($round, $col, $row)) {
                    $cells[] = [$col, $row];
                }
            }
        }
        return $cells;
    }

    /**
     * Map an action id (e.g. "action-trade") to its sub-state class. The eight
     * actions are stubs (ActionStateBase) in this skeleton.
     *
     * @param string $actionId the action id
     * @return class-string<GameState>
     * @throws UserException if the action id is unknown
     */
    private function actionStateFor(string $actionId): string
    {
        $map = [
            'action-recruit'  => RecruitAction::class,
            'action-build'    => BuildAction::class,
            'action-produce'  => ProduceAction::class,
            'action-sail'     => SailAction::class,
            'action-race'     => RaceAction::class,
            'action-petition' => PetitionAction::class,
            'action-trade'    => TradeAction::class,
            'action-upgrade'  => UpgradeAction::class,
        ];
        $state = $map[$actionId] ?? null;
        if ($state === null) {
            throw new UserException("Unknown action: $actionId");
        }
        return $state;
    }
}
