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
 * Watermark on learning content: "name · NIK" / "outlet · date time", repeated diagonally over the whole screen,
 * plus a small label that moves around on videos (so it cannot be cropped away), and the same text drawn into
 * the pages of the PDF reader.
 *
 * Written as plain AMD so the same file is used as amd/src and amd/build (no grunt build step needed).
 *
 * @module     local_ruangbelajar/watermark
 * @copyright  2026 the local_ruangbelajar authors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var ANGLE = -22 * Math.PI / 180;
    var FONT = 'Arial, Helvetica, sans-serif';

    var config = null;
    var offset = 0;
    var layer = null;
    var current = '';
    var badges = [];
    var style = '';

    /**
     * Date and time now (server clock), in the user's time zone.
     *
     * @return {string}
     */
    var stamp = function() {
        var date = new Date(Date.now() + offset);
        var options = {day: '2-digit', month: '2-digit', year: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false};
        try {
            return new Intl.DateTimeFormat('id-ID', Object.assign({timeZone: config.timezone}, options)).format(date);
        } catch (e) {
            return new Intl.DateTimeFormat('id-ID', options).format(date);
        }
    };

    /**
     * The watermark in two short lines, so a whole copy fits on a phone screen:
     * "name · NIK" and "outlet · date time".
     *
     * @return {string[]}
     */
    var lines = function() {
        return [config.text, (config.text2 ? config.text2 + ' · ' : '') + stamp()];
    };

    /**
     * Layout of the pattern. Rows are "h" apart and every other row is shifted by half a width,
     * so neighbouring texts never run into each other along the diagonal.
     *
     * @param {number} length width in pixels of the longer line at the pattern's font size
     * @return {{w: number, h: number, size: number}}
     */
    var tile = function(length) {
        var size = config.dense ? 13 : 14;
        var across = length * Math.cos(-ANGLE);
        var tall = length * Math.sin(-ANGLE) + size * 2.4;
        return {
            w: Math.round(across + (config.dense ? 36 : 120)),
            h: Math.round(tall + size * 1.5 + (config.dense ? 10 : 60)),
            size: size
        };
    };

    /**
     * Estimated text width (the SVG forces each line to exactly this width with textLength).
     *
     * @param {string} text
     * @return {number}
     */
    var estimate = function(text) {
        return Math.round(text.length * (config.dense ? 13 : 14) * 0.6);
    };

    /**
     * The pattern as an SVG picture: one tile is w × 2h with a copy in the first row and half copies at the edges
     * of the second row, so tiles join up seamlessly.
     *
     * @param {string[]} text the two lines
     * @return {string} data URL
     */
    var picture = function(text) {
        var lengths = text.map(estimate);
        var t = tile(Math.max.apply(null, lengths));
        var deg = ANGLE * 180 / Math.PI;
        var safe = text.map(function(l) {
            return l.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        });
        var one = function(x, y) {
            var out = '<g transform="rotate(' + deg + ' ' + x + ' ' + y + ')">';
            [-0.65, 0.65].forEach(function(dy, i) {
                out += '<text x="' + x + '" y="' + (y + dy * t.size * 1.25) + '" textLength="' + lengths[i] + '" ' +
                    'lengthAdjust="spacingAndGlyphs">' + safe[i] + '</text>';
            });
            return out + '</g>';
        };
        var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + t.w + '" height="' + (t.h * 2) + '">' +
            '<g font-family="' + FONT + '" font-size="' + t.size + '" font-weight="700" text-anchor="middle" ' +
            'dominant-baseline="middle" fill="rgba(23,46,85,0.17)" stroke="rgba(255,255,255,0.28)" stroke-width="3" ' +
            'paint-order="stroke">' +
            one(t.w / 2, t.h / 2) + one(0, t.h * 1.5) + one(t.w, t.h * 1.5) +
            '</g></svg>';
        return 'url("data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg) + '")';
    };
    /** Put the layer back if something removed or changed it. */
    var guard = function() {
        if (!layer) {
            return;
        }
        var host = document.fullscreenElement || document.body;
        if (!layer.isConnected || layer.parentNode !== host) {
            host.appendChild(layer);
        }
        if (layer.getAttribute('style') !== style) {
            layer.setAttribute('style', style);
        }
        if (!layer.classList.contains('rb-wm-layer')) {
            layer.className = 'rb-wm-layer';
        }
    };

    /** Redraw everything when the minute changes. */
    var refresh = function() {
        var text = lines();
        if (text.join('\n') === current) {
            return;
        }
        current = text.join('\n');
        style = 'position: fixed; inset: 0; z-index: 2147483000; pointer-events: none; background-repeat: repeat; ' +
            'background-image: ' + picture(text) + ';';
        guard();
        badges.forEach(function(item) {
            item.badge.textContent = current;
        });
    };

    /**
     * Move a video label to a new random place inside its player.
     *
     * @param {HTMLElement} badge
     */
    var move = function(badge) {
        badge.style.top = (6 + Math.random() * 64).toFixed(1) + '%';
        badge.style.left = (3 + Math.random() * 32).toFixed(1) + '%';
    };

    return {
        /**
         * Show the watermark on the page.
         *
         * @param {Object} cfg {text (name · NIK), text2 (outlet), timezone, servertime (ms), dense,
         *     overlay: false = only drawn into PDF pages}
         */
        init: function(cfg) {
            if (config) {
                return;
            }
            config = cfg;
            offset = cfg.servertime - Date.now();
            if (cfg.overlay !== false) {
                layer = document.createElement('div');
                layer.className = 'rb-wm-layer';
                layer.setAttribute('aria-hidden', 'true');
            }
            refresh();

            // Videos: a label that moves every 20 seconds.
            document.querySelectorAll('[data-wm-badge]').forEach(function(box) {
                var badge = document.createElement('span');
                badge.className = 'rb-wm-badge';
                badge.setAttribute('aria-hidden', 'true');
                badge.textContent = current;
                box.appendChild(badge);
                move(badge);
                badges.push({badge: badge, box: box});
            });
            window.setInterval(function() {
                badges.forEach(function(item) {
                    if (!item.badge.isConnected) {
                        item.box.appendChild(item.badge);
                    }
                    move(item.badge);
                });
            }, 20000);
            window.setInterval(refresh, 10000);

            // Full screen: the layer goes inside the full-screen element, otherwise it would not be seen.
            if (layer) {
                document.addEventListener('fullscreenchange', guard);
                new MutationObserver(guard).observe(document.body, {childList: true});
                new MutationObserver(guard).observe(layer, {attributes: true});
            }
            document.addEventListener('visibilitychange', refresh);
        },

        /** @return {boolean} whether the watermark is on for this page */
        active: function() {
            return config !== null;
        },

        /**
         * Draw the watermark into a canvas (PDF pages), so it is part of the picture itself.
         *
         * @param {HTMLCanvasElement} canvas
         * @param {number} ratio canvas pixels per CSS pixel of the pattern
         */
        burn: function(canvas, ratio) {
            if (!config) {
                return;
            }
            var ctx = canvas.getContext('2d');
            var text = lines();
            ctx.save();
            var size = config.dense ? 13 : 14;
            ctx.font = '700 ' + (size * ratio) + 'px ' + FONT;
            var t = tile(Math.max(ctx.measureText(text[0]).width, ctx.measureText(text[1]).width) / ratio);
            var w = t.w * ratio;
            var h = t.h * ratio;
            var gap = 0.65 * size * 1.25 * ratio;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.lineWidth = 3 * ratio;
            ctx.lineJoin = 'round';
            ctx.strokeStyle = 'rgba(255,255,255,0.28)';
            ctx.fillStyle = 'rgba(23,46,85,0.17)';
            var draw = function(x, y) {
                ctx.save();
                ctx.translate(x, y);
                ctx.rotate(ANGLE);
                ctx.strokeText(text[0], 0, -gap);
                ctx.fillText(text[0], 0, -gap);
                ctx.strokeText(text[1], 0, gap);
                ctx.fillText(text[1], 0, gap);
                ctx.restore();
            };
            for (var row = 0; row * h <= canvas.height + h; row++) {
                var shift = row % 2 ? 0 : w / 2;
                for (var x = shift - w; x <= canvas.width + w; x += w) {
                    draw(x, row * h + h / 2);
                }
            }
            ctx.restore();
        }
    };
});
