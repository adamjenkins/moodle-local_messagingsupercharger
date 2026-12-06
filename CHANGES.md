# Changes

## v0.2.1

- Fixed: on Moodle 4.5, the paper clip, microphone and camera buttons (and the rich-text and schedule buttons) were missing when the messages page opened directly on a conversation, as it does from a mention notification, the rich-text editor's return, a held email or a push notification (`/message/index.php?convid=`, `?id=` or `?user2=`). The conversation is now read from the page's address, the way core reads it. Thanks to luvared for the report, the diagnosis and the suggested fix (#8).
