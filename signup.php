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
 * "Daftar Akun": an employee creates their own account with a name, a username of their own choice and a password
 * (no email confirmation). The employee is logged in and goes on to "Gabung Kelas", where the class code also
 * fills in the outlet.
 *
 * Open without login, although the site forces login.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_ruangbelajar\local\accounts;

$url = new moodle_url('/local/ruangbelajar/signup.php');
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('login');
$PAGE->set_title(get_string('signup_title', 'local_ruangbelajar'));
$PAGE->add_body_class('local-ruangbelajar rb-signup-page');

if (isloggedin() && !isguestuser()) {
    redirect(new moodle_url('/local/ruangbelajar/index.php'));
}

$fields = ['fullname', 'username', 'email', 'password', 'password2'];
$data = [];
foreach ($fields as $field) {
    $data[$field] = in_array($field, ['password', 'password2'])
        ? optional_param($field, '', PARAM_RAW)
        : trim(optional_param($field, '', PARAM_TEXT));
}
$data['username'] = accounts::normalize_username($data['username']);
$data['pledge'] = optional_param('pledge', 0, PARAM_BOOL);
// Someone with the same name signed up before: ask once whether this is a second account.
$notdup = optional_param('notdup', 0, PARAM_BOOL);
$samename = false;

$enabled = accounts::signup_enabled();
$errors = [];
$formerror = '';
$suggestions = [];

if ($enabled && data_submitted()) {
    if (!confirm_sesskey()) {
        $formerror = get_string('signup_err_session', 'local_ruangbelajar');
    } else if (optional_param('website', '', PARAM_RAW) !== '') {
        // Hidden field filled in: a bot.
        $formerror = get_string('signup_err_generic', 'local_ruangbelajar');
    } else if (accounts::recent_signups_from(getremoteaddr()) >= accounts::SIGNUPS_PER_HOUR) {
        $formerror = get_string('signup_err_toomany', 'local_ruangbelajar');
    } else {
        $errors = accounts::validate_signup($data);
        if (!$errors && !$notdup && accounts::name_taken($data['fullname'])) {
            $samename = true;
            $errors['fullname'] = get_string('signup_err_samename', 'local_ruangbelajar',
                trim(preg_replace('/\s+/u', ' ', $data['fullname'])));
        }
        if (!$errors) {
            try {
                $userid = accounts::create_from_signup($data);
            } catch (moodle_exception $e) {
                // Someone took the same username between the check and the save.
                if (!accounts::username_taken($data['username'])) {
                    throw $e;
                }
                $userid = 0;
                $errors['username'] = get_string('signup_err_usernametaken', 'local_ruangbelajar',
                    ['username' => $data['username']]);
            }
            if ($userid) {
                $user = get_complete_user_data('id', $userid);
                complete_user_login($user);
                redirect(new moodle_url('/local/ruangbelajar/join.php'),
                    get_string('signup_done', 'local_ruangbelajar', ['name' => s($user->firstname),
                        'username' => s($user->username)]),
                    null, \core\output\notification::NOTIFY_SUCCESS);
            }
        }
        if (isset($errors['username']) && $data['username'] !== '') {
            $suggestions = accounts::suggest_usernames($data['fullname'], $data['username']);
        }
        $formerror = get_string('signup_err_check', 'local_ruangbelajar');
    }
}

$field = function(string $name) use ($data, $errors): array {
    // Mustache escapes the value once.
    return ['value' => (string) ($data[$name] ?? ''),'error' => $errors[$name] ?? '', 'haserror' => isset($errors[$name])];
};

$policy = [];
if (!empty($CFG->passwordpolicy)) {
    $policy[] = get_string('signup_pwlength', 'local_ruangbelajar', (int) $CFG->minpasswordlength);
    if (!empty($CFG->minpassworddigits)) {
        $policy[] = get_string('signup_pwdigit', 'local_ruangbelajar', (int) $CFG->minpassworddigits);
    }
    if (!empty($CFG->minpasswordupper)) {
        $policy[] = get_string('signup_pwupper', 'local_ruangbelajar', (int) $CFG->minpasswordupper);
    }
    if (!empty($CFG->minpasswordlower)) {
        $policy[] = get_string('signup_pwlower', 'local_ruangbelajar', (int) $CFG->minpasswordlower);
    }
    if (!empty($CFG->minpasswordnonalphanum)) {
        $policy[] = get_string('signup_pwsymbol', 'local_ruangbelajar', (int) $CFG->minpasswordnonalphanum);
    }
    // Common passwords and the username or name alone are refused (local_ruangbelajar_check_password_policy).
    $policy[] = get_string('signup_pwcommon', 'local_ruangbelajar');
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/signup', [
    'enabled' => $enabled,
    'action' => $url->out(false),
    'sesskey' => sesskey(),
    'loginurl' => get_login_url(),
    'formerror' => $formerror,
    'hasformerror' => $formerror !== '',
    'fullname' => $field('fullname') + ['samename' => $samename || $notdup, 'notdup' => (bool) $notdup],
    'username' => $field('username') + ['max' => accounts::USERNAME_MAX,
        'help' => get_string('signup_username_help', 'local_ruangbelajar',
            ['min' => accounts::USERNAME_MIN, 'max' => accounts::USERNAME_MAX]),
        'suggestions' => array_map(fn($s) => ['value' => $s], $suggestions), 'hassuggestions' => !empty($suggestions)],
    'email' => $field('email'),
    'password' => ['error' => $errors['password'] ?? '', 'haserror' => isset($errors['password'])],
    'password2' => ['error' => $errors['password2'] ?? '', 'haserror' => isset($errors['password2'])],
    'pledge' => ['checked' => !empty($data['pledge']), 'error' => $errors['pledge'] ?? '',
        'haserror' => isset($errors['pledge'])],
    'pwpolicy' => implode(', ', $policy),
    'haspwpolicy' => !empty($policy),
]);
echo $OUTPUT->footer();
