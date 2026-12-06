<?php
// Kalc question library (fork-only). The Kovalna Kalc graphing calculator in a
// question, written from the question's control code.
//
// ── USAGE ────────────────────────────────────────────────────────────────
//   loadlibrary("kalc")
//   $g = kalc_graph($thisq, ["window"=>[-10,10,-10,10], "input"=>true])
//   $g = kalc_add($g, "$target", ["hidden"=>true])          // an author row
//   $g = kalc_state($g, $stuanswers, $thisq, 1)             // part 1 keeps the graph
//   $g = kalc_bind($g, $thisq, 0)                           // the student's row -> part 0
//   (or, ONE input: "input"=>false and kalc_follow($g, $thisq, 0) — the graph draws the box, live)
//   $gr = kalc_render($g)                                   // put $gr in the question text
//
//   $st = kalc_read($stuanswers, $thisq, 1)                 // what the student drew
//   kalc_rows($st)                 -> the student's expressions, as typed
//   kalc_matches($st, "$target")   -> true when one of them is the target curve
//
// kalc_graph(thisq, options)
//   window  [xmin, xmax, ymin, ymax]   (default [-10,10,-10,10])
//   input   true: the student can type expressions (the Kalc's question mode;
//           an expression in x graphs without "y =") / false: a graph to read
//   height  pixels of graph (default 400)
//   lock    true: no pan or zoom
//   keypoints  false: no key-point dots or click-to-label on the curves (a dense
//           curve, or a question about the points themselves)
//   xstep   the x axis's tick step: "pi", "pi/2", 0.5 … (default automatic)
//   equal   true: equal units on both axes (a circle stays round, a polar curve true to shape);
//           the window is widened in one direction to fit the pane. Default false: the
//           window exactly as given, stretched to the pane.
//   suffix  for a second graph in one question: kalc_graph($thisq, [..., "suffix"=>"b"])
//
// kalc_add(g, expression, options) — an author row, in the Kalc's own syntax
//   ("2(x-1)^2+3", "y=2x+1", "x^2+y^2=9", "(3,4)", "y<x+1", "r=2cos(theta)").
//   hidden  true: drawn but not listed (a target the student matches)
//   show    false: listed but not drawn (the reveal idiom: show it after a correct answer)
//   color   blue red green purple gold black orange pink teal gray, or #rrggbb
//   style   solid dashed dotted
//   latex   true when the expression is LaTeX rather than Kalc syntax
//   point   "open" or "closed" for a point row "(2,3)": a hollow dot (not on the graph)
//           or a filled one, 6 px ("size"=>N for another radius, 2-10). With a domain restriction on a curve, "y=x^2 {-1<=x<2}",
//           that draws a piece with its end dots (continuity, limited domains, piecewise).
//   editable true: the student may hide, retype, delete or drag this row. By
//           default an author row is FIXED — listed and drawn, never changed.
//
// kalc_state(g, $stuanswers, $thisq, part) — the graph remembers itself.
//   A question page keeps only its answers, so the student's rows live in an
//   answer part: make that part a "string" (or "essay") part with weight 0 and
//   put its $answerbox[part] anywhere in the question text — the graph hides
//   it, writes the student's rows into it on every change, and draws them
//   again from it when the question is shown again (after Check, on review,
//   in the gradebook). What is kept is the student's rows and the window; the
//   author's rows always come from the control code, so a reveal still works.
//   The text is compressed (k1:...) to stay under a text box's 8000 characters.
//   Single-part question: no state part is possible — use a multipart.
//
// kalc_bind(g, $thisq, part) — the student's latest row is copied into that
//   answer part as they type (a leading "y =" dropped), so the box is graded
//   as usual. part = -1 on a single-part question.
//
// kalc_follow(g, $thisq, part) — ONE input: the graph draws what the student
//   types in that answer box, live (every edit, the keypad, and a saved answer
//   on review). Use it with "input"=>false, so the answer box is the only
//   place to type: nothing to keep in step, and the box is graded as usual.
//   An expression in x is drawn as y = it; "y = ..." and other equations as
//   written. part = -1 on a single-part question. (kalc_bind is the reverse:
//   the graph's own input copied INTO the box.)
//
// kalc_read($stuanswers, $thisq, part) — the state part, read back:
//   ["rows" => [["expr"=>"y=(x+4)*(x-2)^2", "latex"=>"...", "visible"=>true], ...],
//    "window" => [xmin, xmax, ymin, ymax]]   (empty rows before anything is typed)
// kalc_rows(state)  — the expressions alone.
// kalc_matches(state, target, [xmin, xmax]) — true when some row of the
//   student's, as y = f(x), agrees with the target f(x) at 40 points of
//   [xmin, xmax] (default the window) where both are defined.

