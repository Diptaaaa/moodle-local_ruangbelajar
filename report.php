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
 * "Laporan Pelatihan": results of a period per branch, per learner, per assessment, and issued certificates.
 * Every table can be downloaded as Excel or PDF.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_ruangbelajar\local\certificate;
use local_ruangbelajar\local\report;

require_login(null, false);
$allcourses = report::courses();
if (!$allcourses) {
    require_capability('local/ruangbelajar:viewreports', context_system::instance());
}

$tab = optional_param('tab', 'branches', PARAM_ALPHA);
$preset = optional_param('preset', 'thismonth', PARAM_ALPHA);
$fromstr = optional_param('from', '', PARAM_RAW_TRIMMED);
$tostr = optional_param('to', '', PARAM_RAW_TRIMMED);
$categoryid = optional_param('program', 0, PARAM_INT);
$courseid = optional_param('course', 0, PARAM_INT);
$branch = optional_param('branch', '', PARAM_TEXT);
$position = optional_param('position', '', PARAM_TEXT);
$download = optional_param('download', '', PARAM_ALPHA);

$tabs = ['branches', 'learners', 'assessments', 'certificates'];
if (!in_array($tab, $tabs)) {
    $tab = 'branches';
}
$presets = ['thismonth', 'lastmonth', 'thisquarter', 'thissemester', 'thisyear', 'lastyear', 'all', 'custom'];
if (!in_array($preset, $presets)) {
    $preset = 'thismonth';
}
$parse = function(string $s): int {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return 0;
    }
    $dt = new DateTime("{$m[1]}-{$m[2]}-{$m[3]} 00:00:00", core_date::get_user_timezone_object());
    return $dt->getTimestamp();
};
if ($preset === 'custom' && !$parse($fromstr)) {
    $preset = 'thismonth';
}
[$from, $to] = report::period($preset, $parse($fromstr), $parse($tostr));

$params = ['tab' => $tab, 'preset' => $preset, 'program' => $categoryid, 'course' => $courseid, 'branch' => $branch,
    'position' => $position];
if ($preset === 'custom') {
    $params += ['from' => $fromstr, 'to' => $tostr];
}
$url = new moodle_url('/local/ruangbelajar/report.php', $params);
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('report_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar_trainer');
$PAGE->add_body_class('local-ruangbelajar rb-report-page');

// Programs and courses to choose from.
$programs = [];
foreach ($allcourses as $c) {
    if (!isset($programs[$c->category])) {
        $cat = core_course_category::get($c->category, IGNORE_MISSING, true);
        $programs[$c->category] = $cat ? $cat->get_formatted_name(['escape' => false]) : '';
    }
}
$courses = array_filter($allcourses, fn($c) => (!$categoryid || $c->category == $categoryid) && (!$courseid || $c->id == $courseid));
$courseids = array_keys($courses);
$coursename = fn(int $id) => format_string($allcourses[$id]->fullname, true, ['context' => context_course::instance($id), 'escape' => false]);

// Data.
// SPV and outlet heads with Pantau Progres access count as learners only in their own program.
$learners = report::learners($courseids, false);
$branchnames = array_values(array_unique(array_filter(array_map(fn($l) => $l->branch, $learners))));
sort($branchnames, SORT_NATURAL | SORT_FLAG_CASE);
$positionnames = array_values(array_unique(array_filter(array_map(fn($l) => $l->position, $learners))));
sort($positionnames, SORT_NATURAL | SORT_FLAG_CASE);
if ($branch !== '') {
    $learners = array_values(array_filter($learners, fn($l) => $l->branch === $branch));
}
if ($position !== '') {
    $learners = array_values(array_filter($learners, fn($l) => $l->position === $position));
}
$inscope = [];
foreach ($learners as $l) {
    $inscope[$l->userid . '-' . $l->courseid] = $l;
}
$assessments = array_values(array_filter(report::assessments($courseids, $from, $to),
    fn($a) => isset($inscope[$a->userid . '-' . $a->courseid])));
$certs = array_values(array_filter(report::certificates($courseids, $from, $to),
    fn($c) => isset($inscope[$c->userid . '-' . $c->courseid])));
