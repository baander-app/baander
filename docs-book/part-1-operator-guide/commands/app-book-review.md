# app:book:review

List what needs a look in the book libraries: files that cannot be opened, books without an author, and books that name the same edition and have different texts. It is the counterpart of `GET /api/admin/books/review`.

## Quick start

```bash
make exec cmd="php bin/console app:book:review"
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
| `damaged` | Replace the file and scan the library |
| `protected` | Replace the file with one that has no protection against copying. Bånder does not remove it |
| `unsupported` | Run the server on a kernel that can confine the program that opens the files, and scan the library with `--rescan` |
| `no_author` | Set the author with [app:book:correct](app-book-correct.md), or confirm with an empty `--author=` that the book has none |
| `same_edition` | Join the two with [app:book:join](app-book-join.md) when they are one book, or keep both by setting the title of one with [app:book:correct](app-book-correct.md), which can be the title it has |

Files that are gone are not listed, so a damaged file that you delete leaves the list with the next scan.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The list could not be read; the message says why |
| 2 | `--page` or `--limit` is out of range |
