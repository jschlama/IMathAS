<?php
/**
 * Trusted hand-off from the imathas-nx app into the assess2 player. (Fork-only file.)
 *
 * The new app owns the LTI launch and the availability window; once a launch is validated and
 * open, it redirects the browser here with a short-lived HMAC token. Because the two services
 * are on different hosts, the identity cannot travel in a cookie — it travels in this token,
 * signed with the secret both share (NX_HANDOFF_SECRET / lib/server/deeplink/handoff.ts).
 *
 * This does what lti/finishlogin.php + lti/resourcelink.php do for a resource launch: find or
 * create the imas user, link it (imas_ltiusers), enrol the student, set the $_SESSION keys
 * assess2 reads, and redirect into the player. It never validates LTI itself — the app did.
 *
 * TWO MODES, and the difference between them is a privilege boundary, not a convenience:
 *
 *   launch  (default) — identity is an LTI subject the PLATFORM vouched for. A user is
 *                       created and linked if new, and an instructor is ENROLLED into
 *                       imas_teachers, because the LMS just said they teach this course.
 *
 *   preview           — identity is an imas user id, from a password sign-in to the nx app.
 *                       NOTHING is created and NOTHING is enrolled. The user must ALREADY
 *                       have rights >= 20 and an existing imas_teachers row for the course,
 *                       or this refuses. Reusing the launch path here would let any teacher
 *                       become teacher of any course by previewing it — the auto-enrol is
 *                       only safe when a platform vouched for the claim.
 */
require_once __DIR__ . '/../init_without_validate.php';

$secret = getenv('NX_HANDOFF_SECRET');
if (empty($secret)) {
    http_response_code(500);
    exit('Hand-off is not configured on this server (NX_HANDOFF_SECRET).');
}

function b64url_decode($s) {
    return base64_decode(strtr($s, '-_', '+/'));
}

$token = $_GET['token'] ?? '';
$dot = strpos($token, '.');
if ($dot === false || $dot === 0) {
    http_response_code(400);
    exit('Bad hand-off token.');
}
$body = substr($token, 0, $dot);
$mac = substr($token, $dot + 1);
$expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $secret, true)), '+/', '-_'), '=');
if (!hash_equals($expected, $mac)) {
    http_response_code(401);
    exit('Hand-off token signature does not verify.');
}
$payload = json_decode(b64url_decode($body), true);
if (!is_array($payload) || ($payload['exp'] ?? 0) < time()) {
    http_response_code(401);
    exit('Hand-off token is expired or malformed.');
}
// One secret signs several kinds of token (hand-off, preview, release, import, ...). A token
// that names another purpose is not a hand-off, whatever else it carries. (A token with no
// purpose at all is an older nx's hand-off, still accepted.)
if (isset($payload['purpose']) && $payload['purpose'] !== 'handoff') {
    http_response_code(401);
    exit('That token is not a hand-off token.');
}
// Once only: the token travels in a URL, so within its lifetime a copy (a log, a shared link,
// browser history) could otherwise open the student's session again. Spent ids are kept in
// imas_ltinonces, as LTI launch nonces are, under a lock so two copies can't both pass.
if (isset($payload['jti'])) {
    $jti = 'nxh:' . substr(preg_replace('/[^A-Za-z0-9-]/', '', (string) $payload['jti']), 0, 64);
    $lock = 'nxh_' . sha1($jti);
    $got = $DBH->query('SELECT GET_LOCK(' . $DBH->quote($lock) . ', 0)')->fetchColumn();
    if ((int) $got !== 1) {
        http_response_code(401);
        exit('That hand-off is already being used.');
    }
    $stm = $DBH->prepare('SELECT 1 FROM imas_ltinonces WHERE nonce=? LIMIT 1');
    $stm->execute([$jti]);
    if ($stm->fetchColumn()) {
        $DBH->query('SELECT RELEASE_LOCK(' . $DBH->quote($lock) . ')');
        http_response_code(401);
        exit('That hand-off link was already used. Open the assignment again from your course.');
    }
    $DBH->prepare('INSERT INTO imas_ltinonces (nonce,time) VALUES (?,?)')->execute([$jti, time()]);
    $DBH->query('SELECT RELEASE_LOCK(' . $DBH->quote($lock) . ')');
}

$mode = ($payload['mode'] ?? 'launch') === 'preview' ? 'preview' : 'launch';
$sub = (string) ($payload['sub'] ?? '');
$platform_id = (int) ($payload['platformId'] ?? 0);
$role = ($payload['role'] ?? 'learner') === 'instructor' ? 'instructor' : 'learner';
$courseid = (int) ($payload['courseId'] ?? 0);
$aid = (int) ($payload['assessmentId'] ?? 0);
$first = (string) ($payload['firstName'] ?? '');
$last = (string) ($payload['lastName'] ?? '');
$email = (string) ($payload['email'] ?? '');
$tzoffset = (float) ($payload['tzoffset'] ?? 0);
$lticourseid = (int) ($payload['ltiCourseId'] ?? 0);
// The student's section label (imathas-nx nx_sections.imas_section), so this gradebook groups
// students by section the way nx does. Absent = leave imas_students.section as it is.
$section = isset($payload['section']) ? mb_substr(trim((string) $payload['section']), 0, 40) : null;
if ($courseid === 0 || $aid === 0) {
    http_response_code(400);
    exit('Hand-off token is missing required fields.');
}
if ($mode === 'launch' && $sub === '') {
    http_response_code(400);
    exit('Hand-off token is missing required fields.');
}

