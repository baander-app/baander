# app:book:correct

Correct the title, the authors or the series of a book for good. The command does what `PATCH /api/admin/books/{id}` does.

## Quick start

```bash
make exec cmd="php bin/console app:book:correct sampleBookPublicId001 --title=Fyrmesteren --author='Ghita Nørby'"
```

The number in a series:

```bash
make exec cmd="php bin/console app:book:correct sampleBookPublicId001 --series=Havnen --series-number=2"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `book` | Yes | The public ID of the book, from [app:book:list](app-book-list.md) or [app:book:review](app-book-review.md) |

## Options

| Option | Description |
|--------|-------------|
| `--title` | The title. It cannot be empty |
| `--author` | An author; repeat the option for several |
| `--series` | The series |
| `--series-number` | The number in the series, such as `2` or `2.5`. It needs a series |
| `--json` | Print the book as the API's `data` object, in JSON, and nothing else |

## Details

An option that you leave out keeps its field, and an empty one, such as `--series=`, empties it. `--author` replaces all authors of the book.

After a correction, neither a scan nor a changed file changes these fields; the others still follow the files. The series and the number in it are one field in this respect. `Corrected` in the output names the fields that are fixed. Nothing is written into the files.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The book was corrected |
| 1 | No book has the public ID |
| 2 | The public ID is malformed, no option was given, the title is empty, a number was given without a series, or a text has more than 500 characters or a control character |
