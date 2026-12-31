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
 * "Pantau Progres": all outlets -> one outlet (employees with a bar per class) -> one employee (materials and results).
 * PIC/Trainers see all outlets; SPV and outlet heads see the outlets a PIC/Trainer gave them (read only).
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use local_ruangbelajar\local\board;

require_login(null, false);
$access = board::access();
if (!$access) {
    throw new moodle_exception('board_noaccess', 'local_ruangbelajar');
}

$outlet = optional_param('outlet', '', PARAM_TEXT);
$userid = optional_param('user', 0, PARAM_INT);
$programid = optional_param('program', 0, PARAM_INT);
$position = optional_param('position', '', PARAM_TEXT);
$status = optional_param('status', '', PARAM_ALPHA);
$search = optional_param('q', '', PARAM_TEXT);
$sort = optional_param('sort', 'low', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA) === 'excel';
$statuses = ['lagging', board::NOTSTARTED, board::INPROGRESS, board::COMPLETE];
if (!in_array($status, $statuses)) {
    $status = '';
}
// "lagging" and "notstarted" order the branch cards from the "Perlu perhatian" cards of the all-branches view.
if (!in_array($sort, ['low', 'high', 'name', 'lagging', 'notstarted'])) {
    $sort = 'low';
}

// An outlet head (or an SPV with one outlet) goes straight to their outlet.
$single = $access['outlets'] !== null && count($access['outlets']) === 1;
if ($single && $outlet === '' && !$userid) {
    $outlet = $access['outlets'][0];
}
if ($outlet !== '' && !board::in_scope($access, $outlet)) {
    throw new moodle_exception('board_nooutlet', 'local_ruangbelajar');
}

$base = ['program' => $programid, 'position' => $position];
$pageparams = array_filter($base + ['outlet' => $outlet, 'user' => $userid, 'status' => $status, 'q' => $search,
    'sort' => $sort === 'low' ? '' : $sort]);
$url = new moodle_url('/local/ruangbelajar/progressboard.php', $pageparams);
$PAGE->set_context(context_system::instance());
$PAGE->set_url($url);
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('board_title', 'local_ruangbelajar'));
$PAGE->set_primary_active_tab('local_ruangbelajar_board');
$PAGE->add_body_class('local-ruangbelajar rb-board-page');

// Programs (course categories) of the courses in scope. Heads and SPV of some outlets only see the programs that
// have classes for their outlets (an outlet of one brand has no use for the other brands' programs).
$allcourses = $access['courses'];
$programs = [];
$withoutlet = null;
if (!empty($access['outlets']) && $allcourses) {
    [$insql, $inparams] = $DB->get_in_or_equal(array_keys($allcourses), SQL_PARAMS_NAMED);
    $keys = array_map(fn($o) => \local_ruangbelajar\local\branches::key($o), $access['outlets']);
    $withoutlet = [];
    foreach ($DB->get_records_select('groups', "courseid $insql", $inparams, '', 'id, courseid, name') as $g) {
        if (in_array(\local_ruangbelajar\local\branches::key($g->name), $keys, true)) {
            $withoutlet[(int) $g->courseid] = true;
        }
    }
}
foreach ($allcourses as $c) {
    if ($withoutlet !== null && !isset($withoutlet[(int) $c->id])) {
        continue;
    }
    if (!isset($programs[$c->category])) {
        $cat = core_course_category::get($c->category, IGNORE_MISSING, true);
        $programs[$c->category] = $cat ? $cat->get_formatted_name(['escape' => false]) : '';
    }
}
if ($programid && !isset($programs[$programid])) {
    $programid = 0;
}
$courses = array_filter($allcourses, fn($c) => !$programid || $c->category == $programid);

$everyone = board::people($courses, $access['outlets']);
$people = $position === '' ? $everyone : array_filter($everyone, fn($p) => $p->position === $position);

