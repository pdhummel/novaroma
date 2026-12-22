<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\EstateTiles;
use Bga\Games\NovaRoma\Game;

/**
 * Upgrade Action (Forum Phase) — rulebook p.8.
 *
 * The active player may take these sub-actions in any order, then complete the
 * action. Each is a non-forfeit sub-action that flips the Forfeit / End-Action
 * gate (rulebook p.7: you may forfeit an action OR take sub-actions, not both):
 *   1. Gain Influence (actGainInfluence): a number of Influence equal to the
 *      action's power. If the gain pushes Influence over the cap of 8, each
 *      extra point becomes a Coin (PlayerBoard::splitInfluence, via
 *      Game::addInfluence). Single use per Upgrade action (the per-turn
 *      `upgrade_influence_gained` flag).
 *   2. Spend Wine for Influence (actSpendWineForInfluence): spend 1 Wine to gain
 *      +1 Influence (again, over 8 -> a Coin each), repeatable while the player
 *      holds Wine ("spend any amount of Wine to increase your Influence further").
 *   3. Take an Estate Tile (actTakeEstateTile): take 1 tile from the Upgrade
 *      Offer into the player's Estate Board Production Area, into an empty cell OR
 *      replacing an existing tile (the replaced tile is discarded from the game).
 *      The cost is by offer slot (EstateTiles::offerCost, the single source of
 *      truth): the two leftmost Basic slots are free, the two rightmost Basic
 *      slots cost 1 Coin, the single Special slot costs 1 Wine. Single use per
 *      Upgrade action (the per-turn `upgrade_tile_taken` flag). At the end of the
 *      turn, if a Basic tile was taken, the Basic offer slides left and is refilled
 *      from the top of the Basic stack (NextPlayer); a taken Special tile is NOT
 *      replaced until the Cleanup Phase.
 *   4. End Action (the inherited actFinish): mark the action performed and return
 *      to the turn — available only AFTER at least one of 1-3.
 *
 * The two completions (inherited from ActionStateBase) are mutually exclusive —
 * you may forfeit an action OR take sub-actions, not both (rulebook p.7):
 *   - Forfeit (the inherited actForfeit): gain 1 Coin, no powers, complete the
 *     action — available only BEFORE the first sub-action above; once any of 1-3
 *     is taken it closes.
 *
 * Front end: each sub-action is an in-state action (no state transition), so BGA
 * does not re-run onEnteringState; each therefore emits:
 *   - "resourcesChanged" (the acting player's fresh board row) whenever a
 *     resource changed — the gain of Influence (with its over-8 Coins), a Wine
 *     spent, or a take's Coin/Wine cost (a free take changes no resource) — the
 *     board is drawn once in setup() (mirrors actForfeit / TradeAction);
 *   - "estateGridChanged" (actTakeEstateTile only: the acting player's fresh 3x3
 *     grid, so the placed tile — and any replaced-away tile — redraws);
 *   - "estateOfferChanged" (actTakeEstateTile only, via Game::
 *     notifyEstateOfferChanged: the fresh Upgrade Offer + supply, so the taken
 *     tile's slot empties and the front end re-renders the offer via
 *     setupEstateTilesOffer — like recruitDeckChanged re-renders the Follower
 *     Offer after a Recruit);
 *   - "upgradeChanged" (every sub-action: the fresh button gates — power /
 *     influenceGained / wine / tileTaken / subactionTaken — so the status-bar
 *     buttons re-gate, like TradeAction's "tradeChanged").
 *
 * All sub-actions are guarded by requireUpgradeActive (the active action must be
 * the Upgrade action), so they can never run under a different action sub-state.
 */
class UpgradeAction extends ActionStateBase
{
    /**
     * The Upgrade action id (the ForumArea action tile "action-upgrade"). Used by
     * requireUpgradeActive to guard the sub-actions and to resolve the action's
     * power (Game::actionPower).
     */
    public const ACTION_ID = 'action-upgrade';

    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 41,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * The Upgrade sub-state's front-end args: the shared action sub-state args
     * (action id / acting player / power / subactionTaken) plus the three button
     * gates:
     *   - influenceGained: whether the power Influence has already been taken
     *                      (hides the "Gain N Influence" button once used — it is
     *                      single-use, like Trade's "gained");
     *   - wine:            the acting player's Wine count (the "Spend Wine for
     *                      Influence" button is usable while >= 1; it is
     *                      repeatable, so the button re-checks after each spend);
     *   - tileTaken:       whether an Estate Tile has already been taken (hides
     *                      the "Take an Estate Tile" button once used — it is
     *                      single-use, like the Follower draw/play).
     *
     * The Upgrade Offer itself is NOT carried here: the front end reads it from
     * gamedatas.estateTileOffer (seeded in setup, re-rendered live by the
     * "estateOfferChanged" notification), just as the Follower deck is read from
     * gamedatas.followerDeck and re-rendered by "recruitDeckChanged".
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $args = parent::getArgs();
        $turn = $this->game->getCurrentTurn();
        $playerId = (int) ($turn['player_id'] ?? 0);

