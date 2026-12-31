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

use core_text;
use stdClass;

/**
 * Extra password rules (OWASP ASVS 5.0, V6.2): refuse common passwords and passwords that are just the username or the
 * company name with some digits. Used by local_ruangbelajar_check_password_policy(), so Moodle applies them to sign-up,
 * password change and reset alike. Runs on the server only: nothing is sent to the browser.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passwords {
    /** Words of the organisation (change them to yours) that make an easy guess when used alone (with digits or signs around them). */
    const CONTEXT_WORDS = ['kedai', 'kopi', 'bakmi', 'contoh', 'kedaicontoh', 'kopicontoh', 'bakmicontoh', 'akademi',
        'akademicontoh', 'ruangbelajar'];

    /**
     * Words that people in Indonesia often turn into a password by adding digits or signs ("sayang123",
     * "bismillah1", "Jakarta2026!"). The 10k list of common passwords is English-centred and misses them.
     */
    const COMMON_WORDS = ['password', 'passw', 'pass', 'admin', 'administrator', 'qwerty', 'asdf', 'asdfgh', 'abc', 'abcd',
        'abcde', 'abcdef', 'iloveyou', 'iloveu', 'love', 'cinta', 'sayang', 'sayangku', 'sayangkamu', 'rahasia', 'bismillah',
        'alhamdulillah', 'allah', 'allahuakbar', 'subhanallah', 'insyaallah', 'indonesia', 'jakarta', 'surabaya', 'bandung',
        'malang', 'semarang', 'medan', 'bali', 'makassar', 'palembang', 'denpasar', 'yogyakarta', 'jogja', 'makan', 'dapur',
        'kitchen', 'mie', 'user', 'karyawan', 'welcome', 'selamat', 'sukses', 'merdeka', 'garuda', 'persib', 'persija',
        'arema', 'aremania', 'bonek', 'doraemon', 'naruto', 'sasuke', 'pokemon', 'football', 'sepakbola', 'monkey', 'dragon',
        'letmein', 'login', 'test', 'testing', 'superman', 'batman', 'princess', 'sunshine', 'shadow', 'freedom', 'internet',
        'google', 'facebook', 'instagram', 'whatsapp', 'android', 'samsung', 'iphone', 'apple', 'mama', 'papa', 'mamah',
        'papah', 'bunda', 'ayah', 'ibu', 'anak', 'keluarga', 'rumah', 'kopi', 'kucing', 'anjing', 'ganteng', 'cantik'];

    /** @var array|null common passwords as keys */
    protected static $common = null;

    /**
     * Whether the password is on the list of common passwords (case does not matter).
     *
     * @param string $password
     * @return bool
     */
    public static function is_common(string $password): bool {
        if (self::$common === null) {
            self::$common = [];
            $file = __DIR__ . '/../../data/common-passwords.txt';
            foreach (is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
                if ($line[0] !== '#') {
                    self::$common[$line] = true;
                }
            }
        }
        return isset(self::$common[core_text::strtolower($password)]);
    }

    /**
     * Whether the password is only a common word with digits or signs around it ("sayang123", "Admin2026!").
     *
     * @param string $password
     * @return bool
     */
    public static function is_common_word(string $password): bool {
        $letters = preg_replace('/[^\p{L}]/u', '', core_text::strtolower($password));
        return $letters !== '' && in_array($letters, self::COMMON_WORDS, true);
    }

    /**
     * Whether the password is only the username, the person's name or a company word, with digits or signs around it
     * (like "akademi123", "budi2026!" or the username itself).
     *
     * @param string $password
     * @param stdClass|null $user username, firstname, lastname when known
     * @return bool
     */
    public static function is_context_word(string $password, ?stdClass $user): bool {
        $letters = preg_replace('/[^\p{L}]/u', '', core_text::strtolower($password));
        if ($letters === '') {
            return false;
        }
        $words = self::CONTEXT_WORDS;
        if ($user) {
            foreach (['username', 'firstname', 'lastname'] as $field) {
                $word = preg_replace('/[^\p{L}]/u', '', core_text::strtolower((string) ($user->$field ?? '')));
                if (core_text::strlen($word) >= 3) {
                    $words[] = $word;
                }
            }
            $full = preg_replace('/[^\p{L}]/u', '', core_text::strtolower(($user->firstname ?? '') . ($user->lastname ?? '')));
            if (core_text::strlen($full) >= 3) {
                $words[] = $full;
            }
        }
        return in_array($letters, $words, true);
    }

    /**
     * The error to show for a password, or '' when it passes these rules.
     *
     * @param string $password
     * @param stdClass|null $user
     * @return string
     */
    public static function problem(string $password, ?stdClass $user = null): string {
        if (self::is_common($password) || self::is_common_word($password)) {
            return get_string('password_common', 'local_ruangbelajar');
        }
        if (self::is_context_word($password, $user)) {
            return get_string('password_context', 'local_ruangbelajar');
        }
        return '';
    }
}
