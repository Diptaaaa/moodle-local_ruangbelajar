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

namespace local_ruangbelajar\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use local_ruangbelajar\local\memo;

/**
 * "Tulis memo": text (with pictures) or a PDF / picture file, for everybody or for some outlets.
 *
 * Custom data: context (system context for the editor drafts), outlets (names).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class memo_form extends \moodleform {

    /**
     * Form fields.
     */
    protected function definition() {
        $mform = $this->_form;
        $str = fn(string $key) => get_string($key, 'local_ruangbelajar');

        $mform->addElement('text', 'name', $str('memo_f_name'), ['maxlength' => 200, 'size' => 60]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');

        $editing = !empty($this->_customdata['editing']);
        if ($editing) {
            // A memo keeps its form (text or file) when it is changed.
            $mform->addElement('hidden', 'kind');
            $mform->setType('kind', PARAM_ALPHA);
        } else {
            $mform->addElement('select', 'kind', $str('memo_f_kind'), ['text' => $str('memo_kind_text'),
                'file' => $str('memo_kind_file')]);
            $mform->setDefault('kind', 'text');
        }

        $mform->addElement('editor', 'content', $str('memo_f_content'), ['rows' => 12],
            ['maxfiles' => 20, 'maxbytes' => 0, 'context' => $this->_customdata['context'], 'subdirs' => 0,
             'accepted_types' => ['image']]);
        $mform->setType('content', PARAM_RAW);
        $mform->hideIf('content', 'kind', 'eq', 'file');

        $mform->addElement('filemanager', 'files', $str('memo_f_file'), null,
            ['subdirs' => 0, 'maxfiles' => 1, 'accepted_types' => memo::FILETYPES]);
        $mform->addHelpButton('files', 'memo_f_file', 'local_ruangbelajar');
        $mform->hideIf('files', 'kind', 'eq', 'text');

        $outlets = array_combine($this->_customdata['outlets'], $this->_customdata['outlets']);
        $mform->addElement('autocomplete', 'outlets', $str('memo_f_outlets'), $outlets,
            ['multiple' => true, 'noselectionstring' => $str('memo_f_outlets_all')]);
        $mform->addHelpButton('outlets', 'memo_f_outlets', 'local_ruangbelajar');

        $mform->addElement('advcheckbox', 'notify', $str('memo_f_notify'),
            $str($editing ? 'memo_f_notify_again' : 'memo_f_notify_desc'));
        $mform->setDefault('notify', $editing ? 0 : 1);

        $this->add_action_buttons(true, $str($editing ? 'memo_f_save' : 'memo_f_submit'));
    }

    /**
     * Text memos need text, file memos a file.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (trim($data['name']) === '') {
            $errors['name'] = get_string('required');
        }
        if ($data['kind'] === 'text') {
            $text = $data['content']['text'] ?? '';
            if (trim(html_to_text($text, 0, false)) === '' && !preg_match('/<img/i', $text)) {
                $errors['content'] = get_string('memo_err_content', 'local_ruangbelajar');
            }
        } else if (!self::draft_count((int) ($data['files'] ?? 0))) {
            $errors['files'] = get_string('memo_err_file', 'local_ruangbelajar');
        }
        return $errors;
    }

    /**
     * Number of files in a draft area of the current user.
     *
     * @param int $draftitemid
     * @return int
     */
    protected static function draft_count(int $draftitemid): int {
        global $USER;
        if (!$draftitemid) {
            return 0;
        }
        $context = \context_user::instance($USER->id);
        return count(get_file_storage()->get_area_files($context->id, 'user', 'draft', $draftitemid, 'id', false));
    }
}
