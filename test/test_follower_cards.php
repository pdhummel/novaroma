<?php
/**
 * Standalone test for Bga\Games\NovaRoma\FollowerCards.
 *
 * Run from the project root:  php test/test_follower_cards.php
 *
 * Requires only the FollowerCards class (no BGA framework, no database).
 * Exits non-zero if any assertion fails.
 *
 * The card catalog (names, types, sprite cells, effects) is checked against the
 * rulebook "FOLLOWER CARD INDEX" (pp.18-19): 13 End-Game, 21 Once-Per-Round and
 * 6 Permanent cards, 40 in total, laid out 9 x 5 in img/follower-cards.jpg with
 * the last row holding only 4 cards.
 */
declare(strict_types=1);

namespace Bga\Games\NovaRoma;

// Load the class under test directly.
require __DIR__ . '/../modules/php/FollowerCards.php';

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

echo "== FollowerCards tests ==\n";

// ---------------------------------------------------------------------------
// 1. Data shape: 40 cards, 9x5 sprite, ids line up, required keys present.
// ---------------------------------------------------------------------------
echo "\n[1] Static data shape\n";
assert_true(count(FollowerCards::CARDS) === 40, 'there are 40 follower cards', $failures, $checks);
assert_true(FollowerCards::TOTAL === count(FollowerCards::CARDS), 'TOTAL matches the number of cards', $failures, $checks);
assert_true(FollowerCards::SPRITE_COLS === 9, 'sprite has 9 columns', $failures, $checks);
assert_true(FollowerCards::SPRITE_ROWS === 5, 'sprite has 5 rows', $failures, $checks);
assert_true(FollowerCards::OFFER_SIZE === 4, 'the offer holds 4 cards', $failures, $checks);
assert_true(FollowerCards::START_IN_HAND === 2, 'each player starts with 2 followers', $failures, $checks);
assert_true(FollowerCards::HAND_MAX === 6, 'hand max is 6', $failures, $checks);
assert_true(FollowerCards::ROW_MAX === 7, 'follower row max is 7', $failures, $checks);

$ids = array_map(static fn ($c) => $c['id'], FollowerCards::CARDS);
assert_true(count($ids) === count(array_unique($ids)), 'card DOM ids are unique', $failures, $checks);
assert_true(count($ids) === 40, 'all 40 ids are present', $failures, $checks);
// Every id is 'follower-<slug>' (lowercase, hyphenated, non-empty).
$idsWellFormed = true;
foreach ($ids as $id) {
    if (!preg_match("/^follower-[a-z0-9]+(-[a-z0-9]+)*$/", $id)) {
        $idsWellFormed = false;
    }
}
assert_true($idsWellFormed, 'every card id matches follower-<slug>', $failures, $checks);

// Every card carries the required keys with the right shape.
$keysOk = true;
$required = ['id', 'name', 'type', 'spriteCol', 'spriteRow', 'effect', 'text'];
foreach (FollowerCards::CARDS as $c) {
    foreach ($required as $k) {
        if (!array_key_exists($k, $c)) {
            $keysOk = false;
        }
    }
    if ($c['type'] !== FollowerCards::TYPE_END_GAME
        && $c['type'] !== FollowerCards::TYPE_ONCE_PER_ROUND
        && $c['type'] !== FollowerCards::TYPE_PERMANENT) {
        $keysOk = false;
    }
    if (!is_string($c['text']) || $c['text'] === '') {
        $keysOk = false;
    }
    // The effect is a discriminated union with trigger/kind/args/cost.
    $e = $c['effect'];
    if (!array_key_exists('trigger', $e) || !array_key_exists('kind', $e)
        || !array_key_exists('args', $e) || !array_key_exists('cost', $e)) {
        $keysOk = false;
    }
}
assert_true($keysOk, 'every card has id/name/type/sprite/effect/text with an effect schema', $failures, $checks);

// Every card's sprite cell is inside the 9x5 sprite.
$cellsOk = true;
foreach (FollowerCards::CARDS as $c) {
    if ($c['spriteCol'] < 0 || $c['spriteCol'] >= FollowerCards::SPRITE_COLS) {
        $cellsOk = false;
    }
    if ($c['spriteRow'] < 0 || $c['spriteRow'] >= FollowerCards::SPRITE_ROWS) {
        $cellsOk = false;
    }
}
assert_true($cellsOk, 'every card sprite cell is within the 9x5 sprite', $failures, $checks);

