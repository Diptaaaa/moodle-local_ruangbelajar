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
 * "Panel Trainer": shortcuts for the PIC/Trainer (accounts, programs, reports), work waiting for grading,
 * and the branches with their join names.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_ruangbelajar\local\accounts;
use local_ruangbelajar\local\board;
use local_ruangbelajar\local\brands;
use local_ruangbelajar\local\branches;
use local_ruangbelajar\local\report;

require_login(null, false);
$courses = report::courses();
if (!$courses) {
    require_capability('local/ruangbelajar:viewreports', context_system::instance());
}
$syscontext = context_system::instance();

$url = new moodle_url('/local/ruangbelajar/trainer.php');
$PAGE->set_context($syscontext);
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('trainer_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar_trainer');
$PAGE->add_body_class('local-ruangbelajar rb-trainer-page');

// Background requests from local_ruangbelajar/quick (tabs and the forms of the Akun, Ujian and Cabang tabs): rbajax=1
// answers with JSON instead of a page. An action answers where to go and the notice (with a dialog title when the notice
// must stay until it is closed, like a temporary password); a page request answers the rendered panel.
$ajax = optional_param('rbajax', 0, PARAM_BOOL);
$done = function(moodle_url $to, string $message = '', string $type = \core\output\notification::NOTIFY_SUCCESS,
        string $dialog = '', string $copy = '') use ($ajax) {
    if ($ajax) {
        @header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['redirect' => $to->out(false), 'message' => $message, 'type' => $type, 'dialog' => $dialog,
            'copy' => $copy]);
        die;
    }
    redirect($to, $message !== '' ? $message : null, null, $type);
};
$nwarning = \core\output\notification::NOTIFY_WARNING;
$nerror = \core\output\notification::NOTIFY_ERROR;
$ninfo = \core\output\notification::NOTIFY_INFO;
$nsuccess = \core\output\notification::NOTIFY_SUCCESS;

// Add a branch to the classes of its brands (and the classes for all brands).
$newbranch = optional_param('newbranch', '', PARAM_TEXT);
$newkey = optional_param('newkey', '', PARAM_TEXT);
$brandsurl = new moodle_url($url, ['tab' => 'branches'], 'rb-branches');
if ($newbranch !== '' && confirm_sesskey()) {
    $name = trim(preg_replace('/\s+/u', ' ', $newbranch));
    $codes = array_values(array_intersect(array_keys(brands::LIST), optional_param_array('newbrands', [], PARAM_ALPHA)));
    if (!$codes) {
        $done($brandsurl, get_string('branch_err_nobrand', 'local_ruangbelajar', s($name)), $nwarning);
    }
    brands::set_branch($name, $codes);
    [$added, $key] = branches::add($name, brands::courses_for_branch($courses, $name), $newkey);
    // A branch that already existed may now leave classes of other brands.
    [, $removed] = brands::sync_branch($name, $courses);
    $done($brandsurl, $added || $removed
        ? get_string('branch_added_brands', 'local_ruangbelajar', ['name' => s($name), 'count' => $added, 'key' => s($key),
            'brands' => s(brands::names($codes))])
        : get_string('branch_notadded', 'local_ruangbelajar', s($name)), $added || $removed ? $nsuccess : $nwarning);
}

// Brands of an existing branch: it moves to the classes of those brands.
$brandbranch = optional_param('brandbranch', '', PARAM_TEXT);
if ($brandbranch !== '' && confirm_sesskey()) {
    $codes = array_values(array_intersect(array_keys(brands::LIST), optional_param_array('brands', [], PARAM_ALPHA)));
    if (!$codes) {
        $done($brandsurl, get_string('branch_err_nobrand', 'local_ruangbelajar', s($brandbranch)), $nwarning);
    }
    brands::set_branch($brandbranch, $codes);
    [$added, $removed, $closed] = brands::sync_branch($brandbranch, $courses);
    $done($brandsurl, get_string('branch_brands_saved', 'local_ruangbelajar', ['name' => s($brandbranch),
        'brands' => s(brands::names($codes)), 'added' => $added, 'removed' => $removed])
        . ($closed ? get_string('branch_brands_closed', 'local_ruangbelajar', $closed) : ''));
}

