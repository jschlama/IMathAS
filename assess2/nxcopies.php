<?php
/**
 * Copies of a question in one assessment, for imathas-nx. (Fork-only file.)
 *
 * A copy is the same question set in the assessment more than once (an imas_questions row
 * each). nx's Questions tab can ask two things of a question set's copies, kept in its own table
 * nx_copy_sets (imathas-nx migrations/0029_copy_sets.sql):
 *  - keep_together: copies next to each other in the order stay next to each other when the
 *    order is shuffled (AssessInfo::assignQuestionsAndSeeds shuffles runs of them as one);
 *  - unique_vars: variables (a comma list of names, no `$`) whose values differ between the
 *    copies one student is dealt. Each copy's seed is drawn as the engine draws it, the
 *    question's code is run for it, and a seed that repeats a value already dealt to an earlier
 *    copy is drawn again (best of NX_UNIQUE_TRIES when the values run out).
 *
 * With no row for an assessment, or no nx_copy_sets table at all (an install without nx),
 * nothing here changes what the engine deals.
 */

const NX_UNIQUE_TRIES = 40;

/**
 * The assessment's copy settings: questionsetid => ['together' => bool, 'unique' => names].
 * Empty when there are none, or no nx table to read.
 */
function nx_copy_sets(PDO $DBH, int $aid): array {
    $out = [];
    $mode = $DBH->getAttribute(PDO::ATTR_ERRMODE);
    $DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        $stm = $DBH->prepare('SELECT imas_questionsetid, keep_together, unique_vars FROM nx_copy_sets WHERE imas_assessmentid=?');
        $stm->execute([$aid]);
        while ($row = $stm->fetch(PDO::FETCH_ASSOC)) {
            $out[intval($row['imas_questionsetid'])] = [
                'together' => intval($row['keep_together']) === 1,
                'unique' => nx_unique_var_names($row['unique_vars'])
            ];
        }
    } catch (PDOException $e) {
        // No nx table here: the engine's own behaviour.
        $out = [];
    } finally {
        $DBH->setAttribute(PDO::ATTR_ERRMODE, $mode);
    }
    return $out;
}

/** "a,b" => ['a', 'b']: only names the question code could set. */
function nx_unique_var_names($raw): array {
    $out = [];
    foreach (explode(',', (string) $raw) as $v) {
        $v = ltrim(trim($v), '$');
        if (preg_match('/^[A-Za-z_]\w*$/', $v) && !in_array($v, $out, true)) {
            $out[] = $v;
        }
    }
    return $out;
}

/**
 * The questions whose copies stay together, as qid => questionsetid; empty when no two of them
 * sit next to each other in $qout (nothing to keep together: the stock shuffle runs).
 */
function nx_together_keys(array $qout, array $sets, array $qsetOf): array {
    $keys = [];
    foreach ($qout as $qid) {
        $qs = $qsetOf[$qid] ?? 0;
        if (!empty($sets[$qs]['together'])) {
            $keys[$qid] = $qs;
        }
    }
    $qout = array_values($qout);
    for ($i = 1; $i < count($qout); $i++) {
        if (isset($keys[$qout[$i]]) && isset($keys[$qout[$i-1]])
            && $keys[$qout[$i]] === $keys[$qout[$i-1]]
        ) {
            return $keys;
        }
    }
    return [];
}

/**
 * AssessInfo's shuffle (shuffle bits 1, 16 and 32, within pages when there are page breaks),
 * with each run of copies kept together ($keys, from nx_together_keys) moved as one: "all but
 * the first" keeps the first run first, "all but the last" the last run last, and a run is on
 * the page its first question is on.
 */
