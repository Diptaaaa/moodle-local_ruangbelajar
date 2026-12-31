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
 * Ruang Belajar home: greeting, progress summary, continue learning and learning categories.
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

require_login(null, false);
if (isguestuser()) {
    redirect(get_login_url());
}

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/ruangbelajar/index.php'));
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('pluginname', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar');
$PAGE->add_body_class('local-ruangbelajar');

$courses = [];
foreach (catalog::get_courses() as $course) {
    $courses[$course->id] = $course;
}
$bycourse = [];
$all = [];
foreach ($courses as $course) {
    $grouped = catalog::get_materials($course);
    $bycourse[$course->id] = $grouped;
    foreach ($grouped as $type => $items) {
        $all[$type] = array_merge($all[$type] ?? [], $items);
    }
}

// Summary row.
[$alldone, $alltotal, $allpercent] = catalog::progress($all);
[$pending, $nearestdue] = catalog::pending_tasks($bycourse);
$duedays = $nearestdue ? max(0, (int) ceil(($nearestdue - time()) / DAYSECS)) : null;

// Continue learning.
$continue = null;
if ($found = catalog::continue_item($courses, $bycourse)) {
    [$ccourse, $citem] = $found;
    [, , $cpercent] = catalog::progress($bycourse[$ccourse->id]);
    $continue = $citem + [
        'coursename' => format_string($ccourse->fullname, true, ['context' => context_course::instance($ccourse->id), 'escape' => false]),
        'typelabel' => get_string('type_' . $citem['type'], 'local_ruangbelajar'),
        'coursepercent' => $cpercent,
    ];
}

// Programs per brand (Umum, Kedai Contoh, Kopi Contoh, Bakmi Contoh, leaders), each folded into a card with the
// classes finished; the program of the class to continue opens.
$programs = [];
foreach (catalog::programs($courses, $bycourse) as $catid => $program) {
    $cards = [];
    foreach ($program['courses'] as $course) {
        [$done, $total, $percent] = catalog::progress($bycourse[$course->id]);
        $cards[] = [
            'name' => format_string($course->fullname, true, ['context' => context_course::instance($course->id),
                'escape' => false]),
            'code' => format_string($course->shortname, true, ['context' => context_course::instance($course->id),
                'escape' => false]),
            'url' => (new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]))->out(false),
            'count' => $total,
            'done' => $done,
            'percent' => $percent,
            'hidden' => empty($course->visible),
        ];
    }
    $programs[] = [
        'name' => $program['name'],
        'desc' => $program['desc'],
        'brand' => $program['brand'],
        'brandname' => $program['brandname'],
        'classesdone' => $program['done'],
        'classestotal' => $program['total'],
        'percent' => $program['percent'],
        'courses' => $cards,
        'open' => !empty($found) && (int) $found[0]->category === $catid,
    ];
}
if ($programs && !array_filter(array_column($programs, 'open'))) {
    $programs[0]['open'] = true;
}

// Greeting: outlet and position come from the custom profile fields "outlet" and "posisi".
profile_load_custom_fields($USER);
$meta = array_filter([
    trim((string) ($USER->profile['outlet'] ?? '')),
    trim((string) ($USER->profile['posisi'] ?? '')),
]);

// New memos for SPV and outlet heads.
$memounread = \local_ruangbelajar\local\memo::unread_count();

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/index', [
    'firstname' => s($USER->firstname),
    'meta' => implode(' · ', array_map('s', $meta)),
    'hasmeta' => !empty($meta),
    'mascoturl' => $OUTPUT->image_url('mascot', 'local_ruangbelajar')->out(false),
    'percent' => $allpercent,
    'ringdash' => round($allpercent * 1.257, 1), // Circumference of r=20 is 125.7.
    'done' => $alldone,
    'total' => $alltotal,
    'pending' => $pending,
    'haspending' => $pending > 0,
    'hasdue' => $duedays !== null,
    'duelabel' => $duedays === null ? '' : ($duedays === 0 ? get_string('duetoday', 'local_ruangbelajar')
        : get_string('duein', 'local_ruangbelajar', $duedays)),
    'continue' => $continue,
    'hascontinue' => !empty($continue),
    'programs' => array_values($programs),
    'hascourses' => !empty($programs),
    'joinurl' => (new moodle_url('/local/ruangbelajar/join.php'))->out(false),
    'memounread' => $memounread,
    'memobanner' => $memounread ? get_string('memo_banner', 'local_ruangbelajar', $memounread) : '',
    'memourl' => (new moodle_url('/local/ruangbelajar/memo.php'))->out(false),
]);
echo $OUTPUT->footer();
