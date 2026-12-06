# Changes

## v0.2.0

- New: voice notes and videos. Microphone and camera buttons next to the paper clip record a clip in the browser, with a timer, Stop and Cancel, an automatic stop at the maximum length, and the clip to listen to or watch before sending. It is sent like an attachment and played in the conversation. Thanks to luvared for the proposal and the use case (#7).
- New setting "Show download links in messages" (off by default): whether a download link shows under each audio and video player. Emails of the message always keep the link.
- New capability `local/messagingsupercharger:sendrecordings`, so a site can allow recordings without allowing other files, or the other way round.
- New settings: allow video as well as audio, maximum recording length (default 3 minutes) and maximum recording size (default 20 MB). Recordings are accepted even when audio and video are not among the allowed attachment types.
- Ogg, MP4 and WebM audio and video attachments are now played in the conversation (with a download link if the setting above is on) instead of only being offered as downloads; other audio and video formats stay downloads. A WebM or MP4 file is shown as video only if it really has a video track.
- Ogg, MP4 and WebM attachments must really be the container their extension names.
- The maximum recording length is checked by the server as well as the recorder: the length is read from the file.
- A scheduled message's files are checked again when it is sent, against what its author may send at that time.
- Fixed: on a site whose upload limit is below 5 MB (or 20 MB for recordings), the maximum attachment and recording size settings could never be saved, so they showed as new settings after every upgrade. The default is now the largest size the site allows.
- Fixed: a link preview's image could still be fetched with link previews switched off, and every request for one searched the text of the user's messages. Access is now checked in an indexed table of which links each message holds.