// Members of a branch out of the classes of brands the branch no longer has.
$cleanbranch = optional_param('cleanbranch', '', PARAM_TEXT);
if ($cleanbranch !== '' && confirm_sesskey()) {
    [$removed, $classes] = brands::remove_branch_wrong($cleanbranch, $courses);
    $done($brandsurl, get_string('branch_cleaned', 'local_ruangbelajar', ['name' => s($cleanbranch), 'removed' => $removed,
        'classes' => $classes]), $classes ? $nsuccess : $ninfo);
}

// New join code for a branch.
$rotate = optional_param('rotate', '', PARAM_TEXT);
if ($rotate !== '' && confirm_sesskey()) {
    [$changed, $code] = branches::rotate_code($rotate, $courses);
    $done(new moodle_url($url, ['tab' => 'branches'], 'rb-branches'), $changed
        ? get_string('branch_rotated', 'local_ruangbelajar', ['name' => s($rotate), 'key' => s($code), 'count' => $changed])
        : get_string('branch_notrotated', 'local_ruangbelajar', s($rotate)), $changed ? $nsuccess : $nwarning);
}

// Rename a branch everywhere, or delete a branch nobody uses (site-level PIC/Trainer only: it touches every class).
$renamebranch = optional_param('renamebranch', '', PARAM_TEXT);
if ($renamebranch !== '' && confirm_sesskey()) {
    require_capability('local/ruangbelajar:managebranches', $syscontext);
    $to = trim(preg_replace('/\s+/u', ' ', optional_param('renameto', '', PARAM_TEXT)));
    [$ok, $info] = branches::rename($renamebranch, $to);
    $done($brandsurl, $ok
        ? get_string('branch_renamed', 'local_ruangbelajar', ['old' => s($renamebranch), 'new' => s($to), 'count' => $info])
        : get_string('branch_rename_err_' . $info, 'local_ruangbelajar', s($info === 'exists' ? $to : $renamebranch)),
        $ok ? $nsuccess : $nwarning);
}
$deletebranch = optional_param('deletebranch', '', PARAM_TEXT);
if ($deletebranch !== '' && confirm_sesskey()) {
    require_capability('local/ruangbelajar:managebranches', $syscontext);
    [$ok, $info] = branches::delete($deletebranch);
    if ($ok) {
        $done($brandsurl, get_string('branch_deleted', 'local_ruangbelajar', ['name' => s($deletebranch), 'count' => $info]));
    }
    $done($brandsurl, is_array($info)
        ? get_string('branch_delete_blocked', 'local_ruangbelajar', ['name' => s($deletebranch),
            'uses' => local_ruangbelajar_branch_uses($info)])
        : get_string('branch_rename_err_notfound', 'local_ruangbelajar', s($deletebranch)), $nwarning);
}

/**
 * "3 karyawan di kelas, 1 akses Pantau Progres": what still uses a branch, in words.
 *
 * @param array $usage from branches::usage()
 * @return string
 */
function local_ruangbelajar_branch_uses(array $usage): string {
    $parts = [];
    foreach (['members', 'profiles', 'access'] as $kind) {
        if (!empty($usage[$kind])) {
            $parts[] = get_string('branch_use_' . $kind, 'local_ruangbelajar', $usage[$kind]);
        }
    }
    return implode(', ', $parts);
}