// No two cards share a sprite cell (the layout is a partial 9x5 grid, 40 used).
$cellKeys = array_map(
    static fn ($c) => $c['spriteCol'] . ',' . $c['spriteRow'],
    FollowerCards::CARDS
);
assert_true(count($cellKeys) === count(array_unique($cellKeys)), 'no two cards share a sprite cell', $failures, $checks);

// The layout is row-major: rows 0-3 are full (9 cards each), row 4 has 4.
$byRow = array_count_values(array_map(static fn ($c) => $c['spriteRow'], FollowerCards::CARDS));
assert_true(($byRow[0] ?? 0) === 9 && ($byRow[1] ?? 0) === 9 && ($byRow[2] ?? 0) === 9, 'rows 0-2 each hold 9 cards', $failures, $checks);
assert_true(($byRow[3] ?? 0) === 9, 'row 3 holds 9 cards', $failures, $checks);
assert_true(($byRow[4] ?? 0) === 4, 'row 4 holds the final 4 cards', $failures, $checks);
assert_true(($byRow[3] ?? 0) + ($byRow[4] ?? 0) + ($byRow[0] ?? 0) + ($byRow[1] ?? 0) + ($byRow[2] ?? 0) === 40, 'the five rows total 40 cards', $failures, $checks);
// Row 4 uses only columns 0-3.
$row4Cols = array_map(static fn ($c) => $c['spriteCol'], array_filter(FollowerCards::CARDS, static fn ($c) => $c['spriteRow'] === 4));
sort($row4Cols);
assert_true($row4Cols === [0, 1, 2, 3], 'row 4 occupies columns 0-3', $failures, $checks);

// ---------------------------------------------------------------------------
// 2. spritePosition formula (the front/back shared contract).
//    For an N-column grid, column C -> C * 100 / (N-1); 5 rows -> 0/25/50/75/100.
// ---------------------------------------------------------------------------
echo "\n[2] spritePosition formula\n";
$cases = [
    [0, 0, 0.0, 0.0],
    [1, 0, 12.5, 0.0],
    [8, 0, 100.0, 0.0],
    [0, 1, 0.0, 25.0],
    [0, 4, 0.0, 100.0],
    [4, 2, 50.0, 50.0],
    [8, 4, 100.0, 100.0],
];
foreach ($cases as [$c, $r, $ex, $ey]) {
    $p = FollowerCards::spritePosition($c, $r);
    assert_close($p['x'], $ex, "col $c -> x=$ex", $failures, $checks);
    assert_close($p['y'], $ey, "row $r -> y=$ey", $failures, $checks);
}
// Out-of-range cells throw.
$throws = true;
foreach ([[-1, 0], [9, 0], [0, -1], [0, 5], [10, 5]] as $bad) {
    try {
        FollowerCards::spritePosition($bad[0], $bad[1]);
        $throws = false;
    } catch (\InvalidArgumentException $e) {
        // expected
    }
}
assert_true($throws, 'spritePosition throws for out-of-range cells', $failures, $checks);

// ---------------------------------------------------------------------------
// 3. Reward types: counts and the exact rulebook classification.
// ---------------------------------------------------------------------------
echo "\n[3] Reward types (13 End-Game, 21 Once-Per-Round, 6 Permanent)\n";
$end = array_map(static fn ($c) => $c['name'], FollowerCards::endGameCards());
$once = array_map(static fn ($c) => $c['name'], FollowerCards::oncePerRoundCards());
$perm = array_map(static fn ($c) => $c['name'], FollowerCards::permanentCards());
sort($end); sort($once); sort($perm);

assert_true(count($end) === 13, 'there are 13 End-Game cards (got ' . count($end) . ')', $failures, $checks);
assert_true(count($once) === 21, 'there are 21 Once-Per-Round cards (got ' . count($once) . ')', $failures, $checks);
assert_true(count($perm) === 6, 'there are 6 Permanent cards (got ' . count($perm) . ')', $failures, $checks);
assert_true(count($end) + count($once) + count($perm) === 40, 'the three types total 40', $failures, $checks);

