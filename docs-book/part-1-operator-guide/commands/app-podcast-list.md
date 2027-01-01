# app:podcast:list

List the shows of every podcast library, the episodes of one show, or show one episode with its file and what was corrected. The other `app:podcast:*` commands take the public IDs it prints. With `--show` it lists what `GET /api/admin/podcasts/shows/{id}/episodes` returns in the API, and with `--episode` what `GET /api/admin/podcasts/episodes/{id}` returns.

## Quick start

```bash
make exec cmd="php bin/console app:podcast:list"
```

The episodes of one show, and one episode:

```bash
make exec cmd="php bin/console app:podcast:list --show=samplePodcastShow0001"
make exec cmd="php bin/console app:podcast:list --episode=samplePodcastEpisode1"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--show` | — | List the episodes of the show with this public ID |
| `--episode` | — | Show the episode with this public ID. The other options, except `--json`, then do nothing |
| `--query` | — | Only shows with all of these words in the title or the author; with `--show`, only episodes with them in the title |
| `--library` | — | Only shows of the library with this public ID |
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the list or the episode as the API's `data` payload, in JSON, and nothing else |

## Details

The list of shows is ordered by title and has the shows of which the last scan found an episode, and those that came from a feed. The list of episodes begins with the newest one and has all of them, also those that are gone or cannot be played.

`(time of the file)` behind a date says that nothing else tells when the episode came out. Correct it with [app:podcast:episode:correct](app-podcast-episode-correct.md).

| Condition | Meaning |
|-----------|---------|
| `readable` | The file can be played |
| `damaged` | The file holds no audio of a known length |
| `unsupported` | The file holds another format than audio that Bånder plays |
| `awaited` | The episode came from a feed, and its file is not on the server. Bånder gets it when somebody plays the episode |

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | No show or episode has the public ID |
| 2 | A malformed public ID, or `--page` or `--limit` out of range |