[$totals, $donecount] = report::progress($courseids, $to);

$fmtgrade = fn(?float $g) => $g === null ? '–' : format_float($g, 1);
$statuslabel = fn(string $s) => get_string('status_' . $s, 'local_ruangbelajar');
$avg = fn(array $values) => $values ? array_sum($values) / count($values) : null;

// Per learner (across the chosen courses) and per branch.
$people = [];
foreach ($learners as $l) {
    $p = $people[$l->userid] ?? (object) ['userid' => $l->userid, 'name' => fullname($l), 'username' => $l->username,
        'branch' => $l->branch, 'position' => $l->position, 'courses' => 0, 'done' => 0, 'total' => 0,
        'grades' => [], 'pass' => 0, 'fail' => 0, 'pending' => 0, 'certs' => 0, 'assessments' => 0];
    $p->courses++;
    $p->done += $donecount[$l->userid . '-' . $l->courseid] ?? 0;
    $p->total += $totals[$l->courseid] ?? 0;
    $people[$l->userid] = $p;
}
foreach ($assessments as $a) {
    $p = $people[$a->userid];
    $p->assessments++;
    if ($a->grade !== null) {
        $p->grades[] = $a->grade;
    }
    if ($a->status === report::PASS || $a->status === report::DONE) {
        $p->pass++;
    } else if ($a->status === report::FAIL) {
        $p->fail++;
    } else {
        $p->pending++;
    }
}
foreach ($certs as $c) {
    $people[$c->userid]->certs++;
}
uasort($people, fn($a, $b) => [$a->branch, $a->name] <=> [$b->branch, $b->name]);

$branchrows = [];
foreach ($people as $p) {
    $key = $p->branch !== '' ? $p->branch : get_string('report_nobranch', 'local_ruangbelajar');
    $b = $branchrows[$key] ?? (object) ['branch' => $key, 'learners' => 0, 'percents' => [], 'grades' => [], 'assessments' => 0,
        'pass' => 0, 'fail' => 0, 'pending' => 0, 'certs' => 0];
    $b->learners++;
    $b->percents[] = $p->total ? $p->done * 100 / $p->total : 0;
    $b->grades = array_merge($b->grades, $p->grades);
    foreach (['assessments', 'pass', 'fail', 'pending', 'certs'] as $f) {
        $b->$f += $p->$f;
    }
    $branchrows[$key] = $b;
}
ksort($branchrows, SORT_NATURAL | SORT_FLAG_CASE);

// Tables: [headers, rows (plain values for download), rows for the page (may contain links)].
$tables = [];
$tables['branches'] = [
    array_map(fn($s) => get_string($s, 'local_ruangbelajar'), ['col_branch', 'col_learners', 'col_progress', 'col_assessments',
        'col_avggrade', 'col_pass', 'col_fail', 'col_pending', 'col_certs']),
    array_map(fn($b) => [$b->branch, $b->learners, round($avg($b->percents) ?? 0) . '%', $b->assessments,
        $fmtgrade($avg($b->grades)), $b->pass, $b->fail, $b->pending, $b->certs], array_values($branchrows)),
];
$tables['learners'] = [
    array_map(fn($s) => get_string($s, 'local_ruangbelajar'), ['col_name', 'col_username', 'col_branch', 'col_position',
        'col_courses', 'col_progress', 'col_assessments', 'col_avggrade', 'col_pass', 'col_fail', 'col_pending', 'col_certs']),
    array_map(fn($p) => [$p->name, $p->username, $p->branch, $p->position, $p->courses,
        ($p->total ? round($p->done * 100 / $p->total) : 0) . '%', $p->assessments, $fmtgrade($avg($p->grades)), $p->pass,
        $p->fail, $p->pending, $p->certs], array_values($people)),
];
$tables['assessments'] = [
    array_map(fn($s) => get_string($s, 'local_ruangbelajar'), ['col_date', 'col_name', 'col_branch', 'col_position',
        'col_course', 'col_assessment', 'col_kind', 'col_attempts', 'col_grade', 'col_passgrade', 'col_status']),
    array_map(function($a) use ($inscope, $coursename, $fmtgrade, $statuslabel) {
        $l = $inscope[$a->userid . '-' . $a->courseid];
        return [userdate($a->time, get_string('strftimedatetimeshort', 'langconfig')), fullname($l), $l->branch, $l->position,
            $coursename($a->courseid), $a->name, get_string('type_' . $a->kind, 'local_ruangbelajar'), $a->attempts,
            $fmtgrade($a->grade), $a->passpercent === null ? '–' : format_float($a->passpercent, 0),
            $statuslabel($a->status)];
    }, $assessments),
];
$tables['certificates'] = [
    array_map(fn($s) => get_string($s, 'local_ruangbelajar'), ['col_issued', 'col_number', 'col_name', 'col_branch',
        'col_position', 'col_course', 'col_finalgrade']),
    array_map(fn($c) => [userdate($c->timeissued, get_string('strftimedate', 'langconfig')), $c->code, fullname($c),
        (string) $c->branch, $inscope[$c->userid . '-' . $c->courseid]->position, $coursename($c->courseid),
        $c->grade === null ? '–' : format_float($c->grade, 0) . ' (' . certificate::predicate((float) $c->grade) . ')'],
        $certs),
];