$expectedEnd = [
    'Carpenter', 'Grape Grower', 'Historian', 'Horse Breeder', 'Marble Dealer',
    'Minter', 'Musician', 'Noblewoman', 'Princeps', 'Procurator', 'Ship Captain',
    'Veterinarian', 'Wheat Dealer',
];
$expectedOnce = [
    'Architect', 'Baker', 'Cook', 'Engineer', 'Harbor Master', 'Legatus', 'Mercenary',
    'Messenger', 'Oracle', 'Physician', 'Priestess', 'Recruiter', 'Senator',
    'Shipwright', 'Shopkeeper', 'Stable Master', 'Stone Cutter', 'Translator', 'Tutor',
    'Vintner', 'Wood Cutter',
];
$expectedPerm = [
    'Cartographer', 'Gambler', 'Jeweler', 'Sculptor', 'Singer', 'Tamer',
];
assert_true($end === $expectedEnd, 'End-Game set matches the rulebook index', $failures, $checks);
assert_true($once === $expectedOnce, 'Once-Per-Round set matches the rulebook index', $failures, $checks);
assert_true($perm === $expectedPerm, 'Permanent set matches the rulebook index', $failures, $checks);

// byType / isType agree with the sets.
assert_true(count(FollowerCards::byType(FollowerCards::TYPE_END_GAME)) === 13, 'byType end_game = 13', $failures, $checks);
assert_true(FollowerCards::isType('follower-translator', FollowerCards::TYPE_ONCE_PER_ROUND), 'Translator is once_per_round', $failures, $checks);
assert_true(!FollowerCards::isType('follower-translator', FollowerCards::TYPE_END_GAME), 'Translator is not end_game', $failures, $checks);
assert_true(FollowerCards::isType('follower-princeps', FollowerCards::TYPE_END_GAME), 'Princeps is end_game', $failures, $checks);

// cardsById / byId round-trip and reject unknown ids.
$byId = FollowerCards::cardsById();
assert_true(count($byId) === 40, 'cardsById has 40 entries', $failures, $checks);
$roundTrip = true;
foreach (FollowerCards::CARDS as $c) {
    $found = FollowerCards::byId($c['id']);
    if ($found === null || $found['name'] !== $c['name']) {
        $roundTrip = false;
    }
}
assert_true($roundTrip, 'byId round-trips every card', $failures, $checks);
assert_true(FollowerCards::byId('nope') === null, 'byId returns null for an unknown id', $failures, $checks);
assert_true(!FollowerCards::isValidId('nope'), 'isValidId is false for an unknown id', $failures, $checks);

// ---------------------------------------------------------------------------
// 4. Effect schema: triggers, kinds, and the special subsets.
// ---------------------------------------------------------------------------
echo "\n[4] Effect schema\n";

// 4a. End-Game cards have no trigger and a valid end-game kind + args.
$endEffectOk = true;
foreach (FollowerCards::endGameCards() as $c) {
    $e = $c['effect'];
    if ($e['trigger'] !== null) {
        $endEffectOk = false;
    }
    if ($e['kind'] !== FollowerCards::EFFECT_END_GAME_PER && $e['kind'] !== FollowerCards::EFFECT_END_GAME_THRESHOLD) {
        $endEffectOk = false;
    }
    if ($e['cost'] !== null) {
        $endEffectOk = false; // End-Game cards are free to score.
    }
    if ($e['kind'] === FollowerCards::EFFECT_END_GAME_PER) {
        foreach (['base', 'per', 'metric', 'divisor', 'round'] as $k) {
            if (!array_key_exists($k, $e['args'])) {
                $endEffectOk = false;
            }
        }
        if (!in_array($e['args']['metric'], array_merge(FollowerCards::METRIC_GOODS, [
            FollowerCards::METRIC_ESTATE_TILES, FollowerCards::METRIC_ANIMAL_TILES,
            FollowerCards::METRIC_FOLLOWER_ROW, FollowerCards::METRIC_BUILDING_CONTRACTS,
            FollowerCards::METRIC_SHIPPING_CONTRACTS, FollowerCards::METRIC_HIPPODROME_STEPS,
        ]), true)) {
            $endEffectOk = false;
        }
    }
    if ($e['kind'] === FollowerCards::EFFECT_END_GAME_THRESHOLD) {
        foreach (['metric', 'min', 'award'] as $k) {
            if (!array_key_exists($k, $e['args'])) {
                $endEffectOk = false;
            }
        }
    }
}
assert_true($endEffectOk, 'every End-Game card has trigger=null, an end-game kind, valid args and no cost', $failures, $checks);

// The two threshold cards are Minter (coins) and Noblewoman (influence).
$minter = FollowerCards::byId('follower-minter')['effect'];
$noblewoman = FollowerCards::byId('follower-noblewoman')['effect'];
assert_true($minter['kind'] === FollowerCards::EFFECT_END_GAME_THRESHOLD && $minter['args']['metric'] === FollowerCards::METRIC_COINS && $minter['args']['min'] === 6 && $minter['args']['award'] === 4, 'Minter: 4 VP if >= 6 coins', $failures, $checks);
assert_true($noblewoman['kind'] === FollowerCards::EFFECT_END_GAME_THRESHOLD && $noblewoman['args']['metric'] === FollowerCards::METRIC_INFLUENCE && $noblewoman['args']['min'] === 6 && $noblewoman['args']['award'] === 4, 'Noblewoman: 4 VP if >= 6 influence', $failures, $checks);

