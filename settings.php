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
 * Settings of local_ruangbelajar: who signs the certificates.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_ruangbelajar', get_string('pluginname', 'local_ruangbelajar'));
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_heading('local_ruangbelajar/certheading',
        get_string('settings_cert', 'local_ruangbelajar'), get_string('settings_cert_desc', 'local_ruangbelajar')));
    $settings->add(new admin_setting_configtext('local_ruangbelajar/certsigner',
        get_string('settings_signer', 'local_ruangbelajar'), get_string('settings_signer_desc', 'local_ruangbelajar'), '',
        PARAM_TEXT));
    $settings->add(new admin_setting_configtext('local_ruangbelajar/certsignertitle',
        get_string('settings_signertitle', 'local_ruangbelajar'), '', 'PIC/Trainer', PARAM_TEXT));
    $settings->add(new admin_setting_configstoredfile('local_ruangbelajar/certsignature',
        get_string('settings_signature', 'local_ruangbelajar'), get_string('settings_signature_desc', 'local_ruangbelajar'),
        'certsignature', 0, ['maxfiles' => 1, 'accepted_types' => ['.png', '.jpg', '.jpeg']]));

    $settings->add(new admin_setting_heading('local_ruangbelajar/accountsheading',
        get_string('settings_accounts', 'local_ruangbelajar'), get_string('settings_accounts_desc', 'local_ruangbelajar')));
    $settings->add(new admin_setting_configcheckbox('local_ruangbelajar/signupenabled',
        get_string('settings_signupenabled', 'local_ruangbelajar'),
        get_string('settings_signupenabled_desc', 'local_ruangbelajar'), 1));
    $positions = new admin_setting_configtextarea('local_ruangbelajar/positions',
        get_string('settings_positions', 'local_ruangbelajar'), get_string('settings_positions_desc', 'local_ruangbelajar'),
        \local_ruangbelajar\local\accounts::default_positions(), PARAM_TEXT, 40, 8);
    // A class method, not the function in lib.php: Moodle skips a callback it cannot call, and lib.php is not always
    // loaded when the settings are saved.
    $positions->set_updatedcallback('local_ruangbelajar\local\accounts::sync_profile_fields');
    $settings->add($positions);
    $settings->add(new admin_setting_configmulticheckbox('local_ruangbelajar/leadprograms',
        get_string('settings_leadprograms', 'local_ruangbelajar'), get_string('settings_leadprograms_desc', 'local_ruangbelajar'),
        [], $ADMIN->fulltree ? core_course_category::make_categories_list() : []));
    $settings->add(new admin_setting_configtext('local_ruangbelajar/lagdays',
        get_string('settings_lagdays', 'local_ruangbelajar'), get_string('settings_lagdays_desc', 'local_ruangbelajar'),
        7, PARAM_INT, 4));

    $settings->add(new admin_setting_heading('local_ruangbelajar/watermarkheading',
        get_string('settings_watermark', 'local_ruangbelajar'), get_string('settings_watermark_desc', 'local_ruangbelajar')));
    $settings->add(new admin_setting_configcheckbox('local_ruangbelajar/watermark',
        get_string('settings_watermarkon', 'local_ruangbelajar'), get_string('settings_watermarkon_desc', 'local_ruangbelajar'), 1));
    $settings->add(new admin_setting_configcheckbox('local_ruangbelajar/watermarkoutlet',
        get_string('settings_watermarkoutlet', 'local_ruangbelajar'), '', 1));
}
