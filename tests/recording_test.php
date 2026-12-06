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

use local_messagingsupercharger\local\attachments;
use local_messagingsupercharger\local\cleanup;
use local_messagingsupercharger\local\extras;
use local_messagingsupercharger\local\media;
use local_messagingsupercharger\local\sender;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_messagingsupercharger\local\media::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_messagingsupercharger\local\attachments::class)]
/**
 * Tests for audio and video recordings: telling audio from video, the upload and send
 * rules, the capability, the players in messages and inline serving (GitHub #7).
 *
 * @package    local_messagingsupercharger
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_messagingsupercharger\local\media
 * @covers \local_messagingsupercharger\local\attachments
 */
final class recording_test extends \advanced_testcase {
    /** @var \local_messagingsupercharger_generator */
    protected $generator;
    /** @var \stdClass */
    protected $alice;
    /** @var \stdClass */
    protected $bob;
    /** @var \stdClass */
    protected $conversation;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/message/lib.php');
        require_once(__DIR__ . '/fixtures/media_builder.php');
        $this->resetAfterTest();
        set_config('emaildelay', 0, 'local_messagingsupercharger');
        $this->redirectMessages();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_messagingsupercharger');
        $this->alice = $this->getDataGenerator()->create_user(['firstname' => 'Alice', 'lastname' => 'A']);
        $this->bob = $this->getDataGenerator()->create_user(['firstname' => 'Bob', 'lastname' => 'B']);
        $this->conversation = $this->generator->create_individual_conversation($this->alice, $this->bob);
        $this->setUser($this->alice);
    }

    /**
     * Prohibit plugin capabilities for Alice.
     *
     * @param string[] $capabilities Short names, e.g. 'sendattachments'
     */
    protected function prohibit(array $capabilities): void {
        $roleid = $this->getDataGenerator()->create_role();
        $syscontext = \context_system::instance();
        foreach ($capabilities as $capability) {
            assign_capability('local/messagingsupercharger:' . $capability, CAP_PROHIBIT, $roleid, $syscontext->id, true);
        }
        role_assign($roleid, $this->alice->id, $syscontext->id);
        accesslib_clear_all_caches_for_unit_testing();
        foreach ($capabilities as $capability) {
            $this->assertFalse(has_capability('local/messagingsupercharger:' . $capability, $syscontext, $this->alice));
        }
    }

    /**
     * Write contents to a temporary file.
     *
     * @param string $content
     * @return string Path
     */
    protected function temp_file(string $content): string {
        $path = make_request_directory() . '/upload';
        file_put_contents($path, $content);
        return $path;
    }

    /**
     * The error code an upload check throws for Alice, or null if the file is accepted.
     *
     * @param string $filename
     * @param string $content
     * @return string|null
     */
    protected function upload_error(string $filename, string $content): ?string {
        $rules = attachments::rules($this->conversation, (int)$this->alice->id);
        try {
            attachments::check_upload(
                $this->temp_file($content),
                $filename,
                (int)$this->alice->id,
                file_get_unused_draft_itemid(),
                $rules
            );
            return null;
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * Send one file from Alice to Bob.
     *
     * @param string $filename
     * @param string $content
     * @return \stdClass The core messages record
     */
    protected function send_file(string $filename, string $content): \stdClass {
        $draftitemid = file_get_unused_draft_itemid();
        $this->generator->create_draft_file($this->alice, $draftitemid, $filename, $content);
        return sender::send((int)$this->alice->id, (int)$this->conversation->id, '', FORMAT_PLAIN, $draftitemid);
    }

    public function test_audio_and_video_are_told_apart_by_content(): void {
        $cases = [
            ['voice.webm', media_builder::webm(false), media::AUDIO],
            ['clip.webm', media_builder::webm(true), media::VIDEO],
            ['voice.ogg', media_builder::ogg(false), media::AUDIO],
            ['clip.ogg', media_builder::ogg(true), media::VIDEO],
            ['voice.m4a', media_builder::mp4(false), media::AUDIO],
            ['voice.mp4', media_builder::mp4(false), media::AUDIO],
            ['clip.mp4', media_builder::mp4(true), media::VIDEO],
            // The content must be the container the extension names.
            ['voice.ogg', media_builder::webm(false), null],
            ['voice.webm', media_builder::mp4(false), null],
            ['voice.webm', 'Just some text', null],
            ['notes.txt', media_builder::webm(false), null],
        ];
        foreach ($cases as [$filename, $content, $expected]) {
            $this->assertSame($expected, media::kind_of_bytes($content, '', $filename), $filename);
            $this->assertSame($expected, media::kind_of_path($this->temp_file($content), $filename), $filename);
        }
    }

    public function test_recordings_are_accepted_when_audio_is_not_an_allowed_type(): void {
        set_config('attachmenttypes', '.txt', 'local_messagingsupercharger');
        $this->assertNull($this->upload_error('voice-note.webm', media_builder::webm(false)));
        $this->assertNull($this->upload_error('voice-note.ogg', media_builder::ogg(false)));
        $this->assertNull($this->upload_error('voice-note.m4a', media_builder::mp4(false)));
        $this->assertNull($this->upload_error('video.mp4', media_builder::mp4(true)));
        // With recording off they are ordinary attachments, and audio is not allowed.
        set_config('enablerecording', 0, 'local_messagingsupercharger');
        $this->assertSame('attachmenttypenotallowed', $this->upload_error('voice-note.webm', media_builder::webm(false)));
    }

    public function test_a_disguised_recording_is_refused(): void {
        $this->prohibit(['sendattachments']);
        $this->assertSame('attachmentcontentmismatch', $this->upload_error('voice-note.ogg', 'Just some text'));
        $this->assertSame('attachmentcontentmismatch', $this->upload_error('voice-note.webm', media_builder::ogg(false)));
    }

    public function test_media_attachments_must_be_what_they_claim(): void {
        // Even as ordinary attachments, audio and video must be real: they are played in the page.
        set_config('enablerecording', 0, 'local_messagingsupercharger');
        set_config('attachmenttypes', 'web_audio,web_video', 'local_messagingsupercharger');
        $this->assertSame('attachmentcontentmismatch', $this->upload_error('song.ogg', '<html><script>x</script></html>'));
        $this->assertNull($this->upload_error('song.ogg', media_builder::ogg(false)));
    }

    public function test_video_is_refused_when_only_audio_is_allowed(): void {
        $this->prohibit(['sendattachments']);
        set_config('recordingvideo', 0, 'local_messagingsupercharger');
        $this->assertSame('recordingvideonotallowed', $this->upload_error('video.webm', media_builder::webm(true)));
        $this->assertSame('recordingvideonotallowed', $this->upload_error('video.mp4', media_builder::mp4(true)));
        $this->assertNull($this->upload_error('voice-note.webm', media_builder::webm(false)));
        set_config('recordingvideo', 1, 'local_messagingsupercharger');
        $this->assertNull($this->upload_error('video.webm', media_builder::webm(true)));
    }

    public function test_recordings_have_their_own_size_limit(): void {
        $this->prohibit(['sendattachments']);
        set_config('maxattachmentsize', 1000, 'local_messagingsupercharger');
        set_config('maxrecordingsize', 4000, 'local_messagingsupercharger');
        // Larger than an attachment may be, within the recording limit.
        $this->assertNull($this->upload_error('voice-note.webm', media_builder::webm(false, 3000)));
        $this->assertSame('attachmenttoolarge', $this->upload_error('voice-note.webm', media_builder::webm(false, 5000)));
    }

    public function test_recordings_only_user_can_send_a_voice_note_but_no_other_file(): void {
        $this->prohibit(['sendattachments']);
        $message = $this->send_file('voice-note.webm', media_builder::webm(false));
        $this->assertStringContainsString('<audio', $message->smallmessage);

        $draftitemid = file_get_unused_draft_itemid();
        $this->generator->create_draft_file($this->alice, $draftitemid, 'notes.txt', 'Some notes');
        $this->expectException(\required_capability_exception::class);
        sender::send((int)$this->alice->id, (int)$this->conversation->id, 'Notes', FORMAT_PLAIN, $draftitemid);
    }

    public function test_recordings_need_their_capability(): void {
        $this->prohibit(['sendrecordings']);
        // Audio is not an allowed attachment type by default, so the file cannot go as one either.
        $this->assertSame('attachmenttypenotallowed', $this->upload_error('voice-note.webm', media_builder::webm(false)));
        $extras = extras::for_conversation((int)$this->conversation->id, [], 0, (int)$this->alice->id);
        $this->assertFalse($extras['permissions']['cansendrecordings']);
        $this->assertFalse($extras['permissions']['canrecordvideo']);
        $this->assertTrue($extras['permissions']['cansendattachments']);
    }

    public function test_permissions_follow_the_settings(): void {
        $extras = extras::for_conversation((int)$this->conversation->id, [], 0, (int)$this->alice->id);
        $this->assertTrue($extras['permissions']['cansendrecordings']);
        $this->assertTrue($extras['permissions']['canrecordvideo']);
        set_config('recordingvideo', 0, 'local_messagingsupercharger');
        $extras = extras::for_conversation((int)$this->conversation->id, [], 0, (int)$this->alice->id);
        $this->assertTrue($extras['permissions']['cansendrecordings']);
        $this->assertFalse($extras['permissions']['canrecordvideo']);
        set_config('enablerecording', 0, 'local_messagingsupercharger');
        $extras = extras::for_conversation((int)$this->conversation->id, [], 0, (int)$this->alice->id);
        $this->assertFalse($extras['permissions']['cansendrecordings']);
    }

    public function test_messages_show_an_audio_or_video_player(): void {
        $audio = sender::format_for_display($this->send_file('voice-note.webm', media_builder::webm(false)));
        $this->assertMatchesRegularExpression('~<audio[^>]*class="nomediaplugin msgsc-player"~', $audio);
        $this->assertStringNotContainsString('<video', $audio);
        // A download link for places that cannot play it, kept from core's media filter too.
        $this->assertMatchesRegularExpression('~<a[^>]*forcedownload=1[^>]*>voice-note\.webm~', $audio);
        $this->assertStringContainsString('nomediaplugin', $audio);

        $video = sender::format_for_display($this->send_file('video.webm', media_builder::webm(true)));
        $this->assertMatchesRegularExpression('~<video[^>]*class="nomediaplugin msgsc-player"~', $video);
        $this->assertStringNotContainsString('<audio', $video);

        // Other files are unchanged: a download link.
        $notes = sender::format_for_display($this->send_file('notes.txt', 'Some notes'));
        $this->assertStringNotContainsString('<audio', $notes);
        $this->assertStringContainsString('msgsc-attachment-file', $notes);
    }

    /**
     * Recordings in each format, by length in seconds.
     *
     * @return array name => [file name, function making the recording from its length]
     */
    protected function timed_recordings(): array {
        return [
            'webm' => ['voice-note.webm', fn(float $seconds) => media_builder::webm(false, 0, $seconds)],
            'webm larger than the part read' => ['voice-note.webm',
                fn(float $seconds) => media_builder::webm(false, 3 * media::SNIFF_BYTES, $seconds)],
            'video webm' => ['video.webm', fn(float $seconds) => media_builder::webm(true, 0, $seconds)],
            'mp4' => ['voice-note.m4a', fn(float $seconds) => media_builder::mp4(false, $seconds)],
            'fragmented mp4' => ['video.mp4', fn(float $seconds) => media_builder::mp4(true, $seconds, true)],
            'ogg' => ['voice-note.ogg', fn(float $seconds) => media_builder::ogg(false, $seconds)],
        ];
    }

    public function test_recordings_longer_than_the_limit_are_refused(): void {
        // The recorder stops at the limit, but a file can be sent without it: the server reads
        // the length from the file too.
        set_config('maxrecordingduration', MINSECS, 'local_messagingsupercharger');
        // Room for the larger files: the size limit is not what is tested here.
        set_config('maxrecordingsize', 20 * 1024 * 1024, 'local_messagingsupercharger');
        foreach ($this->timed_recordings() as $case => [$filename, $make]) {
            $this->assertNull($this->upload_error($filename, $make(50)), $case);
            $this->assertSame('recordingtoolong', $this->upload_error($filename, $make(120)), $case);
        }
        // At send time as well, for a file that reached the draft area some other way.
        $draftitemid = file_get_unused_draft_itemid();
        $this->generator->create_draft_file($this->alice, $draftitemid, 'voice-note.ogg', media_builder::ogg(false, 600));
        try {
            sender::send((int)$this->alice->id, (int)$this->conversation->id, '', FORMAT_PLAIN, $draftitemid);
            $this->fail('A recording over the limit was sent');
        } catch (\moodle_exception $e) {
            $this->assertSame('recordingtoolong', $e->errorcode);
        }
    }

    public function test_recording_length_is_read_from_the_file(): void {
        foreach ($this->timed_recordings() as $case => [$filename, $make]) {
            $path = $this->temp_file($make(75.5));
            $this->assertEqualsWithDelta(75.5, media::duration_of_path($path, $filename), 0.05, $case);
        }
        // A WebM whose only Cluster starts at 0 is that short.
        $short = $this->temp_file(media_builder::webm(false));
        $this->assertEqualsWithDelta(0.0, media::duration_of_path($short, 'a.webm'), 0.001);
        // No length in the file: unknown, and only the size limit applies.
        $unknown = [
            'a.m4a' => media_builder::mp4(false),
            'a.ogg' => media_builder::ogg(false),
            'a.txt' => 'Not a recording',
            'a.webm' => 'Not a recording',
        ];
        foreach ($unknown as $filename => $content) {
            $this->assertNull(media::duration_of_path($this->temp_file($content), $filename), $filename);
        }
    }

    public function test_download_links_are_shown_only_when_the_site_wants_them(): void {
        // Off by default: the page is told to hide the link under each player.
        $this->assertFalse(hook_callbacks::js_config()['showdownloadlinks']);
        set_config('showdownloadlinks', 1, 'local_messagingsupercharger');
        $this->assertTrue(hook_callbacks::js_config()['showdownloadlinks']);
        set_config('showdownloadlinks', 0, 'local_messagingsupercharger');
        $this->assertFalse(hook_callbacks::js_config()['showdownloadlinks']);
        // The message keeps the link either way, for email and apps that cannot play the file.
        $message = $this->send_file('voice-note.webm', media_builder::webm(false));
        $this->assertMatchesRegularExpression(
            '~<span class="msgsc-attachment msgsc-attachment-audio"><audio [^>]+></audio> '
                . '<a [^>]*class="msgsc-attachment-file nomediaplugin"[^>]*>voice-note\.webm~',
            $message->smallmessage
        );
    }

    public function test_players_are_removed_with_the_attachment_list(): void {
        $message = $this->send_file('video.webm', media_builder::webm(true));
        $stripped = cleanup::strip_attachments($message->smallmessage);
        $this->assertStringNotContainsString('<video', $stripped);
        $this->assertStringNotContainsString('msgsc-attachment', $stripped);
        $this->assertStringNotContainsString('video.webm', $stripped);
    }

    public function test_audio_and_video_are_served_inline(): void {
        $fs = get_file_storage();
        $record = ['contextid' => \context_system::instance()->id, 'component' => 'local_messagingsupercharger',
            'filearea' => attachments::AREA_ATTACHMENT, 'itemid' => 1, 'filepath' => '/'];
        // Only the recorder's formats, whose content is checked, play in the page; other
        // audio and video files are downloads, like any other attachment.
        $expected = ['a.webm' => true, 'a.ogg' => true, 'a.oga' => true, 'a.m4a' => true, 'a.mp4' => true,
            'a.mp3' => false, 'a.wav' => false, 'a.mov' => false, 'a.avi' => false, 'a.png' => true,
            'a.html' => false, 'a.txt' => false, 'a.pdf' => false, 'a.svg' => true];
        foreach ($expected as $filename => $inline) {
            $file = $fs->create_file_from_string($record + ['filename' => $filename], 'x');
            $this->assertSame($inline, attachments::served_inline($file), $filename);
        }
    }
}
