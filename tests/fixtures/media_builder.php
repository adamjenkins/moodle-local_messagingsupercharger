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

namespace local_messagingsupercharger;

/**
 * Builds recordings for the tests, laid out as browsers write them. No media tool is
 * available to make real recordings, so the container structure is assembled here: only
 * the parts that tell audio from video are real, the media payload is filler. The WebM
 * layout follows current Chromium, whose SeekHead lists the Cluster position before the
 * Tracks element (local_textless_forum's webm_builder, which this is adapted from).
 *
 * @package    local_messagingsupercharger
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class media_builder {
    /**
     * An EBML element with a known size.
     *
     * @param string $id The element ID bytes
     * @param string $payload The element data
     * @return string
     */
    protected static function element(string $id, string $payload): string {
        // An 8-byte size, as Chromium's muxer writes for the master elements.
        return $id . "\x01" . substr(pack('J', strlen($payload)), 1) . $payload;
    }

    /**
     * A WebM TrackEntry.
     *
     * @param int $number The track number
     * @param int $type The TrackType: 1 video, 2 audio
     * @param string $codecid The CodecID, e.g. V_VP8 or A_OPUS
     * @return string
     */
    protected static function track(int $number, int $type, string $codecid): string {
        return self::element("\xAE", "\xD7\x81" . chr($number) . "\x83\x81" . chr($type)
            . "\x86" . chr(0x80 | strlen($codecid)) . $codecid);
    }

    /**
     * A WebM recording.
     *
     * @param bool $video With a video track as well as the audio track
     * @param int $size Pad the recording to this many bytes, 0 for no padding
     * @param float|null $seconds Its length: a last Cluster starting at this time is added at
     *        the end, as the recorder writes one every few seconds; null for none
     * @return string
     */
    public static function webm(bool $video, int $size = 0, ?float $seconds = null): string {
        $tracks = [self::track(1, 2, 'A_OPUS')];
        if ($video) {
            $tracks[] = self::track(2, 1, 'V_VP8');
        }
        $ebml = self::element("\x1A\x45\xDF\xA3", "\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08"
            . "\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02");
        $seek = fn(string $id) => self::element("\x4D\xBB", "\x53\xAB\x84" . $id . "\x53\xAC\x81\x00");
        $seekhead = self::element("\x11\x4D\x9B\x74", $seek("\x15\x49\xA9\x66") . $seek("\x16\x54\xAE\x6B")
            . $seek("\x1F\x43\xB6\x75"));
        $info = self::element("\x15\x49\xA9\x66", "\x2A\xD7\xB1\x83\x0F\x42\x40\x4D\x80\x86Chrome\x57\x41\x86Chrome");
        $trackselement = self::element("\x16\x54\xAE\x6B", implode('', $tracks));
        $unknown = "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF";
        $cluster = "\x1F\x43\xB6\x75" . $unknown . "\xE7\x81\x00\xA3\x84\x81\x00\x00\x80";
        $content = $ebml . "\x18\x53\x80\x67" . $unknown . $seekhead . $info . $trackselement . $cluster;
        if ($seconds === null) {
            return $size ? str_pad($content, $size, "\x55") : $content;
        }
        // The last Cluster: its Timestamp in milliseconds (the TimestampScale above is 1 ms),
        // and one SimpleBlock 20 ms into it.
        $timestamp = ltrim(pack('J', (int)round($seconds * 1000)), "\0");
        $timestamp = $timestamp === '' ? "\0" : $timestamp;
        $last = "\x1F\x43\xB6\x75" . $unknown . "\xE7" . chr(0x80 | strlen($timestamp)) . $timestamp
            . "\xA3\x84\x81\x00\x14\x80";
        return str_pad($content, max(strlen($content), $size - strlen($last)), "\x55") . $last;
    }

    /**
     * An MP4 recording: ftyp, a moov box with one track per kind, and mdat. Plain, with its
     * length in the movie header, or fragmented as Chromium's recorder writes it: no length
     * in the movie header, then fragments whose decode times say how far the media has got.
     *
     * @param bool $video With a video track as well as the audio track
     * @param float|null $seconds Its length, null for none given
     * @param bool $fragmented Fragmented, as Chromium records
     * @return string
     */
    public static function mp4(bool $video, ?float $seconds = null, bool $fragmented = false): string {
        $box = fn(string $type, string $payload) => pack('N', 8 + strlen($payload)) . $type . $payload;
        $full = fn(string $type, int $version, string $payload) => $box($type, chr($version) . "\0\0\0" . $payload);
        // Tracks: [track id, handler, timescale].
        $tracks = [[1, 'soun', 48000]];
        if ($video) {
            $tracks[] = [2, 'vide', 90000];
        }
        $movielength = ($seconds === null || $fragmented) ? 0 : (int)round($seconds * 1000);
        $mvhd = $full('mvhd', 0, pack('NNNN', 0, 0, 1000, $movielength) . str_repeat("\0", 80));
        $traks = '';
        foreach ($tracks as [$id, $handler, $timescale]) {
            $tkhd = $full('tkhd', 0, pack('NNNNN', 0, 0, $id, 0, 0) . str_repeat("\0", 60));
            $mdhd = $full('mdhd', 0, pack('NNNN', 0, 0, $timescale, 0) . "\0\0\0\0");
            $hdlr = $box('hdlr', "\0\0\0\0" . "\0\0\0\0" . $handler . str_repeat("\0", 12) . "\0");
            $traks .= $box('trak', $tkhd . $box('mdia', $mdhd . $hdlr));
        }
        $content = $box('ftyp', 'isom' . "\0\0\x02\0" . 'isomiso2mp41') . $box('moov', $mvhd . $traks);
        if (!$fragmented) {
            return $content . $box('mdat', str_repeat("\x55", 64));
        }
        // Two fragments per track: one at the start and one ending at the given length (each
        // fragment's decode time is where it starts; its samples last 20 ms).
        $ends = [0.0, max(0.0, ($seconds ?? 0.02) - 0.02)];
        foreach ($ends as $sequence => $start) {
            $trafs = '';
            foreach ($tracks as [$id, , $timescale]) {
                $tfhd = $full('tfhd', 0, pack('N', $id));
                $tfdt = $full('tfdt', 1, pack('J', (int)round($start * $timescale)));
                $trun = $full('trun', 1, pack('N', 0));
                $trafs .= $box('traf', $tfhd . $tfdt . $trun);
            }
            $content .= $box('moof', $full('mfhd', 0, pack('N', $sequence + 1)) . $trafs)
                . $box('mdat', str_repeat("\x55", 64));
        }
        return $content;
    }

    /**
     * An Ogg recording: Opus audio, or Theora video with it.
     *
     * @param bool $video With a Theora stream as well as the Opus stream
     * @param float|null $seconds Its length: a last audio page whose granule position marks
     *        this time is added at the end; null for none
     * @return string
     */
    public static function ogg(bool $video, ?float $seconds = null): string {
        $page = fn(string $packet) => "OggS\0\x02" . str_repeat("\0", 20) . "\x01" . chr(strlen($packet)) . $packet;
        $content = $page("OpusHead\x01\x01\x38\x01\x80\xBB\0\0\0\0\0");
        if ($video) {
            $content .= $page("\x80theora\x03\x02\x01" . str_repeat("\0", 30));
        }
        $content .= str_repeat("\x55", 64);
        if ($seconds !== null) {
            // Opus granule positions count 48 kHz samples, including the 312-sample pre-skip
            // that the OpusHead above declares.
            $granule = (int)round($seconds * 48000) + 312;
            $content .= "OggS\0\x04" . pack('P', $granule) . str_repeat("\0", 12) . "\x01\x01\x55";
        }
        return $content;
    }
}
