<?php
/**
 * Groups and parts of an assessment's questions, for imathas-nx. (Fork-only file.)
 *
 * imas_assessments.itemorder keeps the order and the pools, as ever. nx's Questions tab keeps,
 * in its own table nx_question_layout (imathas-nx migrations/0030_question_layout.sql), which
 * runs of itemorder's entries are groups (nested, each shuffled or not) and where the parts
 * start (imathas-nx docs/question-groups-design.md). The JSON:
 *
 *   {"v":1,"groups":[{"name","shuffle","items":[qid | group, ...]}, ...],
 *    "parts":[{"name"},{"name","at":qid}, ...]}
 *
 * It is read here by the same rules as nx's lib/assessments/layout.ts readLayout, into a tree
 * over itemorder's entries:
 *  - AssessInfo::assignQuestionsAndSeeds deals by it (nx_layout_deal): a pool's picks and a
 *    group's contents stay together, a group shuffles its contents if it says so, and the
 *    assessment's own shuffle moves the top level, within each part and each page;
 *  - the parts gate a student's questions (nx_parts_state, nx_gate_refusal): on homework a
 *    part opens once every question before it is right or out of tries, on a test once the
 *    part before it is handed in (assess2/nxclosepart.php), after which that part is shut.
 *
 * With no row for an assessment, or no table at all (an install without nx), or a row with no
 * group and fewer than two parts, nothing here changes what the engine deals or allows.
 */

/** Parts beyond these are not read (nx's MAX_PARTS). */
const NX_MAX_PARTS = 10;
/** A part's name is cut to this many characters (nx's PART_NAME_MAX). */
const NX_PART_NAME_MAX = 40;

/**
 * The assessment's layout row as stored (JSON decoded), or null: no row, no nx table here, or
 * not a JSON object.
 */
function nx_question_layout(PDO $DBH, int $aid): ?array {
    $out = null;
    $mode = $DBH->getAttribute(PDO::ATTR_ERRMODE);
    $DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        $stm = $DBH->prepare('SELECT layout FROM nx_question_layout WHERE imas_assessmentid=?');
        $stm->execute([$aid]);
        $raw = $stm->fetchColumn(0);
        if (is_string($raw)) {
            $doc = json_decode($raw, true);
            $out = is_array($doc) ? $doc : null;
        }
    } catch (PDOException $e) {
        // No nx table here: the engine's own behaviour.
        $out = null;
    } finally {
        $DBH->setAttribute(PDO::ATTR_ERRMODE, $mode);
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------
// Reading the JSON, as nx's parseDoc does

/** JavaScript's truthiness, for a decoded JSON value (nx writes shuffle as 0 or 1). */
function nx_layout_truthy($v): bool {
    if (is_array($v)) { return true; }
    if (is_string($v)) { return $v !== ''; }
    if (is_float($v)) { return $v != 0.0 && !is_nan($v); }
    return (bool) $v;
}

/** A JSON number that is an integer, as an int; else null. */
function nx_layout_int($v): ?int {
    if (is_int($v)) { return $v; }
    if (is_float($v) && is_finite($v) && floor($v) == $v && abs($v) < PHP_INT_MAX) { return intval($v); }
    return null;
}

function nx_layout_is_list($a): bool {
    return is_array($a) && ($a === [] || array_keys($a) === range(0, count($a) - 1));
}

/** A group of the JSON: ['shuffle' => bool, 'items' => [int | group, ...]], or null. */
function nx_layout_doc_group($raw, int $depth): ?array {
    if (!is_array($raw) || $depth > 20 || !isset($raw['items']) || !nx_layout_is_list($raw['items'])) {
        return null;
    }
    $items = [];
    foreach ($raw['items'] as $it) {
        $n = nx_layout_int($it);
        if ($n !== null) {
            $items[] = $n;
        } else {
            $sub = nx_layout_doc_group($it, $depth + 1);
            if ($sub !== null) { $items[] = $sub; }
        }
    }
    return ['shuffle' => nx_layout_truthy($raw['shuffle'] ?? null), 'items' => $items];
}

/**
 * The stored JSON (a string, or already decoded) as ['groups' => [...], 'parts' =>
 * [['name' => string, 'at' => ?int], ...]], or null for none or anything that isn't it.
 */
function nx_layout_parse_doc($raw): ?array {
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw)) { return null; }
    $groups = [];
    if (isset($raw['groups']) && nx_layout_is_list($raw['groups'])) {
        foreach ($raw['groups'] as $g) {
            $g = nx_layout_doc_group($g, 0);
            if ($g !== null) { $groups[] = $g; }
        }
    }
    $parts = [];
    if (isset($raw['parts']) && nx_layout_is_list($raw['parts'])) {
        foreach ($raw['parts'] as $p) {
            if (!is_array($p)) { continue; }
            $parts[] = [
                'name' => (isset($p['name']) && is_string($p['name'])) ? $p['name'] : '',
                'at' => nx_layout_int($p['at'] ?? null)
            ];
        }
    }
    return ['groups' => $groups, 'parts' => $parts];
}