$fmtgrade = fn(?float $g) => $g === null ? '–' : format_float($g, 1);
$lastseen = function(int $time): string {
    if (!$time) {
        return get_string('board_neveractive', 'local_ruangbelajar');
    }
    $days = (int) floor((time() - $time) / DAYSECS);
    return $days < 1 ? get_string('board_activetoday', 'local_ruangbelajar')
        : get_string('board_activedaysago', 'local_ruangbelajar', $days);
};
$tone = fn(int $percent) => $percent >= 100 ? 'green' : ($percent >= 50 ? 'navy' : ($percent > 0 ? 'amber' : 'red'));
$statusinfo = function(stdClass $p): array {
    if ($p->lagging) {
        return ['key' => 'lagging', 'label' => get_string('board_status_lagging', 'local_ruangbelajar')];
    }
    return ['key' => $p->status, 'label' => get_string('board_status_' . $p->status, 'local_ruangbelajar')];
};
$str = fn(string $key, $a = null) => get_string($key, 'local_ruangbelajar', $a);
$boardurl = fn(array $extra) => (new moodle_url('/local/ruangbelajar/progressboard.php',
    array_filter($base + $extra)))->out(false);

// Status split of a group: segments for the stacked bar (each person once, lagging before their own status).
$segments = function(array $group) use ($str): array {
    $rows = [];
    foreach (board::status_counts($group) as $key => $count) {
        $rows[] = ['key' => $key, 'count' => $count, 'show' => $count > 0, 'label' => $str('board_status_' . $key)];
    }
    return $rows;
};

// Summary card: progress ring, people, three small figures and the status bar.
$summarycard = function(array $group) use ($str, $fmtgrade, $segments): array {
    $s = board::summary($group);
    $counts = board::status_counts($group);
    $segs = $segments($group);
    return [
        'percent' => $s->percent,
        'people' => $str('board_chart_people', $s->count),
        'figures' => [
            ['value' => $s->complete, 'label' => $str('board_stat_complete')],
            ['value' => $counts[board::INPROGRESS], 'label' => $str('board_status_inprogress')],
            ['value' => $fmtgrade($s->avggrade), 'label' => $str('board_stat_grade')],
        ],
        'segments' => $segs,
        'statusaria' => implode(', ', array_map(fn($x) => $x['label'] . ' ' . $x['count'], $segs)),
    ];
};

// The two compact charts: materials completed per week, progress per program (per class when one program is chosen).
$charts = function(array $group) use ($courses, $programid, $tone, $str): array {
    $weeks = board::weekly($group, $courses);
    $max = max(array_column($weeks, 'count'));
    $last = count($weeks) - 1;
    $weekrows = [];
    foreach ($weeks as $i => $w) {
        $label = userdate($w['start'], get_string('strftimedateshortmonthabbr', 'langconfig'));
        $weekrows[] = [
            'label' => $i === $last ? $str('board_chart_thisweek') : $label,
            'tip' => $str('board_chart_weektip', ['week' => $label, 'count' => $w['count']]),
            'count' => $w['count'],
            'height' => $max ? max($w['count'] ? 4 : 0, round($w['count'] * 100 / $max, 1)) : 0,
            'current' => $i === $last,
        ];
    }
    $groups = [];
    foreach (board::breakdown($group, $courses, (bool) $programid) as $g) {
        $groups[] = [
            'name' => $g->name,
            'meta' => $g->people ? $str('board_chart_people', $g->people) : '',
            'hasbar' => $g->percent !== null,
            'percent' => (int) $g->percent,
            'tone' => $tone((int) $g->percent),
            'note' => $str($g->people ? 'board_nomaterial' : 'board_chart_nopeople'),
        ];
    }
    return [
        'weeks' => $weekrows,
        'hasweekly' => $max > 0,
        'weeklysub' => $str('board_chart_weeklysub', ['now' => $weeks[$last]['count'], 'last' => $weeks[$last - 1]['count']]),
        'breakdowntitle' => $str($programid ? 'board_chart_classes' : 'board_chart_programs'),
        'groups' => $groups,
    ];
};

