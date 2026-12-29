# app:reading:issue:move

Move an issue to another title of its library for good. The command does what `PATCH /api/admin/reading/issues/{id}` does with `publication` or `newPublicationTitle`.

## Quick start

```bash
make exec cmd="php bin/console app:reading:issue:move sampleIssuePublicId01 samplePublication0001"
```

To a title that does not exist yet:

```bash
make exec cmd="php bin/console app:reading:issue:move sampleIssuePublicId01 --new-title='Special Issues'"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `issue` | Yes | The public ID of the issue, from [app:reading:list](app-reading-list.md) |
| `publication` | Unless `--new-title` is given | The public ID of the publication to move it to |

## Options

| Option | Description |
|--------|-------------|
| `--new-title` | Move it to a new title. When the library already has a publication whose files are named so, the issue joins that one |
| `--json` | Print the issue as the API's `data` object, in JSON, and nothing else |

## Details

The publication must belong to the library of the issue, because the members of another library may not open the file. The issue stays under its new title when the library is scanned again or the file is renamed. A publication that loses its last issue is no longer listed.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The issue was moved |
| 1 | No issue or publication has the public ID |
| 2 | A public ID is malformed, the publication belongs to another library, the new title is empty, or not exactly one of the publication and `--new-title` was given |
