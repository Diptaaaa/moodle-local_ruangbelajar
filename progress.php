<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * "Progres Saya": the learner's profile card, progress per category, certificates and recent activity.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

use local_ruangbelajar\local\catalog;
use local_ruangbelajar\local\certificate;

require_login(null, false);
if (isguestuser()) {
    redirect(get_login_url());
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/ruangbelajar/progress.php'));
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('progress_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar_progress');
$PAGE->add_body_class('local-ruangbelajar rb-progress-page');

// Progress counts only for the categories the learner is enrolled in.
$rows = [];
$certs = [];
$index = [];
$totaldone = 0;
$quizzespassed = 0;
$earnedcount = 0;
foreach (\local_ruangbelajar\local\memo::without(enrol_get_my_courses('*', 'sortorder ASC')) as $course) {
    $context = context_course::instance($course->id);
    $grouped = catalog::get_materials($course);
    [$done, $total, $percent] = catalog::progress($grouped);
    if (!$total) {
        continue;
    }
    $name = format_string($course->fullname, true, ['context' => $context, 'escape' => false]);
    $totaldone += $done;
    foreach ($grouped['kuis'] ?? [] as $item) {
        $quizzespassed += $item['done'] ? 1 : 0;
    }

    // "Lanjutkan" opens the first material that is not done yet.
    $next = null;
    foreach (catalog::flatten($grouped) as $item) {
        $index[$item['cmid']] = $item + ['coursename' => $name];
        if (!$next && !$item['done'] && $item['tracked']) {
            $next = $item;
        }
    }
    $courseurl = (new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]))->out(false);
    $rows[] = [
        'name' => $name,
        'done' => $done,
        'total' => $total,
        'percent' => $percent,
        'complete' => $done === $total,
        'url' => $next ? $next['playurl'] : $courseurl,
        'courseurl' => $courseurl,
    ];

    [$earned, $done, $total, $issued, $number] = certificate::status($course, $grouped, (int) $USER->id);
    $earnedcount += $earned ? 1 : 0;
    $certs[] = [
        'name' => $name,
        'earned' => $earned,
        'date' => $earned ? userdate($issued, get_string('strftimedate', 'langconfig')) : '',
        'number' => $number,
        'viewurl' => (new moodle_url('/local/ruangbelajar/cert.php', ['id' => $course->id]))->out(false),
        'downloadurl' => (new moodle_url('/local/ruangbelajar/cert.php', ['id' => $course->id, 'download' => 1]))->out(false),
        // All done but an assignment or essay still waits for the trainer's grade.
        'remaining' => $total > 0 && $done >= $total ? get_string('cert_waitgrade', 'local_ruangbelajar')
            // A quiz or assignment already sent but not graded yet is not 'to do' for the employee.
            : get_string(certificate::awaiting_grading((int) $course->id, (int) $USER->id) ? 'cert_remaining_waiting'
                : 'cert_remaining', 'local_ruangbelajar', $total - $done),
        'percent' => $percent,
    ];
}
// Earned certificates first.
usort($certs, fn($a, $b) => $b['earned'] <=> $a['earned']);

// Recent activity: the materials completed most recently.
$timeline = [];
if ($index) {
    [$insql, $params] = $DB->get_in_or_equal(array_keys($index), SQL_PARAMS_NAMED);
    $params['userid'] = $USER->id;
    $params['complete'] = COMPLETION_COMPLETE;
    $params['pass'] = COMPLETION_COMPLETE_PASS;
    // Done or passed only (a failed quiz is "complete with fail" in Moodle, not a finished material).
    $recent = $DB->get_records_sql("SELECT id, coursemoduleid, timemodified
                                      FROM {course_modules_completion}
                                     WHERE userid = :userid AND completionstate IN (:complete, :pass)
                                           AND coursemoduleid $insql
                                  ORDER BY timemodified DESC", $params, 0, 6);
    foreach ($recent as $record) {
        $item = $index[$record->coursemoduleid];
        $timeline[] = [
            'text' => get_string('timeline_done', 'local_ruangbelajar', $item['name']),
            'coursename' => $item['coursename'],
            'icon' => $item['icon'],
            'type' => $item['type'],
            'time' => userdate($record->timemodified, get_string('strftimedatetimeshort', 'langconfig')),
            'url' => $item['playurl'],
        ];
    }
}

profile_load_custom_fields($USER);
$meta = array_filter([
    trim((string) ($USER->profile['posisi'] ?? '')),
    trim((string) ($USER->profile['outlet'] ?? '')),
]);

// Accounts made by the installer (the first admin) have no creation date: use the first login instead,
// and leave the line out when neither is known (it would otherwise read "January 1970").
$joinedtime = (int) ($USER->timecreated ?: $DB->get_field('user', 'firstaccess', ['id' => $USER->id]));

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/progress', [
    'avatar' => $OUTPUT->user_picture($USER, ['size' => 100, 'link' => false, 'class' => 'rb-avatar']),
    'fullname' => fullname($USER),
    'username' => $USER->username,
    'meta' => implode(' · ', array_map('s', $meta)),
    'joined' => $joinedtime > 0 ? get_string('progress_joined', 'local_ruangbelajar',
        userdate($joinedtime, get_string('strftimemonthyear', 'langconfig'))) : '',
    'stats' => [
        ['value' => $totaldone, 'label' => get_string('stat_done', 'local_ruangbelajar'), 'icon' => 'fa-circle-check'],
        ['value' => $quizzespassed, 'label' => get_string('stat_quizzes', 'local_ruangbelajar'), 'icon' => 'fa-trophy'],
        ['value' => $earnedcount, 'label' => get_string('stat_certs', 'local_ruangbelajar'), 'icon' => 'fa-award'],
    ],
    'rows' => $rows,
    'hasrows' => !empty($rows),
    'certs' => $certs,
    'hascerts' => !empty($certs),
    'timeline' => $timeline,
    'hastimeline' => !empty($timeline),
    'logourl' => $OUTPUT->image_url('logo', 'local_ruangbelajar')->out(false),
    'mascoturl' => $OUTPUT->image_url('mascot', 'local_ruangbelajar')->out(false),
    'indexurl' => (new moodle_url('/local/ruangbelajar/index.php'))->out(false),
]);
echo $OUTPUT->footer();
