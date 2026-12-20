<?php
/**
 * Standalone test for Bga\Games\NovaRoma\EstateTiles.
 *
 * Run from the project root:  php test/test_estate_tiles.php
 *
 * Requires only the EstateTiles class (no BGA framework, no database).
 * Exits non-zero if any assertion fails.
 *
 * The catalog (names, broad types, kinds, sprite cells, effects) is checked
 * against the rulebook "ESTATE TILE INDEX" (p.20): 23 basic tiles (5 Animal +
 * 12 Production + 6 Conversion) in a 4x6 sprite (last row 3) and 7 special tiles
 * in a 4x2 sprite (last row 3) — 30 tiles in all.
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

// Load the class under test directly.
require __DIR__ . '/../modules/php/EstateTiles.php';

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

echo "== EstateTiles tests ==\n";

// ---------------------------------------------------------------------------
// 1. Data shape: 30 tiles, 20 designs (13 basic + 7 special), ids unique and
//    well-formed, required keys present, sprite cells in range and unique.
// ---------------------------------------------------------------------------
echo "\n[1] Static data shape\n";
$tiles = EstateTiles::tiles();
assert_true(count($tiles) === 30, 'there are 30 estate tiles', $failures, $checks);
assert_true(EstateTiles::TOTAL === 30, 'TOTAL is 30', $failures, $checks);
assert_true(EstateTiles::BASIC_TOTAL === 23, 'BASIC_TOTAL is 23', $failures, $checks);
assert_true(EstateTiles::SPECIAL_TOTAL === 7, 'SPECIAL_TOTAL is 7', $failures, $checks);
assert_true(EstateTiles::BASIC_TOTAL + EstateTiles::SPECIAL_TOTAL === EstateTiles::TOTAL, 'basic + special = total', $failures, $checks);
assert_true(count(EstateTiles::BASIC_TILES) === 14, 'there are 14 basic designs', $failures, $checks);
assert_true(count(EstateTiles::SPECIAL_TILES) === 7, 'there are 7 special designs', $failures, $checks);
assert_true(EstateTiles::BASIC_SPRITE_COLS === 4 && EstateTiles::BASIC_SPRITE_ROWS === 6, 'basic sprite is 4x6', $failures, $checks);
assert_true(EstateTiles::SPECIAL_SPRITE_COLS === 4 && EstateTiles::SPECIAL_SPRITE_ROWS === 2, 'special sprite is 4x2', $failures, $checks);

// The 3 basic category counts sum to the basic total.
assert_true(
    EstateTiles::BASIC_ANIMALS + EstateTiles::BASIC_PRODUCTION + EstateTiles::BASIC_CONVERSION === EstateTiles::BASIC_TOTAL,
    'animal + production + conversion = basic total (23)',
    $failures,
    $checks
);

// Every id is unique and well-formed: 'estate-<basic|special>-<slug>' with an
// optional '-<n>' index for the duplicate designs.
$ids = array_map(static fn ($t) => $t['id'], $tiles);
assert_true(count($ids) === count(array_unique($ids)), 'tile DOM ids are unique', $failures, $checks);
$idRe = "/^estate-(basic|special)-[a-z0-9]+(-[a-z0-9]+)*$/";
$idsWellFormed = true;
foreach ($ids as $id) {
    if (!preg_match($idRe, $id)) {
        $idsWellFormed = false;
    }
}
assert_true($idsWellFormed, 'every tile id matches estate-<basic|special>-<slug>[-<n>]', $failures, $checks);

// Every tile carries the required keys with the right shape.
$keysOk = true;
$required = ['id', 'name', 'broadType', 'kind', 'singleUse', 'effect', 'text', 'copy', 'sprite', 'spriteCol', 'spriteRow'];
foreach ($tiles as $t) {
    foreach ($required as $k) {
        if (!array_key_exists($k, $t)) {
            $keysOk = false;
        }
    }
    if (!in_array($t['broadType'], EstateTiles::TYPES, true)) {
        $keysOk = false;
    }
    if (!is_bool($t['singleUse'])) {
        $keysOk = false;
    }
    if (!is_string($t['name']) || $t['name'] === '') {
        $keysOk = false;
    }
    if (!is_string($t['text']) || $t['text'] === '') {
        $keysOk = false;
    }
    if ($t['copy'] < 0) {
        $keysOk = false;
    }
    // The sprite matches the broad type.
    $expectedSheet = $t['broadType'] === EstateTiles::TYPE_BASIC ? EstateTiles::SHEET_BASIC : EstateTiles::SHEET_SPECIAL;
    if ($t['sprite'] !== $expectedSheet) {
        $keysOk = false;
    }
}
assert_true($keysOk, 'every tile has the required keys with the right shape and sprite', $failures, $checks);

// Every sprite cell is inside its sheet, and no two tiles share a cell.
$cellsOk = true;
$cellKeys = [];
foreach ($tiles as $t) {
    [$cols, $rows] = EstateTiles::spriteDims($t['sprite']);
    if ($t['spriteCol'] < 0 || $t['spriteCol'] >= $cols || $t['spriteRow'] < 0 || $t['spriteRow'] >= $rows) {
        $cellsOk = false;
    }
    $cellKeys[$t['sprite'] . ':' . $t['spriteCol'] . ',' . $t['spriteRow']] = true;
}
assert_true($cellsOk, 'every tile sprite cell is within its sheet', $failures, $checks);
assert_true(count($cellKeys) === 30, 'no two tiles share a sprite cell (30 distinct cells)', $failures, $checks);

// The two sprites each leave exactly one cell empty (the last row holds 3 of 4):
// basic (3,5); special (3,1).
$basicCells = [];
foreach (EstateTiles::byBroadType(EstateTiles::TYPE_BASIC) as $t) {
    $basicCells[$t['spriteCol'] . ',' . $t['spriteRow']] = true;
}
assert_true(!isset($basicCells['3,5']), 'basic sprite leaves cell (3,5) empty', $failures, $checks);
$basicRow5 = 0;
foreach ($basicCells as $k => $v) {
    if (substr((string) $k, 2) === '5') {
        $basicRow5++;
    }
}
assert_true($basicRow5 === 3, 'basic row 5 holds only 3 tiles', $failures, $checks);
$specialCells = [];
foreach (EstateTiles::byBroadType(EstateTiles::TYPE_SPECIAL) as $t) {
    $specialCells[$t['spriteCol'] . ',' . $t['spriteRow']] = true;
}
assert_true(!isset($specialCells['3,1']), 'special sprite leaves cell (3,1) empty', $failures, $checks);
$specialRow1 = 0;
foreach ($specialCells as $k => $v) {
    if (substr((string) $k, 2) === '1') {
        $specialRow1++;
    }
}
assert_true($specialRow1 === 3, 'special row 1 holds only 3 tiles', $failures, $checks);

// ---------------------------------------------------------------------------
// 2. spritePosition formula (the front/back shared contract) for both sheets.
//    For an N-column grid, column C -> C*100/(N-1); rows 0/(rows-1).
// ---------------------------------------------------------------------------
echo "\n[2] spritePosition formula\n";
// Basic: 4 cols (0/33.33/66.67/100), 6 rows (0/20/40/60/80/100).
$basicCases = [
    [0, 0, 0.0, 0.0],
    [1, 0, 33.33, 0.0],
    [3, 0, 100.0, 0.0],
    [0, 1, 0.0, 20.0],
    [0, 5, 0.0, 100.0],
    [3, 5, 100.0, 100.0],
    [2, 4, 66.67, 80.0],
];
foreach ($basicCases as [$c, $r, $ex, $ey]) {
    $p = EstateTiles::spritePosition($c, $r, EstateTiles::SHEET_BASIC);
    assert_close($p['x'], $ex, "basic col $c -> x=$ex", $failures, $checks);
    assert_close($p['y'], $ey, "basic row $r -> y=$ey", $failures, $checks);
}
// Special: 4 cols (0/33.33/66.67/100), 2 rows (0/100).
$specialCases = [
    [0, 0, 0.0, 0.0],
    [1, 0, 33.33, 0.0],
    [3, 0, 100.0, 0.0],
    [0, 1, 0.0, 100.0],
    [2, 1, 66.67, 100.0],
];
foreach ($specialCases as [$c, $r, $ex, $ey]) {
    $p = EstateTiles::spritePosition($c, $r, EstateTiles::SHEET_SPECIAL);
    assert_close($p['x'], $ex, "special col $c -> x=$ex", $failures, $checks);
    assert_close($p['y'], $ey, "special row $r -> y=$ey", $failures, $checks);
}
// Out-of-range cells and unknown sheets throw.
$throws = true;
foreach ([[-1, 0], [4, 0], [0, -1], [0, 6]] as $bad) {
    try {
        EstateTiles::spritePosition($bad[0], $bad[1], EstateTiles::SHEET_BASIC);
        $throws = false;
    } catch (\InvalidArgumentException $e) {
        // expected
    }
}
assert_true($throws, 'spritePosition throws for out-of-range basic cells', $failures, $checks);
$throwsSheet = true;
try {
    EstateTiles::spritePosition(0, 0, 'nope');
    $throwsSheet = false;
} catch (\InvalidArgumentException $e) {
    // expected
}
assert_true($throwsSheet, 'spritePosition throws for an unknown sheet', $failures, $checks);

// The sheet images exist with the expected names.
assert_true(EstateTiles::sheetImage(EstateTiles::SHEET_BASIC) === 'img/basic-estate-tiles.png', 'basic sheet image path', $failures, $checks);
assert_true(EstateTiles::sheetImage(EstateTiles::SHEET_SPECIAL) === 'img/special-estate-tiles.png', 'special sheet image path', $failures, $checks);
assert_true(EstateTiles::backImage(EstateTiles::SHEET_BASIC) === 'img/basic-estate-tile-back.png', 'basic back image path', $failures, $checks);
assert_true(EstateTiles::backImage(EstateTiles::SHEET_SPECIAL) === 'img/special-estate-tile-back.png', 'special back image path', $failures, $checks);

// ---------------------------------------------------------------------------
// 3. Broad types + kinds: the exact rulebook classification and counts.
// ---------------------------------------------------------------------------
echo "\n[3] Broad types and kinds\n";
$basic = EstateTiles::byBroadType(EstateTiles::TYPE_BASIC);
$special = EstateTiles::byBroadType(EstateTiles::TYPE_SPECIAL);
assert_true(count($basic) === 23, 'there are 23 basic tiles (got ' . count($basic) . ')', $failures, $checks);
assert_true(count($special) === 7, 'there are 7 special tiles (got ' . count($special) . ')', $failures, $checks);

$production = EstateTiles::productionTiles();
$conversion = EstateTiles::conversionTiles();
$animal = EstateTiles::animalTiles();
assert_true(count($production) === 12, 'there are 12 production tiles (got ' . count($production) . ')', $failures, $checks);
assert_true(count($conversion) === 6, 'there are 6 conversion tiles (got ' . count($conversion) . ')', $failures, $checks);
assert_true(count($animal) === 6, 'there are 6 animal tiles (got ' . count($animal) . ')', $failures, $checks);
assert_true(EstateTiles::ANIMAL_TOTAL === 6, 'ANIMAL_TOTAL is 6', $failures, $checks);

// Every production/conversion/animal tile is basic; every special is one of the
// 6 special kinds.
$basicKindsOk = true;
foreach ($basic as $t) {
    if (!in_array($t['kind'], [EstateTiles::KIND_PRODUCTION, EstateTiles::KIND_CONVERSION, EstateTiles::KIND_ANIMAL], true)) {
        $basicKindsOk = false;
    }
}
assert_true($basicKindsOk, 'every basic tile is production/conversion/animal', $failures, $checks);
$specialKindsOk = true;
foreach ($special as $t) {
    if (!in_array($t['kind'], [EstateTiles::KIND_INCOME, EstateTiles::KIND_BUILD, EstateTiles::KIND_RECRUIT, EstateTiles::KIND_HIPPODROME, EstateTiles::KIND_SAIL, EstateTiles::KIND_ANIMAL], true)) {
        $specialKindsOk = false;
    }
}
assert_true($specialKindsOk, 'every special tile is one of the 6 special kinds', $failures, $checks);

// The 5 basic animals are exactly bear, giraffe, owl, cat, monkey (each value 1).
$basicAnimalNames = array_map(static fn ($t) => $t['effect']['animal'], array_filter($animal, static fn ($t) => $t['broadType'] === EstateTiles::TYPE_BASIC));
sort($basicAnimalNames);
assert_true($basicAnimalNames === ['bear', 'cat', 'giraffe', 'monkey', 'owl'], 'the 5 basic animals are bear/cat/giraffe/monkey/owl', $failures, $checks);
$basicAnimalValueOk = true;
foreach ($animal as $t) {
    if ($t['broadType'] === EstateTiles::TYPE_BASIC && (int) $t['effect']['value'] !== 1) {
        $basicAnimalValueOk = false;
    }
}
assert_true($basicAnimalValueOk, 'each basic animal has value 1', $failures, $checks);
// The Lion is the one special animal and counts as 2.
$lion = EstateTiles::byId('estate-special-lion');
assert_true($lion !== null && $lion['kind'] === EstateTiles::KIND_ANIMAL && (int) $lion['effect']['value'] === 2 && $lion['effect']['animal'] === 'lion', 'the Lion is a special animal with value 2', $failures, $checks);
$specialAnimals = array_filter($animal, static fn ($t) => $t['broadType'] === EstateTiles::TYPE_SPECIAL);
assert_true(count($specialAnimals) === 1, 'exactly one special tile (the Lion) is an animal', $failures, $checks);

// byKind / byBroadType agree with the totals.
assert_true(count(EstateTiles::byKind(EstateTiles::KIND_PRODUCTION)) === 12, 'byKind production = 12', $failures, $checks);
assert_true(count(EstateTiles::byKind(EstateTiles::KIND_CONVERSION)) === 6, 'byKind conversion = 6', $failures, $checks);
assert_true(count(EstateTiles::byKind(EstateTiles::KIND_ANIMAL)) === 6, 'byKind animal = 6', $failures, $checks);
assert_true(count(EstateTiles::byBroadType(EstateTiles::TYPE_BASIC)) === 23, 'byBroadType basic = 23', $failures, $checks);
assert_true(count(EstateTiles::byBroadType(EstateTiles::TYPE_SPECIAL)) === 7, 'byBroadType special = 7', $failures, $checks);

// byId / tilesById round-trip and reject unknown ids.
$byId = EstateTiles::tilesById();
assert_true(count($byId) === 30, 'tilesById has 30 entries', $failures, $checks);
$roundTrip = true;
foreach ($tiles as $t) {
    $found = EstateTiles::byId($t['id']);
    if ($found === null || $found['name'] !== $t['name'] || $found['kind'] !== $t['kind']) {
        $roundTrip = false;
    }
}
assert_true($roundTrip, 'byId round-trips every tile', $failures, $checks);
assert_true(EstateTiles::byId('nope') === null, 'byId returns null for an unknown id', $failures, $checks);
assert_true(!EstateTiles::isValidId('nope'), 'isValidId is false for an unknown id', $failures, $checks);
assert_true(EstateTiles::isValidId('estate-basic-horse-0'), 'isValidId is true for a known id', $failures, $checks);

// ---------------------------------------------------------------------------
// 4. Effect schema: one shape per kind, and the rulebook specifics.
// ---------------------------------------------------------------------------
echo "\n[4] Effect schema\n";

// 4a. Production: 'good' (with a Good in GOODS) or 'influence', amount 1. The 5
//     goods are exactly the PRODUCTION_GOODS, each twice, plus 2 influence.
$prodOk = true;
$prodGoodCounts = [];
$prodInfluence = 0;
foreach ($production as $t) {
    $e = $t['effect'];
    if (!array_key_exists('resource', $e) || !array_key_exists('good', $e) || !array_key_exists('amount', $e)) {
        $prodOk = false;
    }
    if ((int) $e['amount'] !== 1) {
        $prodOk = false;
    }
    if ($e['resource'] === 'good') {
        if (!in_array($e['good'], EstateTiles::PRODUCTION_GOODS, true)) {
            $prodOk = false;
        }
        $prodGoodCounts[$e['good']] = ($prodGoodCounts[$e['good']] ?? 0) + 1;
    } elseif ($e['resource'] === 'influence') {
        if ($e['good'] !== null) {
            $prodOk = false;
        }
        $prodInfluence++;
    } else {
        $prodOk = false;
    }
}
assert_true($prodOk, 'every production tile is resource(good|influence) amount 1 with valid args', $failures, $checks);
assert_true($prodInfluence === 2, 'there are 2 production-influence tiles', $failures, $checks);
$expectedGoods = [];
foreach (EstateTiles::PRODUCTION_GOODS as $g) {
    $expectedGoods[$g] = 2;
}
assert_true($prodGoodCounts === $expectedGoods, 'the 5 production goods each appear twice (10) + 2 influence = 12', $failures, $checks);
// The 5 production goods match PlayerBoard::GOODS (shared names).
assert_true(EstateTiles::PRODUCTION_GOODS === ['horse', 'wood', 'wine', 'wheat', 'stone'], 'PRODUCTION_GOODS are the 5 goods', $failures, $checks);

// 4b. Conversion: cost + gain (artisan / good-of-choice / coins), uses 1. The
//     three conversions each appear twice.
$convOk = true;
$convCounts = ['coin-to-artisan' => 0, 'influence-to-good' => 0, 'influence-to-coins' => 0];
foreach ($conversion as $t) {
    $e = $t['effect'];
    if (!isset($e['cost'], $e['gain'], $e['uses']) || (int) $e['uses'] !== 1) {
        $convOk = false;
    }
    $g = $e['gain'];
    // 'good' may be null (the non-good conversions), so use array_key_exists
    // (isset() is false for a null value).
    if (!array_key_exists('resource', $g) || !array_key_exists('amount', $g) || !array_key_exists('choice', $g) || !array_key_exists('good', $g)) {
        $convOk = false;
    }
    if ($e['cost'] === ['coins' => 1] && $g['resource'] === 'artisan' && (int) $g['amount'] === 1) {
        $convCounts['coin-to-artisan']++;
    } elseif ($e['cost'] === ['influence' => 1] && $g['resource'] === 'good' && (int) $g['amount'] === 1 && $g['choice'] === true) {
        $convCounts['influence-to-good']++;
    } elseif ($e['cost'] === ['influence' => 1] && $g['resource'] === 'coin' && (int) $g['amount'] === 2) {
        $convCounts['influence-to-coins']++;
    } else {
        $convOk = false;
    }
}
assert_true($convOk, 'every conversion has cost/gain/uses with valid args', $failures, $checks);
assert_true($convCounts['coin-to-artisan'] === 2, 'two "pay 1 Coin for 1 Artisan" conversions', $failures, $checks);
assert_true($convCounts['influence-to-good'] === 2, 'two "pay 1 Influence for 1 Good of choice" conversions', $failures, $checks);
assert_true($convCounts['influence-to-coins'] === 2, 'two "pay 1 Influence for 2 Coins" conversions', $failures, $checks);

// 4c. Animal: animal name + value.
$animalSchemaOk = true;
foreach ($animal as $t) {
    $e = $t['effect'];
    if (!array_key_exists('animal', $e) || !array_key_exists('value', $e) || !is_string($e['animal']) || $e['animal'] === '' || (int) $e['value'] < 1) {
        $animalSchemaOk = false;
    }
}
assert_true($animalSchemaOk, 'every animal tile has an animal name and a value >= 1', $failures, $checks);

// 4d. Income: resource (coin|good), amount, choice.
$income = EstateTiles::byKind(EstateTiles::KIND_INCOME);
assert_true(count($income) === 2, 'there are 2 income tiles', $failures, $checks);
$incomeOk = true;
$coinIncome = 0;
$goodIncome = 0;
foreach ($income as $t) {
    $e = $t['effect'];
    if (!isset($e['resource'], $e['amount'], $e['choice'])) {
        $incomeOk = false;
    }
    if ($e['resource'] === 'coin' && (int) $e['amount'] === 4 && $e['choice'] === false) {
        $coinIncome++;
    } elseif ($e['resource'] === 'good' && (int) $e['amount'] === 3 && $e['choice'] === true) {
        $goodIncome++;
    } else {
        $incomeOk = false;
    }
}
assert_true($incomeOk, 'every income tile has resource/amount/choice', $failures, $checks);
assert_true($coinIncome === 1, 'one income tile gives 4 Coins', $failures, $checks);
assert_true($goodIncome === 1, 'one income tile gives 3 Goods of your choice', $failures, $checks);

// 4e. The four action-mimicking special ability tiles carry their specific arg.
$build = EstateTiles::byId('estate-special-build');
$recruit = EstateTiles::byId('estate-special-recruit');
$hippo = EstateTiles::byId('estate-special-hippodrome');
$sail = EstateTiles::byId('estate-special-sail');
assert_true($build !== null && (int) $build['effect']['blocks'] === 1, 'Build places 1 building block', $failures, $checks);
assert_true($recruit !== null && (int) $recruit['effect']['coinCost'] === 0, 'Recruit waives the Coin cost (0)', $failures, $checks);
assert_true($hippo !== null && (int) $hippo['effect']['spaces'] === 2, 'Hippodrome advances up to 2 spaces', $failures, $checks);
assert_true($sail !== null && (int) $sail['effect']['power'] === 2, 'Sail spends up to 2 sail power', $failures, $checks);

// ---------------------------------------------------------------------------
// 5. Single-use tiles: exactly the 6 special ability tiles (the two Income
//    tiles + Build, Recruit, Hippodrome, Sail) — not the Lion, not any basic.
// ---------------------------------------------------------------------------
echo "\n[5] Single-use tiles\n";
$singleUse = EstateTiles::singleUseTiles();
assert_true(count($singleUse) === 6, 'there are 6 single-use tiles (got ' . count($singleUse) . ')', $failures, $checks);
$singleUseIds = array_map(static fn ($t) => $t['id'], $singleUse);
sort($singleUseIds);
$expectedSingleUse = [
    'estate-special-build',
    'estate-special-hippodrome',
    'estate-special-income-coins',
    'estate-special-income-goods',
    'estate-special-recruit',
    'estate-special-sail',
];
assert_true($singleUseIds === $expectedSingleUse, 'the single-use tiles are the 6 special ability tiles', $failures, $checks);
// Every single-use tile is special; no basic tile is single-use.
$singleUseAllSpecial = true;
foreach ($singleUse as $t) {
    if ($t['broadType'] !== EstateTiles::TYPE_SPECIAL) {
        $singleUseAllSpecial = false;
    }
}
assert_true($singleUseAllSpecial, 'every single-use tile is special', $failures, $checks);
// The Lion (a special) is NOT single-use (it is a permanent animal).
assert_true($lion !== null && $lion['singleUse'] === false, 'the Lion is not single-use', $failures, $checks);

// ---------------------------------------------------------------------------
// 6. requiresTamer + mimicsAction (rulebook p.20).
// ---------------------------------------------------------------------------
echo "\n[6] requiresTamer and mimicsAction\n";
$tamerOk = true;
foreach ($tiles as $t) {
    $expected = $t['kind'] === EstateTiles::KIND_ANIMAL;
    if (EstateTiles::requiresTamer($t['id']) !== $expected) {
        $tamerOk = false;
    }
}
assert_true($tamerOk, 'requiresTamer is true exactly for the 6 animal tiles', $failures, $checks);
assert_true(EstateTiles::requiresTamer('estate-special-lion'), 'the Lion requires a Tamer', $failures, $checks);
assert_true(!EstateTiles::requiresTamer('estate-basic-horse-0'), 'a production tile does not require a Tamer', $failures, $checks);
assert_true(!EstateTiles::requiresTamer('nope'), 'requiresTamer is false for an unknown id', $failures, $checks);

$mimicOk = true;
$expectedMimic = [
    'estate-special-build' => true,
    'estate-special-recruit' => true,
    'estate-special-hippodrome' => true,
    'estate-special-sail' => true,
    'estate-special-income-coins' => false,
    'estate-special-income-goods' => false,
    'estate-special-lion' => false,
    'estate-basic-horse-0' => false,
    'estate-basic-coin-to-artisan-0' => false,
];
foreach ($expectedMimic as $id => $expected) {
    if (EstateTiles::mimicsAction($id) !== $expected) {
        $mimicOk = false;
    }
}
assert_true($mimicOk, 'mimicsAction is true exactly for build/recruit/hippodrome/sail', $failures, $checks);
$mimicCount = 0;
foreach ($tiles as $t) {
    if (EstateTiles::mimicsAction($t['id'])) {
        $mimicCount++;
    }
}
assert_true($mimicCount === 4, 'exactly 4 tiles mimic an action', $failures, $checks);
assert_true(EstateTiles::ACTION_LIKE_KINDS === ['build', 'recruit', 'hippodrome', 'sail'], 'ACTION_LIKE_KINDS are build/recruit/hippodrome/sail', $failures, $checks);

// ---------------------------------------------------------------------------
// 7. The duplicate designs expand to the right number of uniquely-id'd copies.
// ---------------------------------------------------------------------------
echo "\n[7] Duplicate designs expand to unique copies\n";
// The 12 production + 6 conversion tiles each come in pairs; the 5 basic animals
// and 7 specials are singletons.
$copyById = [];
foreach ($tiles as $t) {
    $copyById[$t['id']] = $t;
}
// Two Horse copies: estate-basic-horse-0 and estate-basic-horse-1.
assert_true(EstateTiles::byId('estate-basic-horse-0') !== null && EstateTiles::byId('estate-basic-horse-1') !== null, 'both Horse copies exist', $failures, $checks);
assert_true(EstateTiles::byId('estate-basic-horse-0')['copy'] === 0 && EstateTiles::byId('estate-basic-horse-1')['copy'] === 1, 'the two Horse copies have copy 0 and 1', $failures, $checks);
assert_true(EstateTiles::byId('estate-basic-horse-0')['spriteRow'] !== EstateTiles::byId('estate-basic-horse-1')['spriteRow'], 'the two Horse copies use different sprite rows', $failures, $checks);
// A singleton (the Bear) has copy 0 and no '-0' variant.
$bear = EstateTiles::byId('estate-basic-bear');
assert_true($bear !== null && $bear['copy'] === 0, 'the Bear is a singleton with copy 0', $failures, $checks);
assert_true(EstateTiles::byId('estate-basic-bear-0') === null, 'a singleton has no "-0" variant', $failures, $checks);
// Count singletons vs pairs: 5 basic animals + 7 specials = 12 singletons; the
// other 18 are the 9 pairs (each pair contributes 2 tiles).
$singletons = array_filter($tiles, static fn ($t) => !preg_match('/-\d+$/', $t['id']));
assert_true(count($singletons) === 12, '12 singleton tiles (5 basic animals + 7 specials)', $failures, $checks);
$paired = array_filter($tiles, static fn ($t) => preg_match('/-\d+$/', $t['id']));
assert_true(count($paired) === 18, '18 paired tiles (9 designs x 2)', $failures, $checks);

// ---------------------------------------------------------------------------
// 8. frontEndTile: the render data (sprite + background-position + images).
// ---------------------------------------------------------------------------
echo "\n[8] frontEndTile render data\n";
$fe = EstateTiles::frontEndTile('estate-basic-horse-0');
assert_true($fe['id'] === 'estate-basic-horse-0' && $fe['name'] === 'Horse' && $fe['broadType'] === 'basic' && $fe['kind'] === 'production', 'frontEndTile carries the identity', $failures, $checks);
assert_true($fe['sprite'] === 'basic' && $fe['image'] === 'img/basic-estate-tiles.png' && $fe['backImage'] === 'img/basic-estate-tile-back.png', 'frontEndTile carries the sheet + images', $failures, $checks);
// The background-position matches spritePosition for the tile's cell.
$expectedPos = EstateTiles::spritePosition((int) $fe['spriteCol'], (int) $fe['spriteRow'], 'basic');
assert_close($fe['bgPosX'], (float) $expectedPos['x'], 'frontEndTile bgPosX matches spritePosition', $failures, $checks);
assert_close($fe['bgPosY'], (float) $expectedPos['y'], 'frontEndTile bgPosY matches spritePosition', $failures, $checks);
// A special tile uses the special sheet + images.
$feLion = EstateTiles::frontEndTile('estate-special-lion');
assert_true($feLion['sprite'] === 'special' && $feLion['image'] === 'img/special-estate-tiles.png' && $feLion['backImage'] === 'img/special-estate-tile-back.png', 'a special tile uses the special sheet + images', $failures, $checks);
assert_true($feLion['kind'] === 'animal' && $feLion['singleUse'] === false, 'the Lion front-end data is an animal, not single-use', $failures, $checks);
// Unknown id throws.
$feThrows = true;
try {
    EstateTiles::frontEndTile('nope');
    $feThrows = false;
} catch (\RuntimeException $e) {
    // expected
}
assert_true($feThrows, 'frontEndTile throws for an unknown id', $failures, $checks);
// Every tile's front-end data is well-formed (image exists, position in range).
$feAllOk = true;
foreach ($tiles as $t) {
    $fe = EstateTiles::frontEndTile($t['id']);
    if (str_starts_with($fe['image'], 'img/') === false || str_starts_with($fe['backImage'], 'img/') === false) {
        $feAllOk = false;
    }
    if ($fe['bgPosX'] < 0 || $fe['bgPosX'] > 100 || $fe['bgPosY'] < 0 || $fe['bgPosY'] > 100) {
        $feAllOk = false;
    }
}
assert_true($feAllOk, 'every tile has well-formed front-end render data', $failures, $checks);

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
