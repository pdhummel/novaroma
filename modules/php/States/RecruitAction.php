<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\Actions\Types\JsonParam;
use Bga\GameFramework\StateType;
use Bga\GameFramework\States\PossibleAction;
use Bga\GameFramework\UserException;
use Bga\Games\NovaRoma\ActionStateBase;
use Bga\Games\NovaRoma\Game;
use Bga\Games\NovaRoma\FollowerCards;

/**
 * Recruit Action (Forum Phase) — rulebook p.9.
 *
 * The active player draws Follower Cards, may play one to their Follower Row, and
 * trims an overfull hand. The steps are (rulebook p.9):
 *   1. Draw Follower Cards into the hand equal to the action's power. They may
 *      come from the face-up Follower Offer or the face-down draw deck in any
 *      mix. The Follower Offer is NOT refilled after the draw — the per-turn
 *      refresh (p.9 / design doc §7: slide the remaining cards left, then draw
 *      from the deck to fill the empty slots) happens at the end of the turn, in
 *      NextPlayer::onEnteringState.
 *   2. Optionally play exactly 1 Follower from the hand by paying its cost, which
 *      depends on the power: power 1 → 2 Coins, power 2 → 1 Coin, power 3 → free.
 *      From the 4th Follower onward an extra +1 Influence is also paid (even when
 *      the play was otherwise free). The Follower Row holds at most 7 cards; to
 *      play an 8th the player must first discard one of their played Followers
 *      from the row (a separate sub-action, below).
 *   3. If the hand holds more than 6 cards, discard down to 6 (the excess to the
 *      shared discard pile).
 *
 * The sub-actions are (any order; each is a non-forfeit sub-action that flips the
 * Forfeit / End-Action gate via markActionSubActionPerformed):
 *   - actDrawFollowers (step 1): the player picks the specific Offer cards to take
 *     PLUS a count of cards to draw from the face-down deck; the two must sum to
 *     the power. Single-use (the per-turn `recruit_drawn` flag, like Trade's
 *     `trade_coins_gained`). If the deck cannot supply the count, the discard pile
 *     is reshuffled into a new deck first (p.9). The Follower Offer is NOT
 *     refilled here — the per-turn refresh (slide the rest left, then draw from
 *     the deck, p.9 / design doc §7) is at the end of the turn, in
 *     NextPlayer::onEnteringState.
 *   - actDiscardFollowerRow (the 8th-follower room-maker): discard one of the
 *     player's played Followers from the Follower Row to the shared discard pile
 *     (and repack the row). This is the "first perform a Follower card discard
 *     from your Follower Row" the rule requires before an 8th play.
 *   - actPlayFollower (step 2): play exactly one Follower from the hand to the row
 *     (cost by power + the 4th-onward Influence surcharge); the row must have room
 *     (< ROW_MAX). Single-use (the per-turn `recruit_played` flag, like the draw's
 *     `recruit_drawn`): rulebook p.9 step 2 is "You may play exactly 1 Follower
 *     Card", so a second play this action is rejected.
 *   - actDiscardToSix (step 3): discard the excess (handCount - HAND_MAX) from the
 *     hand to the shared discard pile (only when the hand is over the cap).
 *
 * The two completions (inherited from ActionStateBase) are mutually exclusive —
 * you may forfeit an action OR take sub-actions, not both (rulebook p.7):
 *   - Forfeit (actForfeit): +1 Coin, no powers, complete the action — available
 *     only while no sub-action above has been taken.
 *   - End Action (actFinish): mark the action performed and return to the turn —
 *     available only once at least one sub-action above has been taken.
 *
 * Front end: each sub-action is an in-state action (no state transition), so BGA
 * does not re-run onEnteringState; each therefore emits:
 *   - "recruitChanged" (every sub-action: the fresh button gates — power /
 *     handCount / rowCount / coins / influence / drawn / played /
 *     subactionTaken — so the status-bar buttons re-gate, like Trade's
 *     "tradeChanged");
 *   - "recruitDeckChanged" (every sub-action, the follower_deck changed): a PUBLIC
 *     part to all players (the public deck — offer / row / deck / discard, with
 *     every hand blanked, since the Follower Row is public but a hand is not) and
 *     a PRIVATE follow-up (notify->player) to the acting player with their own full
 *     deck (their hand face-up), so both the board and their hand popup stay
 *     current without a page refresh;
 *   - "resourcesChanged" (only actPlayFollower: the player's fresh board row, so
 *     the spent Coins / Influence redraw — mirrors actForfeit / Trade).
 *
 * All sub-actions are guarded by requireRecruitActive (the active action must be
 * the Recruit action), so they can never run under a different action sub-state.
 */
