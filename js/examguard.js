/**
 * Exam guard ("Mode ujian") for quiz attempt pages.
 *
 * Called as examguard(config) with: endpoint, sesskey, attempt, exits, max, autosubmit (bool), canfullscreen (bool),
 * sequential (bool), strings {warntitle, warnbody, lasttitle, lastbody, autotitle, autobody, ok, fullscreentitle,
 * fullscreenbody, fullscreenbtn, blocked, counter, shottitle, shotbody, next, prev, progress, answered, notanswered}.
 *
 * Blocks copy/paste/context menu outside answer boxes, records leaving the page (app/tab switch, screen off) once
 * per absence, warns on return, and submits the attempt when the server says the exit limit is reached.
 * Also warns about and records screenshot/print keys, and shows the questions of the page one per screen.
 *
 * @package    local_ruangbelajar
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
function examguard(cfg) {
    'use strict';
    var s = cfg.strings;
    var leaving = false;
    var away = false;
    var blurTimer = null;
    var exits = cfg.exits;
    var submitting = false;

    var fill = function(text, values) {
        return text.replace(/\{(\w+)\}/g, function(m, k) {
            return values[k] !== undefined ? values[k] : m;
        });
    };

    var send = function(event, detail) {
        var body = new URLSearchParams({sesskey: cfg.sesskey, attempt: cfg.attempt, event: event, detail: detail || ''});
        return fetch(cfg.endpoint, {method: 'POST', body: body, credentials: 'same-origin', keepalive: true})
            .then(function(r) {
                return r.json();
            })
            .catch(function() {
                return null;
            });
    };

    // Banner with the exit counter.
    var banner = document.createElement('div');
    banner.className = 'rb-examguard-bar';
    banner.setAttribute('role', 'status');
    document.body.appendChild(banner);
    var bannerText = document.createElement('span');
    banner.appendChild(bannerText);
    var updateBanner = function() {
        bannerText.textContent = fill(s.counter, {exits: exits, max: cfg.max || '-'});
        banner.classList.toggle('is-warn', exits > 0);
    };
    updateBanner();

    // Modal.
    var modal = null;
    var showModal = function(title, body, button, onclose) {
        if (modal) {
            modal.remove();
        }
        modal = document.createElement('div');
        modal.className = 'rb-examguard-modal';
        modal.setAttribute('role', 'alertdialog');
        modal.setAttribute('aria-modal', 'true');
        var box = document.createElement('div');
        box.className = 'rb-examguard-box';
        var h = document.createElement('h2');
        h.textContent = title;
        var p = document.createElement('p');
        p.textContent = body;
        box.appendChild(h);
        box.appendChild(p);
        if (button) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-primary';
            b.textContent = button;
            b.addEventListener('click', function() {
                modal.remove();
                modal = null;
                if (onclose) {
                    onclose();
                }
            });
            box.appendChild(b);
            setTimeout(function() {
                b.focus();
            }, 50);
        }
        modal.appendChild(box);
        document.body.appendChild(modal);
    };

    // Submit the attempt: on the attempt page with the answers of this page, elsewhere by reloading
    // (the server submits it).
    var submitNow = function() {
        if (submitting) {
            return;
        }
        submitting = true;
        leaving = true;
        send('autosubmit', 'browser');
        showModal(s.autotitle, s.autobody, null);
        var form = document.getElementById('responseform');
        if (form) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'finishattempt';
            input.value = '1';
            form.appendChild(input);
            setTimeout(function() {
                HTMLFormElement.prototype.submit.call(form);
            }, 1200);
        } else {
            setTimeout(function() {
                window.location.reload();
            }, 1200);
        }
    };

    var handleAnswer = function(answer) {
        if (!answer) {
            return;
        }
        exits = answer.exits;
        updateBanner();
        if (answer.submit && cfg.autosubmit) {
            submitNow();
        } else if (cfg.max && exits === cfg.max - 1) {
            showModal(s.lasttitle, fill(s.lastbody, {exits: exits, max: cfg.max}), s.ok);
        } else {
            showModal(s.warntitle, fill(s.warnbody, {exits: exits, max: cfg.max || '-'}), s.ok);
        }
    };

    // Leaving: one exit per absence.
    var goAway = function(reason) {
        if (leaving || away || submitting) {
            return;
        }
        away = true;
        send('exit', reason).then(function(answer) {
            if (answer) {
                exits = answer.exits;
                updateBanner();
                if (answer.submit && cfg.autosubmit && document.visibilityState === 'visible') {
                    submitNow();
                }
                cfg.pending = answer;
            }
        });
    };
    var comeBack = function() {
        if (!away) {
            return;
        }
        away = false;
        var show = function() {
            if (cfg.pending) {
                var a = cfg.pending;
                cfg.pending = null;
                handleAnswer(a);
            } else {
                setTimeout(show, 300);
            }
        };
        show();
    };
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'hidden') {
            goAway('hidden');
        } else {
            comeBack();
        }
    });
    window.addEventListener('blur', function() {
        // A click into an embedded frame (video in a question) is not leaving.
        if (document.activeElement && document.activeElement.tagName === 'IFRAME') {
            return;
        }
        clearTimeout(blurTimer);
        blurTimer = setTimeout(function() {
            // Not when a screenshot key just opened the snipping tool (recorded as a screenshot instead).
            if (!document.hasFocus() && Date.now() > snipUntil) {
                goAway('blur');
            }
        }, 1500);
    });
    window.addEventListener('focus', function() {
        clearTimeout(blurTimer);
        if (document.visibilityState === 'visible') {
            comeBack();
        }
    });

    // Our own navigation (next page, finish, timer) is not leaving.
    window.addEventListener('beforeunload', function() {
        leaving = true;
    });
    document.addEventListener('submit', function() {
        leaving = true;
    }, true);
    window.addEventListener('pageshow', function() {
        leaving = false;
    });

    // Copy, cut, paste and the context menu: allowed only inside answer boxes for typing (not paste).
    var inAnswerBox = function(el) {
        return el && (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT' || el.isContentEditable);
    };
    var lastLog = {};
    var block = function(event, kind, logit) {
        if (kind !== 'paste' && inAnswerBox(event.target)) {
            return;
        }
        event.preventDefault();
        if (logit) {
            var now = Date.now();
            if (!lastLog[kind] || now - lastLog[kind] > 3000) {
                lastLog[kind] = now;
                send(kind, event.target && event.target.tagName ? event.target.tagName.toLowerCase() : '');
            }
            showModal(s.blockedtitle, s.blocked, s.ok);
        }
    };
    document.addEventListener('copy', function(e) {
        block(e, 'copy', true);
    });
    document.addEventListener('cut', function(e) {
        block(e, 'copy', true);
    });
    document.addEventListener('paste', function(e) {
        block(e, 'paste', true);
    });
    document.addEventListener('contextmenu', function(e) {
        block(e, 'contextmenu', false);
    });
    document.addEventListener('dragstart', function(e) {
        block(e, 'drag', false);
    });
    document.documentElement.classList.add('rb-examguard-on');

    // Screenshot and print keys (laptop/PC only: a phone does not tell web pages about its screenshot buttons).
    // Recorded and warned about, not counted as an exit. PrtScn reaches the page only as keyup on Windows; the
    // clipboard copy it made is overwritten where the browser allows it.
    var lastShot = 0;
    var snipUntil = 0;
    var shot = function(detail, event) {
        if (event) {
            event.preventDefault();
        }
        if (detail === 'snip' || detail === 'printscreen') {
            snipUntil = Date.now() + 5000; // The snipping tool takes the focus: that is not leaving the exam.
        }
        var now = Date.now();
        if (submitting || now - lastShot < 2000) {
            return;
        }
        lastShot = now;
        send('screenshot', detail);
        showModal(s.shottitle, s.shotbody, s.ok);
    };
    document.addEventListener('keydown', function(e) {
        var key = (e.key || '').toLowerCase();
        var code = e.code || '';
        if (key === 'printscreen') {
            shot('printscreen', e);
        } else if ((e.ctrlKey || e.metaKey) && !e.shiftKey && key === 'p') {
            shot('print', e);
        } else if (e.metaKey && e.shiftKey && (key === 's' || code === 'KeyS')) {
            shot('snip', e);
        } else if (e.metaKey && e.shiftKey && /^Digit[345]$/.test(code)) {
            shot('mac', e);
        }
    }, true);
    document.addEventListener('keyup', function(e) {
        if ((e.key || '').toLowerCase() === 'printscreen') {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(s.shottitle).catch(function() {
                    return null;
                });
            }
            shot('printscreen', e);
        }
    }, true);
    window.addEventListener('beforeprint', function() {
        shot('print');
    });

    // One question per screen. The exam has all its questions on one page (exam::single_page), so moving to the
    // next question loads nothing and full screen stays on. Answers are saved by Moodle's autosave on every move.
    var form = document.getElementById('responseform');
    var ques = form ? Array.prototype.slice.call(form.querySelectorAll('.que')) : [];
    var steps = [];
    var waiting = [];
    ques.forEach(function(q) {
        waiting.push(q);
        if (!q.classList.contains('description')) {
            steps.push(waiting);
            waiting = [];
        }
    });
    if (waiting.length && steps.length) {
        steps[steps.length - 1] = steps[steps.length - 1].concat(waiting);
    }
    if (steps.length > 1) {
        var storeKey = 'rbexam-step-' + cfg.attempt;
        var current = 0;
        try {
            current = Math.min(steps.length - 1, Math.max(0, parseInt(window.sessionStorage.getItem(storeKey), 10) || 0));
        } catch (e) {
            current = 0;
        }
        var submitbtns = form.querySelector('.submitbtns');
        var pager = document.createElement('div');
        pager.className = 'rb-exam-pager';
        var prev = null;
        if (!cfg.sequential) {
            prev = document.createElement('button');
            prev.type = 'button';
            prev.className = 'btn btn-outline-secondary rb-exam-prev';
            prev.textContent = s.prev;
            pager.appendChild(prev);
        }
        var next = document.createElement('button');
        next.type = 'button';
        next.className = 'btn btn-primary rb-exam-next';
        next.textContent = s.next;
        pager.appendChild(next);
        if (submitbtns) {
            submitbtns.parentNode.insertBefore(pager, submitbtns);
        } else {
            form.appendChild(pager);
        }
        var label = document.querySelector('.rb-quiz-progress-label');
        var bar = document.querySelector('.rb-quiz-progressbar');
        var navbuttons = Array.prototype.slice.call(document.querySelectorAll('#mod_quiz_navblock .qnbutton'));

        var saveNow = function() {
            var autosave = window.M && M.mod_quiz && M.mod_quiz.autosave;
            if (autosave && autosave.form && autosave.dirty && !autosave.save_transaction) {
                autosave.save_changes();
            }
        };
        var show = function(index, focus) {
            current = index;
            try {
                window.sessionStorage.setItem(storeKey, String(index));
            } catch (e) {
                // Private mode: the step is only kept until the page reloads.
            }
            steps.forEach(function(group, i) {
                group.forEach(function(q) {
                    q.classList.toggle('rb-exam-hidden', i !== index);
                });
            });
            var last = index === steps.length - 1;
            next.hidden = last;
            if (prev) {
                prev.hidden = index === 0;
            }
            if (submitbtns) {
                submitbtns.classList.toggle('rb-exam-hidden', !last);
            }
            var text = fill(s.progress, {current: index + 1, total: steps.length});
            if (label) {
                label.textContent = text;
            }
            if (bar) {
                var percent = Math.round((index + 1) * 100 / steps.length);
                bar.setAttribute('aria-valuenow', percent);
                bar.setAttribute('aria-label', text);
                if (bar.firstElementChild) {
                    bar.firstElementChild.style.width = percent + '%';
                }
            }
            navbuttons.forEach(function(b, i) {
                b.classList.toggle('thispage', i === index);
                if (i === index) {
                    b.setAttribute('aria-current', 'step');
                } else {
                    b.removeAttribute('aria-current');
                }
                b.classList.toggle('is-locked', !!cfg.sequential);
            });
            // Drag and drop questions measure their layout when they become visible.
            window.dispatchEvent(new Event('resize'));
            if (focus) {
                var first = steps[index][steps[index].length - 1];
                first.setAttribute('tabindex', '-1');
                window.scrollTo(0, 0);
                first.focus({preventScroll: true});
            }
        };
        // The navigator was drawn when the page loaded: mark the question just left as answered or not.
        var markAnswered = function(index) {
            var b = navbuttons[index];
            var q = steps[index][steps[index].length - 1];
            if (!b || !q) {
                return;
            }
            var answered = Array.prototype.some.call(q.querySelectorAll('input, textarea, select, [contenteditable="true"]'),
                function(el) {
                    if (el.type === 'hidden' || el.type === 'submit' || el.type === 'button' || /:flagged$/.test(el.name || '')) {
                        return false;
                    }
                    if (el.type === 'radio' || el.type === 'checkbox') {
                        return el.checked;
                    }
                    if (el.isContentEditable) {
                        return el.textContent.trim() !== '';
                    }
                    if (el.tagName === 'SELECT') {
                        return el.value !== '' && el.value !== '0'; // "Choose..." of matching questions.
                    }
                    return String(el.value || '').trim() !== '';
                });
            b.classList.toggle('answersaved', answered);
            b.classList.toggle('notyetanswered', !answered);
            var number = b.querySelector('[aria-hidden="true"]');
            var status = fill(answered ? s.answered : s.notanswered, {number: number ? number.textContent : index + 1});
            b.title = status;
            var hiddenlabel = b.querySelector('.visually-hidden');
            if (hiddenlabel) {
                hiddenlabel.textContent = status;
            }
        };
        var go = function(index) {
            if (index < 0 || index >= steps.length || index === current) {
                return;
            }
            markAnswered(current);
            saveNow();
            show(index, true);
        };
        next.addEventListener('click', function() {
            go(current + 1);
        });
        if (prev) {
            prev.addEventListener('click', function() {
                go(current - 1);
            });
        }
        // Navigator: jump to a question (free navigation only); in a sequential exam it only shows the progress.
        document.addEventListener('click', function(e) {
            var b = e.target.closest ? e.target.closest('#mod_quiz_navblock .qnbutton') : null;
            if (!b) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            if (!cfg.sequential) {
                go(navbuttons.indexOf(b));
            }
        }, true);
        // Enter in a short answer moves on instead of finishing the attempt.
        form.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'submit'
                    && current < steps.length - 1) {
                e.preventDefault();
                go(current + 1);
            }
        });
        show(current, false);
    }

    // Full screen where the phone supports it (not on iPhone). All questions are on one page, so full screen stays
    // on until the attempt is finished; the first page asks with a dialog, the banner has a button to go back to it.
    var goFullscreen = function() {
        document.documentElement.requestFullscreen().catch(function() {
            return null;
        });
    };
    if (cfg.canfullscreen && document.fullscreenEnabled) {
        var fsbtn = document.createElement('button');
        fsbtn.type = 'button';
        fsbtn.className = 'rb-examguard-fs';
        fsbtn.textContent = s.fullscreenbtn;
        fsbtn.addEventListener('click', goFullscreen);
        banner.appendChild(fsbtn);
        if (cfg.firstpage && !document.fullscreenElement) {
            showModal(s.fullscreentitle, s.fullscreenbody, s.fullscreenbtn, goFullscreen);
        }
        document.addEventListener('fullscreenchange', function() {
            fsbtn.hidden = !!document.fullscreenElement;
            if (!document.fullscreenElement && !leaving && !submitting) {
                send('fullscreen', 'exit');
            }
        });
    }
}
