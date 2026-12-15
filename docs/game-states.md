# Nova Roma — Game State Design

Design of the BGA game-state machine for Nova Roma. This is a **design document
only** — no code is changed. It specifies every state, its type, its
responsibilities, its transitions, and the data each state needs, so the states
can be implemented one at a time against a fixed blueprint.

Source of truth for the rules: `NR_Rulebook_REV_23.8.29.pdf` (page numbers cited
below). Source of truth for existing code: `modules/php/States/*`,
`modules/php/Game.php`, `modules/php/ForumArea.php`, `modules/js/Game.js`.

---

## 1. Design principles

1. **One PHP state class per state.** Matches the existing pattern
   (`EmperorPhase`, `ForumPhase`, `ForumTurn`, `NextPlayer`, `EndScore`). Each is a
   `GameState` subclass with an `id`, a `StateType`, and (for player states)
   `#[PossibleAction]` methods.
2. **`ACTIVE_PLAYER` for any state with a player choice; `GAME` for
   orchestration / automatic steps.** The framework calls
   `onEnteringState($activePlayerId)` on every state; `GAME` states use it to run
   deterministic logic and transition, `ACTIVE_PLAYER` states present choices to
   the active player.
3. **Geometry and resources stay in `ForumArea` / `Game`.** The states are pure
   control flow. They never recompute the Forum geometry or resource rules — they
   call into `ForumArea` (geometry/sprite) and `Game` (resources, offers,
   placements). This keeps the "single source of truth" invariant the codebase
   already maintains.
4. **Variants (2-player, Solo) are conditional branches inside existing
   states, not separate state trees.** Driven by `playerCount() === 2` and
   `isSoloGame()` (the latter already exists on the Table). This keeps the
   machine DRY; the only variant-specific states are none — the branches live in
   `ForumPhase` / `ForumTurn` / `CleanupPhase` / `EndScore`.
5. **`GAME` states have no JS counterpart.** Only `ACTIVE_PLAYER` states register
   a JS class in `Game.js`. (This matches the current `Game.js`, which registers
   only `EmperorPhase`.)
6. **State `id`s are grouped by phase** so the id itself tells you where a state
   sits in the game (see §3).

---

## 2. High-level state graph

```
                         setupNewGame()
                               │
                               ▼
                  ┌────────────────────────┐
       ┌────────►│  10  EmperorPhase      │  (ACTIVE_PLAYER, first player)
       │         │  reveal top tile,      │
       │         │  place Emperor token   │
       │         └───────────┬────────────┘
       │                     │ actPlaceEmperor  ──► ForumPhase
       │                     ▼
       │         ┌────────────────────────┐
       │         │  20  ForumPhase        │  (GAME, round's Forum entry)
       │         │  activate first player │
       │         │  phase = "forum"       │
       │         └───────────┬────────────┘
       │                     │ onEnteringState  ──► ForumTurn (first player)
       │                     ▼
       │         ┌────────────────────────┐        ┌─────────────────────┐
       │         │  25  ForumTurn          │◄───────│ 40–47 <Action>State │
       │         │  (ACTIVE_PLAYER)        │  done  │  (8 states)          │
       │         │  place Patrician,       │        │  Trade/Upgrade/      │
       │         │  claim Achievement,     │        │  Petition/Recruit/   │
       │         │  perform 2 actions,     │        │  Sail/Build/Race/    │
       │         │  (forfeit/skip), end    │        │  Produce             │
       │         └───────────┬────────────┘        └─────────────────────┘
       │                     │ actEndTurn  ──► NextPlayer
       │                     ▼
       │         ┌────────────────────────┐
       │         │  90  NextPlayer         │  (GAME, turn-end router)
       │         │  per-turn offer refresh │
       │         └────┬───────────────┬────┘
       │              │ 3N not placed  │ 3N placed
       │              │ activate next  ▼
       │              │ player         ┌────────────────────────┐
       │              └──► ForumTurn   │ 30  CleanupPhase       │  (GAME)
       │                              │  7 auto steps          │
       │                              └────┬───────────┬───────┘
       │                                   │ round<5     │ round==5
       │                                   │ round++      │ (skip 3–7)
       │                                   └──────────────►└───┐
       │  (loop back)                                          │
       └──────────────────────────────────────────────────────┤
                                                               ▼
                              ┌────────────────────────┐   ┌─────────────────┐
                              │ 98  EndScore            │──►│ 99 ST_END_GAME  │
                              │  11 scoring steps       │   │ (framework)     │
                              └────────────────────────┘   └─────────────────┘

  95 GameEnd — REMOVED 2026-12-12 (was a catch-all park; see §4.8).
```

**Loop invariants.** The outer loop is `EmperorPhase → ForumPhase → (ForumTurn /
NextPlayer, 3N turns) → CleanupPhase`, repeated for `round` 1..5. After round 5,
`CleanupPhase` skips steps 3–7 and goes to `EndScore`. `ForumTurn ⇄ <Action>` is
the inner loop (a turn performs up to two actions, each a sub-state).

---

## 3. State inventory

