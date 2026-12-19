# NovaRoma — BGA board game (baseline)

NovaRoma is a [BoardGameArena](https://boardgamearena.com) (BGA) board game. This file is the always-loaded
**baseline**. Deep reference lives in **skills** (loaded on demand) — see "Skills" below.

## Layout
- **Backend** — `modules/php/` (Game.php = the Table; `States/` = state classes; `ActionStateBase.php` = base for the
  8 Forum action sub-states; component classes `Hippodrome.php` / `ForumArea.php` / `FollowerCards.php` /
  `PlayerBoard.php`).
- **Front-end** — `modules/js/Game.js` (the SINGLE file BGA loads — edit it directly, NOT a rollup artifact).
- **Styles** — `novaroma.css` (root, hand-edited). **Assets** — `img/`. **Schema** — `dbmodel.sql` (root).
- **Tests** — `test/test_*.php` (PHP) + front-end harnesses in `/tmp/opencode/test_*_fe.js`.

## Build & test
- Backend: `php test/test_<name>.php` (run from the project root).
- Front-end: `/tmp/opencode/node-v20.18.1-linux-x64/bin/node /tmp/opencode/test_<name>_fe.js` (no node on PATH).
- No build/lint step: PHP via `php -l` + the tests, the FE via its Node harness.

## The build tooling is unused (do NOT "fix" it)
`rollup.config.mjs` (points at a non-existent `src/ts/Game.ts`), `build:scss`, `tsconfig.json`, `jsconfig.json` do
nothing. The code is hand-maintained — edit `modules/js/Game.js` and `novaroma.css` directly.

## Schema one-liner
Never put a `;` inside a `COMMENT '...'` in `dbmodel.sql` — BGA splits on `;` (not quote-aware) and truncates the
statement. Full detail in the **novaroma-backend** skill.

## Status
Trade + Hippodrome chariots + Hippodrome wheels DONE. The 7 Forum actions (Upgrade / Petition / Recruit / Sail /
Build / Race / Produce) are skeleton stubs (Race, id 46, is the wheel-movement TODO).

## Skills (deep reference — load on demand)
- **novaroma-backend** — BGA PHP conventions & gotchas (states, notify API, action params, the forfeit gate, private
  hands, `array_map`, the dbmodel `;` rule). Load when editing `modules/php/` or `dbmodel.sql`.
- **novaroma-frontend** — the single `Game.js`, `notif_<id>` handlers, the Hippodrome fan, hex→colour-name. Load when
  editing `modules/js/Game.js` or `novaroma.css`.
- **novaroma-testing** — the PHP stub-harness + Node FE-harness patterns. Load when adding/fixing a test.
- **deploy-novaroma** — deploy / sync to BGA Studio over SFTP. Load when deploying.
