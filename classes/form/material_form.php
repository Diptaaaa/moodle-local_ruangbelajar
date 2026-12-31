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

use local_ruangbelajar\local\catalog;

/**
 * Simple "Tambah / Edit Materi" form: only the fields an outlet trainer needs for each material type.
 *
 * Custom data: type (video, ebook, link, kuis, tugas), courseid, cmid (0 when adding), context (course or module).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class material_form extends \moodleform {

    /**
     * Editor options for the description.
     *
     * @param \context $context
     * @return array
     */
    public static function editor_options(\context $context): array {
        return ['maxfiles' => 5, 'maxbytes' => 0, 'context' => $context, 'subdirs' => 0, 'noclean' => false];
    }

    /**
     * Form fields.
     */
    protected function definition() {
        $mform = $this->_form;
        $type = $this->_customdata['type'];
        $isnew = empty($this->_customdata['cmid']);

        $mform->addElement('hidden', 'id', $this->_customdata['courseid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'type', $type);
        $mform->setType('type', PARAM_ALPHA);
        $mform->addElement('hidden', 'cmid', $this->_customdata['cmid']);
        $mform->setType('cmid', PARAM_INT);

        $mform->addElement('text', 'name', get_string('form_title', 'local_ruangbelajar'), ['size' => 60]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $mform->addElement('editor', 'introeditor', get_string('form_desc', 'local_ruangbelajar'), ['rows' => 6],
            self::editor_options($this->_customdata['context']));
        $mform->setType('introeditor', PARAM_RAW);
        $mform->addHelpButton('introeditor', 'form_desc', 'local_ruangbelajar');

        switch ($type) {
            case 'video':
                $mform->addElement('text', 'externalurl', get_string('form_youtube', 'local_ruangbelajar'), ['size' => 60,
                    'placeholder' => 'https://www.youtube.com/watch?v=... / https://drive.google.com/file/d/...']);
                $mform->setType('externalurl', PARAM_RAW_TRIMMED);
                $mform->addRule('externalurl', null, 'required', null, 'client');
                break;
            case 'link':
                $mform->addElement('text', 'externalurl', get_string('form_url', 'local_ruangbelajar'), ['size' => 60,
                    'placeholder' => 'https://']);
                $mform->setType('externalurl', PARAM_RAW_TRIMMED);
                $mform->addRule('externalurl', null, 'required', null, 'client');
                break;
            case 'ebook':
                $mform->addElement('filemanager', 'files', get_string('form_pdf', 'local_ruangbelajar'), null,
                    ['subdirs' => 0, 'maxfiles' => 1, 'accepted_types' => ['.pdf']]);
                $mform->addRule('files', null, 'required', null, 'client');
                break;
            case 'kuis':
                $mform->addElement('text', 'timelimit', get_string('form_timelimit', 'local_ruangbelajar'), ['size' => 5]);
                $mform->setType('timelimit', PARAM_INT);
                $mform->setDefault('timelimit', 15);
                $mform->addElement('text', 'gradepass', get_string('form_gradepass', 'local_ruangbelajar'), ['size' => 5]);
                $mform->setType('gradepass', PARAM_FLOAT);
                $mform->setDefault('gradepass', 80);
                $attempts = [0 => get_string('unlimited')] + array_combine(range(1, 5), range(1, 5));
                $mform->addElement('select', 'attempts', get_string('form_attempts', 'local_ruangbelajar'), $attempts);
                $mform->setDefault('attempts', 2);
                $mform->addElement('date_time_selector', 'timeclose', get_string('form_timeclose', 'local_ruangbelajar'),
                    ['optional' => true]);
                $mform->addHelpButton('timeclose', 'form_timeclose', 'local_ruangbelajar');
                $mform->addElement('advcheckbox', 'exammode', get_string('form_exammode', 'local_ruangbelajar'),
                    get_string('form_exammode_desc', 'local_ruangbelajar'), ['class' => 'rb-switch']);
                $mform->addHelpButton('exammode', 'form_exammode', 'local_ruangbelajar');
                $mform->setDefault('exammode', 0);
                $mform->addElement('static', 'quiznote', '', get_string('form_quiznote', 'local_ruangbelajar'));
                break;
            case 'tugas':
                $mform->addElement('date_time_selector', 'duedate', get_string('form_duedate', 'local_ruangbelajar'),
                    ['optional' => true]);
                $mform->setDefault('duedate', strtotime('+7 days 17:00'));
                $mform->addElement('advcheckbox', 'subfile', get_string('form_answer', 'local_ruangbelajar'),
                    get_string('form_subfile', 'local_ruangbelajar'));
                $mform->setDefault('subfile', 1);
                $mform->addElement('advcheckbox', 'subtext', '', get_string('form_subtext', 'local_ruangbelajar'));
                $mform->setDefault('subtext', 1);
                break;
        }

        $mform->addElement('filemanager', 'cover', get_string('form_cover', 'local_ruangbelajar'), null,
            ['subdirs' => 0, 'maxfiles' => 1, 'accepted_types' => ['image']]);
        $mform->addHelpButton('cover', 'form_cover', 'local_ruangbelajar');

        if (in_array($type, ['video', 'ebook'], true)) {
            $mform->addElement('advcheckbox', 'secret', get_string('form_secret', 'local_ruangbelajar'),
                get_string('form_secret_desc', 'local_ruangbelajar'), ['class' => 'rb-switch']);
            $mform->addHelpButton('secret', 'form_secret', 'local_ruangbelajar');
            $mform->setDefault('secret', 0);
        }

        $mform->addElement('advcheckbox', 'required', get_string('form_required', 'local_ruangbelajar'),
            get_string('form_required_desc', 'local_ruangbelajar'), ['class' => 'rb-switch']);
        $mform->setDefault('required', 1);
        $mform->addElement('advcheckbox', 'visible', get_string('form_visible', 'local_ruangbelajar'),
            get_string('form_visible_desc', 'local_ruangbelajar'), ['class' => 'rb-switch']);
        $mform->setDefault('visible', 1);

        $this->add_action_buttons(true, get_string($isnew ? 'form_save_new' : 'form_save', 'local_ruangbelajar'));
    }

    /**
     * Checks per type.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if ($data['type'] === 'video' && !catalog::youtube_id($data['externalurl'] ?? '')
                && !catalog::drive_id($data['externalurl'] ?? '')) {
            $errors['externalurl'] = get_string('form_err_youtube', 'local_ruangbelajar');
        }
        if ($data['type'] === 'link') {
            $url = $data['externalurl'] ?? '';
            if (!preg_match('~^https?://[^\s/$.?#].[^\s]*$~i', $url)) {
                $errors['externalurl'] = get_string('form_err_url', 'local_ruangbelajar');
            }
        }
        if ($data['type'] === 'kuis') {
            if ($data['timelimit'] < 0 || $data['timelimit'] > 600) {
                $errors['timelimit'] = get_string('form_err_timelimit', 'local_ruangbelajar');
            }
            if ($data['gradepass'] < 0 || $data['gradepass'] > 100) {
                $errors['gradepass'] = get_string('form_err_gradepass', 'local_ruangbelajar');
            }
            if (!empty($data['exammode']) && empty($data['timeclose'])) {
                $errors['timeclose'] = get_string('form_err_timeclose', 'local_ruangbelajar');
            }
        }
        if ($data['type'] === 'tugas' && empty($data['subfile']) && empty($data['subtext'])) {
            $errors['subfile'] = get_string('form_err_answer', 'local_ruangbelajar');
        }
        return $errors;
    }
}
