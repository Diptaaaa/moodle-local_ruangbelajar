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
 * Ruang Belajar ebook reader: shows a PDF with PDF.js (lib/pdfjs, Apache 2.0).
 *
 * Pages are laid out at once with their real size and drawn only when they come near the screen, so long ebooks
 * stay light on phones. When the watermark is on, it is drawn into every page picture. Written as plain AMD so the same file is used as amd/src and amd/build.
 *
 * @module     local_ruangbelajar/reader
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['local_ruangbelajar/watermark'], function(Watermark) {
    'use strict';

    var ZOOMS = [0.5, 0.75, 1, 1.25, 1.5, 2, 2.5, 3];
    var PHONE = window.matchMedia('(max-width: 767.98px)');
    // Phones in either orientation (a phone turned sideways is wider than 767px): touch screen, small height or width.
    var SMALLTOUCH = window.matchMedia('(max-width: 767.98px), (pointer: coarse) and (max-height: 600px)');

    /**
     * Reader state and behaviour for one PDF.
     *
     * @param {HTMLElement} root the [data-region="rb-reader"] element
     * @param {Object} config {url, lib}
     */
    var Reader = function(root, config) {
        this.root = root;
        this.config = config;
        this.pagesEl = root.querySelector('[data-region="pages"]');
        this.thumbsEl = root.querySelector('[data-region="thumbs"]');
        this.input = root.querySelector('[data-action="page"]');
        this.zoomIndex = ZOOMS.indexOf(1);
        this.current = 1;
        this.pages = [];
        this.sizes = [];
        this.rendered = {};
        this.thumbsDrawn = {};
    };

    Reader.prototype.start = function() {
        var self = this;
        var lib = this.config.lib;
        // Dynamic import keeps PDF.js (an ES module) out of RequireJS; it is only loaded on ebook pages.
        return import(lib + 'pdf.min.js').then(function(pdfjs) {
            self.pdfjs = pdfjs;
            pdfjs.GlobalWorkerOptions.workerSrc = lib + 'pdf.worker.min.js';
            return pdfjs.getDocument({
                url: self.config.url,
                withCredentials: true,
                cMapUrl: lib + 'cmaps/',
                cMapPacked: true,
                standardFontDataUrl: lib + 'standard_fonts/',
                wasmUrl: lib + 'wasm/',
                iccUrl: lib + 'iccs/',
                isEvalSupported: false,
                enableXfa: false
            }).promise;
        }).then(function(doc) {
            self.doc = doc;
            var all = [];
            for (var n = 1; n <= doc.numPages; n++) {
                all.push(doc.getPage(n));
            }
            return Promise.all(all);
        }).then(function(pages) {
            self.pages = pages;
            self.sizes = pages.map(function(page) {
                var vp = page.getViewport({scale: 1});
                return {width: vp.width, height: vp.height};
            });
            self.build();
            self.bind();
            return null;
        }).catch(function(error) {
            self.fail(error);
        });
    };

    Reader.prototype.fail = function(error) {
        window.console.error('Ruang Belajar reader:', error);
        this.root.querySelector('[data-region="status"]').classList.add('d-none');
        this.root.querySelector('[data-region="failed"]').classList.remove('d-none');
        this.root.classList.add('is-failed');
    };

    /** Width (CSS px) available for a page at zoom 100%. */
    Reader.prototype.fitWidth = function() {
        var style = window.getComputedStyle(this.pagesEl);
        var inner = this.pagesEl.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        return Math.max(200, inner);
    };

    /** Height (CSS px) available for a page (used in phone full screen, where a page fits the whole screen). */
    Reader.prototype.fitHeight = function() {
        if (this.fullPhone) {
            // Phone full screen sets its own top/bottom space to centre the pages: keep a fixed 12px edge here.
            return Math.max(200, this.pagesEl.clientHeight - 24);
        }
        var style = window.getComputedStyle(this.pagesEl);
        var inner = this.pagesEl.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
        return Math.max(200, inner);
    };

    /**
     * Scale of page n (1-based) at 100%: fits the width, capped so small pages are not blown up.
     * In phone full screen a page fits the screen in both directions, like a reading app.
     */
    Reader.prototype.scaleFor = function(n) {
        var size = this.sizes[n - 1];
        var base = this.fullPhone
            ? Math.min(this.fitWidth() / size.width, this.fitHeight() / size.height, 3)
            : Math.min(this.fitWidth() / size.width, 1.6);
        return base * ZOOMS[this.zoomIndex];
    };

    /** Whether most pages are wider than tall (reports, tables): those read better with the phone sideways. */
    Reader.prototype.isLandscape = function() {
        var wide = this.sizes.filter(function(size) {
            return size.width > size.height;
        }).length;
        return wide * 2 >= this.sizes.length;
    };

    /** Small notice at the top of the full-screen reader ("Putar HP ..."), gone after a few seconds or on rotation. */
    Reader.prototype.hint = function(show) {
        var self = this;
        if (this.hintEl) {
            this.hintEl.remove();
            this.hintEl = null;
        }
        window.clearTimeout(this.hintTimer);
        if (!show || !this.root.dataset.strRotate) {
            return;
        }
        this.hintEl = document.createElement('div');
        this.hintEl.className = 'rb-reader-rotatehint';
        this.hintEl.setAttribute('role', 'status');
        this.hintEl.innerHTML = '<i class="fa fa-rotate" aria-hidden="true"></i> ';
        this.hintEl.appendChild(document.createTextNode(this.root.dataset.strRotate));
        this.root.appendChild(this.hintEl);
        this.hintTimer = window.setTimeout(function() {
            self.hint(false);
        }, 5000);
    };

    /** Phone full screen on/off: page fits the screen, sideways for landscape documents, compact controls. */
    Reader.prototype.setFullPhone = function(on) {
        var self = this;
        var orientation = window.screen.orientation;
        this.fullPhone = on;
        this.root.classList.toggle('is-fullphone', on);
        if (!on) {
            this.hint(false);
            if (orientation && orientation.unlock) {
                try {
                    orientation.unlock();
                } catch (e) {
                    // Not locked: nothing to undo.
                }
            }
            return;
        }
        var portrait = window.matchMedia('(orientation: portrait)').matches;
        if (this.isLandscape() && portrait) {
            if (orientation && orientation.lock) {
                orientation.lock('landscape').catch(function() {
                    self.hint(true);
                });
            } else {
                this.hint(true);
            }
        }
    };

    Reader.prototype.build = function() {
        var self = this;
        var count = this.pages.length;
        this.root.querySelector('[data-region="status"]').remove();
        this.root.querySelector('[data-region="pagecount"]').textContent = count;
        this.input.max = count;
        var meta = document.querySelector('[data-region="pagemeta"]');
        if (meta) {
            meta.textContent = ' · ' + this.root.dataset.strPages.replace('__N__', count);
        }

        var end = this.root.querySelector('[data-region="end"]');
        this.pageEls = [];
        for (var n = 1; n <= count; n++) {
            var el = document.createElement('div');
            el.className = 'rb-pdf-page';
            el.dataset.page = n;
            el.setAttribute('role', 'img');
            el.setAttribute('aria-label', this.root.dataset.strPageof.replace('__C__', n).replace('__T__', count));
            this.pagesEl.insertBefore(el, end || null);
            this.pageEls.push(el);
        }
        if (end) {
            end.classList.remove('d-none');
        }
        // Hide the thumbnails rail for one-page documents before measuring the width.
        if (count < 2) {
            this.root.classList.add('is-single');
            this.root.classList.add('is-lastpage');
        }
        this.layout();

        // Thumbnails.
        for (var t = 1; t <= count; t++) {
            var thumb = document.createElement('button');
            thumb.type = 'button';
            thumb.className = 'rb-thumb-page';
            thumb.dataset.page = t;
            thumb.setAttribute('aria-label', this.root.dataset.strPage + ' ' + t);
            var ratio = this.sizes[t - 1].height / this.sizes[t - 1].width;
            thumb.innerHTML = '<span class="rb-thumb-canvas" style="aspect-ratio: 1 / ' + ratio.toFixed(4) + '"></span>' +
                '<span class="rb-thumb-no">' + t + '</span>';
            thumb.addEventListener('click', this.go.bind(this, t));
            this.thumbsEl.appendChild(thumb);
        }
        // Thumbnails are drawn when they scroll into the rail.
        if (count > 1) {
            this.thumbObserver = new IntersectionObserver(function(entries) {
                entries.forEach(function(entry) {
                    if (entry.isIntersecting) {
                        self.drawThumb(parseInt(entry.target.dataset.page, 10));
                    }
                });
            }, {root: this.thumbsEl, rootMargin: '300px 0px'});
            this.thumbsEl.querySelectorAll('.rb-thumb-page').forEach(function(thumb) {
                self.thumbObserver.observe(thumb);
            });
        }
        this.updateButtons();
        this.observe();
        // Draw the first page right away, the rest follow as they come near.
        this.draw(1);
        self.root.classList.add('is-ready');
    };

    /** Give every page placeholder its size for the current zoom. */
    Reader.prototype.layout = function() {
        this.layoutWidth = this.fitWidth();
        this.layoutHeight = this.fitHeight();
        // Zoomed in: pages are bigger than the screen, so phone full screen stops snapping page by page.
        this.root.classList.toggle('is-zoomed', ZOOMS[this.zoomIndex] > 1);
        for (var n = 1; n <= this.pageEls.length; n++) {
            var scale = this.scaleFor(n);
            var el = this.pageEls[n - 1];
            el.style.width = Math.floor(this.sizes[n - 1].width * scale) + 'px';
            el.style.height = Math.floor(this.sizes[n - 1].height * scale) + 'px';
        }
        this.centre();
        this.root.querySelector('[data-region="zoom"]').textContent = Math.round(ZOOMS[this.zoomIndex] * 100) + '%';
        this.root.querySelector('[data-action="zoomout"]').disabled = this.zoomIndex === 0;
        this.root.querySelector('[data-action="zoomin"]').disabled = this.zoomIndex === ZOOMS.length - 1;
    };

    /**
     * Phone full screen: space above the first page, below the last one and between pages, so that a page snapped
     * to the middle of the screen is centred and its neighbours stay just off screen (one page per swipe).
     */
    Reader.prototype.centre = function() {
        var style = this.pagesEl.style;
        if (!this.fullPhone) {
            style.paddingTop = style.paddingBottom = style.rowGap = '';
            return;
        }
        var area = this.pagesEl.clientHeight;
        var heights = this.pageEls.map(function(el) {
            return parseFloat(el.style.height) || 0;
        });
        var edge = function(h) {
            return Math.max(12, Math.floor((area - h) / 2));
        };
        style.paddingTop = edge(heights[0]) + 'px';
        style.paddingBottom = edge(heights[heights.length - 1]) + 'px';
        style.rowGap = (edge(Math.min.apply(null, heights)) + 12) + 'px';
    };

    /** Whether the pages scroll inside the reader (desktop, full screen) or with the window (phone). */
    Reader.prototype.scroller = function() {
        var overflow = window.getComputedStyle(this.pagesEl).overflowY;
        return (overflow === 'auto' || overflow === 'scroll') ? this.pagesEl : null;
    };

    Reader.prototype.observe = function() {
        var self = this;
        if (this.drawObserver) {
            this.drawObserver.disconnect();
            this.pageObserver.disconnect();
        }
        var root = this.scroller();
        this.visible = {};
        // Draw pages a little before they scroll into view.
        this.drawObserver = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting) {
                    self.draw(parseInt(entry.target.dataset.page, 10));
                }
            });
        }, {root: root, rootMargin: '600px 0px'});
        // Current page = the one covering the most of the reading area.
        this.pageObserver = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                self.visible[entry.target.dataset.page] = entry.intersectionRatio;
            });
            var best = self.current;
            var bestRatio = -1;
            Object.keys(self.visible).forEach(function(page) {
                if (self.visible[page] > bestRatio) {
                    bestRatio = self.visible[page];
                    best = parseInt(page, 10);
                }
            });
            if (bestRatio > 0) {
                self.setCurrent(best);
            }
        }, {root: root, threshold: [0, 0.25, 0.5, 0.75, 1]});
        this.pageEls.forEach(function(el) {
            self.drawObserver.observe(el);
            self.pageObserver.observe(el);
        });
    };

    /** Draw page n at the current zoom (no-op when it already is). */
    Reader.prototype.draw = function(n) {
        var self = this;
        var scale = this.scaleFor(n);
        var key = scale.toFixed(4);
        if (this.rendered[n] === key) {
            return;
        }
        this.rendered[n] = key;
        var page = this.pages[n - 1];
        var viewport = page.getViewport({scale: scale});
        var ratio = Math.min(window.devicePixelRatio || 1, 2);
        var canvas = document.createElement('canvas');
        canvas.width = Math.floor(viewport.width * ratio);
        canvas.height = Math.floor(viewport.height * ratio);
        canvas.style.width = Math.floor(viewport.width) + 'px';
        canvas.style.height = Math.floor(viewport.height) + 'px';
        page.render({
            canvas: canvas,
            viewport: viewport,
            transform: ratio !== 1 ? [ratio, 0, 0, ratio, 0, 0] : null
        }).promise.then(function() {
            // A newer zoom may have started meanwhile; only show the drawing that matches.
            if (self.rendered[n] === key) {
                Watermark.burn(canvas, ratio);
                var el = self.pageEls[n - 1];
                el.replaceChildren(canvas);
                el.classList.add('is-drawn');
            }
            self.drawThumb(n);
            return null;
        }).catch(function() {
            delete self.rendered[n];
        });
    };

    /** Small picture of page n in the thumbnails rail (drawn once). */
    Reader.prototype.drawThumb = function(n) {
        if (this.thumbsDrawn[n] || !this.thumbsEl || this.thumbsEl.offsetParent === null) {
            return;
        }
        this.thumbsDrawn[n] = true;
        var page = this.pages[n - 1];
        var viewport = page.getViewport({scale: 160 / this.sizes[n - 1].width});
        var canvas = document.createElement('canvas');
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        var holder = this.thumbsEl.querySelector('[data-page="' + n + '"] .rb-thumb-canvas');
        page.render({canvas: canvas, viewport: viewport}).promise.then(function() {
            Watermark.burn(canvas, 0.5);
            holder.replaceChildren(canvas);
            return null;
        }).catch(function() {
            return null;
        });
    };

    Reader.prototype.setCurrent = function(n) {
        this.current = n;
        // On the last page phone full screen offers "Tandai selesai" (the card under the pages is hidden there).
        this.root.classList.toggle('is-lastpage', n >= this.pages.length);
        if (document.activeElement !== this.input) {
            this.input.value = n;
        }
        this.updateButtons();
        var active = this.thumbsEl.querySelector('.is-active');
        if (active) {
            active.classList.remove('is-active');
            active.removeAttribute('aria-current');
        }
        var thumb = this.thumbsEl.querySelector('[data-page="' + n + '"]');
        if (thumb) {
            thumb.classList.add('is-active');
            thumb.setAttribute('aria-current', 'page');
            this.drawThumb(n);
            var rail = this.thumbsEl;
            if (thumb.offsetTop < rail.scrollTop || thumb.offsetTop + thumb.offsetHeight > rail.scrollTop + rail.clientHeight) {
                rail.scrollTop = thumb.offsetTop - rail.clientHeight / 3;
            }
        }
    };

    Reader.prototype.updateButtons = function() {
        this.root.querySelector('[data-action="prev"]').disabled = this.current <= 1;
        this.root.querySelector('[data-action="next"]').disabled = this.current >= this.pages.length;
    };

    /** Scroll page n to the top of the reading area. */
    Reader.prototype.go = function(n) {
        n = Math.max(1, Math.min(this.pages.length, n));
        var el = this.pageEls[n - 1];
        var scroller = this.scroller();
        if (scroller && this.fullPhone) {
            // Same position the scroll snap uses: the page in the middle of the screen.
            scroller.scrollTop = el.offsetTop - Math.max(0, (scroller.clientHeight - el.offsetHeight) / 2);
        } else if (scroller) {
            scroller.scrollTop = el.offsetTop - parseFloat(window.getComputedStyle(scroller).paddingTop);
        } else {
            var navbar = document.querySelector('.navbar.fixed-top');
            var top = el.getBoundingClientRect().top + window.scrollY - (navbar ? navbar.offsetHeight : 0) - 12;
            window.scrollTo({top: top});
        }
        this.setCurrent(n);
        this.draw(n);
    };

    Reader.prototype.zoom = function(step) {
        var next = Math.max(0, Math.min(ZOOMS.length - 1, this.zoomIndex + step));
        if (next === this.zoomIndex) {
            return;
        }
        var keep = this.current;
        this.zoomIndex = next;
        this.relayout(keep);
    };

    /** Re-size all pages (zoom, window resize, full screen) and redraw the ones on screen. */
    Reader.prototype.relayout = function(keep) {
        this.layout();
        this.observe();
        this.go(keep);
    };

    Reader.prototype.bind = function() {
        var self = this;
        var root = this.root;
        root.querySelector('[data-action="prev"]').addEventListener('click', function() {
            self.go(self.current - 1);
        });
        root.querySelector('[data-action="next"]').addEventListener('click', function() {
            self.go(self.current + 1);
        });
        root.querySelector('[data-action="zoomin"]').addEventListener('click', function() {
            self.zoom(1);
        });
        root.querySelector('[data-action="zoomout"]').addEventListener('click', function() {
            self.zoom(-1);
        });
        this.input.addEventListener('change', function() {
            var n = parseInt(self.input.value, 10);
            if (!isNaN(n)) {
                self.go(n);
            }
            self.input.value = self.current;
        });

        var thumbsBtn = root.querySelector('[data-action="thumbs"]');
        thumbsBtn.addEventListener('click', function() {
            var hidden = root.classList.toggle('thumbs-hidden');
            thumbsBtn.setAttribute('aria-pressed', hidden ? 'false' : 'true');
            if (!hidden) {
                self.drawThumb(self.current);
            }
            self.relayout(self.current);
        });

        var fullBtn = root.querySelector('[data-action="fullscreen"]');
        if (!document.fullscreenEnabled || !root.requestFullscreen) {
            fullBtn.classList.add('d-none');
        } else {
            fullBtn.addEventListener('click', function() {
                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else {
                    root.requestFullscreen().catch(function() {
                        return null;
                    });
                }
            });
            document.addEventListener('fullscreenchange', function() {
                var on = document.fullscreenElement === root;
                fullBtn.querySelector('i').className = 'fa ' + (on ? 'fa-compress' : 'fa-expand');
                // Decided once when entering: a phone turned sideways stays in phone full screen.
                self.setFullPhone(on && SMALLTOUCH.matches);
                self.relayout(self.current);
            });
        }

        // Keyboard: arrows / Page Up / Page Down when the reading area has focus.
        this.pagesEl.addEventListener('keydown', function(e) {
            if (e.key === 'PageDown' || (e.key === 'ArrowRight')) {
                self.go(self.current + 1);
                e.preventDefault();
            } else if (e.key === 'PageUp' || (e.key === 'ArrowLeft')) {
                self.go(self.current - 1);
                e.preventDefault();
            }
        });

        // Re-fit when the available width changes (window resize, phone rotation, layout switch).
        var timer = null;
        var refit = function() {
            window.clearTimeout(timer);
            timer = window.setTimeout(function() {
                // In phone full screen the height counts too (rotation, browser bars).
                if (Math.abs(self.fitWidth() - self.layoutWidth) > 4
                        || (self.fullPhone && Math.abs(self.fitHeight() - self.layoutHeight) > 4)) {
                    if (self.fullPhone && window.matchMedia('(orientation: landscape)').matches) {
                        self.hint(false);
                    }
                    self.relayout(self.current);
                }
            }, 150);
        };
        if (window.ResizeObserver) {
            new ResizeObserver(refit).observe(this.pagesEl);
        } else {
            window.addEventListener('resize', refit);
        }
        if (PHONE.addEventListener) {
            PHONE.addEventListener('change', function() {
                self.relayout(self.current);
            });
        }
    };

    return {
        /**
         * Start the reader on the page.
         *
         * @param {Object} config {url: PDF file URL, lib: base URL of lib/pdfjs/}
         */
        init: function(config) {
            var root = document.querySelector('[data-region="rb-reader"]');
            if (!root) {
                return;
            }
            new Reader(root, config).start();
        }
    };
});