// Princeps and Procurator divide by 2 (rounded down).
$princeps = FollowerCards::byId('follower-princeps')['effect'];
$procurator = FollowerCards::byId('follower-procurator')['effect'];
assert_true($princeps['args']['divisor'] === 2 && $princeps['args']['round'] === 'down' && $princeps['args']['base'] === 0 && $princeps['args']['metric'] === FollowerCards::METRIC_HIPPODROME_STEPS, 'Princeps: floor(steps/2), base 0', $failures, $checks);
assert_true($procurator['args']['divisor'] === 2 && $procurator['args']['round'] === 'down' && $procurator['args']['base'] === 1 && $procurator['args']['metric'] === FollowerCards::METRIC_BUILDING_CONTRACTS, 'Procurator: 1 + floor(contracts/2)', $failures, $checks);

// The 6 "1 + 1 per <good/animal>" cards: base 1, per 1, divisor 1.
$perGood = [
    'follower-carpenter' => FollowerCards::METRIC_WOOD,
    'follower-grape-grower' => FollowerCards::METRIC_WINE,
    'follower-wheat-dealer' => FollowerCards::METRIC_WHEAT,
    'follower-marble-dealer' => FollowerCards::METRIC_STONE,
    'follower-horse-breeder' => FollowerCards::METRIC_HORSE,
    'follower-veterinarian' => FollowerCards::METRIC_ANIMAL_TILES,
];
$perGoodOk = true;
foreach ($perGood as $id => $metric) {
    $e = FollowerCards::byId($id)['effect'];
    if ($e['kind'] !== FollowerCards::EFFECT_END_GAME_PER
        || $e['args']['base'] !== 1 || $e['args']['per'] !== 1
        || $e['args']['divisor'] !== 1 || $e['args']['metric'] !== $metric) {
        $perGoodOk = false;
    }
}
assert_true($perGoodOk, 'the 6 "1 + 1 per" End-Game cards have base 1 / per 1 / divisor 1 and the right metric', $failures, $checks);

// 4b. Triggered cards (Once-Per-Round + Permanent) name one of the 8 actions —
// except the Tamer, the one permanent card whose effect is a permission (place
// Artisans on Animal Tiles) rather than a per-action reward, so its trigger is null.
$triggeredOk = true;
$nullTriggerCount = 0;
foreach (array_merge(FollowerCards::oncePerRoundCards(), FollowerCards::permanentCards()) as $c) {
    $e = $c['effect'];
    if ($e['trigger'] === null) {
        $nullTriggerCount++;
        continue;
    }
    if (!in_array($e['trigger'], FollowerCards::ACTIONS, true)) {
        $triggeredOk = false;
    }
}
assert_true($triggeredOk, 'every non-null follower trigger is one of the 8 actions', $failures, $checks);
assert_true($nullTriggerCount === 1, 'exactly one triggered card (the Tamer) has no action trigger', $failures, $checks);

// 4c. The 8 "+1 power" cards: exactly one per action (the power formula, p.7).
$power = FollowerCards::powerFollowers();
assert_true(count($power) === 8, 'there are 8 "+1 power" follower cards (got ' . count($power) . ')', $failures, $checks);
$powerPerAction = true;
$powerTriggers = [];
foreach ($power as $c) {
    $powerTriggers[] = $c['effect']['trigger'];
    if ($c['effect']['kind'] !== FollowerCards::EFFECT_GAIN_POWER || $c['effect']['args']['amount'] !== 1) {
        $powerPerAction = false;
    }
}
sort($powerTriggers);
$actionsSorted = FollowerCards::ACTIONS;
sort($actionsSorted);
assert_true($powerTriggers === $actionsSorted, 'each of the 8 actions has exactly one "+1 power" follower', $failures, $checks);
assert_true($powerPerAction, 'every power follower is gain_power with amount 1', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_RECRUIT)['id'] === 'follower-translator', 'Recruit power follower is Translator', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_TRADE)['id'] === 'follower-shopkeeper', 'Trade power follower is Shopkeeper', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_PETITION)['id'] === 'follower-priestess', 'Petition power follower is Priestess', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_BUILD)['id'] === 'follower-engineer', 'Build power follower is Engineer', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_SAIL)['id'] === 'follower-shipwright', 'Sail power follower is Shipwright', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_RACE)['id'] === 'follower-mercenary', 'Race power follower is Mercenary', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_PRODUCE)['id'] === 'follower-tutor', 'Produce power follower is Tutor', $failures, $checks);
assert_true(FollowerCards::powerFollowerForAction(FollowerCards::ACTION_UPGRADE)['id'] === 'follower-senator', 'Upgrade power follower is Senator', $failures, $checks);