| id | State class            | Type            | Active player            | Purpose (one line)                                              |
|----|------------------------|-----------------|--------------------------|----------------------------------------------------------------|
| 10 | `EmperorPhase`         | `ACTIVE_PLAYER` | round's first player     | Reveal top Emperor tile, place Emperor token. **(exists)**      |
| 20 | `ForumPhase`           | `GAME`          | — (sets first player)    | Round's Forum entry: set `phase="forum"`, activate first player. **(stub → entry)** |
| 25 | `ForumTurn`            | `ACTIVE_PLAYER` | current player           | One player's turn: place Patrician, claim Achievement, perform/forfeit the 2 actions, end turn. **(new)** |
| 30 | `CleanupPhase`         | `GAME`          | —                        | 7 automatic cleanup steps; advance round or end game. **(new)** |
| 40 | `TradeAction`          | `ACTIVE_PLAYER` | current player           | Gain coins, discard followers, buy goods. **(new)**             |
| 41 | `UpgradeAction`        | `ACTIVE_PLAYER` | current player           | Gain influence, spend wine, take an Estate Tile. **(new)**      |
| 42 | `PetitionAction`       | `ACTIVE_PLAYER` | current player           | Claim FPT **or** invoke any other action at a paid power. **(new)** |
| 43 | `RecruitAction`        | `ACTIVE_PLAYER` | current player           | Draw followers, play exactly 1 follower. **(new)**              |
| 44 | `SailAction`           | `ACTIVE_PLAYER` | current player           | Take a Shipping Contract, move ships. **(new)**                 |
| 45 | `BuildAction`          | `ACTIVE_PLAYER` | current player           | Take a Building Contract, place building blocks. **(new)**      |
| 46 | `RaceAction`           | `ACTIVE_PLAYER` | current player           | Advance Hippodrome tokens, pay horses, take golden-wheel reward. **(new)** |
| 47 | `ProduceAction`        | `ACTIVE_PLAYER` | current player           | Hire and/or place Artisans. **(new)**                           |
| 90 | `NextPlayer`           | `GAME`          | — (sets next player)     | Turn-end router: per-turn offer refresh, then next player or Cleanup. **(exists, repurpose)** |
| 95 | ~~`GameEnd`~~ (removed) | ~~(was `ACTIVE_PLAYER`)~~ | —                  | Removed 2026-12-12 — was a catch-all park (see §4.8).          |
| 98 | `EndScore`             | `GAME`          | —                        | 11 scoring steps → `ST_END_GAME`. **(stub → scoring)**          |
| 99 | `ST_END_GAME`          | (framework)     | —                        | Terminal. Framework constant.                                    |

**Id ranges reserved by phase** (so a new sub-state can be dropped in without
re-numbering): `10–19` Emperor, `20–29` Forum (turn) phase, `30–39` Cleanup,
`40–49` the eight actions, `90–99` turn routing / end game.

---

## 4. State-by-state design

### 4.1 `EmperorPhase` (10) — *exists, keep as-is*

- **Type:** `ACTIVE_PLAYER`. **Active player:** the round's first player.
- **Entry:** the first player (carried in from the previous `CleanupPhase`, or
  from `setupNewGame` for round 1).
- **`getArgs()` (exists):** returns the revealed top tile id, the remaining
  stack count, and the two valid board positions (with `%` coordinates).
- **`actPlaceEmperor($gridX, $gridY, $activePlayerId)` (exists):** validates the
  cell against the tile's two positions, calls `Game::placeEmperor()`, notifies,
  and **returns `ForumPhase::class`**.
- **`zombie($playerId)` (exists):** picks a random valid position.
- **Variant note (Solo):** the rules say the Solo player "always starts the
  round" and does **not** use the First Player token (p.21). `EmperorPhase`
  itself is unchanged (it only places the Emperor); the Solo change is that the
  FPT is never issued/claimed (handled in `CleanupPhase` §4.6 and `PetitionAction`
  §4.4.3).
- **Solo extra Emperor tile:** in Solo the *Forum Phase* reveals a **second**
  (and then 3rd, 4th) Emperor tile (p.22). That is handled in `ForumPhase`
  (§4.2), not here.

### 4.2 `ForumPhase` (20) — *stub → turn-loop entry*

