<?php
/**
 * Roster pull for imathas-nx. (Fork-only file.)
 *
 * lti/pullroster.php's "Pull roster" for a teacher working in nx, on the same HMAC trust as
 * lti/nxgrade.php (NX_HANDOFF_SECRET). IMathAS's page reads the Names and Roles address from
 * the teacher's own LTI launch; nx's teachers work outside a launch, so nx keeps the address
 * from the course's launches (they are signed by Canvas) and sends it here. The pull itself
 * is the stock code: LTI_Names_Roles_Provisioning_Service::get_members with this install's
 * tool key, then Imathas_LTI_Database::update_roster, which makes the accounts and enrols the
 * students who aren't here yet, with the course's default LatePasses.
 *
 *   POST token=<base64url(json)>.<base64url(hmac-sha256)>
 *
 *   { "action": "roster", "courseId": N, "teacherId": N,
 *     "contexts": [ { "platformId": N, "contextId": "...", "nrpsUrl": "https://..." }, ... ],
 *     "exp": T }
 *     200 { "contexts": [ { "platformId": N, "contextId": "...", "ok": true, "members": n,
 *                           "added": n, "inRoster": [userid...], "notInRoster": [userid...] }
 *                       | { "platformId": N, "contextId": "...", "ok": false,
 *                           "error": "token"|"roster"|"not_linked"|"no_platform"|"..." }, ... ] }
 *
 * Differences from the stock page, both nx's rules:
 *   - A new student's section is left empty. update_roster would write the Canvas course's
 *     label; nx's sections come from the Canvas section, which Names and Roles doesn't give,
 *     and the hand-off writes it at the student's first launch.
 *   - Nothing is locked here. The lists say who was and wasn't in the roster; nx shows them
 *     to the teacher, who chooses whom to lock (nx's own setLocked), as the stock page asks.
 *
 * "inRoster" and "notInRoster" cover the students of this course linked to that platform
 * before the pull (update_roster's own list), so nx can combine several Canvas courses: a
 * student is missing only if no Canvas course of theirs lists them.
 */

use \IMSGlobal\LTI;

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
$tid = (int) ($payload['teacherId'] ?? 0);
$contexts = $payload['contexts'] ?? null;
if (($payload['action'] ?? '') !== 'roster' || $cid <= 0 || $tid <= 0 || !is_array($contexts) || count($contexts) === 0) {
    nx_fail(400, 'Missing or unknown fields.');
}
$stm = $DBH->prepare('SELECT 1 FROM imas_teachers WHERE userid=? AND courseid=?');
$stm->execute([$tid, $cid]);
if ($stm->fetchColumn() === false) {
    nx_fail(403, 'That teacher does not teach this course.');
}

require_once __DIR__ . '/lib/lti.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/helpers.php';

$db = new Imathas_LTI_Database($DBH);
$scope = 'https://purl.imsglobal.org/spec/lti-nrps/scope/contextmembership.readonly';

$out = [];
$beforeByOrg = [];
foreach ($contexts as $c) {
    $platformId = (int) ($c['platformId'] ?? 0);
    $contextId = (string) ($c['contextId'] ?? '');
    $url = (string) ($c['nrpsUrl'] ?? '');
    $res = ['platformId' => $platformId, 'contextId' => $contextId, 'ok' => false];
    if ($platformId <= 0 || $contextId === '' || !preg_match('~^https?://~i', $url)) {
        $res['error'] = 'bad_request';
        $out[] = $res;
        continue;
    }
    $org = 'LTI13-' . $platformId;
    // The link nx's launches use (lib/server/lti/passback.ts findLtiCourse): the oldest one
    // for this Canvas course, and it must be THIS course's.
    $stm = $DBH->prepare('SELECT id, courseid FROM imas_lti_courses WHERE org=? AND contextid=? ORDER BY id LIMIT 1');
    $stm->execute([$org, $contextId]);
    $link = $stm->fetch(PDO::FETCH_ASSOC);
    if ($link === false || (int) $link['courseid'] !== $cid) {
        $res['error'] = 'not_linked';
        $out[] = $res;
        continue;
    }
    $stm = $DBH->prepare('SELECT issuer, client_id FROM imas_lti_platforms WHERE id=?');
    $stm->execute([$platformId]);
    $prow = $stm->fetch(PDO::FETCH_ASSOC);
    $reg = $prow === false ? null : $db->find_registration_by_issuer($prow['issuer'], $prow['client_id']);
    if ($reg === null) {
        $res['error'] = 'no_platform';
        $out[] = $res;
        continue;
    }
    try {
        // make_service_request echoes curl's error text: keep it out of the JSON.
        ob_start();
        $nrps = new LTI\LTI_Names_Roles_Provisioning_Service(
            new LTI\LTI_Service_Connector($reg, $db),
            ['context_memberships_url' => $url]
        );
        $data = $nrps->get_members();
        ob_end_clean();
        if ($data === false) {
            // Refused the token (usually: the developer key lacks the Names and Roles scope),
            // or refused the roster itself.
            list($cached) = $db->get_token($platformId, md5($scope));
            $res['error'] = (is_string($cached) && substr($cached, 0, 6) === 'failed') ? 'token' : 'roster';
            $out[] = $res;
            continue;
        }
        // nx's rule: no section from the roster (see the top of this file).
        $data['context']['label'] = '';
        $members = [];
        foreach ((array) ($data['members'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            unset($m['context_label']);
            $members[] = $m;
        }
        $data['members'] = $members;

        // Who of this course was linked to this platform before the pull: update_roster's
        // own query, with the user ids nx works in. Read once per platform, before its first
        // Canvas course: a student an earlier Canvas course of this pull enrolled is in that
        // roster, not missing from this one.
        if (!isset($beforeByOrg[$org])) {
            $stm = $DBH->prepare('SELECT istu.id, istu.userid FROM imas_students AS istu
                JOIN imas_ltiusers AS ilu ON ilu.userid=istu.userid AND ilu.org=? WHERE istu.courseid=?');
            $stm->execute([$org, $cid]);
            $beforeByOrg[$org] = [];
            while ($row = $stm->fetch(PDO::FETCH_ASSOC)) {
                $beforeByOrg[$org][(int) $row['id']] = (int) $row['userid'];
            }
        }
        $before = $beforeByOrg[$org];

        $localcourse = LTI\LTI_Localcourse::new(['id' => (int) $link['id'], 'courseid' => $cid]);
        list($added, $notfound) = $db->update_roster($data, $localcourse, $platformId);

        $missing = [];
        foreach ($notfound as $row) {
            if (isset($before[(int) $row['id']])) {
                $missing[$before[(int) $row['id']]] = true;
            }
        }
        $found = [];
        foreach ($before as $uid) {
            if (!isset($missing[$uid])) {
                $found[$uid] = true;
            }
        }
        $learners = 0;
        foreach ($members as $m) {
            if (standardize_role((array) ($m['roles'] ?? [])) === 'Learner') {
                $learners++;
            }
        }
        $res['ok'] = true;
        $res['members'] = $learners;
        $res['added'] = (int) $added;
        $res['inRoster'] = array_keys($found);
        $res['notInRoster'] = array_keys($missing);
    } catch (Throwable $e) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $res['error'] = 'failed: ' . mb_substr($e->getMessage(), 0, 200);
    }
    $out[] = $res;
}

echo json_encode(['contexts' => $out]);
