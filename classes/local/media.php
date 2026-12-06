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
     * The length of a recording in seconds, read from its container, or null where the file
     * does not show it. The recorder stops at the length limit, but a file can be uploaded
     * without it, so the server reads the length too. Only the first and last
     * {@see SNIFF_BYTES} bytes are read:
     *
     * - WebM: the Segment's Duration if it has one (browsers leave it out while recording),
     *   else the time of the last block in the last Cluster.
     * - MP4: the movie header's duration, else the fragment duration, else (as Chromium
     *   records, in fragments) where the last fragment's samples end.
     * - Ogg: the granule position of the audio stream's last page.
     *
     * @param string $path File on disk
     * @param string $filename Its name, for the extension
     * @return float|null
     */
    public static function duration_of_path(string $path, string $filename): ?float {
        $expected = self::EXTENSION_CONTAINERS[self::extension($filename)] ?? null;
        if ($expected === null) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return null;
        }
        try {
            $size = (int)@filesize($path);
            $head = (string)stream_get_contents($handle, self::SNIFF_BYTES);
            $tail = $size > self::SNIFF_BYTES
                ? (string)stream_get_contents($handle, self::SNIFF_BYTES, $size - self::SNIFF_BYTES)
                : $head;
        } finally {
            fclose($handle);
        }
        if (self::detect_container($head) !== $expected) {
            return null;
        }
        switch ($expected) {
            case self::CONTAINER_MATROSKA:
                $seconds = self::matroska_duration($head, $tail);
                break;
            case self::CONTAINER_MP4:
                $seconds = self::mp4_duration($head, $tail);
                break;
            default:
                $seconds = self::ogg_duration($head, $tail);
        }
        return $seconds !== null && is_finite($seconds) && $seconds >= 0 ? $seconds : null;
    }

    /**
     * Length of a Matroska/WebM file.
     *
     * @param string $head The first bytes of the file
     * @param string $tail The last bytes of the file (the whole file when it is small)
     * @return float|null Seconds
     */
    protected static function matroska_duration(string $head, string $tail): ?float {
        $length = strlen($head);
        $pos = 0;
        $segment = null;
        while (($element = self::ebml_element($head, $pos, $length)) !== null) {
            if ($element[0] === 0x18538067) {
                $segment = $element;
                break;
            }
            if ($element[2] === null) {
                return null;
            }
            $pos = $element[2];
        }
        if ($segment === null) {
            return null;
        }
        // Info: TimestampScale (nanoseconds per tick, 1 ms unless given) and Duration (ticks).
        $scale = 1000000;
        $duration = null;
        $pos = $segment[1];
        $end = $segment[2] ?? $length;
        while (($element = self::ebml_element($head, $pos, $end)) !== null) {
            [$id, $datastart, $dataend] = $element;
            if ($id === 0x1F43B675 || $dataend === null) {
                break;
            }
            if ($id === 0x1549A966) {
                $child = $datastart;
                while (($field = self::ebml_element($head, $child, $dataend)) !== null) {
                    [$fieldid, $fieldstart, $fieldend] = $field;
                    $fieldend = $fieldend ?? $dataend;
                    $value = substr($head, $fieldstart, $fieldend - $fieldstart);
                    if ($fieldid === 0x2AD7B1 && $value !== '' && strlen($value) <= 8) {
                        $scale = self::unsigned($value);
                    } else if ($fieldid === 0x4489 && (strlen($value) === 4 || strlen($value) === 8)) {
                        $duration = strlen($value) === 4 ? unpack('G', $value)[1] : unpack('E', $value)[1];
                    }
                    $child = $fieldend;
                }
                break;
            }
            $pos = $dataend;
        }
        if ($scale <= 0) {
            return null;
        }
        if ($duration !== null && $duration > 0) {
            return $duration * $scale / 1e9;
        }
        $ticks = self::matroska_last_block_time($tail);
        return $ticks === null ? null : $ticks * $scale / 1e9;
    }

    /**
     * Time, in ticks, of the last block in the last Cluster of a Matroska file. The Cluster
     * is found by its ID and accepted only if its first child is its Timestamp, as muxers
     * write it, so a match inside the media data is passed over.
     *
     * @param string $tail The last bytes of the file
     * @return int|null
     */
    protected static function matroska_last_block_time(string $tail): ?int {
        $end = strlen($tail);
        $search = $end;
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $pos = strrpos(substr($tail, 0, $search), "\x1F\x43\xB6\x75");
            if ($pos === false) {
                return null;
            }
            $search = $pos;
            $cluster = self::ebml_element($tail, $pos, $end);
            if ($cluster === null) {
                continue;
            }
            $clusterend = $cluster[2] ?? $end;
            $timestamp = self::ebml_element($tail, $cluster[1], $clusterend);
            $bytes = ($timestamp === null || $timestamp[2] === null) ? 0 : $timestamp[2] - $timestamp[1];
            if ($timestamp === null || $timestamp[0] !== 0xE7 || $bytes < 1 || $bytes > 8) {
                continue;
            }
            $time = self::unsigned(substr($tail, $timestamp[1], $timestamp[2] - $timestamp[1]));
            $latest = 0;
            $child = $timestamp[2];
            while (($element = self::ebml_element($tail, $child, $clusterend)) !== null && $element[2] !== null) {
                [$id, $datastart, $dataend] = $element;
                if ($id === 0xA0) {
                    // A BlockGroup: its Block holds the time.
                    $block = self::ebml_element($tail, $datastart, $dataend);
                    if ($block !== null && $block[0] === 0xA1) {
                        [, $datastart, $dataend] = $block;
                        $dataend = $dataend ?? $clusterend;
                        $id = 0xA3;
                    }
                }
                if ($id === 0xA3) {
                    // A block: the track number, then its time relative to the Cluster.
                    $track = self::ebml_vint($tail, $datastart, $dataend, false);
                    if ($track !== null && $datastart + $track[1] + 2 <= $dataend) {
                        $relative = unpack('n', substr($tail, $datastart + $track[1], 2))[1];
                        $relative = $relative >= 0x8000 ? $relative - 0x10000 : $relative;
                        $latest = max($latest, $relative);
                    }
                }
                $child = $element[2];
            }
            return $time + $latest;
        }
        return null;
    }

    /**
     * Length of an MP4 file.
     *
     * @param string $head The first bytes of the file
     * @param string $tail The last bytes of the file (the whole file when it is small)
     * @return float|null Seconds
     */
    protected static function mp4_duration(string $head, string $tail): ?float {
        $moov = self::mp4_child($head, 0, strlen($head), 'moov');
        $moovdata = $head;
        if ($moov === null) {
            // The movie box can come after the media data.
            $pos = strrpos($tail, 'moov');
            if ($pos === false || $pos < 4) {
                return null;
            }
            $moov = self::mp4_box($tail, $pos - 4, strlen($tail));
            if ($moov === null || $moov[0] !== 'moov') {
                return null;
            }
            $moovdata = $tail;
        }
        [, $moovstart, $moovend] = $moov;

        // The movie header: its time scale and, for a finished file, its duration.
        $mvhd = self::mp4_child($moovdata, $moovstart, $moovend, 'mvhd');
        if ($mvhd === null) {
            return null;
        }
        [$moviescale, $duration] = self::mp4_scale_and_duration($moovdata, $mvhd[1]);
        if ($moviescale <= 0) {
            return null;
        }
        if ($duration > 0) {
            return $duration / $moviescale;
        }
        // A fragmented file may give its whole length in the movie extends header.
        $mvex = self::mp4_child($moovdata, $moovstart, $moovend, 'mvex');
        $mehd = $mvex ? self::mp4_child($moovdata, $mvex[1], $mvex[2], 'mehd') : null;
        if ($mehd !== null) {
            $version = ord($moovdata[$mehd[1]] ?? "\0");
            $bytes = $version === 1 ? 8 : 4;
            if ($mehd[1] + 4 + $bytes <= $mehd[2]) {
                $fragmentduration = self::unsigned(substr($moovdata, $mehd[1] + 4, $bytes));
                if ($fragmentduration > 0) {
                    return $fragmentduration / $moviescale;
                }
            }
        }

        // Otherwise: where the last fragment of each track ends, in that track's time scale.
        $scales = [];
        $pos = $moovstart;
        while (($trak = self::mp4_box($moovdata, $pos, $moovend)) !== null) {
            if ($trak[0] === 'trak') {
                $tkhd = self::mp4_child($moovdata, $trak[1], $trak[2], 'tkhd');
                $mdia = self::mp4_child($moovdata, $trak[1], $trak[2], 'mdia');
                $mdhd = $mdia ? self::mp4_child($moovdata, $mdia[1], $mdia[2], 'mdhd') : null;
                if ($tkhd !== null && $mdhd !== null) {
                    $offset = ord($moovdata[$tkhd[1]] ?? "\0") === 1 ? 20 : 12;
                    if ($tkhd[1] + $offset + 4 <= $tkhd[2]) {
                        $trackid = self::unsigned(substr($moovdata, $tkhd[1] + $offset, 4));
                        $scales[$trackid] = self::mp4_scale_and_duration($moovdata, $mdhd[1])[0];
                    }
                }
            }
            $pos = $trak[2];
        }
        $latest = null;
        $search = 0;
        while (($pos = strpos($tail, 'moof', $search)) !== false) {
            $search = $pos + 4;
            $moof = $pos >= 4 ? self::mp4_box($tail, $pos - 4, strlen($tail)) : null;
            if ($moof === null || $moof[0] !== 'moof') {
                continue;
            }
            $child = $moof[1];
            while (($traf = self::mp4_box($tail, $child, $moof[2])) !== null) {
                if ($traf[0] === 'traf') {
                    $end = self::mp4_fragment_end($tail, $traf[1], $traf[2], $scales);
                    if ($end !== null) {
                        $latest = max($latest ?? 0.0, $end);
                    }
                }
                $child = $traf[2];
            }
            $search = $moof[2];
        }
        return $latest;
    }

    /**
     * Where one track fragment's samples end, in seconds.
     *
     * @param string $data
     * @param int $start Where the traf box's data starts
     * @param int $end Where it ends
     * @param array $scales Time scale by track ID
     * @return float|null
     */
    protected static function mp4_fragment_end(string $data, int $start, int $end, array $scales): ?float {
        $tfhd = self::mp4_child($data, $start, $end, 'tfhd');
        $tfdt = self::mp4_child($data, $start, $end, 'tfdt');
        if ($tfhd === null || $tfdt === null || $tfhd[1] + 8 > $tfhd[2]) {
            return null;
        }
        $trackid = self::unsigned(substr($data, $tfhd[1] + 4, 4));
        $scale = $scales[$trackid] ?? 0;
        if ($scale <= 0) {
            return null;
        }
        if ($tfdt[1] + 8 > $tfdt[2]) {
            return null;
        }
        $bytes = ord($data[$tfdt[1]]) === 1 ? 8 : 4;
        if ($tfdt[1] + 4 + $bytes > $tfdt[2]) {
            return null;
        }
        $decodetime = self::unsigned(substr($data, $tfdt[1] + 4, $bytes));

        // The track fragment header's default sample duration.
        $tfhdflags = self::unsigned(substr($data, $tfhd[1] + 1, 3));
        $offset = $tfhd[1] + 8 + ($tfhdflags & 0x01 ? 8 : 0) + ($tfhdflags & 0x02 ? 4 : 0);
        $default = ($tfhdflags & 0x08) && $offset + 4 <= $tfhd[2] ? self::unsigned(substr($data, $offset, 4)) : 0;

        // The samples: each one's duration if given, else the default.
        $length = 0;
        $trun = self::mp4_child($data, $start, $end, 'trun');
        if ($trun !== null && $trun[1] + 8 <= $trun[2]) {
            $flags = self::unsigned(substr($data, $trun[1] + 1, 3));
            $count = self::unsigned(substr($data, $trun[1] + 4, 4));
            $pos = $trun[1] + 8 + ($flags & 0x01 ? 4 : 0) + ($flags & 0x04 ? 4 : 0);
            if ($flags & 0x100) {
                $stride = 4 * (1 + ($flags & 0x200 ? 1 : 0) + ($flags & 0x400 ? 1 : 0) + ($flags & 0x800 ? 1 : 0));
                $count = min($count, intdiv(max(0, $trun[2] - $pos), $stride));
                for ($i = 0; $i < $count; $i++) {
                    $length += self::unsigned(substr($data, $pos + $i * $stride, 4));
                }
            } else {
                $length = $count * $default;
            }
        }
        return ($decodetime + $length) / $scale;
    }

    /**
     * The time scale and duration from an mvhd or mdhd box.
     *
     * @param string $data
     * @param int $start Where the box's data starts
     * @return int[] [time scale, duration], zeros where they cannot be read
     */
    protected static function mp4_scale_and_duration(string $data, int $start): array {
        $version = ord($data[$start] ?? "\0");
        [$scaleat, $bytes] = $version === 1 ? [20, 8] : [12, 4];
        if ($start + $scaleat + 4 + $bytes > strlen($data)) {
            return [0, 0];
        }
        $scale = self::unsigned(substr($data, $start + $scaleat, 4));
        $raw = substr($data, $start + $scaleat + 4, $bytes);
        // All ones means "unknown".
        $duration = $raw === str_repeat("\xFF", $bytes) ? 0 : self::unsigned($raw);
        return [$scale, $duration];
    }

    /**
     * Read the MP4 box that starts at a position.
     *
     * @param string $data
     * @param int $pos Where the box starts
     * @param int $end Where the enclosing data ends
     * @return array|null [string $type, int $datastart, int $dataend], or null if no box header
     *     fits; the end is clamped to $end
     */
    protected static function mp4_box(string $data, int $pos, int $end): ?array {
        $end = min($end, strlen($data));
        if ($pos < 0 || $pos + 8 > $end) {
            return null;
        }
        $size = self::unsigned(substr($data, $pos, 4));
        $type = substr($data, $pos + 4, 4);
        $header = 8;
        if ($size === 1) {
            if ($pos + 16 > $end) {
                return null;
            }
            $size = self::unsigned(substr($data, $pos + 8, 8));
            $header = 16;
        } else if ($size === 0) {
            $size = $end - $pos;
        }
        if ($size < $header) {
            return null;
        }
        return [$type, $pos + $header, min($end, $pos + $size)];
    }

    /**
     * Find a child box by type.
     *
     * @param string $data
     * @param int $start Where the parent's data starts
     * @param int $end Where it ends
     * @param string $type
     * @return array|null As mp4_box()
     */
    protected static function mp4_child(string $data, int $start, int $end, string $type): ?array {
        $pos = $start;
        while (($box = self::mp4_box($data, $pos, $end)) !== null) {
            if ($box[0] === $type) {
                return $box;
            }
            $pos = $box[2];
        }
        return null;
    }

    /**
     * Length of an Ogg file: the audio stream's last granule position, in samples at the
     * stream's rate (48 kHz for Opus, less its pre-skip; the header's rate for Vorbis).
     *
     * @param string $head The first bytes of the file
     * @param string $tail The last bytes of the file (the whole file when it is small)
     * @return float|null Seconds
     */
    protected static function ogg_duration(string $head, string $tail): ?float {
        if (($found = strpos($head, 'OpusHead')) !== false && $found + 12 <= strlen($head)) {
            $rate = 48000;
            $preskip = unpack('v', substr($head, $found + 10, 2))[1];
        } else if (($found = strpos($head, "\x01vorbis")) !== false && $found + 16 <= strlen($head)) {
            $rate = unpack('V', substr($head, $found + 12, 4))[1];
            $preskip = 0;
        } else {
            return null;
        }
        // The stream's serial number, from the page that starts it.
        $page = strrpos(substr($head, 0, $found), 'OggS');
        if ($page === false || $page + 18 > strlen($head) || $rate <= 0) {
            return null;
        }
        $serial = substr($head, $page + 14, 4);
        $search = strlen($tail);
        for ($attempt = 0; $attempt < 64; $attempt++) {
            $pos = strrpos(substr($tail, 0, $search), 'OggS');
            if ($pos === false) {
                return null;
            }
            $search = $pos;
            if ($pos + 27 > strlen($tail) || $tail[$pos + 4] !== "\0" || substr($tail, $pos + 14, 4) !== $serial) {
                continue;
            }
            $granule = unpack('P', substr($tail, $pos + 6, 8))[1];
            if ($granule < 0) {
                // Minus one: no packet ends on this page.
                continue;
            }
            if ($granule === 0) {
                // Only headers: no sound yet.
                return null;
            }
            return max(0, $granule - $preskip) / $rate;
        }
        return null;
    }

    /**
     * A big-endian unsigned integer of up to eight bytes.
     *
     * @param string $bytes
     * @return int
     */
    protected static function unsigned(string $bytes): int {
        $value = 0;
        foreach (str_split($bytes) as $byte) {
            $value = ($value << 8) | ord($byte);
        }
        return $value;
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
