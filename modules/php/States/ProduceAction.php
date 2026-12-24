<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\EstateTiles;
use Bga\Games\NovaRoma\Game;
use Bga\Games\NovaRoma\PlayerBoard;

/**
 * Produce Action (Forum Phase) — rulebook p.13.
 *
 * The Produce action lets the player generate rewards with Artisans: for each
 * power the player has, they may perform one sub-action, in any order (rulebook
 * p.13: "You may perform this action once for each power you have. You may
 * perform them in any order"). The two sub-actions (an example with power 2):
 *   - hire an Artisan (actHireArtisan): cost 1 Wheat, take a new Artisan from
 *     the general supply into the Available Artisan Area 1; OR
 *   - place an Artisan (actPlaceArtisan): move an Artisan from the Available
 *     Artisan Area 1 into a cell of the Production Area 2 (the 3x3 Estate grid),
 *     immediately collecting the goods shown in that row and column (+1 of each
 *     for every OTHER Artisan already in that row or column — the "+1 extra"
 *     bonus, rulebook p.13), plus the reward of the active Estate Tile on that
 *     cell (if any). An Artisan may not go on a cell that already holds an
 *     Artisan, nor on an Animal Estate Tile unless the player has the Tamer
 *     Follower in their Follower Row (Game::hasTamerInRow). A tile whose reward
 *     is the ability to perform an additional action (build/recruit/hippodrome/
 *     sail — EstateTiles::mimicsAction), or a goods-of-choice / conversion
 *     choice, is NOT a collectable resource: it is flagged PENDING for the player
 *     to resolve (a later step), not applied here.
 *
 * So the powers form a BUDGET shared by the hire and place sub-actions:
 * power 2 -> hire 2, or place 2, or hire 1 then place 1. Each sub-action spends
 * one power (the `produce_power_used` flag in the current turn, like the Race's
 * `race_steps_advanced`), so a sub-action is available only while a power remains
 * (`producePowerRemaining > 0`). The flag lives in the current turn (reset per
 * turn in ForumTurn::newTurn), so it survives a mid-action page refresh.
 *
 * The two completions (inherited from ActionStateBase) are mutually exclusive —
 * you may forfeit an action OR take sub-actions, not both (rulebook p.7):
 *   - Forfeit (actForfeit): +1 Coin, no powers, complete the action — available
 *     only while no sub-action (hire or place) has been taken;
 *   - End Action (actFinish): mark the action performed and return to the turn —
 *     available only after at least one sub-action (hire or place) has been taken.
 * Each sub-action (actHireArtisan / actPlaceArtisan) records progress
 * (Game::markActionSubActionPerformed), which flips the gate from Forfeit to End
 * Action (carried to the front end by the "produceChanged" notification's
 * `subactionTaken` field).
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
     * (action id / acting player / power / subactionTaken) plus the sub-action
     * button gates:
     *   - powerRemaining: the powers not yet spent this action (power minus the
     *                     `produce_power_used` flag) — the "Hire Artisan" and the
     *                     "Place Artisan" buttons are both enabled only while > 0
     *                     (and it is shown in the title as "N powers remaining");
     *   - wheat:          the acting player's Wheat — the "Hire Artisan" button
     *                     is enabled only while >= HIRE_WHEAT_COST (1);
     *   - artisans:       the acting player's Available Artisan Area count (drawn
     *                     on the player board; re-sent so the count redraws after
     *                     a hire or a place, mirroring the Race's "artisans" gate).
     *                     The "Place Artisan" button is enabled only while >= 1.
     *   - pendingReward:  the tile reward of a just-placed Artisan that is a
     *                     choice (an action-like tile — build/recruit/hippodrome/
     *                     sail — a goods-of-choice tile, or a conversion), pending
     *                     the player's resolution (a later step); null while none
     *                     is pending. The "resolve reward" control is shown only
     *                     while this is non-null.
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
        // The pending tile reward of a just-placed Artisan (an action-like /
        // choice reward the player must resolve — a later step); null otherwise.
        $args['pendingReward']  = $this->pendingReward();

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
        $this->notifyResourcesChanged($activePlayerId, '${player_name} hires an Artisan (Produce)');
        $this->notifyProduceChanged($activePlayerId);
    }

    /**
     * Place 1 Artisan in the Production Area (rulebook p.13): move an Artisan from
     * the Available Artisan Area into a cell of the 3x3 Estate grid, immediately
     * collecting the goods shown in that row and column (1 of the column good + 1
     * of the row resource — a Good, or a Coin for the coin row) plus 1 extra of
     * each for every OTHER Artisan already in that row or column (the "+1 extra"
     * bonus), and, if the cell holds an active Estate Tile, that tile's reward.
     *
     * Placement rules (all guards run before anything mutates, so a rejected place
     * changes nothing):
     *   - a power must remain in the budget (like the hire — see producePowerRemaining);
     *   - the player needs >= 1 Artisan in the Available Area to place;
     *   - the cell (col, row) must be in range (PlayerBoard::validateCell);
     *   - the cell must not already hold an Artisan (Game::isEstateArtisanCellOccupied);
     *   - if the cell holds an Animal Estate Tile (EstateTiles::requiresTamer), the
     *     player must have the Tamer Follower in their Follower Row
     *     (Game::hasTamerInRow) — an Artisan may not otherwise go on an Animal tile.
     *
     * The reward is collected via Game::collectProduceArtisanRewards, which applies
     * the column/row rewards (the base + the "+1 extra" per other Artisan) and any
     * RESOURCE tile reward (a Good / Coin / Influence) immediately, and returns the
     * tile's reward descriptor. A tile whose reward is a CHOICE — an action-like
     * tile (build/recruit/hippodrome/sail, EstateTiles::ACTION_LIKE_KINDS /
     * mimicsAction), a goods-of-choice tile, or a conversion — is NOT a collectable
     * resource: it is flagged PENDING (the `produce_pending_reward` turn flag) for
     * the player to resolve (a later step) and is NOT applied here.
     *
     * Stays in the sub-state; as a (non-forfeit) sub-action it flips the Forfeit /
     * End-Action gate (Forfeit closes, End Action opens). Emits three in-state
     * notifications (BGA does not re-run onEnteringState without a state
     * transition): "resourcesChanged" (the spent Artisan + the collected goods,
     * the board redraw), "estateGridChanged" (the grid now shows the placed
     * Artisan) and "produceChanged" (the fresh button gates: the spent power
     * shrinks powerRemaining, the Artisan count re-gates the place, and a pending
     * tile reward opens the "resolve" control).
     *
     * @param int $col            the grid column 0-2 (0 = stone, 1 = wood, 2 = wheat)
     * @param int $row            the grid row 0-2 (0 = coin, 1 = wine, 2 = horse)
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Produce action is not active, no power remains,
     *   the player has no Artisan to place, the cell is out of range, the cell
     *   already holds an Artisan, or the cell holds an Animal tile the player may
     *   not place on (no Tamer in the Follower Row)
     */
    #[PossibleAction]
    public function actPlaceArtisan(int $col, int $row, int $activePlayerId): void
    {
        $this->requireProduceActive();

        // A power must remain in the budget (like the hire).
        if ($this->producePowerRemaining($activePlayerId) <= 0) {
            throw new UserException('You have no Produce power left to place an Artisan');
        }
        // The player needs an Artisan in the Available Area to place.
        if ($this->game->getArtisans($activePlayerId) < 1) {
            throw new UserException('You need an Artisan in the Available Area to place one');
        }
        // The cell must be in range (the helpers below re-validate; fail early with
        // a clear message).
        if (!PlayerBoard::validateCell($col, $row)) {
            throw new UserException(sprintf('Estate cell out of range: (%d, %d)', $col, $row));
        }
        // The cell must not already hold an Artisan (the occupancy rule).
        if ($this->game->isEstateArtisanCellOccupied($activePlayerId, $col, $row)) {
            throw new UserException('That cell already holds an Artisan');
        }
        // An Artisan may not go on an Animal Estate Tile unless the player has the
        // Tamer Follower in their Follower Row (rulebook p.13 / p.20).
        $cellTile = $this->game->getEstateTile($activePlayerId, $col, $row);
        if ($cellTile !== null && EstateTiles::requiresTamer((string) $cellTile['tile_id_str'])) {
            if (!$this->game->hasTamerInRow($activePlayerId)) {
                throw new UserException('You need the Tamer Follower to place an Artisan on an Animal tile');
            }
        }

        // Collect the rewards (column + row, +1 extra per OTHER Artisan, and the
        // active tile's reward). The otherArtisans count is read BEFORE the new
        // Artisan is placed (countEstateArtisansInLine), so the just-placed Artisan
        // is not counted in the "+1 extra" bonus.
        $otherArtisans = $this->game->countEstateArtisansInLine($activePlayerId, $col, $row);
        $rewards = $this->game->collectProduceArtisanRewards($activePlayerId, $col, $row, $otherArtisans);

        // Record the placement (the occupancy guard above backstops the UNIQUE key)
        // and spend one Artisan from the Available Area (it moves into the grid).
        $this->game->placeEstateArtisan($activePlayerId, $col, $row);
        $this->game->addArtisans($activePlayerId, -1);

        // A tile whose reward is a CHOICE (action-like / goods-of-choice /
        // conversion) is not a collectable resource: flag it pending for the player
        // to resolve (a later step) and surface it (a "resolve reward" control).
        $tile = $rewards['tile'];
        if ($tile !== null && (string) $tile['type'] === 'action') {
            $this->markPendingReward((array) $tile);
        }

        // Spend one power of the budget and mark the (non-forfeit) sub-action taken:
        // this flips the action's Forfeit / End-Action gate (Forfeit closes, End
        // Action opens).
        $this->markPowerUsed();
        $this->game->markActionSubActionPerformed();

        // Three in-state notifications (BGA does not re-run onEnteringState without
        // a state transition): "resourcesChanged" redraws the board (the spent
        // Artisan + the collected goods), "estateGridChanged" shows the placed
        // Artisan on the grid, "produceChanged" re-renders the status-bar buttons
        // (the spent power shrinks powerRemaining; the Artisan count re-gates the
        // place; a pending tile reward opens the "resolve" control).
        $this->notifyResourcesChanged($activePlayerId, '${player_name} collects rewards from a placed Artisan (Produce)');
        $this->notifyEstateGridChanged($activePlayerId, $col, $row);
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
     * The tile reward of a just-placed Artisan that is a CHOICE — an action-like
     * tile (build/recruit/hippodrome/sail, EstateTiles::ACTION_LIKE_KINDS), a
     * goods-of-choice tile, or a conversion — pending the player's resolution (a
     * later step, rulebook p.13), or null while none is pending. It is stored in
     * the current turn (the `produce_pending_reward` flag, reset per turn in
     * ForumTurn::newTurn), so it survives a mid-action page refresh: the front
     * end's "resolve reward" control re-renders from it via getArgs / the
     * "produceChanged" notification. A resource reward (a Good / Coin / Influence
     * — the production and 4-Coin income tiles) is applied immediately and an
     * animal tile collects nothing (its score is end-game), so this returns null
     * for both (they are not pending).
     *
     * @return array<string, mixed>|null the pending tile reward — the `tile`
     *   descriptor from collectProduceArtisanRewards (tile_id_str / kind / type /
     *   reward) — or null while none is pending
     */
    private function pendingReward(): ?array
    {
        $reward = $this->game->getCurrentTurn()['produce_pending_reward'] ?? null;
        return is_array($reward) ? $reward : null;
    }

    /**
     * Record the tile reward of a just-placed Artisan as PENDING (a choice the
     * player resolves — a later step): the `produce_pending_reward` flag in the
     * current turn. actPlaceArtisan calls this only for an action/choice tile
     * reward (it checks the collected tile's `type === 'action'` first); a
     * resource reward is applied immediately (not flagged) and an animal tile
     * collects nothing (its `type` is 'none', not flagged). The front end's
     * "resolve reward" control reads the flag (pendingReward, surfaced via getArgs
     * / the "produceChanged" notification).
     *
     * @param array<string, mixed> $tile the pending tile reward — the `tile` from
     *   collectProduceArtisanRewards (tile_id_str / kind / type / reward)
     * @return void
     */
    private function markPendingReward(array $tile): void
    {
        $turn = $this->game->getCurrentTurn();
        $turn['produce_pending_reward'] = $tile;
        $this->game->setCurrentTurn($turn);
    }

    /**
     * The "resourcesChanged" notification (mirrors ActionStateBase::actForfeit /
     * RaceAction::notifyArtisanSpent): the acting player's fresh board row, so the
     * player board (drawn once in setup()) redraws the changed resources without a
     * page refresh — the spent Wheat and the new Artisan after a hire, the spent
     * Artisan and the collected goods after a placement. The log message names the
     * player, so the args also carry the BGA log keys (player_id + player_name, for
     * colour formatting) alongside the board row — harmless to the front end, which
     * reads only the row's id + resource fields.
     *
     * @param int    $playerId the acting player
     * @param string $message  the log message (the caller chooses the wording: the
     *   hire and the placement log differently; it may carry the ${player_name}
     *   placeholder, supplied here via player_name)
     */
    private function notifyResourcesChanged(int $playerId, string $message): void
    {
        // The fresh board row (id + resource fields) redraws the player board; the
        // log keys (player_id + player_name) name the player in the message.
        $row = $this->game->playerResourceRow($playerId);
        $row['player_id']   = $playerId;
        $row['player_name'] = $this->game->getPlayerNameById($playerId);

        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate($message),
            $row
        );
    }

    /**
     * The "estateGridChanged" notification (actPlaceArtisan only): the acting
     * player's fresh 3x3 Production Area grid (Game::getEstateGrid — the enriched
     * 9-cell grid, every cell carrying the `artisan` flag), so the front end
     * (notif_estateGridChanged) replaces gamedatas.estateGrids[playerId] and
     * redraws that player's grid in place (the just-placed Artisan now sits in its
     * cell). The board is drawn once in setup() and BGA does not re-run it on an
     * in-state action, so the live change must be pushed (mirrors the Upgrade
     * action's estateGridChanged). The log message names the acting player, so the
     * args carry the BGA log keys (player_id + player_name, for colour formatting)
     * alongside the front-end keys (playerId + grid).
     *
     * @param int $playerId the acting player
     * @param int $col      the grid column the Artisan was placed in (0-2)
     * @param int $row      the grid row the Artisan was placed in (0-2)
     * @return void
     */
    private function notifyEstateGridChanged(int $playerId, int $col, int $row): void
    {
        $this->bga->notify->all(
            'estateGridChanged',
            clienttranslate('${player_name} places an Artisan on their Production Area (Produce)'),
            [
                'playerId'    => $playerId,
                'player_id'   => $playerId,
                'player_name' => $this->game->getPlayerNameById($playerId),
                'grid'        => $this->game->getEstateGrid($playerId),
                'col'         => $col,
                'row'         => $row,
            ]
        );
    }

    /**
     * The "produceChanged" notification: the fresh button gates (the same Produce
     * fields getArgs sends — power / powerRemaining / wheat / artisans, plus the
     * acting player's id, the Forfeit / End-Action gate, and the pending tile
     * reward), so the front end re-renders the Produce sub-state's status-bar
     * buttons after an in-state sub-action (BGA does not re-run onEnteringState
     * without a state transition). Mirrors the Trade action's "tradeChanged" and
     * the Race action's "raceChanged". The `pendingReward` field (null unless a
     * just-placed Artisan left a choice reward unresolved) drives the "resolve
     * reward" control, which opens on a placement on an action-like / choice tile
     * and closes once the reward is resolved (a later step).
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
                // A just-placed Artisan may have left a choice reward (an
                // action-like / goods-of-choice / conversion tile) pending the
                // player's resolution (a later step); null while none is pending.
                // Drives the "resolve reward" control (see getArgs).
                'pendingReward'  => $this->pendingReward(),
            ]
        );
    }
}
