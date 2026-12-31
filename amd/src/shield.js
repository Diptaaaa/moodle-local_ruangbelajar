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
 * Shield on secret materials.
 *
 * The content is covered as soon as the page is left (other app, recent apps, screen off, a snipping tool taking
 * the focus, PrtScn); print, save, copy, right click and dragging are blocked; these events are sent to the server.
 * The screenshot buttons of a phone cannot be seen by a web page: the watermark covers that case.
 *
 * Written as plain AMD so the same file is used as amd/src and amd/build (no grunt build step needed).
 *
 * @module     local_ruangbelajar/shield
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    /** Seconds between two reports of the same event. */
    var QUIET = 15;

    var config = null;
    var curtain = null;
    var sent = {};
    var leaving = false;

    /**
     * Report an event (at most once per QUIET seconds per kind).
     *
     * @param {string} event
     */
    var send = function(event) {
        var now = Date.now();
        if (sent[event] && now - sent[event] < QUIET * 1000) {
            return;
        }
        sent[event] = now;
        var body = new URLSearchParams({sesskey: config.sesskey, cmid: config.cmid, event: event});
        if (navigator.sendBeacon) {
            navigator.sendBeacon(config.endpoint, body);
        } else {
            fetch(config.endpoint, {method: 'POST', body: body, credentials: 'same-origin', keepalive: true})
                .catch(function() {
                    return null;
                });
        }
    };

    /** Put the curtain where it is seen (inside the full-screen element when there is one). */
    var place = function() {
        var host = document.fullscreenElement || document.body;
        if (curtain.parentNode !== host) {
            host.appendChild(curtain);
        }
    };

    /**
     * Cover the content.
     *
     * @param {string} [event] event to report
     */
    var cover = function(event) {
        place();
        curtain.hidden = false;
        document.documentElement.classList.add('rb-shield-covered');
        if (event) {
            send(event);
        }
    };

    /** Uncover, only when the page is really back in front. */
    var uncover = function() {
        if (document.visibilityState !== 'visible') {
            return;
        }
        curtain.hidden = true;
        document.documentElement.classList.remove('rb-shield-covered');
    };

    /**
     * Build the curtain.
     *
     * @return {HTMLElement}
     */
    var build = function() {
        var el = document.createElement('div');
        el.className = 'rb-shield-curtain';
        el.hidden = true;
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('aria-labelledby', 'rb-shield-title');
        var box = document.createElement('div');
        box.className = 'rb-shield-box';
        var icon = document.createElement('i');
        icon.className = 'fa fa-lock';
        icon.setAttribute('aria-hidden', 'true');
        var title = document.createElement('h2');
        title.id = 'rb-shield-title';
        title.textContent = config.strings.title;
        var text = document.createElement('p');
        text.textContent = config.strings.body;
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-primary';
        button.textContent = config.strings.resume;
        button.addEventListener('click', uncover);
        box.append(icon, title, text, button);
        el.appendChild(box);
        return el;
    };

    return {
        /**
         * Start the shield.
         *
         * @param {Object} cfg {cmid, endpoint, sesskey, strings: {title, body, resume, blocked}}
         */
        init: function(cfg) {
            if (config) {
                return;
            }
            config = cfg;
            curtain = build();
            place();

            // Going to another page of the LMS is not "leaving" (beforeunload / pagehide come first).
            ['beforeunload', 'pagehide'].forEach(function(type) {
                window.addEventListener(type, function() {
                    leaving = true;
                });
            });
            window.addEventListener('pageshow', function() {
                leaving = false;
            });

            // Leaving the page: other app, recent apps, screen off, another tab.
            document.addEventListener('visibilitychange', function() {
                if (document.visibilityState === 'hidden' && !leaving) {
                    cover('leave');
                }
            });
            // The window loses the focus (snipping tool, screen recorder window). Not when the focus moves into
            // the video player itself (YouTube / Google Drive are frames inside the page).
            window.addEventListener('blur', function() {
                window.setTimeout(function() {
                    var active = document.activeElement;
                    if (leaving || (active && active.tagName === 'IFRAME' && active.closest('[data-region="rb-videobox"]'))) {
                        return;
                    }
                    cover('leave');
                }, 0);
            });

            // Keys: PrtScn (laptops), print and save.
            var keys = function(e) {
                var key = (e.key || '').toLowerCase();
                if (key === 'printscreen') {
                    cover('printscreen');
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(config.strings.blocked).catch(function() {
                            return null;
                        });
                    }
                    return;
                }
                if ((e.ctrlKey || e.metaKey) && (key === 'p' || key === 's')) {
                    e.preventDefault();
                    send(key === 'p' ? 'print' : 'save');
                }
            };
            document.addEventListener('keydown', keys, true);
            document.addEventListener('keyup', function(e) {
                if ((e.key || '').toLowerCase() === 'printscreen') {
                    keys(e);
                }
            }, true);
            window.addEventListener('beforeprint', function() {
                cover('print');
            });

            // Copy, right click / long press menu, dragging pictures out.
            ['copy', 'cut'].forEach(function(type) {
                document.addEventListener(type, function(e) {
                    e.preventDefault();
                    send('copy');
                }, true);
            });
            document.addEventListener('contextmenu', function(e) {
                e.preventDefault();
            }, true);
            document.addEventListener('dragstart', function(e) {
                e.preventDefault();
            }, true);
            document.addEventListener('fullscreenchange', function() {
                if (!curtain.hidden) {
                    place();
                }
            });
        }
    };
});