- **Type:** `GAME`. **Active player:** none on entry; it *sets* the active player.
- **`onEnteringState($activePlayerId)`** must:
  1. Set the `phase` global to `"forum"` (the `PHASE_FORUM` constant already
     exists in `Game.php`).
  2. **Activate the round's first player** so the turn order starts there
     (BGA's `activeNextPlayer()` then cycles clockwise = ascending `player_id`,
     wrapping — which is the rules' "clockwise", p.7). *See "To verify" §10
     for the exact BGA call to activate a specific player.*
  3. **Solo only:** before the first Patrician, reveal the **2nd Emperor tile**
     and place **2 Legionnaires** on the two shaded spaces of that tile (p.22).
     See §8.
  4. **Return `ForumTurn::class`** (first player's turn).
- **Why a `GAME` state (not folding into `EmperorPhase`/`ForumTurn`):** it is the
  single, clean seam where the round's Forum begins and where the (variant-aware)
  "activate first player" happens. Keeping it separate makes the round loop
  `EmperorPhase → ForumPhase → … → CleanupPhase → (EmperorPhase | EndScore)`
  explicit and testable.

### 4.3 `ForumTurn` (25) — *new, the heart of the game*

- **Type:** `ACTIVE_PLAYER`. **Active player:** the current player.
- **Responsibility:** one player's single turn in the Forum. Per p.7, a turn is:
  place **one** Patrician on an unoccupied Forum cell; that Patrician grants the
  **two** actions at the end of its column and row (any order, each fully
  resolved before the next, each may be partial or **forfeited** for 1 coin);
  claim **one** Achievement (before or after the Patrician); optionally activate
  Followers during the actions.
- **Turn bookkeeping** lives in the `forum_turn` table (§6) so the progress
  survives the trip through the action sub-states (BGA state args do **not**
  persist across `setState` calls — a state's args are only visible inside it and
  via `onStateTransition`'s `fromArgs`/`toArgs`).
- **`getArgs()`** returns, for the active player:
  - the list of unoccupied Forum cells (from `forum_placement` this round),
  - the Patrician's cell + the two action ids + their computed power (if already
    placed; else `null`),
  - the status of each of the two actions (`pending` / `performed` / `forfeited`),
  - whether an Achievement has been claimed this turn,
  - (2P) whether a Legionnaire still needs placing (after 1st / after 2nd
    Patrician).
- **`onEnteringState($activePlayerId)`:** reads/creates this turn's `forum_turn`
  row; sets up the UI (which is the JS `ForumTurn` class' job).
- **`#[PossibleAction]` methods:**
  - `actPlacePatrician($col, $row)` — place the Patrician on cell `(col, row)`.
    Computes and stores the two resulting actions (column-action = action in
    slot `col`, top row; row-action = action in slot `4+row`, right column) and
    their power (§5). Records the placement in `forum_placement`
    (`kind = patrician`). **Then (2P only):** require
    `actPlaceLegionnaire` for the 1st and 2nd Patrician (see §8).
  - `actPlaceLegionnaire($col, $row)` — **2P only.** Place a Legionnaire on an
    unoccupied cell (blocks it, gives no power). Recorded in `forum_placement`
    (`kind = legionnaire`).
  - `actClaimAchievement($mosaicCell)` — claim 1 Achievement (only once per
    turn; before or after the Patrician). Resolves instant rewards (row/column/
    diagonal completion, top-row bonuses). Marks `achievement_claimed = 1`.
    (Detailed Achievement logic is part of the broader build; the state just
    owns the *timing* — one claim per turn, either order.)
  - `actPerformAction($actionId, …)` — enter the corresponding `<Action>State`
    (40–47). Only legal for the two actions this Patrician unlocked, and only
    once each. Passes the action's power (and the `petition` flag if reached via
    `PetitionAction`) as state args. The action is **not** resolved here — the
    sub-state resolves it (Finish or Forfeit); see §4.4.
  - `actEndTurn()` — legal only after the Patrician is placed **and** both
    actions are `performed` or `forfeited`. Cleans up the `forum_turn` row and
    **returns `NextPlayer::class`**.
- **Forfeit:** forfeiting an action is **not** a turn-level action; it is an
  always-available sub-action of each action sub-state (see §4.4 — `actForfeit`),
  which gains 1 coin (no Followers/powers), marks the action `forfeited`, and
  returns to `ForumTurn`.
- **Exit:** `actEndTurn → NextPlayer`. Each `actPerformAction → <Action>State`;
  each `<Action>State` returns to `ForumTurn` with that action marked `performed`
  (Finish) or `forfeited` (Forfeit).

### 4.4 The eight action states (40–47)

Common contract for all eight:
- **Type:** `ACTIVE_PLAYER`, active player = the current player.
- **Entry args:** `{ actionId, power, petition: bool, petitionPower?: int }`.
  `power` is the computed action power (§5). `petition = true` when the action
  was invoked through `PetitionAction` — in that case **only** Followers with a
  Petition-related ability (Priestess, Singer, Oracle) may be activated (p.9).
- **`onEnteringState`:** resolves the **mandatory** first step (if any) and
  presents the optional sub-choices as `#[PossibleAction]` methods.
- **Exit:** **return `ForumTurn::class`** (the turn marks the action
  `performed` and offers the remaining action / `actEndTurn`). If the action was
  reached via `PetitionAction`, it returns to `PetitionAction` instead (see
  §4.4.3) so the petition's "other action" completes before the turn continues.
- **Forfeit / partial:** a player may perform a *partial* action (skip optional
  steps) by simply not taking the optional sub-actions and finishing early
  (`actFinish`). *Forfeiting* (the whole action, +1 coin, no powers) is an
  **always-available sub-action of every action sub-state** — `actForfeit`, a
  `#[PossibleAction]` on `ActionStateBase` inherited by all eight — not a
  turn-level action. `actForfeit` gains 1 coin (no Followers/powers), marks the
  action `forfeited`, clears the active action, and returns `ForumTurn`.
  **Skeleton UI:** each action sub-state renders only the always-available
  **Forfeit** control, in the top status bar (like `ForumTurn`'s "Perform"
  buttons — `statusBar.addActionButton`, not an in-game bar). The **Finish**
  control (`actFinish`) is kept as a building block for the real action logic but
  is not rendered yet.
- **Redrawing the board after a resource change:** BGA does **not** re-run
  `setup()` on a state change, and the player board (with its resource overlays)
  is drawn once in `setup()`. So a resource change must be re-drawn by a
  notification: `actForfeit` emits `resourcesChanged` carrying the player's fresh
  board row (`Game::playerResourceRow`, the same columns `getAllDatas` sends), and
  the front end's `notif_resourcesChanged` merges it into `gamedatas` and rebuilds
  that player's board in place (so the +1 Coin is visible without a page refresh).
  Every later action that changes resources (Trade, Produce, ...) should emit the
  same notification.

Each action's steps (from pp.8–13, summary card p.24):

#### 4.4.1 `TradeAction` (40)
- **Mandatory (on enter):** gain `power` coins.
- **Optional sub-actions (any order, any count):**
  - `actDiscardFollowers($count)` — discard Followers from hand for +1 coin per
    2 discarded → discard pile.
  - `actBuyGood($good, $count)` — spend coins (1 coin = 1 good of choice) into
    the goods track (cap 5; excess wasted).
- **Finish:** `actFinishTrade → ForumTurn`.
- No per-turn offer refresh (Trade touches no offer).

#### 4.4.2 `UpgradeAction` (41)
- **Mandatory (on enter):** gain `power` influence; over 8 → +1 coin each (p.8).
- **Optional sub-actions:**
  - `actSpendWine($count)` — 1 wine → +1 influence.
  - `actTakeEstateTile($tileId, $targetSlot, $cost)` — take 1 tile from the
    Upgrade offer (pay free / 1 coin / 1 wine); place in the Production Area,
    empty or **replace** an existing tile (replaced tile discarded). At most one
    per action. Records whether it was a Basic or Special tile (drives the
    turn-end refresh — Basic slides, Special waits for Cleanup, p.8).
- **Finish:** `actFinishUpgrade → ForumTurn`.
- **Per-turn refresh (deferred to `NextPlayer`):** if a **Basic** tile was taken,
  slide + refill the Basic offer at turn end (§7).

#### 4.4.3 `PetitionAction` (42) — *the nested action*
- **On enter:** determine Petition power `p` (§5).
- **Sub-actions (choose one path):**
  - `actClaimFirstPlayerToken()` — spend **2 influence** to claim the FPT, if it
    is unclaimed this round **and** the player is not the round's starter on their
    first turn (p.9). (Solo: never — no FPT.)
  - `actPerformActionViaPetition($actionId, $influencePaid)` — pay `influencePaid`
    influence (1..p) to perform **one** of the other seven actions at power =
    `influencePaid`. Transitions to that `<Action>State` with `petition = true`
    (restricting Followers to Priestess/Singer/Oracle). When that action returns,
    **PetitionAction is the target** (not `ForumTurn`), marks Petition
    `performed`, and returns `ForumTurn`.
- **Finish:** `actFinishPetition → ForumTurn` (e.g. after only claiming the FPT,
  or forfeiting the petition).

#### 4.4.4 `RecruitAction` (43)
- **Sub-actions:**
  - `actDrawFollowers($fromOffer, $fromDeck)` — draw `power` Followers from the
    offer and/or deck in any mix (counts must sum to `power`). **Do not** replace
    taken cards yet (refresh is at turn end, p.9).
  - `actPlayFollower($followerId)` — play **exactly one** Follower from hand
    (cost by power: p1 → 2 coins, p2 → 1 coin, p3 → free; **+1 influence** from
    the 4th Follower onward, even if free). Max 7 in the Follower Row (8th
    requires discarding one played Follower).
  - (Hand cap: if >6 in hand after drawing, discard down to 6 — can be automatic
    at finish.)
- **Finish:** `actFinishRecruit → ForumTurn`.
- **Per-turn refresh (deferred to `NextPlayer`):** slide + refill the Follower
  offer at turn end (§7).

#### 4.4.5 `SailAction` (44)
- **On enter:** present the accessible Shipping Contracts by power (p1 → 2
  leftmost, p2 → 3, p3 → all, p.10).
- **Sub-actions:**
  - `actTakeContract($contractId)` — take 1 contract, immediately pay its goods
    and/or coins; place it under the player's Mosaic Board.
  - `actMoveShips($moves)` — `power` sails, split across the 2 ships, along one
    or both routes, **no backwards**; collect Harbor rewards entering/passing;
    Victory Ports score 14 / 12 / 10 by order of arrival. May complete a contract
    **without** sailing (p.10).
- **Finish:** `actFinishSail → ForumTurn`.
- **Per-turn refresh (deferred to `NextPlayer`):** slide + refill the Shipping
  Contract offer at turn end (§7).

#### 4.4.6 `BuildAction` (45)
- **On enter:** present the accessible Building Contracts by power (p1 → 2
  leftmost, p2 → 3, p3 → all, p.11).
- **Sub-actions:**
  - `actTakeContract($contractId)` — take 1 contract, pay goods/coins; some
    contracts require **1 Artisan from the Available area** (not the Production
    Area).
  - `actPlaceBuilding($zone, $blocks)` — place your-color blocks matching the
    contract's shape/size in a zone by power (p1 → A, p2 → A/B, p3 → A/B/C);
    rotate/flip; unoccupied spaces only; may not cover a Building Reward Token;
    if a Reward Token becomes fully surrounded (orthogonal + diagonal) by blocks,
    all adjacent players collect its reward. May complete a contract **without**
    placing (p.11).
- **Finish:** `actFinishBuild → ForumTurn`.
- **Per-turn refresh (deferred to `NextPlayer`):** slide + refill the Building
  Contract offer at turn end (§7).

#### 4.4.7 `RaceAction` (46)
- **Sub-actions:**
  - `actAdvanceTokens($moves)` — advance Hippodrome tokens `power` spaces across
    the 3 tracks (split; stack on occupied). **Line crossing:** crossing a line
    costs the horses shown; if unaffordable, the token may not cross (p.12).
  - `actDiscardArtisanForBonus($track)` — discard 1 Artisan (Available) for +1
    space on a track (becomes a charioteer).
  - `actCollectGoldenWheel($choice)` — each crossing onto a golden-wheel space:
    take 1 set-aside Achievement token **or** +1 influence.
- **Finish:** `actFinishRace → ForumTurn`.
- No offer refresh.

#### 4.4.8 `ProduceAction` (47)
- **On enter:** nothing mandatory; `power` = the number of hires/placements
  allowed (each at most once, any order, p.13).
- **Sub-actions (up to `power` total):**
  - `actHireArtisan()` — hire 1 Artisan (cost 1 wheat) into the Available area.
  - `actPlaceArtisan($slot)` — place 1 Artisan in the Production Area; immediately
    collect the goods in that row and column, **+1 of each good for every other
    Artisan already in that row/column**, plus the Estate-tile reward if placed on
    one.
- **Finish:** `actFinishProduce → ForumTurn`.
- No offer refresh.

### 4.5 `NextPlayer` (90) — *exists, repurpose as turn-end router*

- **Type:** `GAME`.
- **`onEnteringState($activePlayerId)`:**
  1. **Per-turn offer refreshes** for the player who just finished (read the
     `forum_turn` row to see which offers were touched): Follower offer (Recruit),
     Shipping Contract offer (Sail), Building Contract offer (Build), Basic Estate
     offer (Upgrade — only if a Basic tile was taken). See §7.
  2. **Check round completion:** count Patrician placements this round
     (`forum_placement` where `kind = patrician`). If **all `3 × playerCount`**
     are placed → **return `CleanupPhase::class`**.
  3. Otherwise **activate the next player** (`activeNextPlayer()`) and **return
     `ForumTurn::class`**.
- The existing body (`activeNextPlayer()` + `giveExtraTime()`, returning
  `ForumPhase`) is replaced by the above. The `updateGameProgression: true`
  flag stays (good place to report progress from the turn count).

### 4.6 `CleanupPhase` (30) — *new*

- **Type:** `GAME`. Runs the 7 deterministic steps (p.15). No player choices, so
  a single `GAME` state executes all steps in `onEnteringState` (optionally split
  into 7 tiny helper methods, or into 7 sub-states if finer-grained live
  notifications are wanted — recommended: one state, seven private helpers, one
  `notify` per step for readability).
- **`onEnteringState`:**
  1. **New first player** — if the FPT was claimed this round, the claimant flips
     it and becomes first player; else pass clockwise. Set `first_player`.
     **(Solo: no FPT — the player always starts; skip this / keep the solo
     player as first.)**
  2. **Favored Chariot** — furthest on the Favored Chariot track wins the Chariot
     Token (tie → bottom of stack); move the Upcoming Favored Chariot into the
     Favored space and reveal the next Upcoming from the stack.
     **(2P: must also beat the non-player token; if the non-player token is
     furthest, no one gets the Chariot. Solo: must beat the AI token; if the AI
     is further, the AI gets it — and advancing a Favored Chariot also advances
     the AI Hippodrome token 1 space on that track.)**
  3. **Recall Patricians** — clear this round's `forum_placement`
     (`kind = patrician`); set each player's `player_patricians` back to 3.
     **(2P: also recall all Legionnaires. Solo: remove all Legionnaires.)**
  4. **Artisans** — move Artisans from the Production Area to the Available
     area; return any over 3 to the general supply (`player_artisans` capped at 3).
  5. **Flip exhausted Followers** ready for the next round.
  6. **Refresh Follower offer** — discard the leftmost, slide the rest left,
     refill from the top of the draw deck (p.15 step 6; distinct from the
     per-turn Recruit refresh in §7).
  7. **Refresh Estate offer** — discard the leftmost **Basic** tile, slide,
     refill from the Basic stack; if the **Special** tile was unclaimed, discard
     it and refill from the Special stack (p.15 step 7).
  - **Round transition:** if `round < 5`, set `round++` and **return
    `EmperorPhase::class`**. If `round == 5`, **skip steps 3–7** (p.16:
    "skip the rest of the Cleanup Phase") and **return `EndScore::class`**.

### 4.7 `EndScore` (98) — *stub → the 11 scoring steps*

- **Type:** `GAME`.
- **`onEnteringState`:** compute VP for all 11 steps (p.16), accumulate into each
  player's `player_score`, then **return `ST_END_GAME` (99)** — exactly as the
  current stub already does (`return ST_END_GAME;`), but now after scoring.
- **The 11 steps (compute in order; live notifications per step for clarity):**
  1. **Sailing** — both ships; VP for the furthest Port/Harbor each reached/passed.
  2. **Building Contracts** — sum of VP on the player's completed contracts.
  3. **Building Zone majorities** — Zones A/B/C; most blocks → highest VP, 2nd →
     next, others with ≥1 → lowest; ties share the position's points; **(2P:
     count neutral blocks).**
  4. **Chariot Tokens** — 3 VP each.
  5. **Hippodrome finishes** — 5 VP each token at a track's end.
  6. **End-game Follower cards** — VP per the End-Game Follower cards in the
     Follower Row (the 13 scoring followers; once-per-round and permanent
     followers score 0).
  7. **Animal Estate Tiles** — 1/2/3 → 2/5/9 VP, multiple sets allowed.
  8. **Mosaic** — top row 2 / middle 3 / bottom 5 VP each, plus row/column/
     diagonal completion bonuses. **(Solo: the AI also scores empty Mosaic spaces
     at base value.)**
  9. **Goods + Coins ÷ 4** (floor).
  10. **Influence + Artisans ÷ 2** (floor).
  11. **FPT** — 2 VP if held.
  - **Tie-break:** most remaining Influence, then the youngest player (p.16).
    **(Solo: compare the player's total to the AI's 20 / 30 / 40 target — no
    tie-break.)**

### 4.8 `GameEnd` (95) / `ST_END_GAME` (99)

- `ST_END_GAME` (99) is the framework's terminal state; `EndScore` returns it.
- **`GameEnd` (95) was removed (2026-12-12).** It was the original "catch-all
  park": an `ACTIVE_PLAYER` state whose `onEnteringState` returned nothing, so the
  game rested there with no crash (a `GAME` state returning nothing is a terminal
  node, which the framework rejects unless it is `ST_END_GAME`). Once the skeleton
  gave every state a real transition (`ForumPhase → ForumTurn → … → CleanupPhase →
  EmperorPhase | EndScore`), nothing pointed at it, and — being `ACTIVE_PLAYER`
  with no `zombie()` — it broke `createGame` ("A zombie function is needed"). It is
  deleted; the framework terminal `ST_END_GAME` (99) is the only end node, and an
  unimplemented next state now returns a concrete stub state (one that transitions)
  rather than a dead-end park.

---

## 5. Power calculation (the one formula every action uses)

A Patrician placed at cell `(col, row)` of the 4×4 inner Forum unlocks exactly
two actions (p.7, "actions at the end of that row and column"):

- **Column-action** = the action tile in **slot `col`** (the top row, slots
  0–3). It governs **column `col`**.
- **Row-action** = the action tile in **slot `4 + row`** (the right column,
  slots 4–7). It governs **row `row`**.

This follows directly from `ForumArea`: slots 0–3 are the top row (column 0–3)
and slots 4–7 are the right column (row 0–3); `ForumArea::emperorGridPosition`
already maps a `(gridX, gridY)` cell to share its `x` with `SLOTS[gridX]` (top
row) and its `y` with `SLOTS[gridY+4]` (right column). The action id for a slot
comes from the `forum_action` table (slot → action, randomised at setup).

For an action governing line `L` (a column or a row):

```
power = min(3,
      (number of THIS player's Patricians in line L this round)
    + (Emperor token in line L this round ? 1 : 0)
    + (sum of active Followers' power bonuses for THIS action)
)
```

- Cap at 3; excess is wasted (p.7).
- The Emperor's line comes from `emperor_placement` for the current round
  (already persisted by `EmperorPhase`/`Game::placeEmperor`).
- The Patrician count comes from `forum_placement` this round
  (`WHERE player_id = me AND kind = patrician AND (col = L OR row = L)` as
  appropriate — column-action counts `col = L`, row-action counts `row = L`).
- Follower bonuses are added by the relevant `<Action>State` (or by a shared
  helper) from the player's Follower Row, respecting the `petition` restriction
  (only Priestess/Singer/Oracle via `PetitionAction`).

*Worked check (p.7 example):* first Patrician at `(c, r)`, Emperor in column `c`
→ Sail (column `c`) power = 1 Patrician + 1 Emperor = **2**; Upgrade (row `r`)
power = 1 Patrician + 0 = **1**. Second Patrician also in column `c` → Sail power
= 2 Patricians + 1 Emperor = **3**. ✓

---

## 6. Data model

### 6.1 Global vars (extend the existing `$this->bga->globals` store)

Existing: `round` (1–5), `phase` (`emperor` / `forum` / `cleanup`),
`first_player`. **Add:**

| key | type | meaning |
|-----|------|---------|
| `patricians_placed_this_round` | int (0 .. 3×players) | convenience counter; also derivable from `forum_placement`. Cleared each round. |
| `petition_active` | bool | set while an action is running inside `PetitionAction`; restricts Followers. |
| (optional) `fpt_claimed_this_round` | int (player id or 0) | who claimed the FPT this round (Cleanup step 1 reads it). |

(All can also be stored in the `forum_turn` table / `forum_placement`; the
`globals` keys above are the minimal set the *states* need across `setState`
boundaries.)

### 6.2 New tables (for the states to operate on)

These support the turn and the Forum. The **offer/contract/Achievement/
Hippodrome/ship/Mosaic** tables are part of the broader (not-yet-built)
build — see the project memory — and are listed here only where a state depends
on them.

> **Estate tile grid (built).** The per-player 3x3 Estate grid (the Production
> Area) is now modelled: `PlayerBoard` (single source of truth for the grid
> geometry/labels and the goods/influence/Artisan caps) and the `estate_tile`
> table (one row per placed tile). The Estate-tile *mechanics* (tile types,
> effects, sprite) are still a later step; see §6.3.

**`forum_placement`** — durable board state for the current round (one row per
placed Patrician or Legionnaire; cleared/recalled in `CleanupPhase` step 3).
Also the occupancy source (a cell is occupied if it has a row) and the Patrician
count source for §5.

```
forum_placement (
  id            INT AUTO_INCREMENT PK,
  round         TINYINT,
  player_id     INT,                -- owner of the piece
  col           TINYINT,            -- 0-3 (Forum grid column)
  row           TINYINT,            -- 0-3 (Forum grid row)
  kind          TINYINT,            -- 1 = patrician, 2 = legionnaire (2P/Solo)
  placed_order  SMALLINT,           -- 1..(3×players) among patricians this round
  UNIQUE (round, col, row)          -- a cell holds at most one piece
)
```
*(GOTCHA carried from the codebase: no `;` may appear inside `--` comments or
`COMMENT` strings — BGA splits `dbmodel.sql` on `;`. Use `.` / `,` in prose.)*

**`forum_turn`** — the in-progress turn for the active player (one active row at
a time; created on `ForumTurn` entry, read/updated through the action sub-states,
cleared on `actEndTurn`). Needed because BGA state args do not persist across
`setState`.

```
forum_turn (
  id                 INT AUTO_INCREMENT PK,
  round              TINYINT,
  player_id          INT,
  patrician_col      TINYINT NULL,   -- NULL until the Patrician is placed
  patrician_row      TINYINT NULL,
  col_action_id_str  VARCHAR(32) NULL,
  col_action_status  TINYINT NULL,   -- 0 pending, 1 performed, 2 forfeited
  row_action_id_str  VARCHAR(32) NULL,
  row_action_status  TINYINT NULL,
  achievement_claimed TINYINT DEFAULT 0,
  legionnaire_placed  TINYINT DEFAULT 0  -- 2P only: 0/1/2
)
```

*(Alternative:* store the in-progress turn in the `globals` store as a single
JSON blob `current_turn` instead of a table. The table is recommended for
testability and because it is read/written across `setState` boundaries.)*

### 6.3 Existing tables the states reuse (no change)

`forum_action` (slot → action, randomised at setup — source for "which action
governs a line"), `emperor_stack` / `emperor_placement` (Emperor, already
wired), `player` (the 9 resource columns already added: 5 goods, coins,
influence, artisans, patricians).

`estate_tile` (the 3x3 Estate grid on each player's board — built): one row per
placed tile, `player_id` + `grid_x`/`grid_y` (column 0-2 = stone/wood/wheat, row
0-2 = coin/wine/horse) + `tile_id_str`/`tile_name` + `facing` (0 up / 1 down).
Backed by `Game::getEstateGrid` / `getEstateGridState` / `placeEstateTile` /
`removeEstateTile` / `replaceEstateTile` and the capped resource helpers
(`getGood`/`setGood`/`addGood`, `getInfluence`/`setInfluence`/`addInfluence`
with the over-8→coins rule, `getArtisans`/`setArtisans`/`addArtisans`). The
`player` resource columns are the goods/influence/Artisan trackers of the same
board; caps and grid geometry live in `PlayerBoard` (single source of truth).
Exposed to the front end via `gamedatas.estateGrids` (keyed by player id).

---

## 7. Offer refreshes — two distinct points

The rules have **two** refresh points; the states must not conflate them.

**Per-turn (at the end of the player's Forum turn → `NextPlayer`, §4.5):**
refresh only the offer(s) the player actually touched, sliding left and refilling
from the top:
- Recruit → Follower offer (p.9: "at the end of your turn").
- Sail → Shipping Contract offer (p.10).
- Build → Building Contract offer (p.11).
- Upgrade → **Basic** Estate offer, **only if a Basic tile was taken** (p.8; a
  Special tile is *not* replaced until Cleanup).

**Per-round (in `CleanupPhase`, §4.6, steps 6–7):**
- Follower offer: discard the **leftmost**, slide, refill (p.15 step 6).
- Estate offer: discard the leftmost **Basic** tile, slide, refill; discard an
  unclaimed **Special** tile and refill from the Special stack (p.15 step 7).

`NextPlayer` reads the `forum_turn` row to know which offers to refresh; the
per-round refresh is unconditional in `CleanupPhase`.

---

## 8. Variants (2-player and Solo)

Both are **conditional branches inside the existing states** (no extra state
classes), selected by `playerCount() === 2` and `isSoloGame()`.

### 8.1 Two-player (p.15)
- **Setup:** non-player (neutral) building blocks in Zones A/B/C; non-player
  Hippodrome tokens on the 4th space of each track; each player 2 Legionnaires.
  (Setup is a `Game.php`/`setupNewGame` concern, not a state.)
- **`ForumTurn`:** after the player's **1st** Patrician require
  `actPlaceLegionnaire` (1 Legionnaire, blocking); after the **2nd**, require the
  last Legionnaire. Legionnaires give **no power** and only block. (3rd Patrician
  places no Legionnaire.)
- **`CleanupPhase` step 3:** recall all Patricians **and** Legionnaires.
- **`CleanupPhase` step 2 (Chariot):** the winner must be further than **both**
  the opponent and the non-player token; if the non-player token is furthest, no
  Chariot is awarded.
- **`EndScore` step 3 (Zone majorities):** count the neutral blocks.

### 8.2 Solo (pp.21–23)
- **Setup:** AI color; AI ships on the 3-VP harbor spaces; AI building blocks in
  the zones; AI Hippodrome tokens on the 3rd space of each track (+1 on the
  Favored track); 6 Legionnaires; AI scoring token at 20 / 30 / 40 (easy / normal
  / hard); the AI uses **no** Estate/Mosaic board; **all 8 Emperor tiles** are
  used and reshuffled when exhausted (already handled by
  `Game::startingEmperorStackSize` / `isSoloGame`).
- **`EmperorPhase`:** unchanged (place the Emperor). No FPT is issued.
- **`ForumPhase` (and each `ForumTurn`):** before **each** of the 3 Patrician
  placements, reveal an **additional** Emperor tile and place **2 Legionnaires**
  on its two shaded spaces (p.22) → 4 Emperor reveals / round, 6 Legionnaires
  total. If a Legionnaire's space is occupied, skip it and **advance the AI VP
  token 1 space**. (This is the one place the Solo variant changes the turn flow;
  implement as a Solo branch in `ForumPhase`/`ForumTurn` entry.)
- **`CleanupPhase`:** recall Patricians; remove all Legionnaires; Chariot vs the
  AI token (AI wins if further — and awarding a Favored Chariot also advances the
  AI Hippodrome token 1 space on that track); the AI ignores horse/sail costs and
  rewards; at round end also advance each AI ship to the next harbor and refresh
  the Shipping/Building offers (keeping discarded contracts in a separate stack
  for scoring).
- **`EndScore`:** AI scores its ships, the 5 discarded Building Contracts, zone
  majorities (**AI wins all ties**), Chariot tokens (3 VP each), Hippodrome
  finishes (5 VP for each AI token further than the player's on a track), and
  **empty Mosaic spaces at base value**; the player wins if their total exceeds
  the AI target (20 / 30 / 40). No tie-break.

---

## 9. Front-end (JS) state registration

Per the codebase convention, **only `ACTIVE_PLAYER` states get a JS class**
registered in `Game.js`'s constructor (the current file registers only
`EmperorPhase`). **`GAME` states have no JS counterpart.**

| State | JS class in `Game.js`? | Notes |
|-------|------------------------|-------|
| `EmperorPhase` (10) | **yes** (exists) | keep |
| `ForumPhase` (20) | no | `GAME` |
| `ForumTurn` (25) | **yes** (new) | render the Forum cells, Patrician placement, the 2 action buttons, Achievement, end-turn |
| `Trade/Upgrade/Petition/Recruit/Sail/Build/Race/Produce` (40–47) | **yes** (new ×8) | one class each; render that action's sub-choices |
| `NextPlayer` (90) | no | `GAME` (optionally a status line) |
| `CleanupPhase` (30) | no | `GAME` (optionally a status/animation line) |
| `EndScore` (98) | no | `GAME` (optionally a score-reveal line) |

Each new JS state class follows the `EmperorPhase` template: a constructor
`constructor(game, bga)`, `onEnteringState(args, isCurrentPlayerActive)`,
`onLeavingState(...)`, and click handlers that call
`this.bga.actions.performAction('<actName>', { … })`.

---

## 10. Open questions / to verify

1. **BGA API to activate a *specific* player** at `ForumPhase` entry (so the
   turn order starts at the round's first player). Candidates:
   `activeNextPlayer($firstPlayerId)` vs a dedicated `activePlayer(...)`. The
   exact signature must be confirmed against the framework (not available locally;
   it lives on the BGA Studio server). *Does not block the design.*
2. **`forum_turn` as a table vs. a `globals` JSON blob** — both work; the table
   is recommended (§6.2). Confirm the preference before implementing.
3. **Per-turn vs per-round Follower/Estate refresh** — confirmed distinct (p.9–11
   vs p.15 steps 6–7); just a reminder that both must be implemented (§7).
4. **Petition return target** — an action invoked via Petition must return to
   `PetitionAction`, not `ForumTurn`, so the petition is marked performed first
   (§4.4.3). Confirm this is the desired UX (the player sees "Petition → Trade"
   rather than "Trade" directly).
5. **`GameEnd` (95) fate — RESOLVED (2026-12-12): deleted.** No state routed to
   it, and its `ACTIVE_PLAYER`-without-`zombie()` form broke `createGame` (see §4.8).
6. **2P/Solo board coordinates** — the neutral blocks, non-player Hippodrome
   tokens, and AI piece placements need board `%` coordinates (a
   `ForumArea`/board-class concern, not a state concern).
7. **Follower ability data** — the 40 Followers' abilities (power bonuses,
   resource/reward, end-game scoring, once-per-round vs permanent, Petition-only)
   need a data table/constant (broader build, not states). The `petition`
   restriction in §4.4.3 depends on flagging Priestess/Singer/Oracle.

---

## 11. Implementation roadmap (suggested order)

Each step is independently testable and leaves the game runnable: an unimplemented
next state returns a concrete stub state (one that transitions, e.g. an action
stub returns `ForumTurn`), never a terminal non-`ST_END_GAME` node. (The old
`GameEnd::class` placeholder convention was removed with `GameEnd` — see §4.8.)

1. **`ForumPhase` → `ForumTurn` entry + turn loop + `NextPlayer`** (the
   orchestration skeleton: `Emperor → Forum → (turn × 3N) → Cleanup → next
   round`). Stub the 8 actions (each action state just `return ForumTurn`).
2. **`CleanupPhase`** (7 steps, round transition) → the full 5-round loop runs
   with stubbed actions.
3. **`EndScore`** (11 steps + tie-break) → a complete (but action-free) game
   plays through to `ST_END_GAME`.
4. **The 8 action states**, simplest first: `Trade`, `Upgrade`, `Produce`, then
   `Recruit`, `Race`, `Sail`, `Build`, and finally `Petition` (the nested one).
5. **`forum_turn` / `forum_placement`** tables + the §5 power helper, wired into
   `ForumTurn` and the action states.
6. **Per-turn refreshes** in `NextPlayer`; **per-round refreshes** in
   `CleanupPhase`.
7. **Variants** (2P Legionnaires/neutral blocks; Solo AI flow) as branches in
   `ForumPhase` / `ForumTurn` / `CleanupPhase` / `EndScore`.
8. **JS classes** for `ForumTurn` and the 8 actions, registered in `Game.js`.

---

### Appendix A — transition table (compact)

| From | Trigger | To |
|------|---------|----|
| `setupNewGame` | — | `EmperorPhase` (10) |
| `EmperorPhase` | `actPlaceEmperor` | `ForumPhase` (20) |
| `ForumPhase` | `onEnteringState` | `ForumTurn` (25) [first player] |
| `ForumTurn` | `actPerformAction($id)` | `<Action>State` (40–47) |
| `ForumTurn` | `actClaimAchievement` / `actPlacePatrician` / `actPlaceLegionnaire` | `ForumTurn` (25) [stay] |
| `ForumTurn` | `actEndTurn` | `NextPlayer` (90) |
| `<Action>State` | `actFinish` / `actForfeit` | `ForumTurn` (25) — or `PetitionAction` (42) if `petition` |
| `PetitionAction` | `actPerformActionViaPetition` | `<Action>State` (40–47, `petition=true`) |
| `PetitionAction` | `actFinishPetition` / `actClaimFirstPlayerToken` | `ForumTurn` (25) |
| `NextPlayer` | 3N not placed | `ForumTurn` (25) [next player] |
| `NextPlayer` | 3N placed | `CleanupPhase` (30) |
| `CleanupPhase` | `round < 5` | `EmperorPhase` (10) [round++] |
| `CleanupPhase` | `round == 5` | `EndScore` (98) |
| `EndScore` | `onEnteringState` (after scoring) | `ST_END_GAME` (99) |
</content>
</invoke>
