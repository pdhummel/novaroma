<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\GameState;
use Bga\Games\NovaRoma\Game;

/**
 * Forum Phase (second phase of each round) — turn-loop entry.
 *
 * The Forum Phase is where each player, starting with the round's first player
 * and going clockwise, places one Patrician and resolves the two actions it
 * unlocks (see ForumTurn). This state is the seam where the round's Forum
 * begins: it marks the phase, gives the Forum a fresh slate for the round
 * (clears the previous round's placements — the skeleton's equivalent of
 * Cleanup step 3 "recall Patricians"), activates the round's first player so the
 * clockwise turn order starts there, and hands off to the first player's turn.
 *
 * When the Forum Phase ends (every player has placed all 3 Patricians — detected
 * by NextPlayer), the game moves to the Cleanup Phase.
 */
class ForumPhase extends GameState
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 20,
            type: StateType::GAME,
        );
    }

    /**
     * Forum Phase entry: prepare the turn loop and activate the first player.
     *
     * 1. Mark the phase as "forum" (the global the front end reads).
     * 2. Fresh Forum for this round (skeleton's equivalent of Cleanup step 3
     *    "recall Patricians"; the full Cleanup Phase will also do this).
     * 3. Activate the round's first player (the First Player Token holder) so the
     *    clockwise turn order starts there; NextPlayer then cycles to the next
     *    player with activeNextPlayer().
     * 4. Hand off to the first player's turn.
     *
     * @param int $activePlayerId the active player on entry (unused; we set it)
     * @return class-string<GameState> the next state (ForumTurn)
     */
    function onEnteringState(int $activePlayerId)
    {
        // 1. Mark the phase as "forum".
        $this->game->setPhase(Game::PHASE_FORUM);

        // 2. Fresh Forum for this round.
        $this->game->resetForumPlacements();

        // 3. Activate the round's first player so the turn order starts there.
        // Use changeActivePlayer to select this *specific* player: it makes the
        // given player the active one. Do NOT use activeNextPlayer($firstPlayer)
        // here — that activates the player *after* the first player, which would
        // skip the first player and let the next player place the first
        // Patrician (the first player must place the first Patrician each round).
        $firstPlayer = (int) $this->game->getFirstPlayer();
        if ($firstPlayer > 0) {
            $this->game->gamestate->changeActivePlayer($firstPlayer);
        }

        // 4. Hand off to the first player's turn.
        return ForumTurn::class;
    }
}
