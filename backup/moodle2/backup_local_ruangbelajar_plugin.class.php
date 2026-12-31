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
 * Backup of the material cover pictures (file area "cover" in each activity context).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Adds the cover picture of every activity to the course/activity backup.
 */
class backup_local_ruangbelajar_plugin extends backup_local_plugin {

    /**
     * Hooks into module.xml of each activity and annotates its cover file.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();

        $cover = new backup_nested_element($this->get_recommended_name(), null, ['hascover']);
        $plugin->add_child($cover);

        // One row per activity so the element is always written and its files annotated.
        $cover->set_source_array([['hascover' => 1]]);
        $cover->annotate_files('local_ruangbelajar', 'cover', null);

        // Exam mode (with its exit limit) and the "Materi rahasia" mark live in plugin tables keyed by cmid: without
        // them a restored or duplicated quiz kept its strict settings and password but lost its guard.
        $exam = new backup_nested_element('exam', ['id'], ['maxexits']);
        $cover->add_child($exam);
        $exam->set_source_table('local_ruangbelajar_exam', ['cmid' => backup::VAR_MODID]);

        $secret = new backup_nested_element('secret', ['id'], ['timemodified']);
        $cover->add_child($secret);
        $secret->set_source_table('local_ruangbelajar_secret', ['cmid' => backup::VAR_MODID]);

        return $plugin;
    }
}
