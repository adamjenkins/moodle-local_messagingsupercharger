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
 * Message attachments.
 *
 * Messages have no context of their own, so attachments live in the system context
 * under this plugin, itemid = an attachment set id. The set records the conversation,
 * and the pluginfile callback serves a file only to a member of that conversation.
 * Files are uploaded first into the sender's ordinary draft area (so the drawer and
 * the rich-text modal share one upload mechanism) and moved into the set on send.
 *
 * @package    local_messagingsupercharger
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attachments {
    /** @var string File area for attached files. */
    const AREA_ATTACHMENT = 'attachment';
    /** @var string File area for images embedded in rich text. */
    const AREA_INLINE = 'inline';
    /** @var string File area for link preview images. */
    const AREA_PREVIEW = 'preview';

    /** @var int Seconds a recording may run over the length limit: the recorder's last chunk. */
    const DURATION_MARGIN = 5;

    /** @var int Core's HTML cleaning clamps image width and height attributes to this. */
    const MAX_IMAGE_ATTRIBUTE = 1200;

    /**
     * The files currently in a user's draft area, optionally only those named.
     *
     * @param int $userid
     * @param int $draftitemid
     * @param string[]|null $filenames Only these files (null for all)
     * @return \stored_file[]
     */
    public static function draft_files(int $userid, int $draftitemid, ?array $filenames = null): array {
        if ($draftitemid <= 0) {
            return [];
        }
        $fs = get_file_storage();
        $usercontext = \context_user::instance($userid);
        $files = array_values($fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false));
        if ($filenames !== null) {
            $files = array_values(array_filter($files, fn($file) => in_array($file->get_filename(), $filenames, true)));
        }
        return $files;
    }

    /**
     * Check one prospective file against the admin limits.
     *
     * @param string $filename
     * @param int $filesize
     * @throws \moodle_exception With a message the user can act on
     */
    public static function validate_file(string $filename, int $filesize): void {
        $max = features::max_attachment_size();
        if ($filesize > $max) {
            throw new \moodle_exception(
                'attachmenttoolarge',
                features::COMPONENT,
                '',
                (object)['name' => $filename, 'max' => display_size($max)]
            );
        }
        $types = features::attachment_types();
        $util = new \core_form\filetypes_util();
        if (!$util->is_allowed_file_type($filename, $types)) {
            throw new \moodle_exception('attachmenttypenotallowed', features::COMPONENT, '', $filename);
        }
    }

    /**
     * What a user may send in a conversation: ordinary attachments, recordings, and
     * recordings with video. check_file() checks each file against these.
     *
     * @param \stdClass $conversation
     * @param int $userid
     * @return array ['attach' => bool, 'record' => bool, 'video' => bool, 'context' => the
     *         context the capabilities were checked in]
     */
    public static function rules(\stdClass $conversation, int $userid): array {
        $record = features::enabled(features::RECORDING)
            && conversations::has_capability('sendrecordings', $conversation, $userid);
        return [
            'attach' => features::enabled(features::ATTACHMENTS)
                && conversations::has_capability('sendattachments', $conversation, $userid),
            'record' => $record,
            'video' => $record && features::recording_video(),
            'context' => conversations::context($conversation),
        ];
    }

    /**
     * Throw unless the user may send files of some kind (attachments or recordings).
     *
     * @param array $rules From rules()
     * @param \stdClass $conversation
     * @param int $userid
     * @throws \moodle_exception
     */
    public static function require_can_send_files(array $rules, \stdClass $conversation, int $userid): void {
        if ($rules['attach'] || $rules['record']) {
            return;
        }
        features::require_enabled(features::ATTACHMENTS);
        conversations::require_capability('sendattachments', $conversation, $userid);
    }

    /**
     * Check one file against what the user may send. It goes as a recording when the user
     * may send recordings and it is one: a recorder format whose content really is that
     * container, video only where video is allowed, within the recording size limit. Any
     * other file goes as an ordinary attachment: attachments allowed, an allowed type,
     * within the attachment size limit.
     *
     * @param string $path File on disk
     * @param string $filename Its name, as uploaded
     * @param array $rules From rules()
     * @throws \moodle_exception With a message the user can act on
     */
    public static function check_file(string $path, string $filename, array $rules): void {
        $filesize = (int)filesize($path);
        if ($rules['record'] && media::is_recording_name($filename)) {
            $kind = media::kind_of_path($path, $filename);
            $max = features::max_recording_size();
            if ($kind === null) {
                $problem = new \moodle_exception('attachmentcontentmismatch', features::COMPONENT, '', $filename);
            } else if ($kind === media::VIDEO && !$rules['video']) {
                $problem = new \moodle_exception('recordingvideonotallowed', features::COMPONENT, '', $filename);
            } else if ($filesize > $max) {
                $problem = new \moodle_exception(
                    'attachmenttoolarge',
                    features::COMPONENT,
                    '',
                    (object)['name' => $filename, 'max' => display_size($max)]
                );
            } else if (self::too_long($path, $filename)) {
                $problem = new \moodle_exception(
                    'recordingtoolong',
                    features::COMPONENT,
                    '',
                    (object)['name' => $filename, 'max' => format_time(features::max_recording_duration())]
                );
            } else {
                return;
            }
            if (!$rules['attach']) {
                throw $problem;
            }
            // It may still go as an ordinary attachment, if its type and size are allowed for
            // those; if not, the recording's own problem is the one to report.
            try {
                self::validate_file($filename, $filesize);
            } catch (\moodle_exception $e) {
                throw $problem;
            }
            return;
        }
        if (!$rules['attach']) {
            // What require_enabled() and require_capability() would throw for attachments.
            features::require_enabled(features::ATTACHMENTS);
            throw new \required_capability_exception(
                $rules['context'],
                'local/messagingsupercharger:sendattachments',
                'nopermissions',
                ''
            );
        }
        self::validate_file($filename, $filesize);
    }

    /**
     * Is a recording longer than the limit? The recorder stops at the limit, so a longer file
     * was not made by it. The length is read from the file where it shows it (see
     * media::duration_of_path()); a file that does not is held only to the size limit.
     * A few seconds are allowed over the limit, for the recorder's last chunk.
     *
     * @param string $path File on disk
     * @param string $filename Its name, as uploaded
     * @return bool
     */
    protected static function too_long(string $path, string $filename): bool {
        $seconds = media::duration_of_path($path, $filename);
        return $seconds !== null && $seconds > features::max_recording_duration() + self::DURATION_MARGIN;
    }

    /**
     * Check a whole draft area against the admin limits. The upload endpoint checks as
     * files arrive; this repeats the checks at send time because the draft area is the
     * user's own and can be written by other core endpoints too.
     *
     * @param \stored_file[] $files
     * @param array|null $rules From rules(), to accept recordings; null checks every file as
     *        an ordinary attachment
     * @throws \moodle_exception
     */
    public static function validate_files(array $files, ?array $rules = null): void {
        if (count($files) > features::max_attachments()) {
            throw new \moodle_exception('toomanyattachments', features::COMPONENT, '', features::max_attachments());
        }
        foreach ($files as $file) {
            if ($rules === null) {
                self::validate_file($file->get_filename(), (int)$file->get_filesize());
                self::validate_stored_content($file);
                continue;
            }
            $path = $file->copy_content_to_temp('local_messagingsupercharger');
            try {
                self::check_file($path, $file->get_filename(), $rules);
                self::validate_content($path, $file->get_filename());
            } finally {
                @unlink($path);
            }
        }
    }

    /**
     * Content types refused whatever a file is called: programs, installers and scripts.
     * Names as reported by PHP's fileinfo.
     */
    const REFUSED_TYPES = [
        'application/x-dosexec', 'application/x-msdownload', 'application/vnd.microsoft.portable-executable',
        'application/x-executable', 'application/x-elf', 'application/x-sharedlib', 'application/x-pie-executable',
        'application/x-mach-binary', 'application/x-msi', 'application/x-ms-installer', 'application/x-ole-storage-msi',
        'application/java-archive', 'application/x-java-applet', 'application/vnd.android.package-archive',
        'text/x-shellscript', 'application/x-sh', 'text/x-php', 'application/x-php', 'text/x-msdos-batch',
        'application/x-bat',
    ];

    /**
     * Check that a file's contents match its name: programs and scripts are refused
     * whatever they are called, and images, recordings (Ogg, MP4 and WebM), PDFs and plain
     * text must really be what their extension says. Other types (office documents, archives and so on) cannot be told
     * apart reliably by content, so for them only the first rule applies; a site that
     * needs more should enable an antivirus plugin, which scan_upload() uses.
     *
     * @param string $path File on disk
     * @param string $filename Its name, as uploaded
     * @throws \moodle_exception
     */
    public static function validate_content(string $path, string $filename): void {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = strtolower((string)$finfo->file($path));
        if (in_array($detected, self::REFUSED_TYPES, true)) {
            throw new \moodle_exception('attachmentexecutable', features::COMPONENT, '', $filename);
        }
        $claimed = mimeinfo('type', $filename);
        if (file_mimetype_in_typegroup($claimed, 'web_image')) {
            if (str_starts_with($claimed, 'image/svg')) {
                $ok = in_array($detected, ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml'], true);
            } else {
                $info = @getimagesize($path);
                $ok = $info !== false && str_starts_with((string)($info['mime'] ?? ''), 'image/');
            }
        } else if (media::is_recording_name($filename)) {
            // Audio and video are played in the page, so they must be the container they claim.
            $ok = media::kind_of_path($path, $filename) !== null;
        } else if ($claimed === 'application/pdf') {
            $ok = $detected === 'application/pdf';
        } else if ($claimed === 'text/plain') {
            $ok = str_starts_with($detected, 'text/') || in_array($detected, ['application/json', 'application/x-empty',
                'inode/x-empty'], true);
            $ok = $ok && !in_array($detected, ['text/html', 'text/x-php', 'text/x-shellscript'], true);
        } else {
            $ok = true;
        }
        if (!$ok) {
            throw new \moodle_exception('attachmentcontentmismatch', features::COMPONENT, '', $filename);
        }
    }

    /**
     * Content check for a file already in the file store.
     *
     * @param \stored_file $file
     * @throws \moodle_exception
     */
    public static function validate_stored_content(\stored_file $file): void {
        $path = $file->copy_content_to_temp('local_messagingsupercharger');
        try {
            self::validate_content($path, $file->get_filename());
        } finally {
            @unlink($path);
        }
    }

    /**
     * Scan a file with the site's antivirus plugins, through core's antivirus manager
     * (does nothing if the site has none enabled). An infected file is deleted and the
     * manager throws with the plugin's message; it also logs, notifies and quarantines
     * as the site is configured to.
     *
     * @param string $path
     * @param string $filename
     * @throws \core\antivirus\scanner_exception
     */
    public static function scan_upload(string $path, string $filename): void {
        \core\antivirus\manager::scan_file($path, $filename, true);
    }

    /**
     * Total bytes of attachments (and embedded images) a user has stored in messages,
     * scheduled ones included.
     *
     * @param int $userid
     * @return int
     */
    public static function used_bytes(int $userid): int {
        global $DB;
        $sql = "SELECT COALESCE(SUM(f.filesize), 0)
                  FROM {files} f
                  JOIN {local_messagingsupercharger_attach} a ON a.id = f.itemid
                 WHERE f.contextid = :contextid AND f.component = :component
                   AND (f.filearea = :area1 OR f.filearea = :area2)
                   AND f.filename <> '.' AND a.userid = :userid";
        return (int)$DB->get_field_sql($sql, [
            'contextid' => \context_system::instance()->id,
            'component' => features::COMPONENT,
            'area1' => self::AREA_ATTACHMENT,
            'area2' => self::AREA_INLINE,
            'userid' => $userid,
        ]);
    }

    /**
     * Throw if storing more bytes would take the user over the storage quota.
     *
     * @param int $userid
     * @param int $morebytes Bytes about to be stored (including files waiting in the draft area)
     * @throws \moodle_exception
     */
    public static function check_quota(int $userid, int $morebytes): void {
        $quota = features::user_quota();
        if ($quota > 0 && self::used_bytes($userid) + $morebytes > $quota) {
            throw new \moodle_exception('quotaexceeded', features::COMPONENT, '', display_size($quota));
        }
    }

    /**
     * Every check an upload must pass before it is stored, in order: name and size,
     * number of files, core's limit on how fast drafts may be created, the storage quota,
     * the content check, and finally the site's antivirus.
     *
     * @param string $path Uploaded file on disk
     * @param string $filename
     * @param int $userid
     * @param int $draftitemid The draft area it is going into
     * @param array|null $rules From rules(), to accept recordings; null checks the file as an
     *        ordinary attachment
     * @throws \moodle_exception
     */
    public static function check_upload(
        string $path,
        string $filename,
        int $userid,
        int $draftitemid,
        ?array $rules = null
    ): void {
        $filesize = (int)filesize($path);
        if ($rules === null) {
            self::validate_file($filename, $filesize);
        } else {
            self::check_file($path, $filename, $rules);
        }
        $waiting = self::draft_files($userid, $draftitemid);
        if (count($waiting) >= features::max_attachments()) {
            throw new \moodle_exception('toomanyattachments', features::COMPONENT, '', features::max_attachments());
        }
        if (file_is_draft_areas_limit_reached($userid)) {
            throw new \file_exception('maxdraftitemids');
        }
        $waitingbytes = array_sum(array_map(fn($file) => (int)$file->get_filesize(), $waiting));
        self::check_quota($userid, $waitingbytes + $filesize);
        self::validate_content($path, $filename);
        self::scan_upload($path, $filename);
    }

    /**
     * Create an attachment set and move the draft files into it.
     *
     * @param int $userid Sender
     * @param int $conversationid
     * @param int $draftitemid Draft area holding attachments (0 for none)
     * @param int $editordraftitemid Draft area holding images embedded in rich text (0 for none)
     * @param string $html Rich text whose draftfile URLs should be rewritten
     * @param string[]|null $filenames Attach only these files from the draft area (null for all). The
     *        drawer names the files it shows, so that an upload abandoned or still in progress in the
     *        same draft area never goes out with this message.
     * @return array [set id or null, rewritten html]
     */
    public static function create_set(
        int $userid,
        int $conversationid,
        int $draftitemid,
        int $editordraftitemid,
        string $html,
        ?array $filenames = null
    ): array {
        global $DB;
        $attached = self::draft_files($userid, $draftitemid, $filenames);
        $inline = self::draft_files($userid, $editordraftitemid);
        if (!$attached && !$inline) {
            return [null, $html];
        }
        $conversation = conversations::get($conversationid);
        $rules = self::rules($conversation, $userid);
        self::require_can_send_files($rules, $conversation, $userid);
        self::validate_files($attached, $rules);
        if ($inline && !$rules['attach']) {
            // Images in rich text are attachments too.
            features::require_enabled(features::ATTACHMENTS);
            conversations::require_capability('sendattachments', $conversation, $userid);
        }
        foreach ($inline as $file) {
            self::validate_file($file->get_filename(), (int)$file->get_filesize());
            self::validate_stored_content($file);
        }
        $bytes = array_sum(array_map(fn($file) => (int)$file->get_filesize(), array_merge($attached, $inline)));
        self::check_quota($userid, $bytes);

        $setid = $DB->insert_record('local_messagingsupercharger_attach', (object)[
            'userid' => $userid,
            'conversationid' => $conversationid,
            'messageid' => null,
            'scheduledid' => null,
            'timecreated' => time(),
        ]);
        $syscontext = \context_system::instance();
        $options = ['subdirs' => 0, 'maxbytes' => features::max_attachment_size(), 'maxfiles' => -1];
        if ($attached) {
            // Copied by hand: file_save_draft_area_files() reads the draft area of whoever
            // is logged in, and the sender is not always that person (scheduled or scripted sends).
            $fs = get_file_storage();
            foreach ($attached as $file) {
                $fs->create_file_from_storedfile([
                    'contextid' => $syscontext->id,
                    'component' => features::COMPONENT,
                    'filearea' => self::AREA_ATTACHMENT,
                    'itemid' => $setid,
                    'filepath' => '/',
                    'userid' => $userid,
                ], $file);
            }
            if ($filenames === null) {
                self::clear_draft($userid, $draftitemid);
            } else {
                foreach ($attached as $file) {
                    $file->delete();
                }
            }
        }
        if ($inline) {
            global $USER;
            if ((int)$USER->id !== $userid) {
                // Rewriting draft URLs in the text relies on the logged-in user's draft area.
                throw new \coding_exception('Embedded images can only be saved by their sender');
            }
            $html = file_save_draft_area_files(
                $editordraftitemid,
                $syscontext->id,
                features::COMPONENT,
                self::AREA_INLINE,
                $setid,
                $options,
                $html
            );
            // Core renders messages without rewriting @@PLUGINFILE@@, so store absolute URLs.
            $html = file_rewrite_pluginfile_urls(
                $html,
                'pluginfile.php',
                $syscontext->id,
                features::COMPONENT,
                self::AREA_INLINE,
                $setid
            );
            self::clear_draft($userid, $editordraftitemid);
        }
        return [$setid, $html];
    }

    /**
     * Empty a user's draft area once its files have been used.
     *
     * @param int $userid
     * @param int $draftitemid
     */
    public static function clear_draft(int $userid, int $draftitemid): void {
        $fs = get_file_storage();
        $fs->delete_area_files(\context_user::instance($userid)->id, 'user', 'draft', $draftitemid);
    }

    /**
     * Link an attachment set to the message that carries it.
     *
     * @param int $setid
     * @param int $messageid
     */
    public static function link_to_message(int $setid, int $messageid): void {
        global $DB;
        $DB->set_field('local_messagingsupercharger_attach', 'messageid', $messageid, ['id' => $setid]);
        $DB->set_field('local_messagingsupercharger_attach', 'scheduledid', null, ['id' => $setid]);
    }

    /**
     * The attached (not inline) files of a set.
     *
     * @param int $setid
     * @return \stored_file[]
     */
    public static function set_files(int $setid): array {
        $fs = get_file_storage();
        return array_values($fs->get_area_files(
            \context_system::instance()->id,
            features::COMPONENT,
            self::AREA_ATTACHMENT,
            $setid,
            'filename',
            false
        ));
    }

    /**
     * URL of a file in a set.
     *
     * @param \stored_file $file
     * @param bool $download
     * @return \moodle_url
     */
    public static function file_url(\stored_file $file, bool $download = false): \moodle_url {
        return \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename(),
            $download
        );
    }

    /**
     * The HTML attachment list appended to a message. It is part of the message text,
     * so it shows wherever core shows messages: the drawer, the messages page, email
     * and the Moodle app. It uses plain links, images and audio and video players (for
     * recordings and other Ogg, MP4 and WebM files), which survive core's HTML cleaning
     * and read sensibly as text.
     *
     * @param int $setid
     * @return string
     */
    public static function render_list(int $setid): string {
        $files = self::set_files($setid);
        if (!$files) {
            return '';
        }
        $items = [];
        foreach ($files as $file) {
            $name = $file->get_filename();
            $url = self::file_url($file);
            $isimage = file_mimetype_in_typegroup($file->get_mimetype(), 'web_image');
            $kind = $isimage ? null : media::kind_of_stored($file);
            if ($isimage) {
                // The image itself, not a thumbnail: the page scales it to the width available
                // (never beyond its real size), and clicking it opens a full-size viewer.
                $attributes = ['src' => $url->out(false), 'alt' => $name, 'class' => 'msgsc-attachment-thumb'];
                $info = $file->get_imageinfo();
                if ($info && !empty($info['width']) && !empty($info['height'])) {
                    [$attributes['width'], $attributes['height']] = self::fit_dimensions(
                        (int)$info['width'],
                        (int)$info['height']
                    );
                }
                $content = \html_writer::empty_tag('img', $attributes);
                $items[] = \html_writer::link($url, $content, ['class' => 'msgsc-attachment msgsc-attachment-image',
                    'title' => $name]);
            } else if ($kind !== null) {
                $items[] = self::render_player($file, $kind);
            } else {
                $label = s($name) . ' (' . display_size($file->get_filesize()) . ')';
                $items[] = \html_writer::link(
                    self::file_url($file, true),
                    $label,
                    ['class' => 'msgsc-attachment msgsc-attachment-file']
                );
            }
        }
        return \html_writer::div(implode(' ', $items), 'msgsc-attachments');
    }

    /**
     * A player for an audio or video file, with a download link under it for places that
     * cannot play it (email, some apps). Spans only: cleanup::strip_attachments() finds the
     * end of the list at its first closing div. The class "nomediaplugin" keeps core's media
     * filter away: its VideoJS player plays WebM through ogv.js, which fails on recordings.
     *
     * @param \stored_file $file
     * @param string $kind media::AUDIO or media::VIDEO
     * @return string
     */
    protected static function render_player(\stored_file $file, string $kind): string {
        $name = $file->get_filename();
        $download = \html_writer::link(
            self::file_url($file, true),
            s($name) . ' (' . display_size($file->get_filesize()) . ')',
            ['class' => 'msgsc-attachment-file nomediaplugin']
        );
        $attributes = [
            'src' => self::file_url($file)->out(false),
            'controls' => 'controls',
            'preload' => 'metadata',
            'class' => 'nomediaplugin msgsc-player',
            'title' => $name,
        ];
        if ($kind === media::VIDEO) {
            $attributes['playsinline'] = 'playsinline';
        }
        $player = \html_writer::tag($kind === media::VIDEO ? 'video' : 'audio', '', $attributes);
        return \html_writer::span($player . ' ' . $download, 'msgsc-attachment msgsc-attachment-' . $kind);
    }

    /**
     * May this file be shown in the page rather than downloaded? Images, and the recorder's
     * audio and video formats (Ogg, MP4 and WebM), which the players in messages stream
     * (send_stored_file() answers range requests). Those formats are checked to be the
     * container they claim when they are uploaded and sent (validate_content()), and each
     * is served with its own media type, which no browser runs as a page. Everything else,
     * other audio and video formats included, is always a download, so uploaded HTML never
     * runs on the site.
     *
     * @param \stored_file $file
     * @return bool
     */
    public static function served_inline(\stored_file $file): bool {
        $mimetype = $file->get_mimetype();
        if (file_mimetype_in_typegroup($mimetype, 'web_image')) {
            return true;
        }
        return media::is_recording_name($file->get_filename())
            && file_mimetype_in_typegroup($mimetype, ['web_audio', 'web_video']);
    }

    /**
     * Scale image dimensions to fit within the attribute limit of core's HTML cleaning,
     * keeping the aspect ratio (the cleaning would clamp each one separately and distort
     * it). The page shows the image at up to its real size regardless.
     *
     * @param int $width
     * @param int $height
     * @return int[] [width, height]
     */
    public static function fit_dimensions(int $width, int $height): array {
        $scale = min(1, self::MAX_IMAGE_ATTRIBUTE / max($width, $height));
        return [max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale))];
    }

    /**
     * Delete an attachment set and its files.
     *
     * @param int $setid
     */
    public static function delete_set(int $setid): void {
        global $DB;
        $fs = get_file_storage();
        $syscontextid = \context_system::instance()->id;
        $fs->delete_area_files($syscontextid, features::COMPONENT, self::AREA_ATTACHMENT, $setid);
        $fs->delete_area_files($syscontextid, features::COMPONENT, self::AREA_INLINE, $setid);
        $DB->delete_records('local_messagingsupercharger_attach', ['id' => $setid]);
    }

    /**
     * May the user download a file from this set? Members of the set's conversation
     * who have not deleted the message may, and so may the uploader. A set that is not
     * yet attached to a message (a scheduled message) is visible to its uploader only.
     *
     * @param int $setid
     * @param int $userid
     * @return bool
     */
    public static function can_access_set(int $setid, int $userid): bool {
        global $DB;
        $set = $DB->get_record('local_messagingsupercharger_attach', ['id' => $setid]);
        if (!$set || $userid <= 0) {
            return false;
        }
        if ((int)$set->userid === $userid) {
            return true;
        }
        if (empty($set->messageid)) {
            return false;
        }
        if (!conversations::is_member($userid, (int)$set->conversationid)) {
            return false;
        }
        return !conversations::is_deleted_for((int)$set->messageid, $userid);
    }
}
