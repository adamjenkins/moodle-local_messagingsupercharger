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
 * The voice note and video recorder in the send area. It records with the browser's own
 * MediaRecorder (no library) and hands the finished clip to the composer, which uploads
 * it and sends it like an attachment. Adapted from assignsubmission_recording's recorder.
 *
 * @module     local_messagingsupercharger/recorder
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {config, str} from 'local_messagingsupercharger/state';
import {el, button, icon} from 'local_messagingsupercharger/dom';

/** Container preferences, best first: MP4 (Safari, newer Chrome), then Ogg (Firefox), then WebM. */
const AUDIO_TYPES = ['audio/mp4;codecs=mp4a.40.2', 'audio/mp4', 'audio/ogg;codecs=opus', 'audio/webm;codecs=opus',
    'audio/webm'];
const VIDEO_TYPES = ['video/mp4;codecs=avc1,mp4a.40.2', 'video/mp4', 'video/webm;codecs=vp8,opus', 'video/webm'];

/** About 0.5 MB a minute of audio, and 5 MB a minute of video. */
const AUDIO_BITRATE = 64000;
const VIDEO_BITRATE = 600000;

/**
 * The first of some MIME types the browser can record, or '' to let it choose.
 *
 * @param {String[]} types
 * @returns {String}
 */
const pickType = (types) => {
    if (typeof MediaRecorder.isTypeSupported !== 'function') {
        return '';
    }
    return types.find((type) => MediaRecorder.isTypeSupported(type)) || '';
};

/**
 * File extension for a recorded MIME type. The server only accepts a recording whose
 * content is the container its extension names.
 *
 * @param {String} mime
 * @param {String} kind 'audio' or 'video'
 * @returns {String}
 */
const extensionFor = (mime, kind) => {
    const type = (mime || '').toLowerCase();
    if (type.includes('mp4')) {
        return kind === 'video' ? 'mp4' : 'm4a';
    }
    if (type.includes('ogg')) {
        return 'ogg';
    }
    return 'webm';
};

/**
 * Seconds as M:SS.
 *
 * @param {Number} seconds
 * @returns {String}
 */
const clock = (seconds) => {
    const whole = Math.max(0, Math.floor(seconds));
    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
};