global $allowedmacros;
array_push($allowedmacros, 'kalc_graph', 'kalc_add', 'kalc_state', 'kalc_bind', 'kalc_follow', 'kalc_sketch', 'kalc_render',
    'kalc_read', 'kalc_rows', 'kalc_matches', 'kalc_pi', 'kalc_marker', 'kalc_calc', 'kalc_points');

// kalc_pi(x) — x as a multiple of pi, written for display in backticks:
//   kalc_pi(3*pi/2) = "(3pi)/2", kalc_pi(pi) = "pi", kalc_pi(-pi/4) = "-pi/4",
//   kalc_pi(4*pi) = "4pi", kalc_pi(20*pi/37) = "(20pi)/37". The smallest
//   denominator up to 100 that fits to 1e-5, so a value the sketch rounded to 6
//   places still reads as its fraction. Anything else comes back as the number,
//   rounded to 4 places (kalc_pi(2.5) = "2.5"); a blank stays blank.
function kalc_pi($x) {
    if ($x === '' || $x === null || !is_numeric($x)) { return ''; }
    $x = (float) $x;
    $r = $x / M_PI;
    if (abs($r) < 1e-9) { return '0'; }
    $n = 0; $d = 0;
    for ($q = 1; $q <= 100; $q++) {
        if (abs($r * $q - round($r * $q)) < 1e-5 * $q) { $n = (int) round($r * $q); $d = $q; break; }
    }
    if ($d == 0) { return (string) round($x, 4); }
    $sign = $n < 0 ? '-' : '';
    $n = abs($n);
    $top = ($n == 1 ? '' : $n) . 'pi';
    if ($d == 1) { return $sign . $top; }
    return $sign . ($n == 1 ? 'pi/' . $d : '(' . $top . ')/' . $d);
}

// The answer box id of a part: qn<thisq-1> on a single-part question,
// qn<thisq*1000+part> on a multipart one.
function _kalc_qnid($thisq, $part) {
    $thisq = (int) $thisq;
    if ($part === null || $part === '' || (int) $part < 0) { return $thisq - 1; }
    return $thisq * 1000 + (int) $part;
}

function _kalc_bool($v) { return $v === true || $v === 'true' || $v === 1 || $v === '1'; }

function kalc_graph($thisq, $opts = array()) {
    if (!is_array($opts)) { $opts = array(); }
    $w = isset($opts['window']) && is_array($opts['window']) && count($opts['window']) == 4
        ? array_map('floatval', array_values($opts['window'])) : array(-10, 10, -10, 10);
    if ($w[0] >= $w[1] || $w[2] >= $w[3]) { echo 'kalc_graph: window must be [xmin, xmax, ymin, ymax]. '; $w = array(-10, 10, -10, 10); }
    $suffix = isset($opts['suffix']) ? preg_replace('/[^A-Za-z0-9_]/', '', (string) $opts['suffix']) : '';
    return array(
        'kalc' => 1,
        'id' => 'kalc' . (int) $thisq . $suffix,
        'thisq' => (int) $thisq,
        'window' => $w,
        'input' => isset($opts['input']) ? _kalc_bool($opts['input']) : false,
        'height' => isset($opts['height']) ? max(160, min(1200, (int) $opts['height'])) : 400,
        'lock' => isset($opts['lock']) ? _kalc_bool($opts['lock']) : false,
        'xstep' => isset($opts['xstep']) ? (string) $opts['xstep'] : null,
        'keypoints' => isset($opts['keypoints']) ? _kalc_bool($opts['keypoints']) : true,
        'equal' => isset($opts['equal']) ? _kalc_bool($opts['equal']) : false,
        'rows' => array(),
    );
}

