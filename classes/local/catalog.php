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
use completion_info;
use context_course;
use context_system;
use core_text;
use moodle_url;
use stdClass;

/**
 * Reads courses ("kategori") and their activities ("materi") and sorts them into material types.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class catalog {
    /** Material types in display order => Font Awesome icon. */
    public const TYPES = [
        'video' => 'fa-circle-play',
        'ebook' => 'fa-file-pdf',
        'link' => 'fa-link',
        'kuis' => 'fa-circle-question',
        'tugas' => 'fa-pen-to-square',
    ];

    /** Activity modules that are always a given type. */
    private const MODTYPES = [
        'quiz' => 'kuis',
        'assign' => 'tugas',
        'lesson' => 'tugas',
        'h5pactivity' => 'tugas',
        'workshop' => 'tugas',
        'book' => 'ebook',
        'page' => 'ebook',
        'folder' => 'ebook',
    ];

    /**
     * Courses shown on the Ruang Belajar page for the current user.
     *
     * Site managers see every course (hidden ones marked); everybody else sees the courses they are enrolled in.
     *
     * @return stdClass[]
     */
    public static function get_courses(): array {
        $syscontext = context_system::instance();
        if (has_capability('moodle/course:view', $syscontext)) {
            $courses = get_courses('all', 'c.sortorder ASC', 'c.*');
            unset($courses[SITEID]);
            if (!has_capability('moodle/course:viewhiddencourses', $syscontext)) {
                $courses = array_filter($courses, fn($c) => $c->visible);
            }
            return array_values(memo::without($courses));
        }
        // The memo class is not a learning class.
        return array_values(memo::without(enrol_get_my_courses('*', 'sortorder ASC')));
    }

    /**
     * Materials of one course the current user can open, grouped by type.
     *
     * @param stdClass $course
     * @return array type => list of material arrays
     */
    public static function get_materials(stdClass $course): array {
        global $DB;

        $modinfo = get_fast_modinfo($course);
        $completion = new completion_info($course);
        $cms = array_filter($modinfo->get_cms(), fn(cm_info $cm) => $cm->uservisible && $cm->has_view()
            && !$cm->deletioninprogress);

        // External URLs of all URL activities in one query.
        $urlids = [];
        foreach ($cms as $cm) {
            if ($cm->modname === 'url') {
                $urlids[] = $cm->instance;
            }
        }
        $urls = $urlids ? $DB->get_records_list('url', 'id', $urlids, '', 'id, externalurl') : [];

        $grouped = array_fill_keys(array_keys(self::TYPES), []);
        foreach ($cms as $cm) {
            $externalurl = ($cm->modname === 'url' && isset($urls[$cm->instance])) ? $urls[$cm->instance]->externalurl : '';
            $file = $cm->modname === 'resource' ? self::main_file($cm) : null;
            $type = self::classify($cm, $externalurl, $file);
            if ($type === null) {
                continue;
            }
            $player = self::player_kind($cm, $externalurl, $file);
            $youtubeid = $externalurl ? self::youtube_id($externalurl) : null;
            $driveid = $externalurl && !$youtubeid ? self::drive_id($externalurl) : null;
            // Cover picture set in Kelola Materi wins; then the YouTube / Google Drive still; then the first picture in the description.
            $thumb = self::cover_image($cm) ?? ($youtubeid ? "https://i.ytimg.com/vi/{$youtubeid}/hqdefault.jpg"
                : ($driveid ? "https://drive.google.com/thumbnail?id={$driveid}&sz=w640" : self::intro_image($cm)));

            $done = false;
            $tracked = (bool) $completion->is_enabled($cm);
            if ($tracked) {
                $state = $completion->get_data($cm, true)->completionstate;
                $done = in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS]);
            }

            $grouped[$type][] = [
                'cmid' => (int) $cm->id,
                'modname' => $cm->modname,
                'instance' => (int) $cm->instance,
                'name' => $cm->get_formatted_name(['escape' => false]),
                'url' => $cm->url ? $cm->url->out(false) : '',
                // Where the learner portal opens this material: our own player/reader, else the activity page.
                'playurl' => $player ? (new moodle_url('/local/ruangbelajar/view.php', ['id' => $cm->id]))->out(false)
                    : ($cm->url ? $cm->url->out(false) : ''),
                'player' => (string) $player,
                'thumb' => $thumb ? (string) $thumb : '',
                'hasthumb' => !empty($thumb),
                'desc' => self::short_description($cm),
                'done' => $done,
                // Materials without completion ("tidak wajib") are optional: they do not count in progress.
                'tracked' => $tracked,
                'optional' => !$tracked,
                'type' => $type,
                'isvideo' => $type === 'video',
                'icon' => self::TYPES[$type],
                'search' => core_text::strtolower($cm->get_formatted_name(['escape' => false])),
            ];
        }
        return $grouped;
    }

    /**
     * One summary per program for the given courses: brand pill, description, and classes finished out of classes
     * joined. Programs follow the order of the course categories (Umum first, then the brands, then leaders).
     *
     * @param stdClass[] $courses
     * @param array $bycourse courseid => grouped materials (from get_materials)
     * @return array categoryid => ['id', 'name', 'desc', 'brand', 'brandname', 'total', 'done', 'percent', 'courses' => []]
     */
    public static function programs(array $courses, array $bycourse): array {
        $programbrands = brands::programs();
        $result = [];
        foreach ($courses as $course) {
            $catid = (int) $course->category;
            if (!isset($result[$catid])) {
                $category = \core_course_category::get($catid, IGNORE_MISSING, true);
                $brand = $programbrands[$catid] ?? '';
                $result[$catid] = [
                    'id' => $catid,
                    'sortorder' => $category ? (int) $category->sortorder : 0,
                    'name' => $category ? $category->get_formatted_name(['escape' => false]) : '',
                    'desc' => $category ? shorten_text(html_to_text(format_text($category->description,
                        $category->descriptionformat, ['context' => $category->get_context()]), 0, false), 90) : '',
                    'brand' => $brand !== '' ? $brand : 'all',
                    'brandname' => $brand !== '' ? brands::LIST[$brand] : get_string('brand_general', 'local_ruangbelajar'),
                    'total' => 0, 'done' => 0, 'percent' => 0, 'courses' => [],
                ];
            }
            [$done, $total] = self::progress($bycourse[$course->id] ?? []);
            $result[$catid]['total']++;
            $result[$catid]['done'] += ($total > 0 && $done >= $total) ? 1 : 0;
            $result[$catid]['courses'][] = $course;
        }
        foreach ($result as &$program) {
            $program['percent'] = $program['total'] ? (int) round(100 * $program['done'] / $program['total']) : 0;
        }
        unset($program);
        uasort($result, fn($a, $b) => $a['sortorder'] <=> $b['sortorder']);
        return $result;
    }
    /**
     * Done / total / percent for a list of grouped materials.
     *
     * @param array $grouped type => materials (from get_materials)
     * @return array [done, total, percent]
     */
    public static function progress(array $grouped): array {
        $total = 0;
        $done = 0;
        foreach ($grouped as $items) {
            foreach ($items as $item) {
                if (isset($item['tracked']) && !$item['tracked']) {
                    continue; // Optional material.
                }
                $total++;
                $done += $item['done'] ? 1 : 0;
            }
        }
        return [$done, $total, $total ? (int) round($done * 100 / $total) : 0];
    }

    /**
     * Assignments the user has not finished yet, and the nearest due date among them.
     *
     * @param array $bycourse courseid => grouped materials
     * @return array [count, nearest due timestamp or 0]
     */
    public static function pending_tasks(array $bycourse): array {
        global $DB;
        $ids = [];
        foreach ($bycourse as $grouped) {
            foreach ($grouped['tugas'] ?? [] as $item) {
                if (!$item['done'] && $item['modname'] === 'assign') {
                    $ids[] = $item['instance'];
                }
            }
        }
        if (!$ids) {
            return [0, 0];
        }
        $dues = $DB->get_fieldset_select('assign', 'duedate', 'id IN (' . implode(',', array_map('intval', $ids)) . ') AND duedate > ?',
            [time()]);
        return [count($ids), $dues ? min($dues) : 0];
    }

    /**
     * Material to continue: the most recently opened one that is not done, else the first unfinished one.
     *
     * @param array $courses course records keyed by id
     * @param array $bycourse courseid => grouped materials
     * @return array|null [course, item]
     */
    public static function continue_item(array $courses, array $bycourse): ?array {
        global $DB, $USER;
        $index = [];
        foreach ($bycourse as $courseid => $grouped) {
            foreach ($grouped as $items) {
                foreach ($items as $item) {
                    $index[$item['cmid']] = [$courseid, $item];
                }
            }
        }
        if (!$index) {
            return null;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($index), SQL_PARAMS_NAMED);
        $params['userid'] = $USER->id;
        $params['level'] = CONTEXT_MODULE;
        $recent = $DB->get_records_sql("SELECT contextinstanceid, MAX(timecreated) AS lastseen
                                          FROM {logstore_standard_log}
                                         WHERE userid = :userid AND contextlevel = :level AND contextinstanceid $insql
                                      GROUP BY contextinstanceid
                                      ORDER BY lastseen DESC", $params, 0, 30);
        foreach ($recent as $cmid => $unused) {
            [$courseid, $item] = $index[$cmid];
            if (!$item['done']) {
                return [$courses[$courseid], $item];
            }
        }
        foreach ($index as [$courseid, $item]) {
            if (!$item['done']) {
                return [$courses[$courseid], $item];
            }
        }
        return null;
    }

    /**
     * Number of materials in a course (what the course card shows as "N Modul").
     *
     * @param stdClass $course
     * @return int
     */
    public static function count_materials(stdClass $course): int {
        return array_sum(array_map('count', self::get_materials($course)));
    }

    /**
     * Material type of an activity, or null when it is not shown (labels, forums, ...).
     *
     * @param cm_info $cm
     * @param string $externalurl URL of a URL activity
     * @param \stored_file|null $file file of a File activity (looked up when not given)
     * @return string|null
     */
    public static function classify(cm_info $cm, string $externalurl = '', ?\stored_file $file = null): ?string {
        if (isset(self::MODTYPES[$cm->modname])) {
            return self::MODTYPES[$cm->modname];
        }
        if ($cm->modname === 'url') {
            return self::youtube_id($externalurl) || self::drive_id($externalurl) ? 'video' : 'link';
        }
        if ($cm->modname === 'resource') {
            $file = $file ?? self::main_file($cm);
            if ($file && str_starts_with($file->get_mimetype(), 'video/')) {
                return 'video';
            }
            return 'ebook';
        }
        return null;
    }

    /**
     * Whether an activity is shown as a material (cheaper than classify(): no file lookup).
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function is_material(cm_info $cm): bool {
        return isset(self::MODTYPES[$cm->modname]) || $cm->modname === 'url' || $cm->modname === 'resource';
    }

    /**
     * How the Ruang Belajar player shows an activity, or null when it opens the normal activity page.
     *
     * @param cm_info $cm
     * @param string $externalurl URL of a URL activity
     * @param \stored_file|null $file file of a File activity
     * @return string|null youtube, drive, videofile, pdf or link
     */
    public static function player_kind(cm_info $cm, string $externalurl, ?\stored_file $file): ?string {
        if ($cm->modname === 'url') {
            if (self::youtube_id($externalurl)) {
                return 'youtube';
            }
            return self::drive_id($externalurl) ? 'drive' : 'link';
        }
        if ($cm->modname === 'resource' && $file) {
            $mime = $file->get_mimetype();
            if ($mime === 'application/pdf') {
                return 'pdf';
            }
            if (in_array($mime, ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime'])) {
                return 'videofile';
            }
        }
        return null;
    }

    /**
     * The file of a File (resource) activity.
     *
     * @param cm_info $cm
     * @return \stored_file|null
     */
    public static function resource_file(cm_info $cm): ?\stored_file {
        return self::main_file($cm);
    }

    /**
     * All materials of a course in display order (by type, then course order).
     *
     * @param array $grouped type => materials (from get_materials)
     * @return array
     */
    public static function flatten(array $grouped): array {
        $all = [];
        foreach ($grouped as $items) {
            foreach ($items as $item) {
                $all[] = $item;
            }
        }
        return $all;
    }

    /**
     * YouTube video id of a URL, if it is a YouTube link.
     *
     * @param string $url
     * @return string|null
     */
    public static function youtube_id(string $url): ?string {
        $pattern = '~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~i';
        return preg_match($pattern, $url, $m) ? $m[1] : null;
    }

    /**
     * Google Drive file id of a URL, if it is a link to one file (not a folder) on Google Drive.
     *
     * @param string $url
     * @return string|null
     */
    public static function drive_id(string $url): ?string {
        $pattern = '~(?:drive|docs)\.google\.com/(?:file/d/|open\?(?:.*&)?id=|uc\?(?:.*&)?id=)([A-Za-z0-9_-]{20,})~i';
        return preg_match($pattern, $url, $m) ? $m[1] : null;
    }

    /**
     * The file of a File (resource) activity.
     *
     * @param cm_info $cm
     * @return \stored_file|null
     */
    private static function main_file(cm_info $cm): ?\stored_file {
        $fs = get_file_storage();
        $files = $fs->get_area_files($cm->context->id, 'mod_resource', 'content', 0, 'sortorder DESC, id ASC', false);
        return $files ? reset($files) : null;
    }

    /**
     * Cover picture uploaded in Kelola Materi.
     *
     * @param cm_info $cm
     * @return moodle_url|null
     */
    private static function cover_image(cm_info $cm): ?moodle_url {
        $files = get_file_storage()->get_area_files($cm->context->id, 'local_ruangbelajar', 'cover', 0, 'id', false);
        foreach ($files as $file) {
            if ($file->is_valid_image()) {
                return moodle_url::make_pluginfile_url($file->get_contextid(), 'local_ruangbelajar', 'cover', 0,
                    $file->get_filepath(), $file->get_filename());
            }
        }
        return null;
    }

    /**
     * First picture in the activity description, used as the card picture.
     *
     * @param cm_info $cm
     * @return moodle_url|null
     */
    private static function intro_image(cm_info $cm): ?moodle_url {
        $fs = get_file_storage();
        $files = $fs->get_area_files($cm->context->id, 'mod_' . $cm->modname, 'intro', false, 'sortorder DESC, id ASC', false);
        foreach ($files as $file) {
            if ($file->is_valid_image()) {
                return moodle_url::make_pluginfile_url($file->get_contextid(), $file->get_component(), $file->get_filearea(),
                    null, $file->get_filepath(), $file->get_filename());
            }
        }
        return null;
    }

    /**
     * One line under the card title: the description, or else the section name.
     *
     * @param cm_info $cm
     * @return string
     */
    private static function short_description(cm_info $cm): string {
        global $DB;
        $intro = '';
        if (plugin_supports('mod', $cm->modname, FEATURE_MOD_INTRO, true)) {
            $intro = (string) $DB->get_field($cm->modname, 'intro', ['id' => $cm->instance]);
        }
        $html = format_text($intro, FORMAT_HTML, ['context' => $cm->context, 'noclean' => false]);
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('</p>', '</p> ', $html)),
            ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '') {
            // get_section_name() is already HTML-escaped and the template escapes again ("Kuis &amp; Tugas").
            $text = html_entity_decode(get_section_name($cm->get_course(), $cm->sectionnum), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return shorten_text($text, 70);
    }

    /**
     * Whether the user can manage the materials of a course.
     *
     * @param stdClass $course
     * @return bool
     */
    public static function can_manage(stdClass $course): bool {
        return has_capability('moodle/course:manageactivities', context_course::instance($course->id));
    }

    /**
     * The "Learner view | Moodle page" switch for a course, or '' for people who cannot manage it.
     *
     * @param stdClass $course
     * @param string $active 'learner' (Ruang Belajar page) or 'moodle' (Moodle course page)
     * @return string HTML
     */
    public static function view_switch(stdClass $course, string $active): string {
        global $OUTPUT;
        if ($course->id == SITEID || !self::can_manage($course)) {
            return '';
        }
        return $OUTPUT->render_from_template('local_ruangbelajar/viewswitch', [
            'learnerurl' => (new \moodle_url('/local/ruangbelajar/course.php', ['id' => $course->id]))->out(false),
            'moodleurl' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'learneractive' => $active === 'learner',
            'moodleactive' => $active === 'moodle',
        ]);
    }
}