$periodlabel = $preset === 'all' ? get_string('preset_all', 'local_ruangbelajar')
    : userdate($from, get_string('strftimedate', 'langconfig')) . ' – ' . userdate($to, get_string('strftimedate', 'langconfig'));

if ($download === 'excel' || $download === 'pdf' || $download === 'csv') {
    [$headers, $rows] = $tables[$tab];
    $filename = clean_filename(get_string('report_filename', 'local_ruangbelajar') . '-'
        . get_string('tab_' . $tab, 'local_ruangbelajar')
        . ($branch !== '' ? '-' . $branch : '') . ($position !== '' ? '-' . $position : '')
        . '-' . ($preset === 'all' ? get_string('preset_all', 'local_ruangbelajar')
            : userdate($from, '%Y%m%d') . '-' . userdate($to, '%Y%m%d')));
    \core\dataformat::download_data($filename, $download, $headers, $rows);
    die;
}

// Page.
$selected = fn(string $a, string $b) => $a === $b;
$presetoptions = array_map(fn($p) => ['value' => $p, 'label' => get_string('preset_' . $p, 'local_ruangbelajar'),
    'selected' => $p === $preset], $presets);
$programoptions = [];
foreach ($programs as $id => $name) {
    $programoptions[] = ['value' => $id, 'label' => $name, 'selected' => $id == $categoryid];
}
$courseoptions = [];
foreach ($allcourses as $c) {
    if (!$categoryid || $c->category == $categoryid) {
        $courseoptions[] = ['value' => $c->id, 'label' => $coursename($c->id), 'selected' => $c->id == $courseid];
    }
}
$branchoptions = array_map(fn($b) => ['value' => $b, 'label' => $b, 'selected' => $b === $branch], $branchnames);
if ($branch !== '' && !in_array($branch, $branchnames)) {
    $branchoptions[] = ['value' => $branch, 'label' => $branch, 'selected' => true];
}
$positionoptions = array_map(fn($p) => ['value' => $p, 'label' => $p, 'selected' => $p === $position], $positionnames);
if ($position !== '' && !in_array($position, $positionnames)) {
    $positionoptions[] = ['value' => $position, 'label' => $position, 'selected' => true];
}

[$headers, $rows] = $tables[$tab];
$pagerows = [];
foreach ($rows as $i => $row) {
    $cells = array_map(fn($v) => ['value' => (string) $v], $row);
    if ($tab === 'assessments') {
        $a = $assessments[$i];
        $cells[10] = ['value' => $row[10], 'status' => $a->status, 'url' => $a->status === report::PENDING && $a->cmid
            ? ($a->module === 'quiz' ? new moodle_url('/mod/quiz/report.php', ['id' => $a->cmid, 'mode' => 'grading'])
                : new moodle_url('/mod/assign/view.php', ['id' => $a->cmid, 'action' => 'grading']))->out(false) : ''];
        $cells[8]['strong'] = true;
    }
    if ($tab === 'certificates') {
        $cells[1] = ['value' => $row[1], 'url' => certificate::verify_url($row[1])->out(false)];
    }
    $pagerows[] = ['cells' => $cells];
}