// 4d. Petition followers (only these may activate via Petition, p.9).
$petition = array_map(static fn ($c) => $c['id'], FollowerCards::petitionFollowers());
sort($petition);
assert_true($petition === ['follower-oracle', 'follower-priestess', 'follower-singer'], 'petition followers are Priestess, Singer, Oracle', $failures, $checks);

// 4e. The 5 permanent "+1 coin" action cards.
$coinActions = [
    FollowerCards::ACTION_RACE => 'follower-gambler',
    FollowerCards::ACTION_SAIL => 'follower-cartographer',
    FollowerCards::ACTION_BUILD => 'follower-sculptor',
    FollowerCards::ACTION_PRODUCE => 'follower-jeweler',
    FollowerCards::ACTION_PETITION => 'follower-singer',
];
$coinOk = true;
foreach ($coinActions as $action => $id) {
    $card = FollowerCards::byId($id);
    if ($card === null || $card['type'] !== FollowerCards::TYPE_PERMANENT
        || $card['effect']['trigger'] !== $action
        || $card['effect']['kind'] !== FollowerCards::EFFECT_GAIN_COIN
        || $card['effect']['args']['amount'] !== 1) {
        $coinOk = false;
    }
}
assert_true($coinOk, 'the 5 permanent "+1 coin" cards map to their action (Race/Sail/Build/Produce/Petition)', $failures, $checks);

// 4f. The 4 pay-1-coin "place an available Artisan" cards.
$placeArtisan = [
    'follower-architect' => FollowerCards::ACTION_BUILD,
    'follower-harbor-master' => FollowerCards::ACTION_SAIL,
    'follower-legatus' => FollowerCards::ACTION_RACE,
    'follower-recruiter' => FollowerCards::ACTION_UPGRADE,
];
$placeOk = true;
foreach ($placeArtisan as $id => $action) {
    $card = FollowerCards::byId($id);
    if ($card === null || $card['type'] !== FollowerCards::TYPE_ONCE_PER_ROUND
        || $card['effect']['trigger'] !== $action
        || $card['effect']['kind'] !== FollowerCards::EFFECT_PLACE_ARTISAN
        || $card['effect']['cost'] !== ['coins' => 1]) {
        $placeOk = false;
    }
}
assert_true($placeOk, 'the 4 pay-1-coin cards are place_artisan with a 1-coin cost', $failures, $checks);
// Only those 4 cards have a cost.
$costed = array_filter(FollowerCards::CARDS, static fn ($c) => $c['effect']['cost'] !== null);
$costedIds = array_map(static fn ($c) => $c['id'], $costed);
sort($costedIds);
$expectedCosted = array_keys($placeArtisan);
sort($expectedCosted);
assert_true($costedIds === $expectedCosted, 'exactly the 4 place-artisan cards have a cost', $failures, $checks);

// 4g. The "gain a specific good" cards name the right good.
$gainGood = [
    'follower-vintner' => FollowerCards::METRIC_WINE,
    'follower-baker' => FollowerCards::METRIC_WHEAT,
    'follower-stable-master' => FollowerCards::METRIC_HORSE,
    'follower-wood-cutter' => FollowerCards::METRIC_WOOD,
    'follower-stone-cutter' => FollowerCards::METRIC_STONE,
];
$gainGoodOk = true;
foreach ($gainGood as $id => $good) {
    $e = FollowerCards::byId($id)['effect'];
    if ($e['kind'] !== FollowerCards::EFFECT_GAIN_GOOD || $e['args']['good'] !== $good
        || $e['args']['amount'] !== 1 || $e['trigger'] !== FollowerCards::ACTION_TRADE) {
        $gainGoodOk = false;
    }
}
assert_true($gainGoodOk, 'the 5 "gain a good" cards name the right good on Trade', $failures, $checks);

