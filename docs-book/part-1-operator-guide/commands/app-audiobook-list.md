# app:audiobook:list

List the audiobooks of every audiobook library, or show one with its files and what was corrected. The other `app:audiobook:*` commands take the public IDs it prints. With `--book` it shows what `GET /api/admin/audiobooks/{id}` returns in the API.

## Quick start

```bash
make exec cmd="php bin/console app:audiobook:list"
```

One audiobook with its files:

```bash
make exec cmd="php bin/console app:audiobook:list --book=sampleAudiobook000001"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--book` | — | Show the audiobook with this public ID and its files. The options below, except `--json`, then do nothing |
| `--query` | — | Only books with all of these words in the title, the series or the names of authors and narrators |
| `--library` | — | Only books of the library with this public ID |
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the list or the book as the API's `data` payload, in JSON, and nothing else |

## Details

The list is ordered by title and has the books of which the last scan found a file. `--book` also shows a book whose files are all gone.

The files of a book are listed in playing order. A file without a number does not play: it is gone, or its condition is not `readable`.

| Condition | Meaning |
|-----------|---------|
| `readable` | The file can be played |
| `damaged` | The file holds no audio of a known length |
| `unsupported` | The file holds another format than audio that Bånder plays |

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | No audiobook has the public ID |
| 2 | A malformed public ID, or `--page` or `--limit` out of range |
