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
 * Ruang Belajar player: "Tandai selesai" (manual completion) and the key points accordion.
 *
 * Written as plain AMD so the same file is used as amd/src and amd/build (no grunt build step needed).
 *
 * @module     local_ruangbelajar/player
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/toast', 'core/notification'], function(Ajax, Toast, Notification) {
    'use strict';

    /**
     * Show the done / not done state on every "Tandai selesai" button and on the materials list.
     *
     * @param {HTMLElement} root
     * @param {boolean} done
     */
    var render = function(root, done) {
        root.dataset.done = done ? '1' : '0';
        root.querySelectorAll('[data-action="rb-mark"]').forEach(function(button) {
            button.classList.toggle('is-done', done);
            button.setAttribute('aria-pressed', done ? 'true' : 'false');
            var icon = button.querySelector('i');
            icon.className = 'fa ' + (done ? 'fa-circle-check' : 'fa-check');
            button.querySelector('span').textContent = done ? root.dataset.strIsdone : root.dataset.strMarkdone;
        });
        var pill = root.querySelector('[data-region="donepill"]');
        if (pill) {
            pill.classList.toggle('d-none', !done);
        }
        var current = root.querySelector('.rb-side-item.is-current [data-region="sidecheck"]');
        if (current) {
            current.classList.toggle('d-none', !done);
        }
    };

    /**
     * Toggle manual completion of the activity.
     *
     * @param {HTMLElement} root
     * @param {HTMLElement[]} buttons
     */
    var toggle = function(root, buttons) {
        var done = root.dataset.done !== '1';
        buttons.forEach(function(b) {
            b.disabled = true;
        });
        Ajax.call([{
            methodname: 'core_completion_update_activity_completion_status_manually',
            args: {cmid: parseInt(root.dataset.cmid, 10), completed: done}
        }])[0].then(function(result) {
            if (!result.status) {
                throw new Error('completion not updated');
            }
            render(root, done);
            Toast.add(done ? root.dataset.strMarked : root.dataset.strUnmarked, {type: done ? 'success' : 'info'});
            return result;
        }).catch(function() {
            Notification.addNotification({message: root.dataset.strError, type: 'error'});
        }).then(function() {
            buttons.forEach(function(b) {
                b.disabled = false;
            });
            return null;
        });
    };

    return {
        init: function() {
            var root = document.querySelector('[data-region="rb-player"]');
            if (!root) {
                return;
            }
            var buttons = Array.prototype.slice.call(root.querySelectorAll('[data-action="rb-mark"]'));
            buttons.forEach(function(button) {
                button.addEventListener('click', function() {
                    toggle(root, buttons);
                });
            });

            // "Poin penting" starts folded on phones, open elsewhere.
            var keypoints = root.querySelector('[data-region="keypoints"]');
            if (keypoints && window.matchMedia('(max-width: 767.98px)').matches) {
                keypoints.removeAttribute('open');
            }

            // Videos: full screen on the whole player box (video + watermark), not on the video alone.
            var box = root.querySelector('[data-region="rb-videobox"]');
            var fs = box ? box.querySelector('[data-action="rb-videofs"]') : null;
            if (box) {
                box.addEventListener('contextmenu', function(e) {
                    e.preventDefault();
                });
            }
            if (fs && (!document.fullscreenEnabled || !box.requestFullscreen)) {
                fs.classList.add('d-none');
            } else if (fs) {
                fs.addEventListener('click', function() {
                    if (document.fullscreenElement) {
                        document.exitFullscreen();
                        return;
                    }
                    box.requestFullscreen().then(function() {
                        // Phones turn to landscape when they can.
                        if (window.screen.orientation && window.screen.orientation.lock) {
                            window.screen.orientation.lock('landscape').catch(function() {
                                return null;
                            });
                        }
                        return null;
                    }).catch(function() {
                        return null;
                    });
                });
                document.addEventListener('fullscreenchange', function() {
                    var on = document.fullscreenElement === box;
                    fs.querySelector('i').className = 'fa ' + (on ? 'fa-compress' : 'fa-expand');
                    if (!on && window.screen.orientation && window.screen.orientation.unlock) {
                        try {
                            window.screen.orientation.unlock();
                        } catch (e) {
                            // Not supported here.
                        }
                    }
                });
                // Double-tap / double-click on a video file also uses our full screen.
                var video = box.querySelector('video');
                if (video) {
                    video.addEventListener('dblclick', function(e) {
                        e.preventDefault();
                        fs.click();
                    });
                }
            }

            // Keep the current item of the materials list in view.
            var current = root.querySelector('.rb-side-item.is-current');
            var list = root.querySelector('.rb-side-list');
            if (current && list && list.scrollHeight > list.clientHeight) {
                list.scrollTop = current.offsetTop - list.clientHeight / 2;
            }
        }
    };
});
