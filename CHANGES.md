# Changes

## v0.2.0

- New: voice notes and videos. Microphone and camera buttons next to the paper clip record a clip in the browser, with a timer, Stop and Cancel, an automatic stop at the maximum length, and the clip to listen to or watch before sending. It is sent like an attachment and played in the conversation. Thanks to luvared for the proposal and the use case (#7).
- New capability `local/messagingsupercharger:sendrecordings`, so a site can allow recordings without allowing other files, or the other way round.
- New settings: allow video as well as audio, maximum recording length (default 3 minutes) and maximum recording size (default 20 MB). Recordings are accepted even when audio and video are not among the allowed attachment types.
- Audio and video attachments (Ogg, MP4, WebM and other web audio and video) are now played in the conversation, with a download link, instead of only being offered as downloads. A WebM or MP4 file is shown as video only if it really has a video track.
- Ogg, MP4 and WebM attachments must really be the container their extension names.
