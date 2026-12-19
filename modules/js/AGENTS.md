# NovaRoma front-end (baseline)

Conventions live in the **novaroma-frontend** skill — load it when editing here. Quick pointers:
- `Game.js` is the SINGLE hand-edited file BGA loads (NOT a rollup artifact).
- Notification handlers are `notif_<id>(args)` methods (redraw the board after in-state actions).
- Dynamic labels with a number are plain JS template strings (not `_()` params).
- The Hippodrome fan + the hex→colour-name map are in the skill.
