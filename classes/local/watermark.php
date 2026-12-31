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

use moodle_url;

/**
 * Watermark on learning content (name, NIK, outlet and a running clock), and the "Materi rahasia" flag.
 *
 * A web page cannot stop screenshots or screen recording on a phone; the watermark makes every capture show who
 * opened the material. Secret materials also lose their download buttons and open only in the Ruang Belajar player.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class watermark {
    /** Table of secret materials: one row per course module. */
    const TABLE = 'local_ruangbelajar_secret';

    /** Moodle pages that show learning content and get the watermark. */
    const PAGETYPES = ['mod-page-view', 'mod-resource-view', 'mod-book-view', 'mod-book-print', 'mod-url-view',
        'mod-quiz-attempt', 'mod-quiz-summary', 'mod-quiz-review', 'mod-assign-view', 'mod-label-view'];

    /** @var bool whether the watermark was already added to this page */
    protected static $added = false;

    /**
     * Whether the watermark is switched on for the site.
     *
     * @return bool
     */
    public static function enabled(): bool {
        $value = get_config('local_ruangbelajar', 'watermark');
        return $value === false || (bool) $value;
    }

    /**
     * The identity part of the watermark for the current user: "name · NIK" and the outlet ('' when not shown).
     *
     * @return string[] [name · NIK, outlet]
     */
    public static function identity(): array {
        global $USER, $DB;
        $nik = trim((string) ($USER->idnumber ?? ''));
        $first = fullname($USER) . ' · ' . ($nik !== '' ? $nik : $USER->username);
        $outlet = '';
        $showoutlet = get_config('local_ruangbelajar', 'watermarkoutlet');
        if ($showoutlet === false || $showoutlet) {
            $outlet = trim((string) ($USER->profile['outlet'] ?? $DB->get_field_sql(
                "SELECT d.data FROM {user_info_data} d JOIN {user_info_field} f ON f.id = d.fieldid
                  WHERE f.shortname = 'outlet' AND d.userid = ?", [$USER->id])));
        }
        return [$first, $outlet];
    }
    /**
     * Settings for the watermark script.
     *
     * @param bool $dense closer pattern (secret materials)
     * @param bool $overlay false = only drawn into the PDF reader pages
     * @return array
     */
    public static function config(bool $dense = false, bool $overlay = true): array {
        return [
            'text' => self::identity()[0],
            'text2' => self::identity()[1],
            'timezone' => \core_date::get_user_timezone(),
            'servertime' => time() * 1000,
            'dense' => $dense,
            'overlay' => $overlay,
        ];
    }

    /**
     * Adds the watermark to the current page (once).
     *
     * @param bool $dense closer pattern (secret materials)
     * @param bool $overlay false = only drawn into the PDF reader pages (they already carry it)
     * @return bool whether it was added
     */
    public static function add_to_page(bool $dense = false, bool $overlay = true): bool {
        global $PAGE;
        if (self::$added || !self::enabled() || !isloggedin() || isguestuser()) {
            return false;
        }
        self::$added = true;
        $PAGE->add_body_class('rb-wm-on');
        $PAGE->requires->js_call_amd('local_ruangbelajar/watermark', 'init', [self::config($dense, $overlay)]);
        return true;
    }

    /**
     * Whether a material is marked secret.
     *
     * @param int $cmid
     * @return bool
     */
    public static function is_secret(int $cmid): bool {
        global $DB;
        return $cmid > 0 && $DB->record_exists(self::TABLE, ['cmid' => $cmid]);
    }

    /**
     * Course module ids marked secret among the given ones.
     *
     * @param int[] $cmids
     * @return int[] cmid => cmid
     */
    public static function secret_ids(array $cmids): array {
        global $DB;
        if (!$cmids) {
            return [];
        }
        $ids = $DB->get_fieldset_select(self::TABLE, 'cmid', 'cmid IN (' . implode(',', array_map('intval', $cmids)) . ')');
        return array_combine($ids, $ids) ?: [];
    }

    /**
     * Marks a material secret or not.
     *
     * @param int $cmid
     * @param bool $secret
     */
    public static function set_secret(int $cmid, bool $secret): void {
        global $DB;
        $exists = $DB->get_record(self::TABLE, ['cmid' => $cmid]);
        if ($secret && !$exists) {
            $DB->insert_record(self::TABLE, (object) ['cmid' => $cmid, 'timemodified' => time()]);
        } else if (!$secret && $exists) {
            $DB->delete_records(self::TABLE, ['cmid' => $cmid]);
        }
    }

    /**
     * On a Moodle content page: a secret file or video opens in the Ruang Belajar player instead (no download there);
     * everything else gets the watermark.
     */
    public static function on_page(): void {
        global $PAGE;
        if (!in_array($PAGE->pagetype, self::PAGETYPES, true)) {
            return;
        }
        $cmid = empty($PAGE->cm->id) ? 0 : (int) $PAGE->cm->id;
        $secret = self::is_secret($cmid);
        if ($secret && in_array($PAGE->pagetype, ['mod-resource-view', 'mod-url-view'], true)
                && !has_capability('moodle/course:manageactivities', $PAGE->context) && self::has_player($PAGE->cm)) {
            redirect(new moodle_url('/local/ruangbelajar/view.php', ['id' => $cmid]));
        }
        self::add_to_page($secret);
    }

    /**
     * Whether the Ruang Belajar player shows this File / URL activity itself (PDF, video, YouTube, Google Drive).
     *
     * @param \cm_info $cm
     * @return bool
     */
    protected static function has_player(\cm_info $cm): bool {
        global $DB;
        if ($cm->modname === 'url') {
            $kind = catalog::player_kind($cm, (string) $DB->get_field('url', 'externalurl', ['id' => $cm->instance]), null);
        } else {
            $kind = catalog::player_kind($cm, '', catalog::resource_file($cm));
        }
        return $kind !== null && $kind !== 'link';
    }
}
