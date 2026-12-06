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
     * @return string
     */
    public static function webm(bool $video, int $size = 0): string {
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
        return $size ? str_pad($content, $size, "\x55") : $content;
    }

    /**
     * An MP4 recording: ftyp, a moov box with one handler per track, and mdat.
     *
     * @param bool $video With a video track as well as the audio track
     * @return string
     */
    public static function mp4(bool $video): string {
        $box = fn(string $type, string $payload) => pack('N', 8 + strlen($payload)) . $type . $payload;
        $handler = fn(string $type) => $box('trak', $box('mdia', $box('hdlr', "\0\0\0\0" . "\0\0\0\0" . $type
            . str_repeat("\0", 12) . "\0")));
        $moov = $box('moov', $handler('soun') . ($video ? $handler('vide') : ''));
        return $box('ftyp', 'isom' . "\0\0\x02\0" . 'isomiso2mp41') . $moov . $box('mdat', str_repeat("\x55", 64));
    }

    /**
     * An Ogg recording: Opus audio, or Theora video with it.
     *
     * @param bool $video With a Theora stream as well as the Opus stream
     * @return string
     */
    public static function ogg(bool $video): string {
        $page = fn(string $packet) => "OggS\0\x02" . str_repeat("\0", 20) . "\x01" . chr(strlen($packet)) . $packet;
        $content = $page("OpusHead\x01\x01\x38\x01\x80\xBB\0\0\0\0\0");
        if ($video) {
            $content .= $page("\x80theora\x03\x02\x01" . str_repeat("\0", 30));
        }
        return $content . str_repeat("\x55", 64);
    }
}
