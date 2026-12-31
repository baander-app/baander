# app:reading:issue:correct

Correct the date, week, number, year or name of an issue for good. The command does what `PATCH /api/admin/reading/issues/{id}` does with these fields.

## Quick start

```bash
make exec cmd="php bin/console app:reading:issue:correct sampleIssuePublicId01 --date=2026-12-17"
```

The number and the story of a comic:

```bash
make exec cmd="php bin/console app:reading:issue:correct sampleIssuePublicId01 --number=5 --name='Den blå lygte'"
```

A file that has no issue, such as a single book:

```bash
make exec cmd="php bin/console app:reading:issue:correct sampleIssuePublicId01 --none"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `issue` | Yes | The public ID of the issue, from [app:reading:list](app-reading-list.md) or [app:reading:review](app-reading-review.md) |

## Options

| Option | Description |
|--------|-------------|
| `--date` | The day, such as `2026-12-17`, or the month, such as `2026-12` |
| `--week` | The ISO week. It needs a year, or a date that has one |
| `--number` | The issue number |
| `--year` | The year of the week or the number |
| `--name` | The name of the story in a comic |
| `--none` | Confirm that the file has no date, week, number, year or name. Not together with the options above |
| `--json` | Print the issue as the API's `data` object, in JSON, and nothing else |

## Details

An option that you leave out keeps its field, and an empty one, such as `--week=`, empties it.

After a correction, neither a scan nor a new file name changes these fields. The issue also leaves the review list of [app:reading:review](app-reading-review.md) if it was there because its file does not say which issue it is.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The issue was corrected |
| 1 | No issue has the public ID |
| 2 | The public ID is malformed, no option was given, `--none` was given with another option, the date, week, number or year does not exist, or the name is blank or has a control character |
