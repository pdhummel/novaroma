<?php
/**
 * Standalone test for Bga\Games\NovaRoma\PlayerBoard.
 *
 * PlayerBoard is the single source of truth for the per-player board: the
 * goods tracker (5 goods, 0-5), the influence tracker (0-8, over-8 -> coins),
 * the Artisan pool (max 3), and the 3x3 Estate tile grid (columns
 * stone/wood/wheat, rows coin/wine/horse). It is pure (no database, no BGA
 * framework), so it is tested directly.
 *
 * Run from the project root:  php test_player_board.php
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

require __DIR__ . '/../modules/php/PlayerBoard.php';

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

function assert_throws(callable $fn, string $msg, array &$failures, int &$checks): void
{
    $checks++;
    try {
        $fn();
        $failures[] = $msg . ' (no exception thrown)';
        echo "  FAIL: $msg (no exception thrown)\n";
    } catch (\Throwable $e) {
        // expected
    }
}

echo "== PlayerBoard tests ==\n";

// ---------------------------------------------------------------------------
// 1. Constants.
// ---------------------------------------------------------------------------
echo "\n[1] Constants\n";
assert_true(PlayerBoard::GOODS === ['wheat', 'wood', 'stone', 'wine', 'horse'], 'GOODS are the five goods in tracker order', $failures, $checks);
assert_true(count(PlayerBoard::GOODS) === 5, 'there are five goods', $failures, $checks);
assert_true(PlayerBoard::GOOD_MAX === 5, 'each good is capped at 5', $failures, $checks);
assert_true(PlayerBoard::INFLUENCE_MAX === 8, 'influence is capped at 8', $failures, $checks);
assert_true(PlayerBoard::ARTISAN_MAX === 3, 'the Artisan pool holds at most 3', $failures, $checks);
assert_true(PlayerBoard::ESTATE_GRID_SIDE === 3, 'the Estate grid is 3x3', $failures, $checks);
assert_true(PlayerBoard::ESTATE_COLUMNS === ['stone', 'wood', 'wheat'], 'Estate columns are stone/wood/wheat', $failures, $checks);
assert_true(PlayerBoard::ESTATE_ROWS === ['coin', 'wine', 'horse'], 'Estate rows are coin/wine/horse', $failures, $checks);
assert_true(count(PlayerBoard::ESTATE_COLUMNS) === PlayerBoard::ESTATE_GRID_SIDE, 'column count matches the grid side', $failures, $checks);
assert_true(count(PlayerBoard::ESTATE_ROWS) === PlayerBoard::ESTATE_GRID_SIDE, 'row count matches the grid side', $failures, $checks);
assert_true(PlayerBoard::FACING_UP === 0 && PlayerBoard::FACING_DOWN === 1, 'facing is 0 (up) / 1 (down)', $failures, $checks);

// ---------------------------------------------------------------------------
// 2. isGood.
// ---------------------------------------------------------------------------
echo "\n[2] isGood\n";
foreach (PlayerBoard::GOODS as $g) {
    assert_true(PlayerBoard::isGood($g) === true, "isGood('$g') is true", $failures, $checks);
}
assert_true(PlayerBoard::isGood('silver') === false, 'isGood rejects an unknown good', $failures, $checks);
assert_true(PlayerBoard::isGood('Wheat') === false, 'isGood is case-sensitive', $failures, $checks);
assert_true(PlayerBoard::isGood('') === false, 'isGood rejects the empty string', $failures, $checks);

// ---------------------------------------------------------------------------
// 3. clampGood (0..5, excess wasted).
// ---------------------------------------------------------------------------
echo "\n[3] clampGood\n";
assert_true(PlayerBoard::clampGood(0) === 0, 'clampGood(0) = 0', $failures, $checks);
assert_true(PlayerBoard::clampGood(5) === 5, 'clampGood(5) = 5 (at the cap)', $failures, $checks);
assert_true(PlayerBoard::clampGood(6) === 5, 'clampGood(6) = 5 (excess wasted)', $failures, $checks);
assert_true(PlayerBoard::clampGood(50) === 5, 'clampGood(50) = 5', $failures, $checks);
assert_true(PlayerBoard::clampGood(-1) === 0, 'clampGood(-1) = 0 (floored)', $failures, $checks);
assert_true(PlayerBoard::clampGood(-100) === 0, 'clampGood(-100) = 0', $failures, $checks);
// Every value clamps into 0..5.
$allIn = true;
for ($v = -10; $v <= 12; $v++) {
    $c = PlayerBoard::clampGood($v);
    if ($c < 0 || $c > 5) {
        $allIn = false;
    }
}
assert_true($allIn, 'clampGood always returns 0..5 across a range', $failures, $checks);

// ---------------------------------------------------------------------------
// 4. splitInfluence (0..8, overflow -> coins).
// ---------------------------------------------------------------------------
echo "\n[4] splitInfluence\n";
$cases = [
    [0, 0, 0],   // at zero
    [3, 3, 0],   // below the cap
    [8, 8, 0],   // exactly at the cap
    [9, 8, 1],   // one over -> 1 coin
    [10, 8, 2],  // two over -> 2 coins
    [16, 8, 8],  // double the cap -> 8 coins
    [100, 8, 92],// far over
    [-1, 0, 0],  // negative -> 0, no coins
    [-5, 0, 0],  // negative stays 0, no coins
];
foreach ($cases as [$total, $inf, $coins]) {
    $r = PlayerBoard::splitInfluence($total);
    assert_true($r === ['influence' => $inf, 'coins' => $coins], "splitInfluence($total) = [$inf, $coins coins]", $failures, $checks);
}
// Influence is never above the cap, coins are never negative.
$ok = true;
for ($v = -5; $v <= 40; $v++) {
    $r = PlayerBoard::splitInfluence($v);
    if ($r['influence'] < 0 || $r['influence'] > 8 || $r['coins'] < 0) {
        $ok = false;
    }
    // The influence + coins reconstructs the (non-negative) total.
    if ($v >= 0 && $r['influence'] + $r['coins'] !== $v) {
        $ok = false;
    }
}
assert_true($ok, 'influence<=8, coins>=0, and influence+coins == total for total>=0', $failures, $checks);

// ---------------------------------------------------------------------------
// 5. clampArtisans (0..3).
// ---------------------------------------------------------------------------
echo "\n[5] clampArtisans\n";
assert_true(PlayerBoard::clampArtisans(0) === 0, 'clampArtisans(0) = 0', $failures, $checks);
assert_true(PlayerBoard::clampArtisans(3) === 3, 'clampArtisans(3) = 3 (at the cap)', $failures, $checks);
assert_true(PlayerBoard::clampArtisans(4) === 3, 'clampArtisans(4) = 3 (excess to supply)', $failures, $checks);
assert_true(PlayerBoard::clampArtisans(-2) === 0, 'clampArtisans(-2) = 0 (floored)', $failures, $checks);
$ok = true;
for ($v = -5; $v <= 8; $v++) {
    $c = PlayerBoard::clampArtisans($v);
    if ($c < 0 || $c > 3) {
        $ok = false;
    }
}
assert_true($ok, 'clampArtisans always returns 0..3 across a range', $failures, $checks);

// ---------------------------------------------------------------------------
// 6. Grid geometry: isColumn / isRow / validateCell.
// ---------------------------------------------------------------------------
echo "\n[6] Grid geometry\n";
foreach ([0, 1, 2] as $i) {
    assert_true(PlayerBoard::isColumn($i) === true, "isColumn($i) is true", $failures, $checks);
    assert_true(PlayerBoard::isRow($i) === true, "isRow($i) is true", $failures, $checks);
}
assert_true(PlayerBoard::isColumn(3) === false, 'isColumn(3) is false (out of range)', $failures, $checks);
assert_true(PlayerBoard::isRow(-1) === false, 'isRow(-1) is false (out of range)', $failures, $checks);
assert_true(PlayerBoard::isColumn(-1) === false, 'isColumn(-1) is false', $failures, $checks);
assert_true(PlayerBoard::isRow(3) === false, 'isRow(3) is false', $failures, $checks);
assert_true(PlayerBoard::validateCell(0, 0) === true, 'validateCell(0,0) is true', $failures, $checks);
assert_true(PlayerBoard::validateCell(2, 2) === true, 'validateCell(2,2) is true (corner)', $failures, $checks);
assert_true(PlayerBoard::validateCell(3, 0) === false, 'validateCell(3,0) is false (bad column)', $failures, $checks);
assert_true(PlayerBoard::validateCell(0, 3) === false, 'validateCell(0,3) is false (bad row)', $failures, $checks);
assert_true(PlayerBoard::validateCell(-1, 0) === false, 'validateCell(-1,0) is false', $failures, $checks);

// ---------------------------------------------------------------------------
// 7. columnLabel / rowLabel (and out-of-range throws).
// ---------------------------------------------------------------------------
echo "\n[7] columnLabel / rowLabel\n";
assert_true(PlayerBoard::columnLabel(0) === 'stone', 'columnLabel(0) = stone', $failures, $checks);
assert_true(PlayerBoard::columnLabel(1) === 'wood', 'columnLabel(1) = wood', $failures, $checks);
assert_true(PlayerBoard::columnLabel(2) === 'wheat', 'columnLabel(2) = wheat', $failures, $checks);
assert_true(PlayerBoard::rowLabel(0) === 'coin', 'rowLabel(0) = coin', $failures, $checks);
assert_true(PlayerBoard::rowLabel(1) === 'wine', 'rowLabel(1) = wine', $failures, $checks);
assert_true(PlayerBoard::rowLabel(2) === 'horse', 'rowLabel(2) = horse', $failures, $checks);
assert_throws(static fn () => PlayerBoard::columnLabel(3), 'columnLabel(3) throws', $failures, $checks);
assert_throws(static fn () => PlayerBoard::columnLabel(-1), 'columnLabel(-1) throws', $failures, $checks);
assert_throws(static fn () => PlayerBoard::rowLabel(3), 'rowLabel(3) throws', $failures, $checks);
assert_throws(static fn () => PlayerBoard::rowLabel(-1), 'rowLabel(-1) throws', $failures, $checks);

// ---------------------------------------------------------------------------
// 8. cellLabel (combined "column / row").
// ---------------------------------------------------------------------------
echo "\n[8] cellLabel\n";
assert_true(PlayerBoard::cellLabel(0, 0) === 'stone / coin', 'cellLabel(0,0) = "stone / coin"', $failures, $checks);
assert_true(PlayerBoard::cellLabel(2, 2) === 'wheat / horse', 'cellLabel(2,2) = "wheat / horse"', $failures, $checks);
assert_true(PlayerBoard::cellLabel(1, 0) === 'wood / coin', 'cellLabel(1,0) = "wood / coin"', $failures, $checks);
assert_true(PlayerBoard::cellLabel(0, 2) === 'stone / horse', 'cellLabel(0,2) = "stone / horse"', $failures, $checks);
assert_throws(static fn () => PlayerBoard::cellLabel(3, 0), 'cellLabel(3,0) throws (bad column)', $failures, $checks);
assert_throws(static fn () => PlayerBoard::cellLabel(0, 3), 'cellLabel(0,3) throws (bad row)', $failures, $checks);

// ---------------------------------------------------------------------------
// 9. cellKey (row-major, unique per cell).
// ---------------------------------------------------------------------------
echo "\n[9] cellKey\n";
assert_true(PlayerBoard::cellKey(0, 0) === 0, 'cellKey(0,0) = 0', $failures, $checks);
assert_true(PlayerBoard::cellKey(1, 0) === 1, 'cellKey(1,0) = 1', $failures, $checks);
assert_true(PlayerBoard::cellKey(2, 0) === 2, 'cellKey(2,0) = 2', $failures, $checks);
assert_true(PlayerBoard::cellKey(0, 1) === 3, 'cellKey(0,1) = 3 (next row)', $failures, $checks);
assert_true(PlayerBoard::cellKey(2, 2) === 8, 'cellKey(2,2) = 8 (last cell)', $failures, $checks);
// The 9 keys are exactly 0..8 (a bijection over the 9 cells).
$keys = [];
for ($row = 0; $row < 3; $row++) {
    for ($col = 0; $col < 3; $col++) {
        $keys[] = PlayerBoard::cellKey($col, $row);
    }
}
sort($keys);
assert_true($keys === [0, 1, 2, 3, 4, 5, 6, 7, 8], 'cellKey is a bijection over the 9 cells (0..8)', $failures, $checks);

// ---------------------------------------------------------------------------
// 10. gridCells (9 cells, row-major, correct labels).
// ---------------------------------------------------------------------------
echo "\n[10] gridCells\n";
$cells = PlayerBoard::gridCells();
assert_true(count($cells) === 9, 'gridCells returns 9 cells', $failures, $checks);
// Row-major: (0,0),(1,0),(2,0),(0,1),...,(2,2).
$expectedCells = [
    [0, 0, 'stone', 'coin'],
    [1, 0, 'wood', 'coin'],
    [2, 0, 'wheat', 'coin'],
    [0, 1, 'stone', 'wine'],
    [1, 1, 'wood', 'wine'],
    [2, 1, 'wheat', 'wine'],
    [0, 2, 'stone', 'horse'],
    [1, 2, 'wood', 'horse'],
    [2, 2, 'wheat', 'horse'],
];
$shapeOk = true;
foreach ($expectedCells as $i => [$col, $row, $cl, $rl]) {
    $c = $cells[$i] ?? null;
    if ($c === null
        || $c['col'] !== $col
        || $c['row'] !== $row
        || $c['colLabel'] !== $cl
        || $c['rowLabel'] !== $rl
        || $c['label'] !== "$cl / $rl") {
        $shapeOk = false;
    }
}
assert_true($shapeOk, 'gridCells is row-major with correct col/row/colLabel/rowLabel/label', $failures, $checks);
// The labels cover every column once per row and every row once per column.
$colLabels = array_map(static fn ($c) => $c['colLabel'], $cells);
$rowLabels = array_map(static fn ($c) => $c['rowLabel'], $cells);
assert_true(array_count_values($colLabels) === ['stone' => 3, 'wood' => 3, 'wheat' => 3], 'each column label appears 3 times', $failures, $checks);
assert_true(array_count_values($rowLabels) === ['coin' => 3, 'wine' => 3, 'horse' => 3], 'each row label appears 3 times', $failures, $checks);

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
