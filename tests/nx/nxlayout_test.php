<?php
/**
 * Tests for assess2/nxlayout.php and its use in AssessInfo and AssessRecord (fork-only). Run from
 * the repo root:
 *
 *   php tests/nx/nxlayout_test.php
 *
 * The reading of the layout, the deal and the gates are tested on their own. With NX_TEST_DSN
 * (and NX_TEST_USER / NX_TEST_PASS) naming a scratch MySQL database that has the imas_* tables
 * (imathas-nx's imas_e2e has them; its nxtest does not), AssessInfo also deals real versions
 * there and AssessRecord gates and hands in parts of real records: it writes a course,
 * assessments, questions and layout rows, and deletes them after. nx_question_layout is created
 * if missing (as nx's migration 0030 makes it), and imas_assessment_records is shadowed by a
 * temporary table of the engine's own shape, so no record is written to the real one.
 */
error_reporting(E_ALL);
require_once __DIR__ . '/../../includes/Rand.php';
require_once __DIR__ . '/../../includes/sanitize.php';
require_once __DIR__ . '/../../assess2/nxcopies.php';
require_once __DIR__ . '/../../assess2/nxlayout.php';

$GLOBALS['myrights'] = 100;
$GLOBALS['courseenddate'] = 2000000000; // init.php sets it for AssessInfo
$failed = 0;
$passed = 0;
function check($ok, $what) {
    global $failed, $passed;
    if ($ok) { $passed++; return; }
    $failed++;
    echo "FAIL: $what\n";
}

/** The tree as nested lists: an entry by its first id, a group as ['s' => 0|1, 'k' => [...]]. */
function shape(array $read, array $itemorder): array {
    $entries = array_values($itemorder);
    $f = function (array $node) use (&$f, $read, $entries) {
        if (isset($node['e'])) { return nx_layout_entry_ids($entries[$node['e']])[0]; }
        $g = $read['groups'][$node['g']];
        return ['s' => $g['shuffle'] ? 1 : 0, 'k' => array_map($f, $g['kids'])];
    };
    return array_map($f, $read['nodes']);
}
function grp(array $items, $shuffle = 0) { return ['name' => 'g', 'shuffle' => $shuffle, 'items' => $items]; }
function pool(array $qids, $n) { return ['type' => 'pool', 'n' => $n, 'replace' => false, 'qids' => $qids, 'grouplabel' => '']; }
function parts(array $ats) {
    $out = [['name' => 'Part A']];
    foreach ($ats as $k => $at) { $out[] = ['name' => 'Part ' . chr(66 + $k), 'at' => $at]; }
    return $out;
}
/** Whether $ids sit next to each other in $order (in any order). */
function together(array $order, array $ids): bool {
    $at = array_keys(array_intersect($order, $ids));
    return count($at) === count($ids) && max($at) - min($at) === count($ids) - 1;
}
/** The stock loop's pool expansion, for pure deals: [qout, from]. */
function expand(array $itemorder, $RND): array {
    $qout = [];
    $from = [];
    foreach (array_values($itemorder) as $i => $e) {
        if (is_array($e)) {
            $q = $e['qids'];
            $RND->shuffle($q);
            foreach (array_slice($q, 0, $e['n']) as $id) { $qout[] = $id; $from[] = $i; }
        } else {
            $qout[] = $e;
            $from[] = $i;
        }
    }
    return [$qout, $from];
}

// ---- the JSON
check(nx_layout_parse_doc('not json') === null && nx_layout_parse_doc('5') === null
    && nx_layout_parse_doc('"x"') === null && nx_layout_parse_doc(null) === null, 'not a layout: null');
check(nx_layout_parse_doc('{}') === ['groups' => [], 'parts' => []], 'an empty object: nothing');
$d = nx_layout_parse_doc(json_encode(['groups' => [
    ['shuffle' => 1, 'items' => [1, '2', 3.0, true, ['items' => [4]], ['no' => 'items']]],
    ['items' => 'x'], 7,
    ['shuffle' => '0', 'items' => []], ['shuffle' => 0, 'items' => []], ['shuffle' => [], 'items' => []]
], 'parts' => [['name' => 'A'], ['name' => 5, 'at' => '6'], 'x', ['at' => 7.0]]]));
check($d['groups'][0] === ['shuffle' => true, 'items' => [1, 3, ['shuffle' => false, 'items' => [4]]]],
    'items: whole numbers and groups only ' . json_encode($d['groups'][0]));
check(count($d['groups']) === 4, 'a group without items goes');
check($d['groups'][1]['shuffle'] === true && $d['groups'][2]['shuffle'] === false && $d['groups'][3]['shuffle'] === true,
    'shuffle is JavaScript truthy, as nx reads it');
check($d['parts'] === [['name' => 'A', 'at' => null], ['name' => '', 'at' => null], ['name' => '', 'at' => 7]], 'parts read ' . json_encode($d['parts']));
check(nx_layout_part_name("  Two\n\twords\u{00a0} ", 0) === 'Two words', 'part names: spaces collapsed');
check(nx_layout_part_name('', 2) === 'Part C' && nx_layout_part_name(null, 0) === 'Part A', 'part names: lettered when none');
check(nx_layout_part_name(str_repeat('é', 50), 0) === str_repeat('é', 40), 'part names: cut to 40');