if ($mode === 'preview') {
    // A teacher previewing their own assessment from the nx app. The token names an EXISTING
    // imas user; we verify rather than trust, and we create nothing.
    // The session is always an instructor one here, whatever the token's role said, so
    // $_SESSION['ltirole'] below cannot disagree with the checks this branch just made.
    $role = 'instructor';
    $userid = (int) ($payload['userId'] ?? 0);
    if ($userid <= 0) {
        http_response_code(400);
        exit('Preview hand-off is missing the user id.');
    }
    $stm = $DBH->prepare('SELECT rights FROM imas_users WHERE id=?');
    $stm->execute([$userid]);
    $rights = $stm->fetchColumn();
    if ($rights === false || (int) $rights < 20) {
        http_response_code(403);
        exit('Preview is for instructor accounts only.');
    }
    // Teaching THIS course is the authorisation, and it must already be true. Never insert.
    $stm = $DBH->prepare('SELECT id FROM imas_teachers WHERE userid=? AND courseid=?');
    $stm->execute([$userid, $courseid]);
    if ($stm->fetchColumn() === false) {
        http_response_code(403);
        exit('That account does not teach this course.');
    }
    // The assessment must belong to the course too, or the course check proves nothing.
    $stm = $DBH->prepare('SELECT id FROM imas_assessments WHERE id=? AND courseid=?');
    $stm->execute([$aid, $courseid]);
    if ($stm->fetchColumn() === false) {
        http_response_code(404);
        exit('That assessment is not in this course.');
    }
} else {

// Find or create the imas user, exactly as finishlogin.php does (trace §1).
$org = 'LTI13-' . $platform_id;
$stm = $DBH->prepare('SELECT lti.userid FROM imas_ltiusers lti JOIN imas_users u ON lti.userid=u.id WHERE lti.ltiuserid=? AND lti.org=?');
$stm->execute([$sub, $org]);
$userid = $stm->fetchColumn();
if ($userid === false) {
    require_once __DIR__ . '/../includes/password.php';
    $rights = $role === 'instructor' ? 20 : 10;
    $stm = $DBH->prepare('INSERT INTO imas_users (SID,password,rights,groupid,FirstName,LastName,email) VALUES (?,?,?,0,?,?,?)');
    $stm->execute(['tmp' . uniqid(), password_hash(bin2hex(random_bytes(9)), PASSWORD_DEFAULT), $rights, $first, $last, $email]);
    $userid = (int) $DBH->lastInsertId();
    $DBH->prepare('UPDATE imas_users SET SID=? WHERE id=?')->execute(['lti-' . $userid, $userid]);
    $DBH->prepare('INSERT INTO imas_ltiusers (userid,ltiuserid,org) VALUES (?,?,?)')->execute([$userid, $sub, $org]);
}
$userid = (int) $userid;
// A launch is a visit (finishlogin.php: set_user_lastaccess). The admin's clean-up of old
// students goes by this date.
$DBH->prepare('UPDATE imas_users SET lastaccess=? WHERE id=?')->execute([time(), $userid]);

// Enrol: a learner in imas_students, an instructor in imas_teachers (only if not already).
// Launch mode only — see the two-mode note at the top of this file.
if ($role === 'instructor') {
    $stm = $DBH->prepare('SELECT id FROM imas_teachers WHERE userid=? AND courseid=?');
    $stm->execute([$userid, $courseid]);
    if ($stm->fetchColumn() === false) {
        $DBH->prepare('INSERT INTO imas_teachers (userid,courseid) VALUES (?,?)')->execute([$userid, $courseid]);
    }
} else {
    // Enrol the student and stamp lticourseid so IMathAS's passback can build the sourcedid
    // (AssessUtils::formLTIsourcedId needs imas_students.lticourseid; trace §3.4).
    $stm = $DBH->prepare('SELECT id,lticourseid,section FROM imas_students WHERE userid=? AND courseid=?');
    $stm->execute([$userid, $courseid]);
    $srow = $stm->fetch(PDO::FETCH_ASSOC);
    if ($srow === false) {
        // With the course's default LatePasses, as the stock launch enrols (lti/Database.php,
        // the imas_students insert in its enrolment).
        $DBH->prepare('INSERT INTO imas_students (userid,courseid,section,latepass,lticourseid)
            SELECT ?,?,?,deflatepass,? FROM imas_courses WHERE id=?')
            ->execute([$userid, $courseid, $section ?? '', $lticourseid, $courseid]);
    } else {
        if ($lticourseid > 0 && (int) $srow['lticourseid'] !== $lticourseid) {
            $DBH->prepare('UPDATE imas_students SET lticourseid=? WHERE id=?')->execute([$lticourseid, $srow['id']]);
        }
        // A student who moved section in Canvas moves here on their next launch.
        if ($section !== null && (string) $srow['section'] !== $section) {
            $DBH->prepare('UPDATE imas_students SET section=? WHERE id=?')->execute([$section, $srow['id']]);
        }
    }

    // The student's section dates (imathas-nx), as an LTI-set exception, the same row stock
    // IMathAS writes for an LMS due date (lti/Database.php set_or_update_duedate_exception):
    // enddate is when the student's scored work closes, manualexceptionend is the due date
    // lateness counts from (AssessInfo::setException). nx gives the assessment itself no dates,
    // so this row is how the engine knows each student's own due date.
    //
    // The rule is nx's dueRowPlan (lib/server/latework/rows.ts), kept in step: a row is an
    // extension (a LatePass, make-up access, a teacher's extension) when its end runs past the
    // due date it was WRITTEN against, its own manualexceptionend. An extension keeps its end
    // unless the new due date passes it; any other row takes the section's dates. Measuring
    // against the NEW due date (as this did) kept every plain row when a teacher moved the due
    // date earlier, so a relaunch undid the change. islatepass is never reset here: it counts
    // the passes spent on the row.
    $nxdue = (int) ($payload['dueAt'] ?? 0);
    if ($nxdue > 0) {
        $nxopens = max(0, (int) ($payload['opensAt'] ?? 0));
        $stm = $DBH->prepare("SELECT id,enddate,manualexceptionend FROM imas_exceptions WHERE userid=? AND assessmentid=? AND itemtype='A'");
        $stm->execute([$userid, $aid]);
        $xrow = $stm->fetch(PDO::FETCH_ASSOC);
        if ($xrow === false) {
            $DBH->prepare("INSERT INTO imas_exceptions (userid,assessmentid,itemtype,startdate,enddate,islatepass,is_lti,manualexceptionend) VALUES (?,?,'A',?,?,0,1,?)")
                ->execute([$userid, $aid, $nxopens, $nxdue, $nxdue]);
        } else {
            $xend = (int) $xrow['enddate'];
            $baseline = (int) $xrow['manualexceptionend'] > 0 ? (int) $xrow['manualexceptionend'] : $nxdue;
            if ($xend > $baseline && $xend > $nxdue) {
                $DBH->prepare('UPDATE imas_exceptions SET startdate=?,is_lti=1,manualexceptionend=? WHERE id=?')
                    ->execute([$nxopens, $nxdue, $xrow['id']]);
            } else {
                $DBH->prepare('UPDATE imas_exceptions SET startdate=?,enddate=?,is_lti=1,manualexceptionend=? WHERE id=?')
                    ->execute([$nxopens, $nxdue, $nxdue, $xrow['id']]);
            }
        }
    }
}

}   // end launch mode

$uiver = (int) ($DBH->query('SELECT UIver FROM imas_courses WHERE id=' . $courseid)->fetchColumn() ?: 2);

// Start the native session (DB-backed handler + full-host cookie set in init.php) and set the
// keys resourcelink.php sets for a resource launch (trace §1, assess2/loadassess.php reads them).
session_start();
if (isset($_SESSION['userid']) && $_SESSION['userid'] != $userid) {
    $_SESSION = [];
}
$_SESSION['userid'] = $userid;
$_SESSION['lti_user_id'] = $sub;
$_SESSION['ltiver'] = '1.3';
$_SESSION['ltiitemtype'] = 0;          // 'assess'
$_SESSION['ltiitemid'] = $aid;
$_SESSION['ltiitemver'] = $uiver;
$_SESSION['ltirole'] = $role;
$_SESSION['tzoffset'] = $tzoffset;
$_SESSION['time'] = time();
$_SESSION['started'] = time();
// The student's section grade policy (imathas-nx nx_placement_windows.grade_mode). 'on_submit'
// lets their own submissions release the grade to the LMS (status2 bit 2) while scores and
// answers stay held; see AssessRecord::applyNxGradePolicy. Learner launches only.
if (!isset($_SESSION['nxgrade']) || !is_array($_SESSION['nxgrade'])) {
    $_SESSION['nxgrade'] = [];
}
$nxgrade = $payload['gradeRelease'] ?? null;
if ($mode === 'launch' && $role === 'learner' && in_array($nxgrade, ['on_submit', 'at_due', 'manual'], true)) {
    $_SESSION['nxgrade'][$aid] = $nxgrade;
} else {
    unset($_SESSION['nxgrade'][$aid]);
}
session_write_close();

header(sprintf('Location: %s/assess2/?cid=%d&aid=%d', $GLOBALS['basesiteurl'], $courseid, $aid));
exit;