// Exam attempts of the last 30 days that the guard flagged, within some outlets (null = all).
$flaggedexams = function(?array $outlets) use ($courses): int {
    $since = time() - 30 * DAYSECS;
    $count = 0;
    foreach ($courses as $course) {
        foreach (get_fast_modinfo($course)->get_instances_of('quiz') as $cm) {
            if ($cm->deletioninprogress || !\local_ruangbelajar\local\exam::get((int) $cm->id)) {
                continue;
            }
            foreach (\local_ruangbelajar\local\exam::report($cm, $outlets) as $row) {
                $count += ($row['flagged'] && $row['start'] >= $since) ? 1 : 0;
            }
        }
    }
    return $count;
};

// "Perlu perhatian": not started, lagging and flagged exams, each a link that narrows the list below.
$attention = function(array $group, ?array $outlets, array $links) use ($str, $flaggedexams): array {
    global $OUTPUT;
    $s = board::summary($group);
    $exams = $flaggedexams($outlets);
    $cards = [
        ['key' => 'notstarted', 'icon' => 'fa-hourglass-start', 'value' => $s->notstarted,
            'label' => $str('board_stat_notstarted'), 'help' => $str('board_att_notstarted_help'), 'url' => $links['notstarted']],
        ['key' => 'lagging', 'icon' => 'fa-triangle-exclamation', 'value' => $s->lagging,
            'label' => $str('board_stat_lagging'), 'help' => $str('board_att_lagging_help', board::lag_days()),
            'url' => $links['lagging']],
        ['key' => 'exam', 'icon' => 'fa-user-shield', 'value' => $exams,
            'label' => $str('board_att_exam'), 'help' => $str('board_att_exam_help'), 'url' => $links['exam']],
    ];
    foreach ($cards as &$c) {
        $c['safe'] = $c['value'] === 0;
    }
    return [
        'cards' => $cards,
        'allgood' => $s->count > 0 && !$s->notstarted && !$s->lagging && !$exams,
        'mascoturl' => $OUTPUT->image_url('mascot', 'local_ruangbelajar')->out(false),
    ];
};

// Positions found among the employees in scope (for the filter).
$positions = array_values(array_unique(array_filter(array_map(fn($p) => $p->position, $everyone))));
natcasesort($positions);

// Branch picker (dropdown with search in the header): "Semua cabang" and every outlet in scope, with progress,
// number of employees and lagging, under the current program/position filters.
$byoutlet = board::by_outlet($people);
foreach ($access['outlets'] ?? \local_ruangbelajar\local\accounts::outlets() as $name) {
    $byoutlet[$name] ??= [];
}
$branchchips = [];
$currentbranch = null;
if (!$single) {
    $branchitem = function(string $label, array $members, string $url, bool $active) use ($str): array {
        $s = board::summary($members);
        return ['name' => $label, 'percent' => $s->percent, 'url' => $url, 'active' => $active,
            'people' => $str('board_chart_people', $s->count), 'lagging' => $s->lagging,
            'laggingtext' => $s->lagging ? $str('board_laggingcount', $s->lagging) : '',
            'key' => board::search_key($label)];
    };
    $branchchips[] = $branchitem($str('board_allbranches'), $people, $boardurl([]), $outlet === '');
    $names = array_filter(array_keys($byoutlet), fn($n) => $n !== '');
    natcasesort($names);
    foreach ($names as $name) {
        $branchchips[] = $branchitem($name, $byoutlet[$name], $boardurl(['outlet' => $name]), $outlet === $name);
    }
    foreach ($branchchips as $chip) {
        if ($chip['active']) {
            $currentbranch = $chip;
        }
    }
}

