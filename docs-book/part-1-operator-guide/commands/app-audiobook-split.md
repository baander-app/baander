# app:audiobook:split

Make some files of an audiobook a book of their own, when Bånder took two books for one. The command does what `POST /api/admin/audiobooks/{id}/split` does.

## Quick start

```bash
make exec cmd="php bin/console app:audiobook:split sampleAudiobook000001 sampleFilePublicId001 sampleFilePublicId002"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `book` | Yes | The public ID of the audiobook |
| `files` | Yes | The public IDs of the files that leave it, from [app:audiobook:list](app-audiobook-list.md) with `--book` |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the new audiobook as the API's `data` object, in JSON, and nothing else |

## Details

The command prints the new book. Its details come from its own files, so files with the same album tag give a book of the same title; set another one with [app:audiobook:correct](app-audiobook-correct.md). Corrections stay with the book that the files left. A member's [place](../media/audiobooks.md#where-members-stopped) goes with its file.

A rescan leaves the two apart. A new file in their folder joins the book of the file that it follows in playing order.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The files are a book of their own |
| 1 | No audiobook has the public ID, the audiobook has no such file, or no file that plays would stay in it |
| 2 | A public ID is malformed |