function kalc_add($g, $expr, $opts = array()) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_add: pass the graph from kalc_graph. '; return $g; }
    if (!is_array($opts)) { $opts = array(); }
    $expr = trim((string) $expr);
    if ($expr === '') { return $g; }
    $row = array('tag' => 'kq:' . count($g['rows']));
    if (isset($opts['latex']) && _kalc_bool($opts['latex'])) { $row['latex'] = $expr; } else { $row['eq'] = $expr; }
    if (isset($opts['hidden'])) { $row['ghost'] = _kalc_bool($opts['hidden']); }
    // A row the question gives is fixed: listed and drawn, never hidden, retyped,
    // deleted or dragged by the student (it would come back on the next render
    // anyway). "editable"=>true hands it to the student.
    $row['fixed'] = !(isset($opts['editable']) && _kalc_bool($opts['editable']));
    if (isset($opts['show'])) { $row['visible'] = _kalc_bool($opts['show']); }
    if (isset($opts['color'])) {
        $c = strtolower(trim((string) $opts['color']));
        if (preg_match('/^(#[0-9a-f]{6}|blue|red|green|purple|gold|black|orange|pink|teal|gray|grey)$/', $c)) { $row['color'] = $c; }
        else { echo "kalc_add: unknown color \"$c\". "; }
    }
    if (isset($opts['style'])) {
        $s = strtolower(trim((string) $opts['style']));
        if (in_array($s, array('solid', 'dashed', 'dotted'), true)) { $row['style'] = $s; }
    }
    // a point row's dot: "open" (hollow: the point is NOT on the graph) or "closed" (filled)
    if (isset($opts['point'])) {
        $p = strtolower(trim((string) $opts['point']));
        if ($p === 'open') { $row['pointStyle'] = 'open'; }
        elseif ($p !== 'closed') { echo "kalc_add: point is open or closed, not \"$p\". "; }
        // a 6 px dot by default, so an endpoint is not read as one of the small key-point rings
        $row['pointSize'] = isset($opts['size']) ? max(2, min(10, (float) $opts['size'])) : 6;
    }
    $g['rows'][] = $row;
    return $g;
}

function kalc_state($g, $stuanswers, $thisq, $part) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_state: pass the graph from kalc_graph. '; return $g; }
    if ($part === null || (int) $part < 0) { echo 'kalc_state: the state needs its own part of a multipart question. '; return $g; }
    $g['state'] = array('qn' => _kalc_qnid($thisq, $part), 'saved' => (string) _kalc_stuans($stuanswers, $thisq, $part));
    return $g;
}

function kalc_bind($g, $thisq, $part) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_bind: pass the graph from kalc_graph. '; return $g; }
    $g['bind'] = array('qn' => _kalc_qnid($thisq, $part));
    return $g;
}

function kalc_follow($g, $thisq, $part) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_follow: pass the graph from kalc_graph. '; return $g; }
    $g['follow'] = array('qn' => _kalc_qnid($thisq, $part));
    return $g;
}