$context = [
    'action' => (new moodle_url('/local/ruangbelajar/progressboard.php'))->out(false),
    'programs' => array_map(fn($id, $name) => ['value' => $id, 'label' => $name, 'selected' => $id == $programid],
        array_keys($programs), $programs),
    'positions' => array_map(fn($v) => ['value' => $v, 'selected' => $v === $position], array_values($positions)),
    'outlet' => $outlet,
    'lagdays' => board::lag_days(),
    'isadmin' => $access['role'] === 'trainer',
    // A branch or board without employees: the trainer gets the way to the join codes.
    'emptyaction' => $access['role'] === 'trainer' ? ['url' => (new moodle_url('/local/ruangbelajar/trainer.php',
        ['tab' => 'branches']))->out(false), 'label' => get_string('empty_board_action', 'local_ruangbelajar')] : null,
    'rolelabel' => $str('board_role_' . $access['role']),
    'branches' => $branchchips,
    'hasbranches' => count($branchchips) > 1 && !$userid,
    'currentbranch' => $currentbranch,
    'manybranches' => count($branchchips) > 6,
    'downloadurl' => (new moodle_url($url, ['download' => 'excel']))->out(false),
    'examreporturl' => (new moodle_url('/local/ruangbelajar/examreport.php'))->out(false),
    'secretreporturl' => (new moodle_url('/local/ruangbelajar/secretreport.php'))->out(false),
    // Laporan vs Pantau Progres: a pointer to the report for those who may open it.
    'crosslink' => (\local_ruangbelajar\local\report::courses()
        || has_capability('local/ruangbelajar:viewreports', context_system::instance()))
        ? get_string('board_crosslink', 'local_ruangbelajar', (new moodle_url('/local/ruangbelajar/report.php'))->out(false))
        : '',
];

/**
 * Sends the rows as an Excel file and stops.
 *
 * @param string $name part of the file name
 * @param string[] $headers
 * @param array $rows
 */
$sendexcel = function(string $name, array $headers, array $rows) use ($position): void {
    $filename = clean_filename(get_string('board_filename', 'local_ruangbelajar') . '-' . $name
        . ($position !== '' ? '-' . $position : '') . '-' . userdate(time(), '%Y%m%d'));
    \core\dataformat::download_data($filename, 'excel', $headers, $rows);
    die;
};
$initials = function(string $name): string {
    $parts = array_values(array_filter(preg_split('/\s+/u', trim($name))));
    $first = $parts ? core_text::substr($parts[0], 0, 1) : '?';
    $second = count($parts) > 1 ? core_text::substr($parts[count($parts) - 1], 0, 1) : '';
    return core_text::strtoupper($first . $second);
};

