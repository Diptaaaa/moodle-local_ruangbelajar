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
 * "Gabung Kelas": the employee types the outlet join code; the outlet decides the brands and so the programs and
 * classes. Three steps on one page: type the code, check the outlet
 * with the classes it gives (per program, filtered by position), then the result.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_ruangbelajar\local\accounts;
use local_ruangbelajar\local\brands;
use local_ruangbelajar\local\branches;
use local_ruangbelajar\local\catalog;

require_login(null, false);
if (isguestuser()) {
    redirect(get_login_url());
}

$url = new moodle_url('/local/ruangbelajar/join.php');
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('join_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar');
$PAGE->add_body_class('local-ruangbelajar rb-join-page');

$userid = (int) $USER->id;
$code = trim(optional_param('branch', '', PARAM_TEXT));
$confirmed = optional_param('confirmjoin', 0, PARAM_BOOL);
$change = optional_param('changecode', 0, PARAM_BOOL);
$done = optional_param('done', 0, PARAM_BOOL);
// Crew whose sign-up position is still "Crew" choose Floor Crew / Kitchen Crew here; the others keep theirs.
$needposition = accounts::needs_position($userid);
$crewpositions = array_values(array_intersect(brands::CREW_POSITIONS, accounts::positions()));
$position = optional_param('position', '', PARAM_TEXT);
if (!in_array($position, $crewpositions, true)) {
    $position = '';
}
$userposition = $needposition ? $position : accounts::position_of($userid);
$error = '';
$plan = null;

if (data_submitted() && !$change) {
    if (!confirm_sesskey()) {
        // The page was open longer than the session key lives: keep the code and ask again.
        $error = get_string('join_err_session', 'local_ruangbelajar');
    } else if ($code === '') {
        $error = get_string('join_needbranch', 'local_ruangbelajar');
    } else if (($plan = branches::plan($code, $userid))['branch'] === null) {
        $error = get_string('join_unknown', 'local_ruangbelajar', $code);
        $plan = null;
    } else if ($confirmed && $needposition && $position === '') {
        $error = get_string('join_needposition', 'local_ruangbelajar');
    } else if ($confirmed) {
        $joined = 0;
        $closed = 0;
        foreach (array_keys($plan['programs']) as $catid) {
            [$names, , $shut] = branches::join($catid, $code, $userid, $userposition);
            $joined += count($names);
            $closed += $shut;
        }
        if ($joined) {
            if ($needposition) {
                require_once($CFG->dirroot . '/user/profile/lib.php');
                profile_save_data((object) ['id' => $userid, 'profile_field_posisi' => $position]);
            }
            redirect(new moodle_url($url, ['done' => 1]));
        }
        $error = get_string($closed ? 'join_closed' : 'join_unknown', 'local_ruangbelajar', $code);
        $plan = null;
    }
}
if ($change) {
    // R2: a wrong code is not kept; the field is empty and focused.
    $code = '';
}

// Step 2: the outlet, its brands and the classes per program. Every class carries its position, so switching
// Floor/Kitchen on the page shows the right list without reloading.
$check = null;
if ($plan) {
    $branchbrands = brands::of_branch($plan['branch']);
    $programbrands = brands::programs();
    $groups = [];
    $newcount = 0;
    $alreadycount = 0;
    foreach ($plan['programs'] as $catid => $program) {
        $brand = $programbrands[$catid] ?? '';
        $classes = [];
        $excluded = [];
        foreach ($program['classes'] as $class) {
            // Crew with a fixed position only see their classes; a crew still choosing sees all, marked by position.
            if (!$needposition && !brands::position_fits($class['position'], $userposition)) {
                $excluded[$class['position']] = true;
                continue;
            }
            $classes[] = ['name' => $class['name'], 'code' => $class['shortname'], 'pos' => $class['position'],
                'already' => $class['state'] === 'already', 'closed' => $class['state'] === 'closed', 'empty' => $class['empty']];
            $newcount += (int) ($class['state'] === 'new');
            $alreadycount += (int) ($class['state'] === 'already');
        }
        if (!$classes) {
            continue;
        }
        $groups[] = [
            'id' => $catid,
            'name' => $program['category']->get_formatted_name(['escape' => false]),
            'brand' => $brand !== '' ? $brand : 'all',
            'brandname' => $brand !== '' ? brands::LIST[$brand] : get_string('brand_general', 'local_ruangbelajar'),
            'classes' => $classes,
            'count' => count($classes),
            'excluded' => $excluded ? get_string('join_excluded', 'local_ruangbelajar', ['other' => s(implode(', ',
                array_keys($excluded))), 'mine' => s($userposition)]) : '',
            // The first program opens; the others stay folded.
            'open' => empty($groups),
        ];
    }
    $check = [
        'branch' => $plan['branch'],
        'code' => branches::code_key($code),
        'brands' => array_map(fn($c) => ['code' => $c, 'name' => brands::LIST[$c]], $branchbrands),
        'hasbrands' => !empty($branchbrands),
        'groups' => $groups,
        'newcount' => $newcount,
        'alreadycount' => $alreadycount,
        'positions' => array_map(fn($p) => ['value' => $p, 'selected' => $p === $position], $crewpositions),
        'fixedposition' => !$needposition && in_array($userposition, brands::CREW_POSITIONS, true) ? $userposition : '',
    ];
}

// Step 3: what the employee has now, per program.
$result = null;
if ($done && !$plan) {
    $courses = [];
    $bycourse = [];
    foreach (catalog::get_courses() as $course) {
        if (is_enrolled(context_course::instance($course->id), $userid)) {
            $courses[$course->id] = $course;
            $bycourse[$course->id] = catalog::get_materials($course);
        }
    }
    $programs = catalog::programs($courses, $bycourse);
    $result = [
        'text' => get_string('join_done_text', 'local_ruangbelajar', ['count' => count($courses),
            'programs' => count($programs)]),
        'programs' => array_values(array_map(fn($p) => ['name' => $p['name'], 'brand' => $p['brand'],
            'brandname' => $p['brandname'], 'done' => $p['done'], 'total' => $p['total']], $programs)),
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/join', [
    'action' => $url->out(false),
    'sesskey' => sesskey(),
    // Mustache escapes these once.
    'branch' => $code,
    'check' => $check,
    'result' => $result,
    'needposition' => $needposition,
    // Heads/SPV without access do not see the leader program yet; say why.
    'leadnote' => branches::lead_programs() && !branches::sees_lead_programs($userid),
    'error' => $error,
    'haserror' => $error !== '',
    'indexurl' => (new moodle_url('/local/ruangbelajar/index.php'))->out(false),
    'progressurl' => (new moodle_url('/local/ruangbelajar/progress.php'))->out(false),
    // Accounts from the Daftar Akun page got an automatic username: keep it in sight until they know it.
    'username' => get_user_preferences(accounts::PREF_SIGNUP) ? $USER->username : '',
    'mascoturl' => $OUTPUT->image_url('mascot', 'local_ruangbelajar')->out(false),
]);
echo $OUTPUT->footer();