// 4h. The "gain 1 influence" and "gain a good of choice" cards.
$cook = FollowerCards::byId('follower-cook')['effect'];
$oracle = FollowerCards::byId('follower-oracle')['effect'];
$messenger = FollowerCards::byId('follower-messenger')['effect'];
assert_true($cook['kind'] === FollowerCards::EFFECT_GAIN_INFLUENCE && $cook['trigger'] === FollowerCards::ACTION_RECRUIT, 'Cook: +1 influence on Recruit', $failures, $checks);
assert_true($oracle['kind'] === FollowerCards::EFFECT_GAIN_INFLUENCE && $oracle['trigger'] === FollowerCards::ACTION_PETITION, 'Oracle: +1 influence on Petition', $failures, $checks);
assert_true($messenger['kind'] === FollowerCards::EFFECT_GAIN_GOOD_CHOICE && $messenger['trigger'] === FollowerCards::ACTION_UPGRADE && $messenger['args']['amount'] === 1, 'Messenger: +1 good of choice on Upgrade', $failures, $checks);

// 4i. The Physician (waive artisan cost) and the Tamer (allow animal artisan).
$physician = FollowerCards::byId('follower-physician')['effect'];
$tamer = FollowerCards::byId('follower-tamer');
assert_true($physician['kind'] === FollowerCards::EFFECT_WAIVE_ARTISAN_COST && $physician['trigger'] === FollowerCards::ACTION_BUILD, 'Physician: waive artisan cost on Build', $failures, $checks);
assert_true($tamer['effect']['kind'] === FollowerCards::EFFECT_ALLOW_ANIMAL_ARTISAN && $tamer['effect']['trigger'] === null && $tamer['type'] === FollowerCards::TYPE_PERMANENT, 'Tamer: allow animal-artisan, not action-triggered', $failures, $checks);

// triggeredByAction covers both once-per-round and permanent for an action.
$trade = array_map(static fn ($c) => $c['id'], FollowerCards::triggeredByAction(FollowerCards::ACTION_TRADE));
sort($trade);
assert_true(in_array('follower-shopkeeper', $trade, true) && in_array('follower-baker', $trade, true) && in_array('follower-vintner', $trade, true) && in_array('follower-wood-cutter', $trade, true) && in_array('follower-stone-cutter', $trade, true) && in_array('follower-stable-master', $trade, true), 'Trade triggers its 6 followers (power + 5 goods)', $failures, $checks);

// ---------------------------------------------------------------------------
// 5. Deck shuffle + DB insert (mirrors the Emperor stack builders).
// ---------------------------------------------------------------------------
echo "\n[5] Deck shuffle + SQL shape\n";

// buildRandomFollowerOrder: a permutation of the 40 ids, over many shuffles.
$N = 500;
$permOk = true;
$seenOrders = [];
for ($i = 0; $i < $N; $i++) {
    $order = FollowerCards::buildRandomFollowerOrder();
    if (count($order) !== 40) {
        $permOk = false;
        break;
    }
    if (count(array_unique($order)) !== 40) {
        $permOk = false;
        break;
    }
    if (array_diff($order, $ids) !== [] || array_diff($ids, $order) !== []) {
        $permOk = false;
        break;
    }
    $seenOrders[implode(',', $order)] = true;
}
assert_true($permOk, "buildRandomFollowerOrder always permutes the 40 ids (saw " . count($seenOrders) . " distinct orders)", $failures, $checks);
assert_true(count($seenOrders) >= 30, "follower shuffle produces variety (saw " . count($seenOrders) . " distinct orders)", $failures, $checks);

// followerDeckPlacement: one entry per card in the order, top first, each with
// its deck position (0 = top) and the sprite cell for its background-position.
$order = FollowerCards::buildRandomFollowerOrder();
$deck = FollowerCards::followerDeckPlacement($order);
assert_true(count($deck) === 40, 'followerDeckPlacement has one entry per card', $failures, $checks);
$deckOk = true;
$deckIds = [];
for ($i = 0; $i < count($deck); $i++) {
    $d = $deck[$i];
    if ((int)$d['position'] !== $i) {
        $deckOk = false;
        break;
    }
    if ((string)$d['id'] !== (string)$order[$i]) {
        $deckOk = false;
        break;
    }
    $deckIds[] = (string)$d['id'];
    $card = FollowerCards::byId($d['id']);
    $sprite = FollowerCards::spritePosition((int)$card['spriteCol'], (int)$card['spriteRow']);
    if (abs((float)$d['bgPosX'] - (float)$sprite['x']) > 1e-6 || abs((float)$d['bgPosY'] - (float)$sprite['y']) > 1e-6) {
        $deckOk = false;
        break;
    }
}
assert_true($deckOk, 'followerDeckPlacement positions and sprite cells are correct', $failures, $checks);
assert_true(count($deckIds) === count(array_unique($deckIds)), 'followerDeckPlacement ids are unique', $failures, $checks);