// Exams: exam mode on/off, exit limit, new password.
$examcmid = optional_param('examcmid', 0, PARAM_INT);
if ($examcmid && confirm_sesskey()) {
    $examurl = new moodle_url($url, ['tab' => 'exams'], 'rb-exams');
    $cm = get_coursemodule_from_id('quiz', $examcmid, 0, false, IGNORE_MISSING);
    if (!$cm || !isset($courses[$cm->course])
            || !has_capability('moodle/course:manageactivities', context_module::instance($cm->id))) {
        $done($examurl, get_string('exam_notallowed', 'local_ruangbelajar'), \core\output\notification::NOTIFY_ERROR);
    }
    $name = format_string($cm->name);
    $action = optional_param('examaction', '', PARAM_ALPHA);
    if ($action === 'on') {
        \local_ruangbelajar\local\exam::enable($cm, optional_param('maxexits', 3, PARAM_INT));
        $message = get_string('exam_enabled', 'local_ruangbelajar', $name);
    } else if ($action === 'off') {
        \local_ruangbelajar\local\exam::disable((int) $cm->id);
        $message = get_string('exam_disabled', 'local_ruangbelajar', $name);
    } else if ($action === 'max') {
        \local_ruangbelajar\local\exam::enable($cm, max(0, min(20, optional_param('maxexits', 3, PARAM_INT))));
        $message = get_string('exam_maxsaved', 'local_ruangbelajar', $name);
    } else if ($action === 'password') {
        $message = get_string('exam_newpassword', 'local_ruangbelajar', ['name' => $name,
            'password' => \local_ruangbelajar\local\exam::new_password($cm)]);
    } else {
        $done($examurl);
    }
    $done($examurl, $message);
}

