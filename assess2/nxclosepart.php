<?php
/*
 * IMathAS (imathas-nx fork): hand in one part of a test. Fork-only file.
 *
 * An assessment in parts (nx_question_layout, assess2/nxlayout.php) submitted as a whole
 * (by_assessment) opens each part once the part before it is handed in here; a handed-in
 * part's questions can't be opened or changed after. This records the part on the current
 * assessment version (nx_closed) and nothing else: answers already autosaved stay, and are
 * scored with the rest when the assessment is handed in.
 *
 * Method: POST
 * Query string parameters:
 *  aid   Assessment ID
 *  cid   Course ID
 *  uid   Optional. Only allowed for teachers, to act on a student's assessment
 *
 * POST parameters:
 *  part   The index of the part to hand in (0 for the first). It must be the first part not
 *         handed in yet, and not the last part (that is handed in with the assessment).
 *
 * Returns: partial assessInfo object: nx_parts as it now stands, has_active_attempt, and with
 *          a time limit timelimit_expiresin / timelimit_gracein. Or {error, detail}: the
 *          engine's own errors (not_ready, not_avail, timelimit_expired, ...), nx_part_closed
 *          (already handed in), nx_part_locked (an earlier part isn't handed in yet),
 *          nx_part_last (the last part), invalid_params (no parts, not a by-assessment
 *          assessment, no such part).
 */


$no_session_handler = 'json_error';
$init_csrfp_scope = 'question';
require_once "../init.php";
require_once "./common_start.php";
require_once "./AssessInfo.php";
require_once "./AssessRecord.php";
require_once './AssessUtils.php';

// validate inputs
check_for_required('GET', array('aid', 'cid'));
check_for_required('POST', array('part'));
$cid = Sanitize::onlyInt($_GET['cid']);
$aid = Sanitize::onlyInt($_GET['aid']);
if ($isActualTeacher && isset($_GET['uid'])) {
  $uid = Sanitize::onlyInt($_GET['uid']);
} else {
  $uid = $userid;
}
$part = filter_var($_POST['part'], FILTER_VALIDATE_INT);
if ($part === false) {
  echo '{"error": "invalid_params", "detail": "part must be a whole number"}';
  exit;
}

$now = time();

// load settings
$assess_info = new AssessInfo($DBH, $aid, $cid, false);
$assess_info->loadException($uid, $isstudent, $studentinfo['latepasses'] , $latepasshrs, $courseenddate);
if ($isstudent) {
  $assess_info->applyTimelimitMultiplier($studentinfo['timelimitmult']);
}

$preview_all = ($canViewAll && !empty($_POST['preview_all']));

// reject if not available
if ($assess_info->getSetting('available') === 'practice' && !empty($_POST['practice'])) {
  $in_practice = true;
} else if ($assess_info->getSetting('available') === 'yes' && !empty($_POST['practice'])) {
  echo '{"error": "not_practice"}';
  exit;
} else if ($assess_info->getSetting('available') === 'yes' || $canViewAll) {
  $in_practice = false;
  if ($canViewAll) {
    $assess_info->overrideAvailable('yes', $uid!=$userid || $preview_all);
  }
} else {
  echo '{"error": "not_avail"}';
  exit;
}

// load user's assessment record
$assess_record = new AssessRecord($DBH, $assess_info, $in_practice);
$assess_record->loadRecord($uid);

// make sure a record exists
if (!$assess_record->hasRecord() || !$assess_record->hasActiveAttempt()) {
  echo '{"error": "not_ready"}';
  exit;
}

// reject if has current attempt, time limit expired, and is kick out
if (!$in_practice &&
  $assess_record->hasActiveAttempt() &&
  $assess_info->getSetting('timelimit') > 0 &&
  (($assess_info->getSetting('timelimit_type') == 'kick_out' &&
    $now > $assess_record->getTimeLimitExpires() + 10) ||
    ($assess_info->getSetting('timelimit_type') == 'allow_overtime' &&
    $now > $assess_record->getTimeLimitGrace() + 10))
) {
  echo '{"error": "timelimit_expired"}';
  exit;
}

// if there's no active assessment attempt, exit
if (!$assess_record->hasUnsubmittedAttempt()) {
  echo '{"error": "not_ready"}';
  exit;
}

// If in practice, now we overwrite settings (practice is by question: no part is handed in)
if ($in_practice) {
  $assess_info->overridePracticeSettings();
}

// hand in the part; the record saved as the engine saves it (a group's record for the group)
$err = $assess_record->nxClosePart($part);
if ($err !== null) {
  echo json_encode($err);
  exit;
}
$assess_record->saveRecordIfNeeded();

//output JSON object
$out = array(
  'nx_parts' => nx_parts_out($assess_record->nxPartsState($canViewAll)),
  'has_active_attempt' => $assess_record->hasActiveAttempt()
);
if ($out['has_active_attempt'] && $assess_info->getSetting('timelimit') > 0) {
  $out['timelimit_expiresin'] = $assess_record->getTimeLimitExpires() - $now;
  $out['timelimit_gracein'] = max($assess_record->getTimeLimitGrace() - $now, 0);
}
echo json_encode($out, JSON_INVALID_UTF8_IGNORE);