// buildFollowerDeckInsertValues: one 9-field tuple per card, in deck order:
//   (deck_position, follower_id_str, follower_name, type, bg_pos_x, bg_pos_y,
//    location, owner_player_id, location_arg)
// With no deal, every card is a draw-deck card (location 'deck', owner 0, arg 0).
$sql = FollowerCards::buildFollowerDeckInsertValues($deck);
$tuples = preg_match_all("/\(([^()]*)\)/", $sql, $m) ? $m[1] : [];
assert_true(count($tuples) === 40, "deck SQL has one tuple per card (got " . count($tuples) . ")", $failures, $checks);
$tupOk = true;
foreach ($tuples as $idx => $tuple) {
    $fields = explode(", ", $tuple);
    if (count($fields) !== 9) {
        $tupOk = false;
        $failures[] = "deck tuple #$idx has " . count($fields) . " fields, expected 9";
        continue;
    }
    // field 0: deck_position (integer).
    if (!preg_match("/^-?\d+$/", $fields[0])) {
        $tupOk = false;
        $failures[] = "deck tuple #$idx deck_position not integer";
    }
    // fields 1-3 are quoted strings (id, name, type).
    for ($f = 1; $f <= 3; $f++) {
        if (!preg_match("/^'[^']*'$/", $fields[$f])) {
            $tupOk = false;
            $failures[] = "deck tuple #$idx field $f not a quoted string";
        }
    }
    // fields 4-5 are numbers (bg_pos_x, bg_pos_y).
    for ($f = 4; $f <= 5; $f++) {
        if (!preg_match("/^-?\d+(\.\d+)?$/", $fields[$f])) {
            $tupOk = false;
            $failures[] = "deck tuple #$idx field $f not a number";
        }
    }
    // field 6: location (a quoted location; 'deck' here, since there is no deal).
    if (!preg_match("/^'(deck|offer|hand|row|discard)'$/", $fields[6]) || $fields[6] !== "'deck'") {
        $tupOk = false;
        $failures[] = "deck tuple #$idx location is " . $fields[6] . ", expected 'deck' (no deal)";
    }
    // fields 7-8: owner_player_id and location_arg (integers, 0/0 with no deal).
    for ($f = 7; $f <= 8; $f++) {
        if (!preg_match("/^-?\d+$/", $fields[$f])) {
            $tupOk = false;
            $failures[] = "deck tuple #$idx field $f not an integer";
        }
    }
    if ($fields[7] !== "0" || $fields[8] !== "0") {
        $tupOk = false;
        $failures[] = "deck tuple #$idx owner/arg are " . $fields[7] . "/" . $fields[8] . ", expected 0/0 (no deal)";
    }
}
assert_true($tupOk, 'every deck tuple has 9 well-typed values in INSERT column order', $failures, $checks);
assert_true(str_starts_with($sql, "(") && str_ends_with($sql, ")"), 'deck SQL starts with ( and ends with )', $failures, $checks);
assert_true(!preg_match('/\d+\.\d{5,}/', $sql), 'no over-long float literals in deck SQL', $failures, $checks);
// The SQL must reference every card id.
$allRefs = true;
foreach (FollowerCards::CARDS as $c) {
    if (!str_contains($sql, "'" . $c['id'] . "'")) {
        $allRefs = false;
    }
}
assert_true($allRefs, 'deck SQL references every card id', $failures, $checks);

// A single-card placement (no deal) builds a well-formed 1-tuple, in the
// 9-column order, with the draw-deck defaults (location 'deck', owner 0, arg 0).
$one = FollowerCards::followerDeckPlacement(['follower-translator']);
$oneSql = FollowerCards::buildFollowerDeckInsertValues($one);
assert_true(substr_count($oneSql, "),(") + 1 === 1, 'single-card deck SQL has 1 tuple', $failures, $checks);
assert_true(
    $oneSql === "(0, 'follower-translator', 'Translator', 'once_per_round', 0, 0, 'deck', 0, 0)",
    'single-card tuple is well-formed in 9-column order: ' . $oneSql
    , $failures,
    $checks
);

// An unknown id in the order throws (guards a corrupt shuffle).
$throwsUnknown = true;
try {
    FollowerCards::followerDeckPlacement(['nope']);
    $throwsUnknown = false;
} catch (\RuntimeException $e) {
    // expected
}
assert_true($throwsUnknown, 'followerDeckPlacement throws for an unknown id', $failures, $checks);

