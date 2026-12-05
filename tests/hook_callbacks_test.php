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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_messagingsupercharger\hook_callbacks::class)]
/**
 * Tests for the hook callbacks.
 *
 * @package    local_messagingsupercharger
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_messagingsupercharger\hook_callbacks
 */
final class hook_callbacks_test extends \advanced_testcase {
    /**
     * A configuration longer than core's limit for js_call_amd() arguments reaches the page whole,
     * without a developer debugging notice.
     */
    public function test_large_config_reaches_the_page_without_a_debugging_notice(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/');
        $PAGE->set_context(\context_system::instance());

        // More accepted file types make the configuration longer, as translated text does.
        set_config('attachmenttypes', 'web_image,document,archive,audio,video,.txt', 'local_messagingsupercharger');
        $config = hook_callbacks::js_config();
        $this->assertGreaterThan(1024, strlen(json_encode([$config])));

        $hook = new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core'));
        hook_callbacks::before_footer_html_generation($hook);

        $this->assertDebuggingNotCalled();
        $found = preg_match(
            '~<script id="local-messagingsupercharger-config" type="application/json">(.*?)</script>~s',
            $hook->get_output(),
            $matches
        );
        $this->assertSame(1, $found);
        $this->assertStringNotContainsString('<', $matches[1]);
        $this->assertEquals($config, json_decode($matches[1], true));
    }

    /**
     * Pages that never show messaging get neither the configuration nor the script.
     */
    public function test_nothing_is_added_for_a_guest(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setGuestUser();
        $PAGE->set_url('/');
        $PAGE->set_context(\context_system::instance());

        $hook = new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core'));
        hook_callbacks::before_footer_html_generation($hook);

        $this->assertSame('', $hook->get_output());
    }
}
