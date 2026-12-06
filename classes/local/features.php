<?php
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

namespace local_messagingsupercharger\local;

/**
 * Feature switches and plugin configuration.
 *
 * @package    local_messagingsupercharger
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class features {
    /** @var string Attachments and drag-and-drop images. */
    const ATTACHMENTS = 'attachments';
    /** @var string Audio and video recordings made in the send area. */
    const RECORDING = 'recording';
    /** @var string Rich text compose modal. */
    const RICHTEXT = 'richtext';
    /** @var string Mentions in group conversations. */
    const MENTIONS = 'mentions';
    /** @var string Reactions. */
    const REACTIONS = 'reactions';
    /** @var string Edit and delete own messages. */
    const EDITING = 'editing';
    /** @var string Pinned messages. */
    const PINNING = 'pinning';
    /** @var string Link previews. */
    const LINKPREVIEWS = 'linkpreviews';
    /** @var string Seen-by in group conversations. */
    const SEENBY = 'seenby';
    /** @var string Scheduled send. */
    const SCHEDULING = 'scheduling';
    /** @var string Message search. */
    const SEARCH = 'search';
    /** @var string Drag handle to change the drawer's width. */
    const RESIZABLEDRAWER = 'resizabledrawer';

    /** @var string[] Every feature, in settings order. */
    const ALL = [
        self::ATTACHMENTS, self::RECORDING, self::RICHTEXT, self::MENTIONS, self::REACTIONS, self::EDITING,
        self::PINNING, self::LINKPREVIEWS, self::SEENBY, self::SCHEDULING, self::SEARCH, self::RESIZABLEDRAWER,
    ];

    /** @var string[] File extensions the recorder writes, and the only ones accepted as recordings. */
    const RECORDING_EXTENSIONS = ['ogg', 'oga', 'm4a', 'mp4', 'webm'];

    /** @var string Component name. */
    const COMPONENT = 'local_messagingsupercharger';

    /**
     * Default on/off state of a feature. Link previews make the server fetch arbitrary
     * URLs, so they are off until an administrator turns them on.
     *
     * @param string $feature
     * @return bool
     */
    public static function default_enabled(string $feature): bool {
        return $feature !== self::LINKPREVIEWS;
    }

    /**
     * Is a feature enabled? Every feature also requires site messaging to be on.
     *
     * @param string $feature
     * @return bool
     */
    public static function enabled(string $feature): bool {
        global $CFG;
        if (empty($CFG->messaging)) {
            return false;
        }
        $value = get_config(self::COMPONENT, 'enable' . $feature);
        if ($value === false) {
            return self::default_enabled($feature);
        }
        return !empty($value);
    }

    /**
     * Throw unless a feature is enabled.
     *
     * @param string $feature
     * @throws \moodle_exception
     */
    public static function require_enabled(string $feature): void {
        if (!self::enabled($feature)) {
            throw new \moodle_exception('featuredisabled', self::COMPONENT);
        }
    }

    /**
     * Maximum size of one attachment in bytes, never above the site limit.
     *
     * @return int
     */
    public static function max_attachment_size(): int {
        global $CFG;
        $size = (int)get_config(self::COMPONENT, 'maxattachmentsize');
        if ($size <= 0) {
            $size = 5 * 1024 * 1024;
        }
        if (!empty($CFG->maxbytes)) {
            $size = min($size, (int)$CFG->maxbytes);
        }
        return $size;
    }

    /**
     * Maximum number of attachments on one message.
     *
     * @return int
     */
    public static function max_attachments(): int {
        $count = get_config(self::COMPONENT, 'maxattachments');
        return $count === false ? 5 : max(0, (int)$count);
    }

    /**
     * Allowed attachment types as a filetypes-util list.
     *
     * @return string[]
     */
    public static function attachment_types(): array {
        $types = get_config(self::COMPONENT, 'attachmenttypes');
        if ($types === false) {
            $types = 'web_image,document,archive,.txt';
        }
        $util = new \core_form\filetypes_util();
        return $util->normalize_file_types($types);
    }

    /**
     * Most bytes of attachments one user may keep in messages, 0 meaning no limit.
     *
     * @return int
     */
    public static function user_quota(): int {
        $quota = get_config(self::COMPONENT, 'userquota');
        return $quota === false ? 100 * 1024 * 1024 : max(0, (int)$quota);
    }

    /**
     * Seconds after which sent attachments are deleted, 0 meaning they are kept.
     *
     * @return int
     */
    public static function attachment_retention(): int {
        return max(0, (int)get_config(self::COMPONENT, 'attachmentretention'));
    }

    /**
     * Seconds a sender may edit or delete their message for, 0 meaning no limit.
     *
     * @return int
     */
    public static function edit_window(): int {
        $window = get_config(self::COMPONENT, 'editwindow');
        return $window === false ? 15 * MINSECS : max(0, (int)$window);
    }

    /**
     * Seconds to hold a message email back, 0 meaning core sends it straight away.
     *
     * @return int
     */
    public static function email_delay(): int {
        global $CFG;
        if (empty($CFG->messaging)) {
            return 0;
        }
        $delay = get_config(self::COMPONENT, 'emaildelay');
        return $delay === false ? 2 * MINSECS : max(0, (int)$delay);
    }

    /**
     * Seconds between the browser's refreshes of plugin data for an open conversation.
     *
     * @return int
     */
    public static function poll_interval(): int {
        $interval = (int)get_config(self::COMPONENT, 'pollinterval');
        return $interval > 0 ? max(5, $interval) : 15;
    }

    /**
     * May recordings include video, or only audio?
     *
     * @return bool
     */
    public static function recording_video(): bool {
        $value = get_config(self::COMPONENT, 'recordingvideo');
        return $value === false || !empty($value);
    }

    /**
     * Show a download link under the audio and video players in conversations? The link is
     * always in the message (emails and apps that cannot play the file need it); this only
     * decides whether the page shows it. Off unless the admin turns it on.
     *
     * @return bool
     */
    public static function show_download_links(): bool {
        return !empty(get_config(self::COMPONENT, 'showdownloadlinks'));
    }

    /**
     * Longest recording the recorder makes, in seconds.
     *
     * @return int
     */
    public static function max_recording_duration(): int {
        $duration = (int)get_config(self::COMPONENT, 'maxrecordingduration');
        return $duration > 0 ? $duration : 3 * MINSECS;
    }

    /**
     * Largest recording accepted, in bytes, never above the site limit. Recordings have their
     * own limit because a video of a few minutes is larger than most attachments.
     *
     * @return int
     */
    public static function max_recording_size(): int {
        global $CFG;
        $size = (int)get_config(self::COMPONENT, 'maxrecordingsize');
        if ($size <= 0) {
            $size = 20 * 1024 * 1024;
        }
        if (!empty($CFG->maxbytes)) {
            $size = min($size, (int)$CFG->maxbytes);
        }
        return $size;
    }
}
