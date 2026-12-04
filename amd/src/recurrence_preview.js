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
 * Keeps the "Last repeat" line of a recurring post form up to date as the fields change.
 *
 * Mirrors \mod_digestforum\recurrence::get_digest_time(): a repeat queued at time T goes out in the next
 * digest, sent at the digest hour in the server's timezone.
 *
 * @module     mod_digestforum/recurrence_preview
 * @copyright  2026 Marty Gilbert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    var DAY = 86400000;

    /**
     * The wall-clock parts of an instant in a timezone.
     *
     * @param {Number} ms Epoch milliseconds.
     * @param {String} timezone IANA timezone name.
     * @returns {Object} year, month (1-12), day, hour, minute, second.
     */
    var zonedParts = function(ms, timezone) {
        var parts = {};
        new Intl.DateTimeFormat('en-US', {
            timeZone: timezone,
            hourCycle: 'h23',
            year: 'numeric',
            month: 'numeric',
            day: 'numeric',
            hour: 'numeric',
            minute: 'numeric',
            second: 'numeric'
        }).formatToParts(new Date(ms)).forEach(function(part) {
            if (part.type !== 'literal') {
                parts[part.type] = parseInt(part.value, 10);
            }
        });
        return parts;
    };

    /**
     * The instant at which a wall-clock time occurs in a timezone. Out-of-range days roll over.
     *
     * @param {Number} year
     * @param {Number} month 1-12
     * @param {Number} day
     * @param {Number} hour
     * @param {Number} minute
     * @param {String} timezone IANA timezone name.
     * @returns {Number} Epoch milliseconds.
     */
    var zonedToEpoch = function(year, month, day, hour, minute, timezone) {
        var guess = Date.UTC(year, month - 1, day, hour, minute);
        // Correct by the zone's offset, twice, to settle across daylight saving changes.
        for (var i = 0; i < 2; i++) {
            var p = zonedParts(guess, timezone);
            var shown = Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);
            guess += Date.UTC(year, month - 1, day, hour, minute) - shown;
        }
        return guess;
    };

    /**
     * When a post queued at the given instant goes out in the digest.
     *
     * @param {Number} queuems Epoch milliseconds.
     * @param {Object} config
     * @returns {Number} Epoch milliseconds.
     */
    var digestTime = function(queuems, config) {
        // Like the server: midnight in the server's timezone plus the mail hour as elapsed time, which differs from
        // the wall-clock hour on daylight saving days.
        var offset = config.mailhour * 3600000;
        var p = zonedParts(queuems, config.servertimezone);
        var digest = zonedToEpoch(p.year, p.month, p.day, 0, 0, config.servertimezone) + offset;
        if (digest < queuems) {
            p = zonedParts(queuems + DAY, config.servertimezone);
            digest = zonedToEpoch(p.year, p.month, p.day, 0, 0, config.servertimezone) + offset;
        }
        return digest;
    };

    /**
     * The form field with the given name.
     *
     * @param {HTMLFormElement} form
     * @param {String} name
     * @returns {HTMLElement|null}
     */
    var field = function(form, name) {
        return form.elements.namedItem(name);
    };

    /**
     * The display start chosen on the form, in epoch milliseconds, or 0 if none.
     *
     * @param {HTMLFormElement} form
     * @param {Object} config
     * @returns {Number}
     */
    var displayStart = function(form, config) {
        var name = config.timestartfield;
        var enabled = name ? field(form, name + '[enabled]') : null;
        if (!enabled || !enabled.checked) {
            return 0;
        }
        var value = function(part) {
            var el = field(form, name + '[' + part + ']');
            return el ? parseInt(el.value, 10) : 0;
        };
        return zonedToEpoch(value('year'), value('month'), value('day'), value('hour'), value('minute'),
            config.usertimezone);
    };

    /**
     * Recalculate and show the date of the digest carrying the last repeat.
     *
     * @param {HTMLFormElement} form
     * @param {HTMLElement} target
     * @param {Object} config
     */
    var update = function(form, target, config) {
        var interval = parseInt((field(form, config.intervalfield) || {}).value, 10);
        var repeats = parseInt((field(form, config.repeatsfield) || {}).value, 10);
        if (!interval || !repeats) {
            return;
        }

        var start = config.fixedstart * 1000;
        if (!start) {
            // New posts are counted from now (the page load), or from the display start if later.
            start = Math.max(config.now * 1000, displayStart(form, config));
        }
        var digest = digestTime(start + repeats * interval * DAY, config);
        var date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
            timeZone: config.usertimezone,
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric'
        }).format(new Date(digest));
        var text = date;
        if (config.totaltext) {
            // The original post plus its repeats.
            text = config.totaltext.split('{date}').join(date).split('{total}').join(String(repeats + 1));
        }
        target.textContent = text;
    };

    return {
        /**
         * Watch the form's interval, repeat count and display start fields.
         *
         * @param {Object} config From \mod_digestforum\recurrence::add_last_repeat_preview().
         */
        init: function(config) {
            var target = document.querySelector('[data-region="digestforum-recurrence-last"]');
            var form = target ? target.closest('form') : null;
            if (!form || typeof Intl === 'undefined' || !Intl.DateTimeFormat.prototype.formatToParts) {
                // Keep the line calculated on the server.
                return;
            }

            var refresh = function() {
                try {
                    update(form, target, config);
                } catch (e) {
                    // Unknown timezone or similar: keep the last shown value.
                }
            };
            form.addEventListener('change', function(e) {
                var name = e.target.name || '';
                if (name === config.intervalfield || name === config.repeatsfield ||
                        (config.timestartfield && name.indexOf(config.timestartfield + '[') === 0)) {
                    refresh();
                }
            });
            refresh();
        }
    };
});