// ---- reading the tree
$io = [1, 2, 3, 4, 5];
$r = nx_layout_read($io, null);
check(shape($r, $io) === [1, 2, 3, 4, 5] && !$r['active'], 'no layout: the entries, not active');
$r = nx_layout_read($io, ['v' => 1, 'groups' => [grp([2, 3])]]);
check(shape($r, $io) === [1, ['s' => 0, 'k' => [2, 3]], 4, 5] && $r['active'], 'a group');
check($r['top'] === [0, 1, 1, 2, 3], 'the top-level node of each entry');
// An entry no group names: the common prefix of the entry before and the next named one.
$io = [1, 2, 9, 3, 4];
check(shape(nx_layout_read($io, ['groups' => [grp([2, 3])]]), $io) === [1, ['s' => 0, 'k' => [2, 9, 3]], 4], 'inside a group\'s span: joins it');
$io = [1, 9, 2, 3, 4];
check(shape(nx_layout_read($io, ['groups' => [grp([2, 3])]]), $io) === [1, 9, ['s' => 0, 'k' => [2, 3]], 4], 'before a group: stays out');
$io = [1, 2, 3, 9, 8, 4];
check(shape(nx_layout_read($io, ['groups' => [grp([2, 3])]]), $io) === [1, ['s' => 0, 'k' => [2, 3]], 9, 8, 4], 'after a group: stays out');
$io = [2, 9, 8, 3];
check(shape(nx_layout_read($io, ['groups' => [grp([2, 3])]]), $io) === [['s' => 0, 'k' => [2, 9, 8, 3]]], 'two unnamed in a span: both join');
$io = [9, 2, 3];
check(shape(nx_layout_read($io, ['groups' => [grp([2, 3])]]), $io) === [9, ['s' => 0, 'k' => [2, 3]]], 'first entry, unnamed: top level');
// Nested.
$doc = ['groups' => [grp([1, grp([2, 3], 1), 4])]];
$io = [1, 2, 3, 4, 5];
check(shape(nx_layout_read($io, $doc), $io) === [['s' => 0, 'k' => [1, ['s' => 1, 'k' => [2, 3]], 4]], 5], 'nested groups');
$io = [1, 2, 9, 3, 4];
check(shape(nx_layout_read($io, $doc), $io) === [['s' => 0, 'k' => [1, ['s' => 1, 'k' => [2, 9, 3]], 4]]], 'unnamed inside the inner group');
$io = [1, 2, 3, 9, 4];
check(shape(nx_layout_read($io, $doc), $io) === [['s' => 0, 'k' => [1, ['s' => 1, 'k' => [2, 3]], 9, 4]]], 'unnamed at the inner boundary: the outer group');
$io = [1, 2, 3, 4, 9, 5];
check(shape(nx_layout_read($io, $doc), $io) === [['s' => 0, 'k' => [1, ['s' => 1, 'k' => [2, 3]], 4]], 9, 5], 'unnamed after the outer group: top level');
// A group whose entries are apart comes back as a second group, with its settings.
$io = [1, 3, 2];
$r = nx_layout_read($io, ['groups' => [grp([1, 2], 1), grp([3])]]);
check(shape($r, $io) === [['s' => 1, 'k' => [1]], ['s' => 0, 'k' => [3]], ['s' => 1, 'k' => [2]]], 'a reopened group: a second group ' . json_encode(shape($r, $io)));
$io = [1, 2, 4, 3];
check(shape(nx_layout_read($io, ['groups' => [grp([1, grp([2, 3])]), grp([4])]]), $io)
    === [['s' => 0, 'k' => [1, ['s' => 0, 'k' => [2]]]], ['s' => 0, 'k' => [4]], ['s' => 0, 'k' => [['s' => 0, 'k' => [3]]]]],
    'a reopened inner group reopens its parents too');
// Groups none of whose entries are left: dropped.
$io = [1, 2];
$r = nx_layout_read($io, ['groups' => [grp([99]), grp([grp([98])])]]);
check(shape($r, $io) === [1, 2] && !$r['active'], 'empty groups dropped; not active');
// First match wins: depth first, in the JSON's order.
$io = [1, 2, 3];
check(shape(nx_layout_read($io, ['groups' => [grp([grp([2], 1), 2]), grp([2])]]), $io) === [1, ['s' => 0, 'k' => [['s' => 1, 'k' => [2]]]], 3],
    'an id named twice: the first group walked depth first');
// A pool is named by any of its ids; an entry's ids in order: the first a group names wins.
$io = [1, pool([5, 6, 7], 2), 2];
check(shape(nx_layout_read($io, ['groups' => [grp([6, 2])]]), $io) === [1, ['s' => 0, 'k' => [5, 2]]], 'a pool named by its second id');
$io = [pool([5, 6], 1), 3];
check(shape(nx_layout_read($io, ['groups' => [grp([6, 3], 1), grp([5])]]), $io) === [['s' => 0, 'k' => [5]], ['s' => 1, 'k' => [3]]],
    'an entry\'s ids in order: its first named id wins, not the first group');

// ---- parts
$io = [1, 2, 3, 4, 5, 6];
$r = nx_layout_read($io, ['groups' => [grp([3, 4])], 'parts' => [['name' => 'Warm-up'], ['name' => 'Main', 'at' => 4]]]);
check($r['parts'] === [['name' => 'Warm-up', 'node' => 0], ['name' => 'Main', 'node' => 2]], 'a part starts at the node holding its entry');
check(nx_layout_part_of_entries($r) === [0, 0, 1, 1, 1, 1], 'each entry\'s part');
$r = nx_layout_read($io, ['groups' => [], 'parts' => parts([99])]);
check($r['parts'] === [] && !$r['active'], 'an unresolved part goes; fewer than two: none');
$r = nx_layout_read($io, ['groups' => [], 'parts' => parts([5, 2, 6])]);
check(array_column($r['parts'], 'node') === [0, 4, 5] && array_column($r['parts'], 'name') === ['Part A', 'Part B', 'Part D'],
    'a part not after the previous one goes ' . json_encode($r['parts']));
$r = nx_layout_read($io, ['groups' => [], 'parts' => [['name' => ' '], ['name' => '', 'at' => 1], ['name' => '', 'at' => 3], ['at' => 5]]]);
check(array_column($r['parts'], 'name') === ['Part A', 'Part B', 'Part C'], 'unnamed kept parts lettered in order');
$r = nx_layout_read($io, ['groups' => [], 'parts' => [['name' => ''], ['name' => '', 'at' => 1], ['name' => '', 'at' => 3]]]);
check(array_column($r['parts'], 'node') === [0, 2] && array_column($r['parts'], 'name') === ['Part A', 'Part B'], 'a part at the first node goes');
$r = nx_layout_read($io, ['groups' => [], 'parts' => [['name' => 'A', 'at' => 4], ['name' => 'B', 'at' => 2]]]);
check(array_column($r['parts'], 'node') === [0, 1] && $r['active'], 'the first part\'s at is not read; two parts: active');
$many = [['name' => 'p']];
for ($i = 2; $i <= 12; $i++) { $many[] = ['name' => 'p', 'at' => $i]; }
$r = nx_layout_read([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], ['groups' => [], 'parts' => $many]);
check(count($r['parts']) === 10 && $r['parts'][9]['node'] === 9, 'only the first ten parts are read');
$io = [1, pool([5, 6, 7], 2), 2, 3];
$r = nx_layout_read($io, ['groups' => [grp([6, 2])], 'parts' => parts([3])]);
$pq = nx_layout_parts_of_questions($r, $io);
check($pq['of'] === [1 => 0, 5 => 0, 6 => 0, 7 => 0, 2 => 0, 3 => 1] && $pq['names'] === ['Part A', 'Part B'], 'each question\'s part, a pool\'s all');
$r = nx_layout_read($io, ['groups' => [grp([1, 6])], 'parts' => parts([6])]);
check(shape($r, $io) === [['s' => 0, 'k' => [1, 5]], 2, 3] && nx_layout_parts_of_questions($r, $io) === null, 'a part inside the first node: none');

