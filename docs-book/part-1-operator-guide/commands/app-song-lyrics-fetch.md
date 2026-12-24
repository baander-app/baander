# app:song:lyrics:fetch

Fetch the lyrics of one song from LRCLIB and store them. The command does what **Fetch from LRCLIB** in a song's lyrics dialog does, `POST /api/songs/{publicId}/lyrics/fetch` in the API, through the same fetch. To backfill every song without lyrics, use [app:lyrics:fetch](app-lyrics-fetch.md).

## Quick start

```bash
make exec cmd="php bin/console app:song:lyrics:fetch V1StGXR8_Z5jdHi6B-myT"
```

Print the lyrics as JSON, for a script:

```bash
make exec cmd="php bin/console app:song:lyrics:fetch V1StGXR8_Z5jdHi6B-myT --json"
```

## Arguments

| Argument | Description |
|----------|-------------|
| `song` | The song's public ID, the 21-character ID in the song's web address |

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--json` | off | Print only the API's `data` payload: the lyrics, or `[]` when none were found |

## Details

The command finds the song in any library; it does not need library access. It asks LRCLIB once for the song by title, artist, album and duration, and stores the lyrics LRCLIB answers with. The duration is the song's length rounded to the nearest second. The command then prints the source, whether the lyrics are synced or the track is instrumental, and the plain lyrics.

A song that already has lyrics, from its [`.lrc` file](../media/library-management.md#lyrics-files) or from a provider, keeps them. The command prints them without asking LRCLIB, as the API does. No command or API route replaces lyrics stored from a provider.

LRCLIB needs the song's artist and a length above zero. When the song has no primary artist credit, or no length above zero, the command does not ask LRCLIB. It reports which of the two is missing, stores nothing and exits with 1. The API answers 409 and names the cause in the error's `details.reason`: `song_has_no_artist` or `song_has_no_length`.

When LRCLIB has no lyrics for the song, the command says that no lyrics were found and stores nothing. It exits with 0, as the API answers 200 with an empty `data`.

When LRCLIB rejects the request with a client error other than 404, 408 or 429, such as 400 for a duration it does not accept, the command reports the rejection, stores nothing and exits with 1. The API answers 409 with the reason `lrclib_rejected`. Sending the same request again gets the same answer, so check the song's tags and length before trying again.

When LRCLIB cannot be reached, times out, answers 408 or a server error, or returns something unreadable, the command reports that LRCLIB is unavailable and exits with 1. The same holds when the request cannot be sent within 10 seconds, because LRCLIB asked for a pause or other requests hold the shared turn, and when LRCLIB still answers 429 after the request was sent three times; see [External APIs](../media/external-apis.md#supported-apis). The API answers 503. Nothing is stored, and a later run may succeed.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The song has lyrics, or LRCLIB has none for it; the message says which |
| 1 | No song has the public ID, the song has no artist or no length, LRCLIB rejected the request, or LRCLIB is unavailable; the message says which |
| 2 | The public ID is malformed |
