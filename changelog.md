# Changelog

All notable changes to this plugin are documented here, newest first, in the
[Keep a Changelog](https://keepachangelog.com/) format.

## [0.2.1] - 2026-12-06

### Fixed

- Moodle 4.5: when the messages page opened directly on a conversation
  (`/message/index.php?convid=`, `?id=` or `?user2=`: the plugin's mention notifications,
  the rich-text editor's return, held emails, and push notifications), the send area had
  only core's emoji and send buttons. On 4.5 the plugin learns the conversation from core's
  route changes, and the page routes before the plugin has started. The controller now
  reads the conversation from the page's address when it starts on the messages page with
  a conversation showing: a user (`user2`, which defaults to `id`) first, then `convid`, as
  `message/index.php` does. Moodle 5.1 and later were not affected. Behat scenario
  "The messages page opened on a conversation from its address shows the send area
  buttons" covers the three addresses. Thanks to luvared for the report, the diagnosis and
  the suggested fix (#8).

## [0.2.0] - 2026-12-06

### Added

- Voice notes and videos recorded in the send area: microphone and camera buttons next to
  the paper clip, a timer, Stop and Cancel while recording, an automatic stop at the
  maximum length, and a preview to listen to or watch before sending. Recording uses the
  browser's own `MediaRecorder` (MP4, Ogg or WebM, whichever the browser records), and the
  clip is uploaded and sent like an attachment, with the same checks: number of files,
  quota, content check and antivirus (#7, proposed by luvared, with the use case of a
  language teacher sending pronunciation notes; thanks).
- Capability `local/messagingsupercharger:sendrecordings` (default: authenticated user).
- Setting "Show download links in messages" (off by default): whether the page shows the
  download link under each audio and video player. The link stays in the message, so
  emails of it keep the link, since email cannot play the file.
- Settings "Allow video", "Maximum recording length" (3 minutes) and "Maximum recording
  size" (20 MB). Recordings are accepted even when audio and video are not among the
  allowed attachment types; only the recorder's formats are, and only when the content is
  that container.
- Ogg, MP4 and WebM attachments get a player in the conversation (`<audio>`/`<video>` with
  the class `nomediaplugin`, so core's media filter leaves them alone), and a download
  link under it that the page shows only if the setting above is on. Whether a WebM or MP4 file is audio or video is read from its track
  headers (`classes/local/media.php`, adapted from local_textless_forum), so a voice note
  recorded as WebM in Chrome plays as audio.

- The server checks the maximum recording length too, reading the length from the file
  (WebM: the last Cluster; MP4: the movie header or the last fragment; Ogg: the last
  granule position). A file that does not show its length is held to the size limit.

### Changed

- Ogg, MP4 and WebM files are served inline, with their media type, so the players can
  stream them (their content is checked when they are uploaded and sent). Everything else
  except images, other audio and video formats included, is still always a download.
- Ogg, MP4 and WebM attachments must really be the container their extension names.
- A scheduled message's files are checked again, one by one, when it is sent, against
  what its author may send then; if one may no longer go, the message is not sent and
  says why.

### Fixed

- On a site whose upload limit is below 5 MB (attachments) or 20 MB (recordings), the size
  settings' defaults were not among their choices, so they could never be saved and showed
  as new settings after every upgrade. The default is now the largest size the site
  allows, up to those sizes.
- Link preview images could still be fetched with link previews switched off, and each
  request for one searched the text of the requester's messages with an unindexed `LIKE`.
  Access now needs link previews on and is checked in a new table recording which links
  each message holds (`local_messagingsupercharger_plink`), filled when messages are sent,
  edited and shown.

## [0.1.6] - 2026-12-05

### Fixed

- With developer debugging on, pages failed with "Too much data passed as arguments to
  js_call_amd" when the configuration sent to the browser passed 1,024 characters, which
  translated text (Arabic and other non-Latin languages) or a longer list of accepted file
  types caused. The configuration is now put in the page as a JSON script element and read
  by `main.js` (#6, reported by drachels).

## [0.1.5] - 2026-11-09

### Fixed

- The message drawer width chosen with the resize handle was forgotten whenever the site's
  caches were purged: Moodle's storage wrapper empties browser storage when the JavaScript
  revision changes. The width is now saved as a user preference
  (`local_messagingsupercharger_drawerwidth`), covered by the privacy provider.

## [0.1.4] - 2026-10-24

### Changed

- Maturity raised from Beta to Stable.
- Colours come from the Moodle Design System tokens, falling back to the Bootstrap variables,
  so the styles follow Moodle 5.3's dark colour mode; earlier branches look unchanged.
- The JavaScript reads the site address and session key through `core/config` instead of the
  legacy `M.cfg` global.
- The link preview settings description says previews never use the site's proxy server.

### Added

- A plugin icon (`pix/icon.svg`) for the plugins administration page.

### Fixed

- Reactions and pins now apply the same rules as sending a message (blocking, "contacts only"
  privacy, disabled conversations, messaging switched off). Before, a member could react to or
  pin messages in a conversation where they were not allowed to send.

## [0.1.3] - 2026-10-04

### Changed

- Release archives leave out development files (`.github`, `.camp`, `tests` and similar) through `.gitattributes` export-ignore rules, which the camp release workflow requires. No change to the plugin itself; this release carries 0.1.2 to the camp registry.

## [0.1.2] - 2026-10-04

### Added

- The full GPL-3.0 licence text as `LICENSE` in the repository root. The plugin's licence is
  unchanged (GPL-3.0-or-later); the file was simply missing.

### Changed

- Maturity raised from Alpha to Beta.
- Continuous integration tests against the released Moodle 5.3 (MOODLE_503_STABLE) instead of
  Moodle's development branch.
- composer.json: the moodle/moodle requirement uses caret constraints (`^4.5 || ^5.0`), so
  later Moodle 5.x releases are no longer excluded.

## [0.1.1] - 2026-10-04

### Added

- Attachments by button, drag and drop or paste, with progress and clear limit errors;
  images shown as wide as the panel allows, with a full-size viewer.
- Rich text editor in a dialogue, with attachments and embedded images.
- @-mentions in group conversations with their own notification type.
- Reactions; edit and delete-for-everyone of your own messages with an "edited" marker and
  earlier versions; pinned messages.
- Message email for one-to-one conversations held for a short delay and sent once, with
  the text as it stands.
- Scheduled send, checked again at the time of sending.
- Message search across all conversations; "seen by" in group conversations.
- Link previews (off by default, protected against server-side request forgery).
- Moodle 4.5, 5.1, 5.2 and 5.3; installable with Composer (`composer.json`).
- Attachment safety: server-side content checks (programs and disguised files refused),
  scanning by the site's antivirus through Moodle's antivirus manager, Moodle's draft upload
  rate limit, a per-user storage quota and optional attachment retention.
- Resizable message drawer.
- Privacy API provider for all plugin data.
