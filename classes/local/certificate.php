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

use stdClass;

/**
 * Certificate of a category (course): earned when every material of the course is done
 * (a quiz counts only when it is passed, so an essay must be graded first).
 *
 * The first time a learner has everything done and nothing of theirs is still waiting for the trainer (an essay or
 * an assignment submission without a grade), the certificate is recorded in local_ruangbelajar_cert with its number,
 * branch and final grade. From then on it stays issued, even when materials are added later, and it can be checked
 * on the public verification page (QR code on the PDF). Its final grade follows the gradebook: when a grade changes
 * later (regraded, a late assignment grade), the certificate shows the new course total.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class certificate {

    /** Table of issued certificates. */
    public const TABLE = 'local_ruangbelajar_cert';

    /** @var bool no notifications while old certificates are recorded (issue_all, used once by the upgrade) */
    protected static $quiet = false;

    /**
     * Certificate state for one course.
     *
     * @param stdClass $course
     * @param array $grouped materials from catalog::get_materials() for the same user
     * @param int $userid
     * @return array [earned, done, total, issued timestamp or 0, number]
     */
    public static function status(stdClass $course, array $grouped, int $userid): array {
        [$done, $total] = catalog::progress($grouped);
        $record = self::get_record((int) $course->id, $userid);
        if (!$record && $total > 0 && $done === $total) {
            $record = self::issue($course, $userid);
        }
        if ($record) {
            return [true, $done, $total, (int) $record->timeissued, $record->code];
        }
        return [false, $done, $total, 0, self::number($course, $userid)];
    }

    /**
     * The issued certificate of a learner in a course.
     *
     * @param int $courseid
     * @param int $userid
     * @return stdClass|null
     */
    public static function get_record(int $courseid, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['courseid' => $courseid, 'userid' => $userid]) ?: null;
    }

    /**
     * Issued certificate by its number (case and spaces ignored).
     *
     * @param string $code
     * @return stdClass|null
     */
    public static function find_by_code(string $code): ?stdClass {
        global $DB;
        $code = \core_text::strtoupper(preg_replace('/\s+/', '', $code));
        if ($code === '') {
            return null;
        }
        return $DB->get_record(self::TABLE, ['code' => $code]) ?: null;
    }

    /**
     * Materials done / total for any user, and when the last one was completed.
     *
     * @param stdClass $course
     * @param int $userid
     * @return array [done, total, last completion time]
     */
    public static function evaluate(stdClass $course, int $userid): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $modinfo = get_fast_modinfo($course, $userid);
        $completion = new \completion_info($course);
        $done = 0;
        $total = 0;
        $donecmids = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!$cm->uservisible || !$cm->has_view() || $cm->deletioninprogress || !catalog::is_material($cm)
                    || !$completion->is_enabled($cm)) {
                continue;
            }
            $total++;
            $state = (int) $completion->get_data($cm, false, $userid)->completionstate;
            if (in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS])) {
                $done++;
                $donecmids[] = $cm->id;
            }
        }
        $last = 0;
        if ($donecmids) {
            [$insql, $params] = $DB->get_in_or_equal($donecmids, SQL_PARAMS_NAMED);
            $params['userid'] = $userid;
            $last = (int) $DB->get_field_sql("SELECT MAX(timemodified) FROM {course_modules_completion}
                                               WHERE userid = :userid AND coursemoduleid $insql", $params);
        }
        return [$done, $total, $last];
    }

    /**
     * Record the certificate when the learner has completed everything (does nothing otherwise).
     *
     * @param stdClass $course
     * @param int $userid
     * @return stdClass|null the issued certificate
     */
    public static function issue(stdClass $course, int $userid): ?stdClass {
        global $DB;
        if ($record = self::get_record((int) $course->id, $userid)) {
            return $record;
        }
        if ($course->id == SITEID || memo::is_memo_course((int) $course->id)
                || !is_enrolled(\context_course::instance($course->id), $userid, '', true)) {
            return null;
        }
        [$done, $total, $last] = self::evaluate($course, $userid);
        if (!$total || $done < $total) {
            return null;
        }
        // An assignment counts as done once it is submitted: wait for the trainer's grade, otherwise the certificate
        // would carry a course total in which that work still counts as 0.
        if (self::awaiting_grading((int) $course->id, $userid)) {
            return null;
        }
        $grade = self::final_grade((int) $course->id, $userid);
        $record = (object) [
            'userid' => $userid,
            'courseid' => (int) $course->id,
            'code' => self::number($course, $userid),
            'branch' => \core_text::substr(self::branch_of((int) $course->id, $userid), 0, 100),
            'grade' => $grade === null ? null : round($grade, 2),
            'timeissued' => $last ?: time(),
            'timecreated' => time(),
            // Kept with the certificate, so the check still shows them after the account or class is renamed or
            // deleted.
            'recipient' => \core_text::substr(fullname($DB->get_record('user', ['id' => $userid])), 0, 255),
            'coursename' => \core_text::substr($course->fullname, 0, 255),
        ];
        try {
            $record->id = $DB->insert_record(self::TABLE, $record);
        } catch (\dml_write_exception $e) {
            // Issued at the same moment by another request.
            return self::get_record((int) $course->id, $userid);
        }
        if (!self::$quiet) {
            try {
                notify::certificate($record, $course);
            } catch (\Throwable $e) {
                debugging('Certificate notification not sent: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $record;
    }

    /**
     * Whether some work of the learner in this course still waits for the trainer: a finished quiz attempt with an
     * ungraded essay, or an assignment submission without a (current) grade. Same rules as report::to_grade().
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    public static function awaiting_grading(int $courseid, int $userid): bool {
        global $DB;
        $params = ['courseid' => $courseid, 'userid' => $userid];
        if ($DB->record_exists_sql("SELECT 1
                                      FROM {quiz_attempts} qa
                                      JOIN {quiz} q ON q.id = qa.quiz
                                     WHERE q.course = :courseid AND qa.userid = :userid AND qa.state = 'finished'
                                           AND qa.preview = 0 AND qa.sumgrades IS NULL", $params)) {
            return true;
        }
        return $DB->record_exists_sql("SELECT 1
                                         FROM {assign} a
                                         JOIN {assign_submission} s ON s.assignment = a.id AND s.latest = 1
                                              AND s.status = 'submitted' AND s.userid = :userid
                                    LEFT JOIN {assign_grades} g ON g.assignment = a.id AND g.userid = s.userid
                                              AND g.attemptnumber = s.attemptnumber
                                        WHERE a.course = :courseid AND a.grade <> 0
                                              AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0
                                                   OR g.timemodified < s.timemodified)", $params);
    }

    /**
     * Bring the final grade of an issued certificate in line with the gradebook.
     *
     * @param stdClass $record issued certificate
     * @return bool whether it changed
     */
    public static function refresh_grade(stdClass $record): bool {
        global $DB;
        $grade = self::final_grade((int) $record->courseid, (int) $record->userid);
        $grade = $grade === null ? null : round($grade, 2);
        $old = $record->grade === null ? null : round((float) $record->grade, 2);
        if ($grade === $old) {
            return false;
        }
        $DB->set_field(self::TABLE, 'grade', $grade, ['id' => $record->id]);
        $record->grade = $grade;
        return true;
    }

    /**
     * A grade of the learner changed (activity grade or course total): issue the certificate if it was only waiting
     * for that grade, or update the final grade of the one already issued.
     *
     * @param int $courseid
     * @param int $userid
     */
    public static function grade_changed(int $courseid, int $userid): void {
        static $busy = false;
        // Recomputing the course total fires more grade events: handle only the outer one.
        if ($busy || $courseid == SITEID) {
            return;
        }
        $busy = true;
        try {
            if ($record = self::get_record($courseid, $userid)) {
                self::refresh_grade($record);
            } else {
                self::issue(get_course($courseid), $userid);
            }
        } finally {
            $busy = false;
        }
    }

    /**
     * Branch of a learner in a course: the name of their group, else the "Outlet" profile field.
     *
     * @param int $courseid
     * @param int $userid
     * @return string
     */
    public static function branch_of(int $courseid, int $userid): string {
        global $DB;
        $names = $DB->get_fieldset_sql("SELECT g.name
                                          FROM {groups} g
                                          JOIN {groups_members} gm ON gm.groupid = g.id
                                         WHERE g.courseid = ? AND gm.userid = ?
                                      ORDER BY g.name", [$courseid, $userid]);
        if ($names) {
            return implode(', ', $names);
        }
        return (string) $DB->get_field_sql("SELECT d.data
                                              FROM {user_info_data} d
                                              JOIN {user_info_field} f ON f.id = d.fieldid
                                             WHERE f.shortname = 'outlet' AND d.userid = ?", [$userid]);
    }

    /**
     * Course total of a learner in percent (gradebook), or null when there is nothing graded.
     *
     * @param int $courseid
     * @param int $userid
     * @return float|null
     */
    public static function final_grade(int $courseid, int $userid): ?float {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch_course_item($courseid);
        if (!$item) {
            return null;
        }
        if ($item->needsupdate) {
            grade_regrade_final_grades($courseid);
        }
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        $range = (float) $item->grademax - (float) $item->grademin;
        if (!$grade || $grade->finalgrade === null || $range <= 0) {
            return null;
        }
        return max(0.0, min(100.0, ((float) $grade->finalgrade - (float) $item->grademin) * 100 / $range));
    }

    /**
     * Grade label ("predikat") for a final grade.
     *
     * @param float $grade percent
     * @return string
     */
    public static function predicate(float $grade): string {
        if ($grade >= 90) {
            return get_string('grade_excellent', 'local_ruangbelajar');
        }
        if ($grade >= 80) {
            return get_string('grade_good', 'local_ruangbelajar');
        }
        return get_string('grade_fair', 'local_ruangbelajar');
    }

    /**
     * Public verification page of a certificate.
     *
     * @param string $code
     * @return \moodle_url
     */
    public static function verify_url(string $code): \moodle_url {
        return new \moodle_url('/local/ruangbelajar/verify.php', ['code' => $code]);
    }

    /** Prefix of the certificate numbers (Akademi Contoh). */
    const PREFIX = 'AC';

    /** Wrong certificate numbers one network address may try per hour on the public check page. */
    const VERIFY_FAILS_PER_HOUR = 20;

    /**
     * Cache of failed lookups per network address (db/caches.php: no table, gone after an hour).
     *
     * @return \cache
     */
    protected static function fail_cache(): \cache {
        return \cache::make('local_ruangbelajar', 'verifyfail');

    }

    /**
     * Whether this network address may still look up numbers: only wrong numbers count, and after
     * VERIFY_FAILS_PER_HOUR of them every lookup from the address waits until the hour is over.
     *
     * @param string $ip
     * @return bool
     */
    public static function verify_allowed(string $ip): bool {
        $entry = self::fail_cache()->get(sha1($ip));
        return !$entry || $entry['start'] < time() - HOURSECS || $entry['count'] < self::VERIFY_FAILS_PER_HOUR;
    }

    /**
     * Counts a wrong number from this network address.
     *
     * @param string $ip
     */
    public static function verify_failed(string $ip): void {
        $cache = self::fail_cache();
        $entry = $cache->get(sha1($ip));
        if (!$entry || $entry['start'] < time() - HOURSECS) {
            $entry = ['start' => time(), 'count' => 0];
        }
        $entry['count']++;
        $cache->set(sha1($ip), $entry);
    }
    /**
     * Number of a new certificate, e.g. AC-34-3F9C1A7B ("AC" = Akademi Contoh). The number is saved at issue and
     * looked up as stored, never rebuilt, so certificates stay valid when the prefix changes.
     *
     * @param stdClass $course
     * @param int $userid
     * @return string
     */
    public static function number(stdClass $course, int $userid): string {
        $hash = strtoupper(substr(sha1(get_site_identifier() . '|cert|' . $userid . '|' . $course->id), 0, 8));
        return self::PREFIX . '-' . $course->id . '-' . $hash;
    }

    /**
     * Send the certificate as a PDF (inline to view, or as a download).
     *
     * @param stdClass $user
     * @param stdClass $course
     * @param stdClass $record issued certificate (from issue() / get_record())
     * @param bool $download
     */
    public static function send_pdf(stdClass $user, stdClass $course, stdClass $record, bool $download): void {
        $pdf = self::build_pdf($user, $course, $record);
        $filename = clean_filename('sertifikat-' . \core_text::strtolower($course->shortname) . '-' . $user->id . '.pdf');
        $pdf->Output($filename, $download ? 'D' : 'I');
    }

    /**
     * Signature picture set in the plugin settings, as raw image data.
     *
     * @return string|null
     */
    protected static function signature_image(): ?string {
        $files = get_file_storage()->get_area_files(\context_system::instance()->id, 'local_ruangbelajar', 'certsignature', 0,
            'id', false);
        foreach ($files as $file) {
            if ($file->is_valid_image()) {
                return $file->get_content();
            }
        }
        return null;
    }

    /**
     * Draw the certificate (A4 landscape).
     *
     * @param stdClass $user
     * @param stdClass $course
     * @param stdClass $record issued certificate
     * @return \pdf
     */
    public static function build_pdf(stdClass $user, stdClass $course, stdClass $record): \pdf {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');

        $red = [217, 36, 42];
        $navy = [23, 46, 85];
        $gold = [242, 194, 48];
        $ink = [91, 100, 117];
        $coursename = format_string($course->fullname, true, ['context' => \context_course::instance($course->id), 'escape' => false]);

        // Moodle's pdf class without TCPDF's hidden "Powered by TCPDF" line on the page.
        $pdf = new class('L', 'mm', 'A4') extends \pdf {
            /**
             * Constructor.
             *
             * @param string $orientation
             * @param string $unit
             * @param string $format
             */
            public function __construct($orientation, $unit, $format) {
                parent::__construct($orientation, $unit, $format);
                $this->tcpdflink = false;
            }
        };
        $pdf->SetTitle(get_string('cert_title', 'local_ruangbelajar') . ' - ' . $coursename);
        $pdf->SetAuthor(get_string('cert_issuer', 'local_ruangbelajar'));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetCreator(get_string('cert_issuer', 'local_ruangbelajar'));
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();

        $w = $pdf->getPageWidth();
        $h = $pdf->getPageHeight();

        // Cream paper, navy frame and a thin gold inner line.
        $pdf->Rect(0, 0, $w, $h, 'F', [], [250, 246, 239]);
        $pdf->SetLineStyle(['width' => 2.2, 'color' => $navy]);
        $pdf->Rect(9, 9, $w - 18, $h - 18, 'D');
        $pdf->SetLineStyle(['width' => 0.5, 'color' => $gold]);
        $pdf->Rect(13, 13, $w - 26, $h - 26, 'D');
        // Red band at the top, like the cards in the app.
        $pdf->Rect(9, 9, $w - 18, 5, 'F', [], $red);

        // Logo (PNG: TCPDF cannot read the compact paths of the SVG logo).
        $logo = $CFG->dirroot . '/local/ruangbelajar/pix/cert-logo.png';
        if (is_readable($logo)) {
            $pdf->Image($logo, ($w - 27) / 2, 21, 27, 0, 'PNG');
        }

        $center = function(float $y, string $text, string $font, string $style, float $size, array $colour,
                float $spacing = 0) use ($pdf, $w) {
            $pdf->SetFont($font, $style, $size);
            $pdf->SetTextColor($colour[0], $colour[1], $colour[2]);
            $pdf->setFontSpacing($spacing);
            $pdf->SetXY(25, $y);
            $pdf->Cell($w - 50, 0, $text, 0, 1, 'C');
            $pdf->setFontSpacing(0);
        };

        $center(52, \core_text::strtoupper(get_string('cert_issuer', 'local_ruangbelajar')), 'helvetica', 'B', 10, $red, 0.8);
        $center(60, \core_text::strtoupper(get_string('cert_title', 'local_ruangbelajar')), 'helvetica', 'B', 34, $navy, 1.5);
        $center(80, get_string('cert_givento', 'local_ruangbelajar'), 'helvetica', '', 12, $ink);
        $center(89, fullname($user), 'freeserif', 'BI', 30, $red);
        $pdf->SetDrawColor($gold[0], $gold[1], $gold[2]);
        $pdf->SetLineWidth(0.6);
        $pdf->Line($w / 2 - 70, 104, $w / 2 + 70, 104);
        $center(109, get_string('cert_for', 'local_ruangbelajar'), 'helvetica', '', 12, $ink);
        $center(118, $coursename, 'helvetica', 'B', 18, $navy);

        // Branch and final grade.
        $facts = [];
        if (trim((string) $record->branch) !== '') {
            $facts[] = get_string('cert_branch', 'local_ruangbelajar', $record->branch);
        }
        if ($record->grade !== null) {
            $grade = (float) $record->grade;
            $facts[] = get_string('cert_grade', 'local_ruangbelajar', ['grade' => format_float($grade, 0),
                'label' => self::predicate($grade)]);
        }
        if ($facts) {
            $center(129, implode('   •   ', $facts), 'helvetica', '', 11, $ink);
        }

        // Gold seal with a red ribbon.
        $cx = $w / 2;
        $cy = 160;
        $pdf->Polygon([$cx - 9, $cy + 6, $cx - 3, $cy + 6, $cx - 7, $cy + 26, $cx - 11, $cy + 21], 'F', [], $red);
        $pdf->Polygon([$cx + 3, $cy + 6, $cx + 9, $cy + 6, $cx + 11, $cy + 21, $cx + 7, $cy + 26], 'F', [], $red);
        $pdf->Circle($cx, $cy, 15, 0, 360, 'F', [], $gold);
        $pdf->SetLineStyle(['width' => 0.6, 'color' => [255, 255, 255], 'dash' => '1,1']);
        $pdf->Circle($cx, $cy, 12, 0, 360, 'D');
        $pdf->SetLineStyle(['width' => 0.3, 'color' => $navy, 'dash' => 0]);
        $pdf->SetFont('helvetica', 'B', 13);
        $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
        $pdf->SetXY($cx - 15, $cy - 4);
        $pdf->Cell(30, 8, 'AC', 0, 0, 'C');

        // Left: signature, name and title of the signer (plugin settings), or the training team.
        $signer = trim((string) get_config('local_ruangbelajar', 'certsigner'));
        $signertitle = trim((string) get_config('local_ruangbelajar', 'certsignertitle'));
        if ($image = self::signature_image()) {
            $pdf->Image('@' . $image, 43, 143, 0, 22, '', '', '', true, 300, '', false, false, 0, 'CM');
        }
        $pdf->SetDrawColor($navy[0], $navy[1], $navy[2]);
        $pdf->SetLineWidth(0.3);
        $pdf->Line(30, 168, 110, 168);
        $pdf->SetXY(30, 169.5);
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
        $pdf->Cell(80, 6, $signer !== '' ? $signer : get_string('cert_team', 'local_ruangbelajar'), 0, 2, 'C');
        $pdf->SetFont('helvetica', '', 9.5);
        $pdf->SetTextColor($ink[0], $ink[1], $ink[2]);
        $pdf->Cell(80, 5, $signertitle !== '' ? $signertitle : get_string('cert_issuer', 'local_ruangbelajar'), 0, 0, 'C');

        // Right: date and number, with a QR code to the verification page.
        $qrsize = 27;
        $qrx = $w - 30 - $qrsize;
        $pdf->write2DBarcode(self::verify_url($record->code)->out(false), 'QRCODE,M', $qrx, 146, $qrsize, $qrsize,
            ['border' => false, 'padding' => 0, 'fgcolor' => $navy, 'bgcolor' => false]);
        $textx = $qrx - 74;
        $pdf->SetFont('helvetica', '', 9.5);
        $pdf->SetTextColor($ink[0], $ink[1], $ink[2]);
        $pdf->SetXY($textx, 146);
        $pdf->Cell(70, 5, get_string('cert_date', 'local_ruangbelajar'), 0, 2, 'R');
        $pdf->SetFont('helvetica', 'B', 11.5);
        $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
        $pdf->Cell(70, 6, userdate((int) $record->timeissued, get_string('strftimedate', 'langconfig')), 0, 2, 'R');
        $pdf->SetXY($textx, 159);
        $pdf->SetFont('helvetica', '', 9.5);
        $pdf->SetTextColor($ink[0], $ink[1], $ink[2]);
        $pdf->Cell(70, 5, get_string('cert_number', 'local_ruangbelajar'), 0, 2, 'R');
        $pdf->SetFont('helvetica', 'B', 11.5);
        $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
        $pdf->Cell(70, 6, $record->code, 0, 2, 'R');
        $pdf->SetXY($textx, 172);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor($ink[0], $ink[1], $ink[2]);
        $pdf->Cell(70, 4, get_string('cert_scan', 'local_ruangbelajar'), 0, 0, 'R');
        return $pdf;
    }
}
