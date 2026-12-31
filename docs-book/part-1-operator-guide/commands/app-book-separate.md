# app:book:separate

Make a file of a book a book of its own, for example an edition for schools that has the same text. The command does what `POST /api/admin/books/{id}/separate` does.

## Quick start

```bash
make exec cmd="php bin/console app:book:separate sampleBookPublicId001 sampleFilePublicId001"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `book` | Yes | The public ID of the book |
| `file` | Yes | The public ID of the file that leaves it, from [app:book:list](app-book-list.md) with `--book` |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the new book as the API's `data` object, in JSON, and nothing else |

## Details

The command prints the new book. It is called what its file says; set another title with [app:book:correct](app-book-correct.md). Corrections, and the places and marks of members, stay with the book that the file left.

A rescan leaves the two apart, also when their texts are the same.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The file is a book of its own |
| 1 | No book has the public ID, the book has no such file, or no other file of it is there |
| 2 | A public ID is malformed |
