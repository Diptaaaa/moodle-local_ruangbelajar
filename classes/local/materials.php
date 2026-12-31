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
use context_module;
use stdClass;

/**
 * "Kelola Materi": create and update materials with Moodle's own course module API (create_module / update_module),
 * so events, caches, calendar, grades and completion behave exactly as with the normal activity forms.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class materials {

    /** Material type => activity module. */
    public const MODULES = [
        'video' => 'url',
        'ebook' => 'resource',
        'link' => 'url',
        'kuis' => 'quiz',
        'tugas' => 'assign',
    ];

    /** Material types edited with the simple form (quiz and assignment use Moodle's full settings page). */
    public const SIMPLE_EDIT = ['video', 'ebook', 'link'];

    /** Words in a section name that tell which materials belong there. */
    private const SECTION_WORDS = [
        'video' => ['video'],
        'ebook' => ['bacaan', 'ebook', 'modul'],
        'link' => ['link', 'referensi'],
        'kuis' => ['kuis', 'quiz'],
        'tugas' => ['tugas', 'kuis'],
    ];

    /** Names of the four sections of a class, in order (Kelola Materi puts each material type in its section). */
    public const SECTION_NAMES = ['section_video', 'section_reading', 'section_links', 'section_quizzes'];

    /**
     * Gives a new class its four sections (Video, Materi Bacaan, Link Referensi, Kuis & Tugas): sections that are still
     * unnamed and empty get the name, missing ones are added. Named sections and sections with materials are left alone.
     *
     * @param stdClass $course
     * @return int sections named or added
     */
    public static function name_sections(stdClass $course): int {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $changed = 0;
        foreach (self::SECTION_NAMES as $i => $key) {
            $number = $i + 1;
            $modinfo = get_fast_modinfo($course);
            $section = $modinfo->get_section_info($number);
            if (!$section) {
                $section = course_create_section($course, $number);
            } else if ((string) $section->name !== '' || !empty($modinfo->sections[$number])) {
                continue;
            }
            course_update_section($course, $section, ['name' => get_string($key, 'local_ruangbelajar')]);
            $changed++;
        }
        return $changed;
    }

    /**
     * Section number for a new material: where materials of the same type already are, else a section whose
     * name fits (Video, Materi Bacaan, Link Referensi, Kuis & Tugas), else the last section.
     *
     * @param stdClass $course
     * @param string $type
     * @return int
     */
    public static function section_for(stdClass $course, string $type): int {
        $modinfo = get_fast_modinfo($course);
        foreach ($modinfo->get_section_info_all() as $section) {
            foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                if (!$cm->deletioninprogress && self::type_of($cm) === $type) {
                    return (int) $section->section;
                }
            }
        }
        $last = 0;
        foreach ($modinfo->get_section_info_all() as $section) {
            if ($section->component) {
                continue; // Delegated sections (subsections) are not normal topics.
            }
            $name = \core_text::strtolower(get_section_name($course, $section));
            foreach (self::SECTION_WORDS[$type] as $word) {
                if ($section->section > 0 && str_contains($name, $word)) {
                    return (int) $section->section;
                }
            }
            $last = (int) $section->section;
        }
        return $last;
    }

    /**
     * Material type of a course module (null for labels, forums...).
     *
     * @param cm_info $cm
     * @return string|null
     */
    public static function type_of(cm_info $cm): ?string {
        global $DB;
        $externalurl = $cm->modname === 'url' ? (string) $DB->get_field('url', 'externalurl', ['id' => $cm->instance]) : '';
        return catalog::classify($cm, $externalurl);
    }

    /**
     * Show or hide a material (Kelola Materi switch; also used by the AJAX service).
     *
     * @param cm_info $cm
     * @param bool $visible
     */
    public static function set_visible(cm_info $cm, bool $visible): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        set_coursemodule_visible($cm->id, $visible ? 1 : 0);
        \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('', $cm->id))->trigger();
        rebuild_course_cache($cm->course, true);
    }

    /**
     * Move a material one place up or down among the materials of its section.
     *
     * @param cm_info $cm
     * @param string $direction 'up' or 'down'
     * @return bool whether it moved (false at the top / bottom of its section)
     */
    public static function move(cm_info $cm, string $direction): bool {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $modinfo = $cm->get_modinfo();
        $section = $modinfo->get_section_info($cm->sectionnum);
        $siblings = [];
        foreach ($modinfo->sections[$cm->sectionnum] ?? [] as $id) {
            $other = $modinfo->get_cm($id);
            if (!$other->deletioninprogress && self::type_of($other) !== null) {
                $siblings[] = $other;
            }
        }
        $pos = array_search($cm->id, array_map(fn($c) => $c->id, $siblings));
        $moved = false;
        if ($pos !== false) {
            if ($direction === 'up' && $pos > 0) {
                moveto_module($cm, $section, $siblings[$pos - 1]);
                $moved = true;
            } else if ($direction === 'down' && $pos < count($siblings) - 1) {
                moveto_module($siblings[$pos + 1], $section, $cm);
                $moved = true;
            }
        }
        rebuild_course_cache($cm->course, true);
        return $moved;
    }

    /**
     * Create a material from the "Tambah Materi" form.
     *
     * @param stdClass $course
     * @param string $type
     * @param stdClass $form data from material_form
     * @return stdClass moduleinfo with coursemodule (cmid)
     */
    public static function create(stdClass $course, string $type, stdClass $form): stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');

        $modname = self::MODULES[$type];
        require_once($CFG->dirroot . '/mod/' . $modname . '/lib.php');
        $section = self::section_for($course, $type);
        [, , , , $data] = prepare_new_moduleinfo_data($course, $modname, $section);

        $data->name = trim($form->name);
        $data->introeditor = $form->introeditor;
        $data->showdescription = 0;
        $data->visible = !empty($form->visible) ? 1 : 0;
        $data->visibleoncoursepage = 1;
        $data->cmidnumber = '';
        $data->availability = null;
        self::apply_type_fields($data, $type, $form, true);
        self::apply_completion($data, $type, !empty($form->required), $course);

        $moduleinfo = create_module($data);
        self::save_cover($form, (int) $moduleinfo->coursemodule);
        return $moduleinfo;
    }

    /**
     * Update a video, ebook or link material from the simple form.
     *
     * @param cm_info $cm
     * @param string $type
     * @param stdClass $form
     */
    public static function update(cm_info $cm, string $type, stdClass $form): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');

        $course = $cm->get_course();
        [, , , $data] = get_moduleinfo_data($cm->get_course_module_record(), $course);

        $data->name = trim($form->name);
        $data->introeditor = $form->introeditor;
        $data->visible = !empty($form->visible) ? 1 : 0;
        self::apply_type_fields($data, $type, $form, false);

        $required = !empty($form->required);
        if ($required !== ($cm->completion != COMPLETION_TRACKING_NONE)) {
            // Changing whether the material is required resets its completion data, as Moodle's form does.
            $data->completionunlocked = 1;
            self::apply_completion($data, $type, $required, $course);
        }
        update_module($data);
        self::save_cover($form, (int) $cm->id);
    }

    /**
     * Module-specific fields.
     *
     * @param stdClass $data moduleinfo
     * @param string $type
     * @param stdClass $form
     * @param bool $new
     */
    private static function apply_type_fields(stdClass $data, string $type, stdClass $form, bool $new): void {
        switch ($type) {
            case 'video':
            case 'link':
                $data->externalurl = trim($form->externalurl);
                // YouTube is embedded in the LMS; other links open in a new window.
                $data->display = $type === 'video' ? RESOURCELIB_DISPLAY_EMBED : RESOURCELIB_DISPLAY_NEW;
                $data->printintro = 1;
                $data->popupwidth = 620;
                $data->popupheight = 450;
                break;
            case 'ebook':
                $data->files = $form->files;
                $data->display = RESOURCELIB_DISPLAY_EMBED;
                $data->printintro = 1;
                $data->showsize = 1;
                $data->showtype = 1;
                $data->showdate = 0;
                $data->filterfiles = 0;
                $data->popupwidth = 620;
                $data->popupheight = 450;
                if ($new) {
                    $data->revision = 1;
                }
                break;
            case 'kuis':
                $defaults = [
                    'timeopen' => 0, 'timeclose' => 0, 'preferredbehaviour' => 'deferredfeedback',
                    'attemptonlast' => 0, 'grademethod' => QUIZ_GRADEHIGHEST, 'decimalpoints' => 2,
                    'questiondecimalpoints' => -1, 'questionsperpage' => 1, 'navmethod' => 'free',
                    'shuffleanswers' => 1, 'sumgrades' => 0, 'grade' => 100, 'overduehandling' => 'autosubmit',
                    'graceperiod' => 0, 'quizpassword' => '', 'subnet' => '', 'browsersecurity' => '-',
                    'delay1' => 0, 'delay2' => 0, 'showuserpicture' => 0, 'showblocks' => 0,
                    'canredoquestions' => 0, 'allowofflineattempts' => 0, 'completionminattempts' => 0,
                    'completionattemptsexhausted' => 0, 'precreateattempts' => 0,
                ];
                foreach ($defaults as $key => $value) {
                    $data->$key = $value;
                }
                // Review: everything visible right after the attempt and later (result screen and "Pembahasan").
                foreach (['attempt', 'correctness', 'maxmarks', 'marks', 'specificfeedback', 'generalfeedback',
                        'rightanswer', 'overallfeedback'] as $what) {
                    foreach (['during', 'immediately', 'open', 'closed'] as $when) {
                        $data->{$what . $when} = $when === 'during' && in_array($what, ['rightanswer', 'overallfeedback'])
                            ? 0 : 1;
                    }
                }
                $data->timelimit = max(0, (int) $form->timelimit) * MINSECS;
                $data->attempts = (int) $form->attempts;
                $data->gradepass = (float) $form->gradepass;
                // Closing date: needed in exam mode so the review opens and abandoned attempts end.
                $data->timeclose = (int) ($form->timeclose ?? 0);
                break;
            case 'tugas':
                $data->alwaysshowdescription = 1;
                // Sent at once with "Simpan": no draft that the crew forgets to hand in.
                $data->submissiondrafts = 0;
                $data->requiresubmissionstatement = 0;
                $data->sendnotifications = 0;
                $data->sendlatenotifications = 0;
                $data->sendstudentnotifications = 1;
                $data->duedate = (int) ($form->duedate ?? 0);
                $data->allowsubmissionsfromdate = 0;
                $data->cutoffdate = 0;
                $data->gradingduedate = 0;
                $data->grade = 100;
                $data->teamsubmission = 0;
                $data->requireallteammemberssubmit = 0;
                $data->teamsubmissiongroupingid = 0;
                $data->blindmarking = 0;
                $data->attemptreopenmethod = 'untilpass';
                $data->maxattempts = 1;
                $data->markingworkflow = 0;
                $data->markingallocation = 0;
                $data->activityformat = 0;
                $data->timelimit = 0;
                $data->submissionattachments = 0;
                $data->preventsubmissionnotingroup = 0;
                $data->assignsubmission_file_enabled = !empty($form->subfile) ? 1 : 0;
                $data->assignsubmission_file_maxfiles = 4;
                $data->assignsubmission_file_maxsizebytes = 0;
                $data->assignsubmission_file_filetypes = '';
                $data->assignsubmission_onlinetext_enabled = !empty($form->subtext) ? 1 : 0;
                $data->assignsubmission_onlinetext_wordlimit_enabled = 0;
                $data->assignsubmission_onlinetext_wordlimit = 0;
                $data->assignfeedback_comments_enabled = 1;
                $data->assignfeedback_comments_commentinline = 0;
                break;
        }
    }

    /**
     * "Wajib diselesaikan": completion that fits the material type.
     *
     * @param stdClass $data moduleinfo
     * @param string $type
     * @param bool $required
     * @param stdClass $course
     */
    private static function apply_completion(stdClass $data, string $type, bool $required, stdClass $course): void {
        $data->completionview = 0;
        $data->completionexpected = 0;
        $data->completionusegrade = 0;
        $data->completionpassgrade = 0;
        $data->completionsubmit = 0;
        if (!$required || empty($course->enablecompletion)) {
            $data->completion = COMPLETION_TRACKING_NONE;
            return;
        }
        if ($type === 'kuis') {
            // Done when the learner reaches the pass mark (or simply gets a grade if no pass mark is set).
            $data->completion = COMPLETION_TRACKING_AUTOMATIC;
            $data->completionusegrade = 1;
            $data->completionpassgrade = !empty($data->gradepass) ? 1 : 0;
        } else if ($type === 'tugas') {
            $data->completion = COMPLETION_TRACKING_AUTOMATIC;
            $data->completionsubmit = 1;
        } else {
            $data->completion = COMPLETION_TRACKING_MANUAL;
        }
    }

    /**
     * Save the optional cover picture (shown on the material card).
     *
     * @param stdClass $form
     * @param int $cmid
     */
    private static function save_cover(stdClass $form, int $cmid): void {
        if (isset($form->cover)) {
            file_save_draft_area_files($form->cover, context_module::instance($cmid)->id, 'local_ruangbelajar', 'cover', 0,
                ['subdirs' => 0, 'maxfiles' => 1]);
        }
    }

    /**
     * Learners who completed the material and learners in the course.
     *
     * @param \context_course $context
     * @param int[] $cmids
     * @return array [cmid => done count, total learners]
     */
    public static function completion_counts(\context_course $context, array $cmids): array {
        global $DB;
        [$esql, $params] = get_enrolled_sql($context, 'moodle/course:isincompletionreports', 0, true);
        $total = (int) $DB->count_records_sql("SELECT COUNT(1) FROM ($esql) je", $params);
        if (!$cmids) {
            return [[], $total];
        }
        [$insql, $inparams] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'cm');
        $params += $inparams + ['c1' => COMPLETION_COMPLETE, 'c2' => COMPLETION_COMPLETE_PASS];
        $counts = $DB->get_records_sql_menu("SELECT cmc.coursemoduleid, COUNT(1)
                                               FROM {course_modules_completion} cmc
                                               JOIN ($esql) je ON je.id = cmc.userid
                                              WHERE cmc.coursemoduleid $insql AND cmc.completionstate IN (:c1, :c2)
                                           GROUP BY cmc.coursemoduleid", $params);
        return [array_map('intval', $counts), $total];
    }
}
