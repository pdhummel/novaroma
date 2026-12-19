# NovaRoma backend (baseline)

Conventions and gotchas live in the **novaroma-backend** skill — load it when editing here. Quick pointers:
- States are classes in `States/` (each sets `id` + `StateType` in its constructor).
- In-state actions re-render via NOTIFICATIONS (BGA does not re-run `setup`).
- Modern notify is `$this->bga->notify->all(...)` / `->player(...)` (there is NO `->one()`).
- Action params are primitives only — `#[JsonParam]` / `#[IntArrayParam]` for arrays.
- No `;` inside a `COMMENT '...'` in `dbmodel.sql` (it truncates the `CREATE TABLE`).
