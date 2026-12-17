<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\Actions\Types\JsonParam;
use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;
use Bga\Games\NovaRoma\PlayerBoard;

/**
 * Trade Action (Forum Phase) — rulebook p.8.
 *
 * The player may take these sub-actions in any order, then complete the action.
 * The two completions (inherited from ActionStateBase) are mutually exclusive —
 * you may forfeit an action OR take sub-actions, not both (rulebook p.7):
 *   1. Gain Coins (actGainCoins): a number of Coins equal to the action's
 *      power. Once per Trade action (the "trade_coins_gained" flag in the
 *      current turn keeps it single-use across a mid-action page refresh).
 *   2. Discard Followers (actDiscardFollowers): discard exactly 2 Follower
 *      Cards from the hand for +1 Coin, repeatable while the hand holds at
 *      least 2. The cards go to the SHARED Follower discard pile (owner 0,
 *      location 'discard') — persisted, but not rendered (no visualization is
 *      required) — and the hand's indexes are repacked.
 *   3. Buy a Good (actBuyGood): spend 1 Coin to gain 1 Good of choice
 *      (goods track cap 5, excess wasted), repeatable while a Coin is held.
 *   4. Forfeit (the inherited actForfeit): gain 1 Coin, no powers, complete the
 *      action — available only BEFORE the first sub-action above; once any of
 *      1-3 is taken it closes.
 *   5. End Action (the inherited actFinish): mark the action performed and
 *      return to the turn — available only AFTER at least one of 1-3.
 *
 * Each sub-action (1-3) records progress (Game::markActionSubActionPerformed),
 * which flips the gate from Forfeit to End Action (carried to the front end by
 * the "tradeChanged" notification's `subactionTaken` field).
 *
 * Front end: each sub-action is an in-state action (no state transition), so
 * BGA does not re-run onEnteringState; every sub-action therefore emits:
 *   - "resourcesChanged" (the player's fresh board row) whenever a resource
 *     changed — the board is drawn once in setup() (mirrors actForfeit);
 *   - "tradeChanged" (the fresh button gates, see getArgs) so the status-bar
 *     buttons re-render (a used "Gain N Coins" vanishes, "Discard 2" /
 *     "Purchase" re-check their gates, and the Forfeit / End-Action switch
 *     flips the moment the first sub-action is taken);
 *   - for a discard, "tradeFollowersDiscarded" — to ALL players the public
 *     part only (the discarding player's id + new hand count, plus the log player name; the faces are
 *     private and the pile is not visualized, so no card identity is
 *     broadcast), and to the discarding player ONLY the fresh follower_deck
 *     state (their own view), keeping their hand popup current.
 *
 * All sub-actions are guarded by requireTradeActive (the active action must be
 * the Trade action), so they can never run under a different action sub-state.
 */