function nx_shuffle_runs(array $qout, array $keys, int $shuffle, array $pagebreaks, $RND): array {
    $units = [];
    $prev = null;
    foreach (array_values($qout) as $pos => $qid) {
        $key = $keys[$qid] ?? null;
        if ($key !== null && $key === $prev) {
            $units[count($units) - 1]['qs'][] = $qid;
        } else {
            $units[] = ['at' => $pos, 'qs' => [$qid]];
        }
        $prev = $key;
    }
    $first = null;
    $last = null;
    if (($shuffle & 16) && count($units) > 0) {
        $first = array_shift($units);
    }
    if (($shuffle & 32) && count($units) > 0) {
        $last = array_pop($units);
    }
    if ($shuffle & (1 + 16 + 32)) {
        $breaks = array_filter(array_map('intval', $pagebreaks), function ($b) { return $b !== 0; });
        if (!empty($breaks)) {
            $pages = [];
            foreach ($units as $u) {
                $page = 0;
                foreach ($breaks as $b) {
                    if ($u['at'] >= $b) { $page++; }
                }
                $pages[$page][] = $u;
            }
            ksort($pages);
            $units = [];
            foreach ($pages as $group) {
                $RND->shuffle($group);
                $units = array_merge($units, $group);
            }
        } else {
            $RND->shuffle($units);
        }
    }
    if ($first !== null) { array_unshift($units, $first); }
    if ($last !== null) { $units[] = $last; }
    $out = [];
    foreach ($units as $u) {
        foreach ($u['qs'] as $qid) { $out[] = $qid; }
    }
    return $out;
}

/**
 * The seed for one copy: $seed, or another from $another($try) where $seed would repeat a value
 * in $taken (var => [value key => true]). The first seed with no repeat, else the one with
 * fewest. [$seed, value keys by var], or [$seed, null] where the code can't be run for it.
 * $valuesOf($qsetid, $seed, $vars) gives the value keys (nx_question_values).
 */
function nx_pick_seed(int $qsetid, array $vars, int $seed, array $taken, callable $valuesOf, callable $another): array {
    $best = null;
    $bestHits = PHP_INT_MAX;
    $cur = $seed;
    for ($try = 0; $try <= NX_UNIQUE_TRIES; $try++) {
        if ($try > 0) {
            $cur = intval($another($try));
        }
        $vals = $valuesOf($qsetid, $cur, $vars);
        if ($vals === null) {
            if ($try === 0) { return [$seed, null]; } // its code fails: left as dealt
            continue;
        }
        $hits = 0;
        foreach ($vars as $v) {
            if (isset($taken[$v][$vals[$v]])) { $hits++; }
        }
        if ($hits < $bestHits) {
            $best = [$cur, $vals];
            $bestHits = $hits;
        }
        if ($hits === 0) { break; }
    }
    return $best ?? [$seed, null];
}

/**
 * Seeds for a newly dealt version ($qout and $seeds as assignQuestionsAndSeeds made them), each
 * copy's chosen variables different from the earlier copies'. $another($qid, $seed, $try) draws
 * the next seed to try, as the engine would draw one for that question.
 */
function nx_unique_seeds(array $qout, array $seeds, array $sets, array $qsetOf, callable $valuesOf, callable $another): array {
    $byset = [];
    foreach ($qout as $pos => $qid) {
        $qs = $qsetOf[$qid] ?? 0;
        if (!empty($sets[$qs]['unique'])) {
            $byset[$qs][] = $pos;
        }
    }
    foreach ($byset as $qs => $positions) {
        if (count($positions) < 2) { continue; }
        $vars = $sets[$qs]['unique'];
        $taken = [];
        foreach ($positions as $pos) {
            $qid = $qout[$pos];
            $dealt = intval($seeds[$pos]);
            list($seed, $vals) = nx_pick_seed($qs, $vars, $dealt, $taken, $valuesOf,
                function ($try) use ($another, $qid, $dealt) { return $another($qid, $dealt, $try); });
            $seeds[$pos] = $seed;
            if ($vals !== null) {
                foreach ($vars as $v) { $taken[$v][$vals[$v]] = true; }
            }
        }
    }
    return $seeds;
}

/**
 * A regenerated copy's seed ("try a similar problem", a version deleted in the gradebook): its
 * chosen variables different from the other copies' in the version, $siblings ([qid, seed] of
 * the other questions as they stand).
 */
function nx_unique_regen_seed(int $qid, int $seed, array $siblings, array $sets, array $qsetOf, callable $valuesOf, callable $another): int {
    $qs = $qsetOf[$qid] ?? 0;
    $vars = $sets[$qs]['unique'] ?? [];
    if (empty($vars)) { return $seed; }
    $taken = [];
    foreach ($siblings as $sib) {
        list($sq, $ss) = $sib;
        if (($qsetOf[$sq] ?? -1) !== $qs) { continue; }
        $vals = $valuesOf($qs, intval($ss), $vars);
        if ($vals === null) { continue; }
        foreach ($vars as $v) { $taken[$v][$vals[$v]] = true; }
    }
    if (empty($taken)) { return $seed; }
    list($out) = nx_pick_seed($qs, $vars, $seed, $taken, $valuesOf,
        function ($try) use ($another, $qid, $seed) { return $another($qid, $seed, $try); });
    return $out;
}

