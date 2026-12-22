<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\GameState;
use Bga\Games\NovaRoma\Game;

/**
 * Turn-end router for the Forum Phase.
 *
 * After a player ends their turn (ForumTurn::actEndTurn), this state decides
 * what happens next:
 *   - the per-turn Follower Offer refresh for the player who just finished
 *     (rulebook p.9 / design doc §7: slide the remaining offer cards left to
 *     close the gaps the Recruit draw left, then draw from the deck to fill the
 *     empty slots — a no-op when the offer is still full, i.e. no card was taken
 *     from it this turn); the other per-turn offer refreshes (Shipping / Building
 *     / Basic Estate) are not modelled yet (a later step; design doc §7);
 *   - if every player has placed all 3 Patricians this round, the Forum Phase
 *     ends and the game moves to the Cleanup Phase;
 *   - otherwise, activate the next player (clockwise) and start their turn.
 */
class NextPlayer extends GameState
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 90,
            type: StateType::GAME,
            updateGameProgression: true,
        );
    }

    /**
     * Turn-end routing.
     *
     * @param int $activePlayerId the player who just finished their turn
     * @return class-string<GameState> the next state (ForumTurn or CleanupPhase)
     */
    function onEnteringState(int $activePlayerId)
    {
        // Give a little extra time to the player who just completed a turn
        // (matches the original NextPlayer behaviour).
        $this->game->giveExtraTime($activePlayerId);

        // Per-turn Follower Offer refresh (rulebook p.9 / design doc §7): if a
        // Follower Card was taken from the offer this turn (the Recruit draw),
        // slide the remaining offer cards left to close the gaps and draw from
        // the top of the deck to fill the empty slots. It is a no-op when the
        // offer is still full (no card was taken from it this turn), so it is
        // safe to run on every turn-end. The other per-turn offer refreshes
        // (Shipping / Building / Basic Estate) are not modelled yet (a later
        // step); see the design doc §7.
        $refilled = $this->game->refillFollowerOffer();

        // Push the refilled offer to the front end only if the offer was actually
        // gapped (a card was taken this turn): BGA does not re-run setup() on a
        // state change, so the turn-end refill (which only mutates the follower_deck)
        // must be pushed via the same "recruitDeckChanged" notification a Recruit
        // sub-action uses (notif_recruitDeckChanged re-renders the offer via
        // setupFollowerOffer). A full offer is a no-op, so re-rendering it would be
        // pointless and would log a misleading "refilled" line. The player here is
        // the one who just ended their turn; their hand is already up-to-date, so
        // the notification's private part is a harmless no-op re-render for them.
        if ($refilled) {
            $this->game->notifyFollowerDeckChanged(
                $activePlayerId,
                clienttranslate('The Follower Offer was refilled'),
                clienttranslate('The Follower Offer was refilled'),
            );
        }

        // Per-turn Basic Estate Offer refill (rulebook p.8 step 3 / design doc §7):
        // if a Basic Estate Tile was taken this turn (the Upgrade action), slide the
        // remaining Basic offer tiles left to close the gap and draw a new one from
        // the top of the Basic supply stack. Like the Follower refill it is a no-op
        // when the Basic offer is still full (no Basic tile was taken this turn), so
        // it is safe to run on every turn-end; a taken Special tile is NOT replaced
        // here (rulebook p.8: "do not replace it until the Cleanup Phase") — that
        // refill is the Cleanup Phase's step 7 (a later step).
        $estateRefilled = $this->game->refillEstateBasicOffer();
        if ($estateRefilled) {
            $this->game->notifyEstateOfferChanged(
                $activePlayerId,
                clienttranslate('The Basic Estate Offer was refilled'),
            );
        }

        // End the Forum Phase once every player has placed all 3 Patricians.
        $round = $this->game->getRound();
        $placed = $this->game->countPatriciansThisRound($round);
        $needed = Game::PATRICIANS_PER_ROUND * $this->game->playerCount();
        if ($placed >= $needed) {
            return CleanupPhase::class;
        }

        // Otherwise activate the next player (clockwise) and start their turn.
        $this->game->activeNextPlayer();
        return ForumTurn::class;
    }
}
