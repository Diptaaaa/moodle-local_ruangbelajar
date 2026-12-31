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
 * Small actions without reloading the page.
 *
 * - Kelola Materi: show/hide switch and up/down buttons (AJAX services).
 * - Memo: "Sudah saya baca" (AJAX service).
 * - Panel Trainer: tabs and the forms of the Akun, Ujian and Cabang tabs; the employee account list filters, searches
 *   and shows 10 at a time in the browser, like Menunggu dinilai, Kuis lain and the branches;
 *   the page itself renders the new content
 *   (rbajax=1) so all checks
 *   and texts stay in trainer.php.
 * - Pantau Progres: status chips and name search filter one branch in the browser; another branch, Program,
 *   Position and order load the board in the background and replace it in place.
 *
 * Every link and form keeps working without JavaScript; when a request fails, the normal link/form is used.
 * Written as plain AMD so the same file is used as amd/src and amd/build (no grunt build step needed).
 *
 * @module     local_ruangbelajar/quick
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/toast', 'core/notification', 'core/str'], function(Ajax, Toast, Notification, Str) {
    'use strict';

    /** Toast types for Moodle notification types. */
    var TYPES = {success: 'success', error: 'danger', warning: 'warning', info: 'info'};

    var call = function(methodname, args) {
        return Ajax.call([{methodname: methodname, args: args}])[0];
    };

    var toast = function(message, type) {
        if (message) {
            Toast.add(message, {type: TYPES[type] || 'success'});
        }
    };

    /** A polite live region for changes that get no toast (moving a material). */
    var announce = function(text) {
        var region = document.getElementById('rb-live');
        if (!region) {
            region = document.createElement('div');
            region.id = 'rb-live';
            region.className = 'visually-hidden';
            region.setAttribute('aria-live', 'polite');
            document.body.appendChild(region);
        }
        region.textContent = '';
        setTimeout(function() {
            region.textContent = text;
        }, 50);
    };

    /* ---------- Forms that ask first, with a Moodle dialog instead of the browser's confirm() ---------- */

    var confirmBound = false;

    /**
     * A form with data-rb-confirm (question), data-rb-confirm-title and data-rb-confirm-label (button) asks in a Moodle
     * dialog; after "yes" it is sent with the button that was pressed, so its name and value go along.
     */
    var confirmForms = function() {
        if (confirmBound) {
            return;
        }
        confirmBound = true;
        document.addEventListener('submit', function(e) {
            var form = e.target.closest('form[data-rb-confirm]');
            if (!form || form.dataset.rbConfirmed) {
                return;
            }
            e.preventDefault();
            var submitter = e.submitter || null;
            Notification.deleteCancelPromise(form.dataset.rbConfirmTitle || '', form.dataset.rbConfirm,
                form.dataset.rbConfirmLabel || undefined).then(function() {
                form.dataset.rbConfirmed = '1';
                if (form.requestSubmit) {
                    form.requestSubmit(submitter);
                } else {
                    form.submit();
                }
                return null;
            }).catch(function() {
                return null;
            });
        });
    };

    /* ---------- Forms that still reload the page: send once ---------- */

    var onceBound = false;
    var onceSelectors = ['form[data-rb-once]'];

    /**
     * A second click on a form that reloads the page (Beri akses, Gabung Kelas, hapus memo, hapus materi) does not send
     * it again: after the form is sent its buttons are locked and show "Mengirim…". Coming back with the browser's Back
     * button unlocks them.
     *
     * @param {String} [selector] more forms to guard, for pages whose markup comes from Moodle (like a confirmation)
     */
    var once = function(selector) {
        if (selector && onceSelectors.indexOf(selector) === -1) {
            onceSelectors.push(selector);
        }
        if (onceBound) {
            return;
        }
        onceBound = true;
        document.addEventListener('submit', function(e) {
            var form = e.target.closest(onceSelectors.join(', '));
            if (!form) {
                return;
            }
            // Wait until every other handler (confirmations, background sending) had its say, and until the browser
            // has read the form: a locked button would not be sent.
            setTimeout(function() {
                if (e.defaultPrevented) {
                    return;
                }
                Str.get_string('sending', 'local_ruangbelajar').then(function(sending) {
                    form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])').forEach(function(b) {
                        b.disabled = true;
                        b.setAttribute('aria-busy', 'true');
                        b.dataset.rbLabel = b.tagName === 'INPUT' ? b.value : b.innerHTML;
                        if (b.tagName === 'INPUT') {
                            b.value = sending;
                        } else {
                            b.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ' + sending;
                        }
                    });
                    return null;
                }).catch(function() {
                    return null;
                });
            }, 0);
        });
        window.addEventListener('pageshow', function(e) {
            if (!e.persisted) {
                return;
            }
            document.querySelectorAll('[aria-busy="true"][data-rb-label]').forEach(function(b) {
                b.disabled = false;
                b.removeAttribute('aria-busy');
                if (b.tagName === 'INPUT') {
                    b.value = b.dataset.rbLabel;
                } else {
                    b.innerHTML = b.dataset.rbLabel;
                }
            });
        });
    };

    /**
     * Copies text: the clipboard API where the page is secure (https), else the older copy command, so the Salin buttons
     * also work on plain http (local tests, or hosting before SSL is on).
     *
     * @param {String} text
     * @param {Element} [near] element to put the helper field next to (inside a dialog the focus may not leave it)
     * @return {Promise}
     */
    var copyText = function(text, near) {
        var fallback = function() {
            return copyCommand(text, near);
        };
        if (navigator.clipboard && window.isSecureContext) {
            // The browser may still refuse (permission): then try the older command.
            return navigator.clipboard.writeText(text).catch(fallback);
        }
        return fallback();
    };

    /**
     * The older copy command, through a hidden field.
     *
     * @param {String} text
     * @param {Element} [near]
     * @return {Promise}
     */
    var copyCommand = function(text, near) {
        return new Promise(function(resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            (near ? near.parentNode : document.body).appendChild(area);
            area.focus();
            area.select();
            area.setSelectionRange(0, text.length);
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            area.remove();
            if (ok) {
                resolve();
            } else {
                reject(new Error('copy'));
            }
        });
    };

    /**
     * Puts a "Salin" button in a dialog, for a value that must be passed on (a temporary password).
     *
     * @param {Object} modal Moodle modal
     * @param {String} text
     */
    var addCopyButton = function(modal, text) {
        if (!text) {
            return;
        }
        Str.get_strings([{key: 'copypassword', component: 'local_ruangbelajar'},
            {key: 'copied', component: 'local_ruangbelajar'}]).then(function(labels) {
            var body = modal.getRoot()[0].querySelector('.modal-body');
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn rb-btn-outline-navy rb-copybtn';
            button.innerHTML = '<i class="fa fa-copy" aria-hidden="true"></i> <span></span>';
            button.querySelector('span').textContent = labels[0];
            button.addEventListener('click', function() {
                copyText(text, button).then(function() {
                    button.focus();
                    button.querySelector('i').className = 'fa fa-check';
                    button.querySelector('span').textContent = labels[1];
                    return null;
                }).catch(function() {
                    return null;
                });
            });
            var p = document.createElement('p');
            p.className = 'rb-copyrow';
            p.appendChild(button);
            body.appendChild(p);
            return null;
        }).catch(function() {
            return null;
        });
    };

    /* ---------- Kelola Materi ---------- */

    var setMoveState = function(link, enabled) {
        link.classList.toggle('is-disabled', !enabled);
        if (enabled) {
            link.removeAttribute('aria-disabled');
            link.removeAttribute('tabindex');
        } else {
            link.setAttribute('aria-disabled', 'true');
            link.setAttribute('tabindex', '-1');
        }
    };

    /** First / last material of a section cannot move further. */
    var refreshSection = function(root, section) {
        var rows = root.querySelectorAll('.rb-mrow[data-section="' + section + '"]');
        rows.forEach(function(row, i) {
            setMoveState(row.querySelector('[data-rb-move="up"]'), i > 0);
            setMoveState(row.querySelector('[data-rb-move="down"]'), i < rows.length - 1);
        });
    };

    var sibling = function(row, direction) {
        var other = direction === 'up' ? row.previousElementSibling : row.nextElementSibling;
        return other && other.dataset.section === row.dataset.section ? other : null;
    };

    var manage = function() {
        var root = document.querySelector('[data-region="rb-manage"]');
        if (!root) {
            return;
        }
        root.addEventListener('click', function(e) {
            var toggle = e.target.closest('[data-rb-toggle]');
            var move = e.target.closest('[data-rb-move]');
            if ((!toggle && !move) || e.ctrlKey || e.metaKey || e.shiftKey) {
                return;
            }
            e.preventDefault();
            var link = toggle || move;
            var row = link.closest('.rb-mrow');
            if (row.dataset.busy || link.classList.contains('is-disabled')) {
                return;
            }
            row.dataset.busy = '1';
            link.classList.add('is-busy');
            var done = function() {
                delete row.dataset.busy;
                link.classList.remove('is-busy');
            };
            if (toggle) {
                var visible = !toggle.classList.contains('is-on');
                call('local_ruangbelajar_set_material_visibility', {cmid: parseInt(row.dataset.cmid, 10), visible: visible})
                .then(function(r) {
                    toggle.classList.toggle('is-on', r.visible);
                    toggle.setAttribute('aria-checked', r.visible ? 'true' : 'false');
                    toggle.title = r.title;
                    toggle.querySelector('.rb-toggle-label').textContent = r.label;
                    toggle.href = toggle.href.replace(/action=(show|hide)/, 'action=' + (r.visible ? 'hide' : 'show'));
                    row.classList.toggle('is-hidden', !r.visible);
                    toast(r.message, 'success');
                    done();
                    return null;
                }).catch(function() {
                    window.location.href = toggle.href;
                });
                return;
            }
            var direction = move.dataset.rbMove;
            call('local_ruangbelajar_move_material', {cmid: parseInt(row.dataset.cmid, 10), direction: direction})
            .then(function(r) {
                var other = sibling(row, direction);
                if (r.moved && other) {
                    row.parentNode.insertBefore(direction === 'up' ? row : other, direction === 'up' ? other : row);
                    refreshSection(root, row.dataset.section);
                    row.classList.remove('is-moved');
                    void row.offsetWidth;
                    row.classList.add('is-moved');
                    var name = row.querySelector('.rb-mname');
                    announce((name ? name.textContent : '') + ' ' + move.title);
                }
                done();
                // Keep the keyboard on the same button, or on the other one when this end is reached.
                var target = move.classList.contains('is-disabled')
                    ? row.querySelector('[data-rb-move="' + (direction === 'up' ? 'down' : 'up') + '"]') : move;
                if (target && !target.classList.contains('is-disabled')) {
                    target.focus();
                }
                return null;
            }).catch(function() {
                window.location.href = move.href;
            });
        });
    };

    /* ---------- Memo ---------- */

    var memo = function() {
        once();
        var form = document.querySelector('form[data-rb-markread]');
        if (!form) {
            return;
        }
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            var button = form.querySelector('button');
            if (button.disabled) {
                return;
            }
            button.disabled = true;
            call('local_ruangbelajar_mark_memo_read', {cmid: parseInt(form.dataset.cmid, 10)}).then(function(r) {
                var pill = document.createElement('span');
                pill.className = 'rb-pill rb-pill-green';
                pill.innerHTML = '<i class="fa fa-check" aria-hidden="true"></i> ';
                pill.appendChild(document.createTextNode(r.readat));
                form.replaceWith(pill);
                toast(r.message, 'success');
                // The Memo menu item (top bar pill, overflow menu and phone drawer) shows the new unread count.
                document.querySelectorAll('a[href$="/local/ruangbelajar/memo.php"]:not(.rb-back)').forEach(function(a) {
                    var label = a.querySelector('.mds-nav-pill__label');
                    if (label) {
                        label.textContent = r.navlabel;
                    } else if (!a.children.length) {
                        a.textContent = r.navlabel;
                    }
                });
                return null;
            }).catch(function() {
                HTMLFormElement.prototype.submit.call(form);
            });
        });
    };

    /* ---------- Panel Trainer: employee account list ---------- */

    /** How many accounts the list shows at first, and how many more each "Tampilkan lebih banyak" adds. */
    var ACCOUNT_STEP = 10;
    /** Filter of the list, kept when the panel is rendered again after an action (for example after suspending). */
    var accState = {status: '', q: '', limit: ACCOUNT_STEP, keep: false};

    var accountList = function(root) {
        var box = root ? root.querySelector('[data-rb-accfilter]') : null;
        var list = root ? root.querySelector('[data-rb-acclist]') : null;
        if (!box || !list) {
            return;
        }
        var rows = Array.prototype.slice.call(list.querySelectorAll('.rb-tt-person'));
        var search = box.querySelector('input[name="accq"]');
        var chips = box.querySelectorAll('.rb-tt-accchip');
        var nomatch = root.querySelector('[data-rb-accnomatch]');
        var more = root.querySelector('[data-rb-accmore]');
        var timer = null;
        if (accState.keep) {
            search.value = accState.q;
        } else {
            accState.status = (box.querySelector('.rb-tt-accchip.is-active') || {dataset: {acc: ''}}).dataset.acc || '';
            accState.limit = ACCOUNT_STEP;
        }
        accState.keep = false;

        var fits = function(li, key) {
            return key === '' || (key === 'notjoined' ? li.dataset.joined === '0' : li.dataset[key] === '1');
        };

        var apply = function() {
            var q = search.value.trim().toLowerCase();
            accState.q = search.value.trim();
            var counts = {};
            chips.forEach(function(chip) {
                counts[chip.dataset.acc] = 0;
            });
            var matched = 0;
            rows.forEach(function(li) {
                var found = q === '' || li.dataset.search.split('\n').some(function(part) {
                    return part.indexOf(q) !== -1;
                });
                if (found) {
                    Object.keys(counts).forEach(function(key) {
                        counts[key] += fits(li, key) ? 1 : 0;
                    });
                }
                var show = found && fits(li, accState.status);
                matched += show ? 1 : 0;
                li.hidden = !show || matched > accState.limit;
            });
            list.hidden = matched === 0;
            nomatch.hidden = matched !== 0;
            var left = matched - accState.limit;
            more.hidden = left <= 0;
            more.querySelector('[data-rb-accleft]').textContent = left > 0 ? '(' + more.dataset.left.replace('__N__', left) + ')' : '';
            chips.forEach(function(chip) {
                var active = chip.dataset.acc === accState.status;
                chip.classList.toggle('is-active', active);
                if (active) {
                    chip.setAttribute('aria-current', 'true');
                } else {
                    chip.removeAttribute('aria-current');
                }
                chip.querySelector('b').textContent = counts[chip.dataset.acc];
            });
            // The address follows the filter, so a reload (or the page without JavaScript) shows the same list.
            var u = new URL(window.location.href);
            ['acc', 'accq'].forEach(function(name) {
                u.searchParams.delete(name);
            });
            if (accState.status) {
                u.searchParams.set('acc', accState.status);
            }
            if (accState.q) {
                u.searchParams.set('accq', accState.q);
            }
            window.history.replaceState(window.history.state, '', u.toString());
        };

        box.addEventListener('click', function(e) {
            var chip = e.target.closest('.rb-tt-accchip');
            if (!chip || e.ctrlKey || e.metaKey || e.shiftKey) {
                return;
            }
            e.preventDefault();
            accState.status = chip.dataset.acc || '';
            accState.limit = ACCOUNT_STEP;
            apply();
        });
        search.addEventListener('input', function() {
            clearTimeout(timer);
            timer = setTimeout(function() {
                accState.limit = ACCOUNT_STEP;
                apply();
            }, 120);
        });
        search.form.addEventListener('submit', function(e) {
            e.preventDefault();
            accState.limit = ACCOUNT_STEP;
            apply();
        });
        more.addEventListener('click', function() {
            var first = rows.filter(function(li) {
                return li.hidden;
            });
            accState.limit += ACCOUNT_STEP;
            apply();
            // The keyboard goes to the first account that just appeared.
            var next = first.filter(function(li) {
                return !li.hidden;
            })[0];
            if (next) {
                var name = next.querySelector('strong');
                name.setAttribute('tabindex', '-1');
                name.focus();
            }
        });
        apply();
    };

    /* ---------- Panel Trainer: other long lists ---------- */

    /** Search word and how many are shown, per list, kept when an action renders the panel again. */
    var listState = {};

    /**
     * Lists marked data-rb-list="id": data-step shows that many first (none = all), data-mode="all" makes the button
     * show everything, else it adds data-step more. A search box data-rb-listsearch="id" filters on the items'
     * data-search. Without JavaScript every item shows.
     *
     * @param {Element} root
     */
    var longLists = function(root) {
        if (!root) {
            return;
        }
        root.querySelectorAll('[data-rb-list]').forEach(function(list) {
            var id = list.dataset.rbList;
            var step = parseInt(list.dataset.step || '0', 10) || Infinity;
            var showall = list.dataset.mode === 'all';
            var items = Array.prototype.slice.call(list.children);
            var search = root.querySelector('[data-rb-listsearch="' + id + '"]');
            var nomatch = root.querySelector('[data-rb-listnomatch="' + id + '"]');
            var more = root.querySelector('[data-rb-listmore="' + id + '"]');
            var state = accState.keep && listState[id] ? listState[id] : {q: '', limit: step};
            listState[id] = state;
            if (search) {
                search.closest('[data-rb-listsearchbox]').hidden = false;
                search.value = state.q;
            }

            var apply = function() {
                var q = search ? search.value.trim().toLowerCase() : '';
                state.q = search ? search.value.trim() : '';
                var matched = 0;
                items.forEach(function(li) {
                    var found = q === '' || (li.dataset.search || '').split('\n').some(function(part) {
                        return part.indexOf(q) !== -1;
                    });
                    matched += found ? 1 : 0;
                    li.hidden = !found || matched > state.limit;
                });
                list.hidden = matched === 0;
                if (nomatch) {
                    nomatch.hidden = matched !== 0;
                }
                if (more) {
                    var left = matched - state.limit;
                    more.hidden = left <= 0;
                    more.textContent = more.dataset.label.replace('__N__', showall ? matched : left);
                }
            };

            if (search) {
                var timer = null;
                search.addEventListener('input', function() {
                    clearTimeout(timer);
                    timer = setTimeout(function() {
                        state.limit = step;
                        apply();
                    }, 120);
                });
                search.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                    }
                });
            }
            if (more) {
                more.addEventListener('click', function() {
                    var wasHidden = items.filter(function(li) {
                        return li.hidden;
                    });
                    state.limit = showall ? Infinity : state.limit + step;
                    apply();
                    // The keyboard goes to the first item that just appeared.
                    var next = wasHidden.filter(function(li) {
                        return !li.hidden;
                    })[0];
                    var target = next ? next.querySelector('a, button, strong, h2') : null;
                    if (target) {
                        if (!target.matches('a, button')) {
                            target.setAttribute('tabindex', '-1');
                        }
                        target.focus();
                    }
                });
            }
            apply();
        });
    };

    /* ---------- Floating rails keep their place when the content around them is replaced ---------- */

    /**
     * Where the page is now, and whether the floating rail (Panel Trainer tabs, Pantau Progres filters) is stuck
     * under the navigation.
     *
     * @param {String} railselector
     * @return {Object}
     */
    var railBefore = function(railselector) {
        var rail = document.querySelector(railselector);
        var top = rail ? parseFloat(window.getComputedStyle(rail).top) || 0 : 0;
        return {y: window.scrollY, rail: railselector, stuck: !!rail && window.scrollY > 0
            && rail.getBoundingClientRect().top <= top + 1};
    };

    /**
     * After the swap. 'keep' stays at the same scroll position (filters, actions) when the new content still reaches
     * that far, otherwise it shows the new content from its beginning; 'start' always shows the new content from its
     * beginning (another tab). "From its beginning" means right under the rail while the rail was floating; a page
     * that was not scrolled that far stays where it is. The content gets enough height for the rail to stay floating.
     *
     * @param {Object} before from railBefore()
     * @param {Element} container the new content
     * @param {String} mode 'keep' or 'start'
     */
    var railAfter = function(before, container, mode) {
        var rail = container.querySelector(before.rail) || document.querySelector(before.rail);
        var max = function() {
            return document.documentElement.scrollHeight - window.innerHeight;
        };
        var target = before.y;
        if (mode === 'keep' && target <= max()) {
            window.scrollTo({top: target, behavior: 'instant'});
            return;
        }
        if (!before.stuck || !rail) {
            window.scrollTo({top: Math.min(target, Math.max(0, max())), behavior: 'instant'});
            return;
        }
        // Its place in the page: not stuck and without the phone shift (bar hidden while scrolling down).
        // (No transition while measuring, or the shift would still be counted.)
        var top = parseFloat(window.getComputedStyle(rail).top) || 0;
        var saved = [rail.style.position, rail.style.transform, rail.style.transition];
        rail.style.transition = 'none';
        rail.style.position = 'static';
        rail.style.transform = 'none';
        target = Math.max(0, rail.getBoundingClientRect().top + window.scrollY - top);
        rail.style.position = saved[0];
        rail.style.transform = saved[1];
        void rail.offsetHeight;
        rail.style.transition = saved[2];
        var missing = target - max();
        if (missing > 0) {
            container.style.minHeight = Math.ceil(container.offsetHeight + missing) + 'px';
        }
        window.scrollTo({top: target, behavior: 'instant'});
    };
    /* ---------- Panel Trainer ---------- */

    var withAjax = function(url) {
        var u = new URL(url, window.location.href);
        u.searchParams.set('rbajax', '1');
        return u.toString();
    };

    var plain = function(url) {
        var u = new URL(url, window.location.href);
        u.searchParams.delete('rbajax');
        return u.toString();
    };

    var getJson = function(response) {
        if (!response.ok) {
            throw new Error('HTTP ' + response.status);
        }
        return response.json();
    };

    /** Put the newly rendered panel in place of the current one ('start' for another tab, 'keep' otherwise). */
    var swapPanel = function(html, mode) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var fresh = doc.querySelector('.rb-trainerpage');
        var current = document.querySelector('.rb-trainerpage');
        if (!fresh || !current) {
            throw new Error('panel');
        }
        var before = railBefore('.rb-tt-tabwrap');
        current.replaceWith(fresh);
        longLists(fresh);
        accountList(fresh);
        railAfter(before, fresh, mode || 'keep');
        return fresh;
    };

    var loadPanel = function(url, mode) {
        document.documentElement.classList.add('rb-loading');
        return fetch(withAjax(url), {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
            .then(getJson)
            .then(function(data) {
                document.documentElement.classList.remove('rb-loading');
                return swapPanel(data.html, mode);
            }).catch(function(error) {
                document.documentElement.classList.remove('rb-loading');
                throw error;
            });
    };

    var submitNatively = function(form, submitter) {
        if (submitter && submitter.name) {
            var keep = document.createElement('input');
            keep.type = 'hidden';
            keep.name = submitter.name;
            keep.value = submitter.value;
            form.appendChild(keep);
        }
        HTMLFormElement.prototype.submit.call(form);
    };

    /** Where the keyboard was: the row or card of the form (data-rb-focus), else its section. */
    var focusKey = function(el) {
        var row = el.closest('[data-rb-focus]');
        if (row) {
            return '[data-rb-focus="' + CSS.escape(row.dataset.rbFocus) + '"]';
        }
        var section = el.closest('section[id], [id^="rb-"]');
        return section ? '#' + CSS.escape(section.id) : '';
    };

    /** After a panel swap, put the keyboard back on the same row or section (or its section if the row is gone). */
    var restoreFocus = function(selector, fallback) {
        var visible = function(sel) {
            var el = sel ? document.querySelector(sel) : null;
            return el && !el.closest('[hidden]') ? el : null;
        };
        var target = visible(selector) || visible(fallback);
        if (!target) {
            return;
        }
        var heading = target.querySelector('h2, h3, strong') || target;
        heading.setAttribute('tabindex', '-1');
        heading.focus({preventScroll: true});
    };

    /** Forms marked data-rb-ajax are sent in the background; the page answers with where to go and the notice. */
    var sendForm = function(form, submitter) {
        var data = new FormData(form);
        if (submitter && submitter.name) {
            data.append(submitter.name, submitter.value);
        }
        data.append('rbajax', '1');
        var key = focusKey(form);
        var section = form.closest('section[id]');
        var fallback = section ? '#' + CSS.escape(section.id) : '';
        form.classList.add('is-busy');
        form.querySelectorAll('button').forEach(function(b) {
            b.disabled = true;
        });
        fetch(form.action, {method: 'POST', body: data, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
            .then(getJson)
            .catch(function() {
                // The request did not get an answer: send the normal form (the page shows what happened).
                submitNatively(form, submitter);
                return null;
            })
            .then(function(result) {
                if (!result) {
                    return null;
                }
                if (!result.redirect) {
                    // Nothing was done (for example an expired sesskey): let the normal form show what happens.
                    submitNatively(form, submitter);
                    return null;
                }
                // The action is done; from here on only the display can fail, so never send the form twice.
                accState.keep = true;
                // The address first: the panel that comes in may add its own filter to it.
                window.history.replaceState({rbtt: 1}, '', plain(result.redirect));
                return loadPanel(result.redirect).then(function() {
                    restoreFocus(key, fallback);
                    if (result.dialog) {
                        // A temporary password stays on screen until it is closed, with a button to copy it.
                        Notification.alert(result.dialog, result.message).then(function(modal) {
                            addCopyButton(modal, result.copy);
                            return null;
                        }).catch(function() {
                            return null;
                        });
                    } else {
                        toast(result.message, result.type);
                    }
                    return null;
                }).catch(function() {
                    window.location.href = plain(result.redirect);
                });
            });
    };
    var trainer = function() {
        once();
        var title = document.querySelector('.rb-trainerpage') ? document.querySelector('.rb-trainerpage').dataset.confirmTitle : '';
        window.history.replaceState({rbtt: 1}, '', window.location.href);
        longLists(document.querySelector('.rb-trainerpage'));
        accountList(document.querySelector('.rb-trainerpage'));

        // Tabs.
        document.addEventListener('click', function(e) {
            var tab = e.target.closest('.rb-trainerpage .rb-tt-tab');
            if (!tab || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
                return;
            }
            e.preventDefault();
            if (tab.classList.contains('is-active')) {
                return;
            }
            var href = tab.href;
            window.history.pushState({rbtt: 1}, '', href);
            // Another tab: the tab rail stays where it floats and the new tab starts right under it.
            loadPanel(href, 'start').then(function(fresh) {
                var active = fresh.querySelector('.rb-tt-tab.is-active');
                if (active) {
                    active.focus({preventScroll: true});
                }
                return null;
            }).catch(function() {
                window.location.href = href;
            });
        });
        window.addEventListener('popstate', function(e) {
            if (e.state && e.state.rbtt) {
                loadPanel(window.location.href, 'start').catch(function() {
                    window.location.reload();
                });
            }
        });

        // Confirmations (a button or a whole form can carry data-confirm), then background or normal sending.
        document.addEventListener('submit', function(e) {
            var form = e.target.closest('.rb-trainerpage form');
            if (!form) {
                return;
            }
            var submitter = e.submitter || null;
            var source = submitter && submitter.dataset.confirm ? submitter : (form.dataset.confirm ? form : null);
            if (source && !form.dataset.rbConfirmed) {
                e.preventDefault();
                Notification.saveCancelPromise(title, source.dataset.confirm, source.dataset.confirmLabel).then(function() {
                    form.dataset.rbConfirmed = '1';
                    if (form.hasAttribute('data-rb-ajax')) {
                        sendForm(form, submitter);
                    } else {
                        submitNatively(form, submitter);
                    }
                    return null;
                }).catch(function() {
                    return null;
                });
                return;
            }
            if (form.hasAttribute('data-rb-ajax')) {
                e.preventDefault();
                sendForm(form, submitter);
            }
        });

        // Copy buttons (exam password, join code): the icon turns into a check for a moment.
        document.addEventListener('click', function(e) {
            var button = e.target.closest('.rb-tt [data-rb-copy], .rb-tt [data-rb-copytext]');
            if (!button) {
                return;
            }
            var text = button.dataset.rbCopytext || (document.getElementById(button.dataset.rbCopy) || {}).textContent || '';
            if (!text) {
                return;
            }
            copyText(text.trim(), button).then(function() {
                button.focus();
                var icon = button.querySelector('i');
                icon.className = 'fa fa-check';
                button.classList.add('is-done');
                setTimeout(function() {
                    icon.className = 'fa fa-copy';
                    button.classList.remove('is-done');
                }, 1600);
                return null;
            }).catch(function() {
                return null;
            });
        });

        // Exit limit stepper: minus and plus change the number, Simpan saves it.
        document.addEventListener('click', function(e) {
            var button = e.target.closest('.rb-tt [data-rb-stepper] [data-step]');
            if (!button) {
                return;
            }
            var input = button.closest('[data-rb-stepper]').querySelector('input');
            var value = (parseInt(input.value, 10) || 0) + parseInt(button.dataset.step, 10);
            input.value = Math.min(parseInt(input.max, 10), Math.max(parseInt(input.min, 10), value));
        });
    };

    /* ---------- Pantau Progres ---------- */

    /** One branch: status chips, the name box and the Belum mulai / Tertinggal cards filter the list in the browser. */
    var boardFilter = function(root) {
        var list = root.querySelector('.rb-pd-people');
        var chips = root.querySelector('.rb-pd-statuschips');
        if (!list || !chips) {
            return;
        }
        var people = Array.prototype.slice.call(list.querySelectorAll('.rb-pd-person'));
        var nomatch = root.querySelector('[data-rb-nomatch]');
        var search = root.querySelector('.rb-pd-search input[name="q"]');
        var searchform = search ? search.form : null;
        var status = (chips.querySelector('.rb-pd-schip.is-active') || {dataset: {status: ''}}).dataset.status || '';
        var timer = null;

        var setParams = function(href) {
            var u = new URL(href, window.location.href);
            var q = search ? search.value.trim() : '';
            if (status) {
                u.searchParams.set('status', status);
            } else {
                u.searchParams.delete('status');
            }
            if (q) {
                u.searchParams.set('q', q);
            } else {
                u.searchParams.delete('q');
            }
            return u.toString();
        };

        var apply = function() {
            var q = search ? search.value.trim().toLowerCase() : '';
            var counts = {'': 0, lagging: 0, notstarted: 0, inprogress: 0, complete: 0};
            var shown = 0;
            people.forEach(function(li) {
                var found = q === '' || li.dataset.search.split('\n').some(function(part) {
                    return part.indexOf(q) !== -1;
                });
                var lagging = li.dataset.lagging === '1';
                if (found) {
                    counts['']++;
                    counts[li.dataset.status]++;
                    if (lagging) {
                        counts.lagging++;
                    }
                }
                var fits = status === '' || (status === 'lagging' ? lagging : li.dataset.status === status);
                li.hidden = !(found && fits);
                shown += li.hidden ? 0 : 1;
            });
            list.hidden = shown === 0;
            if (nomatch) {
                nomatch.hidden = shown !== 0;
            }
            chips.querySelectorAll('.rb-pd-schip').forEach(function(chip) {
                var key = chip.dataset.status || '';
                var active = key === status;
                chip.classList.toggle('is-active', active);
                if (active) {
                    chip.setAttribute('aria-current', 'true');
                } else {
                    chip.removeAttribute('aria-current');
                }
                chip.querySelector('b').textContent = counts[key];
            });
            // The address, Excel download and the hidden status field follow the filter.
            window.history.replaceState(window.history.state, '', setParams(window.location.href));
            root.querySelectorAll('a[href*="download="]').forEach(function(a) {
                a.href = setParams(a.href);
            });
            if (searchform) {
                var hidden = searchform.querySelector('input[name="status"]');
                if (!hidden && status) {
                    hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'status';
                    searchform.appendChild(hidden);
                }
                if (hidden) {
                    hidden.value = status;
                    hidden.disabled = !status;
                }
            }
        };

        chips.addEventListener('click', function(e) {
            var chip = e.target.closest('.rb-pd-schip');
            if (!chip || e.ctrlKey || e.metaKey || e.shiftKey) {
                return;
            }
            e.preventDefault();
            status = chip.dataset.status || '';
            apply();
        });
        root.addEventListener('click', function(e) {
            var link = e.target.closest('a[data-rb-statuslink]');
            if (!link || e.ctrlKey || e.metaKey || e.shiftKey) {
                return;
            }
            e.preventDefault();
            status = link.dataset.rbStatuslink;
            apply();
            document.getElementById('rb-pd-list').scrollIntoView({behavior: 'smooth', block: 'start'});
        });
        if (search) {
            search.addEventListener('input', function() {
                clearTimeout(timer);
                timer = setTimeout(apply, 120);
            });
        }
        if (searchform) {
            searchform.addEventListener('submit', function(e) {
                // Enter in the name box or the Cari button: filter here. Changing the sort loads the new order.
                var fromSearch = (e.submitter && e.submitter.type === 'submit') || document.activeElement === search;
                if (fromSearch) {
                    e.preventDefault();
                    apply();
                }
            });
        }
    };

    /** Is this an address of the board itself (another branch, filter or order), not a person, report or download? */
    var isBoardView = function(url) {
        return url.origin === window.location.origin && /\/local\/ruangbelajar\/progressboard\.php$/.test(url.pathname)
            && !url.searchParams.has('download') && !url.searchParams.has('user');
    };

    var boardLoading = false;

    /** Branch, Program, Position and order: load the board in the background and put it in place of the current one. */
    var boardGo = function(href, push, focus) {
        var url = new URL(href, window.location.href);
        url.hash = '';
        if (boardLoading) {
            return;
        }
        boardLoading = true;
        document.documentElement.classList.add('rb-loading');
        fetch(url.toString(), {credentials: 'same-origin'}).then(function(response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.text();
        }).then(function(html) {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var fresh = doc.querySelector('.rb-pd');
            var current = document.querySelector('.rb-pd');
            if (!fresh || !current) {
                throw new Error('board');
            }
            // The filters stay where they float and the page keeps its place, also when the result is shorter.
            var before = railBefore('.rb-pd-bar');
            current.replaceWith(fresh);
            railAfter(before, fresh, 'keep');
            document.title = doc.title;
            if (push) {
                window.history.pushState({rbpd: 1}, '', url.toString());
            }
            boardFilter(fresh);
            var target = focus ? fresh.querySelector(focus) : null;
            if (target) {
                target.focus({preventScroll: true});
            }
            boardLoading = false;
            document.documentElement.classList.remove('rb-loading');
            return null;
        }).catch(function() {
            window.location.href = url.toString();
        });
    };

    var board = function() {
        var root = document.querySelector('.rb-pd');
        if (!root) {
            return;
        }
        boardFilter(root);
        window.history.replaceState({rbpd: 1}, '', window.location.href);

        // Filters and sorting apply as soon as they change (without JavaScript the Terapkan buttons show instead).
        document.addEventListener('change', function(e) {
            var select = e.target.closest('.rb-pd [data-rb-autosubmit]');
            if (!select) {
                return;
            }
            if (select.form.requestSubmit) {
                select.form.requestSubmit();
            } else {
                select.form.dispatchEvent(new Event('submit', {cancelable: true, bubbles: true}));
            }
        });
        // Every board form (filters, order) loads in place.
        document.addEventListener('submit', function(e) {
            var form = e.target.closest('.rb-pd form[method="get"]');
            if (!form || e.defaultPrevented) {
                return;
            }
            var url = new URL(form.action, window.location.href);
            if (!isBoardView(url)) {
                return;
            }
            e.preventDefault();
            url.search = new URLSearchParams(new FormData(form)).toString();
            var changed = document.activeElement && document.activeElement.name
                ? '.' + form.className.split(' ')[0] + ' [name="' + document.activeElement.name + '"]' : '';
            boardGo(url, true, changed);
        });
        // Another branch: the branch picker and the branch cards.
        document.addEventListener('click', function(e) {
            var link = e.target.closest('.rb-pd a.rb-pd-bitem, .rb-pd a.rb-pd-branch');
            if (!link || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
                return;
            }
            var url = new URL(link.href, window.location.href);
            if (!isBoardView(url)) {
                return;
            }
            e.preventDefault();
            boardGo(url, true, '.rb-pd-branchbtn');
        });
        window.addEventListener('popstate', function(e) {
            if (e.state && e.state.rbpd) {
                boardGo(window.location.href, false, '');
            }
        });

        // Branch picker: search as you type, Enter opens the first match, and the search field gets focus on opening.
        var norm = function(text) {
            return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim();
        };
        document.addEventListener('input', function(e) {
            var search = e.target.closest('.rb-pd-branchpick [data-rb-branchsearch]');
            if (!search) {
                return;
            }
            var picker = search.closest('.rb-pd-branchpick');
            var q = norm(search.value);
            var shown = 0;
            picker.querySelectorAll('.rb-pd-blist li').forEach(function(li) {
                var match = q === '' || norm(li.getAttribute('data-key')).indexOf(q) !== -1;
                li.hidden = !match;
                shown += match ? 1 : 0;
            });
            picker.querySelector('.rb-pd-bnone').hidden = shown > 0;
        });
        document.addEventListener('keydown', function(e) {
            var search = e.target.closest('.rb-pd-branchpick [data-rb-branchsearch]');
            if (!search || e.key !== 'Enter') {
                return;
            }
            e.preventDefault();
            var first = search.closest('.rb-pd-branchpick').querySelector('.rb-pd-blist li:not([hidden]) a');
            if (first) {
                first.click();
            }
        });
        document.addEventListener('shown.bs.dropdown', function(e) {
            var picker = e.target.closest ? e.target.closest('.rb-pd-branchpick') : null;
            if (!picker) {
                return;
            }
            var active = picker.querySelector('.rb-pd-bitem.active');
            if (active) {
                active.scrollIntoView({block: 'nearest'});
            }
            var search = picker.querySelector('[data-rb-branchsearch]');
            if (search) {
                search.focus();
            }
        });
    };
    return {
        manage: manage,
        memo: memo,
        once: once,
        railBefore: railBefore,
        railAfter: railAfter,
        confirmForms: confirmForms,
        trainer: trainer,
        board: board
    };
});
