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
 * Restore of the material cover pictures (file area "cover" in each activity context).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Puts the cover picture back on the restored activity.
 */
class restore_local_ruangbelajar_plugin extends restore_local_plugin {

    /**
     * Paths handled in module.xml.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        return [
            new restore_path_element($this->get_namefor('cover'), $this->get_pathfor()),
            new restore_path_element($this->get_namefor('exam'), $this->get_pathfor('/exam')),
            new restore_path_element($this->get_namefor('secret'), $this->get_pathfor('/secret')),
        ];
    }

    /** @var array|null exam mode of the activity in the backup, put back at the end */
    protected $exam = null;

    /** @var bool whether the activity was a secret material in the backup */
    protected $secret = false;

    /**
     * Nothing to store: the element only marks that the activity was backed up with this plugin.
     *
     * @param array|stdClass $data
     */
    public function process_local_ruangbelajar_cover($data) {
    }

    /**
     * Exam mode of the backed-up quiz.
     *
     * @param array|stdClass $data
     */
    public function process_local_ruangbelajar_exam($data) {
        $data = (object) $data;
        $this->exam = ['maxexits' => (int) $data->maxexits];
    }

    /**
     * The backed-up activity was a secret material.
     *
     * @param array|stdClass $data
     */
    public function process_local_ruangbelajar_secret($data) {
        $this->secret = true;
    }

    /**
     * Copy the cover files, and put exam mode and the secret mark back on the new activity, once it exists.
     */
    protected function after_restore_module() {
        global $DB;
        $this->add_related_files('local_ruangbelajar', 'cover', null);
        $cmid = (int) $this->task->get_moduleid();
        if (!$cmid) {
            return;
        }
        if ($this->exam !== null && !$DB->record_exists('local_ruangbelajar_exam', ['cmid' => $cmid])) {
            $DB->insert_record('local_ruangbelajar_exam', (object) ['cmid' => $cmid,
                'maxexits' => $this->exam['maxexits'], 'timemodified' => time()]);
        }
        if ($this->secret && !$DB->record_exists('local_ruangbelajar_secret', ['cmid' => $cmid])) {
            $DB->insert_record('local_ruangbelajar_secret', (object) ['cmid' => $cmid, 'timemodified' => time()]);
        }
        $this->exam = null;
        $this->secret = false;
    }
}
