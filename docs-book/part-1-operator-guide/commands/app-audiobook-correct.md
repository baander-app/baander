# app:audiobook:correct

Correct the title, people, series, year or description of an audiobook for good. The command does what `PATCH /api/admin/audiobooks/{id}` does.

## Quick start

```bash
make exec cmd="php bin/console app:audiobook:correct sampleAudiobook000001 --title='Salt Road' --author='Bodil Kjer'"
```

Several narrators, and the place in a series:

```bash
make exec cmd="php bin/console app:audiobook:correct sampleAudiobook000001 --narrator='Dirch Passer' --narrator='Kirsten Walther' --series=Tides --series-place=2"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `book` | Yes | The public ID of the audiobook, from [app:audiobook:list](app-audiobook-list.md) or [app:audiobook:review](app-audiobook-review.md) |

## Options

| Option | Description |
|--------|-------------|
| `--title` | The title. It cannot be empty |
| `--subtitle` | The subtitle |
| `--author` | An author; repeat the option for several |
| `--narrator` | A narrator; repeat the option for several |
| `--series` | The series |
| `--series-place` | The place in the series, such as `2` or `2.5`. It needs a series |
| `--year` | The year of publication, with four digits |
| `--publisher` | The publisher |
| `--description` | The description |
| `--json` | Print the audiobook as the API's `data` object, in JSON, and nothing else |

## Details

An option that you leave out keeps its field, and an empty one, such as `--subtitle=`, empties it. `--author` and `--narrator` replace all authors or narrators of the book.

After a correction, neither a scan nor new tags change these fields; the other fields still follow the files. The series and the place in it are one field in this respect. `Corrected` in the output names the fields that are fixed.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The audiobook was corrected |
| 1 | No audiobook has the public ID |
| 2 | The public ID is malformed, no option was given, the title is empty, the year does not have four digits, a place was given without a series, or a text is too long: a description has at most 20,000 characters, every other text at most 500 |