// kalc_sketch(g, shape, options) — the student builds a curve by placing and
//   dragging points (the Kalc's sketch tool), and its numbers go to answer parts.
//   shape   sine, cosine, line, parabola, abs, exponential, sqrt, circle
//   parts   ["a"=>0, "p"=>1, "c"=>2, "d"=>3] — which part each number goes to.
//           sine / cosine: a (amplitude, signed), b (2pi/period), p (period),
//           c (phase: sine's midline point / cosine's first max or min), d (midline).
//           line: m, b. parabola, abs: a, h, k. circle: h, k, r.
//   eq      a part (usually numfunc) that gets the curve's equation as typed
//   start   where the curve starts — the numbers last kept, so the student finds
//           their work as they left it: ["a"=>$stuA, "p"=>$stuP, "c"=>$stuC, "d"=>$stuD]
//           (sine / cosine), or points: [[x1,y1],[x2,y2]]
//   scales  the x snap steps the student may pick: ["pi/8","pi/4","pi/2","pi","1","0.5"]
//   xsnap   the x step to start on ("pi/8"); ysnap the y step (1, 0.5, …)
//   color   the curve's colour (default blue)
//   pointcolor  the handles' colour (default purple), pointsize their radius in px
//           (default 7), labelsize the coordinate labels' px (default 13)
// The numbers are written as the student drags, rounded to 6 places; grade them
// in the control code as before. A single-part question takes no parts.
function kalc_sketch($g, $shape, $opts = array()) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_sketch: pass the graph from kalc_graph. '; return $g; }
    if (!is_array($opts)) { $opts = array(); }
    $shape = strtolower(trim((string) $shape));
    if (!in_array($shape, array('sine', 'cosine', 'line', 'parabola', 'abs', 'exponential', 'sqrt', 'circle'), true)) {
        echo "kalc_sketch: unknown shape \"$shape\". "; return $g;
    }
    $sk = array('shape' => $shape, 'parts' => array());
    if (isset($opts['parts']) && is_array($opts['parts'])) {
        foreach ($opts['parts'] as $name => $pn) {
            if (preg_match('/^[a-z]$/', (string) $name)) { $sk['parts'][(string) $name] = _kalc_qnid($g['thisq'], $pn); }
        }
    }
    if (isset($opts['eq'])) { $sk['eq'] = _kalc_qnid($g['thisq'], $opts['eq']); }
    if (isset($opts['start']) && is_array($opts['start'])) {
        $st = $opts['start'];
        $num = function ($v) { return is_numeric($v) ? (float) $v : null; };
        if (isset($st[0]) && is_array($st[0])) {
            $pts = array();
            foreach ($st as $p) { if (is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])) { $pts[] = array('x' => (float) $p[0], 'y' => (float) $p[1]); } }
            if (count($pts) >= 2) { $sk['points'] = array_slice($pts, 0, 2); }
        } elseif (($shape === 'sine' || $shape === 'cosine')) {
            $a = $num($st['a'] ?? null); $c = $num($st['c'] ?? null); $d = $num($st['d'] ?? null);
            $p = $num($st['p'] ?? null);
            if ($p === null && $num($st['b'] ?? null)) { $p = 2 * M_PI / $num($st['b']); }
            if ($a !== null && $c !== null && $d !== null && $p !== null && abs($p) > 1e-9) {
                $sk['points'] = $shape === 'cosine'
                    ? array(array('x' => $c, 'y' => $d + $a), array('x' => $c + $p / 2, 'y' => $d - $a))
                    : array(array('x' => $c, 'y' => $d), array('x' => $c + $p / 4, 'y' => $d + $a));
            }
        }
    }
    if (isset($opts['scales']) && is_array($opts['scales'])) { $sk['scales'] = array_values(array_map('strval', $opts['scales'])); }
    if (isset($opts['xsnap'])) { $sk['xSnap'] = (string) $opts['xsnap']; }
    if (isset($opts['ysnap'])) { $sk['ySnap'] = (string) $opts['ysnap']; }
    // A blue curve and larger purple handles: the handles stand apart from the
    // curve they shape. Named colours as kalc_add takes them.
    $named = array('blue' => '#2563eb', 'red' => '#dc2626', 'green' => '#16a34a', 'purple' => '#7c3aed',
        'gold' => '#ca8a04', 'black' => '#111827', 'orange' => '#ea580c', 'pink' => '#db2777',
        'teal' => '#0d9488', 'gray' => '#6b7280', 'grey' => '#6b7280');
    $col = function ($v, $dflt) use ($named) {
        $v = strtolower(trim((string) $v));
        if (isset($named[$v])) { return $named[$v]; }
        return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : $dflt;
    };
    $sk['color'] = $col($opts['color'] ?? '', '#2563eb');
    $sk['pointColor'] = $col($opts['pointcolor'] ?? '', '#7c3aed');
    $sk['pointSize'] = (isset($opts['pointsize']) && is_numeric($opts['pointsize'])) ? max(3, min(14, (float) $opts['pointsize'])) : 7;
    $sk['labelSize'] = (isset($opts['labelsize']) && is_numeric($opts['labelsize'])) ? max(9, min(20, (float) $opts['labelsize'])) : 13;
    $g['sketch'] = $sk;
    return $g;
}