class RecruitAction extends ActionStateBase
{
    /**
     * The Recruit action id (the ForumArea action tile "action-recruit"). Used by
     * requireRecruitActive to guard the sub-actions and by the guards to resolve
     * the action's power (Game::actionPower).
     */
    public const ACTION_ID = 'action-recruit';

    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 43,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * The Recruit sub-state's front-end args: the shared action sub-state args
     * (action id / acting player / power / subactionTaken) plus the button gates:
     *   - handCount:  the cards in the acting player's hand (the "Draw" / "Play"
     *                 gates, and the "Discard to 6" gate, handCount > HAND_MAX);
     *   - rowCount:   the cards in the Follower Row (the "Play" room gate,
     *                 rowCount < ROW_MAX, and the "Discard from Row" gate, >= 1);
     *   - coins:      the acting player's Coins (the "Play" affordability gate,
     *                 by power — 2 at power 1, 1 at power 2, free at power 3);
     *   - influence:  the acting player's Influence (the "Play" affordability
     *                 gate for the +1 from the 4th Follower onward);
     *   - drawn:      whether the Follower draw (step 1) has happened yet (it is
     *                 single-use, like Trade's "gained");
     *   - played:     whether the Follower play (step 2) has happened yet (it is
     *                 single-use too — "you may play exactly 1 Follower Card",
     *                 rulebook p.9 step 2).
     *
     * @return array<string, mixed>
     */
    public function getArgs(): array
    {
        $args = parent::getArgs();
        $turn = $this->game->getCurrentTurn();
        $playerId = (int) ($turn['player_id'] ?? 0);

        $args['handCount'] = $this->game->countHandCards($playerId);
        $args['rowCount']  = $this->game->followerRowCount($playerId);
        $args['coins']     = $this->game->getCoins($playerId);
        $args['influence'] = $this->game->getInfluence($playerId);
        $args['drawn']     = !empty($turn['recruit_drawn']);
        $args['played']    = !empty($turn['recruit_played']);

        return $args;
    }

    /**
     * Draw Follower Cards into the hand equal to the action's power (rulebook
     * p.9 step 1). The player picks the specific Offer cards to take ($offerCards)
     * and a count of cards to draw from the face-down draw deck ($deckCount); the
     * two must sum to the power. The Follower Offer is NOT refilled after the draw
     * (the per-turn refresh at the end of the turn, in NextPlayer::onEnteringState, p.9 / design doc §7: slide the remaining cards left,
     * then draw from the deck to fill the empty slots — reshuffling the discard
     * first if the deck runs out). Single-use (the per-turn `recruit_drawn`
     * flag). If the deck cannot supply $deckCount, the discard pile is reshuffled
     * into a new deck first (p.9: "If you ever run out of Follower cards, shuffle
     * all the discarded Followers to form a new draw deck").
     *
     * @param array<int, string> $offerCards the specific Offer card ids (follower_id_str)
     *   to take — each must be a card currently in the Follower Offer. The front end
     *   sends them as a JSON string (#[JsonParam]); BGA decodes it to this array
     *   before the action runs, so a bare "array" parameter (unsupported by BGA's
     *   autowiring) is never needed.
     * @param int $deckCount how many cards to draw from the top of the face-down
     *   draw deck (0..power; count($offerCards) + $deckCount must equal the power)
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Recruit action is not the active one, if the
     *   draw already happened this action, if the offer+deck count does not equal
     *   the power, if any picked card is not in the offer, or if the deck (even
     *   after a reshuffle) cannot supply the count
     */
    #[PossibleAction]
    public function actDrawFollowers(#[JsonParam] array $offerCards, int $deckCount, int $activePlayerId): void
    {
        $this->requireRecruitActive();

        // Single use: the draw happens once per Recruit action (the flag lives in
        // the current turn, so it survives a mid-action page refresh).
        $turn = $this->game->getCurrentTurn();
        if (!empty($turn['recruit_drawn'])) {
            throw new UserException('You have already drawn Follower Cards this Recruit action');
        }

        $power = $this->game->actionPowerOrNull($activePlayerId, self::ACTION_ID);
        if ($power === null) {
            throw new UserException('The Recruit power cannot be determined');
        }

        // The specific offer cards the player picked (dedup + typed) and the deck
        // count; together they must be exactly the power.
        $offerCards = array_values(array_unique(array_map(
            static fn ($card): string => (string) $card,
            $offerCards
        )));
        $deckCount = max(0, (int) $deckCount);

        if (count($offerCards) + $deckCount !== $power) {
            throw new UserException(
                'You must draw exactly ' . $power . ' Follower Card' . ($power === 1 ? '' : 's') .
                ' (one per power): pick from the Offer and/or the deck'
            );
        }

        // Every picked card must be one currently in the Follower Offer (owner 0,
        // location 'offer'); the hand is private, so this is the only place the
        // offer membership is checked.
        $offerIds = $this->game->followerOfferCardIds();
        if (count(array_diff($offerCards, $offerIds)) !== 0) {
            throw new UserException('All drawn Follower Cards must be taken from the Follower Offer');
        }

        // If the deck cannot supply the count, reshuffle the discard pile into a
        // new deck first (p.9). A second check after the reshuffle fails loudly if
        // even that is short (the discard pile was empty).
        if ($deckCount > $this->game->countDeckCards()) {
            $this->game->reshuffleFollowerDeck();
        }
        if ($deckCount > $this->game->countDeckCards()) {
            throw new UserException('There are not enough Follower Cards to draw');
        }

        // Move the picked offer cards into the hand (in the order given), then
        // draw the deck count from the top of the (reshuffled if needed) deck. The
        // hand indexes stay contiguous (moveFollowerToHand assigns the next index).
        foreach ($offerCards as $id) {
            $this->game->moveFollowerToHand($activePlayerId, $id);
        }
        for ($i = 0; $i < $deckCount; $i++) {
            $this->game->drawFollowerFromDeckToHand($activePlayerId);
        }

        // The Follower Offer is NOT refilled here: the per-turn refresh (rulebook
        // p.9 / design doc §7 — slide the remaining offer cards left and draw from
        // the deck to fill the empty slots) happens at the END of the turn, in
        // NextPlayer::onEnteringState (after both actions are resolved and the turn
        // is handed off). Until then the offer keeps the gap the draw left.

        // Mark the draw done (single use) and record the (non-forfeit) sub-action.
        $turn['recruit_drawn'] = 1;
        $this->game->setCurrentTurn($turn);
        $this->game->markActionSubActionPerformed();

        $this->notifyRecruitDeckChanged($activePlayerId);
        $this->notifyRecruitChanged($activePlayerId);
    }

    /**
     * Discard one of the player's played Followers from the Follower Row to the
     * SHARED discard pile (rulebook p.9 step 2: "If you wish to play your 8th
     * Follower Card, you must first place one of your other played Followers in the
     * Follower discard pile"). This is the room-maker for an 8th: it frees one row
     * slot (and repacks the row) so a following actPlayFollower has room. The card
     * goes to the shared discard pile (it feeds the reshuffle when the deck
     * empties). Stays in the sub-state (a further play still needs the cost, and
     * the row re-checks its room gate via "recruitChanged").
     *
     * @param string $followerId the DOM id (follower_id_str) of the row card to
     *   discard — it must be in the acting player's Follower Row
     * @param int    $activePlayerId the acting player
     * @return void
     * @throws UserException if the Recruit action is not the active one, or if the
     *   card is not in the player's Follower Row
     */
    #[PossibleAction]
    public function actDiscardFollowerRow(string $followerId, int $activePlayerId): void
    {
        $this->requireRecruitActive();

        // The card must be in the acting player's Follower Row (public, so the
        // check is just a membership test).
        if (!in_array($followerId, $this->game->followerRowCardIds($activePlayerId), true)) {
            throw new UserException('That Follower is not in your Follower Row');
        }

        $this->game->discardFollowerFromRow($activePlayerId, $followerId);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyRecruitDeckChanged($activePlayerId);
        $this->notifyRecruitChanged($activePlayerId);
    }

    /**
     * Play exactly one Follower from the hand face up into the Follower Row, paying
     * the play cost (rulebook p.9 step 2): the Coins by power (2 at power 1, 1 at
     * power 2, free at power 3) plus the +1 Influence from the 4th Follower onward
     * (even when the play was otherwise free). The Follower Row must have room
     * (< ROW_MAX = 7) — to play an 8th, actDiscardFollowerRow must free a slot
     * first. Stays in the sub-state (the player may then discard down to 6, step 3,
     * or finish).
     *
     * @param string $followerId the DOM id (follower_id_str) of the hand card to
     *   play — it must be in the acting player's hand
     * @param int    $activePlayerId the acting player
     * @return void
     * @throws UserException if the Recruit action is not the active one, if a
     *   Follower has already been played this action (the play is single-use), if
     *   the card is not in the player's hand, if the Follower Row is full, or if
     *   the player cannot afford the Coins / Influence of the play
     */
    #[PossibleAction]
    public function actPlayFollower(string $followerId, int $activePlayerId): void
    {
        $this->requireRecruitActive();

        // Single use: "you may play exactly 1 Follower Card" (rulebook p.9 step 2).
        // The flag lives in the current turn, so it survives a mid-action page
        // refresh (like the draw's `recruit_drawn`).
        $turn = $this->game->getCurrentTurn();
        if (!empty($turn['recruit_played'])) {
            throw new UserException('You have already played a Follower this Recruit action');
        }

        $power = $this->game->actionPowerOrNull($activePlayerId, self::ACTION_ID);
        if ($power === null) {
            throw new UserException('The Recruit power cannot be determined');
        }

        // The card must be in the acting player's hand (private, so this is the
        // only place the membership is checked).
        if (!in_array($followerId, $this->game->followerHandCardIds($activePlayerId), true)) {
            throw new UserException('That Follower is not in your hand');
        }

        // The Follower Row must have room; an 8th requires a discard from the row
        // first (actDiscardFollowerRow).
        $rowCount = $this->game->followerRowCount($activePlayerId);
        if ($rowCount >= FollowerCards::ROW_MAX) {
            throw new UserException(
                'Your Follower Row is full; discard a played Follower from it before playing an 8th'
            );
        }

        // The play cost: Coins by power + the +1 Influence from the 4th onward
        // (FollowerCards is the single source of truth for the cost).
        $cost = FollowerCards::totalPlayCost($power, $rowCount);
        if ($this->game->getCoins($activePlayerId) < $cost['coins']) {
            throw new UserException('You cannot afford the Coins to play this Follower');
        }
        if ($this->game->getInfluence($activePlayerId) < $cost['influence']) {
            throw new UserException('You cannot afford the Influence to play this Follower (4th Follower onward)');
        }

        // Pay the cost (Coins, then the Influence surcharge), then play the card
        // (hand -> row, repacking the hand).
        $this->game->addCoins($activePlayerId, -$cost['coins']);
        if ($cost['influence'] > 0) {
            $this->game->addInfluence($activePlayerId, -$cost['influence']);
        }
        $this->game->playFollowerToRow($activePlayerId, $followerId);

        // Mark the play done (single use) so no second Follower can be played this
        // action (rulebook p.9 step 2: "you may play exactly 1 Follower Card"). The
        // flag lives in the current turn, so it survives a mid-action page refresh
        // (like the draw's `recruit_drawn`).
        $turn['recruit_played'] = 1;
        $this->game->setCurrentTurn($turn);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyResourcesChanged($activePlayerId);
        $this->notifyRecruitDeckChanged($activePlayerId);
        $this->notifyRecruitChanged($activePlayerId);
    }

    /**
     * Discard the excess Follower Cards from the hand down to HAND_MAX (6)
     * (rulebook p.9 step 3: "If you have more than 6 Follower Cards in your hand,
     * discard down to 6 by placing excess cards in the discard pile"). The player
     * chooses which to discard (to keep the best); the count must be exactly the
     * excess (handCount - HAND_MAX). The cards go to the SHARED discard pile and
     * the hand's indexes are repacked. Available only when the hand is over the cap
     * (it is not a no-op). Stays in the sub-state.
     *
     * @param array<int, string> $cards the excess card ids (follower_id_str) to
     *   discard — exactly handCount - HAND_MAX of them, all in the hand. The front
     *   end sends them as a JSON string (#[JsonParam]); BGA decodes it to this
     *   array before the action runs.
     * @param int $activePlayerId the acting player
     * @return void
     * @throws UserException if the Recruit action is not the active one, if the
     *   hand is not over the cap (nothing to discard), if the count is not exactly
     *   the excess, or if any card is not in the hand
     */
    #[PossibleAction]
    public function actDiscardToSix(#[JsonParam] array $cards, int $activePlayerId): void
    {
        $this->requireRecruitActive();

        $hand = $this->game->followerHandCardIds($activePlayerId);
        $excess = count($hand) - FollowerCards::HAND_MAX;
        if ($excess <= 0) {
            throw new UserException(
                'Your hand is at or below the cap of ' . FollowerCards::HAND_MAX . '; nothing to discard'
            );
        }

        $cards = array_values(array_unique(array_map(
            static fn ($card): string => (string) $card,
            $cards
        )));
        if (count($cards) !== $excess) {
            throw new UserException(
                'Discard exactly ' . $excess . ' Follower Card' . ($excess === 1 ? '' : 's') . ' down to ' .
                FollowerCards::HAND_MAX
            );
        }
        if (count(array_diff($cards, $hand)) !== 0) {
            throw new UserException('All discarded Follower Cards must be in your hand');
        }

        $this->game->discardFollowerCards($activePlayerId, $cards);

        // A (non-forfeit) sub-action has been taken: this flips the action's
        // Forfeit / End-Action gate (Forfeit closes, End Action opens).
        $this->game->markActionSubActionPerformed();

        $this->notifyRecruitDeckChanged($activePlayerId);
        $this->notifyRecruitChanged($activePlayerId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Guard: the active action (the one the turn is resolving, see
     * Game::getActiveAction) must be the Recruit action. The sub-state class and
     * the active action are independent in the skeleton (a sub-state's shared
     * methods read the active action from the turn), so each Recruit sub-action
     * re-checks it instead of trusting which class dispatched it.
     */
    private function requireRecruitActive(): void
    {
        if ($this->game->getActiveAction() !== self::ACTION_ID) {
            throw new UserException('These sub-actions are only available during the Recruit action');
        }
    }

    /**
     * The "resourcesChanged" notification (mirrors ActionStateBase::actForfeit):
     * the acting player's fresh board row, so the player board (drawn once in
     * setup()) redraws the spent Coins / Influence without a page refresh. Only
     * actPlayFollower changes resources.
     */
    private function notifyResourcesChanged(int $playerId): void
    {
        $this->bga->notify->all(
            'resourcesChanged',
            clienttranslate('The Recruit action changed the resources'),
            $this->game->playerResourceRow($playerId)
        );
    }

    /**
     * The "recruitChanged" notification: the fresh button gates (the same fields
     * getArgs sends — power / handCount / rowCount / coins / influence / drawn /
     * played, plus the acting player's id and the sub-action flag), so the front end
     * re-renders the Recruit sub-state's status-bar buttons after an in-state
     * sub-action (BGA does not re-run onEnteringState without a state transition).
     */
    private function notifyRecruitChanged(int $playerId): void
    {
        $turn = $this->game->getCurrentTurn();
        $this->bga->notify->all(
            'recruitChanged',
            clienttranslate('The Recruit action was updated'),
            [
                'playerId'       => $playerId,
                'power'          => $this->game->actionPowerOrNull($playerId, self::ACTION_ID),
                'handCount'      => $this->game->countHandCards($playerId),
                'rowCount'       => $this->game->followerRowCount($playerId),
                'coins'          => $this->game->getCoins($playerId),
                'influence'      => $this->game->getInfluence($playerId),
                'drawn'          => !empty($turn['recruit_drawn']),
                'played'         => !empty($turn['recruit_played']),
                'subactionTaken' => $this->game->hasActionSubActionTaken(),
            ]
        );
    }

    /**
     * The "recruitDeckChanged" notification for a Recruit sub-action (a draw, a
     * play, a row-discard or a hand-discard): the follower_deck changed. The
     * two-part payload (public to all players + a private follow-up to the acting
     * player) is built by the Table's Game::notifyFollowerDeckChanged (the single
     * source of truth), so the per-turn Follower Offer refill (NextPlayer::
     * onEnteringState) sends the identical notification with its own turn-end
     * message. See there for the payload; here only the per-draw Recruit log
     * message differs.
     */
    private function notifyRecruitDeckChanged(int $playerId): void
    {
        // The two-part payload builder lives on the Table (Game::
        // notifyFollowerDeckChanged, the single source of truth), so the per-turn
        // Follower Offer refill (NextPlayer::onEnteringState) sends the identical
        // notification with its own turn-end message. Here it is the per-draw
        // Recruit message.
        $this->game->notifyFollowerDeckChanged(
            $playerId,
            clienttranslate('${player_name} changed their Followers (Recruit)'),
            clienttranslate('You changed your Followers (Recruit)'),
        );
    }
}
