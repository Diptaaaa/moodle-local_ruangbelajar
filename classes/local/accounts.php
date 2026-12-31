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

use context_system;
use core_text;
use stdClass;

/**
 * Employee accounts: self sign-up with the NIK, the outlet and position lists, and the PIC/Trainer actions
 * on accounts (suspend, temporary password).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class accounts {

    /** User preference: time the employee created the account on the sign-up page. */
    const PREF_SIGNUP = 'local_ruangbelajar_signup';

    /** User preference: time the employee accepted the confidentiality pledge. */
    const PREF_PLEDGE = 'local_ruangbelajar_pakta';

    /** Domain of the placeholder address of accounts without an email. Moodle never sends mail to ".invalid". */
    const EMAIL_DOMAIN = 'karyawan.contoh.invalid';

    /** Most sign-ups from one network address in one hour (an outlet often signs up together on one WiFi). */
    const SIGNUPS_PER_HOUR = 30;

    /** Days the "new accounts" list of the Panel Trainer looks back. */
    const RECENT_DAYS = 30;

    /** Most new accounts the Panel Trainer list loads at once (the counts always cover all of them). */
    const RECENT_LIMIT = 100;

    /** Days after which a sign-up that never joined a class and was not seen again is suspended by the nightly task. */
    const UNUSED_DAYS = 30;

    /** Preference: when the nightly task suspended this account (it stays in the Panel Trainer list for UNUSED_DAYS). */
    const PREF_AUTOSUSPENDED = 'local_ruangbelajar_autosuspended';

    /** Preference: when a trainer reactivated the account; the task then leaves it alone for UNUSED_DAYS. */
    const PREF_REACTIVATED = 'local_ruangbelajar_reactivated';

    /** Position of a self sign-up; the PIC/Trainer can set Kitchen Crew or Floor Crew later in the profile. */
    const DEFAULT_POSITION = 'Crew';

    /** Shortest username an employee can choose. */
    const USERNAME_MIN = 4;

    /** Longest username an employee can choose. */
    const USERNAME_MAX = 20;

    /** Usernames nobody can choose (besides "rb" + 4 digits, kept for automatic usernames). */
    const USERNAME_RESERVED = ['admin', 'administrator', 'guest', 'root', 'moodle', 'support'];

    /**
     * Positions offered when the admin has not set the list yet.
     *
     * @return string one per line
     */
    public static function default_positions(): string {
        // Only operational staff learn in the LMS for now (no Central Kitchen or Head Office).
        return implode("\n", ['Kitchen Crew', 'Floor Crew']);
    }

    /**
     * Whether employees may create their own account.
     *
     * @return bool
     */
    public static function signup_enabled(): bool {
        $value = get_config('local_ruangbelajar', 'signupenabled');
        return $value === false || (bool) $value;
    }

    /**
     * Positions an employee can choose, from the plugin settings.
     *
     * @return string[]
     */
    public static function positions(): array {
        $raw = (string) get_config('local_ruangbelajar', 'positions');
        return self::lines(trim($raw) === '' ? self::default_positions() : $raw);
    }

    /**
     * Outlets an employee can choose: the branches (groups with a join code) of the courses.
     *
     * @return string[]
     */
    public static function outlets(): array {
        global $DB;
        $names = $DB->get_fieldset_sql("SELECT DISTINCT name FROM {groups}
                                         WHERE enrolmentkey IS NOT NULL AND enrolmentkey <> ''");
        $names = self::lines(implode("\n", $names));
        natcasesort($names);
        return array_values($names);
    }

    /**
     * Unique non-empty trimmed lines, first spelling wins (case is ignored when comparing).
     *
     * @param string $raw
     * @return string[]
     */
    protected static function lines(string $raw): array {
        $result = [];
        foreach (preg_split('/\R/u', $raw) as $line) {
            $line = trim($line);
            if ($line !== '' && !isset($result[core_text::strtolower($line)])) {
                $result[core_text::strtolower($line)] = $line;
            }
        }
        return array_values($result);
    }

    /**
     * Creates the profile fields "Outlet" and "Posisi" when the site does not have them yet. They are locked: the class
     * code fills in the outlet and trainers change the position, so nobody can put themselves in another outlet.
     */
    public static function ensure_profile_fields(): void {
        global $DB;
        $missing = array_filter(['outlet' => 'profile_outlet', 'posisi' => 'profile_position'],
            fn($shortname) => !$DB->record_exists('user_info_field', ['shortname' => $shortname]), ARRAY_FILTER_USE_KEY);
        if ($missing) {
            $categoryname = get_string('profile_category', 'local_ruangbelajar');
            $categoryid = $DB->get_field('user_info_category', 'id', ['name' => $categoryname], IGNORE_MULTIPLE)
                ?: $DB->insert_record('user_info_category', (object) ['name' => $categoryname,
                    'sortorder' => $DB->count_records('user_info_category') + 1]);
            $sortorder = $DB->count_records('user_info_field', ['categoryid' => $categoryid]);
            foreach ($missing as $shortname => $string) {
                $DB->insert_record('user_info_field', (object) ['shortname' => $shortname,
                    'name' => get_string($string, 'local_ruangbelajar'), 'datatype' => 'text', 'description' => '',
                    'descriptionformat' => FORMAT_HTML, 'categoryid' => $categoryid, 'sortorder' => ++$sortorder,
                    'required' => 0, 'locked' => 1, 'visible' => 2, 'forceunique' => 0, 'signup' => 0, 'defaultdata' => '',
                    'defaultdataformat' => FORMAT_MOODLE, 'param1' => '30', 'param2' => '100', 'param3' => '0']);
            }
        }
        self::sync_profile_fields();
    }

    /**
     * Makes the profile fields "Outlet" and "Posisi" drop-down menus with the current lists.
     * Values already saved for someone stay in the list, so no profile loses its data.
     */
    public static function sync_profile_fields(): void {
        global $DB, $CFG;
        $positions = array_merge(self::positions(), [self::DEFAULT_POSITION]);
        foreach (['outlet' => self::outlets(), 'posisi' => $positions] as $shortname => $options) {
            $field = $DB->get_record('user_info_field', ['shortname' => $shortname]);
            if (!$field) {
                continue;
            }
            $saved = $DB->get_fieldset_sql("SELECT DISTINCT data FROM {user_info_data} WHERE fieldid = ? AND data <> ''",
                [$field->id]);
            $all = self::lines(implode("\n", array_merge($options, $saved)));
            if (!$all) {
                continue;
            }
            $param1 = implode("\n", $all);
            if ($field->datatype !== 'menu' || $field->param1 !== $param1) {
                $DB->update_record('user_info_field', (object) ['id' => $field->id, 'datatype' => 'menu',
                    'param1' => $param1, 'param2' => null, 'param3' => null, 'defaultdata' => '']);
            }
        }
        require_once($CFG->dirroot . '/user/profile/definelib.php');
        profile_purge_user_fields_cache();
    }

    /**
     * Splits a full name into Moodle's first name (first word) and last name (the rest).
     *
     * @param string $fullname
     * @return string[] [firstname, lastname]
     */
    public static function split_name(string $fullname): array {
        $parts = explode(' ', trim(preg_replace('/\s+/u', ' ', $fullname)), 2);
        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * The username for a NIK: no spaces, lower case.
     *
     * @param string $nik as typed
     * @return string
     */
    public static function username(string $nik): string {
        return core_text::strtolower(preg_replace('/\s+/u', '', $nik));
    }

    /**
     * A username as the employee typed it, tidied: lower case, accents dropped (é → e), spaces become dots,
     * no spaces at the ends.
     *
     * @param string $raw as typed
     * @return string
     */
    public static function normalize_username(string $raw): string {
        return core_text::strtolower(core_text::specialtoascii(preg_replace('/\s+/u', '.', trim($raw))));
    }

    /**
     * What is wrong with a chosen (normalized) username.
     *
     * @param string $username from normalize_username()
     * @return string|null error key ('username', 'usernamereserved', 'usernametaken') or null when it can be used
     */
    public static function username_problem(string $username): ?string {
        $len = core_text::strlen($username);
        if ($len < self::USERNAME_MIN || $len > self::USERNAME_MAX || !preg_match('/^[a-z0-9._]+$/', $username)
                || preg_match('/^[._]|[._]$|\.\./', $username) || $username !== clean_param($username, PARAM_USERNAME)) {
            return 'username';
        }
        if (in_array($username, self::USERNAME_RESERVED, true) || preg_match('/^rb\d{4}$/', $username)) {
            return 'usernamereserved';
        }
        return self::username_taken($username) ? 'usernametaken' : null;
    }

    /**
     * Whether an account already uses this username, or this NIK as its ID number.
     *
     * @param string $username
     * @return bool
     */
    public static function username_taken(string $username): bool {
        global $DB, $CFG;
        return $DB->record_exists_select('user', 'username = :username AND mnethostid = :host',
                ['username' => $username, 'host' => $CFG->mnet_localhost_id])
            || $DB->record_exists_select('user', 'LOWER(idnumber) = :nik AND deleted = 0', ['nik' => $username]);
    }

    /**
     * The "Posisi" profile field of a user.
     *
     * @param int $userid
     * @return string
     */
    public static function position_of(int $userid): string {
        return self::profile_value($userid, 'posisi');
    }

    /**
     * The outlet (branch name) in someone's profile, '' when not set yet. Filled by the first Gabung Kelas.
     *
     * @param int $userid
     * @return string
     */
    public static function outlet_of(int $userid): string {
        return self::profile_value($userid, 'outlet');
    }

    /**
     * A profile field value, trimmed.
     *
     * @param int $userid
     * @param string $shortname
     * @return string
     */
    private static function profile_value(int $userid, string $shortname): string {
        global $DB;
        return trim((string) $DB->get_field_sql("SELECT d.data FROM {user_info_data} d
                                                   JOIN {user_info_field} f ON f.id = d.fieldid
                                                  WHERE f.shortname = ? AND d.userid = ?", [$shortname, $userid]));
    }

    /**
     * Whether an employee still has to choose a position at Gabung Kelas: crew (no Pantau Progres access, not a
     * PIC/Trainer or admin) whose position is empty or the sign-up default "Crew".
     *
     * @param int $userid
     * @return bool
     */
    public static function needs_position(int $userid): bool {
        global $DB;
        return !branches::sees_lead_programs($userid)
            && in_array(self::position_of($userid), ['', self::DEFAULT_POSITION], true)
            && !empty(array_diff(self::positions(), [self::DEFAULT_POSITION]));
    }

    /**
     * Whether another account (not deleted) has the same full name; case and extra spaces do not matter.
     *
     * @param string $fullname
     * @param int $exceptid leave this account out (0 = none)
     * @return bool
     */
    public static function name_taken(string $fullname, int $exceptid = 0): bool {
        global $DB;
        [$first, $last] = self::split_name(core_text::strtolower($fullname));
        if ($first === '') {
            return false;
        }
        return $DB->record_exists_select('user', 'deleted = 0 AND id <> :except AND id > 2
                AND LOWER(firstname) = :first AND LOWER(lastname) = :last',
            ['except' => $exceptid, 'first' => $first, 'last' => $last]);
    }

    /**
     * Free usernames to offer: from the full name, else from the chosen username.
     *
     * @param string $fullname
     * @param string $username the chosen (normalized) username
     * @param int $count how many
     * @return string[]
     */
    public static function suggest_usernames(string $fullname, string $username, int $count = 3): array {
        $words = array_values(array_filter(array_map(function(string $word): string {
            return preg_replace('/[^a-z0-9]/', '', core_text::strtolower(core_text::specialtoascii($word)));
        }, preg_split('/\s+/u', trim($fullname))), fn($w) => $w !== ''));
        $base = preg_replace('/[^a-z0-9._]/', '', $username);
        $base = trim(preg_replace('/\.{2,}/', '.', $base), '._');
        if (in_array($base, self::USERNAME_RESERVED, true) || preg_match('/^rb\d{4}$/', $base)) {
            $base = '';
        }
        $first = $words[0] ?? $base;
        $candidates = [];
        if (count($words) > 1) {
            $last = $words[count($words) - 1];
            $candidates[] = $first . '.' . $last;
            $candidates[] = $first . '.' . substr($last, 0, 1);
            $candidates[] = $first . $last;
        }
        foreach ([$base, $first] as $stem) {
            if ($stem === '') {
                continue;
            }
            for ($n = 2; $n <= 30; $n++) {
                $candidates[] = substr($stem, 0, self::USERNAME_MAX - strlen((string) $n)) . $n;
            }
        }
        $found = [];
        foreach (array_unique($candidates) as $candidate) {
            if (core_text::strlen($candidate) > self::USERNAME_MAX) {
                $candidate = rtrim(core_text::substr($candidate, 0, self::USERNAME_MAX), '._');
            }
            if ($candidate !== $username && !in_array($candidate, $found, true)
                    && self::username_problem($candidate) === null) {
                $found[] = $candidate;
                if (count($found) >= $count) {
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * Placeholder email address of an account without an email.
     *
     * @param string $username
     * @return string
     */
    public static function placeholder_email(string $username): string {
        return $username . '@' . self::EMAIL_DOMAIN;
    }

    /**
     * Whether the email of an account is the placeholder (no real email).
     *
     * @param string $email
     * @return bool
     */
    public static function is_placeholder_email(string $email): bool {
        return str_ends_with(core_text::strtolower($email), '@' . self::EMAIL_DOMAIN);
    }

    /**
     * Number of accounts created on the sign-up page from a network address in the last hour.
     *
     * @param string $ip
     * @return int
     */
    public static function recent_signups_from(string $ip): int {
        global $DB;
        return $DB->count_records_sql("SELECT COUNT(1)
                                         FROM {user} u
                                         JOIN {user_preferences} p ON p.userid = u.id AND p.name = :pref
                                        WHERE u.lastip = :ip AND u.timecreated > :since",
            ['pref' => self::PREF_SIGNUP, 'ip' => $ip, 'since' => time() - HOURSECS]);
    }

    /**
     * Checks the sign-up form.
     *
     * @param array $data fullname, username (normalized), email, password, password2, pledge
     * @return string[] field => message; empty when everything is fine
     */
    public static function validate_signup(array $data): array {
        global $DB, $CFG;
        $errors = [];
        $str = fn(string $key, $a = null) => get_string('signup_err_' . $key, 'local_ruangbelajar', $a);

        $fullname = trim(preg_replace('/\s+/u', ' ', (string) $data['fullname']));
        if (core_text::strlen($fullname) < 3 || core_text::strlen($fullname) > 100 || !preg_match('/\p{L}/u', $fullname)
                || $fullname !== clean_param($fullname, PARAM_NOTAGS)) {
            $errors['fullname'] = $str('fullname');
        }

        $username = (string) $data['username'];
        if ($username === '') {
            $errors['username'] = $str('usernamenone');
        } else if ($problem = self::username_problem($username)) {
            $errors['username'] = $str($problem, ['username' => $username, 'min' => self::USERNAME_MIN,
                'max' => self::USERNAME_MAX]);
        }

        $email = trim((string) $data['email']);
        if ($email !== '') {
            if (core_text::strlen($email) > 100 || !validate_email($email)
                    || str_ends_with(core_text::strtolower($email), '.invalid')) {
                $errors['email'] = $str('email');
            } else if ($DB->record_exists_select('user', 'LOWER(email) = LOWER(:email) AND deleted = 0 AND mnethostid = :host',
                    ['email' => $email, 'host' => $CFG->mnet_localhost_id])) {
                $errors['email'] = $str('emailtaken');
            }
        }

        $password = (string) $data['password'];
        $errmsg = '';
        if ($password === '') {
            $errors['password'] = $str('passwordnone');
        } else if (!check_password_policy($password, $errmsg, (object) ['id' => 0, 'username' => (string) $data['username'],
                'firstname' => self::split_name($fullname)[0], 'lastname' => self::split_name($fullname)[1]])) {
            $errors['password'] = html_to_text($errmsg, 0, false);
        }
        if (!isset($errors['password']) && $password !== (string) $data['password2']) {
            $errors['password2'] = $str('password2');
        }

        if (empty($data['pledge'])) {
            $errors['pledge'] = $str('pledge');
        }
        return $errors;
    }

    /**
     * Creates the account of a validated sign-up form; the account is active at once (no email confirmation).
     * The username is the one the employee chose; the outlet is filled in when the employee joins a class
     * with a branch code, and the position is "Crew" until the PIC/Trainer changes it.
     *
     * @param array $data as in validate_signup()
     * @return int user id
     * @throws \moodle_exception when someone took the same username a moment before
     */
    public static function create_from_signup(array $data): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        // The position menu must offer "Crew" before it can be saved.
        $options = (string) $DB->get_field('user_info_field', 'param1', ['shortname' => 'posisi']);
        if (!in_array(self::DEFAULT_POSITION, preg_split('/\R/u', $options), true)) {
            self::sync_profile_fields();
        }

        [$firstname, $lastname] = self::split_name((string) $data['fullname']);
        $email = trim((string) $data['email']);
        $username = (string) $data['username'];
        $user = (object) [
            'auth' => 'manual',
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
            'username' => $username,
            'idnumber' => '',
            'firstname' => $firstname,
            'lastname' => $lastname,
            'email' => $email !== '' ? $email : self::placeholder_email($username),
            'password' => (string) $data['password'],
            'lang' => $CFG->lang,
            'timezone' => '99',
            'lastip' => getremoteaddr(),
        ];
        // The unique index on username refuses a second account with the same name (two sign-ups at once).
        $userid = \core\user::create_user($user, true, true);
        profile_save_data((object) ['id' => $userid, 'profile_field_posisi' => self::DEFAULT_POSITION]);
        set_user_preference(self::PREF_SIGNUP, time(), $userid);
        set_user_preference(self::PREF_PLEDGE, time(), $userid);
        return $userid;
    }

    /**
     * Whether the current user may manage employee accounts (suspend, temporary password).
     *
     * @return bool
     */
    public static function can_manage(): bool {
        return has_capability('moodle/user:update', context_system::instance());
    }

    /**
     * Whether an account is an ordinary employee account the PIC/Trainer may act on:
     * not an admin, not the trainer themself, and without a role on the whole site (other PIC/Trainers, managers).
     *
     * @param stdClass $user user record
     * @return bool
     */
    public static function is_manageable(stdClass $user): bool {
        global $DB, $USER, $CFG;
        if (!empty($user->deleted) || isguestuser($user) || is_siteadmin($user) || $user->id == $USER->id
                || $user->mnethostid != $CFG->mnet_localhost_id) {
            return false;
        }
        return !$DB->record_exists('role_assignments', ['userid' => $user->id,
            'contextid' => context_system::instance()->id]);
    }

    /**
     * Finds an employee account by NIK (username or ID number).
     *
     * @param string $nik
     * @return stdClass|null
     */
    public static function find_by_nik(string $nik): ?stdClass {
        global $DB, $CFG;
        $username = self::username($nik);
        if ($username === '') {
            return null;
        }
        $user = $DB->get_record('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id, 'deleted' => 0]);
        if (!$user) {
            $users = $DB->get_records_select('user', 'LOWER(idnumber) = :nik AND deleted = 0', ['nik' => $username], 'id', '*', 0, 2);
            $user = count($users) === 1 ? reset($users) : null;
        }
        return $user ?: null;
    }

    /**
     * Sets a temporary password; the employee must change it at the next login.
     *
     * @param stdClass $user
     * @return string the temporary password, to tell the employee
     */
    public static function set_temporary_password(stdClass $user): string {
        // Four letters + four digits, e.g. "kbtw4827". No "rb" start (reserved for automatic usernames)
        // and no letters that look like digits (i, l, o).
        $letters = 'abcdefghjkmnpqstuvwxyz';
        $password = '';
        for ($i = 0; $i < 4; $i++) {
            $password .= $letters[random_int(0, strlen($letters) - 1)];
        }
        $password .= str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        update_internal_user_password($user, $password);
        set_user_preference('auth_forcepasswordchange', 1, $user);
        return $password;
    }

    /**
     * Suspends or reactivates an account.
     *
     * @param stdClass $user
     * @param bool $suspend
     */
    public static function set_suspended(stdClass $user, bool $suspend): void {
        \core\user::update_user((object) ['id' => $user->id, 'suspended' => $suspend ? 1 : 0], false);
        if ($suspend) {
            \core\session\manager::destroy_user_sessions($user->id);
            // A suspension by a trainer is not "automatic" (the nightly task sets the mark again after this call).
            unset_user_preference(self::PREF_AUTOSUSPENDED, $user->id);
        } else if (get_user_preferences(self::PREF_AUTOSUSPENDED, null, $user->id) !== null) {
            // Reactivated after the nightly task suspended it: the task leaves it alone for UNUSED_DAYS.
            set_user_preference(self::PREF_REACTIVATED, time(), $user->id);
        }
    }

    /**
     * Sign-ups that are not used: older than UNUSED_DAYS, in no course, not seen for UNUSED_DAYS, no Pantau Progres
     * access, no site role, and not reactivated by a trainer in the last UNUSED_DAYS.
     *
     * @param int $now
     * @return stdClass[] users (id, username, firstname, lastname)
     */
    public static function unused_signups(int $now): array {
        global $DB;
        $cut = $now - self::UNUSED_DAYS * DAYSECS;
        $users = $DB->get_records_sql("SELECT u.id, u.username, u.firstname, u.lastname, u.mnethostid, u.deleted, u.auth
                                         FROM {user} u
                                         JOIN {user_preferences} p ON p.userid = u.id AND p.name = :pref
                                        WHERE u.deleted = 0 AND u.suspended = 0 AND u.timecreated < :cut1
                                              AND (u.lastaccess = 0 OR u.lastaccess < :cut2)
                                              AND NOT EXISTS (SELECT 1 FROM {user_enrolments} ue WHERE ue.userid = u.id)
                                              AND NOT EXISTS (SELECT 1 FROM {" . board::TABLE . "} a WHERE a.userid = u.id)
                                              AND NOT EXISTS (SELECT 1 FROM {role_assignments} ra
                                                               WHERE ra.userid = u.id AND ra.contextid = :sysctx)
                                              AND NOT EXISTS (SELECT 1 FROM {user_preferences} r
                                                               WHERE r.userid = u.id AND r.name = :react
                                                                     AND " . $DB->sql_cast_char2int('r.value') . " > :cut3)
                                     ORDER BY u.id",
            ['pref' => self::PREF_SIGNUP, 'cut1' => $cut, 'cut2' => $cut, 'cut3' => $cut,
                'sysctx' => \context_system::instance()->id, 'react' => self::PREF_REACTIVATED]);
        return array_filter($users, fn($u) => !is_siteadmin($u) && !isguestuser($u));
    }

    /**
     * Suspends the unused sign-ups (nothing is deleted: a trainer can reactivate them in the Panel Trainer).
     *
     * @param int $now
     * @param bool $dryrun only list them
     * @return stdClass[] the users concerned
     */
    public static function suspend_unused(int $now, bool $dryrun = false): array {
        $users = self::unused_signups($now);
        if (!$dryrun) {
            foreach ($users as $user) {
                self::set_suspended($user, true);
                set_user_preference(self::PREF_AUTOSUSPENDED, $now, $user->id);
            }
        }
        return $users;
    }

    /**
     * Which sign-ups the Panel Trainer list shows: created in the last RECENT_DAYS, or suspended by the nightly task in
     * that time (so a trainer can reactivate them).
     *
     * @return array [sql, params] for a WHERE on {user} u
     */
    protected static function recent_where(): array {
        global $DB;
        $since = time() - self::RECENT_DAYS * DAYSECS;
        return ["u.deleted = 0 AND (u.timecreated > :since OR EXISTS (SELECT 1 FROM {user_preferences} ap
                     WHERE ap.userid = u.id AND ap.name = :autopref AND " . $DB->sql_cast_char2int('ap.value') . " > :since2))",
            ['since' => $since, 'since2' => $since, 'autopref' => self::PREF_AUTOSUSPENDED]];
    }

    /**
     * How many accounts were created on the sign-up page in the last days, and how many of them are in no course yet.
     * Counted in the database, so the numbers stay right when the list itself stops at RECENT_LIMIT.
     *
     * @return array [total, notjoined]
     */
    public static function recent_signup_counts(): array {
        global $DB;
        [$where, $params] = self::recent_where();
        $row = $DB->get_record_sql("SELECT COUNT(1) AS total,
                                           SUM(CASE WHEN EXISTS (SELECT 1 FROM {user_enrolments} ue WHERE ue.userid = u.id)
                                                    THEN 0 ELSE 1 END) AS notjoined
                                      FROM {user} u
                                      JOIN {user_preferences} p ON p.userid = u.id AND p.name = :pref
                                     WHERE $where", ['pref' => self::PREF_SIGNUP] + $params);
        return [(int) $row->total, (int) $row->notjoined];
    }

    /**
     * Accounts created on the sign-up page in the last days, newest first.
     *
     * @param int $limit
     * @return array rows for the template
     */
    public static function recent_signups(int $limit = self::RECENT_LIMIT): array {
        global $DB;
        [$where, $params] = self::recent_where();
        $users = $DB->get_records_sql("SELECT u.id, u.username, u.idnumber, u.firstname, u.lastname, u.suspended,
                                              u.timecreated, u.lastaccess,
                                              (SELECT COUNT(1) FROM {user_enrolments} ue WHERE ue.userid = u.id) AS enrolments,
                                              (SELECT s.value FROM {user_preferences} s
                                                WHERE s.userid = u.id AND s.name = :autopref2) AS autosuspended
                                         FROM {user} u
                                         JOIN {user_preferences} p ON p.userid = u.id AND p.name = :pref
                                        WHERE $where
                                     ORDER BY u.timecreated DESC, u.id DESC",
            ['pref' => self::PREF_SIGNUP, 'autopref2' => self::PREF_AUTOSUSPENDED] + $params, 0, $limit);
        if (!$users) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED);
        $profile = [];
        $rs = $DB->get_recordset_sql("SELECT d.id, d.userid, f.shortname, d.data
                                        FROM {user_info_data} d
                                        JOIN {user_info_field} f ON f.id = d.fieldid
                                       WHERE f.shortname IN ('outlet', 'posisi') AND d.userid $insql", $params);
        foreach ($rs as $r) {
            $profile[$r->userid][$r->shortname] = $r->data;
        }
        $rs->close();

        // Outlets that are a branch now (any spelling of case): an outlet outside this list has no class and no outlet
        // head can see the person.
        $branches = array_flip(array_map('core_text::strtolower', self::outlets()));
        $rows = [];
        foreach ($users as $u) {
            $outlet = trim((string) ($profile[$u->id]['outlet'] ?? ''));
            $rows[] = [
                'id' => $u->id,
                'name' => trim($u->firstname . ' ' . $u->lastname),
                'samename' => self::name_taken(trim($u->firstname . ' ' . $u->lastname), (int) $u->id),
                'nik' => $u->idnumber !== '' ? $u->idnumber : $u->username,
                'outlet' => $outlet,
                'nobranch' => $outlet !== '' && !isset($branches[core_text::strtolower($outlet)]),
                'position' => $profile[$u->id]['posisi'] ?? '',
                'created' => userdate($u->timecreated, get_string('strftimedatetimeshort', 'core_langconfig')),
                'joined' => (int) $u->enrolments > 0,
                'suspended' => !empty($u->suspended),
                // Suspended by the nightly task (not by a trainer): the list says so.
                'autosuspended' => !empty($u->suspended) && !empty($u->autosuspended),
                // Name and username/NIK, lower case, for the search box of the list.
                'searchkey' => core_text::strtolower(trim($u->firstname . ' ' . $u->lastname)) . "\n"
                    . core_text::strtolower($u->username) . ($u->idnumber !== '' ? "\n" . core_text::strtolower($u->idnumber) : ''),
            ];
        }
        return $rows;
    }

    /** Tables of this plugin that hold one row per learner (userid). */
    const USER_TABLES = ['local_ruangbelajar_cert', 'local_ruangbelajar_access', 'local_ruangbelajar_examlog',
        'local_ruangbelajar_shieldlog'];

    /**
     * Removes this plugin's rows of a deleted account. Called by the user_deleted observer.
     *
     * @param int $userid
     */
    public static function clean_deleted_user(int $userid): void {
        global $DB;
        foreach (self::USER_TABLES as $table) {
            $DB->delete_records($table, ['userid' => $userid]);
        }
    }
}