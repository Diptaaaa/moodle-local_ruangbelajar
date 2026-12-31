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
 * "Memo & Pengumuman": list of memos, one memo with "Sudah saya baca", and for PIC/Trainers "Tulis memo"
 * and the read recap.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\local\accounts;
use local_ruangbelajar\local\memo;

require_login(null, false);
$canwrite = memo::can_write();
if (!$canwrite && !memo::can_read()) {
    throw new moodle_exception('memo_noaccess', 'local_ruangbelajar');
}
$course = $canwrite ? memo::ensure_course() : get_course(memo::course_id());
$coursecontext = context_course::instance($course->id);

$cmid = optional_param('id', 0, PARAM_INT);
$add = optional_param('add', 0, PARAM_BOOL);
$listurl = new moodle_url('/local/ruangbelajar/memo.php');

$PAGE->set_context(context_system::instance());
$editparam = optional_param('edit', 0, PARAM_INT);
$PAGE->set_url($editparam ? new moodle_url($listurl, ['edit' => $editparam]) : ($cmid ? new moodle_url($listurl, ['id' => $cmid])
    : ($add ? new moodle_url($listurl, ['add' => 1]) : $listurl)));
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('memo_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar_memo');
$PAGE->add_body_class('local-ruangbelajar rb-memo-page');

$kindinfo = fn(string $kind) => [
    'kindlabel' => get_string('memo_kind_' . $kind, 'local_ruangbelajar'),
    'icon' => ['text' => 'fa-file-lines', 'pdf' => 'fa-file-pdf', 'image' => 'fa-image'][$kind] ?? 'fa-paperclip',
];
$date = fn(int $t) => userdate($t, get_string('strftimedatetimeshort', 'core_langconfig'));

// Write a memo.
if ($add) {
    require_capability('moodle/course:manageactivities', $coursecontext);
    $form = new \local_ruangbelajar\form\memo_form(new moodle_url($listurl, ['add' => 1]),
        ['context' => context_system::instance(), 'outlets' => accounts::outlets()]);
    if ($form->is_cancelled()) {
        redirect($listurl);
    }
    if ($data = $form->get_data()) {
        $newcmid = memo::create($data);
        redirect(new moodle_url($listurl, ['id' => $newcmid]), get_string('memo_created', 'local_ruangbelajar'), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_ruangbelajar/memo', [
        'adding' => true, 'listurl' => $listurl->out(false), 'formhtml' => $form->render(),
    ]);
    echo $OUTPUT->footer();
    die;
}

