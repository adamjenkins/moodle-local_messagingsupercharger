// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Audio and video players in messages and in the send area.
 *
 * MediaRecorder writes WebM files without a duration, so native players report an
 * infinite (or unknown) length and show 0:00 until the clip has been played through.
 * Seeking far past the end once makes the browser scan the file and work out the real
 * duration, after which playback is rewound to the start. (From
 * assignsubmission_recording's playback module.)
 *
 * @module     local_messagingsupercharger/media
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolate} from 'local_messagingsupercharger/dom';

/**
 * Make a media element report its real duration if the file does not carry one.
 *
 * @param {HTMLMediaElement} player
 */
export const fixDuration = (player) => {
    if (player.dataset.msgscDuration) {
        return;
    }
    player.dataset.msgscDuration = '1';
    const resolve = () => {
        if (Number.isFinite(player.duration)) {
            return;
        }
        const rewind = () => {
            if (!Number.isFinite(player.duration)) {
                return;
            }
            player.removeEventListener('durationchange', rewind);
            player.currentTime = 0;
        };
        player.addEventListener('durationchange', rewind);
        player.currentTime = Number.MAX_SAFE_INTEGER;
    };
    if (player.readyState >= HTMLMediaElement.HAVE_METADATA) {
        resolve();
    } else {
        player.addEventListener('loadedmetadata', resolve, {once: true});
    }
};

/**
 * Prepare the players in one message's text: their real length, and clicks and keys on
 * them kept from core's message selection. Safe to call repeatedly.
 *
 * @param {HTMLElement} text A message text container
 */
export const prepare = (text) => {
    if (!text) {
        return;
    }
    text.querySelectorAll('audio.msgsc-player, video.msgsc-player').forEach((player) => {
        if (player.dataset.msgscPrepared) {
            return;
        }
        player.dataset.msgscPrepared = '1';
        isolate(player);
        fixDuration(player);
    });
};