$allgrades = array_values(array_filter(array_map(fn($a) => $a->grade, $assessments), fn($g) => $g !== null));
$counts = array_count_values(array_map(fn($a) => $a->status, $assessments));
$percents = array_map(fn($p) => $p->total ? $p->done * 100 / $p->total : 0, $people);

$tabitems = [];
foreach ($tabs as $t) {
    $tabitems[] = ['label' => get_string('tab_' . $t, 'local_ruangbelajar'), 'url' => (new moodle_url($url, ['tab' => $t]))->out(false),
        'active' => $t === $tab];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/report', [
    'action' => (new moodle_url('/local/ruangbelajar/report.php'))->out(false),
    'tab' => $tab,
    'reseturl' => (new moodle_url('/local/ruangbelajar/report.php', ['tab' => $tab]))->out(false),
    // How many filters differ from the default, shown on the Filter button that folds the filters on phones.
    'filtercount' => (int) ($preset !== 'thismonth') + (int) (bool) $categoryid + (int) (bool) $courseid
        + (int) ($branch !== '') + (int) ($position !== ''),
    'presets' => $presetoptions,
    'iscustom' => $preset === 'custom',
    'from' => $preset === 'custom' ? $fromstr : userdate($from, '%Y-%m-%d', 99, false),
    'to' => $preset === 'custom' ? ($tostr ?: $fromstr) : userdate($to, '%Y-%m-%d', 99, false),
    'programs' => $programoptions,
    'courses' => $courseoptions,
    'branches' => $branchoptions,
    'positions' => $positionoptions,
    'periodlabel' => $periodlabel,
    'scope' => $courseid ? $coursename($courseid) : ($categoryid ? ($programs[$categoryid] ?? '')
        : get_string('report_allprograms', 'local_ruangbelajar')),
    'branchlabel' => ($branch !== '' ? $branch : get_string('report_allbranches', 'local_ruangbelajar'))
        . ' · ' . ($position !== '' ? $position : get_string('board_allpositions', 'local_ruangbelajar')),
    'stats' => [
        ['value' => count($people), 'label' => get_string('col_learners', 'local_ruangbelajar'), 'icon' => 'fa-users'],
        ['value' => round($avg($percents) ?? 0) . '%', 'label' => get_string('col_progress', 'local_ruangbelajar'),
            'icon' => 'fa-chart-line'],
        ['value' => $fmtgrade($avg($allgrades)), 'label' => get_string('col_avggrade', 'local_ruangbelajar'),
            'icon' => 'fa-star'],
        ['value' => ($counts[report::PASS] ?? 0) + ($counts[report::DONE] ?? 0) . ' / ' . ($counts[report::FAIL] ?? 0),
            'label' => get_string('stat_passfail', 'local_ruangbelajar'), 'icon' => 'fa-circle-check'],
        ['value' => $counts[report::PENDING] ?? 0, 'label' => get_string('col_pending', 'local_ruangbelajar'),
            'icon' => 'fa-hourglass-half'],
        ['value' => count($certs), 'label' => get_string('col_certs', 'local_ruangbelajar'), 'icon' => 'fa-award'],
    ],
    'tabs' => $tabitems,
    'tabhelp' => get_string('tabhelp_' . $tab, 'local_ruangbelajar'),
    'headers' => array_map(fn($h) => ['label' => $h], $headers),
    'rows' => $pagerows,
    'hasrows' => !empty($pagerows),
    'excelurl' => (new moodle_url($url, ['download' => 'excel']))->out(false),
    'pdfurl' => (new moodle_url($url, ['download' => 'pdf']))->out(false),
    'trainerurl' => (new moodle_url('/local/ruangbelajar/trainer.php'))->out(false),
    // Laporan vs Pantau Progres: a pointer to the board for those who may open it.
    'crosslink' => \local_ruangbelajar\local\board::access() ? get_string('report_crosslink', 'local_ruangbelajar',
        (new moodle_url('/local/ruangbelajar/progressboard.php'))->out(false)) : '',
]);
echo $OUTPUT->footer();