// ---- dealing
$GLOBALS['assessver'] = 2;
$RND = new Rand();
// 1 | G1 shuffled [2 3 4] | 5 | G2 [6, G3 shuffled [7 8]] | 9 | 10
$io = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
$doc = ['groups' => [grp([2, 3, 4], 1), grp([6, grp([7, 8], 1)])]];
$r = nx_layout_read($io, $doc);
$orders = ['g1' => [], 'top' => [], 'g3' => []];
for ($i = 0; $i < 300; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($r, $io, $io, range(0, 9), [], 1, [], $RND);
    $sorted = $out; sort($sorted);
    $ok = $sorted === $io && together($out, [2, 3, 4]) && together($out, [6, 7, 8]) && together($out, [7, 8])
        && array_search(6, $out) < array_search(7, $out) && array_search(6, $out) < array_search(8, $out);
    if (!$ok) { check(false, 'groups stay together, an unshuffled group keeps its order: ' . json_encode($out)); break; }
    $orders['g1'][json_encode(array_values(array_intersect($out, [2, 3, 4])))] = true;
    $orders['g3'][json_encode(array_values(array_intersect($out, [7, 8])))] = true;
    $orders['top'][json_encode(array_values(array_intersect($out, [1, 2, 5, 6, 9, 10])))] = true;
}
check($ok, 'groups stay together over 300 deals');
check(count($orders['g1']) === 6 && count($orders['g3']) === 2, 'shuffled groups take every order');
check(count($orders['top']) > 100, 'the top level shuffles: ' . count($orders['top']) . ' orders');
// The top level unshuffled: only the groups that say so move.
$tops = [];
$g1s = [];
for ($i = 0; $i < 100; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($r, $io, $io, range(0, 9), [], 0, [], $RND);
    $tops[json_encode(array_values(array_intersect($out, [1, 5, 6, 9, 10])))] = true;
    $g1s[json_encode(array_slice($out, 1, 3))] = true;
    check($out[0] === 1 && $out[4] === 5 && $out[5] === 6 && $out[8] === 9 && $out[9] === 10, 'no top-level shuffle: nodes in place');
}
check(count($tops) === 1 && count($g1s) === 6, 'no top-level shuffle, a shuffled group still shuffles');
$plain = nx_layout_read($io, ['groups' => [grp([2, 3, 4]), grp([6, grp([7, 8])])]]);
$RND->srand(3);
check(nx_layout_deal($plain, $io, $io, range(0, 9), [], 0, [], $RND) === $io, 'nothing shuffled: itemorder\'s order');
// Parts: the top level shuffles within each part.
$rp = nx_layout_read($io, $doc + ['parts' => parts([6])]);
$seenB = [];
for ($i = 0; $i < 200; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($rp, $io, $io, range(0, 9), [], 1, [], $RND);
    $a = array_slice($out, 0, 5); sort($a);
    $b = array_slice($out, 5); sort($b);
    check($a === [1, 2, 3, 4, 5] && $b === [6, 7, 8, 9, 10], 'part A first, part B after: ' . json_encode($out));
    $seenB[json_encode(array_values(array_intersect($out, [6, 9, 10])))] = true;
}
check(count($seenB) === 6, 'part B\'s nodes shuffle among themselves');
// Bits 16 and 32: the first node first, the last node last (a group node as a whole).
$io2 = [2, 3, 4, 5, 6, 7, 8];
$r2 = nx_layout_read($io2, ['groups' => [grp([2, 3, 4], 1), grp([7, 8])]]);
$moved = false;
for ($i = 0; $i < 100; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($r2, $io2, $io2, range(0, 6), [], 16, [], $RND);
    $first = array_slice($out, 0, 3); sort($first);
    check($first === [2, 3, 4], 'bit 16: the first node (a group) first: ' . json_encode($out));
    $out = nx_layout_deal($r2, $io2, $io2, range(0, 6), [], 32, [], $RND);
    check(array_slice($out, 5) === [7, 8], 'bit 32: the last node last');
    if ($out[0] !== 2) { $moved = true; }
    $out = nx_layout_deal($r2, $io2, $io2, range(0, 6), [], 16 + 32, [], $RND);
    $first = array_slice($out, 0, 3); sort($first);
    check($first === [2, 3, 4] && array_slice($out, 5) === [7, 8], 'bits 16 and 32 together');
}
check($moved, 'bit 32 alone moves the first node');
// Bit 16 with parts: the first node of the assessment stays first, the rest of part A shuffles.
$rp2 = nx_layout_read($io, ['groups' => [], 'parts' => parts([6])]);
for ($i = 0; $i < 50; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($rp2, $io, $io, range(0, 9), [], 16, [], $RND);
    $a = array_slice($out, 1, 4); sort($a);
    check($out[0] === 1 && $a === [2, 3, 4, 5], 'bit 16 with parts');
}
// Page breaks: a node shuffles on the page it starts on.
for ($i = 0; $i < 100; $i++) {
    $RND->srand($i + 1);
    // pages: questions 0-3 (1, G1, 4 is inside G1) and 4+; G1 starts on page 1 though it ends past the break
    $out = nx_layout_deal($r, $io, $io, range(0, 9), [], 1, [0, 3], $RND);
    $p1 = array_slice($out, 0, 4); sort($p1);
    check($p1 === [1, 2, 3, 4] && together($out, [2, 3, 4]), 'page break: a node on the page it starts on: ' . json_encode($out));
}
// Pools: their picks stay together as one node, in a group or not.
$io3 = [1, pool([20, 21, 22, 23], 2), 2, 3, 4];
$r3 = nx_layout_read($io3, ['groups' => [grp([21, 2], 1)]]);
$pairs = [];
for ($i = 0; $i < 200; $i++) {
    $RND->srand($i + 1);
    list($qout, $from) = expand($io3, $RND);
    $out = nx_layout_deal($r3, $io3, $qout, $from, [], 1, [], $RND);
    $picks = array_values(array_intersect($out, [20, 21, 22, 23]));
    check(count($picks) === 2 && together($out, $picks) && together($out, array_merge($picks, [2])),
        'a pool\'s picks together, in their group: ' . json_encode($out));
    $pairs[json_encode($picks)] = true;
}
check(count($pairs) === 12, 'a pool deals every pair in every order: ' . count($pairs));
// Kept copies: adjacent bare copies of one set move as one, at their level, not across a part.
$io4 = [1, 2, 3, 4, 5, 6, 7];
$keep = [1 => 50, 2 => 50, 4 => 60, 5 => 60, 6 => 60];
$r4 = nx_layout_read($io4, ['groups' => [grp([4, 5, 6, 7], 1)]]);
$runs = 0;
for ($i = 0; $i < 200; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($r4, $io4, $io4, range(0, 6), $keep, 1, [], $RND);
    check(together($out, [1, 2]) && together($out, [4, 5, 6]) && together($out, [4, 5, 6, 7]), 'kept copies a block at their level: ' . json_encode($out));
    if (array_search(1, $out) !== 0) { $runs++; }
}
check($runs > 0, 'a kept block moves');
$r5 = nx_layout_read([1, 2, 3], ['groups' => [], 'parts' => parts([2])]);
$apart = 0;
for ($i = 0; $i < 50; $i++) {
    $RND->srand($i + 1);
    $out = nx_layout_deal($r5, [1, 2, 3], [1, 2, 3], [0, 1, 2], [1 => 50, 2 => 50], 1, [], $RND);
    check($out[0] === 1, 'a kept block does not cross a part');
    if ($out[1] !== 2) { $apart++; }
}
check($apart > 0, 'copies in another part move on their own');
// Every student alike (bit 4 seeds the generator): the same deal.
$RND->srand(1234);
$d1 = nx_layout_deal($rp, $io, $io, range(0, 9), [], 1 + 4, [], $RND);
$RND->srand(1234);
$d2 = nx_layout_deal($rp, $io, $io, range(0, 9), [], 1 + 4, [], $RND);
check($d1 === $d2, 'one seed, one deal');