/**
 * The chosen variables of a question set at a seed, each as a comparable key (nx_value_key), or
 * null where its code can't be run. Remembered for the request: a version is dealt once.
 */
function nx_question_values(PDO $DBH, int $qsetid, int $seed, array $vars): ?array {
    static $code = [];
    static $memo = [];
    $key = $qsetid . ':' . $seed . ':' . implode(',', $vars);
    if (array_key_exists($key, $memo)) { return $memo[$key]; }
    if (!array_key_exists($qsetid, $code)) {
        $stm = $DBH->prepare('SELECT qtype, control, qcontrol, answer FROM imas_questionset WHERE id=?');
        $stm->execute([$qsetid]);
        $code[$qsetid] = $stm->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($code[$qsetid] === null) { return $memo[$key] = null; }
    $all = nx_question_vars($code[$qsetid], $qsetid, $seed);
    if ($all === null) { return $memo[$key] = null; }
    $out = [];
    foreach ($vars as $v) {
        $out[$v] = array_key_exists($v, $all) ? nx_value_key($all[$v]) : 'unset';
    }
    return $memo[$key] = $out;
}

/** A value as a key that is equal for equal values: 3, 3.0 and "3" alike; arrays by content. */
function nx_value_key($v): string {
    if (is_bool($v) || $v === null) { return 'x:' . json_encode($v); }
    if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
        $f = floatval($v);
        return 'n:' . (is_finite($f) ? sprintf('%.12g', $f) : (string) $f);
    }
    if (is_array($v)) {
        return 'a:' . json_encode(array_map('nx_value_key', $v));
    }
    return 's:' . (string) $v;
}

/**
 * Run a question's code at a seed as QuestionHtmlGenerator::getQuestion runs it — the seed set,
 * then its control, question control and answer sections — and give back every variable it
 * set, or null where it throws. Nothing it prints or warns is kept, and the engine's random
 * generator and assessver are put back as they were.
 */
function nx_question_vars(array $nx_q, int $db_qsetid, int $nx_seed): ?array {
    require_once __DIR__ . '/../includes/sanitize.php';
    require_once __DIR__ . '/../assessment/mathphp2.php';
    require_once __DIR__ . '/../assessment/mathparser.php';
    require_once __DIR__ . '/../assessment/interpret5.php';
    require_once __DIR__ . '/../assessment/macros.php';

    $nx_hadver = array_key_exists('assessver', $GLOBALS);
    $nx_ver = $GLOBALS['assessver'] ?? null;
    $nx_rnd = $GLOBALS['RND'] ?? null;
    $GLOBALS['assessver'] = 2;
    $GLOBALS['RND'] = new Rand();
    set_error_handler(function () { return true; });
    ob_start();
    $nx_ok = true;
    try {
        // What getQuestion gives the code to read, for a version nobody has answered yet.
        $stuanswers = [];
        $stuanswersval = [];
        $autosaves = [];
        $scorenonzero = [];
        $scoreiscorrect = [];
        $partattemptn = [];
        $attemptn = 0;
        $thisq = 1;
        $showHints = true;
        $currentseed = $nx_seed;
        $GLOBALS['RND']->srand($nx_seed);
        $nx_code = interpret('control', $nx_q['qtype'], $nx_q['control'], 1, [$db_qsetid]);
        if ($nx_code !== 'error;') {
            eval($nx_code);
        }
        unset($nx_code);
        if (!empty($nx_q['qcontrol'])) {
            eval(interpret('qcontrol', $nx_q['qtype'], $nx_q['qcontrol'], 1, [$db_qsetid]));
        }
        if (!empty($nx_q['answer'])) {
            eval(interpret('answer', $nx_q['qtype'], $nx_q['answer'], 1, [$db_qsetid]));
        }
    } catch (\Throwable $t) {
        $nx_ok = false;
    }
    ob_end_clean();
    restore_error_handler();
    $nx_vars = get_defined_vars();
    $GLOBALS['RND'] = $nx_rnd;
    if ($nx_hadver) {
        $GLOBALS['assessver'] = $nx_ver;
    } else {
        unset($GLOBALS['assessver']);
    }
    return $nx_ok ? $nx_vars : null;
}