// Change a memo in the same simple form: title, text or file, outlets.
$editid = optional_param('edit', 0, PARAM_INT);
if ($editid) {
    require_capability('moodle/course:manageactivities', $coursecontext);
    $cm = get_fast_modinfo($course)->get_cm($editid);
    if (!in_array($cm->modname, ['page', 'resource'])) {
        throw new moodle_exception('memo_notfound', 'local_ruangbelajar');
    }
    $memourl = new moodle_url($listurl, ['id' => $cm->id]);
    $context = context_module::instance($cm->id);
    // Outlets of the memo stay choosable even when they are no branch any more.
    $groups = groups_get_all_groups($course->id);
    $current = array_values(array_filter(array_map(fn($g) => $groups[$g]->name ?? '', memo::memo_groups($cm))));
    $form = new \local_ruangbelajar\form\memo_form(new moodle_url($listurl, ['edit' => $cm->id]),
        ['context' => context_system::instance(), 'outlets' => array_values(array_unique(array_merge(accounts::outlets(),
            $current))), 'editing' => true]);
    if ($form->is_cancelled()) {
        redirect($memourl);
    }
    if ($data = $form->get_data()) {
        memo::update($cm, $data);
        redirect($memourl, get_string('memo_saved', 'local_ruangbelajar'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    $defaults = (object) ['name' => $cm->name, 'kind' => $cm->modname === 'page' ? 'text' : 'file', 'outlets' => $current,
        'notify' => 0];
    if ($cm->modname === 'page') {
        require_once($CFG->dirroot . '/mod/page/locallib.php');
        $page = $DB->get_record('page', ['id' => $cm->instance], '*', MUST_EXIST);
        $draft = file_get_submitted_draft_itemid('content');
        $text = file_prepare_draft_area($draft, $context->id, 'mod_page', 'content', 0, page_get_editor_options($context),
            $page->content);
        $defaults->content = ['text' => $text, 'format' => $page->contentformat, 'itemid' => $draft];
    } else {
        $draft = file_get_submitted_draft_itemid('files');
        file_prepare_draft_area($draft, $context->id, 'mod_resource', 'content', 0, ['subdirs' => 0, 'maxfiles' => 1]);
        $defaults->files = $draft;
    }
    $form->set_data($defaults);
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_ruangbelajar/memo', [
        'adding' => true, 'editing' => true, 'listurl' => $memourl->out(false), 'formhtml' => $form->render(),
    ]);
    echo $OUTPUT->footer();
    die;
}

// One memo.
if ($cmid) {
    $modinfo = get_fast_modinfo($course);
    try {
        $cm = $modinfo->get_cm($cmid);
    } catch (moodle_exception $e) {
        throw new moodle_exception('memo_notfound', 'local_ruangbelajar');
    }
    if (!$cm->uservisible || !in_array($cm->modname, ['page', 'resource'])) {
        throw new moodle_exception('memo_notfound', 'local_ruangbelajar');
    }
    $memourl = new moodle_url($listurl, ['id' => $cm->id]);
    $context = context_module::instance($cm->id);

    if (optional_param('markread', 0, PARAM_BOOL) && confirm_sesskey()) {
        memo::mark_read($cm);
        redirect($memourl, get_string('memo_marked', 'local_ruangbelajar'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    if ($canwrite && optional_param('delete', 0, PARAM_BOOL) && confirm_sesskey()) {
        // Read the name first: the module context is gone after the delete.
        $name = $cm->get_formatted_name(['escape' => false]);
        course_delete_module($cm->id);
        redirect($listurl, get_string('memo_deleted', 'local_ruangbelajar', s($name)), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }
    $recap = $canwrite ? memo::recap($cm) : [];
    if ($canwrite && optional_param('download', '', PARAM_ALPHA) === 'excel') {
        $yes = get_string('yes');
        $no = get_string('no');
        \core\dataformat::download_data(clean_filename('memo-' . $cm->get_formatted_name(['escape' => false]) . '-'
            . userdate(time(), '%Y%m%d')), 'excel',
            array_map(fn($k) => get_string($k, 'local_ruangbelajar'), ['col_name', 'col_nik', 'access_role', 'access_outlets',
                'memo_col_read', 'memo_col_readat']),
            array_map(fn($r) => [$r['name'], $r['nik'], $r['role'], $r['outlets'], $r['read'] ? $yes : $no,
                $r['time'] ? $date($r['time']) : '-'], $recap));
        die;
    }

    // Read state of the current user.
    $completion = new completion_info($course);
    $state = $completion->get_data($cm, false, $USER->id);
    $read = in_array((int) $state->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS]);
    $ismember = is_enrolled($coursecontext, $USER, '', true);

    // Content.
    $kind = memo::kind($cm);
    $body = '';
    $fileurl = '';
    $filename = '';
    if ($cm->modname === 'page') {
        $page = $DB->get_record('page', ['id' => $cm->instance], '*', MUST_EXIST);
        $text = file_rewrite_pluginfile_urls($page->content, 'pluginfile.php', $context->id, 'mod_page', 'content',
            $page->revision);
        $body = format_text($text, $page->contentformat, ['context' => $context, 'overflowdiv' => true]);
    } else if ($file = \local_ruangbelajar\local\catalog::resource_file($cm)) {
        $revision = (int) $DB->get_field('resource', 'revision', ['id' => $cm->instance]);
        $fileurl = moodle_url::make_pluginfile_url($context->id, 'mod_resource', 'content', $revision,
            $file->get_filepath(), $file->get_filename())->out(false);
        $filename = $file->get_filename();
    }
    $groups = groups_get_all_groups($course->id);
    $outlets = array_values(array_filter(array_map(fn($g) => $groups[$g]->name ?? '', memo::memo_groups($cm))));
    $readcount = count(array_filter($recap, fn($r) => $r['read']));

    // Memos are internal: watermark on the open memo.
    \local_ruangbelajar\local\watermark::add_to_page();
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_ruangbelajar/memo', $kindinfo($kind) + [
        'viewing' => true,
        'listurl' => $listurl->out(false),
        'title' => $cm->get_formatted_name(['escape' => false]),
        'date' => $date((int) $cm->added),
        'outlets' => $outlets ? implode(', ', $outlets) : get_string('memo_forall', 'local_ruangbelajar'),
        'istext' => $kind === 'text',
        'isimage' => $kind === 'image',
        'ispdf' => $kind === 'pdf',
        'isfile' => $kind === 'file',
        'body' => $body,
        'fileurl' => $fileurl,
        'filename' => $filename,
        'pdfurl' => (new moodle_url('/local/ruangbelajar/view.php', ['id' => $cm->id]))->out(false),
        'canmark' => $ismember && !$read,
        'cmid' => (int) $cm->id,
        'read' => $ismember && $read,
        'readat' => $read ? $date((int) $state->timemodified) : '',
        'action' => $memourl->out(false),
        'sesskey' => sesskey(),
        'canwrite' => $canwrite,
        'recap' => array_map(fn($r) => $r + ['timelabel' => $r['time'] ? $date($r['time']) : ''], $recap),
        'hasrecap' => !empty($recap),
        'recapsummary' => get_string('memo_readcount', 'local_ruangbelajar', ['read' => $readcount, 'total' => count($recap)]),
        'downloadurl' => (new moodle_url($memourl, ['download' => 'excel']))->out(false),
        'editurl' => (new moodle_url($listurl, ['edit' => $cm->id]))->out(false),
        'deleteconfirm' => get_string('memo_deleteconfirm', 'local_ruangbelajar', $cm->get_formatted_name()),
    ]);
    echo $OUTPUT->footer();
    die;
}

// List.
$rows = [];
foreach (memo::list() as $m) {
    $cm = $m['cm'];
    $row = $kindinfo($m['kind']) + [
        'title' => $cm->get_formatted_name(['escape' => false]),
        'url' => (new moodle_url($listurl, ['id' => $cm->id]))->out(false),
        'date' => $date((int) $cm->added),
        'outlets' => $m['outlets'] ? implode(', ', $m['outlets']) : get_string('memo_forall', 'local_ruangbelajar'),
        'unread' => !$canwrite && !$m['read'],
        'read' => !$canwrite && $m['read'],
    ];
    if ($canwrite) {
        $recap = memo::recap($cm);
        $row['readcount'] = get_string('memo_readcount', 'local_ruangbelajar', ['read' => count(array_filter($recap,
            fn($r) => $r['read'])), 'total' => count($recap)]);
    }
    $rows[] = $row;
}
$members = count(get_enrolled_users($coursecontext, '', 0, 'u.id', null, 0, 0, true));

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/memo', [
    'listing' => true,
    'memos' => $rows,
    'hasmemos' => !empty($rows),
    'canwrite' => $canwrite,
    'addurl' => (new moodle_url($listurl, ['add' => 1]))->out(false),
    'membersnote' => $canwrite ? get_string('memo_members', 'local_ruangbelajar', ['count' => $members,
        'url' => (new moodle_url('/local/ruangbelajar/trainer.php', ['tab' => 'accounts'], 'rb-access'))->out(false)]) : '',
]);
echo $OUTPUT->footer();