// ---- gates, on their own
$names = ['Part A', 'Part B', 'Part C'];
$partOf = [0 => 0, 1 => 0, 2 => 1, 3 => 1, 4 => 2];
$fin = function ($set) { return function ($qn) use ($set) { return in_array($qn, $set, true); }; };
$st = nx_parts_state($names, $partOf, 'correct', [], $fin([]));
check($st['open'] === 0 && $st['starts'] === [0, 2, 4] && $st['closed'] === [], 'homework: nothing finished, part A open');
check(nx_gate_refusal($st, [0, 1]) === null, 'part A\'s questions open');
$e = nx_gate_refusal($st, [2]);
check($e['error'] === 'nx_part_locked' && $e['part'] === 1 && strpos($e['detail'], 'Part B') === 0, 'part B locked: ' . json_encode($e));
check(nx_gate_refusal($st, [2], true) === null, 'a teacher\'s preview is never refused');
check(nx_parts_state($names, $partOf, 'correct', [], $fin([0]))['open'] === 0, 'one of part A finished: still part A');
check(nx_parts_state($names, $partOf, 'correct', [], $fin([0, 1]))['open'] === 1, 'part A finished: part B open');
check(nx_parts_state($names, $partOf, 'correct', [], $fin([0, 1, 2, 3, 4]))['open'] === 2, 'all finished: the last part');
check(nx_parts_state($names, $partOf, 'correct', [0, 1], $fin([0, 1]))['closed'] === [], 'homework: nothing is handed in');
$asked = [];
nx_parts_state($names, $partOf, 'correct', [], function ($qn) use (&$asked) { $asked[] = $qn; return $qn !== 2; });
check($asked === [0, 1, 2], 'finished asked only up to the first unfinished part: ' . json_encode($asked));
$st = nx_parts_state($names, $partOf, 'handin', [0], $fin([]));
check($st['open'] === 1 && $st['closed'] === [0], 'test: part A handed in, part B open');
$e = nx_gate_refusal($st, [1]);
check($e['error'] === 'nx_part_closed' && $e['part'] === 0, 'a handed-in part is shut: ' . json_encode($e));
check(nx_gate_refusal($st, ['gen', 2, 3]) === null, 'the open part, and autosave\'s gen, pass');
check(nx_gate_refusal($st, [4])['error'] === 'nx_part_locked', 'part C locked on a test');
check(nx_gate_keep_open($st, [0, 1, 2, 4]) === [2 => 2], 'hand-in: only open questions\' answers kept');
check(nx_gate_keep_open_keys($st, [1 => [0], 2 => [0], 'gen' => [0]]) === [2 => [0], 'gen' => [0]], 'autosaves kept for open questions');
check(nx_gate_keep_open($st, [0, 4], true) === [0, 4], 'a teacher keeps all');
check(nx_parts_state($names, $partOf, 'handin', [2, 'x', 0, 0, 7], $fin([]))['closed'] === [0, 2], 'closed read as whole numbers, in order');
$st = nx_parts_state($names, $partOf, 'handin', [0], $fin([]), true);
check($st['open'] === 2 && $st['closed'] === [] && nx_gate_refusal($st, [0, 4]) === null, 'a teacher\'s preview: every part open, none shut');
$asked = [];
$st = nx_parts_state($names, $partOf, 'correct', [], function ($qn) use (&$asked) { $asked[] = $qn; return false; }, true);
check($st['open'] === 2 && $asked === [], 'a teacher\'s preview: nothing to work out');
$st = nx_parts_state($names, [], 'correct', [], $fin([]));
check($st['starts'] === [] && $st['open'] === 0, 'nothing dealt: no starts, part A open');
$st = nx_parts_state($names, [0 => 0, 1 => 2, 2 => 2], 'handin', [], $fin([]));
check($st['starts'] === [0, 1, 1], 'a part with no questions starts where the next does');
check(array_keys(nx_parts_out($st)) === ['names', 'starts', 'rule', 'open', 'closed'] && nx_parts_out(null) === null, 'nx_parts\' shape');
// No nx table (an install without nx): no layout, nothing printed, the error mode put back.
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $lite = new PDO('sqlite::memory:');
    $lite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
    ob_start();
    $none = nx_question_layout($lite, 5);
    $printed = ob_get_clean();
    check($none === null && $printed === '' && $lite->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_WARNING, 'no nx table: no layout, quietly');
    $lite->query('CREATE TABLE nx_question_layout (imas_assessmentid INT, layout TEXT)');
    $lite->query("INSERT INTO nx_question_layout VALUES (5, '{\"v\":1,\"groups\":[]}'), (6, 'nope'), (7, '3')");
    check(nx_question_layout($lite, 5) === ['v' => 1, 'groups' => []] && nx_question_layout($lite, 6) === null
        && nx_question_layout($lite, 7) === null && nx_question_layout($lite, 8) === null, 'a row read; not JSON, not an object, or none: null');
}
check(nx_parts_of_version([10 => 0, 11 => 1], [['question_versions' => [['qid' => 10]]], ['question_versions' => [['qid' => 99]]],
    ['question_versions' => [['qid' => 10], ['qid' => 11]]]]) === [0, 0, 1], 'a version\'s parts by current question id');

