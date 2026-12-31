# app:reading:review

List the PDF files and comics of the reading libraries that need a look: files that cannot be read, and files whose name does not say which issue they hold. A comic can also say it in its `ComicInfo.xml`. It is the counterpart of `GET /api/admin/reading/review`.

## Quick start

```bash
make exec cmd="php bin/console app:reading:review"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the files as the API's `data` array, in JSON, and nothing else |

## Details

The table has a row per file, ordered by title and path. The path starts below the folder of the library.

| Reason | What helps |
|--------|------------|
| `damaged` | Replace the file and scan the library |
| `encrypted` | Replace the file with one that opens without a password, and scan the library |
| `unsupported` | Let the server open such files, then scan with `--rescan`. See [Reading](../media/reading.md#files-that-cannot-be-read) |
| `incomplete` | Nothing for the pages, which can be read. A scan with `--rescan` tries the cover and the text again |
| `no_issue_in_name` | Set the date, week, number or name with [app:reading:issue:correct](app-reading-issue-correct.md), or confirm with its `--none` option that the file has none |

A file that cannot be read has one row with that reason, also when its name says nothing. Files that are gone are not listed, so a damaged file that you delete leaves the list with the next scan. A file without an issue in its name is not listed while another file of the issue names it.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The list could not be read; the message says why |
| 2 | `--page` or `--limit` is out of range |
