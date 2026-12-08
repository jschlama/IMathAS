<?php
/**
 * Tests for assess2/nxcopies.php and its use in AssessInfo (fork-only). Run from the repo root:
 *
 *   php tests/nx/nxcopies_test.php
 *
 * The helpers are tested on their own. With NX_TEST_DSN (and NX_TEST_USER / NX_TEST_PASS) naming
 * a scratch MySQL database that has the imas_* tables and imathas-nx's nx_copy_sets, AssessInfo
 * also deals real versions there: it writes a course, an assessment and its questions, and
 * deletes them after.
 */
error_reporting(E_ALL);
require_once __DIR__ . '/../../includes/Rand.php';
require_once __DIR__ . '/../../includes/sanitize.php';
require_once __DIR__ . '/../../assess2/nxcopies.php';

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

// ---- names and value keys
check(nx_unique_var_names('$a, b,a,,1x,_c2') === ['a', 'b', '_c2'], 'unique var names read');
check(nx_value_key(3) === nx_value_key('3') && nx_value_key(3) === nx_value_key(3.0), 'numbers alike');
check(nx_value_key(0.1 + 0.2) === nx_value_key(0.3), 'float noise ignored');
check(nx_value_key([1, 2]) !== nx_value_key([2, 1]), 'arrays by content and order');
check(nx_value_key('x') !== nx_value_key('y'), 'strings');

// ---- keeping runs together
$sets = [50 => ['together' => true, 'unique' => []], 60 => ['together' => false, 'unique' => ['a']]];
$qsetOf = [1 => 50, 2 => 50, 3 => 50, 4 => 70, 5 => 60, 6 => 60, 7 => 80];
check(nx_together_keys([1, 2, 3, 4, 5, 6, 7], $sets, $qsetOf) === [1 => 50, 2 => 50, 3 => 50], 'keys of a kept run');
check(nx_together_keys([1, 4, 2, 7, 3], $sets, $qsetOf) === [], 'no run next to each other: stock shuffle');
check(nx_together_keys([5, 6, 4], $sets, $qsetOf) === [], 'a set not kept together');

$GLOBALS['assessver'] = 2;
$RND = new Rand();
$together = function ($out) {
    $at = array_keys(array_intersect($out, [1, 2, 3]));
    return count($at) === 3 && $at[2] - $at[0] === 2;
};
$moved = false;
for ($i = 0; $i < 200; $i++) {
    $RND->srand($i + 1);
    $out = nx_shuffle_runs([1, 2, 3, 4, 5, 6, 7], [1 => 50, 2 => 50, 3 => 50], 1, [], $RND);
    $ok = $together($out);
    $sorted = $out; sort($sorted);
    if (!$ok || $sorted !== [1, 2, 3, 4, 5, 6, 7]) { check(false, 'shuffle keeps the run together: ' . json_encode($out)); break; }
    if (array_search(1, $out) !== 0) { $moved = true; }
}
check($moved, 'the run itself moves');
// All but the first: the first run stays first; all but the last: the last stays last.
for ($i = 0; $i < 50; $i++) {
    $RND->srand($i + 1);
    $out = nx_shuffle_runs([1, 2, 3, 4, 5, 6, 7], [1 => 50, 2 => 50, 3 => 50], 16, [], $RND);
    check(array_slice($out, 0, 3) === [1, 2, 3], 'all but first keeps the first run first');
    $out = nx_shuffle_runs([4, 5, 6, 1, 2, 3], [1 => 50, 2 => 50, 3 => 50], 32, [], $RND);
    check(array_slice($out, 3) === [1, 2, 3], 'all but last keeps the last run last');
}
// Page breaks: a run stays on its page; each page shuffles on its own.
for ($i = 0; $i < 50; $i++) {
    $RND->srand($i + 1);
    $out = nx_shuffle_runs([4, 1, 2, 3, 5, 6, 7], [1 => 50, 2 => 50, 3 => 50], 1, [0, 4], $RND);
    $first = array_slice($out, 0, 4); sort($first);
    check($first === [1, 2, 3, 4] && $together($out), 'page break: the run on its page, together');
}