/** A part's name as nx shows it: spaces collapsed, cut short; "Part A", "Part B", … if none. */
function nx_layout_part_name($name, int $i): string {
    $s = '';
    if (is_string($name)) {
        // JavaScript's \s
        $s = preg_replace('/[\s\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]+/u', ' ', $name);
        $s = trim((string) $s, ' ');
        $s = function_exists('mb_substr') ? mb_substr($s, 0, NX_PART_NAME_MAX, 'UTF-8') : substr($s, 0, NX_PART_NAME_MAX);
    }
    return $s !== '' ? $s : 'Part ' . chr(65 + $i);
}

/** The question ids of an itemorder entry (as AssessInfo::normalizeSettings gives it), in order. */
function nx_layout_entry_ids($entry): array {
    if (is_array($entry)) {
        return array_map('intval', array_values($entry['qids'] ?? []));
    }
    return [intval($entry)];
}

function nx_layout_common_prefix(array $a, array $b): array {
    $k = 0;
    while ($k < count($a) && $k < count($b) && $a[$k] === $b[$k]) { $k++; }
    return array_slice($a, 0, $k);
}

// ---------------------------------------------------------------------------------------------
// The tree ("Reading it" in docs/question-groups-design.md; nx's readLayout)

/**
 * The tree of itemorder's entries and the layout JSON.
 *
 * Each entry's groups are those of the first of its ids that a group names (groups walked depth
 * first in the JSON's order, the first group naming an id wins), from the outermost in. An entry
 * no group names takes what the entry before it and the next named entry after it share. Then,
 * with a stack of open groups, each entry closes the open groups not on its path and opens the
 * rest: a group whose entries are apart comes back as a second group with its settings, and a
 * group none of whose entries are left never appears. A part after the first starts at the
 * top-level node that holds the first entry with its `at`; it goes if there is none, or if that
 * node isn't after the previous part's.
 *
 * @param  array $itemorder  AssessInfo's parsed itemorder: question ids and pools
 * @param  mixed $doc        The JSON (string or decoded), or null for none
 * @return array [
 *   'nodes'  => top-level nodes: ['e' => entry index] or ['g' => group number],
 *   'groups' => group number => ['shuffle' => bool, 'kids' => nodes],
 *   'top'    => entry index => index of the top-level node holding it,
 *   'parts'  => [['name' => string, 'node' => top-level node index], ...], none or two or more,
 *   'active' => true when there is a group or two parts (else the stock deal applies)
 * ]
 */