// ---- AssessInfo dealing real versions, AssessRecord gating real records
$dsn = getenv('NX_TEST_DSN');
$dbpassed = $passed;
if ($dsn) {
    $probe = new PDO($dsn, getenv('NX_TEST_USER') ?: 'root', getenv('NX_TEST_PASS') ?: '');
    if ($probe->query("SHOW COLUMNS FROM imas_questionset LIKE 'uniqueid'")->fetchColumn() === false) {
        echo "(NX_TEST_DSN has no full imas_* tables, e.g. imathas-nx's nxtest: use imas_e2e)\n";
        $dsn = false;
    }
    $probe = null;
}
if ($dsn) {
    require_once __DIR__ . '/../../assess2/AssessInfo.php';
    require_once __DIR__ . '/../../assess2/AssessRecord.php';
    $DBH = new PDO($dsn, getenv('NX_TEST_USER') ?: 'root', getenv('NX_TEST_PASS') ?: '');
    $DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
    $GLOBALS['DBH'] = $DBH;
    $DBH->query("set session sql_mode=''");
    $ins = function ($sql, $args) use ($DBH) {
        $stm = $DBH->prepare($sql);
        $stm->execute($args);
        return intval($DBH->lastInsertId());
    };
    $DBH->query('CREATE TABLE IF NOT EXISTS nx_question_layout (imas_assessmentid INT NOT NULL PRIMARY KEY, layout TEXT NOT NULL, updated_by INT NOT NULL DEFAULT 0, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
    // The engine's own record table, for this connection only.
    $DBH->query("CREATE TEMPORARY TABLE imas_assessment_records (assessmentid INT UNSIGNED NOT NULL, userid INT UNSIGNED NOT NULL,
        agroupid INT UNSIGNED NOT NULL DEFAULT 0, lti_sourcedid TEXT NOT NULL, ver TINYINT UNSIGNED NOT NULL DEFAULT 2,
        timeontask INT UNSIGNED NOT NULL DEFAULT 0, starttime INT UNSIGNED NOT NULL DEFAULT 0, lastchange INT UNSIGNED NOT NULL DEFAULT 0,
        score DECIMAL(9,2) UNSIGNED NOT NULL DEFAULT 0, status TINYINT UNSIGNED NOT NULL DEFAULT 0, status2 TINYINT NOT NULL DEFAULT 0,
        timelimitexp INT UNSIGNED NOT NULL DEFAULT 0, scoreddata MEDIUMBLOB NOT NULL, practicedata MEDIUMBLOB NOT NULL,
        PRIMARY KEY (assessmentid, userid))");

    $cid = $ins("INSERT INTO imas_courses (name, ownerid, itemorder, blockcnt, outcomes, ancestors, jsondata, ltisecret, theme) VALUES ('nxlayout', 1, 'a:0:{}', 1, '', '', '', '', '')", []);
    $qsA = $ins("INSERT INTO imas_questionset (uniqueid, ownerid, author, description, qtype, control, qcontrol, qtext, answer, solution, extref, ancestors, ancestorauthors, otherattribution) VALUES (1, 1, '', 'A', 'number', '\$a = rand(1,50)', '', 'q', '', '', '', '', '', '')", []);
    $qsB = $ins("INSERT INTO imas_questionset (uniqueid, ownerid, author, description, qtype, control, qcontrol, qtext, answer, solution, extref, ancestors, ancestorauthors, otherattribution) VALUES (2, 1, '', 'B', 'number', '\$b = rand(1,50)', '', 'q', '', '', '', '', '', '')", []);
    $aids = [];
    /** An assessment of $n questions: [aid, qids]. $order makes itemorder from the qids. */
    $make = function ($n, $shuffle, $submitby, $order, $attempts = 2, $regens = 2, $qsets = null) use ($ins, $cid, $qsA, $DBH, &$aids) {
        $aid = $ins("INSERT INTO imas_assessments (courseid, name, summary, intro, startdate, enddate, displaymethod, deffeedback, itemorder, shuffle, password, ltisecret, endmsg, viddata, ptsposs, extrefs, ver, submitby, defregens, showscores, showans, viewingb, scoresingb, ansingb, defattempts, showhints, deffeedbacktext, defpenalty) VALUES (?, 'nxlayout', '', '', 0, 2000000000, 'skip', '', '', ?, '', '', '', '', 0, '', 2, ?, ?, 'during', 'after_take', 'immediately', 'immediately', 'immediately', ?, 1, '', '0')",
            [$cid, $shuffle, $submitby, $regens, $attempts]);
        $aids[] = $aid;
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $ins("INSERT INTO imas_questions (assessmentid, questionsetid, points, attempts, penalty, category, regen, showans, showhints, extracredit, withdrawn) VALUES (?, ?, 9999, 9999, '9999', '0', 0, '0', 0, 0, '0')",
                [$aid, $qsets[$i] ?? $qsA]);
        }
        $DBH->prepare('UPDATE imas_assessments SET itemorder=? WHERE id=?')->execute([$order($ids), $aid]);
        return [$aid, $ids];
    };
    $setLayout = function ($aid, $doc) use ($DBH) {
        $DBH->prepare('REPLACE INTO nx_question_layout (imas_assessmentid, layout) VALUES (?, ?)')->execute([$aid, json_encode($doc)]);
    };
    $deal = function ($aid) use ($DBH, $cid) {
        $info = new AssessInfo($DBH, $aid, $cid, 'all');
        return [$info, $info->assignQuestionsAndSeeds(false, 0)];
    };

    // 0 | G1 shuffled [1 2 3] | G2 [pool 2 of (4 5 6), G3 shuffled [7 8]] | 9 | 10 | 11, part B at 9
    $order = function ($q) {
        return "$q[0],$q[1],$q[2],$q[3],2|0|~$q[4]~$q[5]~$q[6],$q[7],$q[8],$q[9],$q[10],$q[11]";
    };
    $docOf = function ($q) {
        return ['v' => 1, 'groups' => [
            ['name' => 'G1', 'shuffle' => 1, 'items' => [$q[1], $q[2], $q[3]]],
            ['name' => 'G2', 'shuffle' => 0, 'items' => [$q[4], ['name' => 'G3', 'shuffle' => 1, 'items' => [$q[7], $q[8]]]]]
        ], 'parts' => [['name' => 'Part A'], ['name' => 'Part B', 'at' => $q[9]]]];
    };

    // No layout row: the stock deal. With every student the same (shuffle 1+4) it is fixed, and
    // the stock engine gives the same: compare with AssessInfo as it was before any nx change.
    list($aid0, $q0) = $make(12, 1 + 4, 'by_question', $order);
    $repo = realpath(__DIR__ . '/../..');
    $stockRev = null;
    foreach (explode("\n", trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' log --format=%H -- assess2/AssessInfo.php'))) as $h) {
        $src = (string) shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg($h . ':assess2/AssessInfo.php'));
        if ($src !== '' && strpos($src, '(nx)') === false) { $stockRev = $h; break; }
    }
    check($stockRev !== null, 'a stock AssessInfo in the history');
    $stockFile = __DIR__ . '/../../assess2/nxstock-' . getmypid() . '.php';
    $runFile = sys_get_temp_dir() . '/nxlayout-stock-' . getmypid() . '.php';
    register_shutdown_function(function () use ($stockFile, $runFile) { // even when the engine exits
        foreach ([$stockFile, $runFile] as $f) { if (file_exists($f)) { unlink($f); } }
    });
    shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg($stockRev . ':assess2/AssessInfo.php') . ' > ' . escapeshellarg($stockFile));
    $stockDeal = function ($aid, $ver) use ($stockFile, $runFile, $cid) {
        $script = '<?php error_reporting(0); $GLOBALS["myrights"]=100; $GLOBALS["courseenddate"]=2000000000;'
            . ($ver === null ? '' : '$GLOBALS["assessver"]=' . $ver . ';')
            . 'require "' . realpath(__DIR__ . '/../../includes/sanitize.php') . '";'
            . 'require "' . realpath($stockFile) . '";'
            . '$DBH = new PDO(getenv("NX_TEST_DSN"), getenv("NX_TEST_USER") ?: "root", getenv("NX_TEST_PASS") ?: "");'
            . '$GLOBALS["DBH"]=$DBH; $i = new AssessInfo($DBH, ' . $aid . ', ' . $cid . ', "all");'
            . 'echo json_encode($i->assignQuestionsAndSeeds(false, 0));';
        file_put_contents($runFile, $script);
        return json_decode((string) shell_exec('php ' . escapeshellarg($runFile)), true);
    };
    $noGroups = [
        'no row' => null,
        'one part, no groups' => ['v' => 1, 'groups' => [], 'parts' => [['name' => 'Part A']]],
        'groups and parts unresolved' => ['v' => 1, 'groups' => [['name' => 'x', 'shuffle' => 1, 'items' => [999999999]]],
            'parts' => [['name' => 'A'], ['name' => 'B', 'at' => 999999998]]],
        'not JSON' => 'nope'
    ];
    foreach ($noGroups as $what => $doc) {
        if ($doc === null) {
            $DBH->prepare('DELETE FROM nx_question_layout WHERE imas_assessmentid=?')->execute([$aid0]);
        } else if (is_string($doc)) {
            $DBH->prepare('REPLACE INTO nx_question_layout (imas_assessmentid, layout) VALUES (?, ?)')->execute([$aid0, $doc]);
        } else {
            $setLayout($aid0, $doc);
        }
        foreach ([null, 2] as $ver) {
            if ($ver === null) { unset($GLOBALS['assessver']); } else { $GLOBALS['assessver'] = $ver; }
            list(, $mine) = $deal($aid0);
            $stock = $stockDeal($aid0, $ver);
            check($stock !== null && $stock === $mine, "$what (assessver $ver): the stock engine's deal " . json_encode([$stock, $mine]));
        }
    }
    $DBH->prepare('DELETE FROM nx_question_layout WHERE imas_assessmentid=?')->execute([$aid0]);
    $GLOBALS['assessver'] = 2;
    check($DBH->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_WARNING, 'the error mode put back');

    // A layout row: every student's order keeps the groups together and the parts apart.
    list($aid1, $q1) = $make(12, 1, 'by_question', $order);
    $setLayout($aid1, $docOf($q1));
    $g1orders = [];
    $topOrders = [];
    for ($s = 0; $s < 60; $s++) {
        list($info, list($qout, $seeds)) = $deal($aid1);
        $picks = array_values(array_intersect($qout, [$q1[4], $q1[5], $q1[6]]));
        $partA = array_slice($qout, 0, 8);
        $ok = count($qout) === 11 && count($seeds) === 11
            && together($qout, [$q1[1], $q1[2], $q1[3]])
            && count($picks) === 2 && count(array_unique($picks)) === 2 && together($qout, $picks)
            && together($qout, array_merge($picks, [$q1[7], $q1[8]]))
            && max(array_keys(array_intersect($qout, $picks))) < min(array_keys(array_intersect($qout, [$q1[7], $q1[8]])))
            && together($qout, [$q1[7], $q1[8]])
            && count(array_intersect($partA, [$q1[9], $q1[10], $q1[11]])) === 0;
        if (!$ok) { check(false, 'a student\'s order keeps the layout: ' . json_encode($qout)); break; }
        $g1orders[json_encode(array_values(array_intersect($qout, [$q1[1], $q1[2], $q1[3]])))] = true;
        $topOrders[json_encode(array_values(array_intersect($qout, [$q1[0], $q1[1], $q1[4], $q1[5], $q1[6], $q1[9], $q1[10], $q1[11]])))] = true;
    }
    check($ok, 'every student\'s order keeps the layout (60 deals)');
    check(count($g1orders) > 3 && count($topOrders) > 20, 'and the orders differ: ' . count($g1orders) . ' / ' . count($topOrders));
    // A pool's question redrawn ("try a similar problem"): another of its pool, in its place.
    list($info, list($qout, $seeds)) = $deal($aid1);
    $k = array_values(array_keys(array_intersect($qout, [$q1[4], $q1[5], $q1[6]])))[0];
    list($newq) = $info->regenQuestionAndSeed($qout[$k], [$seeds[$k]], $qout);
    check(in_array($newq, [$q1[4], $q1[5], $q1[6]]) && !in_array($newq, $qout), 'a pool\'s redraw stays in its pool, unused first');
    $pq = $info->nxParts();
    check($pq['names'] === ['Part A', 'Part B'] && $pq['of'][$q1[6]] === 0 && $pq['of'][$q1[9]] === 1, 'the parts of the questions');
    // Every student the same (shuffle 4): the same deal for each, still in the layout.
    list($aid4, $q4) = $make(12, 1 + 4, 'by_question', $order);
    $setLayout($aid4, $docOf($q4));
    list(, $d1) = $deal($aid4);
    list(, $d2) = $deal($aid4);
    check($d1 === $d2 && together($d1[0], [$q4[1], $q4[2], $q4[3]]), 'every student the same deal, in the layout');
    // Kept copies in a layout: a block at their level.
    list($aid5, $q5) = $make(6, 1, 'by_question', function ($q) { return implode(',', $q); }, 2, 2, [$qsA, $qsB, $qsB, $qsB, $qsA, $qsA]);
    $setLayout($aid5, ['v' => 1, 'groups' => [['name' => 'g', 'shuffle' => 1, 'items' => [$q5[3], $q5[4], $q5[5]]]], 'parts' => []]);
    $DBH->prepare("INSERT INTO nx_copy_sets (imas_assessmentid, imas_questionsetid, keep_together, unique_vars, updated_by) VALUES (?, ?, 1, '', 1), (?, ?, 1, '', 1)")
        ->execute([$aid5, $qsB, $aid5, $qsA]);
    for ($s = 0; $s < 30; $s++) {
        list(, list($qout)) = $deal($aid5);
        check(together($qout, [$q5[1], $q5[2]]) && together($qout, [$q5[3], $q5[4], $q5[5]]) && together($qout, [$q5[4], $q5[5]]),
            'kept copies a block at their level: ' . json_encode($qout));
    }

    // Gates on records. A record as the engine keeps it, written to the (temporary) table.
    $now = time();
    $record = function ($aid, $uid, $versions, $agroupid = 0) use ($DBH, $now) {
        $data = ['submissions' => [5, 6, 7, 8], 'autosaves' => [], 'scored_version' => 0, 'assess_versions' => $versions];
        $DBH->prepare('REPLACE INTO imas_assessment_records (assessmentid, userid, agroupid, lti_sourcedid, starttime, status, scoreddata, practicedata) VALUES (?, ?, ?, \'\', ?, 1, ?, \'\')')
            ->execute([$aid, $uid, $agroupid, $now - 100, gzcompress(json_encode($data))]);
    };
    $version = function ($qids, $tries = [], $extra = []) use ($now) {
        $qs = [];
        foreach ($qids as $qn => $qid) {
            $vers = [];
            foreach ((array) ($tries[$qn] ?? [[]]) as $v => $t) {
                $vers[] = ['qid' => $qid, 'seed' => 100 + $v, 'tries' => $t];
            }
            $qs[] = ['score' => 0, 'rawscore' => 0, 'scored_version' => 0, 'question_versions' => $vers];
        }
        return array_merge(['starttime' => $now - 100, 'lastchange' => 0, 'status' => 0, 'score' => 0, 'questions' => $qs], $extra);
    };
    $try = function ($raw, $sub = 0) { return ['raw' => $raw, 'sub' => $sub, 'time' => 1, 'stuans' => '1']; };
    $load = function ($aid, $uid) use ($DBH, $cid) {
        $info = new AssessInfo($DBH, $aid, $cid, false);
        $rec = new AssessRecord($DBH, $info, false);
        $rec->loadRecord($uid, false);
        return $rec;
    };
    $uid = 900000001;

    // Homework (by question): 2 tries, 2 versions; parts A [q0 q1], B [q2 q3] (no groups).
    list($aidH, $qH) = $make(4, 0, 'by_question', function ($q) { return implode(',', $q); });
    $setLayout($aidH, ['v' => 1, 'groups' => [], 'parts' => [['name' => 'Part A'], ['name' => 'Part B', 'at' => $qH[2]]]]);
    list(, list($qout)) = $deal($aidH);
    check($qout === $qH, 'two parts, no shuffle: itemorder\'s order');
    $cases = [
        'nothing tried' => [[], 0],
        'one right, one not tried' => [[0 => [[[$try(1)]]]], 0],
        'one right, one wrong with a try left' => [[0 => [[[$try(1)]]], 1 => [[[$try(0)]]]], 0],
        'one right, one out of tries, a new version left' => [[0 => [[[$try(1)]]], 1 => [[[$try(0), $try(0)]]]], 0],
        'one right, one out of tries and versions' => [[0 => [[[$try(1)]]], 1 => [[[$try(0), $try(0)]], [[$try(0), $try(.5)]]]], 1],
        'both right (the second on its second try)' => [[0 => [[[$try(1)]]], 1 => [[[$try(0), $try(1)]]]], 1],
        'a new version not yet right' => [[0 => [[[$try(1)]]], 1 => [[[$try(1)]], []]], 0],
        'part B finished too' => [[0 => [[[$try(1)]]], 1 => [[[$try(1)]]], 2 => [[[$try(1)]]], 3 => [[[$try(0), $try(0)]], [[$try(0), $try(0)]]]], 1],
    ];
    foreach ($cases as $what => list($tries, $open)) {
        $record($aidH, $uid, [$version($qH, $tries)]);
        $rec = $load($aidH, $uid);
        $st = $rec->nxPartsState();
        check($st['rule'] === 'correct' && $st['open'] === $open && $st['starts'] === [0, 2], "homework, $what: part " . ($open ? 'B' : 'A') . ' open ' . json_encode(nx_parts_out($st)));
        $e = nx_gate_refusal($st, [2]);
        check($open === 1 ? $e === null : ($e['error'] ?? '') === 'nx_part_locked', "homework, $what: part B's question " . ($open ? 'open' : 'locked'));
        check(nx_gate_refusal($st, [0, 1]) === null && nx_gate_refusal($st, [2, 3], true) === null, "homework, $what: part A open, a teacher's preview open");
    }
    check($rec->nxClosePart(0)['error'] === 'invalid_params', 'homework: no part is handed in');
    // No record yet (loadassess before starting): part A open, no starts.
    $rec = $load($aidH, $uid + 50);
    $st = $rec->nxPartsState();
    check($st !== null && $st['starts'] === [] && $st['open'] === 0, 'no record: part A open, no starts');
    // No parts: nothing to say.
    $record($aid5, $uid, [$version($q5)]);
    check($load($aid5, $uid)->nxPartsState() === null, 'groups but one part: no nx_parts, nothing gated');

    // Test (by assessment): parts A [q0], B [q1], C [q2 q3], shuffled within parts.
    list($aidT, $qT) = $make(4, 1, 'by_assessment', function ($q) { return implode(',', $q); });
    $setLayout($aidT, ['v' => 1, 'groups' => [], 'parts' => [['name' => 'Part A'], ['name' => 'Part B', 'at' => $qT[1]], ['name' => 'Part C', 'at' => $qT[2]]]]);
    list(, list($qout)) = $deal($aidT);
    check($qout[0] === $qT[0] && $qout[1] === $qT[1], 'a part of one question stays put');
    $record($aidT, $uid, [$version($qout)]);
    $rec = $load($aidT, $uid);
    $st = $rec->nxPartsState();
    check($st['rule'] === 'handin' && $st['open'] === 0 && $st['closed'] === [] && $st['starts'] === [0, 1, 2], 'test: part A open');
    check(nx_gate_refusal($st, [1])['error'] === 'nx_part_locked' && nx_gate_refusal($st, [0]) === null, 'test: part B locked until A is handed in');
    check($rec->nxClosePart(1)['error'] === 'nx_part_locked', 'handing in part B before A: refused');
    check($rec->nxClosePart(2)['error'] === 'nx_part_locked', 'handing in part C first: refused');
    check($rec->nxClosePart(5)['error'] === 'invalid_params' && $rec->nxClosePart(-1)['error'] === 'invalid_params', 'no such part');
    check($rec->nxClosePart(0) === null, 'part A handed in');
    $rec->saveRecordIfNeeded();
    $rec = $load($aidT, $uid);
    $st = $rec->nxPartsState();
    check($st['closed'] === [0] && $st['open'] === 1, 'saved: part A handed in, part B open ' . json_encode(nx_parts_out($st)));
    $e = nx_gate_refusal($st, [0]);
    check($e['error'] === 'nx_part_closed' && $e['part'] === 0, 'part A\'s question refused: handed in');
    check(nx_gate_refusal($st, [1]) === null && nx_gate_refusal($st, [2])['error'] === 'nx_part_locked', 'part B open, part C locked');
    check(nx_gate_refusal($st, [0], true) === null, 'a teacher\'s preview opens a handed-in part');
    $stT = $rec->nxPartsState(true);
    check($stT['open'] === 2 && $stT['closed'] === [] && $stT['starts'] === [0, 1, 2], 'nx_parts for a teacher\'s preview: every part open');
    check(nx_gate_keep_open($st, [0, 1, 2, 3]) === [1 => 1], 'handing in the test: no new answers for part A or C, nothing refused');
    check($rec->nxClosePart(0)['error'] === 'nx_part_closed', 'part A again: already handed in');
    check($rec->nxClosePart(1) === null, 'part B handed in');
    check($rec->nxClosePart(2)['error'] === 'nx_part_last', 'the last part: handed in with the test');
    $rec->saveRecordIfNeeded();
    $st = $load($aidT, $uid)->nxPartsState();
    check($st['closed'] === [0, 1] && $st['open'] === 2, 'parts A and B handed in, part C open');
    // A retake: a new version, every part open again.
    $raw = $DBH->query("SELECT scoreddata FROM imas_assessment_records WHERE assessmentid=$aidT AND userid=$uid")->fetchColumn();
    $data = json_decode(gzuncompress($raw), true);
    check($data['assess_versions'][0]['nx_closed'] === [0, 1] && !isset($data['nx_closed']), 'stored on the version: nx_closed');
    $data['assess_versions'][0]['status'] = 1;
    $record($aidT, $uid, [$data['assess_versions'][0], $version($qout)]);
    $st = $load($aidT, $uid)->nxPartsState();
    check($st['closed'] === [] && $st['open'] === 0, 'a retake starts with every part open');
    // Group work: the record is shared, so handing in closes it for the group.
    $record($aidT, $uid + 1, [$version($qout)], 77);
    $record($aidT, $uid + 2, [$version($qout)], 77);
    $rec = $load($aidT, $uid + 1);
    check($rec->nxClosePart(0) === null, 'a group member hands in part A');
    $rec->saveRecordIfNeeded();
    $st = $load($aidT, $uid + 2)->nxPartsState();
    check($st['closed'] === [0] && nx_gate_refusal($st, [0])['error'] === 'nx_part_closed', 'the other member sees part A handed in');
    // A test with one part only: nothing to hand in.
    $record($aid0, $uid, [$version($q0)]);
    check($load($aid0, $uid)->nxClosePart(0)['error'] === 'invalid_params', 'no parts: nothing to hand in');

    // Clean up.
    foreach ($aids as $a) {
        $DBH->prepare('DELETE FROM imas_questions WHERE assessmentid=?')->execute([$a]);
        $DBH->prepare('DELETE FROM imas_assessments WHERE id=?')->execute([$a]);
        $DBH->prepare('DELETE FROM nx_question_layout WHERE imas_assessmentid=?')->execute([$a]);
        $DBH->prepare('DELETE FROM nx_copy_sets WHERE imas_assessmentid=?')->execute([$a]);
    }
    $DBH->prepare('DELETE FROM imas_questionset WHERE id IN (?, ?)')->execute([$qsA, $qsB]);
    $DBH->prepare('DELETE FROM imas_courses WHERE id=?')->execute([$cid]);
    $DBH->query('DROP TEMPORARY TABLE imas_assessment_records');
} else if (!getenv('NX_TEST_DSN')) {
    echo "(NX_TEST_DSN not set: nothing dealt or gated against a database)\n";
}

echo "$passed passed, $failed failed" . ($dsn ? ' (' . ($passed - $dbpassed) . ' with the database)' : '') . "\n";
exit($failed > 0 ? 1 : 0);