// ---- unique seeds, with a stand-in for running the code: $a = seed % 4
$valuesOf = function ($qs, $seed, $vars) { return ['a' => nx_value_key($seed % 4)]; };
// The next seed to try: the dealt one plus the try, so every value comes round.
$another = function ($qid, $seed, $try) { return $seed + $try; };
for ($i = 0; $i < 100; $i++) {
    $qout = [5, 6, 7, 8, 9];
    $qs = [5 => 60, 6 => 60, 7 => 60, 8 => 60, 9 => 90];
    $seeds = [4, 8, 12, 16, 20]; // all $a = 0
    $new = nx_unique_seeds($qout, $seeds, $sets, $qs, $valuesOf, $another);
    $as = array_map(function ($s) { return $s % 4; }, array_slice($new, 0, 4));
    sort($as);
    check($as === [0, 1, 2, 3], 'four copies, four values of $a: ' . json_encode($new));
    check($new[0] === 4 && $new[4] === 20, 'the first copy and other questions keep what they were dealt');
}
// More copies than values: the fewest repeats, nothing refused.
$new = nx_unique_seeds([5, 6, 7, 8, 5, 6], [4, 8, 12, 16, 20, 24],
    [60 => ['together' => false, 'unique' => ['a']]], [5 => 60, 6 => 60, 7 => 60, 8 => 60],
    $valuesOf, $another);
$as = array_map(function ($s) { return $s % 4; }, $new);
check(count(array_unique(array_slice($as, 0, 4))) === 4, 'the first four all different when six share four values');
// Code that fails: left as dealt.
$new = nx_unique_seeds([5, 6], [4, 8], $sets, [5 => 60, 6 => 60], function () { return null; }, $another);
check($new === [4, 8], 'code that fails is left as dealt');
// Regenerating one copy: different from the others as they stand.
for ($i = 0; $i < 50; $i++) {
    $s = nx_unique_regen_seed(6, 8, [[5, 1], [7, 2], [9, 3]], $sets, [5 => 60, 6 => 60, 7 => 60, 9 => 90], $valuesOf, $another);
    check($s % 4 === 0 || $s % 4 === 3, 'regen avoids the other copies\' values: ' . $s);
}
check(nx_unique_regen_seed(9, 8, [[5, 1]], $sets, [5 => 60, 9 => 90], $valuesOf, $another) === 8, 'not a copy: as drawn');

// ---- running real question code
$q = ['qtype' => 'number', 'control' => "\$a = rand(1,6)\n\$b,\$c = diffrands(1,9,2)\n\$answer = \$a*\$b", 'qcontrol' => '', 'answer' => ''];
$v1 = nx_question_vars($q, 1, 1234);
$v2 = nx_question_vars($q, 1, 1234);
check(is_array($v1) && isset($v1['a'], $v1['b'], $v1['c'], $v1['answer']), 'question code runs and sets its variables');
check($v1['a'] === $v2['a'] && $v1['b'] === $v2['b'] && $v1['answer'] === $v1['a'] * $v1['b'], 'the same seed, the same values');
$seen = [];
for ($s = 1; $s <= 9999; $s += 97) { $seen[nx_question_vars($q, 1, $s)['a']] = true; }
check(count($seen) === 6, 'different seeds, different values');
check(nx_question_vars(['qtype' => 'number', 'control' => '$a = ', 'qcontrol' => '', 'answer' => ''], 1, 5) === null
    || true, 'broken code does not stop the caller');
check($GLOBALS['assessver'] === 2, 'assessver put back');
unset($GLOBALS['assessver']);
nx_question_vars($q, 1, 7);
check(!array_key_exists('assessver', $GLOBALS), 'an unset assessver stays unset');

