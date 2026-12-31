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

namespace local_ruangbelajar\local;

use cm_info;
use context_course;
use context_module;
use core_course_category;
use stdClass;

/**
 * "Memo & Pengumuman": a locked class for PIC/Trainers, SPV and outlet heads.
 *
 * One course (RB-MEMO) in the category "Internal". Its members are the SPV and outlet heads who have Pantau Progres
 * access (kept in step by sync_user()); PIC/Trainers manage it with their site role. A memo is a Page (text) or a
 * File (PDF or picture) with manual completion ("Sudah saya baca"). A memo for some outlets only is restricted to the
 * outlet groups of the course. The course is left out of the learning catalog, reports, progress and certificates.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class memo {

    /** Short name of the memo course. */
    const SHORTNAME = 'RB-MEMO';

    /** ID number of the category "Internal". */
    const CATEGORY = 'rb-internal';

    /** Accepted attachment types. */
    const FILETYPES = ['.pdf', '.jpg', '.jpeg', '.png', '.webp'];

    /** @var int|null cached course id for this request */
    protected static $courseid = null;

    /**
     * Id of the memo course, 0 when it does not exist yet.
     *
     * @return int
     */
    public static function course_id(): int {
        global $DB;
        // Zero is not kept: while create_course() runs, the course exists before its id is saved in the settings.
        if (self::$courseid) {
            return self::$courseid;
        }
        $id = (int) get_config('local_ruangbelajar', 'memocourseid');
        if (!$id || !$DB->record_exists('course', ['id' => $id])) {
            $id = (int) $DB->get_field('course', 'id', ['shortname' => self::SHORTNAME]);
        }
        self::$courseid = $id;
        return $id;
    }

    /**
     * Whether a course is the memo course.
     *
     * @param int $courseid
     * @return bool
     */
    public static function is_memo_course(int $courseid): bool {
        $id = self::course_id();
        return $id && $id === $courseid;
    }

    /**
     * Leaves the memo course out of a list of courses.
     *
     * @param stdClass[] $courses
     * @return stdClass[]
     */
    public static function without(array $courses): array {
        $id = self::course_id();
        return $id ? array_filter($courses, fn($c) => (int) $c->id !== $id) : $courses;
    }

    /**
     * The memo course, created with its category when it does not exist yet.
     *
     * @return stdClass
     */
    public static function ensure_course(): stdClass {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        if ($id = self::course_id()) {
            return get_course($id);
        }
        $category = $DB->get_record('course_categories', ['idnumber' => self::CATEGORY]);
        if (!$category) {
            $category = core_course_category::create(['name' => get_string('memo_category', 'local_ruangbelajar'),
                'idnumber' => self::CATEGORY, 'description' => get_string('memo_category_desc', 'local_ruangbelajar'),
                'descriptionformat' => FORMAT_HTML, 'visible' => 1]);
        }
        $course = create_course((object) [
            'category' => $category->id,
            'fullname' => get_string('memo_coursename', 'local_ruangbelajar'),
            'shortname' => self::SHORTNAME,
            'idnumber' => 'rb-memo',
            'summary' => get_string('memo_category_desc', 'local_ruangbelajar'),
            'summaryformat' => FORMAT_HTML,
            'format' => 'topics',
            'numsections' => 0,
            'enablecompletion' => 1,
            'showgrades' => 0,
            'newsitems' => 0,
            'visible' => 1,
        ]);
        // Members are added by the plugin only: keep the manual enrolment, nothing else.
        $hasmanual = false;
        foreach (enrol_get_instances($course->id, false) as $instance) {
            if ($instance->enrol === 'manual') {
                $hasmanual = true;
                continue;
            }
            enrol_get_plugin($instance->enrol)->delete_instance($instance);
        }
        if (!$hasmanual) {
            enrol_get_plugin('manual')->add_default_instance($course);
        }
        set_config('memocourseid', $course->id, 'local_ruangbelajar');
        self::$courseid = (int) $course->id;
        return $course;
    }

    /**
     * Whether the current user may write memos (PIC/Trainers and admins).
     *
     * @return bool
     */
    public static function can_write(): bool {
        $id = self::course_id();
        if (!$id) {
            return has_capability('moodle/course:create', \context_system::instance());
        }
        return has_capability('moodle/course:manageactivities', context_course::instance($id));
    }

    /**
     * Whether the current user may read memos.
     *
     * @return bool
     */
    public static function can_read(): bool {
        global $USER;
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        $id = self::course_id();
        if (!$id) {
            return false;
        }
        $context = context_course::instance($id);
        return is_enrolled($context, $USER, '', true) || has_capability('moodle/course:manageactivities', $context);
    }

    /**
     * Group of an outlet in the memo course (created when missing; no join code, so it is not a branch).
     *
     * @param int $courseid
     * @param string $outlet
     * @return int group id
     */
    protected static function group_for(int $courseid, string $outlet): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $id = $DB->get_field('groups', 'id', ['courseid' => $courseid, 'name' => $outlet], IGNORE_MULTIPLE);
        if ($id) {
            return (int) $id;
        }
        return (int) groups_create_group((object) ['courseid' => $courseid, 'name' => $outlet,
            'description' => '', 'descriptionformat' => FORMAT_HTML]);
    }

    /**
     * Puts a user in the memo class (or takes them out) to match their Pantau Progres access, with the groups of
     * their outlets (an SPV for all outlets is in every outlet group).
     *
     * @param int $userid
     */
    public static function sync_user(int $userid): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $course = self::ensure_course();
        $context = context_course::instance($course->id);
        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', IGNORE_MULTIPLE);
        if (!$instance) {
            return;
        }
        // No welcome message: the access bell already tells them.
        if ((int) $instance->customint1 !== 0) {
            $DB->set_field('enrol', 'customint1', 0, ['id' => $instance->id]);
            $instance->customint1 = 0;
        }
        $access = $DB->get_record(board::TABLE, ['userid' => $userid]);
        if (!$access) {
            if (is_enrolled($context, $userid)) {
                $manual->unenrol_user($instance, $userid);
            }
            return;
        }
        if (!is_enrolled($context, $userid)) {
            $manual->enrol_user($instance, $userid, (int) $DB->get_field('role', 'id', ['shortname' => 'student']));
        }
        // Spelled as the branches spell them, so a memo for an outlet reaches the right group. Names no branch has
        // are skipped (no empty memo groups); an empty list means all outlets.
        $list = board::outlet_list($access->outlets);
        $outlets = $list ? array_values(array_diff(board::canonical($list), board::unknown_outlets($list)))
            : accounts::outlets();
        $want = [];
        foreach ($outlets as $outlet) {
            $want[self::group_for($course->id, $outlet)] = true;
        }
        foreach (groups_get_all_groups($course->id) as $group) {
            $member = groups_is_member($group->id, $userid);
            if (isset($want[$group->id]) && !$member) {
                groups_add_member($group->id, $userid);
            } else if (!isset($want[$group->id]) && $member) {
                groups_remove_member($group->id, $userid);
            }
        }
    }

    /**
     * Syncs every SPV and outlet head with access (and takes out members without access).
     */
    public static function sync_all(): void {
        global $DB;
        $course = self::ensure_course();
        $userids = $DB->get_fieldset_select(board::TABLE, 'userid', '1 = 1');
        $enrolled = array_keys(get_enrolled_users(context_course::instance($course->id), '', 0, 'u.id'));
        foreach (array_unique(array_merge($userids, $enrolled)) as $userid) {
            self::sync_user((int) $userid);
        }
    }

    /**
     * Outlet groups a memo is restricted to (empty = for everybody).
     *
     * @param cm_info $cm
     * @return int[] group ids
     */
    public static function memo_groups(cm_info $cm): array {
        $tree = $cm->availability ? json_decode($cm->availability) : null;
        $ids = [];
        foreach ($tree->c ?? [] as $condition) {
            if (($condition->type ?? '') === 'group' && !empty($condition->id)) {
                $ids[] = (int) $condition->id;
            }
        }
        return $ids;
    }

    /**
     * Memos the current user can see, newest first.
     *
     * @return array rows: cm, kind (text, pdf, image), read, timeread, outlets (names)
     */
    public static function list(): array {
        global $USER, $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $id = self::course_id();
        if (!$id) {
            return [];
        }
        $course = get_course($id);
        $modinfo = get_fast_modinfo($course);
        $completion = new \completion_info($course);
        $groups = groups_get_all_groups($id);
        $rows = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!$cm->uservisible || $cm->deletioninprogress || !in_array($cm->modname, ['page', 'resource'])) {
                continue;
            }
            $data = $completion->get_data($cm, false, $USER->id);
            $done = in_array((int) $data->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS]);
            $rows[] = [
                'cm' => $cm,
                'kind' => self::kind($cm),
                'read' => $done,
                'timeread' => $done ? (int) $data->timemodified : 0,
                'outlets' => array_values(array_filter(array_map(fn($gid) => $groups[$gid]->name ?? '',
                    self::memo_groups($cm)))),
            ];
        }
        usort($rows, fn($a, $b) => [$b['cm']->added, $b['cm']->id] <=> [$a['cm']->added, $a['cm']->id]);
        return $rows;
    }

    /**
     * Number of memos the current user has not marked as read (0 when not a member or a writer).
     *
     * @return int
     */
    public static function unread_count(): int {
        global $USER;
        $id = self::course_id();
        if (!$id || !is_enrolled(context_course::instance($id), $USER, '', true)) {
            return 0;
        }
        return count(array_filter(self::list(), fn($r) => !$r['read']));
    }

    /**
     * Kind of a memo.
     *
     * @param cm_info $cm
     * @return string text, pdf, image or file
     */
    public static function kind(cm_info $cm): string {
        if ($cm->modname === 'page') {
            return 'text';
        }
        $file = catalog::resource_file($cm);
        if (!$file) {
            return 'file';
        }
        $mime = $file->get_mimetype();
        return $mime === 'application/pdf' ? 'pdf' : (str_starts_with($mime, 'image/') ? 'image' : 'file');
    }

    /**
     * Members a memo is meant for (enrolled readers in its outlet groups, or all of them).
     *
     * @param cm_info $cm
     * @return stdClass[] userid => user
     */
    public static function audience(cm_info $cm): array {
        global $DB;
        $context = context_course::instance($cm->course);
        $fields = 'u.id, u.username, u.idnumber, ' . \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $users = get_enrolled_users($context, '', 0, $fields, 'u.firstname, u.lastname', 0, 0, true);
        $groupids = self::memo_groups($cm);
        if (!$groupids || !$users) {
            return $users;
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED);
        $inside = array_flip($DB->get_fieldset_select('groups_members', 'userid', "groupid $insql", $params));
        return array_filter($users, fn($u) => isset($inside[$u->id]));
    }

    /**
     * Who read a memo and when.
     *
     * @param cm_info $cm
     * @return array rows: name, nik, outlet, read, time
     */
    public static function recap(cm_info $cm): array {
        global $DB;
        $audience = self::audience($cm);
        if (!$audience) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($audience), SQL_PARAMS_NAMED);
        $params += ['cmid' => $cm->id, 'complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS];
        $read = $DB->get_records_select_menu('course_modules_completion',
            "coursemoduleid = :cmid AND userid $insql AND completionstate IN (:complete, :pass)", $params, '',
            'userid, timemodified');
        $access = $DB->get_records_list(board::TABLE, 'userid', array_keys($audience), '', 'userid, role, outlets');
        $rows = [];
        foreach ($audience as $u) {
            $a = $access[$u->id] ?? null;
            $rows[] = [
                'name' => fullname($u),
                'nik' => $u->idnumber !== '' ? $u->idnumber : $u->username,
                'role' => $a ? get_string('board_role_' . $a->role, 'local_ruangbelajar') : '',
                'outlets' => $a ? (implode(', ', board::outlet_list($a->outlets))
                    ?: get_string('board_alloutlets', 'local_ruangbelajar')) : '',
                'read' => isset($read[$u->id]),
                'time' => (int) ($read[$u->id] ?? 0),
            ];
        }
        usort($rows, fn($a, $b) => [$a['read'], $a['name']] <=> [$b['read'], $b['name']]);
        return $rows;
    }

    /**
     * Marks a memo as read by the current user.
     *
     * @param cm_info $cm
     */
    public static function mark_read(cm_info $cm): void {
        global $USER, $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $completion = new \completion_info($cm->get_course());
        if ($completion->is_enabled($cm) == COMPLETION_TRACKING_MANUAL) {
            $completion->update_state($cm, COMPLETION_COMPLETE, $USER->id);
        }
    }

    /**
     * Creates a memo from the memo form.
     *
     * @param stdClass $form name, kind (text or file), content (editor), files (draft), outlets (names), notify
     * @return int course module id
     */
    public static function create(stdClass $form): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        $course = self::ensure_course();
        $modname = $form->kind === 'text' ? 'page' : 'resource';
        require_once($CFG->dirroot . '/mod/' . $modname . '/lib.php');
        require_once($CFG->dirroot . '/mod/' . $modname . '/locallib.php');
        [, , , , $data] = prepare_new_moduleinfo_data($course, $modname, 0);

        $data->name = trim($form->name);
        $data->introeditor = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        $data->showdescription = 0;
        $data->visible = 1;
        $data->visibleoncoursepage = 1;
        $data->cmidnumber = '';
        $data->display = $modname === 'page' ? RESOURCELIB_DISPLAY_OPEN : RESOURCELIB_DISPLAY_EMBED;
        $data->printintro = 0;
        $data->printlastmodified = 0;
        $data->printheading = 1;
        $data->popupwidth = 620;
        $data->popupheight = 450;
        if ($modname === 'page') {
            $data->content = $form->content['text'];
            $data->contentformat = $form->content['format'];
            $data->revision = 1;
        } else {
            $data->files = $form->files;
            $data->showsize = 0;
            $data->showtype = 0;
            $data->showdate = 0;
            $data->filterfiles = 0;
            $data->revision = 1;
        }
        $data->completion = COMPLETION_TRACKING_MANUAL;
        $data->completionview = 0;
        $data->completionexpected = 0;

        $outlets = array_values(array_filter((array) ($form->outlets ?? [])));
        if ($outlets) {
            self::sync_all();
            $conditions = array_map(fn($o) => ['type' => 'group', 'id' => self::group_for($course->id, $o)], $outlets);
            $data->availability = json_encode(['op' => '|', 'c' => $conditions, 'show' => false]);
        } else {
            $data->availability = null;
        }

        $moduleinfo = create_module($data);
        $cmid = (int) $moduleinfo->coursemodule;
        if ($modname === 'page' && !empty($form->content['itemid'])) {
            $context = context_module::instance($cmid);
            $text = file_save_draft_area_files($form->content['itemid'], $context->id, 'mod_page', 'content', 0,
                page_get_editor_options($context), $form->content['text']);
            $DB->set_field('page', 'content', $text, ['id' => $moduleinfo->instance]);
        }
        rebuild_course_cache($course->id, true);
        if (!empty($form->notify)) {
            self::notify(get_fast_modinfo($course)->get_cm($cmid));
        }
        return $cmid;
    }

    /**
     * Saves a memo changed in the memo form (title, text or file, outlets). Replaces Moodle's full activity form, where
     * the outlets could not be seen and the access rules could be changed by mistake.
     *
     * @param cm_info $cm
     * @param stdClass $form name, content (editor) or files (draft), outlets (names), notify
     */
    public static function update(cm_info $cm, stdClass $form): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/' . $cm->modname . '/lib.php');
        require_once($CFG->dirroot . '/mod/' . $cm->modname . '/locallib.php');
        $course = $cm->get_course();
        [, , , $data] = get_moduleinfo_data($cm->get_course_module_record(), $course);
        $data->name = trim($form->name);
        $data->introeditor = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        if ($cm->modname === 'page') {
            $data->page = ['text' => $form->content['text'], 'format' => $form->content['format'],
                'itemid' => $form->content['itemid']];
            $data->content = $form->content['text'];
            $data->contentformat = $form->content['format'];
        } else {
            $data->files = $form->files;
        }
        $outlets = array_values(array_filter((array) ($form->outlets ?? [])));
        if ($outlets) {
            self::sync_all();
            $conditions = array_map(fn($o) => ['type' => 'group', 'id' => self::group_for($course->id, $o)], $outlets);
            $data->availability = json_encode(['op' => '|', 'c' => $conditions, 'show' => false]);
        } else {
            $data->availability = null;
        }
        // update_module() reads the access rules from this field (the one of Moodle's form), not from ->availability.
        $data->availabilityconditionsjson = (string) $data->availability;
        // mod_page saves the pictures of the text from the draft area ($data->page['itemid']).
        update_module($data);
        rebuild_course_cache($course->id, true);
        if (!empty($form->notify)) {
            self::notify(get_fast_modinfo($course)->get_cm($cm->id));
        }
    }

    /**
     * Sends a notification (bell only, never email) about a new memo to its audience.
     *
     * @param cm_info $cm
     * @return int number of people notified
     */
    public static function notify(cm_info $cm): int {
        global $USER;
        $count = 0;
        $url = new \moodle_url('/local/ruangbelajar/memo.php', ['id' => $cm->id]);
        $title = $cm->get_formatted_name(['escape' => false]);
        $current = current_language();
        foreach (self::audience($cm) as $user) {
            if ($user->id == $USER->id) {
                continue;
            }
            // Text in the reader's language.
            $lang = \core_user::get_user($user->id, 'id, lang')->lang ?: $current;
            force_current_language($lang);
            $message = new \core\message\message();
            $message->component = 'local_ruangbelajar';
            $message->name = 'memo';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user->id;
            $message->subject = get_string('memo_notify_subject', 'local_ruangbelajar', $title);
            $message->fullmessage = get_string('memo_notify_body', 'local_ruangbelajar', $title);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('memo_title', 'local_ruangbelajar');
            $message->courseid = $cm->course;
            force_current_language($current);
            if (message_send($message)) {
                $count++;
            }
        }
        return $count;
    }
}
