# NovaRoma tests (baseline)

Test-harness conventions live in the **novaroma-testing** skill — load it when adding/fixing a test. Quick pointers:
- Each `test/test_*.php` is a self-contained stub (recording `DbQuery` + in-memory `getCollectionFromDb`).
- `Game.php` deps are only `use`d (no autoloader) — `require` any new dep BEFORE `Game.php`.
- Run with `php test/test_<name>.php`; FE harnesses are in `/tmp/opencode`.