function nx_layout_read(array $itemorder, $doc): array {
    $entries = array_values($itemorder);
    $n = count($entries);
    $doc = nx_layout_parse_doc($doc);
    if ($doc === null) {
        $nodes = [];
        $top = [];
        for ($i = 0; $i < $n; $i++) { $nodes[] = ['e' => $i]; $top[$i] = $i; }
        return ['nodes' => $nodes, 'groups' => [], 'top' => $top, 'parts' => [], 'active' => false];
    }

    // The JSON's groups, numbered as walked: spec => ['shuffle', 'parent'], and id => spec.
    $specs = [];
    $groupOf = [];
    $walk = function (array $g, ?int $parent) use (&$walk, &$specs, &$groupOf) {
        $s = count($specs);
        $specs[$s] = ['shuffle' => $g['shuffle'], 'parent' => $parent];
        foreach ($g['items'] as $it) {
            if (is_int($it)) {
                if (!isset($groupOf[$it])) { $groupOf[$it] = $s; }
            } else {
                $walk($it, $s);
            }
        }
    };
    foreach ($doc['groups'] as $g) { $walk($g, null); }
    $chain = function (int $s) use (&$specs): array {
        $out = [];
        for ($c = $s; $c !== null; $c = $specs[$c]['parent']) { array_unshift($out, $c); }
        return $out;
    };

    // Each entry's path.
    $named = [];
    for ($i = 0; $i < $n; $i++) {
        $named[$i] = null;
        foreach (nx_layout_entry_ids($entries[$i]) as $id) {
            if (isset($groupOf[$id])) { $named[$i] = $chain($groupOf[$id]); break; }
        }
    }
    $nextNamed = [];
    $after = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $nextNamed[$i] = $after;
        if ($named[$i] !== null) { $after = $named[$i]; }
    }
    $paths = [];
    for ($i = 0; $i < $n; $i++) {
        $paths[$i] = $named[$i] ?? nx_layout_common_prefix($i > 0 ? $paths[$i - 1] : [], $nextNamed[$i]);
    }

    // The tree.
    $nodes = [];
    $groups = [];
    $stack = []; // [spec, group number], outermost first
    $top = [];
    for ($i = 0; $i < $n; $i++) {
        $path = $paths[$i];
        $k = 0;
        while ($k < count($stack) && $k < count($path) && $stack[$k][0] === $path[$k]) { $k++; }
        $stack = array_slice($stack, 0, $k);
        for ($d = $k; $d < count($path); $d++) {
            $gnum = count($groups);
            $groups[$gnum] = ['shuffle' => $specs[$path[$d]]['shuffle'], 'kids' => []];
            if (count($stack) > 0) {
                $groups[$stack[count($stack) - 1][1]]['kids'][] = ['g' => $gnum];
            } else {
                $nodes[] = ['g' => $gnum];
            }
            $stack[] = [$path[$d], $gnum];
        }
        if (count($stack) > 0) {
            $groups[$stack[count($stack) - 1][1]]['kids'][] = ['e' => $i];
        } else {
            $nodes[] = ['e' => $i];
        }
        $top[$i] = count($nodes) - 1;
    }

    // The parts.
    $parts = [];
    $ps = array_slice($doc['parts'], 0, NX_MAX_PARTS);
    if (count($ps) >= 2 && count($nodes) > 0) {
        $entryOf = [];
        for ($i = 0; $i < $n; $i++) {
            foreach (nx_layout_entry_ids($entries[$i]) as $id) {
                if (!isset($entryOf[$id])) { $entryOf[$id] = $i; }
            }
        }
        $parts[] = ['name' => nx_layout_part_name($ps[0]['name'], 0), 'node' => 0];
        $last = 0;
        foreach (array_slice($ps, 1) as $p) {
            $i = ($p['at'] === null) ? null : ($entryOf[$p['at']] ?? null);
            if ($i === null || $top[$i] <= $last) { continue; }
            $last = $top[$i];
            $parts[] = ['name' => nx_layout_part_name($p['name'], count($parts)), 'node' => $last];
        }
        if (count($parts) < 2) { $parts = []; }
    }

    return [
        'nodes' => $nodes,
        'groups' => $groups,
        'top' => $top,
        'parts' => $parts,
        'active' => count($groups) > 0 || count($parts) >= 2
    ];
}

/** The part of each entry (entry index => part index); empty with fewer than two parts. */
function nx_layout_part_of_entries(array $read): array {
    if (count($read['parts']) < 2) { return []; }
    $out = [];
    foreach ($read['top'] as $i => $node) {
        $p = 0;
        foreach ($read['parts'] as $k => $part) {
            if ($part['node'] <= $node) { $p = $k; }
        }
        $out[$i] = $p;
    }
    return $out;
}

