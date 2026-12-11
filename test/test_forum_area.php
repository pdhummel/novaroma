<?php
/**
 * Standalone test for Bga\Games\NovaRoma\ForumArea.
 *
 * Run from the project root:  php test_forum_area.php
 *
 * Requires only the ForumArea class (no BGA framework, no database).
 * Exits non-zero if any assertion fails.
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

// Load the class under test directly.
require __DIR__ . '/../modules/php/ForumArea.php';

$failures = [];
$checks = 0;

function assert_true(bool $cond, string $msg, array &$failures, int &$checks): void
{
    $checks++;
    if (!$cond) {
        $failures[] = $msg;
        echo "  FAIL: $msg\n";
    }
}

function assert_close(float $a, float $b, string $msg, array &$failures, int &$checks, float $eps = 0.011): void
{
    $checks++;
    if (abs($a - $b) > $eps) {
        $failures[] = sprintf("%s (got %s, expected %s)", $msg, $a, $b);
        echo "  FAIL: " . sprintf("%s (got %s, expected %s)", $msg, $a, $b) . "\n";
    }
}

echo "== ForumArea tests ==\n";

// ---------------------------------------------------------------------------
// 1. Data shape: 8 tiles, 8 slots, ids line up.
// ---------------------------------------------------------------------------
echo "\n[1] Static data shape\n";
assert_true(count(ForumArea::TILES) === 8, 'there are 8 action tiles', $failures, $checks);
assert_true(count(ForumArea::SLOTS) === 8, 'there are 8 forum slots', $failures, $checks);
assert_true(ForumArea::SPRITE_COLS === 4, 'sprite has 4 columns', $failures, $checks);
assert_true(ForumArea::SPRITE_ROWS === 2, 'sprite has 2 rows', $failures, $checks);

$tileIds = array_map(static fn ($t) => $t['id'], ForumArea::TILES);
assert_true(count($tileIds) === count(array_unique($tileIds)), 'tile DOM ids are unique', $failures, $checks);

$slotIds = array_map(static fn ($s) => (int)$s['slotId'], ForumArea::SLOTS);
assert_true(count($slotIds) === count(array_unique($slotIds)), 'slot ids are unique', $failures, $checks);
assert_true($slotIds === [0, 1, 2, 3, 4, 5, 6, 7], 'slot ids are exactly 0..7', $failures, $checks);

// Every tile has a sprite cell inside the sprite bounds.
$allCellsOk = true;
foreach (ForumArea::TILES as $t) {
    if ($t['spriteCol'] < 0 || $t['spriteCol'] >= ForumArea::SPRITE_COLS) {
        $allCellsOk = false;
    }
    if ($t['spriteRow'] < 0 || $t['spriteRow'] >= ForumArea::SPRITE_ROWS) {
        $allCellsOk = false;
    }
}
assert_true($allCellsOk, 'every tile sprite cell is within the 4x2 sprite', $failures, $checks);

// ---------------------------------------------------------------------------
// 2. spritePosition formula (the front/back shared contract).
//    For an N-column grid, column C -> C * 100 / (N-1).
// ---------------------------------------------------------------------------
echo "\n[2] spritePosition formula\n";
$cases = [
    [0, 0, 0.0, 0.0],
    [1, 0, 33.33, 0.0],
    [2, 0, 66.67, 0.0],
    [3, 0, 100.0, 0.0],
    [0, 1, 0.0, 100.0],
    [1, 1, 33.33, 100.0],
    [2, 1, 66.67, 100.0],
    [3, 1, 100.0, 100.0],
];
foreach ($cases as [$c, $r, $ex, $ey]) {
    $p = ForumArea::spritePosition($c, $r);
    assert_close($p['x'], $ex, "col $c -> x=$ex", $failures, $checks);
    assert_close($p['y'], $ey, "row $r -> y=$ey", $failures, $checks);
}

// ---------------------------------------------------------------------------
// 3. buildRandomPlacement: a bijection across many shuffles.
// ---------------------------------------------------------------------------
echo "\n[3] buildRandomPlacement invariants (1000 shuffles)\n";
$N = 1000;
$placementOk = true;
$slotPermutationCount = 0;
$seenPermutations = [];

for ($i = 0; $i < $N; $i++) {
    $pl = ForumArea::buildRandomPlacement();

    if (count($pl) !== 8) {
        $placementOk = false;
        break;
    }

    $slots = [];
    $names = [];
    $ids = [];
    $orderKey = []; // slot ids in assignment order (captured BEFORE any sort)
    foreach ($pl as $row) {
        $slots[] = (int)$row['slotId'];
        $orderKey[] = (int)$row['slotId'];
        $names[] = $row['actionName'];
        $ids[] = $row['actionId'];

        // Every row carries the required keys with the right types.
        foreach (['actionId', 'actionName', 'slotId', 'left', 'top', 'bgPosX', 'bgPosY'] as $k) {
            if (!array_key_exists($k, $row)) {
                $placementOk = false;
            }
        }
    }

    // Bijection on slots: each of 0..7 used exactly once (no overlap, no gaps).
    sort($slots);
    if ($slots !== [0, 1, 2, 3, 4, 5, 6, 7]) {
        $placementOk = false;
        break;
    }

    // All 8 distinct actions and ids present.
    $expNames = array_map(static fn ($t) => $t['name'], ForumArea::TILES);
    $expNamesSorted = $expNames;
    sort($names);
    sort($expNamesSorted);
    if ($names !== $expNamesSorted) {
        $placementOk = false;
        break;
    }
    if (count($ids) !== count(array_unique($ids))) {
        $placementOk = false;
        break;
    }

    // left/top match the slot the backend assigned; bgPos matches the action's cell.
    $slotsById = ForumArea::slotsById();
    foreach (ForumArea::TILES as $t) {
        $row = null;
        foreach ($pl as $r) {
            if ($r['actionName'] === $t['name']) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            $placementOk = false;
            break 2;
        }
        $slot = $slotsById[(int)$row['slotId']];
        if (abs((float)$row['left'] - (float)$slot['x']) > 1e-6) {
            $placementOk = false;
            break 2;
        }
        if (abs((float)$row['top'] - (float)$slot['y']) > 1e-6) {
            $placementOk = false;
            break 2;
        }
        $sprite = ForumArea::spritePosition((int)$t['spriteCol'], (int)$t['spriteRow']);
        if (abs((float)$row['bgPosX'] - $sprite['x']) > 1e-6 || abs((float)$row['bgPosY'] - $sprite['y']) > 1e-6) {
            $placementOk = false;
            break 2;
        }
    }
    if (!$placementOk) {
        break;
    }

    // Count how many distinct orderings appear (sanity that it is genuinely random).
    // Use the unsorted assignment order ($orderKey); $slots was sorted above.
    $key = implode(',', $orderKey);
    if (!isset($seenPermutations[$key])) {
        $seenPermutations[$key] = true;
        $slotPermutationCount++;
    }
}

assert_true($placementOk, "all $N placements are valid bijections with correct coords/bg", $failures, $checks);
// 8! = 40320 permutations; seeing a few dozen distinct ones over 1000 draws
// confirms the shuffle is actually random and not a fixed order.
assert_true($slotPermutationCount >= 20, "shuffle produces variety (saw $slotPermutationCount distinct orders)", $failures, $checks);

// ---------------------------------------------------------------------------
// 4. buildInsertValues: well-formed SQL VALUES list.
// ---------------------------------------------------------------------------
echo "\n[4] buildInsertValues SQL shape\n";
$pl = ForumArea::buildRandomPlacement();
$sql = ForumArea::buildInsertValues($pl);

// 8 value tuples => 7 separators of the ")," between them.
$tupleCount = substr_count($sql, "),(") + 1;
assert_true($tupleCount === 8, "SQL has 8 value tuples (got $tupleCount)", $failures, $checks);

// Parse each tuple and assert it has EXACTLY 7 values matching the INSERT
// column list: action_id_str, action_name, slot_id, action_left, action_top,
// bg_pos_x, bg_pos_y. (This is the check that would have caught the
// "column count doesn't match value count" regression.)
$expectedCols = ['actionId', 'actionName', 'slotId', 'left', 'top', 'bgPosX', 'bgPosY'];
$tupleOk = true;
if (preg_match_all("/\(([^()]*)\)/", $sql, $m)) {
    if (count($m[1]) !== 8) {
        $tupleOk = false;
    }
    foreach ($m[1] as $idx => $tuple) {
        // Split on ", " (the separator used between fields); quoted strings
        // contain no ", " so this is safe here.
        $fields = explode(", ", $tuple);
        if (count($fields) !== 7) {
            $tupleOk = false;
            $failures[] = "tuple #$idx has " . count($fields) . " fields, expected 7";
            continue;
        }
        // field 0 and 1 are quoted strings (action_id_str, action_name).
        if (!preg_match("/^'[^']*'$/", $fields[0]) || !preg_match("/^'[^']*'$/", $fields[1])) {
            $tupleOk = false;
            $failures[] = "tuple #$idx fields 0/1 not quoted strings";
        }
        // field 2 is slot_id (int), fields 3-6 are numbers.
        if (!preg_match("/^-?\d+$/", $fields[2])) {
            $tupleOk = false;
            $failures[] = "tuple #$idx slot_id not integer";
        }
        for ($f = 3; $f <= 6; $f++) {
            if (!preg_match("/^-?\d+(\.\d+)?$/", $fields[$f])) {
                $tupleOk = false;
                $failures[] = "tuple #$idx field $f not a number";
            }
        }
        // field 1 (action_name) must be one of the 8 known names.
        $known = array_map(static fn ($t) => $t['name'], ForumArea::TILES);
        if (!in_array(trim($fields[1], "'"), $known, true)) {
            $tupleOk = false;
            $failures[] = "tuple #$idx action_name not known: " . $fields[1];
        }
    }
} else {
    $tupleOk = false;
}
assert_true($tupleOk, "every tuple has 7 well-typed values in INSERT column order", $failures, $checks);
// Starts and ends as expected.
assert_true(str_starts_with($sql, "('") && str_ends_with($sql, ")"), 'SQL starts with (\' and ends with )', $failures, $checks);
// No float noise like 41.700000000000003.
assert_true(!preg_match('/\d+\.\d{5,}/', $sql), 'no over-long float literals in SQL', $failures, $checks);

// The SQL must reference exactly the 8 known action ids.
$allRefs = true;
foreach (ForumArea::TILES as $t) {
    if (!str_contains($sql, "'" . $t['id'] . "'")) {
        $allRefs = false;
    }
}
assert_true($allRefs, 'SQL references every action id', $failures, $checks);

// ---------------------------------------------------------------------------
// 5. Emperor tiles: data shape, shuffle invariants, full shuffled stack.
// ---------------------------------------------------------------------------
echo "\n[5] Emperor tiles\n";
assert_true(count(ForumArea::EMPEROR_TILES) === 8, 'there are 8 emperor tiles', $failures, $checks);
assert_true(ForumArea::EMPEROR_TILES_TOTAL === count(ForumArea::EMPEROR_TILES), 'EMPEROR_TILES_TOTAL matches the number of emperor tiles', $failures, $checks);
assert_true(count(ForumArea::EMPEROR_STACK_POSITION) === 2, 'stack position has x and y', $failures, $checks);

$empIds = [];
$empCellsOk = true;
foreach (ForumArea::EMPEROR_TILES as $t) {
    $empIds[] = $t['id'];
    if ($t['spriteCol'] < 0 || $t['spriteCol'] >= ForumArea::SPRITE_COLS) {
        $empCellsOk = false;
    }
    if ($t['spriteRow'] < 0 || $t['spriteRow'] >= ForumArea::SPRITE_ROWS) {
        $empCellsOk = false;
    }
}
assert_true($empCellsOk, 'every emperor tile sprite cell is within the 4x2 sprite', $failures, $checks);
assert_true(count($empIds) === count(array_unique($empIds)), 'emperor tile DOM ids are unique', $failures, $checks);

// buildRandomEmperorOrder: a permutation of the 8 ids, over many shuffles.
$N2 = 200;
$permOk = true;
$seenOrders = [];
for ($i = 0; $i < $N2; $i++) {
    $order = ForumArea::buildRandomEmperorOrder();
    if (count($order) !== 8) { $permOk = false; break; }
    if (count(array_unique($order)) !== 8) { $permOk = false; break; }
    if ($order !== $empIds && array_diff($order, $empIds) !== [] && array_diff($empIds, $order) !== []) {
        // order must contain exactly the known ids
    }
    if (array_diff($order, $empIds) !== []) { $permOk = false; break; }
    if (array_diff($empIds, $order) !== []) { $permOk = false; break; }
    $seenOrders[implode(',', $order)] = true;
}
assert_true($permOk, "buildRandomEmperorOrder always permutes the 8 ids (saw " . count($seenOrders) . " distinct orders)", $failures, $checks);
assert_true(count($seenOrders) >= 20, "emperor shuffle produces variety (saw " . count($seenOrders) . " distinct orders)", $failures, $checks);

// emperorStackPlacement: one entry per tile in the order, top first, each with
// its stack position (0 = top) and the sprite cell for its background-position.
$ord = ForumArea::buildRandomEmperorOrder();
$stack = ForumArea::emperorStackPlacement($ord);
assert_true(count($stack) === count($ord), 'emperorStackPlacement has one entry per tile in the order', $failures, $checks);
$stackOk = true;
$stackIds = [];
for ($i = 0; $i < count($stack); $i++) {
    $s = $stack[$i];
    if ((int)$s['position'] !== $i) { $stackOk = false; break; }
    if ((string)$s['id'] !== (string)$ord[$i]) { $stackOk = false; break; }
    $stackIds[] = (string)$s['id'];
    // the sprite cell must match the tile's own cell in the 4x2 sprite
    $tile = null;
    foreach (ForumArea::EMPEROR_TILES as $t) { if ($t['id'] === $s['id']) { $tile = $t; break; } }
    $sprite = ForumArea::spritePosition((int)$tile['spriteCol'], (int)$tile['spriteRow']);
    if (abs((float)$s['bgPosX'] - (float)$sprite['x']) > 1e-6 || abs((float)$s['bgPosY'] - (float)$sprite['y']) > 1e-6) { $stackOk = false; break; }
}
assert_true($stackOk, 'emperorStackPlacement positions and sprite cells are correct', $failures, $checks);
assert_true(count($stackIds) === count(array_unique($stackIds)), 'emperorStackPlacement ids are unique', $failures, $checks);

// buildEmperorStackInsertValues: one 4-field tuple per tile, in stack order:
//   (stack_position, emperor_id_str, bg_pos_x, bg_pos_y)
$sqlStack = ForumArea::buildEmperorStackInsertValues($stack);
$stackTuples = preg_match_all("/\(([^()]*)\)/", $sqlStack, $sm) ? $sm[1] : [];
assert_true(count($stackTuples) === count($stack), "stack SQL has one tuple per tile (got " . count($stackTuples) . ")", $failures, $checks);
$stackTupOk = true;
foreach ($stackTuples as $idx => $tuple) {
    $fields = explode(", ", $tuple);
    if (count($fields) !== 4) {
        $stackTupOk = false;
        $failures[] = "stack tuple #$idx has " . count($fields) . " fields, expected 4";
        continue;
    }
    // field 0: stack_position (int); field 1: id (quoted string); fields 2-3: numbers
    if (!preg_match("/^-?\d+$/", $fields[0])) { $stackTupOk = false; $failures[] = "stack tuple #$idx stack_position not integer"; }
    if (!preg_match("/^'[^']*'$/", $fields[1])) { $stackTupOk = false; $failures[] = "stack tuple #$idx id not quoted string"; }
    for ($f = 2; $f <= 3; $f++) {
        if (!preg_match("/^-?\d+(\.\d+)?$/", $fields[$f])) { $stackTupOk = false; $failures[] = "stack tuple #$idx field $f not a number"; }
    }
}
assert_true($stackTupOk, 'every stack tuple has 4 well-typed values in INSERT column order', $failures, $checks);
assert_true(str_starts_with($sqlStack, "(") && str_ends_with($sqlStack, ")"), 'stack SQL starts with ( and ends with )', $failures, $checks);
// No float noise like 41.700000000000003.
assert_true(!preg_match('/\d+\.\d{5,}/', $sqlStack), 'no over-long float literals in stack SQL', $failures, $checks);
// The SQL must reference every tile id in the stack.
$allStackRefs = true;
foreach ($stack as $s) {
    if (!str_contains($sqlStack, "'" . $s['id'] . "'")) { $allStackRefs = false; }
}
assert_true($allStackRefs, 'stack SQL references every tile id', $failures, $checks);

// A sliced (standard 5-tile) stack still builds correctly, mirroring the
// variant-aware starting stack size (Game::setupEmperorStack).
$stack5 = ForumArea::emperorStackPlacement(array_slice($ord, 0, 5));
assert_true(count($stack5) === 5, 'sliced 5-tile stack has 5 entries', $failures, $checks);
assert_true((int)$stack5[0]['position'] === 0 && (int)$stack5[4]['position'] === 4, 'sliced stack positions are 0..4', $failures, $checks);
$sql5 = ForumArea::buildEmperorStackInsertValues($stack5);
assert_true(substr_count($sql5, "),(") + 1 === 5, 'sliced stack SQL has 5 tuples', $failures, $checks);

// ---------------------------------------------------------------------------
// 6. Emperor placement grid: tile positions, grid geometry, validation.
// ---------------------------------------------------------------------------
echo "\n[6] Emperor placement grid\n";

assert_true(ForumArea::EMPEROR_GRID_SIDE === 4, 'emperor grid is 4x4', $failures, $checks);

// 6a. Each tile has exactly two distinct positions, both inside the 4x4 grid.
$tilePositionsOk = true;
$twoDistinct = true;
foreach (ForumArea::EMPEROR_TILES as $t) {
    $ps = $t['positions'];
    if (count($ps) !== 2) { $tilePositionsOk = false; continue; }
    $coords = [];
    foreach ($ps as $p) {
        if (count($p) !== 2) { $tilePositionsOk = false; break; }
        [$gx, $gy] = $p;
        if ($gx < 0 || $gx >= ForumArea::EMPEROR_GRID_SIDE || $gy < 0 || $gy >= ForumArea::EMPEROR_GRID_SIDE) {
            $tilePositionsOk = false; break;
        }
        $coords[] = "$gx,$gy";
    }
    // The two positions must be distinct.
    if (count(array_unique($coords)) !== 2) { $twoDistinct = false; }
}
assert_true($tilePositionsOk, 'every emperor tile has two in-range positions', $failures, $checks);
assert_true($twoDistinct, 'every emperor tile has two distinct positions', $failures, $checks);

// 6b. The tile positions match the documented mapping exactly.
$expectedPositions = [
    'emperor-0' => [[0, 0], [1, 2]],
    'emperor-1' => [[3, 0], [2, 2]],
    'emperor-2' => [[0, 3], [1, 1]],
    'emperor-3' => [[0, 2], [2, 0]],
    'emperor-4' => [[2, 1], [3, 3]],
    'emperor-5' => [[0, 1], [2, 3]],
    'emperor-6' => [[3, 1], [1, 3]],
    'emperor-7' => [[1, 0], [3, 2]],
];
$positionsMatch = true;
foreach (ForumArea::EMPEROR_TILES as $t) {
    $got = array_map(
        static fn ($p) => [ (int)$p[0], (int)$p[1] ],
        $t['positions']
    );
    if ($got !== $expectedPositions[$t['id']]) {
        $positionsMatch = false;
        $failures[] = "emperor tile {$t['id']} positions do not match the documented mapping";
    }
}
assert_true($positionsMatch, 'all 8 emperor tile positions match the documented mapping', $failures, $checks);

// 6c. emperorGridPosition lines up with the action slot geometry: a grid cell
//     (gridX, gridY) shares its x with top-row slot gridX and its y with the
//     right-column slot gridY+4.
$slots = ForumArea::slotsById();
$gridGeomOk = true;
for ($gy = 0; $gy < ForumArea::EMPEROR_GRID_SIDE; $gy++) {
    for ($gx = 0; $gx < ForumArea::EMPEROR_GRID_SIDE; $gx++) {
        $cell = ForumArea::emperorGridPosition($gx, $gy);
        if ((int)$cell['gridX'] !== $gx || (int)$cell['gridY'] !== $gy) { $gridGeomOk = false; }
        if (abs((float)$cell['x'] - (float)$slots[$gx]['x']) > 1e-9) { $gridGeomOk = false; }
        if (abs((float)$cell['y'] - (float)$slots[$gy + 4]['y']) > 1e-9) { $gridGeomOk = false; }
    }
}
assert_true($gridGeomOk, 'emperorGridPosition shares x with top-row slot and y with right-column slot', $failures, $checks);

// A concrete spot-check of the four corners of the grid.
$c00 = ForumArea::emperorGridPosition(0, 0);
$c33 = ForumArea::emperorGridPosition(3, 3);
assert_close($c00['x'], $slots[0]['x'], 'grid (0,0) x = slot 0 x', $failures, $checks);
assert_close($c00['y'], $slots[4]['y'], 'grid (0,0) y = slot 4 y', $failures, $checks);
assert_close($c33['x'], $slots[3]['x'], 'grid (3,3) x = slot 3 x', $failures, $checks);
assert_close($c33['y'], $slots[7]['y'], 'grid (3,3) y = slot 7 y', $failures, $checks);

// 6d. emperorGridPosition rejects out-of-range cells.
$throws = true;
foreach ([[-1, 0], [4, 0], [0, -1], [0, 4], [5, 5]] as $bad) {
    try {
        ForumArea::emperorGridPosition($bad[0], $bad[1]);
        $throws = false;
    } catch (\InvalidArgumentException $e) {
        // expected
    }
}
assert_true($throws, 'emperorGridPosition throws for out-of-range cells', $failures, $checks);

// 6e. validateEmperorPlacement: true only for the tile's two positions.
$validateOk = true;
foreach (ForumArea::EMPEROR_TILES as $t) {
    foreach ($t['positions'] as $p) {
        if (!ForumArea::validateEmperorPlacement($t['id'], (int)$p[0], (int)$p[1])) {
            $validateOk = false;
            $failures[] = "validateEmperorPlacement rejected a valid position for {$t['id']}: " . implode(',', $p);
        }
    }
}
assert_true($validateOk, 'validateEmperorPlacement accepts every tile position', $failures, $checks);

// A spot of invalid positions for emperor-0 (whose valid cells are (0,0),(1,2)):
assert_true(ForumArea::validateEmperorPlacement('emperor-0', 0, 0) === true, 'emperor-0 accepts (0,0)', $failures, $checks);
assert_true(ForumArea::validateEmperorPlacement('emperor-0', 1, 2) === true, 'emperor-0 accepts (1,2)', $failures, $checks);
assert_true(ForumArea::validateEmperorPlacement('emperor-0', 0, 1) === false, 'emperor-0 rejects (0,1)', $failures, $checks);
assert_true(ForumArea::validateEmperorPlacement('emperor-0', 3, 3) === false, 'emperor-0 rejects (3,3)', $failures, $checks);
// Unknown tile id throws.
$throwsUnknown = true;
try {
    ForumArea::validateEmperorPlacement('nope', 0, 0);
    $throwsUnknown = false;
} catch (\RuntimeException $e) {
    // expected
}
assert_true($throwsUnknown, 'validateEmperorPlacement throws for an unknown tile id', $failures, $checks);

// 6f. emperorPlacementRecord carries the grid cell and its board coordinates.
$rec = ForumArea::emperorPlacementRecord('emperor-0', 1, 2);
$cell = ForumArea::emperorGridPosition(1, 2);
$recOk = $rec['emperorId'] === 'emperor-0'
    && $rec['gridX'] === 1 && $rec['gridY'] === 2
    && abs($rec['left'] - $cell['x']) < 1e-9
    && abs($rec['top'] - $cell['y']) < 1e-9;
assert_true($recOk, 'emperorPlacementRecord carries the grid cell and board coordinates', $failures, $checks);

// 6g. buildEmperorPlacementInsertValues: one 4-field tuple in INSERT order
//     (round, emperor_id_str, grid_x, grid_y).
$sqlPl = ForumArea::buildEmperorPlacementInsertValues(['round' => 1, 'emperorId' => 'emperor-3', 'gridX' => 0, 'gridY' => 2]);
assert_true($sqlPl === "(1, 'emperor-3', 0, 2)", 'placement SQL tuple is well-formed: ' . $sqlPl, $failures, $checks);
// Strip the surrounding parentheses before splitting on ", ".
$inner = trim(substr($sqlPl, 1, -1));
$plFields = explode(", ", $inner);
assert_true(count($plFields) === 4, 'placement SQL tuple has 4 fields', $failures, $checks);
assert_true(is_numeric($plFields[0]) && is_numeric($plFields[2]) && is_numeric($plFields[3]), 'placement SQL fields 0,2,3 numeric', $failures, $checks);
assert_true(preg_match("/^'[^']*'$/", $plFields[1]) === 1, 'placement SQL field 1 is a quoted id', $failures, $checks);

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------
echo "\n== Summary: $checks checks, " . count($failures) . " failure(s) ==\n";
if (count($failures) > 0) {
    echo "FAILURES:\n";
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
echo "ALL TESTS PASSED\n";
exit(0);
