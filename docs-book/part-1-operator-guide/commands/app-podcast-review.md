# app:podcast:review

List what needs a look in the podcast libraries: episodes that cannot be played, and those whose date only the time of their file tells. It is the counterpart of `GET /api/admin/podcasts/review`.

## Quick start

```bash
make exec cmd="php bin/console app:podcast:review"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the rows as the API's `data` array, in JSON, and nothing else |

## Details

The rows are ordered by the title of the show and by path. The path starts below the folder of the library.

| Reason | What helps |
|--------|------------|
| `damaged` | Replace the file and scan the library. After an update of FFmpeg, a scan with `--rescan` reads it again |
| `unsupported` | Replace the file with one that holds audio, and scan the library |
| `uncertain_date` | Set the date with [app:podcast:episode:correct](app-podcast-episode-correct.md), or write it into the tags or the name of the file and scan the library |

Files that are gone are not listed, so a damaged file that you delete leaves the list with the next scan.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The list could not be read; the message says why |
| 2 | `--page` or `--limit` is out of range |