if ($userid) {
    // Level 3: one employee.
    $p = $everyone[$userid] ?? null;
    if (!$p) {
        // Not in scope, or not in the chosen program / position: look again without those filters.
        $p = board::people($allcourses, $access['outlets'])[$userid] ?? null;
        if (!$p) {
            throw new moodle_exception('board_nouser', 'local_ruangbelajar');
        }
    }
    $coursecards = [];
    $assessments = [];
    foreach (\local_ruangbelajar\local\report::assessments(array_keys($p->courses), 0, time()) as $a) {
        if ($a->userid == $p->userid) {
            $assessments[$a->courseid][] = $a;
        }
    }
    foreach ($p->courses as $c) {
        $materials = board::materials($allcourses[$c->courseid], $p->userid);
        $exits = \local_ruangbelajar\local\exam::exits_by_quiz($c->courseid, $p->userid);
        $coursecards[] = [
            'name' => $c->name,
            'done' => $c->done, 'total' => $c->total, 'percent' => $c->percent, 'tone' => $tone($c->percent),
            'cert' => $c->cert,
            'materials' => array_map(fn($m) => $m + ['date' => $m['time'] ? userdate($m['time'],
                get_string('strftimedateshort', 'langconfig')) : ''], $materials),
            'hasmaterials' => !empty($materials),
            'assessments' => array_map(fn($a) => [
                'name' => $a->name, 'kind' => get_string('type_' . $a->kind, 'local_ruangbelajar'),
                'grade' => $fmtgrade($a->grade), 'attempts' => $a->attempts, 'status' => $a->status,
                'statuslabel' => get_string('status_' . $a->status, 'local_ruangbelajar'),
                'exits' => $a->module === 'quiz' ? ($exits[$a->instance] ?? 0) : 0,
                'examurl' => $a->module === 'quiz' && !empty($exits[$a->instance]) ? (new moodle_url(
                    '/local/ruangbelajar/examreport.php', ['cmid' => $a->cmid]))->out(false) : '',
                'reviewurl' => $access['role'] === 'trainer' && $a->cmid ? ($a->module === 'quiz'
                    ? new moodle_url('/mod/quiz/report.php', ['id' => $a->cmid, 'mode' => 'overview'])
                    : new moodle_url('/mod/assign/view.php', ['id' => $a->cmid, 'action' => 'grading']))->out(false) : '',
            ], $assessments[$c->courseid] ?? []),
            'hasassessments' => !empty($assessments[$c->courseid]),
            'assessleft' => max(0, $c->assesstotal - count($assessments[$c->courseid] ?? [])),
        ];
    }
    $st = $statusinfo($p);
    $context += [
        'level3' => true,
        'person' => [
            'name' => $p->name, 'nik' => $p->nik, 'outlet' => $p->outlet, 'position' => $p->position,
            'initials' => $initials($p->name),
            'percent' => $p->percent, 'tone' => $tone($p->percent), 'done' => $p->done, 'total' => $p->total,
            'lastseen' => $lastseen($p->lastaccess), 'status' => $st['key'], 'statuslabel' => $st['label'],
            'avggrade' => $fmtgrade($p->avggrade), 'certs' => $p->certs,
        ],
        'courses' => $coursecards,
        'backurl' => $boardurl(['outlet' => $p->outlet]),
        'backlabel' => $p->outlet,
        // Who sees several branches gets the way back as a breadcrumb: Semua cabang › branch.
        'crumbs' => $single ? null : ['items' => array_values(array_filter([
            ['url' => $boardurl([]), 'label' => $str('board_allbranches')],
            $p->outlet !== '' ? ['url' => $boardurl(['outlet' => $p->outlet]), 'label' => $p->outlet] : null,
        ]))],
    ];
} else if ($outlet !== '') {
    // Level 2: one outlet.
    $mine = array_filter($people, fn($p) => $p->outlet === $outlet);
    $q = board::search_key($search);
    $matches = fn($p) => $q === '' || str_contains(board::search_key($p->name), $q)
        || str_contains(board::search_key($p->nik), $q);
    // All people of the branch are rendered in order; the status and search filters only hide rows, so the
    // chips and the name box can filter in the browser (local_ruangbelajar/quick) without reloading.
    uasort($mine, match ($sort) {
        'high' => fn($a, $b) => [$b->percent, $a->name] <=> [$a->percent, $b->name],
        'name' => fn($a, $b) => strnatcasecmp($a->name, $b->name),
        default => fn($a, $b) => [$b->lagging, $a->percent, $a->name] <=> [$a->lagging, $b->percent, $b->name],
    });
    $list = array_filter($mine, function($p) use ($status, $matches) {
        if ($status === 'lagging' && !$p->lagging) {
            return false;
        }
        if ($status !== '' && $status !== 'lagging' && $p->status !== $status) {
            return false;
        }
        return $matches($p);
    });

    if ($download) {
        // One row per employee and class.
        $excel = [];
        foreach ($list as $p) {
            $st = $statusinfo($p);
            foreach ($p->courses as $c) {
                $excel[] = [$p->name, $p->nik, $p->outlet, $p->position, $st['label'], $p->percent . '%', $c->name,
                    $c->done, $c->total, $c->percent . '%', $c->passed, $c->assesstotal, get_string($c->cert ? 'yes' : 'no'),
                    $p->lastaccess ? userdate($p->lastaccess, get_string('strftimedatetimeshort', 'langconfig')) : '-'];
            }
        }
        $sendexcel($outlet, [$str('col_name'), $str('col_nik'), $str('col_branch'), $str('col_position'), $str('col_status'),
            $str('board_col_total'), $str('col_course'), $str('board_col_done'), $str('board_col_materials'),
            $str('board_col_classprogress'), $str('board_col_passed'), $str('board_col_assess'), $str('col_certs'),
            $str('board_lastactive')], $excel);
    }
    $rows = [];
    foreach ($mine as $key => $p) {
        $st = $statusinfo($p);
        $rows[] = [
            'hidden' => !array_key_exists($key, $list),
            'basestatus' => $p->status,
            'searchkey' => board::search_key($p->name) . "\n" . board::search_key((string) $p->nik),
            'name' => $p->name, 'nik' => $p->nik, 'position' => $p->position, 'initials' => $initials($p->name),
            'percent' => $p->percent, 'tone' => $tone($p->percent), 'done' => $p->done, 'total' => $p->total,
            'status' => $st['key'], 'statuslabel' => $st['label'], 'lagging' => $p->lagging,
            'lastseen' => $lastseen($p->lastaccess),
            'quiz' => $str('board_quizpassed', ['passed' => $p->passed, 'total' => $p->assesstotal]),
            'hasquiz' => $p->assesstotal > 0,
            'courses' => array_values(array_map(fn($c) => ['name' => $c->name, 'done' => $c->done, 'total' => $c->total,
                'percent' => $c->percent, 'tone' => $tone($c->percent), 'empty' => $c->total === 0, 'cert' => $c->cert],
                $p->courses)),
            'url' => $boardurl(['user' => $p->userid]),
        ];
    }
    // The "Belum mulai" and "Tertinggal" cards filter the list in place when JavaScript runs.
    $statuslinks = function(array $att): array {
        foreach ($att['cards'] as &$card) {
            $card['statuslink'] = in_array($card['key'], ['notstarted', 'lagging']) ? $card['key'] : '';
        }
        return $att;
    };
    // Status chips with their counts (the search is applied, the status is not).
    $searched = array_filter($mine, $matches);
    $counts = board::status_counts($searched);
    $statuschip = fn(string $key, string $label, int $count) => ['key' => $key, 'label' => $label, 'count' => $count,
        'active' => $status === $key, 'url' => $boardurl(['outlet' => $outlet, 'status' => $key, 'q' => $search,
        'sort' => $sort === 'low' ? '' : $sort]) . '#rb-pd-list'];
    $notstartedall = count(array_filter($searched, fn($p) => $p->status === board::NOTSTARTED));
    $completeall = count(array_filter($searched, fn($p) => $p->status === board::COMPLETE));
    $inprogressall = count(array_filter($searched, fn($p) => $p->status === board::INPROGRESS));
    $context += [
        'level2' => true,
        'attention' => !$mine ? null : $statuslinks($attention($mine, [$outlet], [
            'notstarted' => $boardurl(['outlet' => $outlet, 'status' => board::NOTSTARTED]) . '#rb-pd-list',
            'lagging' => $boardurl(['outlet' => $outlet, 'status' => 'lagging']) . '#rb-pd-list',
            'exam' => $context['examreporturl'],
        ])),
        'summary' => $mine ? $summarycard($mine) : null,
        'charts' => $mine ? $charts($mine) : null,
        'people' => $rows,
        'haspeople' => !empty($rows),
        'nomatch' => empty($list),
        'nopeopleatall' => empty($mine),
        'listtitle' => $str('board_people_title', $outlet),
        'statuschips' => [
            $statuschip('', $str('board_status_all'), count($searched)),
            $statuschip('lagging', $str('board_status_lagging'), $counts['lagging']),
            $statuschip(board::NOTSTARTED, $str('board_status_notstarted'), $notstartedall),
            $statuschip(board::INPROGRESS, $str('board_status_inprogress'), $inprogressall),
            $statuschip(board::COMPLETE, $str('board_status_complete'), $completeall),
        ],
        'status' => $status,
        'canback' => !$single,
        'backurl' => $boardurl([]),
        'search' => $search,
        'sorts' => array_map(fn($s) => ['value' => $s, 'label' => $str('board_sort_' . $s), 'selected' => $s === $sort],
            ['low', 'high', 'name']),
    ];
} else {
    // Level 1: all outlets in scope.
    $rows = [];
    foreach ($byoutlet as $name => $members) {
        $s = board::summary($members);
        $segs = $segments($members);
        $rows[] = [
            'name' => $name !== '' ? $name : $str('report_nobranch'),
            'percent' => $s->percent, 'tone' => $tone($s->percent), 'count' => $s->count,
            'people' => $str('board_chart_people', $s->count),
            'complete' => $s->complete, 'notstarted' => $s->notstarted, 'lagging' => $s->lagging,
            'haslagging' => $s->lagging > 0, 'hasnotstarted' => $s->notstarted > 0,
            'safe' => $s->count > 0 && !$s->lagging && !$s->notstarted,
            'grade' => $fmtgrade($s->avggrade),
            'segments' => $segs,
            'statusaria' => implode(', ', array_map(fn($x) => $x['label'] . ' ' . $x['count'], $segs)),
            'url' => $name !== '' ? $boardurl(['outlet' => $name]) : '',
        ];
    }
    usort($rows, match ($sort) {
        'high' => fn($a, $b) => [$b['percent'], $a['name']] <=> [$a['percent'], $b['name']],
        'name' => fn($a, $b) => strnatcasecmp($a['name'], $b['name']),
        'lagging' => fn($a, $b) => [$b['lagging'], $a['percent'], $a['name']] <=> [$a['lagging'], $b['percent'], $b['name']],
        'notstarted' => fn($a, $b) => [$b['notstarted'], $a['percent'], $a['name']]
            <=> [$a['notstarted'], $b['percent'], $b['name']],
        default => fn($a, $b) => [$a['count'] === 0, -$a['lagging'] - $a['notstarted'], $a['percent'], $a['name']]
            <=> [$b['count'] === 0, -$b['lagging'] - $b['notstarted'], $b['percent'], $b['name']],
    });
    if ($download) {
        $sendexcel($str('board_alloutlets'), [$str('col_branch'), $str('board_stat_people'), $str('board_stat_progress'),
            $str('board_stat_complete'), $str('board_stat_notstarted'), $str('board_stat_lagging'), $str('board_stat_grade')],
            array_map(fn($r) => [$r['name'], $r['count'], $r['percent'] . '%', $r['complete'], $r['notstarted'], $r['lagging'],
                $r['grade']], $rows));
    }
    $context += [
        'level1' => true,
        'attention' => !$people ? null : $attention($people, $access['outlets'], [
            'notstarted' => $boardurl(['sort' => 'notstarted']) . '#rb-pd-list',
            'lagging' => $boardurl(['sort' => 'lagging']) . '#rb-pd-list',
            'exam' => $context['examreporturl'],
        ]),
        'summary' => $people ? $summarycard($people) : null,
        'charts' => $people ? $charts($people) : null,
        'outlets' => $rows,
        'hasoutlets' => !empty($rows),
        'sorts' => array_map(fn($s) => ['value' => $s, 'label' => $str('board_sort_' . $s), 'selected' => $s === $sort],
            ['low', 'lagging', 'notstarted', 'high', 'name']),
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ruangbelajar/progressboard', $context);
echo $OUTPUT->footer();