// kalc_marker(g, expression, options) — a point that slides ALONG a curve.
//   The student drags it; the curve is highlighted from `from` to the point,
//   and the point's x goes to an answer part as it moves ("move the point so
//   the red part is one period"). Draw the curve itself with kalc_add.
//   expression  the curve, in the Kalc's syntax: "2cos(3(x+pi/4))+1"
//   from    x where the highlight starts (a fixed dot is drawn there)
//   part    the answer part the point's x goes to
//   start   x the point starts at (the student's kept answer, else your start)
//   snap    the x step it moves in: 0.25, "pi/12", … (counted from `from`)
//   color   the highlight (default red); pointcolor the point (default purple)
//   frompart  the start is a second handle the student moves; its x goes to this
//           part (both ends then step on the snap grid counted from 0)
function kalc_marker($g, $expr, $opts = array()) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_marker: pass the graph from kalc_graph. '; return $g; }
    if (!is_array($opts)) { $opts = array(); }
    $from = isset($opts['from']) && is_numeric($opts['from']) ? (float) $opts['from'] : 0.0;
    $mk = array('expr' => (string) $expr, 'from' => $from);
    $mk['x'] = isset($opts['start']) && is_numeric($opts['start']) ? (float) $opts['start'] : $from;
    if (isset($opts['part'])) { $mk['qn'] = _kalc_qnid($g['thisq'], $opts['part']); }
    if (isset($opts['snap'])) { $mk['snap'] = (string) $opts['snap']; }
    if (isset($opts['color'])) { $mk['color'] = (string) $opts['color']; }
    if (isset($opts['pointcolor'])) { $mk['pointColor'] = (string) $opts['pointcolor']; }
    if (isset($opts['frompart'])) { $mk['fromQn'] = _kalc_qnid($g['thisq'], $opts['frompart']); $mk['fromMoves'] = true; }
    $g['marker'] = $mk;
    return $g;
}

// kalc_points(g, points, options) — points the student drags anywhere on the
//   graph; each point's place goes to its own answer part as "(x,y)", the
//   form an ntuple part reads (JSXG_addPoint's answerbox did the same).
//   points  where they start: [[x1,y1],[x2,y2],...]. Points may start in one
//           stack (the graph shows "x5"); the top one comes off first.
//   kept    $stuanswers: a point whose part holds an answer "(x,y)" starts there,
//           so the student's work is where they left it (after Check, on review)
//   parts   the part each point goes to: [0,1,2,...] (the default). A question
//           that sets $anstypes is multipart even with one box: one point there is
//           part [0]. A single-part question: [-1].
//   snap    the grid step: 1 (default), 0.5, "pi/4", or [xstep, ystep]; 0 = no snap
//   color   every point's colour, or an array, one per point (purple by default)
//   labels  ["A","B",...] drawn beside the points
//   size    the dot's radius in px (default 7); coords  true labels every point
//           with its coordinates (otherwise only the one being dragged)
//   place   "click": no point is on the graph until the student clicks it there
//           (then it drags as well); a click on a point picks it, and once all
//           are down a click moves the picked one. points may then be just how
//           many: 2. A kept answer arrives placed.
//   line    true draws the line through the first two points ("graph a line")
//   fixed   [0,...] the points that are GIVEN (the A of "the line through A"):
//           drawn where they start, never moved, no answer part
// Nothing is written until a point moves: an untouched point is an unanswered
// part, which getstuans reads as null.
function kalc_points($g, $points, $opts = array()) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_points: pass the graph from kalc_graph. '; return $g; }
    if (!is_array($opts)) { $opts = array(); }
    $click = isset($opts['place']) && $opts['place'] === 'click';
    if ($click && is_numeric($points)) { $points = array_fill(0, max(1, min(20, (int) $points)), array(0, 0)); }
    if (!is_array($points)) { echo 'kalc_points: points is [[x,y],...]. '; return $g; }
    $named = array('blue' => '#2563eb', 'red' => '#dc2626', 'green' => '#16a34a', 'purple' => '#7c3aed',
        'gold' => '#ca8a04', 'black' => '#111827', 'orange' => '#ea580c', 'pink' => '#db2777',
        'teal' => '#0d9488', 'gray' => '#6b7280', 'grey' => '#6b7280');
    $col = function ($v) use ($named) {
        $v = strtolower(trim((string) $v));
        if (isset($named[$v])) { return $named[$v]; }
        return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : null;
    };
    $colors = isset($opts['color']) ? $opts['color'] : null;
    $labels = isset($opts['labels']) && is_array($opts['labels']) ? array_values($opts['labels']) : array();
    $parts = isset($opts['parts']) && is_array($opts['parts']) ? array_values($opts['parts']) : null;
    $fixed = isset($opts['fixed']) && is_array($opts['fixed']) ? array_map('intval', $opts['fixed']) : array();
    $own = 0; // the student's points count off the parts, given points take none
    $pts = array();
    foreach (array_values($points) as $i => $p) {
        if (!is_array($p) || count($p) < 2) { echo "kalc_points: point $i is not [x,y]. "; continue; }
        $p = array_values($p);
        if (!is_numeric($p[0]) || !is_numeric($p[1])) { echo "kalc_points: point $i is not numbers. "; continue; }
        $pt = array('x' => (float) $p[0], 'y' => (float) $p[1]);
        $c = is_array($colors) ? ($colors[$i] ?? null) : $colors;
        if ($c !== null && $c !== '') {
            $cc = $col($c);
            if ($cc === null) { echo "kalc_points: unknown color \"$c\". "; } else { $pt['color'] = $cc; }
        }
        if (isset($labels[$i]) && $labels[$i] !== '') { $pt['label'] = (string) $labels[$i]; }
        if (in_array($i, $fixed, true)) { $pt['fixed'] = true; $pts[] = $pt; continue; }
        $pn = $parts !== null ? ($parts[$own] ?? $own) : $own;
        $own++;
        $pt['qn'] = _kalc_qnid($g['thisq'], $pn);
        if (isset($opts['kept'])) {
            $k = trim((string) _kalc_stuans($opts['kept'], $g['thisq'], max(0, (int) $pn)));
            if (preg_match('/^\(\s*(-?[0-9.]+(?:e-?[0-9]+)?)\s*,\s*(-?[0-9.]+(?:e-?[0-9]+)?)\s*\)$/i', $k, $mm)) {
                $pt['x'] = (float) $mm[1]; $pt['y'] = (float) $mm[2];
                if ($click) { $pt['placed'] = true; }
            }
        }
        $pts[] = $pt;
    }
    if (!$pts) { return $g; }
    $snap = isset($opts['snap']) ? $opts['snap'] : 1;
    if (!is_array($snap)) { $snap = array($snap, $snap); }
    $snap = array_values($snap);
    $fp = array('points' => $pts, 'xSnap' => (string) ($snap[0] ?? 1), 'ySnap' => (string) ($snap[1] ?? $snap[0] ?? 1));
    $fp['pointSize'] = (isset($opts['size']) && is_numeric($opts['size'])) ? max(3, min(14, (float) $opts['size'])) : 7;
    if (isset($opts['coords'])) { $fp['coords'] = _kalc_bool($opts['coords']); }
    if ($click) { $fp['place'] = 'click'; }
    if (isset($opts['line']) && _kalc_bool($opts['line'])) { $fp['line'] = true; }
    $g['points'] = $fp;
    return $g;
}

