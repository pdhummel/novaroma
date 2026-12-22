<?php

declare(strict_types=1);

namespace Bga\Games\NovaRoma\States;

use Bga\GameFramework\StateType;
use Bga\GameFramework\States\GameState;
use Bga\Games\NovaRoma\Game;

/**
 * Cleanup Phase (third phase of each round) — round transition (skeleton).
 *
 * The full Cleanup Phase runs seven deterministic steps (rulebook p.15):
 *   1. Determine the new first player (claimed FPT -> claimant; else clockwise).
 *   2. Favored Chariot winner; rotate the Upcoming Favored Chariot.
 *   3. Recall Patricians (clear the Forum).
 *   4. Move Artisans Production -> Available; return any over 3.
 *   5. Flip exhausted Followers.
 *   6. Refresh the Follower offer (discard leftmost, slide, refill).
 *   7. Refresh the Estate offer (Basic slide+refill; Special discard if unclaimed).
 *
 * After 5 rounds the game ends: on round 5, steps 1-2 run "as usual" and the
 * rest are skipped, proceeding to EndScore (rulebook p.16).
 *
 * This skeleton implements only the round transition (the loop-back seam): it
 * clears the Forum (step 3) and either starts the next round's Emperor Phase or,
 * after the final round, moves to EndScore. The other six steps are TODO
 * (design doc §11, step 2).
 */
class CleanupPhase extends GameState
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 30,
            type: StateType::GAME,
        );
    }

    /**
     * Cleanup Phase entry (skeleton): clear the Forum and transition to the next
     * round's Emperor Phase, or to EndScore after the final round.
     *
     * @param int $activePlayerId the active player on entry (unused)
     * @return class-string<GameState> the next state (EmperorPhase or EndScore)
     */
    function onEnteringState(int $activePlayerId)
    {
        // Step 3 (recall Patricians) — clear this round's Forum placements. The
        // full Cleanup Phase will do this as part of its seven steps.
        $this->game->resetForumPlacements();

        // Step 7 (refresh the Estate offer) — a later step: the per-turn Basic
        // offer refill already ran at the end of each turn (NextPlayer), so here
        // only the Special offer needs refreshing — a Special tile taken during the
        // round was NOT replaced until now (rulebook p.8). When the full Cleanup
        // Phase lands, call Game::refillEstateSpecialOffer() (a no-op if no Special
        // was taken) and notify "estateOfferChanged".

        $round = $this->game->getRound();
        if ($round < Game::ROUND_COUNT) {
            // Start the next round.
            $this->game->setPhase(Game::PHASE_EMPEROR);
            $this->game->setRound($round + 1);
            return EmperorPhase::class;
        }

        // After the final round (rulebook p.16: "skip the rest of the Cleanup
        // Phase and proceed to final scoring").
        // TODO: run steps 1-2 (new first player + Favored Chariot) "as usual".
        return EndScore::class;
    }
}
