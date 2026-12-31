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
 * "Buat kelas": a new class for one chapter of the Excel module list (program, code = Excel ID, name, position).
 * The program decides the brand. The class gets its four sections, the branches of its brand and the employees of
 * those branches who already joined (of its position), then opens in Kelola Materi.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_ruangbelajar\local\accounts;
use local_ruangbelajar\local\brands;
use local_ruangbelajar\local\materials;

require_login(null, false);
$url = new moodle_url('/local/ruangbelajar/newclass.php');
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('newclass_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar_trainer');
$PAGE->add_body_class('local-ruangbelajar rb-newclass-page');

// Programs where this user may create classes; the Memo course's category is not a program.
$memocat = (int) $DB->get_field('course', 'category', ['shortname' => \local_ruangbelajar\local\memo::SHORTNAME]);
$programs = array_filter(core_course_category::make_categories_list('moodle/course:create'),
    fn($id) => $id != $memocat, ARRAY_FILTER_USE_KEY);
if (!$programs) {
    throw new required_capability_exception(context_system::instance(), 'moodle/course:create', 'nopermissions', '');
}
$programbrands = brands::programs();

$name = trim(optional_param('fullname', '', PARAM_TEXT));
$code = core_text::strtoupper(trim(preg_replace('/\s+/u', '-', optional_param('shortname', '', PARAM_TEXT))));
$program = optional_param('program', 0, PARAM_INT);
$position = optional_param('position', '', PARAM_TEXT);
if (!in_array($position, brands::CREW_POSITIONS, true)) {
    $position = '';
}
$errors = [];

if (data_submitted() && confirm_sesskey()) {
    if ($name === '') {
        $errors['fullname'] = get_string('newclass_err_name', 'local_ruangbelajar');
    }
    if ($code === '') {
        $errors['shortname'] = get_string('newclass_err_code', 'local_ruangbelajar');
    } else if ($DB->record_exists('course', ['shortname' => $code])) {
        $errors['shortname'] = get_string('newclass_err_codetaken', 'local_ruangbelajar', s($code));
    }
    if (!isset($programs[$program])) {
        $errors['program'] = get_string('newclass_err_program', 'local_ruangbelajar');
    }
    if (!$errors) {
        require_capability('moodle/course:create', context_coursecat::instance($program));
        brands::field_id();
        brands::position_field_id();
        $brand = $programbrands[$program] ?? '';
        // Both fields go in with the course; the "course saved" hook then names the sections and puts in the branches
        // of the program's brand and their employees of this position. Option 1 is "Semua brand" / "Semua posisi".
        $course = create_course((object) ['fullname' => $name, 'shortname' => $code, 'category' => $program,
            'format' => 'topics', 'numsections' => count(materials::SECTION_NAMES), 'visible' => 1,
            'enablecompletion' => 1,
            'customfield_' . brands::FIELD => $brand === '' ? 1 : array_search($brand, array_keys(brands::LIST)) + 2,
            'customfield_' . brands::POSFIELD => brands::position_index($position)]);
        // Created outside the form hook too (CLI, older Moodle): make sure, it changes nothing when already done.
        materials::name_sections($course);
        brands::sync_course($course);
        $branches = $DB->count_records_select('groups', "courseid = ? AND enrolmentkey <> ''", [$course->id]);
        $people = count_enrolled_users(context_course::instance($course->id));
        redirect(new moodle_url('/local/ruangbelajar/manage.php', ['id' => $course->id]),
            get_string('newclass_done', 'local_ruangbelajar', ['name' => s($name), 'branches' => $branches,
                'people' => $people, 'brand' => s(brands::names($brand === '' ? [] : [$brand]))]),
            null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

// What a new class of each program would get, for the summary box: the outlets of its brand and the employees of
// those outlets who already joined, per position.
$known = $DB->get_records_sql_menu("SELECT g.name, COUNT(1) FROM {groups} g
                                     WHERE g.enrolmentkey IS NOT NULL AND g.enrolmentkey <> ''
                                  GROUP BY g.name ORDER BY g.name");
$members = [];
foreach ($DB->get_recordset_sql("SELECT DISTINCT g.name, gm.userid FROM {groups} g
                                   JOIN {groups_members} gm ON gm.groupid = g.id
                                   JOIN {user} u ON u.id = gm.userid AND u.deleted = 0 AND u.suspended = 0
                                  WHERE g.enrolmentkey IS NOT NULL AND g.enrolmentkey <> ''") as $row) {
    $members[$row->name][(int) $row->userid] = true;
}
$summaries = [];
foreach (array_keys($programs) as $catid) {
    $brand = $programbrands[$catid] ?? '';
    $outlets = array_values(array_filter(array_keys($known), fn($b) => brands::fits($brand, brands::of_branch($b))));
    $users = [];
    foreach ($outlets as $outlet) {
        $users += $members[$outlet] ?? [];
    }
    $counts = ['' => count($users)];
    foreach (brands::CREW_POSITIONS as $pos) {
        $counts[$pos] = count(array_filter(array_keys($users),
            fn($id) => brands::position_fits($pos, accounts::position_of($id))));
    }
    $summaries[$catid] = ['outlets' => $outlets, 'counts' => $counts,
        'brandname' => $brand !== '' ? brands::LIST[$brand] : get_string('brand_all', 'local_ruangbelajar'),
        'brand' => $brand !== '' ? $brand : 'all'];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/newclass', [
    'action' => $url->out(false),
    'sesskey' => sesskey(),
    'backurl' => (new moodle_url('/local/ruangbelajar/trainer.php'))->out(false),
    'fullname' => $name,
    'shortname' => $code,
    // Category names come HTML-escaped from Moodle; the template escapes them.
    'programs' => array_map(fn($id, $label) => ['value' => $id, 'label' => html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'selected' => $id == $program,
        'brand' => $summaries[$id]['brand'], 'brandname' => $summaries[$id]['brandname'],
        'summary' => json_encode($summaries[$id])], array_keys($programs), $programs),
    'positions' => array_merge([['value' => '', 'label' => get_string('position_all_short', 'local_ruangbelajar'),
        'selected' => $position === '']], array_map(fn($p) => ['value' => $p, 'label' => $p, 'selected' => $p === $position],
        brands::CREW_POSITIONS)),
    'haserrors' => !empty($errors),
    'err_fullname' => $errors['fullname'] ?? '',
    'err_shortname' => $errors['shortname'] ?? '',
    'err_program' => $errors['program'] ?? '',
    // R1: "Simpan dan kembali" in Moodle's course form comes back to the Panel Trainer, not to Moodle's course list.
    'moodleurl' => (new moodle_url('/course/edit.php', ['category' => $program ?: array_key_first($programs),
        'returnto' => 'url', 'returnurl' => (new moodle_url('/local/ruangbelajar/trainer.php'))->out_as_local_url(false),
        'sesskey' => sesskey()]))->out(false),
]);
echo $OUTPUT->footer();