function kalc_render($g) {
    if (!is_array($g) || empty($g['kalc'])) { echo 'kalc_render: pass the graph from kalc_graph. '; return ''; }
    $cfg = array(
        'el' => $g['id'], 'window' => $g['window'], 'input' => $g['input'], 'height' => $g['height'],
        'lock' => $g['lock'], 'rows' => $g['rows'],
    );
    if (!empty($g['xstep'])) { $cfg['xstep'] = $g['xstep']; }
    if (isset($g['keypoints']) && !$g['keypoints']) { $cfg['keypoints'] = false; }
    if (!empty($g['equal'])) { $cfg['equal'] = true; }
    if (isset($g['state'])) { $cfg['state'] = $g['state']; }
    if (isset($g['bind'])) { $cfg['bind'] = $g['bind']; }
    if (isset($g['follow'])) { $cfg['follow'] = $g['follow']; }
    if (isset($g['sketch'])) { $cfg['sketch'] = $g['sketch']; }
    if (isset($g['marker'])) { $cfg['marker'] = $g['marker']; }
    if (isset($g['points'])) { $cfg['points'] = $g['points']; }
    // JSON_HEX_*: nothing in an expression can close the script block.
    $json = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $src = $GLOBALS['staticroot'] . '/assessment/libs/nxkalc.js';
    return '<div id="' . $g['id'] . '" class="nx-kalc" style="width:100%;max-width:820px;"></div>'
        . '<script type="text/javascript" src="' . $src . '"></script>'
        . '<script type="text/javascript">NXKalc.mount(' . $json . ');</script>';
}

// kalc_calc(thisq, options) — the Kalc's calculator beside the question, for
//   the student's working (nothing it holds is graded). Put the result in the
//   question text.  height  pixels (default 300); suffix  for a second one.
function kalc_calc($thisq, $opts = array()) {
    if (!is_array($opts)) { $opts = array(); }
    $h = isset($opts['height']) ? max(160, min(900, (int) $opts['height'])) : 300;
    $id = 'kalccalc' . (int) $thisq . (isset($opts['suffix']) ? preg_replace('/[^A-Za-z0-9_]/', '', (string) $opts['suffix']) : '');
    $src = $GLOBALS['staticroot'] . '/assessment/libs/nxkalc.js';
    return '<div id="' . $id . '" class="nx-kalc-calc" style="width:100%;max-width:420px;height:' . $h . 'px;"></div>'
        . '<script type="text/javascript" src="' . $src . '"></script>'
        . '<script type="text/javascript">NXKalc.ScientificCalculator(document.getElementById("' . $id . '"));</script>';
}