/**
 * The parts of an assessment, by question: null with fewer than two parts, else
 * ['names' => [...], 'of' => question id => part index]. A question id is in one entry: a pool
 * redraws within its pool, so every version of a question is in the same part.
 */
function nx_layout_parts_of_questions(array $read, array $itemorder): ?array {
    if (count($read['parts']) < 2) { return null; }
    $entries = array_values($itemorder);
    $partOf = nx_layout_part_of_entries($read);
    $of = [];
    foreach ($entries as $i => $e) {
        foreach (nx_layout_entry_ids($e) as $id) {
            if (!isset($of[$id])) { $of[$id] = $partOf[$i]; }
        }
    }
    return ['names' => array_column($read['parts'], 'name'), 'of' => $of];
}

// ---------------------------------------------------------------------------------------------
// Dealing ("Dealing" in docs/question-groups-design.md)

/** The questions whose copies stay together (nx_copy_sets keep_together): qid => questionsetid. */
function nx_layout_keep_keys(array $qout, array $sets, array $qsetOf): array {
    $keys = [];
    foreach ($qout as $qid) {
        $qs = $qsetOf[$qid] ?? 0;
        if (!empty($sets[$qs]['together'])) { $keys[$qid] = $qs; }
    }
    return $keys;
}

/** The first entry a node holds. */
function nx_layout_first_entry(array $read, array $node): int {
    while (!isset($node['e'])) {
        $node = $read['groups'][$node['g']]['kids'][0];
    }
    return $node['e'];
}

/**
 * Nodes side by side as the units that move: one each, but a run of bare copies of one question
 * set kept together ($keep, from nx_layout_keep_keys) is one. No run continues across a kid
 * whose index is in $breaks (a part's first node). [['kids' => [index, ...]], ...]
 */
function nx_layout_units(array $kids, array $entries, array $keep, array $breaks = []): array {
    $units = [];
    $prev = null;
    foreach ($kids as $k => $kid) {
        $key = null;
        if (isset($kid['e']) && !is_array($entries[$kid['e']])) {
            $key = $keep[intval($entries[$kid['e']])] ?? null;
        }
        if ($key !== null && $key === $prev && !in_array($k, $breaks, true)) {
            $units[count($units) - 1]['kids'][] = $k;
        } else {
            $units[] = ['kids' => [$k]];
        }
        $prev = $key;
    }
    return $units;
}

/**
 * A student's order of questions with the layout. Pools are already picked: $qout and $from are
 * the questions as AssessInfo's stock loop dealt them, in itemorder's order, and the entry each
 * came from (a pool's picks in their random order). A group whose shuffle is on shuffles what it
 * holds; the top level shuffles when shuffle bit 1, 16 or 32 is set, within each part and, with
 * page breaks, within each page (a node on the page it starts on); bit 16 keeps the first node
 * first and bit 32 the last node last. Kept copies move as one at their level. All the shuffles
 * use $RND, the deal's own generator, so a deal seeded for every student alike (bit 4) is.
 */