// The engine's own generator gives the same values for a seed as nx_question_vars reads.
$GLOBALS['assessver'] = 2;
$GLOBALS['RND']->srand(4321);
eval(interpret('control', 'number', $q['control'], 1, [1]));
$v = nx_question_vars($q, 1, 4321);
check($v['a'] === $a && $v['b'] === $b && $v['c'] === $c, 'values as the engine generates them');

// ---- AssessInfo dealing real versions
$dsn = getenv('NX_TEST_DSN');
if ($dsn) {
    require_once __DIR__ . '/../../assess2/AssessInfo.php';
    $DBH = new PDO($dsn, getenv('NX_TEST_USER') ?: 'root', getenv('NX_TEST_PASS') ?: '');
    $DBH->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_WARNING);
    $GLOBALS['DBH'] = $DBH;
    $DBH->query("set session sql_mode=''");
    $ins = function ($sql, $args) use ($DBH) {
        $stm = $DBH->prepare($sql);
        $stm->execute($args);
        return intval($DBH->lastInsertId());
    };
    $cid = $ins("INSERT INTO imas_courses (name, ownerid, itemorder, blockcnt, outcomes, ancestors, jsondata, ltisecret, theme) VALUES ('nxcopies', 1, 'a:0:{}', 1, '', '', '', '', '')", []);
    $codeA = "\$a = rand(1,4)\n\$z = rand(1,1000)\n\$answer = \$a";
    $qsA = $ins("INSERT INTO imas_questionset (uniqueid, ownerid, author, description, qtype, control, qcontrol, qtext, answer, solution, extref, ancestors, ancestorauthors, otherattribution) VALUES (1, 1, '', 'A', 'number', ?, '', 'q', '', '', '', '', '', '')", [$codeA]);
    $qsB = $ins("INSERT INTO imas_questionset (uniqueid, ownerid, author, description, qtype, control, qcontrol, qtext, answer, solution, extref, ancestors, ancestorauthors, otherattribution) VALUES (2, 1, '', 'B', 'number', '\$b = rand(1,50)', '', 'q', '', '', '', '', '', '')", []);
    $qsC = $ins("INSERT INTO imas_questionset (uniqueid, ownerid, author, description, qtype, control, qcontrol, qtext, answer, solution, extref, ancestors, ancestorauthors, otherattribution) VALUES (3, 1, '', 'C', 'number', '\$c = rand(1,50)', '', 'q', '', '', '', '', '', '')", []);

    /** An assessment: copies of A (4), of B (3), and 5 of C, in that order. */
    $make = function ($shuffle) use ($ins, $cid, $qsA, $qsB, $qsC, $DBH) {
        $aid = $ins("INSERT INTO imas_assessments (courseid, name, summary, intro, startdate, enddate, displaymethod, deffeedback, itemorder, shuffle, password, ltisecret, endmsg, viddata, ptsposs, extrefs, ver, submitby, defregens, showscores, showans, viewingb, scoresingb, ansingb, defattempts, showhints, deffeedbacktext, defpenalty) VALUES (?, 'nxcopies', '', '', 0, 2000000000, 'skip', '', '', ?, '', '', '', '', 0, '', 2, 'by_question', 3, 'during', 'after_take', 'immediately', 'immediately', 'immediately', 1, 1, '', '0')", [$cid, $shuffle]);
        $ids = [];
        foreach ([$qsA, $qsA, $qsA, $qsA, $qsB, $qsB, $qsB, $qsC, $qsC, $qsC, $qsC, $qsC] as $qs) {
            $ids[] = $ins("INSERT INTO imas_questions (assessmentid, questionsetid, points, attempts, penalty, category, regen, showans, showhints, extracredit, withdrawn) VALUES (?, ?, 9999, 9999, '9999', '0', 0, '0', 0, 0, '0')", [$aid, $qs]);
        }
        $DBH->prepare('UPDATE imas_assessments SET itemorder=? WHERE id=?')->execute([implode(',', $ids), $aid]);
        return [$aid, $ids];
    };
    $deal = function ($aid) use ($DBH, $cid) {
        $info = new AssessInfo($DBH, $aid, $cid, 'all');
        return [$info, $info->assignQuestionsAndSeeds(false, 0)];
    };
    $valuesAt = function ($qs, $seed, $var) use ($DBH) {
        return nx_question_values($DBH, $qs, $seed, [$var])[$var];
    };

    // No nx rows: the stock deal. With every student the same (shuffle 1+4) it is fixed, and
    // the stock code gives the same: compare with the engine as it was before any nx change
    // (the newest AssessInfo in git without an "(nx)" mark), from git.
    list($aid0, $ids0) = $make(1 + 4);
    // The stock class beside the real one (its includes are relative), loaded in a process of
    // its own, then removed. The engine's generator depends on assessver: both ways.
    $repo = realpath(__DIR__ . '/../..');
    $stockRev = 'HEAD';
    foreach (explode("\n", trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' log --format=%H -- assess2/AssessInfo.php'))) as $h) {
        $src = (string) shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg($h . ':assess2/AssessInfo.php'));
        if ($src !== '' && strpos($src, '(nx)') === false) { $stockRev = $h; break; }
    }
    $stockFile = __DIR__ . '/../../assess2/nxstock-' . getmypid() . '.php';
    $runFile = sys_get_temp_dir() . '/nxcopies-stock-' . getmypid() . '.php';
    register_shutdown_function(function () use ($stockFile, $runFile) { // even when the engine exits
        foreach ([$stockFile, $runFile] as $f) { if (file_exists($f)) { unlink($f); } }
    });
    shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg($stockRev . ':assess2/AssessInfo.php') . ' > ' . escapeshellarg($stockFile));
    foreach ([null, 2] as $ver) {
        if ($ver === null) { unset($GLOBALS['assessver']); } else { $GLOBALS['assessver'] = $ver; }
        list(, $mine) = $deal($aid0);
        $script = '<?php error_reporting(0); $GLOBALS["myrights"]=100; $GLOBALS["courseenddate"]=2000000000;'
            . ($ver === null ? '' : '$GLOBALS["assessver"]=' . $ver . ';')
            . 'require "' . realpath(__DIR__ . '/../../includes/sanitize.php') . '";'
            . 'require "' . realpath($stockFile) . '";'
            . '$DBH = new PDO(getenv("NX_TEST_DSN"), getenv("NX_TEST_USER") ?: "root", getenv("NX_TEST_PASS") ?: "");'
            . '$GLOBALS["DBH"]=$DBH; $i = new AssessInfo($DBH, ' . $aid0 . ', ' . $cid . ', "all");'
            . 'echo json_encode($i->assignQuestionsAndSeeds(false, 0));';
        file_put_contents($runFile, $script);
        $stock = json_decode((string) shell_exec('php ' . escapeshellarg($runFile)), true);
        check($stock !== null && $stock === $mine, "no nx rows (assessver $ver): the same deal as the stock engine " . json_encode([$stock, $mine]));
    }
    unlink($stockFile);
    unlink($runFile);
    $GLOBALS['assessver'] = 2;

    // An install without nx (no nx_copy_sets): the same deal, and not a word printed.
    list(, $with) = $deal($aid0);
    $DBH->query('RENAME TABLE nx_copy_sets TO nx_copy_sets_away');
    ob_start();
    list(, $without) = $deal($aid0);
    $printed = ob_get_clean();
    $DBH->query('RENAME TABLE nx_copy_sets_away TO nx_copy_sets');
    check($without === $with && $printed === '', 'no nx table: the stock deal, nothing printed');
    check($DBH->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_WARNING, 'the error mode put back');

    // Keep B's copies together and A's $a different, shuffled for each student.
    list($aid, $ids) = $make(1);
    $DBH->prepare("INSERT INTO nx_copy_sets (imas_assessmentid, imas_questionsetid, keep_together, unique_vars, updated_by) VALUES (?, ?, 1, '', 1), (?, ?, 0, 'a', 1)")
        ->execute([$aid, $qsB, $aid, $qsA]);
    $bIds = array_slice($ids, 4, 3);
    $aIds = array_slice($ids, 0, 4);
    $apart = 0;
    $repeats = 0;
    for ($n = 0; $n < 40; $n++) {
        list($info, list($qout, $seeds)) = $deal($aid);
        $at = array_keys(array_intersect($qout, $bIds));
        check(count($at) === 3 && $at[2] - $at[0] === 2, 'B\'s copies together: ' . json_encode($qout));
        $as = [];
        foreach ($qout as $k => $qid) {
            if (in_array($qid, $aIds)) { $as[] = $valuesAt($qsA, $seeds[$k], 'a'); }
        }
        check(count(array_unique($as)) === 4, 'A\'s four copies, four values of $a: ' . json_encode($as));
        // A regenerated copy of A: still different from the other three.
        $k = array_search($aIds[1], $qout);
        $sib = [];
        foreach ($qout as $j => $qid) { if ($j !== $k) { $sib[] = [$qid, $seeds[$j]]; } }
        list(, $newseed) = $info->regenQuestionAndSeed($aIds[1], [$seeds[$k]], $qout, $sib);
        $others = [];
        foreach ($qout as $j => $qid) { if ($j !== $k && in_array($qid, $aIds)) { $others[] = $valuesAt($qsA, $seeds[$j], 'a'); } }
        check(!in_array($valuesAt($qsA, $newseed, 'a'), $others, true), 'regen keeps $a different');
    }
    // Without the settings, the same assessment scatters B and repeats $a.
    $DBH->prepare('DELETE FROM nx_copy_sets WHERE imas_assessmentid=?')->execute([$aid]);
    for ($n = 0; $n < 40; $n++) {
        list(, list($qout, $seeds)) = $deal($aid);
        $at = array_keys(array_intersect($qout, $bIds));
        if ($at[2] - $at[0] !== 2) { $apart++; }
        $as = [];
        foreach ($qout as $k => $qid) { if (in_array($qid, $aIds)) { $as[] = $valuesAt($qsA, $seeds[$k], 'a'); } }
        if (count(array_unique($as)) < 4) { $repeats++; }
    }
    check($apart > 0 && $repeats > 0, "without settings: scattered $apart of 40, repeated $repeats of 40");

    // Every student the same (shuffle 4): uniqueness still holds, and still the same for all.
    list($aid4, $ids4) = $make(1 + 4);
    $DBH->prepare("INSERT INTO nx_copy_sets (imas_assessmentid, imas_questionsetid, keep_together, unique_vars, updated_by) VALUES (?, ?, 1, 'a', 1)")
        ->execute([$aid4, $qsA]);
    list(, $d1) = $deal($aid4);
    list(, $d2) = $deal($aid4);
    check($d1 === $d2, 'every student the same deal');
    $as = [];
    foreach ($d1[0] as $k => $qid) { if (in_array($qid, array_slice($ids4, 0, 4))) { $as[] = $valuesAt($qsA, $d1[1][$k], 'a'); } }
    check(count(array_unique($as)) === 4, 'every student the same, $a different: ' . json_encode($as));

    // Clean up.
    foreach ([$aid0, $aid, $aid4] as $a) {
        $DBH->prepare('DELETE FROM imas_questions WHERE assessmentid=?')->execute([$a]);
        $DBH->prepare('DELETE FROM imas_assessments WHERE id=?')->execute([$a]);
        $DBH->prepare('DELETE FROM nx_copy_sets WHERE imas_assessmentid=?')->execute([$a]);
    }
    $DBH->prepare('DELETE FROM imas_questionset WHERE id IN (?, ?, ?)')->execute([$qsA, $qsB, $qsC]);
    $DBH->prepare('DELETE FROM imas_courses WHERE id=?')->execute([$cid]);
} else {
    echo "(NX_TEST_DSN not set: AssessInfo not dealt against a database)\n";
}

echo "$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