// -----------------------------------------------------------------------
// startingHandDeal + buildFollowerDeckInsertValues with a deal: deal
// START_IN_HAND cards to each player from the top of the shuffled deck, in
// player order, with the hand index (slot) per card; the dealt cards become
// hand rows and the undealt cards stay in the deck.
// -----------------------------------------------------------------------
$dealOrder = array_map(static fn ($c) => $c['id'], FollowerCards::CARDS); // ids in deck order 0..39
$dealPlayers = [10, 20, 30, 40];
$deal = FollowerCards::startingHandDeal($dealOrder, $dealPlayers);
assert_true(
    count($deal) === FollowerCards::START_IN_HAND * count($dealPlayers),
    'startingHandDeal deals START_IN_HAND * playerCount cards',
    $failures,
    $checks
);
$dealOk = true;
foreach ($dealPlayers as $pi => $playerId) {
    for ($slot = 0; $slot < FollowerCards::START_IN_HAND; $slot++) {
        $i = $pi * FollowerCards::START_IN_HAND + $slot;
        $entry = $deal[$i] ?? null;
        if (
            $entry === null
            || (int) $entry['position'] !== $i
            || $entry['id'] !== $dealOrder[$i]
            || (int) $entry['playerId'] !== (int) $playerId
            || (int) $entry['handIndex'] !== $slot
        ) {
            $dealOk = false;
            $failures[] = "deal entry #$i is wrong: " . json_encode($entry);
        }
    }
}
assert_true($dealOk, 'startingHandDeal assigns the right card / owner / slot to each hand position', $failures, $checks);
// The deal runs top-first and contiguous: positions 0..(START_IN_HAND * N - 1).
$dealPositions = array_map(static fn ($e) => (int) $e['position'], $deal);
assert_true(
    $dealPositions === range(0, FollowerCards::START_IN_HAND * count($dealPlayers) - 1),
    'the deal takes the top START_IN_HAND * N cards (contiguous positions 0..7)',
    $failures,
    $checks
);
// An out-of-cards deal is short, not fatal (guards a misconfigured game).
$shortDeal = FollowerCards::startingHandDeal(['only-one-card'], [10, 20, 30, 40]);
assert_true(count($shortDeal) === 1, 'startingHandDeal stops when the deck runs out (1 card for 4 players)', $failures, $checks);

// buildFollowerDeckInsertValues with a deal: the dealt cards become hand rows
// (location 'hand', the owner, the slot); the undealt cards stay in the deck
// (location 'deck', owner 0, arg 0).
$dealPlacement = FollowerCards::followerDeckPlacement($dealOrder);
$dealSql = FollowerCards::buildFollowerDeckInsertValues($dealPlacement, $deal);
$dealTuples = preg_match_all("/\(([^()]*)\)/", $dealSql, $m) ? $m[1] : [];
assert_true(count($dealTuples) === FollowerCards::TOTAL, 'deal INSERT still has one tuple per card', $failures, $checks);
$handCount = 0;
$dealTuplesOk = true;
$dealtCount = FollowerCards::START_IN_HAND * count($dealPlayers);
foreach ($dealTuples as $tuple) {
    $fields = explode(", ", $tuple);
    if (count($fields) !== 9) {
        $dealTuplesOk = false;
        continue;
    }
    $pos = (int) $fields[0];
    if ($pos < $dealtCount) {
        // A dealt card: location 'hand', a real owner (10/20/30/40), a slot 0/1.
        $handCount++;
        if ($fields[6] !== "'hand'" || !preg_match("/^(10|20|30|40)$/", $fields[7]) || !preg_match("/^[01]$/", $fields[8])) {
            $dealTuplesOk = false;
            $failures[] = "deal tuple at pos $pos is not a proper hand row: " . $tuple;
        }
    } elseif ($fields[6] !== "'deck'" || $fields[7] !== "0" || $fields[8] !== "0") {
        // An undealt card: stays in the deck (owner 0, arg 0).
        $dealTuplesOk = false;
        $failures[] = "undealt tuple at pos $pos is not deck/0/0: " . $tuple;
    }
}
assert_true($dealTuplesOk, 'deal INSERT marks dealt cards as hands and the rest as deck', $failures, $checks);
assert_true($handCount === $dealtCount, "the deal INSERT has START_IN_HAND * N hand rows (got $handCount)", $failures, $checks);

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