class TradeAction extends ActionStateBase
{
    /**
     * The Trade action id (the ForumArea action tile "action-trade"). Used by
     * requireTradeActive to guard the sub-actions and by the guards to resolve
     * the action's power (Game::actionPower).
     */
    public const ACTION_ID = 'action-trade';

    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 40,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * The Trade sub-state's front-end args: the shared action sub-state args
     * (action id / acting player / power) plus the three button gates:
     *   - gained:    the power coins have already been taken (hides the
     *                "Gain N Coins" button once used);
     *   - coins:     the acting player's Coins (the "Purchase a Resource"
     *                button is only usable while >= 1);
     *   - handCount: the cards in the acting player's hand (the "Discard 2
     *                Followers" button is only usable while >= 2).
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $args = parent::getArgs();
        $turn = $this->game->getCurrentTurn();
        $playerId = (int) ($turn['player_id'] ?? 0);

        $args['gained'] = !empty($turn['trade_coins_gained']);
        $args['coins'] = $this->game->getCoins($playerId);
        $args['handCount'] = $this->game->countHandCards($playerId);

        return $args;
    }

    /**
     * Gain a number of Coins equal to the Trade power (rulebook p.8 step 1).
     * Once per Trade action. Stays in the sub-state; emits "resourcesChanged"
     * (the Coins) and "tradeChanged" (the gain button disappears).
     *
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Trade action is not the active one, if the
     *   power coins were already taken this turn, or if the power cannot be
     *   resolved (no Patrician on the Forum — cannot happen in play).
     */
    #[PossibleAction]
    public function actGainCoins(int $activePlayerId): void
    {
        $this->requireTradeActive();

        $turn = $this->game->getCurrentTurn();
        if (!empty($turn['trade_coins_gained'])) {
            throw new UserException('You have already gained the Trade Coins');
        }

        $power = $this->game->actionPowerOrNull($activePlayerId, self::ACTION_ID);
        if ($power === null) {
            throw new UserException('The Trade power cannot be determined');
        }
        $this->game->addCoins($activePlayerId, $power);

        // Single use: the flag lives in the current turn (reset each turn in
        // ForumTurn::newTurn), so it survives a mid-action page refresh.
        $turn['trade_coins_gained'] = 1;
        $this->game->setCurrentTurn($turn);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyTradeChanged($activePlayerId);
    }

    /**
     * Discard exactly 2 Follower Cards from the hand for +1 Coin (rulebook
     * p.8 step 2, repeated in pairs). The cards go to the SHARED Follower
     * discard pile and the hand's indexes are repacked. Stays in the
     * sub-state while the hand still holds >= 2 cards (the button re-checks
     * its gate via "tradeChanged").
     *
     * @param array<int, string> $cards the 2 card ids (follower_id_str) to
     *   discard — both must be in the acting player's hand. The front end
     *   sends them as a JSON string (#[JsonParam]); BGA's framework decodes it
     *   to this array before the action runs, so a bare "array" parameter (not
     *   supported by BGA's action autowiring) is never needed.
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Trade action is not the active one, if
     *   exactly 2 distinct cards are not given, or if any given card is not
     *   in the player's hand
     */
    #[PossibleAction]
    public function actDiscardFollowers(#[JsonParam] array $cards, int $activePlayerId): void
    {
        $this->requireTradeActive();

        $cards = array_values(array_unique(array_map(
            static fn ($card): string => (string) $card,
            $cards
        )));
        if (count($cards) !== 2) {
            throw new UserException('Discard exactly 2 Followers for a Coin');
        }

        // Both cards must be in the acting player's hand (owner + location
        // checked server-side; the hand is private, so the check is the ONLY
        // place this happens).
        $inHand = $this->game->followerHandCardIds($activePlayerId);
        if (count(array_diff($cards, $inHand)) !== 0) {
            throw new UserException('Both Followers must be in your hand to discard them');
        }

        $this->game->discardFollowerCards($activePlayerId, $cards);
        $this->game->addCoins($activePlayerId, 1);

        // PUBLIC part (all players): who discarded + the new hand count. The
        // discard pile is not visualized, so the discarded cards' identities
        // are deliberately NOT broadcast (they stay private to the owner).
        $handCount = $this->game->countHandCards($activePlayerId);
        // The log message names the discarding player, so the args carry the BGA
        // log keys (player_id + player_name, for colour formatting) in addition
        // to the front-end keys (playerId + handCount, read by
        // notif_tradeFollowersDiscarded to re-draw the hand badge).
        $this->bga->notify->all(
            'tradeFollowersDiscarded',
            clienttranslate('${player_name} discards Followers for a Coin (Trade)'),
            [
                'playerId'    => $activePlayerId,
                'handCount'   => $handCount,
                'player_id'   => $activePlayerId,
                'player_name' => $this->game->getPlayerNameById($activePlayerId),
            ]
        );
        // PRIVATE part (the discarding player only): their fresh follower_deck
        // state (their own view — their hand is face-up to them). The client
        // replaces its local gamedatas.followerDeck wholesale, keeping the hand
        // popup and the "Hand (N)" badge current.
        $this->bga->notify->player(
            $activePlayerId,
            'tradeFollowersDiscarded',
            clienttranslate('You discarded 2 Followers for a Coin (Trade)'),
            [
                'playerId'     => $activePlayerId,
                'handCount'    => $handCount,
                'followerDeck' => $this->game->getFollowerDeckState($activePlayerId),
            ]
        );

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyTradeChanged($activePlayerId);
    }

    /**
     * Spend 1 Coin to purchase 1 Good of choice (rulebook p.8 step 3,
     * repeatable). The Good is added to the goods track (cap 5 — excess
     * wasted). Stays in the sub-state while a Coin is still held (the button
     * re-checks its gate via "tradeChanged").
     *
     * @param string $good the good to buy (wheat/wood/stone/wine/horse)
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Trade action is not the active one, if the
     *   good is unknown, or if the player holds no Coin
     */
    #[PossibleAction]
    public function actBuyGood(string $good, int $activePlayerId): void
    {
        $this->requireTradeActive();

        if (!PlayerBoard::isGood($good)) {
            throw new UserException('Unknown good');
        }
        if ($this->game->getCoins($activePlayerId) < 1) {
            throw new UserException('You need a Coin to buy a Good');
        }

        $this->game->addCoins($activePlayerId, -1);
        $this->game->addGood($activePlayerId, $good, 1);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyTradeChanged($activePlayerId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Guard: the active action (the one the turn is resolving, see
     * Game::getActiveAction) must be the Trade action. The sub-state class and
     * the active action are independent in the skeleton (a sub-state's shared
     * methods read the active action from the turn), so each Trade sub-action
     * re-checks it instead of trusting which class dispatched it.
     */
    private function requireTradeActive(): void
    {
        if ($this->game->getActiveAction() !== self::ACTION_ID) {
            throw new UserException('These sub-actions are only available during the Trade action');
        }
    }

    /**
     * The "resourcesChanged" notification (mirrors ActionStateBase::actForfeit):
     * the acting player's fresh board row, so the player board (drawn once in
     * setup()) redraws the changed resources without a page refresh.
     */
    private function notifyResourcesChanged(int $playerId): void
    {
        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('The Trade action changed the resources'),
            $this->game->playerResourceRow($playerId)
        );
    }

    /**
     * The "tradeChanged" notification: the fresh button gates (the same trade
     * fields getArgs sends — power / gained / coins / handCount, plus the
     * acting player's id), so the front end re-renders the Trade sub-state's
     * status-bar buttons after an in-state sub-action (BGA does not re-run
     * onEnteringState without a state transition).
     */
    private function notifyTradeChanged(int $playerId): void
    {
        $turn = $this->game->getCurrentTurn();
        $this->bga->notify->all(
            'tradeChanged',
            clienttranslate('The Trade action was updated'),
            [
                'playerId'  => $playerId,
                'power'     => $this->game->actionPowerOrNull($playerId, self::ACTION_ID),
                'gained'    => !empty($turn['trade_coins_gained']),
                'coins'     => $this->game->getCoins($playerId),
                'handCount' => $this->game->countHandCards($playerId),
                'subactionTaken' => $this->game->hasActionSubActionTaken(),
            ]
        );
    }
}
