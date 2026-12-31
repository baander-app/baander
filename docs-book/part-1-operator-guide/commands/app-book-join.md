# app:book:join

Join two books that are one, for example two versions of an edition whose text was corrected. The files of the second book move into the first, and the second is removed. The command does what `POST /api/admin/books/{id}/join` does.

## Quick start

```bash
make exec cmd="php bin/console app:book:join keptBookPublicId00001 joinedBookPublicId001"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:book:join keptBookPublicId00001 joinedBookPublicId001 --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `book` | Yes | The public ID of the book that stays |
| `joined` | Yes | The public ID of the book to join into it and remove |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Join without asking; required when no terminal is attached |
| `--json` | Print the joined book as the API's `data` object, in JSON, and nothing else |

## Details

On a terminal the command names both books and asks before it joins them. Files on disk stay as they are, and no scan takes them apart again.

Members read the file that Bånder has known longest, and [app:book:list](app-book-list.md) shows it first. The titles, authors and series that an administrator [corrected](app-book-correct.md) in the book that stays are kept, and those of the removed book are lost.

The bookmarks, highlights and notes of both books are kept. Where a member has a place in both, the later one stays, and the book counts as read when either was. Places and marks stand at their words in the text that is read now.

Both books must be in one library. [app:book:separate](app-book-separate.md) takes a file out again.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The books were joined |
| 1 | No book has one of the public IDs, or the operator declined |
| 2 | A public ID is malformed, both name one book, the books are in different libraries, or no terminal is attached and `--force` was not given |
