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
 * Faster page changes without turning the site into a single-page app.
 *
 * 1. Prefetch: when a link to a read-only Ruang Belajar page is hovered or touched, Chrome fetches it already
 *    (Speculation Rules); clicking it then opens almost at once. Pages that record something when opened
 *    (material player, quizzes, open memo), downloads and links with a sesskey are never prefetched.
 * 2. A thin progress bar at the top while the next page loads.
 *
 * Written as plain AMD so the same file is used as amd/src and amd/build (no grunt build step needed).
 *
 * @module     local_ruangbelajar/navspeed
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    /** Read-only pages that may be fetched before the click. */
    var PAGES = ['index', 'course', 'progress', 'trainer', 'progressboard', 'report', 'memo', 'manage', 'examreport',
        'secretreport'];

    var bar = null;
    var timer = null;

    /** Add the prefetch rules (browsers without Speculation Rules simply skip this). */
    var prefetch = function() {
        if (!window.HTMLScriptElement || !HTMLScriptElement.supports || !HTMLScriptElement.supports('speculationrules')) {
            return;
        }
        var rules = {
            prefetch: [{
                where: {and: [
                    {or: PAGES.map(function(page) {
                        return {'href_matches': {pathname: '/local/ruangbelajar/' + page + '.php'}};
                    })},
                    {not: {'href_matches': {search: '*sesskey*'}}},
                    {not: {'href_matches': {search: '*download*'}}},
                    {not: {'href_matches': {search: '*action=*'}}},
                    // An open memo: only the list is prefetched.
                    {not: {'href_matches': {pathname: '/local/ruangbelajar/memo.php', search: '*id=*'}}},
                    {not: {'selector_matches': '[target], [download], [data-no-prefetch]'}}
                ]},
                eagerness: 'moderate'
            }]
        };
        var script = document.createElement('script');
        script.type = 'speculationrules';
        script.textContent = JSON.stringify(rules);
        document.head.appendChild(script);
    };

    /** Show the bar (it creeps towards 85% until the next page replaces this one). */
    var start = function() {
        window.clearTimeout(timer);
        bar.classList.remove('is-done');
        bar.classList.add('is-loading');
        // Downloads and cancelled navigations never replace the page: hide the bar again after a while.
        timer = window.setTimeout(stop, 8000);
    };

    var stop = function() {
        window.clearTimeout(timer);
        bar.classList.remove('is-loading');
    };

    /**
     * Whether a click on this link opens another page in this tab.
     *
     * @param {MouseEvent} e
     * @param {HTMLAnchorElement} link
     * @return {boolean}
     */
    var leavesPage = function(e, link) {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
            return false;
        }
        if (link.target && link.target !== '_self' || link.hasAttribute('download')) {
            return false;
        }
        var href = link.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) {
            return false;
        }
        var url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || url.pathname.indexOf('/pluginfile.php') !== -1
                || url.searchParams.has('download')) {
            return false;
        }
        // Same page, other anchor.
        return !(url.pathname === window.location.pathname && url.search === window.location.search && url.hash);
    };

    return {
        init: function() {
            if (bar) {
                return;
            }
            bar = document.createElement('div');
            bar.className = 'rb-navprogress';
            bar.setAttribute('aria-hidden', 'true');
            document.body.appendChild(bar);

            // Bubble phase: confirmation dialogs and other scripts have had their say (defaultPrevented).
            document.addEventListener('click', function(e) {
                var link = e.target.closest ? e.target.closest('a[href]') : null;
                if (link && leavesPage(e, link)) {
                    start();
                }
            });
            document.addEventListener('submit', function(e) {
                var form = e.target;
                if (!e.defaultPrevented && form.tagName === 'FORM' && (!form.target || form.target === '_self')) {
                    start();
                }
            });
            // Back / forward from the browser cache.
            window.addEventListener('pageshow', stop);

            prefetch();
        }
    };
});