// ── reading the state back ───────────────────────────────────────────────

function _kalc_stuans($stuanswers, $thisq, $part) {
    if (!is_array($stuanswers) || !isset($stuanswers[$thisq])) { return ''; }
    $a = $stuanswers[$thisq];
    if (is_array($a)) { return isset($a[(int) $part]) ? $a[(int) $part] : ''; }
    return (int) $part === 0 ? $a : '';
}

// "k1:" + base64(deflate-raw(json)) or "k0:" + json.
function _kalc_decode($s) {
    $s = trim((string) $s);
    if (strncmp($s, 'k1:', 3) === 0) {
        $bin = base64_decode(substr($s, 3), true);
        $json = $bin === false ? false : @gzinflate($bin);
    } elseif (strncmp($s, 'k0:', 3) === 0) {
        $json = substr($s, 3);
    } else {
        return null;
    }
    if ($json === false) { return null; }
    $d = json_decode($json, true);
    return is_array($d) ? $d : null;
}

function kalc_read($stuanswers, $thisq, $part) {
    $d = _kalc_decode(_kalc_stuans($stuanswers, $thisq, $part));
    $out = array('rows' => array(), 'window' => null);
    if (!$d) { return $out; }
    if (isset($d['rows']) && is_array($d['rows'])) {
        foreach ($d['rows'] as $r) {
            if (!is_array($r) || !isset($r['expr'])) { continue; }
            $out['rows'][] = array(
                'expr' => (string) $r['expr'],
                'latex' => isset($r['latex']) ? (string) $r['latex'] : '',
                'visible' => !isset($r['visible']) || $r['visible'] !== false,
            );
        }
    }
    if (isset($d['window']) && is_array($d['window']) && count($d['window']) == 4) {
        $out['window'] = array_map('floatval', $d['window']);
    }
    return $out;
}

function kalc_rows($state) {
    if (!is_array($state) || !isset($state['rows'])) { return array(); }
    $out = array();
    foreach ($state['rows'] as $r) { $out[] = $r['expr']; }
    return $out;
}

function kalc_matches($state, $target, $range = null) {
    if (!function_exists('makeMathFunction')) { require_once __DIR__ . '/../mathparser.php'; }
    $rows = kalc_rows($state);
    if (!$rows) { return false; }
    $tf = makeMathFunction(_kalc_rhs($target), 'x', array(), '', true);
    if (!$tf) { echo 'kalc_matches: the target did not parse. '; return false; }
    if (is_array($range) && count($range) == 2) { $lo = (float) $range[0]; $hi = (float) $range[1]; }
    elseif (is_array($state['window'] ?? null)) { $lo = $state['window'][0]; $hi = $state['window'][1]; }
    else { $lo = -10; $hi = 10; }
    foreach ($rows as $expr) {
        $fn = @makeMathFunction(_kalc_rhs($expr), 'x', array(), '', true);
        if (!$fn) { continue; }
        $tested = 0; $ok = true;
        for ($i = 0; $i < 40; $i++) {
            $x = $lo + ($hi - $lo) * ($i + 0.37) / 40;
            $a = @$fn(array('x' => $x)); $b = @$tf(array('x' => $x));
            if (!is_numeric($a) || !is_numeric($b) || !is_finite($a) || !is_finite($b)) { continue; }
            $tested++;
            if (abs($a - $b) > 1e-6 * max(1, abs($b))) { $ok = false; break; }
        }
        if ($ok && $tested >= 10) { return true; }
    }
    return false;
}

// "y = f(x)" or "f(x) = ..." -> the right-hand side; anything else as it is.
function _kalc_rhs($expr) {
    $e = trim((string) $expr);
    if (preg_match('/^\s*(y|[a-zA-Z]\s*\(\s*x\s*\))\s*=(.*)$/', $e, $m) && strpos($m[2], '=') === false) { return trim($m[2]); }
    return $e;
}
