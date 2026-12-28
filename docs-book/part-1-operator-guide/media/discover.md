# Discover and recommendations

A member who has played the same ten albums all year opens **Browse** in the music sidebar and switches to **Discover**, or looks at **For You** on the music home page. Both show songs from the member's own libraries that Bånder found related to songs the member played. A new installation shows neither, because finding those relations is switched off. This page explains how to switch it on, what Bånder compares, and how far the result can be trusted.

## Switch it on

1. As a super administrator, open **Admin → Settings** and switch on **Auto-generate recommendations** in the group **Content**. The setting is `recommendations.auto_generate`.
2. Open **Admin → Analytics → Recommendations** and press **Generate**. The first run compares every song by its genres and by what members played, and it starts listening to the songs. You can also leave this to the next night.

Bånder listens to one song after another in the background, for less than a second each on a current processor core. A library of 10,000 songs takes about two hours. When it is through, it compares the songs by their sound without a further step. The page shows how many songs it has measured.

From then on, two scheduled jobs keep the result up to date. **Measure how songs sound** looks for new and changed songs every hour. **Generate recommendations** runs every day at 04:00 UTC and works on what is new since the last run. While the setting is off, both start and do nothing. [Scheduled recommendations](../configuration/server-settings.md#scheduled-recommendations) describes the jobs, and [app:recommendation:generate](../commands/app-recommendation-generate.md) starts a run from the console.

## Where members see it

| Place | What it shows |
|-------|---------------|
| **Browse → Discover** | Rows of related songs, each row under the song it starts from. The rows start from the songs the member played last, one per album, and then from the newest albums. Recommendations that the member wrote through the API take part as well |
| **For You** on the music home page | A row of songs, each with the reason, such as **Similar sound**. The reasons take turns |

The web app and the desktop app have both. A row leaves out what the member's libraries do not include. Until a run has stored something, Discover says that there are no recommendations yet.

Music apps that use the [Subsonic-compatible API](subsonic-api.md) ask for the same relations when they look for similar songs.

## What Bånder compares

A run looks for up to fifteen related songs for each song in three ways:

- **Played by the same people.** Songs that one member has played count as related to each other, the more often played ones first. Every member's plays count.
- **Same genres.** Songs count as related when the genres in their tags overlap by at least 30 percent. When many songs have the same genres, each of them gets different ones of the others.
- **Similar sound.** Bånder reads up to two minutes of a song, from its 30th second, and describes its timbre and its rhythm by sixteen numbers. Songs with close numbers count as related, at most three of them from one album. The tags play no part, so this also relates songs without a genre.

The comparison runs on your own server. It sends no title, no sound and no listening history to an outside service, and it changes no file.

## Limits

- **Similar sound** hears timbre and rhythm. It does not hear melody, language or mood. On 1,600 songs with known genres, 29 percent of the songs it found nearest had the genre of the song asked about, where chance gives 12.5 percent. Rock and hip-hop did best, with about half. The [measurement record](../../../docs/verification/similar-sound.md) has the figures.
- A song shorter than eight seconds, or a file that cannot be decoded, gets no suggestions for its sound.
- Two copies of one recording count as two songs, and each is the other's closest match.
- The relations belong to the songs, not to the member. Two members who played the same songs last get the same suggestions, unless a run was started for one of them with `--user-id` on the console.
- An older song learns of plays by other members only when it is played again, or in a full run. A song whose genres are changed gets its new relations in a full run, too; one that gets its first genres does so the next night.
- Movies and TV series get no recommendations.
