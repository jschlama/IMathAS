<?php
/**
 * Delete a course for good, for imathas-nx. (Fork-only file.)
 *
 * admin/actions.php's "delete" for a course that nx has already deleted (IMathAS's safe delete,
 * available >= 4, which nx writes and an owner can undo), on the same HMAC trust as
 * lti/nxgrade.php (NX_HANDOFF_SECRET). The deleting is the stock includes/delcourse.php
 * deleteCourse(): every engine row of the course, and the files it uploaded (assessment,
 * course and forum files), which nx can't reach.
 *
 *   POST token=<base64url(json)>.<base64url(hmac-sha256)>
 *
 *   { "action": "delcourse", "courseId": N, "userId": N, "exp": T }
 *     200 { "deleted": true }
 *     409 { "error": "..." }   the course isn't deleted (safe-deleted) first
 *
 * Who may: actions.php's rule (the owner, a group admin of the owner's group, a full admin).
 * nx offers it to full admins.
 *
 * nx always deletes a course the safe way first, so this is the hard delete of IMathAS's
 * doSafeCourseDelete mode, which takes the course's teacher audit log with it.
 */

header('Content-Type: application/json');
// A JSON endpoint: a warning printed ahead of the body would make the caller misread it.
ini_set('display_errors', '0');
function nx_fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    nx_fail(405, 'POST only.');
}

require_once __DIR__ . '/../init_without_validate.php';

$secret = getenv('NX_HANDOFF_SECRET');
if (empty($secret)) {
    nx_fail(500, 'Not configured on this server (NX_HANDOFF_SECRET).');
}
$token = (string) ($_POST['token'] ?? '');
$dot = strpos($token, '.');
if ($dot === false || $dot === 0) {
    nx_fail(400, 'Bad token.');
}
$body = substr($token, 0, $dot);
$mac = substr($token, $dot + 1);
$expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $secret, true)), '+/', '-_'), '=');
if (!hash_equals($expected, $mac)) {
    nx_fail(401, 'Signature does not verify.');
}
$payload = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
if (!is_array($payload) || ($payload['exp'] ?? 0) < time()) {
    nx_fail(401, 'Expired or malformed.');
}
$cid = (int) ($payload['courseId'] ?? 0);
$uid = (int) ($payload['userId'] ?? 0);
if (($payload['action'] ?? '') !== 'delcourse' || $cid <= 0 || $uid <= 0) {
    nx_fail(400, 'Missing or unknown fields.');
}

$stm = $DBH->prepare('SELECT ic.available, ic.ownerid, iu.groupid FROM imas_courses AS ic
    JOIN imas_users AS iu ON ic.ownerid=iu.id WHERE ic.id=?');
$stm->execute([$cid]);
$course = $stm->fetch(PDO::FETCH_ASSOC);
if ($course === false) {
    nx_fail(404, 'No such course.');
}
$stm = $DBH->prepare('SELECT rights, groupid FROM imas_users WHERE id=?');
$stm->execute([$uid]);
$me = $stm->fetch(PDO::FETCH_ASSOC);
$rights = $me === false ? 0 : (int) $me['rights'];
// actions.php "delete": own course, group admin of the owner's group, or full admin.
$ok = $rights >= 40 && (
    (int) $course['ownerid'] === $uid
    || ($rights === 75 && (int) $course['groupid'] === (int) $me['groupid'])
    || $rights === 100
);
if (!$ok) {
    nx_fail(403, 'That account may not delete this course.');
}
if ((int) $course['available'] < 4) {
    nx_fail(409, 'Delete the course first; only a deleted course can be deleted for good.');
}

require_once __DIR__ . '/../includes/delcourse.php';
$userid = $uid; // as the page's session would have it
$CFG['GEN']['doSafeCourseDelete'] = true;
try {
    deleteCourse($cid);
} catch (Throwable $e) {
    if ($DBH->inTransaction()) {
        $DBH->rollBack();
    }
    nx_fail(500, 'The course could not be deleted: ' . mb_substr($e->getMessage(), 0, 200));
}
echo json_encode(['deleted' => true]);
