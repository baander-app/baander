# app:audiobook:review

List what needs a look in the audiobook libraries: files that cannot be played, and books whose author nothing names. It is the counterpart of `GET /api/admin/audiobooks/review`.

## Quick start

```bash
make exec cmd="php bin/console app:audiobook:review"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the rows as the API's `data` array, in JSON, and nothing else |

## Details

The rows are ordered by the title of the book and by path. The path starts below the folder of the library.

| Reason | What helps |
|--------|------------|
| `damaged` | Replace the file and scan the library. After an update of FFmpeg, a scan with `--rescan` reads it again |
| `unsupported` | Replace the file with one that holds audio, and scan the library |
| `no_author` | Set the author with [app:audiobook:correct](app-audiobook-correct.md), or confirm with an empty `--author=` that the book has none |

Files that are gone are not listed, so a damaged file that you delete leaves the list with the next scan.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The list could not be read; the message says why |
| 2 | `--page` or `--limit` is out of range |
