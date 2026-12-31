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
use moodle_url;

/**
 * Shield on secret materials: the content is covered as soon as the page is left (other app, screen off,
 * snipping tool, PrtScn), printing / saving / copying is blocked, and these events are logged for the trainers.
 *
 * A web page cannot block the screenshot buttons of a phone; together with the watermark this makes leaks harder
 * and traceable.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shield {
    /** Event log table. */
    const LOG = 'local_ruangbelajar_shieldlog';

    /** Events the browser may report. */
    const EVENTS = ['leave', 'printscreen', 'print', 'save', 'copy'];

    /** Most events kept per person and material per day (protects the table from a runaway script). */
    const MAXPERDAY = 300;

    /**
     * Adds the shield to the current page (Ruang Belajar player of a secret material).
     *
     * @param int $cmid
     */
    public static function add_to_page(int $cmid): void {
        global $PAGE;
        $PAGE->add_body_class('rb-shield-on');
        $str = fn(string $k) => get_string('shield_' . $k, 'local_ruangbelajar');
        $PAGE->requires->js_call_amd('local_ruangbelajar/shield', 'init', [[
            'cmid' => $cmid,
            'endpoint' => (new moodle_url('/local/ruangbelajar/shieldlog.php'))->out(false),
            'sesskey' => sesskey(),
            'strings' => ['title' => $str('title'), 'body' => $str('body'), 'resume' => $str('resume'),
                'blocked' => $str('blocked')],
        ]]);
    }

    /**
     * Records an event of the current user on a secret material.
     *
     * @param int $cmid
     * @param int $userid
     * @param string $event
     * @return bool whether it was recorded
     */
    public static function log(int $cmid, int $userid, string $event): bool {
        global $DB;
        if (!in_array($event, self::EVENTS, true)) {
            return false;
        }
        $today = $DB->count_records_select(self::LOG, 'cmid = ? AND userid = ? AND timecreated > ?',
            [$cmid, $userid, time() - DAYSECS]);
        if ($today >= self::MAXPERDAY) {
            return false;
        }
        // PrtScn / print / save: alert the trainers and the SPV / head, at most once per person and material per hour.
        $serious = ['printscreen', 'print', 'save'];
        [$insql, $params] = $DB->get_in_or_equal($serious);
        $alerted = in_array($event, $serious, true) && $DB->record_exists_select(self::LOG,
            "cmid = ? AND userid = ? AND timecreated > ? AND event $insql", array_merge([$cmid, $userid, time() - HOURSECS],
            $params));
        $DB->insert_record(self::LOG, (object) ['cmid' => $cmid, 'userid' => $userid, 'event' => $event,
            'timecreated' => time()]);
        if (in_array($event, $serious, true) && !$alerted) {
            try {
                notify::shield($cmid, $userid, $event);
            } catch (\Throwable $e) {
                debugging('Shield notification not sent: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return true;
    }

    /**
     * Secret materials of some courses, with how many people triggered the shield and how often.
     *
     * @param \stdClass[] $courses
     * @param string[]|null $outlets null = all
     * @return array rows: cmid, name, coursename, people, events, printscreen
     */
    public static function materials(array $courses, ?array $outlets): array {
        $rows = [];
        foreach ($courses as $course) {
            $modinfo = get_fast_modinfo($course);
            $cms = array_filter($modinfo->get_cms(), fn(cm_info $cm) => !$cm->deletioninprogress);
            $secret = watermark::secret_ids(array_keys($cms));
            foreach ($secret as $cmid) {
                $cm = $cms[$cmid];
                $people = self::report($cm, $outlets);
                $rows[] = [
                    'cmid' => (int) $cmid,
                    'name' => $cm->get_formatted_name(['escape' => false]),
                    'coursename' => format_string($course->fullname, true, ['escape' => false,
                        'context' => \context_course::instance($course->id)]),
                    'people' => count($people),
                    'events' => array_sum(array_column($people, 'total')),
                    'printscreen' => array_sum(array_column($people, 'printscreen')),
                ];
            }
        }
        return $rows;
    }

    /**
     * People who triggered the shield on one material: counts per event and the last time.
     *
     * @param cm_info $cm
     * @param string[]|null $outlets null = all
     * @return array rows: userid, name, nik, outlet, leave, printscreen, print, save, copy, total, last
     */
    public static function report(cm_info $cm, ?array $outlets): array {
        global $DB;
        $rs = $DB->get_recordset_sql("SELECT " . $DB->sql_concat('userid', "'-'", 'event') . " AS k, userid, event,
                                             COUNT(1) AS n, MAX(timecreated) AS last
                                        FROM {" . self::LOG . "}
                                       WHERE cmid = ?
                                    GROUP BY userid, event", [$cm->id]);
        $counts = [];
        foreach ($rs as $r) {
            $counts[$r->userid][$r->event] = (int) $r->n;
            $counts[$r->userid]['last'] = max($counts[$r->userid]['last'] ?? 0, (int) $r->last);
        }
        $rs->close();
        if (!$counts) {
            return [];
        }
        $branch = [];
        foreach (report::learners([(int) $cm->course]) as $l) {
            $branch[$l->userid] = $l->branch;
        }
        $users = $DB->get_records_list('user', 'id', array_keys($counts), '',
            'id, username, idnumber, deleted, ' . implode(', ', \core_user\fields::get_name_fields()));
        $rows = [];
        foreach ($counts as $userid => $c) {
            $u = $users[$userid] ?? null;
            $outlet = (string) ($branch[$userid] ?? '');
            if (!$u || !empty($u->deleted) || !board::outlet_in($outlet, $outlets)) {
                continue;
            }
            $row = ['userid' => (int) $userid, 'name' => fullname($u), 'nik' => $u->idnumber !== '' ? $u->idnumber : $u->username,
                'outlet' => $outlet, 'last' => $c['last']];
            foreach (self::EVENTS as $event) {
                $row[$event] = $c[$event] ?? 0;
            }
            $row['total'] = array_sum(array_map(fn($e) => $row[$e], self::EVENTS));
            $rows[] = $row;
        }
        usort($rows, fn($a, $b) => [$b['printscreen'] + $b['print'] + $b['save'], $b['total']]
            <=> [$a['printscreen'] + $a['print'] + $a['save'], $a['total']]);
        return $rows;
    }
}