function nx_layout_deal(array $read, array $itemorder, array $qout, array $from, array $keep, int $shuffle, array $pagebreaks, $RND): array {
    $entries = array_values($itemorder);
    $dealt = [];
    foreach ($entries as $i => $e) { $dealt[$i] = []; }
    foreach (array_values($qout) as $k => $qid) { $dealt[$from[$k]][] = $qid; }

    // A node's questions, its groups dealt (the deepest first).
    $seq = function (array $node) use (&$seq, $read, $entries, $dealt, $keep, $RND): array {
        if (isset($node['e'])) { return $dealt[$node['e']]; }
        $g = $read['groups'][$node['g']];
        $kidqs = array_map($seq, $g['kids']);
        $units = nx_layout_units($g['kids'], $entries, $keep);
        if ($g['shuffle']) { $RND->shuffle($units); }
        $out = [];
        foreach ($units as $u) {
            foreach ($u['kids'] as $k) { $out = array_merge($out, $kidqs[$k]); }
        }
        return $out;
    };
    $nodeqs = array_map($seq, $read['nodes']);

    $partStarts = array_column($read['parts'], 'node');
    $units = nx_layout_units($read['nodes'], $entries, $keep, $partStarts);
    if ($shuffle & (1 + 16 + 32)) {
        // Where each node starts in the order before shuffling: page breaks count in it.
        $start = [];
        $pos = 0;
        foreach ($entries as $i => $e) { $start[$i] = $pos; $pos += count($dealt[$i]); }
        $breaks = array_filter(array_map('intval', $pagebreaks), function ($b) { return $b !== 0; });
        foreach ($units as $u => $unit) {
            $node = $unit['kids'][0];
            $part = 0;
            foreach ($partStarts as $p => $at) {
                if ($at <= $node) { $part = $p; }
            }
            $at = $start[nx_layout_first_entry($read, $read['nodes'][$node])];
            $page = 0;
            foreach ($breaks as $b) {
                if ($at >= $b) { $page++; }
            }
            $units[$u]['seg'] = $part . ':' . $page;
        }
        $first = null;
        $last = null;
        if (($shuffle & 16) && count($units) > 0) { $first = array_shift($units); }
        if (($shuffle & 32) && count($units) > 0) { $last = array_pop($units); }
        $segs = [];
        foreach ($units as $unit) {
            if (count($segs) === 0 || $segs[count($segs) - 1][0]['seg'] !== $unit['seg']) {
                $segs[] = [$unit];
            } else {
                $segs[count($segs) - 1][] = $unit;
            }
        }
        $units = [];
        foreach ($segs as $seg) {
            $RND->shuffle($seg);
            $units = array_merge($units, $seg);
        }
        if ($first !== null) { array_unshift($units, $first); }
        if ($last !== null) { $units[] = $last; }
    }
    $out = [];
    foreach ($units as $unit) {
        foreach ($unit['kids'] as $k) {
            foreach ($nodeqs[$k] as $qid) { $out[] = $qid; }
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------
// Gates ("Gates" in docs/question-groups-design.md)

/**
 * The part of each question of an assessment version (qn => part), from its current question
 * id. A question whose id is no longer in the assessment takes the part of the one before it.
 */
function nx_parts_of_version(array $of, array $questions): array {
    $out = [];
    $prev = 0;
    foreach ($questions as $qn => $q) {
        $qv = $q['question_versions'] ?? [];
        if (count($qv) > 0) {
            $qid = intval($qv[count($qv) - 1]['qid']);
            if (isset($of[$qid])) { $prev = $of[$qid]; }
        }
        $out[$qn] = $prev;
    }
    return $out;
}

/**
 * Where the parts stand for a student's assessment version.
 * @param  array    $names     The parts' names
 * @param  array    $partOfQn  qn => part (nx_parts_of_version); empty when nothing is dealt yet
 * @param  string   $rule      'correct' (homework: a part opens once every question before it
 *                             is finished) or 'handin' (test: once the part before is handed in)
 * @param  array    $closed    The handed-in parts (the version's nx_closed); for 'handin'
 * @param  callable $finished  qn => bool, a question finished; for 'correct', asked in order
 *                             only until the first part not finished
 * @param  bool     $ungated   A viewer the gates don't apply to (a teacher's preview): every
 *                             part open, none shut
 * @return array ['names', 'starts' (first qn of each part), 'rule', 'open' (the highest open
 *               part), 'closed' (the handed-in parts), 'part' (qn => part)]
 */
function nx_parts_state(array $names, array $partOfQn, string $rule, array $closed, callable $finished, bool $ungated = false): array {
    $n = count($names);
    $starts = [];
    if (count($partOfQn) > 0) {
        foreach ($partOfQn as $qn => $p) {
            if (!isset($starts[$p]) || $qn < $starts[$p]) { $starts[$p] = $qn; }
        }
        $next = count($partOfQn);
        for ($p = $n - 1; $p >= 0; $p--) {
            if (!isset($starts[$p])) { $starts[$p] = $next; }
            $next = $starts[$p];
        }
        ksort($starts);
        $starts = array_values($starts);
    }
    $shut = [];
    if ($rule === 'handin') {
        foreach ($closed as $p) {
            $p = intval($p);
            if ($p >= 0 && $p < $n && !in_array($p, $shut, true)) { $shut[] = $p; }
        }
        sort($shut);
    }
    $open = 0;
    if ($ungated) {
        $open = max(0, $n - 1);
        $shut = [];
    } else if ($rule === 'handin') {
        while ($open < $n - 1 && in_array($open, $shut, true)) { $open++; }
    } else if (count($partOfQn) > 0) {
        while ($open < $n - 1) {
            $done = true;
            foreach ($partOfQn as $qn => $p) {
                if ($p === $open && !$finished($qn)) { $done = false; break; }
            }
            if (!$done) { break; }
            $open++;
        }
    }
    return ['names' => array_values($names), 'starts' => $starts, 'rule' => $rule, 'open' => $open,
        'closed' => $shut, 'part' => $partOfQn];
}

/** The assessment info's nx_parts: what the player is told; null with fewer than two parts. */
function nx_parts_out(?array $state): ?array {
    if ($state === null) { return null; }
    return [
        'names' => $state['names'],
        'starts' => $state['starts'],
        'rule' => $state['rule'],
        'open' => $state['open'],
        'closed' => $state['closed']
    ];
}

/**
 * Why a student may not open, answer or save one of the questions $qns (question numbers; a
 * non-numeric key such as autosave's 'gen' is skipped): null when they may, else the engine's
 * JSON error ['error' => 'nx_part_locked' | 'nx_part_closed', 'detail' => text, 'part' => part].
 * A teacher's preview ($canViewAll; a teacher in student view is a student here) is never refused.
 */
function nx_gate_refusal(?array $state, array $qns, bool $canViewAll = false): ?array {
    if ($state === null || $canViewAll) { return null; }
    $names = $state['names'];
    foreach ($qns as $qn) {
        if (!is_int($qn) && !(is_string($qn) && ctype_digit($qn))) { continue; }
        $qn = intval($qn);
        if (!isset($state['part'][$qn])) { continue; }
        $p = $state['part'][$qn];
        if ($state['rule'] === 'handin' && in_array($p, $state['closed'], true)) {
            return ['error' => 'nx_part_closed', 'part' => $p,
                'detail' => $names[$p] . ' is handed in: its questions can\'t be opened or changed.'];
        }
        if ($p > $state['open']) {
            $blocking = $names[$state['open']];
            return ['error' => 'nx_part_locked', 'part' => $p,
                'detail' => $state['rule'] === 'handin'
                    ? $names[$p] . ' opens once ' . $blocking . ' is handed in.'
                    : $names[$p] . ' opens once every question in ' . $blocking . ' is right or has no tries left.'];
        }
    }
    return null;
}

/** $qns without the questions nx_gate_refusal would refuse (keys kept). */
function nx_gate_keep_open(?array $state, array $qns, bool $canViewAll = false): array {
    return array_filter($qns, function ($qn) use ($state, $canViewAll) {
        return nx_gate_refusal($state, [$qn], $canViewAll) === null;
    });
}

/** $byqn (keyed by question number) without the questions nx_gate_refusal would refuse. */
function nx_gate_keep_open_keys(?array $state, array $byqn, bool $canViewAll = false): array {
    return array_filter($byqn, function ($qn) use ($state, $canViewAll) {
        return nx_gate_refusal($state, [$qn], $canViewAll) === null;
    }, ARRAY_FILTER_USE_KEY);
}

/** For the endpoints: refuse a request for a gated question with the engine's JSON error. */
function nx_refuse_gated(?array $state, array $qns, bool $canViewAll): void {
    $err = nx_gate_refusal($state, $qns, $canViewAll);
    if ($err !== null) {
        echo json_encode($err);
        exit;
    }
}