// No named exports: Moodle's AMD build returns only the default export of a module that has one.
export default class Recorder {
    /**
     * Can this browser record at all? (Not on a plain-HTTP site: browsers offer the microphone
     * and camera to secure pages only.)
     *
     * @returns {Boolean}
     */
    static supported() {
        return !!(window.MediaRecorder && navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
    }

    /**
     * @param {Function} onDone Called with the recorded File and its kind ('audio' or 'video')
     * @param {Function} announce Called with a message for screen reader users
     */
    constructor(onDone, announce) {
        this.onDone = onDone;
        this.announce = announce;
        this.mediaRecorder = null;
        this.stream = null;
        this.chunks = [];
        this.kind = '';
        this.token = 0;
        this.asking = false;
        this.timer = null;
        this.started = 0;
        this.discard = false;
        this.autoStopped = false;
        this.panel = null;
    }

    /**
     * The panel shown while recording: the camera preview, the elapsed time, Stop and Cancel.
     *
     * @returns {HTMLElement}
     */
    build() {
        this.preview = el('video', {className: 'msgsc-recorder-preview', muted: true, playsinline: true,
            'aria-label': str('recordingpreview'), hidden: true});
        this.time = el('span', {className: 'msgsc-recorder-time', role: 'timer', 'aria-label': str('recordingtime')});
        this.stopButton = button(' ' + str('recordingstop'), {className: 'btn btn-danger btn-sm msgsc-recorder-stop'});
        this.stopButton.insertBefore(icon('fa fa-stop'), this.stopButton.firstChild);
        this.stopButton.addEventListener('click', () => this.stop());
        this.cancelButton = button(str('recordingcancel'), {className: 'btn btn-secondary btn-sm msgsc-recorder-cancel'});
        this.cancelButton.addEventListener('click', () => this.cancel(true));
        this.panel = el('div', {className: 'msgsc-recorder', hidden: true}, [
            this.preview,
            el('div', {className: 'msgsc-recorder-bar d-flex align-items-center'}, [
                el('span', {className: 'msgsc-recorder-dot', 'aria-hidden': 'true'}),
                this.time,
                this.stopButton,
                this.cancelButton,
            ]),
        ]);
        return this.panel;
    }

    /**
     * Is a recording under way (or waiting for the browser's permission)?
     *
     * @returns {Boolean}
     */
    busy() {
        return this.asking || !!this.mediaRecorder || !!this.stream;
    }

    /**
     * Start recording.
     *
     * @param {String} kind 'audio' or 'video'
     */
    async start(kind) {
        if (this.busy()) {
            return;
        }
        if (!Recorder.supported()) {
            this.announce(str('recordingunsupported'), true);
            return;
        }
        const token = ++this.token;
        const video = kind === 'video';
        let stream;
        this.asking = true;
        try {
            stream = await navigator.mediaDevices.getUserMedia(video
                ? {audio: true, video: {width: {ideal: 640}, height: {ideal: 480}, facingMode: 'user'}}
                : {audio: true});
        } catch (e) {
            if (token === this.token) {
                this.announce(str('recordingnopermission'), true);
            }
            return;
        } finally {
            this.asking = false;
        }
        if (token !== this.token) {
            // Cancelled, or the conversation changed, while the browser was asking.
            stream.getTracks().forEach((track) => track.stop());
            return;
        }
        this.stream = stream;
        const mimeType = pickType(video ? VIDEO_TYPES : AUDIO_TYPES);
        const options = {audioBitsPerSecond: AUDIO_BITRATE};
        if (video) {
            options.videoBitsPerSecond = VIDEO_BITRATE;
        }
        if (mimeType) {
            options.mimeType = mimeType;
        }
        try {
            this.mediaRecorder = new MediaRecorder(stream, options);
        } catch (e) {
            this.stopStream();
            this.announce(str('recordingunsupported'), true);
            return;
        }
        this.kind = video ? 'video' : 'audio';
        this.chunks = [];
        this.discard = false;
        this.autoStopped = false;
        this.mediaRecorder.addEventListener('dataavailable', (e) => {
            if (e.data && e.data.size > 0) {
                this.chunks.push(e.data);
            }
        });
        this.mediaRecorder.addEventListener('stop', () => this.finish());
        this.mediaRecorder.start(1000);
        this.started = Date.now();

        if (this.panel) {
            this.preview.hidden = !video;
            if (video) {
                this.preview.muted = true;
                this.preview.srcObject = stream;
                this.preview.play().catch(() => null);
            }
            this.panel.hidden = false;
            this.tick();
            this.timer = setInterval(() => this.tick(), 250);
            this.stopButton.focus();
        }
        this.announce(str('recordingstarted'));
    }

    /**
     * Update the time shown, and stop at the maximum length.
     */
    tick() {
        const max = config().maxrecordingduration || 180;
        const elapsed = (Date.now() - this.started) / 1000;
        this.time.textContent = `${clock(elapsed)} / ${clock(max)}`;
        if (elapsed >= max && this.mediaRecorder && this.mediaRecorder.state === 'recording') {
            this.autoStopped = true;
            this.stop();
        }
    }

    /**
     * Stop recording and keep the clip.
     */
    stop() {
        if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
            this.mediaRecorder.stop();
        } else {
            this.cleanUp();
        }
    }

    /**
     * Stop recording and throw the clip away.
     *
     * @param {Boolean} announce Tell screen reader users
     */
    cancel(announce) {
        const wasBusy = this.busy();
        this.token++;
        this.discard = true;
        this.stop();
        if (announce && wasBusy) {
            this.announce(str('recordingcancelled'));
        }
    }

    /**
     * The recorder has stopped: hand over the clip unless it was cancelled.
     */
    finish() {
        const recorder = this.mediaRecorder;
        const chunks = this.chunks;
        const kind = this.kind;
        this.cleanUp();
        if (this.discard || !chunks.length) {
            return;
        }
        const mime = (recorder && recorder.mimeType) || chunks[0].type || '';
        const type = mime.split(';')[0];
        const stamp = new Date().toISOString().replace(/[^0-9]/g, '').slice(0, 14);
        const name = `${kind === 'video' ? 'video' : 'voice-note'}-${stamp}.${extensionFor(mime, kind)}`;
        const file = new File([new Blob(chunks, {type})], name, {type});
        if (this.autoStopped) {
            this.announce(str('recordingautostopped'));
        }
        this.onDone(file, kind);
    }

    /**
     * Release the microphone and camera and hide the panel.
     */
    cleanUp() {
        if (this.timer) {
            clearInterval(this.timer);
            this.timer = null;
        }
        this.mediaRecorder = null;
        this.chunks = [];
        this.stopStream();
        if (this.panel) {
            this.preview.srcObject = null;
            this.preview.hidden = true;
            this.panel.hidden = true;
        }
    }

    /**
     * Stop every track of the stream, so the browser's recording indicator goes off.
     */
    stopStream() {
        if (this.stream) {
            this.stream.getTracks().forEach((track) => track.stop());
            this.stream = null;
        }
    }
}
