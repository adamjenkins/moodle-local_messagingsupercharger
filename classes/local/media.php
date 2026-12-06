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
 * Tells audio from video in the files the recorder makes.
 *
 * Browsers record into three containers: WebM (Chrome, Edge, Firefox), MP4 (Safari, newer
 * Chrome) and Ogg (Firefox audio). Moodle files every ".webm" and ".mp4" as video, whatever
 * is inside, so a voice note recorded in Chrome would get a video player. The container's
 * track headers are read instead: a file is video only if it really has a video track.
 * The extension and the type the browser declares are chosen by the client, so only the
 * content is trusted.
 *
 * The container checks are those of local_textless_forum's recording class.
 *
 * @package    local_messagingsupercharger
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class media {
    /** @var string Matroska/WebM container. */
    const CONTAINER_MATROSKA = 'matroska';
    /** @var string ISO base media (MP4) container. */
    const CONTAINER_MP4 = 'mp4';
    /** @var string Ogg container. */
    const CONTAINER_OGG = 'ogg';

    /** @var string A file with sound only. */
    const AUDIO = 'audio';
    /** @var string A file with a video track. */
    const VIDEO = 'video';

    /** @var int How many bytes at each end of a file are inspected for track information. */
    const SNIFF_BYTES = 1048576;

    /** @var array Container each recording extension must hold. */
    const EXTENSION_CONTAINERS = [
        'ogg' => self::CONTAINER_OGG,
        'oga' => self::CONTAINER_OGG,
        'm4a' => self::CONTAINER_MP4,
        'mp4' => self::CONTAINER_MP4,
        'webm' => self::CONTAINER_MATROSKA,
    ];

    /**
     * Is this a file name the recorder could have written?
     *
     * @param string $filename
     * @return bool
     */
    public static function is_recording_name(string $filename): bool {
        return isset(self::EXTENSION_CONTAINERS[self::extension($filename)]);
    }

    /**
     * Audio or video, for a file on disk with a recording extension.
     *
     * @param string $path
     * @param string $filename Its name, for the extension
     * @return string|null self::AUDIO, self::VIDEO, or null when the content is not the
     *         container its extension names (or the name is not a recording's)
     */
    public static function kind_of_path(string $path, string $filename): ?string {
        if (!self::is_recording_name($filename)) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return null;
        }
        try {
            return self::kind_of_handle($handle, (int)@filesize($path), $filename);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Audio or video, for a stored file with a recording extension.
     *
     * @param \stored_file $file
     * @return string|null self::AUDIO, self::VIDEO or null, as for kind_of_path()
     */
    public static function kind_of_stored(\stored_file $file): ?string {
        if ($file->is_directory() || !self::is_recording_name($file->get_filename())) {
            return null;
        }
        try {
            $handle = $file->get_content_file_handle();
        } catch (\Exception $e) {
            // The content is missing from the file pool.
            return null;
        }
        if (!$handle) {
            return null;
        }
        try {
            return self::kind_of_handle($handle, (int)$file->get_filesize(), $file->get_filename());
        } finally {
            fclose($handle);
        }
    }

    /**
     * Audio or video, from the first and (for MP4) last bytes of a file.
     *
     * @param string $head The first {@see SNIFF_BYTES} bytes
     * @param string $tail The last {@see SNIFF_BYTES} bytes of an MP4 file larger than that, '' otherwise
     * @param string $filename Its name, for the extension
     * @return string|null self::AUDIO, self::VIDEO or null, as for kind_of_path()
     */
    public static function kind_of_bytes(string $head, string $tail, string $filename): ?string {
        $expected = self::EXTENSION_CONTAINERS[self::extension($filename)] ?? null;
        $container = self::detect_container($head);
        if ($expected === null || $container !== $expected) {
            return null;
        }
        return self::has_video_track($head, $tail, $container) ? self::VIDEO : self::AUDIO;
    }

    /**
     * Read the parts of an open file that kind_of_bytes() needs.
     *
     * @param resource $handle
     * @param int $size
     * @param string $filename
     * @return string|null
     */
    protected static function kind_of_handle($handle, int $size, string $filename): ?string {
        $head = (string)stream_get_contents($handle, self::SNIFF_BYTES);
        $tail = '';
        if (self::detect_container($head) === self::CONTAINER_MP4 && $size > self::SNIFF_BYTES) {
            // The 'moov' box can sit before or after the media data.
            $tail = (string)stream_get_contents($handle, self::SNIFF_BYTES, $size - self::SNIFF_BYTES);
        }
        return self::kind_of_bytes($head, $tail, $filename);
    }

    /**
     * Lower-case extension of a file name.
     *
     * @param string $filename
     * @return string
     */
    protected static function extension(string $filename): string {
        return \core_text::strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }

    /**
     * Identify the media container from the first bytes of a file.
     *
     * @param string $head The first bytes of the file (12 are enough)
     * @return string|null One of the CONTAINER_* constants, or null for anything else
     */
    public static function detect_container(string $head): ?string {
        if (strlen($head) >= 4 && substr($head, 0, 4) === "\x1A\x45\xDF\xA3") {
            return self::CONTAINER_MATROSKA;
        }
        if (strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp') {
            return self::CONTAINER_MP4;
        }
        if (strlen($head) >= 4 && substr($head, 0, 4) === 'OggS') {
            return self::CONTAINER_OGG;
        }
        return null;
    }

    /**
     * Whether the sniffed parts of a media file show a video track. Only the container's
     * track headers are read, so the media payload cannot produce a false match: for
     * Matroska the Tracks element, for MP4 the handler ('hdlr') boxes, for Ogg the stream
     * header packets.
     *
     * @param string $head The first {@see SNIFF_BYTES} bytes of the file
     * @param string $tail The last {@see SNIFF_BYTES} bytes of an MP4 file larger than that, '' otherwise
     * @param string $container One of the CONTAINER_* constants
     * @return bool
     */
    public static function has_video_track(string $head, string $tail, string $container): bool {
        switch ($container) {
            case self::CONTAINER_MATROSKA:
                return self::matroska_has_video_track($head);

            case self::CONTAINER_MP4:
                $mdat = strpos($head, 'mdat');
                $headers = $mdat === false ? $head : substr($head, 0, $mdat);
                return (bool)preg_match('~hdlr.{8}vide~s', $headers . $tail);

            case self::CONTAINER_OGG:
                return strpos($head, "\x80theora") !== false || strpos($head, "OVP80") !== false;
        }
        return false;
    }

    /**
     * Whether the head of a Matroska/WebM file declares a video track.
     *
     * The EBML structure is walked, not searched: the element IDs are plain byte sequences
     * that also occur inside other elements (current Chromium writes a SeekHead whose
     * entries hold the Cluster ID before the Tracks element), and inside the media payload.
     * The walk skips the EBML header, enters the Segment, skips its children up to Tracks,
     * and reads each TrackEntry's TrackType (1 = video) and CodecID ("V_..." = video). A
     * Cluster before any Tracks, or a structure that cannot be read, counts as no video
     * track: recorders always write Tracks before the first Cluster.
     *
     * @param string $head The first {@see SNIFF_BYTES} bytes of the file
     * @return bool
     */
    protected static function matroska_has_video_track(string $head): bool {
        $length = strlen($head);
        $pos = 0;

        // Top level: the EBML header, then the Segment.
        $segment = null;
        while (($element = self::ebml_element($head, $pos, $length)) !== null) {
            [$id, $datastart, $dataend] = $element;
            if ($id === 0x18538067) {
                $segment = $element;
                break;
            }
            if ($dataend === null) {
                return false;
            }
            $pos = $dataend;
        }
        if ($segment === null) {
            return false;
        }
        $pos = $segment[1];
        $end = $segment[2] ?? $length;

        // Segment children: SeekHead, Info, Void, ... up to Tracks.
        while (($element = self::ebml_element($head, $pos, $end)) !== null) {
            [$id, $datastart, $dataend] = $element;
            if ($id === 0x1F43B675) {
                // A Cluster: media data has begun without any Tracks.
                return false;
            }
            if ($id === 0x1654AE6B) {
                return self::matroska_tracks_have_video($head, $datastart, $dataend ?? $end);
            }
            if ($dataend === null) {
                return false;
            }
            $pos = $dataend;
        }
        return false;
    }

    /**
     * Whether a Matroska Tracks element holds a video TrackEntry.
     *
     * @param string $data The bytes the element is in
     * @param int $pos Where the Tracks element's data starts
     * @param int $end Where it ends
     * @return bool
     */
    protected static function matroska_tracks_have_video(string $data, int $pos, int $end): bool {
        while (($entry = self::ebml_element($data, $pos, $end)) !== null) {
            [$id, $entrystart, $entryend] = $entry;
            $entryend = $entryend ?? $end;
            if ($id === 0xAE) {
                $child = $entrystart;
                while (($field = self::ebml_element($data, $child, $entryend)) !== null) {
                    [$fieldid, $fieldstart, $fieldend] = $field;
                    $fieldend = $fieldend ?? $entryend;
                    $value = substr($data, $fieldstart, $fieldend - $fieldstart);
                    if ($fieldid === 0x83 && $value !== '' && ltrim($value, "\x00") === "\x01") {
                        // TrackType 1: video.
                        return true;
                    }
                    if ($fieldid === 0x86 && strpos($value, 'V_') === 0) {
                        // A video CodecID such as V_VP8, V_VP9, V_AV1 or V_MPEG4/ISO/AVC.
                        return true;
                    }
                    $child = $fieldend;
                }
            }
            $pos = $entryend;
        }
        return false;
    }

    /**
     * Read the EBML element that starts at a position.
     *
     * @param string $data The bytes the element is in
     * @param int $pos Where the element starts
     * @param int $end Where the enclosing data ends; the element's data is clamped to it
     * @return array|null [int $id, int $datastart, int|null $dataend] with a null end for an
     *     unknown size, or null when no complete element header starts at $pos
     */
    protected static function ebml_element(string $data, int $pos, int $end): ?array {
        $id = self::ebml_vint($data, $pos, $end, true);
        if ($id === null || $id[1] > 4) {
            return null;
        }
        $size = self::ebml_vint($data, $pos + $id[1], $end, false);
        if ($size === null) {
            return null;
        }
        $datastart = $pos + $id[1] + $size[1];
        $dataend = $size[0] === null ? null : min($end, $datastart + $size[0]);
        return [$id[0], $datastart, $dataend];
    }

    /**
     * Read an EBML variable-length integer (an element ID or a data size).
     *
     * @param string $data The bytes to read from
     * @param int $pos Where the integer starts
     * @param int $end The first position that may not be read
     * @param bool $isid True for an element ID (the length marker is kept, as IDs are written
     *     with it), false for a data size (the marker is removed; all value bits set means unknown)
     * @return array|null [int|null $value, int $length] with a null value for an unknown size, or
     *     null when there is no valid integer at $pos
     */
    protected static function ebml_vint(string $data, int $pos, int $end, bool $isid): ?array {
        $end = min($end, strlen($data));
        if ($pos < 0 || $pos >= $end) {
            return null;
        }
        $first = ord($data[$pos]);
        if ($first === 0) {
            return null;
        }
        $length = 1;
        $marker = 0x80;
        while (!($first & $marker)) {
            $length++;
            $marker >>= 1;
        }
        if ($pos + $length > $end) {
            return null;
        }
        $value = $isid ? $first : ($first & ($marker - 1));
        $allones = ($first & ($marker - 1)) === $marker - 1;
        for ($i = 1; $i < $length; $i++) {
            $byte = ord($data[$pos + $i]);
            $value = ($value << 8) | $byte;
            $allones = $allones && $byte === 0xFF;
        }
        if (!$isid && $allones) {
            return [null, $length];
        }
        return [$value, $length];
    }
}
