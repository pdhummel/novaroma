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
 * Emperor Phase (first phase of each round).
 *
 * The first player of the round reveals the top Emperor tile and places the
 * Emperor token on one of the two Forum positions specified on that tile. This
 * is the only action available in this state. Once the Emperor is placed the
 * revealed tile is discarded (the stack shrinks by one) and the game moves on
 * to the Forum Phase.
 */
class EmperorPhase extends GameState
{
    function __construct(
        protected Game $game,
    ) {
        parent::__construct($game,
            id: 10,
            type: StateType::ACTIVE_PLAYER,
        );
    }

    /**
     * Emperor Phase arguments.
     *
     * Returns the revealed top Emperor tile and its two valid placement
     * positions in the Forum's 4x4 grid, each with board coordinates so the
     * front end can highlight them for the first player and translate a click
     * into an actPlaceEmperor call.
     */
    public function getArgs(): array
    {
        $top = $this->game->getEmperorTopTile();
        if ($top === null) {
            // No tile left to place (should not happen in the Emperor Phase).
            return [
                'topTileId' => null,
                'count'     => 0,
                'positions' => [],
            ];
        }

        // Convert each [gridX, gridY] (from the tile definition) into a board
        // position (from the Forum grid) so the front end can render it.
        $positions = [];
        foreach ($top['positions'] as $p) {
            $cell = ForumArea::emperorGridPosition((int)$p[0], (int)$p[1]);
            $positions[] = [
                'gridX' => $cell['gridX'],
                'gridY' => $cell['gridY'],
                'left'  => $cell['x'],
                'top'   => $cell['y'],
            ];
        }

        return [
            'topTileId' => $top['id'],
            'count'     => (int)$top['count'],
            'positions' => $positions,
        ];
    }

    /**
     * Player action: place the Emperor on one of the top tile's two positions.
     *
     * Called by the front end via `bgaPerformAction`. The first player of the
     * round picks the revealed top Emperor tile and places the Emperor on one of
     * its two specified Forum positions. This is the player's only action in the
     * Emperor Phase.
     *
     * @param int $gridX chosen grid column 0-3
     * @param int $gridY chosen grid row 0-3
     * @param int $activePlayerId the first player of the round
     *
     * @throws UserException
     */
    #[PossibleAction]
    public function actPlaceEmperor(int $gridX, int $gridY, int $activePlayerId)
    {
        // 1. Determine the revealed top Emperor tile (the one being placed).
        $top = $this->game->getEmperorTopTile();
        if ($top === null) {
            throw new UserException('No Emperor tile left to place');
        }
        $tileId = $top['id'];

        // 2. Validate the chosen position against the tile's two positions.
        if (!ForumArea::validateEmperorPlacement($tileId, $gridX, $gridY)) {
            throw new UserException('Invalid Emperor placement position');
        }

        // 3. Place the Emperor (persist the placement) and discard the revealed
        //    top tile (mark it revealed so the next tile surfaces and the stack
        //    shrinks by one).
        $placement = $this->game->placeEmperor($tileId, $gridX, $gridY);

        // 4. Notify all players about the placement. The notification carries the
        //    placed figure's board coordinates and the (now shorter) stack, so the
        //    front end can re-draw both live (BGA does not re-run setup on a state
        //    change). `newTop` is the next top tile after the discard (null if the
        //    stack is exhausted).
        $newTop = $this->game->getEmperorTopTile();
        $this->bga->notify->all(
            'emperorPlaced',
            clienttranslate('${player_name} places the Emperor'),
            [
                'player_id'   => $activePlayerId,
                'player_name' => $this->game->getPlayerNameById($activePlayerId),
                'emperorId'   => $placement['emperorId'],
                'gridX'       => $placement['gridX'],
                'gridY'       => $placement['gridY'],
                'left'        => $placement['left'],
                'top'         => $placement['top'],
                'stackLeft'   => $newTop === null ? null : (float)$newTop['left'],
                'stackTop'    => $newTop === null ? null : (float)$newTop['top'],
                'stackCount'  => $newTop === null ? 0 : (int)$newTop['count'],
            ]
        );

        // 5. The Emperor Phase is complete; move to the Forum Phase.
        return ForumPhase::class;
    }

    /**
     * This method is called each time it is the turn of a player who has quit the
     * game (= "zombie" player). A first player who quit still has to place the
     * Emperor, so pick a random one of the top tile's two valid positions.
     *
     * See more about Zombie Mode: https://en.doc.boardgamearena.com/Zombie_Mode
     *
     * Important: there is no current player associated to this action, so never
     * use `getCurrentPlayerId()` / `getCurrentPlayerName()`; use the $playerId
     * passed in and $this->game->getPlayerNameById($playerId) instead.
     */
    function zombie(int $playerId)
    {
        $args = $this->getArgs();
        $positions = $args['positions'];
        if (count($positions) === 0) {
            // No tile to place (defensive); end the phase.
            return ForumPhase::class;
        }
        $choice = $positions[array_rand($positions)];
        return $this->actPlaceEmperor((int)$choice['gridX'], (int)$choice['gridY'], $playerId);
    }
}