        $args['influenceGained'] = !empty($turn['upgrade_influence_gained']);
        $args['wine'] = $this->game->getGood($playerId, 'wine');
        $args['tileTaken'] = !empty($turn['upgrade_tile_taken']);

        return $args;
    }

    /**
     * Gain a number of Influence equal to the action's power (rulebook p.8
     * step 1). If the gain pushes Influence over the cap of 8, each extra point
     * becomes a Coin (PlayerBoard::splitInfluence, applied by Game::addInfluence
     * — so a player at 8 Influence gains a Coin for each point of power instead of
     * a 9th+ Influence). Single use per Upgrade action (the per-turn
     * `upgrade_influence_gained` flag survives a mid-action page refresh). Stays
     * in the sub-state; emits "resourcesChanged" (the Influence + any overflow
     * Coins) and "upgradeChanged" (the gain button disappears).
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Upgrade action is not the active one, if the
     *   Influence was already gained this action, or if the power cannot be
     *   resolved (no Patrician on the Forum — cannot happen in play)
     */
    #[PossibleAction]
    public function actGainInfluence(int $activePlayerId): void
    {
        $this->requireUpgradeActive();

        // Single use: the power Influence is gained once per Upgrade action (the
        // flag lives in the current turn, so it survives a mid-action refresh).
        $turn = $this->game->getCurrentTurn();
        if (!empty($turn['upgrade_influence_gained'])) {
            throw new UserException('You have already gained the Upgrade Influence');
        }

        $power = $this->game->actionPowerOrNull($activePlayerId, self::ACTION_ID);
        if ($power === null) {
            throw new UserException('The Upgrade power cannot be determined');
        }

        // Gain `power` Influence; the over-8-to-coins rule (PlayerBoard::
        // splitInfluence, via addInfluence) turns any point over 8 into a Coin.
        $this->game->addInfluence($activePlayerId, $power);

        // Single use: mark the gain done.
        $turn['upgrade_influence_gained'] = 1;
        $this->game->setCurrentTurn($turn);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyUpgradeChanged($activePlayerId);
    }

    /**
     * Spend 1 Wine to gain +1 Influence (rulebook p.8 step 2: "You may spend any
     * amount of Wine to increase your Influence further. For each Wine you spend,
     * gain 1 extra Influence."). Repeatable while the player holds Wine — the
     * front end keeps the "Spend Wine" button enabled while `wine` >= 1 (the
     * button re-checks its gate via "upgradeChanged" after each spend). The +1
     * Influence again applies the over-8-to-coins rule (a Wine spent at 8
     * Influence yields a Coin). Stays in the sub-state; emits "resourcesChanged"
     * (the spent Wine + the gained Influence / overflow Coin) and "upgradeChanged".
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Upgrade action is not the active one, or if the
     *   player holds no Wine to spend
     */
    #[PossibleAction]
    public function actSpendWineForInfluence(int $activePlayerId): void
    {
        $this->requireUpgradeActive();

        // A Wine must be held (the spend is 1 Wine per call, repeatable).
        if ($this->game->getGood($activePlayerId, 'wine') < 1) {
            throw new UserException('You need a Wine to spend for Influence');
        }

        // Spend 1 Wine, gain +1 Influence (the over-8-to-coins rule applies via
        // addInfluence, so a Wine spent at 8 Influence yields a Coin instead).
        $this->game->addGood($activePlayerId, 'wine', -1);
        $this->game->addInfluence($activePlayerId, 1);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens). Repeatable
        // while Wine remains (the flag is not single-use here — only the per-turn
        // gate on the Wine count is).
        $this->game->markActionSubActionPerformed();

        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyUpgradeChanged($activePlayerId);
    }

    /**
     * Take 1 Estate Tile from the Upgrade Offer into the acting player's Estate
     * Board Production Area (rulebook p.8 step 3): the tile goes into an empty
     * grid cell OR replaces an existing tile (the replaced tile is discarded from
     * the game). The cost is by offer slot (EstateTiles::offerCost, the single
     * source of truth — the two leftmost Basic slots are free, the two rightmost
     * Basic slots cost 1 Coin, the single Special slot costs 1 Wine), validated
     * and paid before the move. Single use per Upgrade action (the per-turn
     * `upgrade_tile_taken` flag). The per-turn Basic offer refill (slide the offer
     * left + draw from the Basic stack) is deferred to the end of the turn
     * (NextPlayer); a taken Special is not replaced until the Cleanup Phase — so
     * the offer keeps the gap the take leaves until then. Stays in the sub-state;
     * emits "resourcesChanged" (only when a Coin/Wine cost was paid),
     * "estateGridChanged" (the placed / replaced tile), "estateOfferChanged" (the
     * emptied offer slot) and "upgradeChanged".
     *
     * @param string $tileIdStr the DOM id (tile_id_str) of the offer tile to take —
     *   it must be one of the face-up Upgrade Offer tiles
     * @param int    $col       the target grid column 0-2 (0 = stone, 1 = wood,
     *   2 = wheat)
     * @param int    $row       the target grid row 0-2 (0 = coin, 1 = wine,
     *   2 = horse); the cell may be occupied (the tile is then replaced and the
     *   old one discarded)
     * @param int    $activePlayerId the acting player
     * @return void
     * @throws UserException if the Upgrade action is not the active one, if a tile
     *   was already taken this action, if the tile is not in the offer, if the
     *   target cell is out of range, or if the player cannot afford the tile's
     *   cost (the Coin or the Wine)
     */
    #[PossibleAction]
    public function actTakeEstateTile(string $tileIdStr, int $col, int $row, int $activePlayerId): void
    {
        $this->requireUpgradeActive();

        // Single use: one tile per Upgrade action (the flag lives in the current
        // turn, so it survives a mid-action refresh).
        $turn = $this->game->getCurrentTurn();
        if (!empty($turn['upgrade_tile_taken'])) {
            throw new UserException('You have already taken an Estate Tile this Upgrade action');
        }

        // The tile must be one of the face-up Upgrade Offer tiles (the offer
        // membership is checked server-side; a stack tile or an unknown id throws).
        $offer = $this->game->getEstateOfferTile($tileIdStr);
        if ($offer === null) {
            throw new UserException('That tile is not in the Upgrade Offer');
        }

        // The cost by offer slot (free / 1 Coin / 1 Wine; EstateTiles is the
        // single source of truth).
        $cost = EstateTiles::offerCost($offer['broadType'], $offer['slot']);

        // Validate affordability before paying (a Coin for the rightmost Basic
        // slots, a Wine for the Special).
        if ($cost['kind'] === EstateTiles::COST_COIN
            && $this->game->getCoins($activePlayerId) < $cost['amount']
        ) {
            throw new UserException('You cannot afford the Coin for this Estate Tile');
        }
        if ($cost['kind'] === EstateTiles::COST_WINE
            && $this->game->getGood($activePlayerId, 'wine') < $cost['amount']
        ) {
            throw new UserException('You cannot afford the Wine for this Estate Tile');
        }

        // Pay the cost (a free slot pays nothing — the two leftmost Basic slots).
        if ($cost['kind'] === EstateTiles::COST_COIN) {
            $this->game->addCoins($activePlayerId, -$cost['amount']);
        } elseif ($cost['kind'] === EstateTiles::COST_WINE) {
            $this->game->addGood($activePlayerId, 'wine', -$cost['amount']);
        }

        // Take the tile: it leaves the shared offer (estate_tile_supply) and is
        // placed on the grid (estate_tile), replacing — and discarding from the
        // game — any tile in the target cell. The per-turn Basic refill / the
        // Cleanup-Phase Special refill (deferred) slide the offer later.
        $placed = $this->game->takeEstateTileFromOffer($activePlayerId, $tileIdStr, $col, $row);

        // Single use: mark the tile taken.
        $turn['upgrade_tile_taken'] = 1;
        $this->game->setCurrentTurn($turn);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        // A paid cost (a Coin or a Wine) changes the player's resources; a free
        // take changes none, so skip "resourcesChanged" then.
        if ($cost['kind'] !== EstateTiles::COST_FREE) {
            $this->notifyResourcesChanged($activePlayerId);
        }
        // The placed (or replaced) tile: the player's fresh 3x3 grid, so the
        // front end redraws the Production Area (the placed tile; a replaced tile
        // simply leaves its cell).
        $this->notifyEstateGridChanged($activePlayerId, $placed);
        // The taken tile's offer slot is now empty: the fresh Upgrade Offer +
        // supply, so the front end re-renders the offer (setupEstateTilesOffer).
        $this->game->notifyEstateOfferChanged(
            $activePlayerId,
            clienttranslate('${player_name} takes an Estate Tile from the Upgrade Offer')
        );
        $this->notifyUpgradeChanged($activePlayerId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Guard: the active action (the one the turn is resolving, see
     * Game::getActiveAction) must be the Upgrade action. The sub-state class and
     * the active action are independent in the skeleton (a sub-state's shared
     * methods read the active action from the turn), so each Upgrade sub-action
     * re-checks it instead of trusting which class dispatched it.
     */
    private function requireUpgradeActive(): void
    {
        if ($this->game->getActiveAction() !== self::ACTION_ID) {
            throw new UserException('These sub-actions are only available during the Upgrade action');
        }
    }

    /**
     * The "resourcesChanged" notification (mirrors ActionStateBase::actForfeit /
     * TradeAction::notifyResourcesChanged): the acting player's fresh board row,
     * so the player board (drawn once in setup()) redraws the changed resources
     * (the gained Influence + any overflow Coins, a spent Wine, a take's
     * Coin/Wine cost) without a page refresh.
     *
     * @param int $playerId the acting player
     */
    private function notifyResourcesChanged(int $playerId): void
    {
        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('The Upgrade action changed the resources'),
            $this->game->playerResourceRow($playerId)
        );
    }

    /**
     * The "estateGridChanged" notification (actTakeEstateTile only): the acting
     * player's fresh 3x3 Production Area grid (Game::getEstateGrid), so the front
     * end (notif_estateGridChanged) replaces gamedatas.estateGrids[playerId] and
     * redraws the player board's Estate grid (the placed tile, or the cell left
     * empty when a tile was replaced). The board is drawn once in setup() and BGA
     * does not re-run it on an in-state action, so the live change must be pushed.
     * The log message names the acting player (the args carry the BGA log keys
     * player_id + player_name, for colour formatting).
     *
     * @param int  $playerId the acting player
     * @param array{broadType: string, name: string, col: int, row: int, replaced: bool} $placed the take result
     */
    private function notifyEstateGridChanged(int $playerId, array $placed): void
    {
        $message = $placed['replaced']
            ? '${player_name} replaces an Estate Tile on their board (Upgrade)'
            : '${player_name} places an Estate Tile on their board (Upgrade)';

        $this->bga->notify->all(
            'estateGridChanged',
            clienttranslate($message),
            [
                'playerId'    => $playerId,
                'player_id'   => $playerId,
                'player_name' => $this->game->getPlayerNameById($playerId),
                'grid'        => $this->game->getEstateGrid($playerId),
            ]
        );
    }

    /**
     * The "upgradeChanged" notification: the fresh button gates (the same fields
     * getArgs sends — power / influenceGained / wine / tileTaken — plus the
     * acting player's id and the Forfeit / End-Action gate), so the front end
     * re-renders the Upgrade sub-state's status-bar buttons after an in-state
     * sub-action (BGA does not re-run onEnteringState without a state transition).
     * Mirrors TradeAction's "tradeChanged".
     *
     * @param int $playerId the acting player
     */
    private function notifyUpgradeChanged(int $playerId): void
    {
        $turn = $this->game->getCurrentTurn();
        $this->bga->notify->all(
            'upgradeChanged',
            clienttranslate('The Upgrade action was updated'),
            [
                'playerId'        => $playerId,
                'power'           => $this->game->actionPowerOrNull($playerId, self::ACTION_ID),
                'influenceGained' => !empty($turn['upgrade_influence_gained']),
                'wine'            => $this->game->getGood($playerId, 'wine'),
                'tileTaken'       => !empty($turn['upgrade_tile_taken']),
                'subactionTaken'  => $this->game->hasActionSubActionTaken(),
            ]
        );
    }
}
