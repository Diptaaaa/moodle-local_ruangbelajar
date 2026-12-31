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
 * "Laporan kecurangan ujian": exams in exam mode, and per exam one row per attempt with what the guard recorded.
 * PIC/Trainers see all outlets; SPV and outlet heads see their outlets (Pantau Progres access).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_ruangbelajar\local\board;
use local_ruangbelajar\local\exam;

require_login(null, false);
$access = board::access();
if (!$access) {
    throw new moodle_exception('board_noaccess', 'local_ruangbelajar');
}
$cmid = optional_param('cmid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA) === 'excel';
$istrainer = $access['role'] === 'trainer';

$url = new moodle_url('/local/ruangbelajar/examreport.php', $cmid ? ['cmid' => $cmid] : []);
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('exam_report_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab($istrainer ? 'local_ruangbelajar_trainer' : 'local_ruangbelajar_board');
$PAGE->add_body_class('local-ruangbelajar rb-board-page');

$date = fn(int $t) => $t ? userdate($t, get_string('strftimedatetimeshort', 'core_langconfig')) : '–';
$minutes = fn(int $s) => $s ? get_string('exam_minutes', 'local_ruangbelajar', format_float($s / 60, 1)) : '–';
$exams = array_values(array_filter(exam::quizzes($access['courses']), fn($q) => $q['enabled']));

if ($cmid) {
    $cm = null;
    foreach ($access['courses'] as $course) {
        $modinfo = get_fast_modinfo($course);
        if (isset($modinfo->cms[$cmid]) && $modinfo->cms[$cmid]->modname === 'quiz') {
            $cm = $modinfo->cms[$cmid];
        }
    }
    if (!$cm || !exam::get($cmid)) {
        throw new moodle_exception('exam_notfound', 'local_ruangbelajar');
    }
    $rows = exam::report($cm, $access['outlets']);
    $yes = get_string('yes');
    $no = get_string('no');
    if ($download) {
        $str = fn(string $k) => get_string($k, 'local_ruangbelajar');
        \core\dataformat::download_data(clean_filename(get_string('exam_filename', 'local_ruangbelajar') . '-'
            . $cm->get_formatted_name(['escape' => false]) . '-' . userdate(time(), '%Y%m%d')), 'excel',
            [$str('col_name'), $str('col_nik'), $str('col_branch'), $str('exam_col_attempt'), $str('exam_col_start'),
                $str('exam_col_duration'), $str('col_grade'), $str('exam_col_exits'), $str('exam_col_copies'),
                $str('exam_col_shots'), $str('exam_col_fullscreen'), $str('exam_col_auto'), $str('exam_col_fast')],
            array_map(fn($r) => [$r['name'], $r['nik'], $r['outlet'], $r['attempt'], $date($r['start']),
                $minutes($r['duration']), $r['grade'] === null ? '–' : format_float($r['grade'], 1), $r['exits'],
                $r['copies'], $r['shots'], $r['fullscreen'], $r['auto'] ? $yes : $no, $r['fast'] ? $yes : $no], $rows));
        die;
    }
    $context = [
        'single' => true,
        'title' => $cm->get_formatted_name(['escape' => false]),
        'coursename' => format_string($cm->get_course()->fullname, true, ['escape' => false,
            'context' => context_course::instance($cm->course)]),
        'backurl' => (new moodle_url('/local/ruangbelajar/examreport.php'))->out(false),
        'downloadurl' => (new moodle_url($url, ['download' => 'excel']))->out(false),
        'rows' => array_map(fn($r) => $r + [
            'startlabel' => $date($r['start']),
            'durationlabel' => $minutes($r['duration']),
            'gradelabel' => $r['grade'] === null ? '–' : format_float($r['grade'], 1),
            'inprogress' => $r['state'] === \mod_quiz\quiz_attempt::IN_PROGRESS,
            'reviewurl' => $istrainer ? (new moodle_url('/mod/quiz/review.php', ['attempt' => $r['attemptid']]))->out(false) : '',
        ], $rows),
        'hasrows' => !empty($rows),
        'flaggedcount' => count(array_filter($rows, fn($r) => $r['flagged'])),
        'total' => count($rows),
    ];
} else {
    $cms = [];
    foreach ($access['courses'] as $course) {
        foreach (get_fast_modinfo($course)->get_instances_of('quiz') as $quizcm) {
            $cms[$quizcm->id] = $quizcm;
        }
    }
    $list = [];
    foreach ($exams as $q) {
        $rows = exam::report($cms[$q['cmid']], $access['outlets']);
        $list[] = $q + [
            'url' => (new moodle_url('/local/ruangbelajar/examreport.php', ['cmid' => $q['cmid']]))->out(false),
            'attempts' => count($rows),
            'flaggedrows' => count(array_filter($rows, fn($r) => $r['flagged'])),
        ];
    }
    $context = ['single' => false, 'exams' => $list, 'hasexams' => !empty($list),
        // Nothing to show yet: the trainer gets the way to switch exam mode on.
        'emptyaction' => $istrainer ? ['label' => get_string('empty_exam_action', 'local_ruangbelajar'),
            'url' => (new moodle_url('/local/ruangbelajar/trainer.php', ['tab' => 'exams']))->out(false)] : null,
        'backurl' => (new moodle_url($istrainer ? '/local/ruangbelajar/trainer.php' : '/local/ruangbelajar/progressboard.php'))
            ->out(false),
        'backlabel' => get_string($istrainer ? 'trainer_title' : 'board_title', 'local_ruangbelajar')];
}
$context += [
    'rolelabel' => get_string('board_role_' . $access['role'], 'local_ruangbelajar'),
    'fastpercent' => (int) (exam::FASTSHARE * 100),
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/examreport', $context);
echo $OUTPUT->footer();
