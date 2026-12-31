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
 * "Kelola Materi": list, add, edit, show/hide, reorder and delete the materials of one category (course).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\local\catalog;
use local_ruangbelajar\local\materials;

$courseid = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$cmid = optional_param('cmid', 0, PARAM_INT);

$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($course->id);
require_capability('moodle/course:manageactivities', $context);

$url = new moodle_url('/local/ruangbelajar/manage.php', ['id' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('manage_title', 'local_ruangbelajar') . ' | ' .
    format_string($course->fullname, true, ['context' => $context]));
$PAGE->set_secondary_navigation(false);
$PAGE->set_show_course_index(false);
$PAGE->set_primary_active_tab('local_ruangbelajar');
$PAGE->add_body_class('local-ruangbelajar rb-manage-page');

// Employees from a branch of another brand (they joined before the class brand was set right): take them out.
if (optional_param('removewrong', 0, PARAM_BOOL) && confirm_sesskey()) {
    require_capability('moodle/course:enrolconfig', $context);
    $removed = \local_ruangbelajar\local\brands::remove_wrong_members($course);
    redirect($url, get_string('brand_wrong_removed', 'local_ruangbelajar', $removed), null,
        \core\output\notification::NOTIFY_SUCCESS);
}

// Actions.
if ($action && $cmid) {
    $modinfo = get_fast_modinfo($course);
    $cm = $modinfo->get_cm($cmid);
    $name = $cm->get_formatted_name();

    if ($action === 'delete') {
        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            // The Hapus button sends once (a second click would ask to delete what is already gone).
            $PAGE->requires->js_call_amd('local_ruangbelajar/quick', 'once', ['#notice form']);
            echo $OUTPUT->header();
            // Say how many employees lose their "done" history, and point to hiding instead.
            $donecount = $DB->count_records_select('course_modules_completion', 'coursemoduleid = ? AND completionstate > 0',
                [$cmid]);
            echo $OUTPUT->confirm(get_string($donecount ? 'delete_confirm_done' : 'delete_confirm', 'local_ruangbelajar',
                    $donecount ? ['name' => $name, 'count' => $donecount] : $name),
                new moodle_url($url, ['action' => 'delete', 'cmid' => $cmid, 'confirm' => 1, 'sesskey' => sesskey()]),
                $url);
            echo $OUTPUT->footer();
            die;
        }
        require_sesskey();
        course_delete_module($cm->id);
        redirect($url, get_string('deleted', 'local_ruangbelajar', $name), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    require_sesskey();
    if ($action === 'hide' || $action === 'show') {
        require_capability('moodle/course:activityvisibility', context_module::instance($cm->id));
        materials::set_visible($cm, $action === 'show');
        redirect($url, get_string($action === 'show' ? 'shown' : 'hidden_done', 'local_ruangbelajar', $name), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }

    if ($action === 'up' || $action === 'down') {
        // Swap with the previous / next material in the same section.
        materials::move($cm, $action);
        redirect(new moodle_url($url, ['order' => 1]));
    }
}

// Materials in course order, hidden ones included.
$modinfo = get_fast_modinfo($course);
$rows = [];
$cmids = [];
foreach ($modinfo->get_section_info_all() as $section) {
    $insection = [];
    foreach ($modinfo->sections[$section->section] ?? [] as $id) {
        $cm = $modinfo->get_cm($id);
        if ($cm->deletioninprogress || ($type = materials::type_of($cm)) === null) {
            continue;
        }
        $insection[] = [$cm, $type];
    }
    foreach ($insection as $i => [$cm, $type]) {
        $cmids[] = (int) $cm->id;
        $actionurl = fn(string $a) => (new moodle_url($url, ['action' => $a, 'cmid' => $cm->id, 'sesskey' => sesskey()]))
            ->out(false);
        $extra = [];
        if ($cm->modname === 'quiz') {
            $extra[] = ['label' => get_string('manage_questions', 'local_ruangbelajar'), 'icon' => 'fa-list-check',
                'url' => (new moodle_url('/mod/quiz/edit.php', ['cmid' => $cm->id]))->out(false)];
        } else if ($cm->modname === 'assign') {
            $extra[] = ['label' => get_string('manage_submissions', 'local_ruangbelajar'), 'icon' => 'fa-inbox',
                'url' => (new moodle_url('/mod/assign/view.php', ['id' => $cm->id, 'action' => 'grading']))->out(false)];
        }
        $rows[] = [
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(['escape' => false]),
            'section' => get_section_name($course, $section),
            'type' => $type,
            'typelabel' => get_string('type_' . $type, 'local_ruangbelajar'),
            'icon' => catalog::TYPES[$type],
            'visible' => (bool) $cm->visible,
            'tracked' => $cm->completion != COMPLETION_TRACKING_NONE,
            'viewurl' => $cm->url ? $cm->url->out(false) : '',
            'editurl' => (new moodle_url('/local/ruangbelajar/edit.php', ['id' => $course->id, 'cmid' => $cm->id]))->out(false),
            'toggleurl' => $actionurl($cm->visible ? 'hide' : 'show'),
            'upurl' => $actionurl('up'),
            'downurl' => $actionurl('down'),
            'canup' => $i > 0,
            'candown' => $i < count($insection) - 1,
            'sectionnum' => (int) $section->section,
            'deleteurl' => (new moodle_url($url, ['action' => 'delete', 'cmid' => $cm->id]))->out(false),
            'extra' => $extra,
            'hasextra' => !empty($extra),
        ];
    }
}

[$counts, $learners] = materials::completion_counts($context, $cmids);
$secrets = \local_ruangbelajar\local\watermark::secret_ids($cmids);
// Quizzes in exam mode are marked in the list.
$exams = $cmids ? $DB->get_records_list(\local_ruangbelajar\local\exam::TABLE, 'cmid', $cmids, '', 'cmid') : [];
foreach ($rows as &$row) {
    $row['secret'] = isset($secrets[$row['cmid']]);
    $row['exam'] = isset($exams[$row['cmid']]);
    $row['donecount'] = $row['tracked']
        ? get_string('manage_donecount', 'local_ruangbelajar', ['done' => $counts[$row['cmid']] ?? 0, 'total' => $learners])
        : get_string('manage_optional', 'local_ruangbelajar');
}
unset($row);

$types = [];
foreach (array_keys(materials::MODULES) as $type) {
    $types[] = [
        'type' => $type,
        'label' => get_string('add_' . $type, 'local_ruangbelajar'),
        'desc' => get_string('add_' . $type . '_desc', 'local_ruangbelajar'),
        'icon' => catalog::TYPES[$type],
        'url' => (new moodle_url('/local/ruangbelajar/edit.php', ['id' => $course->id, 'type' => $type]))->out(false),
    ];
}

$wrong = \local_ruangbelajar\local\brands::wrong_members($course);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/manage', [
    'coursename' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
    'courseurl' => (new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]))->out(false),
    'indexurl' => (new moodle_url('/local/ruangbelajar/index.php'))->out(false),
    'moodleurl' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
    'rows' => $rows,
    'hasrows' => !empty($rows),
    'count' => count($rows),
    'learners' => $learners,
    // Which branches can join this class depends on its brand (course settings, "Brand kelas").
    'wrongmembers' => array_values(array_map(fn($w) => ['branch' => $w['name'], 'count' => count($w['users']),
        'names' => implode(', ', $w['users'])], $wrong)),
    'haswrongmembers' => (bool) $wrong,
    'sesskey' => sesskey(),
    'action' => $url->out(false),
    'brandname' => \local_ruangbelajar\local\brands::names(
        array_filter([\local_ruangbelajar\local\brands::of_course((int) $course->id)])),
    'types' => $types,
    'ordering' => optional_param('order', 0, PARAM_BOOL),
]);
echo $OUTPUT->footer();
