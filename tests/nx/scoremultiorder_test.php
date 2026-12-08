<?php
/**
 * Tests for scoremultiorder (assessment/macros/conditional.php) with typed values (fork fix). Run from
 * the repo root:
 *
 *   php tests/nx/scoremultiorder_test.php
 *
 * calculated and calcntuple evaluate the KEY's values; the student's typed values (5/4, sqrt(2)) are
 * evaluated too, so an answer in a different box is matched by its value, not only a plain decimal.
 */
error_reporting(E_ALL);
$GLOBALS['allowedmacros'] = [];
require_once __DIR__ . '/../../assessment/mathparser.php';
require_once __DIR__ . '/../../assessment/macros/array.php';
require_once __DIR__ . '/../../assessment/macros/conditional.php';

$failed = 0;
$passed = 0;
function check($ok, $what) {
    global $failed, $passed;
    if ($ok) { $passed++; return; }
    $failed++;
    echo "FAIL: $what\n";
}

// calcntuple: the key's points and DNE in three boxes, any order
$key = ['(5/4,0)', '(-3,0)', 'DNE'];
$r = scoremultiorder(['DNE', '(5/4,0)', '(-3,0)'], $key, '0;1;2', 'calcntuple');
check($r == ['DNE', '(5/4,0)', '(-3,0)'], 'calcntuple: a typed fraction is matched in another box: ' . json_encode($r));
$r = scoremultiorder(['(-3,0)', '(1.25,0)', 'DNE'], $key, '0;1;2', 'calcntuple');
check($r == ['(-3,0)', '(5/4,0)', 'DNE'], 'calcntuple: a decimal still matches: ' . json_encode($r));
$r = scoremultiorder(['(sqrt(4),0)', '(-3,0)', 'DNE'], ['(-3,0)', '(2,0)', 'DNE'], '0;1;2', 'calcntuple');
check($r == ['(2,0)', '(-3,0)', 'DNE'], 'calcntuple: sqrt is evaluated: ' . json_encode($r));
$r = scoremultiorder(['(5/3,0)', '(-3,0)', 'DNE'], ['(-3,0)', '(5/4,0)', 'DNE'], '0;1;2', 'calcntuple');
check($r[0] !== '(5/3,0)' && $r[1] === '(-3,0)', 'calcntuple: a wrong point still matches nothing: ' . json_encode($r));
$r = scoremultiorder(['(a/,0)', '(-3,0)', 'DNE'], ['(-3,0)', '(5/4,0)', 'DNE'], '0;1;2', 'calcntuple');
check($r[1] === '(-3,0)', 'calcntuple: junk does not throw and matches nothing: ' . json_encode($r));

// calculated: typed 1/2 and sqrt(2) in the other order
$key = ['sqrt(2)', '1/2'];
$r = scoremultiorder(['1/2', 'sqrt(2)'], $key, '0;1', 'calculated');
check($r == ['1/2', 'sqrt(2)'], 'calculated: typed values are matched by value: ' . json_encode($r));
$r = scoremultiorder(['0.5', '1.41421'], $key, '0;1', 'calculated');
check($r == ['1/2', 'sqrt(2)'], 'calculated: decimals still match: ' . json_encode($r));
$r = scoremultiorder([null, '1/2'], $key, '0;1', 'calculated');
check($r == ['sqrt(2)', '1/2'], 'calculated: a blank box leaves the key alone: ' . json_encode($r));

// unchanged types
$r = scoremultiorder(['b', 'a'], ['a', 'b'], '0;1', 'string');
check($r == ['b', 'a'], 'string: unchanged: ' . json_encode($r));
$r = scoremultiorder(null, ['a', 'b'], '0;1', 'calculated');
check($r == ['a', 'b'], 'no student answers: the key is returned');

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
