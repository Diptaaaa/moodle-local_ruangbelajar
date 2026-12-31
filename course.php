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
 * Ruang Belajar: the materials of one category (course), grouped by type with filter and search.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\local\catalog;

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course, false);
$context = context_course::instance($course->id);

$PAGE->set_url(new moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]));
$PAGE->set_pagelayout('base');
$PAGE->set_title(format_string($course->fullname, true, ['context' => $context]));
$PAGE->set_secondary_navigation(false);
$PAGE->set_show_course_index(false);
$PAGE->set_primary_active_tab('local_ruangbelajar');
$PAGE->add_body_class('local-ruangbelajar');

$grouped = catalog::get_materials($course);
$filters = [['key' => 'all', 'label' => get_string('filter_all', 'local_ruangbelajar'), 'icon' => '', 'active' => true]];
$sections = [];
foreach ($grouped as $type => $items) {
    $label = get_string('type_' . $type, 'local_ruangbelajar');
    $filters[] = ['key' => $type, 'label' => $label, 'icon' => catalog::TYPES[$type], 'active' => false];
    if ($items) {
        $sections[] = ['key' => $type, 'label' => $label, 'icon' => catalog::TYPES[$type], 'items' => $items];
    }
}

[$done, $total, $percent] = catalog::progress($grouped);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/course', [
    'title' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
    'done' => $done,
    'total' => $total,
    'percent' => $percent,
    'backurl' => (new moodle_url('/local/ruangbelajar/index.php'))->out(false),
    'manageurl' => catalog::can_manage($course)
        ? (new moodle_url('/local/ruangbelajar/manage.php', ['id' => $course->id]))->out(false) : '',
    'viewswitch' => catalog::view_switch($course, 'learner'),
    'filters' => $filters,
    'sections' => $sections,
    'hasmaterials' => !empty($sections),
]);
echo $OUTPUT->footer();
