# app:book:list

List the books of every book library, or show one with its files and what was corrected. The other `app:book:*` commands take the public IDs it prints. With `--book` it shows what `GET /api/admin/books/{id}` returns in the API.

## Quick start

```bash
make exec cmd="php bin/console app:book:list"
```

One book with its files:

```bash
make exec cmd="php bin/console app:book:list --book=sampleBookPublicId001"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--book` | — | Show the book with this public ID and its files. The options below, except `--json`, then do nothing |
| `--query` | — | Only books with all of these words in the title, the series or the names of authors |
| `--library` | — | Only books of the library with this public ID |
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the list or the book as the API's `data` payload, in JSON, and nothing else |

## Details

The list is ordered by title and has the books of which the last scan found a file. `--book` also shows a book whose files are all gone. Its first file is the one that members read.

| State | Meaning |
|-------|---------|
| `readable` | The book can be opened |
| `damaged` | The file is no EPUB book, holds nothing to read, or is larger than Bånder reads |
| `protected` | The file is protected against copying |
| `unsupported` | This server cannot open such files safely |
| `unavailable` | No file of the book is there. Only `--book` shows it |

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | No book has the public ID |
| 2 | A malformed public ID, or `--page` or `--limit` out of range |
