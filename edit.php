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
 * "Tambah Materi" / "Edit Materi": the simple form of Kelola Materi.
 *
 * Quizzes and assignments are added here; to change them later the full Moodle settings page is used.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\form\material_form;
use local_ruangbelajar\local\catalog;
use local_ruangbelajar\local\materials;

$courseid = required_param('id', PARAM_INT);
$cmid = optional_param('cmid', 0, PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$coursecontext = context_course::instance($course->id);
require_capability('moodle/course:manageactivities', $coursecontext);

$manageurl = new moodle_url('/local/ruangbelajar/manage.php', ['id' => $course->id]);
$cm = null;
if ($cmid) {
    $cm = get_fast_modinfo($course)->get_cm($cmid);
    $type = materials::type_of($cm);
    if (!in_array($type, materials::SIMPLE_EDIT)) {
        // Quiz and assignment: Moodle's full settings page.
        redirect(new moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]));
    }
    $context = context_module::instance($cm->id);
} else {
    $type = required_param('type', PARAM_ALPHA);
    if (!isset(materials::MODULES[$type])) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    $context = $coursecontext;
}

$typelabel = get_string('type_' . $type, 'local_ruangbelajar');
$title = get_string($cm ? 'edit_title' : 'add_title', 'local_ruangbelajar', $typelabel);
$PAGE->set_url(new moodle_url('/local/ruangbelajar/edit.php', ['id' => $course->id, 'type' => $type, 'cmid' => $cmid]));
$PAGE->set_pagelayout('base');
$PAGE->set_title($title);
$PAGE->set_secondary_navigation(false);
$PAGE->set_show_course_index(false);
$PAGE->set_primary_active_tab('local_ruangbelajar');
$PAGE->add_body_class('local-ruangbelajar rb-manage-page');

$form = new material_form(null, ['type' => $type, 'courseid' => $course->id, 'cmid' => $cmid, 'context' => $context]);

if ($form->is_cancelled()) {
    redirect($manageurl);
}

if ($data = $form->get_data()) {
    if ($cm) {
        materials::update($cm, $type, $data);
        if (isset($data->secret)) {
            \local_ruangbelajar\local\watermark::set_secret((int) $cm->id, !empty($data->secret));
        }
        redirect($manageurl, get_string('saved_edit', 'local_ruangbelajar', format_string($data->name)), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }
    $created = materials::create($course, $type, $data);
    if (!empty($data->secret)) {
        \local_ruangbelajar\local\watermark::set_secret((int) $created->coursemodule, true);
    }
    if ($type === 'kuis' && !empty($data->exammode)) {
        \local_ruangbelajar\local\exam::enable((object) ['id' => $created->coursemodule, 'instance' => $created->instance,
            'course' => $course->id]);
    }
    if ($type === 'kuis') {
        // A new quiz has no questions yet: go straight to Moodle's question editor.
        redirect(new moodle_url('/mod/quiz/edit.php', ['cmid' => $created->coursemodule]),
            get_string('saved_quiz', 'local_ruangbelajar'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($manageurl, get_string('saved_new', 'local_ruangbelajar', format_string($data->name)), null,
        \core\output\notification::NOTIFY_SUCCESS);
}

// Current values.
$defaults = new stdClass();
$defaults->id = $course->id;
$defaults->type = $type;
$defaults->cmid = $cmid;
$draftintro = file_get_submitted_draft_itemid('introeditor');
$draftcover = file_get_submitted_draft_itemid('cover');
if ($cm) {
    $record = $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
    $defaults->name = $record->name;
    $intro = file_prepare_draft_area($draftintro, $context->id, 'mod_' . $cm->modname, 'intro', 0,
        material_form::editor_options($context), $record->intro);
    $defaults->introeditor = ['text' => $intro, 'format' => $record->introformat, 'itemid' => $draftintro];
    if ($cm->modname === 'url') {
        $defaults->externalurl = $record->externalurl;
    } else if ($cm->modname === 'resource') {
        $draftfiles = file_get_submitted_draft_itemid('files');
        file_prepare_draft_area($draftfiles, $context->id, 'mod_resource', 'content', 0, ['subdirs' => 0, 'maxfiles' => 1]);
        $defaults->files = $draftfiles;
    }
    file_prepare_draft_area($draftcover, $context->id, 'local_ruangbelajar', 'cover', 0, ['subdirs' => 0, 'maxfiles' => 1]);
    $defaults->required = $cm->completion != COMPLETION_TRACKING_NONE ? 1 : 0;
    $defaults->visible = $cm->visible;
    $defaults->secret = \local_ruangbelajar\local\watermark::is_secret((int) $cm->id) ? 1 : 0;
} else {
    file_prepare_draft_area($draftintro, null, null, null, null, material_form::editor_options($context));
    $defaults->introeditor = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => $draftintro];
    file_prepare_draft_area($draftcover, null, null, null, null);
}
$defaults->cover = $draftcover;
$form->set_data($defaults);

echo $OUTPUT->header();
echo html_writer::start_div('rb-page rb-editpage');
echo html_writer::link($manageurl, '<i class="fa fa-arrow-left" aria-hidden="true"></i> ' .
    get_string('manage_back', 'local_ruangbelajar'), ['class' => 'rb-back']);
echo html_writer::start_div('rb-editcard');
echo html_writer::div('<i class="fa ' . catalog::TYPES[$type] . '" aria-hidden="true"></i>',
    'rb-edit-icon rb-thumb-' . $type);
echo html_writer::tag('h1', s($title), ['class' => 'rb-edit-title']);
echo html_writer::tag('p', format_string($course->fullname, true, ['context' => $coursecontext]), ['class' => 'rb-subtitle']);
if ($cm) {
    echo html_writer::link(new moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]),
        get_string('manage_fullsettings', 'local_ruangbelajar'), ['class' => 'rb-edit-full']);
}
$form->display();
echo html_writer::end_div();
echo html_writer::end_div();
echo $OUTPUT->footer();