// Employee accounts: suspend / reactivate, temporary password.
$canaccounts = accounts::can_manage();
$grantpreview = null;
$resetpreview = null;
if ($canaccounts && data_submitted() && confirm_sesskey()) {
    $accountsurl = new moodle_url($url, ['tab' => 'accounts'], 'rb-accounts');
    $suspendid = optional_param('suspend', 0, PARAM_INT);
    $activateid = optional_param('activate', 0, PARAM_INT);
    if ($suspendid || $activateid) {
        $target = $DB->get_record('user', ['id' => $suspendid ?: $activateid, 'deleted' => 0]);
        if (!$target || !accounts::is_manageable($target)) {
            $done($accountsurl, get_string('account_notallowed', 'local_ruangbelajar'), $nerror);
        }
        accounts::set_suspended($target, (bool) $suspendid);
        $done($accountsurl, get_string($suspendid ? 'account_suspended' : 'account_activated', 'local_ruangbelajar',
            s(fullname($target))));
    }
    // Pantau Progres access for SPV and outlet heads.
    $revoke = optional_param('revokeaccess', 0, PARAM_INT);
    if ($revoke) {
        $target = $DB->get_record('user', ['id' => $revoke]);
        $revoked = board::revoke($revoke);
        // Without access the classes for outlet heads and SPV are no longer theirs either.
        $left = $revoked ? branches::clean_lead_programs($revoke) : 0;
        $done(new moodle_url($url, ['tab' => 'accounts'], 'rb-access'), get_string($revoked ? 'access_revoked' : 'access_revoke_none',
            'local_ruangbelajar', $target ? s(fullname($target)) : '')
            . ($left ? ' ' . get_string('access_revoked_lead', 'local_ruangbelajar', $left) : ''), $revoked ? $nsuccess : $ninfo);
    }
    // An SPV with several outlets loses one.
    $removefrom = optional_param('removeoutlet', 0, PARAM_INT);
    if ($removefrom) {
        $outlet = optional_param('outlet', '', PARAM_TEXT);
        $target = $DB->get_record('user', ['id' => $removefrom]);
        $left = $target ? board::remove_outlet($removefrom, $outlet) : null;
        $done(new moodle_url($url, ['tab' => 'accounts'], 'rb-access'), $left === null
            ? get_string('access_outletnotremoved', 'local_ruangbelajar')
            : get_string('access_outletremoved', 'local_ruangbelajar', ['outlet' => s($outlet),
                'name' => s(fullname($target)), 'left' => s(implode(', ', $left))]), $left === null ? $ninfo : $nsuccess);
    }
    $grantnik = optional_param('grantnik', '', PARAM_TEXT);
    if (trim($grantnik) !== '') {
        $accessurl = new moodle_url($url, ['tab' => 'accounts'], 'rb-access');
        $role = optional_param('grantrole', '', PARAM_ALPHA);
        $outletname = optional_param('grantoutlet', '', PARAM_TEXT);
        $target = accounts::find_by_nik($grantnik);
        $error = '';
        if (!$target) {
            $error = get_string('account_notfound', 'local_ruangbelajar', s(trim($grantnik)));
        } else if (!accounts::is_manageable($target)) {
            $error = get_string('account_notallowed', 'local_ruangbelajar');
        } else if (!in_array($role, [board::ROLE_SPV, board::ROLE_HEAD], true)) {
            $error = get_string('access_err_role', 'local_ruangbelajar');
        } else if ($outletname === '*' ? $role !== board::ROLE_SPV : !in_array($outletname, accounts::outlets(), true)) {
            $error = get_string('access_err_outlet', 'local_ruangbelajar');
        }
        if ($error !== '') {
            redirect($accessurl, $error, null, \core\output\notification::NOTIFY_ERROR);
        }
        $current = $DB->get_record(board::TABLE, ['userid' => $target->id]) ?: null;
        $after = board::outlets_after($current, $role, $outletname);
        $label = fn(array $o) => $o ? implode(', ', $o) : get_string('board_alloutlets', 'local_ruangbelajar');
        if (!optional_param('grantconfirm', 0, PARAM_BOOL)) {
            // Show who this is and what the access becomes, and save only after "Ya, beri akses".
            require_once($CFG->dirroot . '/user/profile/lib.php');
            profile_load_custom_fields($target);
            $nowoutlets = $current ? board::outlet_list($current->outlets) : null;
            // Warn whenever an outlet the person holds now is not in the new access.
            $warn = '';
            $lost = $current && $nowoutlets && $after ? array_values(array_diff($nowoutlets, $after)) : [];
            if ($lost) {
                $warn = get_string('access_confirm_warn_replace', 'local_ruangbelajar', implode(', ', $lost))
                    . ($role === board::ROLE_HEAD ? ' ' . get_string('access_confirm_warn_headone', 'local_ruangbelajar') : '');
            } else if ($current && !$nowoutlets && $after) {
                $warn = get_string('access_confirm_warn_narrow', 'local_ruangbelajar');
            }
            $grantpreview = [
                'name' => fullname($target),
                'username' => $target->username,
                'profile' => implode(' · ', array_filter([trim((string) ($target->profile['posisi'] ?? '')),
                    trim((string) ($target->profile['outlet'] ?? ''))])) ?: '–',
                'now' => $current ? get_string('board_role_' . $current->role, 'local_ruangbelajar') . ': '
                    . $label($nowoutlets) : get_string('access_confirm_none', 'local_ruangbelajar'),
                'after' => get_string('board_role_' . $role, 'local_ruangbelajar') . ': ' . $label($after),
                'warn' => $warn,
                // The access does not change the profile position (a Kitchen Crew made outlet head stays
                // Kitchen Crew in reports and filters).
                'posnote' => in_array(trim((string) ($target->profile['posisi'] ?? '')), brands::CREW_POSITIONS, true)
                    ? get_string('access_confirm_position', 'local_ruangbelajar', s(trim($target->profile['posisi'])))
                    : '',
                'grantnik' => $target->username,
                'grantrole' => $role,
                'grantoutlet' => $outletname,
            ];
        } else {
            $granted = board::grant($target, $role, $outletname);
            \local_ruangbelajar\local\notify::access_granted((int) $target->id, $role, $granted);
            redirect($accessurl, get_string('access_granted', 'local_ruangbelajar', ['name' => s(fullname($target)),
                'role' => get_string('board_role_' . $role, 'local_ruangbelajar'), 'outlets' => s($label($granted))]),
                null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }

    $resetnik = optional_param('resetnik', '', PARAM_TEXT);
    if (trim($resetnik) !== '') {
        $reseturl = new moodle_url($url, ['tab' => 'accounts'], 'rb-reset');
        $target = accounts::find_by_nik($resetnik);
        if (!$target) {
            $done($reseturl, get_string('account_notfound', 'local_ruangbelajar', s(trim($resetnik))), $nerror);
        }
        if (!accounts::is_manageable($target)) {
            $done($reseturl, get_string('account_notallowed', 'local_ruangbelajar'), $nerror);
        }
        if (!optional_param('resetconfirm', 0, PARAM_BOOL)) {
            // Show whose password this is first: a typo must not reset someone else's password.
            require_once($CFG->dirroot . '/user/profile/lib.php');
            profile_load_custom_fields($target);
            $resetpreview = [
                'name' => fullname($target),
                'username' => $target->username,
                'profile' => implode(' · ', array_filter([trim((string) ($target->profile['posisi'] ?? '')),
                    trim((string) ($target->profile['outlet'] ?? ''))])) ?: '–',
                'lastaccess' => $target->lastaccess ? userdate($target->lastaccess, get_string('strftimedatetimeshort', 'langconfig'))
                    : get_string('never'),
                'suspended' => !empty($target->suspended),
                'resetnik' => $target->username,
            ];
        } else {
            $temp = accounts::set_temporary_password($target);
        // The temporary password stays in a dialog until it is closed (a toast would disappear too soon).
        $done($reseturl, get_string('account_resetdone', 'local_ruangbelajar', ['name' => s(fullname($target)),
            'nik' => s($target->idnumber !== '' ? $target->idnumber : $target->username), 'password' => s($temp)]),
            $nsuccess, get_string('accounts_reset', 'local_ruangbelajar'), $temp);
        }
    }
}

// Which part of the panel is shown.
$tabs = ['summary', 'accounts', 'exams', 'branches'];
if (!$canaccounts) {
    $tabs = array_values(array_diff($tabs, ['accounts']));
}
$tab = optional_param('tab', 'summary', PARAM_ALPHA);
if (!in_array($tab, $tabs, true)) {
    $tab = 'summary';
}
if ($grantpreview || $resetpreview) {
    $tab = 'accounts';
}
$taburl = fn(string $t, string $anchor = '') => (new moodle_url($url, $t === 'summary' ? [] : ['tab' => $t],
    $anchor !== '' ? $anchor : null))->out(false);

$tile = fn(string $key, string $icon, moodle_url $link, string $tone = '', bool $moodle = false) => [
    'title' => get_string('tile_' . $key, 'local_ruangbelajar'),
    'desc' => get_string('tile_' . $key . '_desc', 'local_ruangbelajar'),
    'icon' => $icon, 'url' => $link->out(false), 'tone' => $tone, 'moodle' => $moodle,
];
// Accounts: Moodle's own pages, shown with the account tools (or on the overview if there is no accounts tab).
$accounttiles = [];
if (has_capability('moodle/user:create', $syscontext)) {
    $accounttiles[] = $tile('adduser', 'fa-user-plus', new moodle_url('/user/editadvanced.php', ['id' => -1]), 'red', true);
}
if (has_capability('moodle/site:uploadusers', $syscontext)) {
    $accounttiles[] = $tile('uploadusers', 'fa-file-csv', new moodle_url('/admin/tool/uploaduser/index.php'), '', true);
}
if (has_any_capability(['moodle/user:update', 'moodle/user:delete'], $syscontext)) {
    $accounttiles[] = $tile('users', 'fa-users', new moodle_url('/admin/user.php'), '', true);
}
$accountgroup = $accounttiles ? ['title' => get_string('tiles_accounts', 'local_ruangbelajar'), 'tiles' => $accounttiles] : null;

// Tabs: one row of four on phones (icon above a short label); a red dot on "Akun" while new accounts wait for a class.
$tabicons = ['summary' => 'fa-gauge-high', 'accounts' => 'fa-id-card', 'exams' => 'fa-shield-halved', 'branches' => 'fa-store'];
[$signuptotal, $waiting] = $canaccounts ? accounts::recent_signup_counts() : [0, 0];
$initials = core_text::strtoupper(core_text::substr((string) $USER->firstname, 0, 1)
    . core_text::substr((string) $USER->lastname, 0, 1));

$context = [
    'firstname' => s($USER->firstname),
    'initials' => $initials,
    'action' => $url->out(false),
    'sesskey' => sesskey(),
    'canaccounts' => $canaccounts,
    'tabs' => array_map(fn($t) => ['label' => get_string('trainer_tab_' . $t, 'local_ruangbelajar'),
        'short' => get_string('trainer_tabshort_' . $t, 'local_ruangbelajar'), 'icon' => $tabicons[$t],
        'dot' => $t === 'accounts' && $waiting > 0, 'url' => $taburl($t), 'active' => $t === $tab], $tabs),
    'tab_' . $tab => true,
];

if ($tab === 'summary') {
    // Programs and materials.
    $groups = [];
    $learningtiles = [$tile('programs', 'fa-layer-group', new moodle_url('/local/ruangbelajar/index.php'), 'red')];
    if (has_capability('moodle/course:create', $syscontext)) {
        $learningtiles[] = $tile('newcourse', 'fa-square-plus', new moodle_url('/local/ruangbelajar/newclass.php'));
    }
    $learningtiles[] = $tile('allcourses', 'fa-sitemap', new moodle_url('/course/index.php'), '', true);
    // Reports.
    $groups[] = ['title' => get_string('tiles_reports', 'local_ruangbelajar'), 'tiles' => [
        $tile('board', 'fa-bars-progress', new moodle_url('/local/ruangbelajar/progressboard.php'), 'red'),
        $tile('report', 'fa-chart-column', new moodle_url('/local/ruangbelajar/report.php')),
        $tile('certs', 'fa-award', new moodle_url('/local/ruangbelajar/report.php',
            ['tab' => 'certificates', 'preset' => 'thisyear'])),
        $tile('verify', 'fa-qrcode', new moodle_url('/local/ruangbelajar/verify.php')),
        $tile('secretreport', 'fa-lock', new moodle_url('/local/ruangbelajar/secretreport.php')),
    ]];
    $groups[] = ['title' => get_string('tiles_learning', 'local_ruangbelajar'), 'tiles' => $learningtiles];
    if ($accountgroup && !$canaccounts) {
        $groups[] = $accountgroup;
    }

    // Most waiting first (the list shows 5, then everything with "Tampilkan semua").
    $tograde = array_map(fn($r) => $r + ['kindlabel' => get_string('type_' . $r['kind'], 'local_ruangbelajar')],
        report::to_grade($courses));
    usort($tograde, fn($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

    // Needs action: four counters, each a link to where the work is done.
    $todo = [['key' => 'tograde', 'icon' => 'fa-hourglass-half', 'value' => array_sum(array_column($tograde, 'count')),
        'url' => '#rb-tograde']];
    if ($canaccounts) {
        $todo[] = ['key' => 'notjoined', 'icon' => 'fa-user-clock',
            'value' => $waiting,
            'url' => $taburl('accounts', 'rb-accounts')];
    }
    $todo[] = ['key' => 'flagged', 'icon' => 'fa-user-shield',
        'value' => array_sum(array_column(array_filter(\local_ruangbelajar\local\exam::quizzes($courses),
            fn($q) => $q['enabled']), 'flagged')),
        'url' => (new moodle_url('/local/ruangbelajar/examreport.php'))->out(false)];
    $todo[] = ['key' => 'lagging', 'icon' => 'fa-triangle-exclamation',
        'value' => board::summary(board::people($courses, null))->lagging,
        'url' => (new moodle_url('/local/ruangbelajar/progressboard.php'))->out(false)];
    $context += [
        'todo' => array_map(fn($t) => $t + ['label' => get_string('todo_' . $t['key'], 'local_ruangbelajar'),
            'alert' => $t['value'] > 0, 'clear' => get_string('todo_clear', 'local_ruangbelajar')], $todo),
        'groups' => $groups,
        'tograde' => $tograde,
        'hastograde' => !empty($tograde),
    ];
} else if ($tab === 'accounts') {
    $newaccounts = accounts::recent_signups();
    $grants = board::grants();
    // Filter chips and the search box of the list: the server hides what does not match (so they work without
    // JavaScript); local_ruangbelajar/quick filters the same way in the browser and shows 10 at a time.
    $acc = optional_param('acc', '', PARAM_ALPHA);
    $acc = in_array($acc, ['notjoined', 'samename', 'suspended'], true) ? $acc : '';
    $accq = core_text::strtolower(trim(optional_param('accq', '', PARAM_TEXT)));
    $accfits = fn(array $r, string $key) => match ($key) {
        'notjoined' => !$r['joined'],
        'samename' => $r['samename'],
        'suspended' => $r['suspended'],
        default => true,
    };
    $found = array_filter($newaccounts, fn($r) => $accq === ''
        || (bool) array_filter(explode("\n", $r['searchkey']), fn($part) => str_contains($part, $accq)));
    $accchips = [];
    foreach (['' => 'all', 'notjoined' => 'notjoined', 'samename' => 'samename', 'suspended' => 'suspended'] as $key => $label) {
        $count = count(array_filter($found, fn($r) => $accfits($r, $key)));
        $inlist = count(array_filter($newaccounts, fn($r) => $accfits($r, $key)));
        if ($key !== '' && $key !== 'notjoined' && !$inlist) {
            // "Nama sama" and "Nonaktif" only show up when the list has such accounts.
            continue;
        }
        $accchips[] = ['key' => $key, 'label' => get_string('accounts_chip_' . $label, 'local_ruangbelajar'), 'count' => $count,
            'active' => $key === $acc, 'url' => (new moodle_url($url, array_filter(['tab' => 'accounts', 'acc' => $key,
                'accq' => $accq]), 'rb-accounts'))->out(false)];
    }
    $shownaccounts = array_filter($found, fn($r) => $accfits($r, $acc));
    $canlistusers = has_any_capability(['moodle/user:update', 'moodle/user:delete'], $syscontext);
    $context += [
        'accountgroup' => $accountgroup,
        'signupurl' => (new moodle_url('/local/ruangbelajar/signup.php'))->out(false),
        'grants' => $grants,
        'hasgrants' => !empty($grants),
        'grantoutlets' => array_map(fn($o) => ['value' => $o], accounts::outlets()),
        'grantpreview' => $grantpreview,
        'resetpreview' => $resetpreview,
        'newaccounts' => array_map(fn($r, $k) => $r + ['profileurl' => (new moodle_url('/user/profile.php',
            ['id' => $r['id']]))->out(false), 'hidden' => !isset($shownaccounts[$k])], $newaccounts, array_keys($newaccounts)),
        'hasnewaccounts' => !empty($newaccounts),
        'accountsummary' => get_string('accounts_summary', 'local_ruangbelajar', ['count' => $signuptotal,
            'days' => accounts::RECENT_DAYS, 'notjoined' => $waiting]),
        'accchips' => $accchips,
        'acc' => $acc,
        'accq' => $accq,
        'accnomatch' => !$shownaccounts,
        'acctabsurl' => $url->out(false),
        // Only the newest RECENT_LIMIT are loaded: say so, and where the others are.
        'acclimit' => $signuptotal > count($newaccounts) ? get_string($canlistusers ? 'accounts_limit_link' : 'accounts_limit',
            'local_ruangbelajar', ['shown' => count($newaccounts), 'total' => $signuptotal,
            'url' => (new moodle_url('/admin/user.php'))->out(false)]) : '',
    ];
} else if ($tab === 'exams') {
    $exams = array_map(fn($q) => $q + [
        'reporturl' => (new moodle_url('/local/ruangbelajar/examreport.php', ['cmid' => $q['cmid']]))->out(false),
        'hasflagged' => $q['flagged'] > 0,
        // "Ganti" asks first, and says how many people are in the exam right now.
        'pwconfirm' => ($q['running'] ? get_string('exam_pwconfirm_running', 'local_ruangbelajar', $q['running']) . ' ' : '')
            . get_string('exam_pwconfirm', 'local_ruangbelajar', $q['name']),
        'closetext' => $q['timeclose'] ? userdate($q['timeclose'], get_string('strftimedatetimeshort', 'langconfig')) : '',
        'limittext' => !$q['timelimit'] ? '' : ($q['timelimit'] % MINSECS === 0
            ? get_string('numminutes', 'moodle', $q['timelimit'] / MINSECS) : format_time($q['timelimit'])),
        // Turning exam mode on asks first when the quiz has no closing date or no time limit.
        'onwarn' => ($q['noclose'] || $q['nolimit']) ? get_string('exam_onwarn', 'local_ruangbelajar', ['name' => $q['name'],
            'missing' => implode(get_string('exam_and', 'local_ruangbelajar'), array_merge(
                $q['noclose'] ? [get_string('exam_missing_close', 'local_ruangbelajar')] : [],
                $q['nolimit'] ? [get_string('exam_missing_limit', 'local_ruangbelajar')] : []))]) : '',
    ], \local_ruangbelajar\local\exam::quizzes($courses));
    // Quizzes in exam mode get a full card; the other graded quizzes a compact row with a switch.
    $context += [
        'exams' => $exams,
        'hasexams' => !empty($exams),
        'activeexams' => array_values(array_filter($exams, fn($q) => $q['enabled'])),
        // Search key (quiz and course name) for the search box of the list.
        'otherexams' => array_values(array_map(fn($q) => $q + ['searchkey' => core_text::strtolower($q['name'] . "\n"
            . $q['coursename'])], array_filter($exams, fn($q) => !$q['enabled']))),
        // Counted over all graded quizzes, so the box does not vanish when one goes into exam mode.
        'manyotherexams' => count($exams) > 10,
        'hasotherexams' => (bool) array_filter($exams, fn($q) => !$q['enabled']),
    ];
} else {
    // Branches: join name per program.
    $overview = branches::overview($courses);
    $programs = [];
    foreach ($courses as $c) {
        if (!isset($programs[$c->category])) {
            $cat = core_course_category::get($c->category, IGNORE_MISSING, true);
            $programs[$c->category] = $cat ? $cat->get_formatted_name(['escape' => false]) : '';
        }
    }
    $branchrows = [];
    $canrename = has_capability('local/ruangbelajar:managebranches', $syscontext);
    foreach ($overview as $name => $info) {
        $branchbrands = brands::of_branch($name);
        $usage = $canrename ? branches::usage($name) : [];
        $branchrows[] = [
            'searchkey' => core_text::strtolower($name . "\n" . $info['key']),
            'brandnames' => $branchbrands ? brands::names($branchbrands) : '',
            'brandchecks' => array_map(fn($code) => ['code' => $code, 'label' => brands::LIST[$code],
                'checked' => in_array($code, $branchbrands, true)], array_keys(brands::LIST)),
            'name' => $name,
            'key' => $info['key'],
            // Members left in classes of a brand the branch no longer has.
            'wrongclasses' => ($wrong = count(brands::branch_wrong_classes($name, $courses))),
            'wrongconfirm' => $wrong ? get_string('branch_cleanconfirm', 'local_ruangbelajar', ['name' => $name, 'count' => $wrong]) : '',
            // Rename / delete (site level): a branch can be deleted only when nothing uses it.
            'deletable' => $canrename && array_sum($usage) === 0,
            'uses' => $canrename && array_sum($usage) > 0 ? local_ruangbelajar_branch_uses($usage) : '',
            'cells' => array_map(fn($catid) => ['count' => $info['counts'][$catid] ?? 0, 'program' => $programs[$catid],
                'none' => !isset($info['counts'][$catid])], array_keys($programs)),
        ];
    }
    $context += [
        'programs' => array_map(fn($n) => ['name' => $n], array_values($programs)),
        'branchrows' => $branchrows,
        'hasbranches' => !empty($branchrows),
        // Beyond 6 branches a search box helps to find one.
        'manybranches' => count($branchrows) > 6,
        'canrenamebranch' => $canrename,
        'canaddbranch' => has_capability('local/ruangbelajar:managebranches', $syscontext)
            || (bool) array_filter($courses, fn($c) => has_capability('local/ruangbelajar:managebranches',
                context_course::instance($c->id))),
        'joinurl' => (new moodle_url('/local/ruangbelajar/join.php'))->out(false),
        'brandoptions' => array_map(fn($code) => ['code' => $code, 'label' => brands::LIST[$code]], array_keys(brands::LIST)),
    ];
}

if ($ajax) {
    @header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['html' => $OUTPUT->render_from_template('local_ruangbelajar/trainer', $context)]);
    die;
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/trainer', $context);
echo $OUTPUT->footer();
