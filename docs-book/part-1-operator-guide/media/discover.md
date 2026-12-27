# Discover and recommendations

A member who has played the same ten albums all year opens **Browse** in the music sidebar and switches to **Discover**, or looks at **For You** on the music home page. Both show songs from the member's own libraries that Bånder found related to other songs. A new installation shows neither, because finding those relations is switched off. This page explains how to switch it on, what Bånder compares, and how far the result can be trusted today.

## Switch it on

1. As a super administrator, open **Admin → Settings** and switch on **Auto-generate recommendations** in the group **Content**. The setting is `recommendations.auto_generate`.
2. Open **Admin → Analytics → Recommendations**, choose **Full** and press **Generate**. This first run compares every song.

From then on, the scheduled job **Generate recommendations** runs every day at 04:00 UTC and compares the songs that were added or changed in the last seven days. While the setting is off, the job starts and does nothing. [Scheduled recommendations](../configuration/server-settings.md#scheduled-recommendations) describes the job, and [app:recommendation:generate](../commands/app-recommendation-generate.md) starts a run from the console.

A full run loads every song and the listening history of every member at once. On a large library that takes long and uses much memory, so start it when nobody needs the server.

## Where members see it

| Place | What it shows |
|-------|---------------|
| **Browse → Discover** | Rows of related songs, each row under the song it starts from |
| **For You** on the music home page | A row of songs, each with the reason, such as **Same genre style** |

The web app and the desktop app have both. A row leaves out what the member's libraries do not include. Until a run has stored something, Discover says that there are no recommendations yet.

Music apps that use the [Subsonic-compatible API](subsonic-api.md) ask for the same relations when they look for similar songs.

## What Bånder compares

A run looks at pairs of songs in three ways:

- **Played by the same people.** Songs that one member has played count as related to each other, the more often played ones first. Every member's plays count.
- **Same genres.** Songs count as related when the genres in their tags overlap by at least 30 percent.
- **Similar sound.** The run compares seven properties of the sound, such as energy and loudness. Nothing in Bånder measures these properties yet, so every song has the same values.

The comparison runs on your own server. It sends no title and no listening history to an outside service.

## Limits

- Until the properties of the sound are measured, the suggestions with the reason **Similar sound and mood** carry no information. Every song gets the same few songs from this comparison, with the highest score, so they can crowd out the others.
- The relations belong to the songs, not to the member. Two members who see the same libraries get the same suggestions, whatever each of them has played, unless a run was started for one of them with `--user-id` on the console.
- For genres and sound, the daily run compares only the songs of the last seven days with each other. A new song meets the older ones in a full run.
- Movies and TV series get no recommendations.
