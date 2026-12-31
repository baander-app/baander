# app:reading:issue:separate

Make a file of an issue an issue of its own, when Bånder took two different issues for copies of one. The command does what `POST /api/admin/reading/issues/{id}/separate` does.

## Quick start

```bash
make exec cmd="php bin/console app:reading:issue:separate sampleIssuePublicId01 sampleCopyPublicId001"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `issue` | Yes | The public ID of the issue |
| `copy` | Yes | The public ID of the file, from [app:reading:list](app-reading-list.md) with `--issue` |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the new issue as the API's `data` object, in JSON, and nothing else |

## Details

The new issue belongs to the same publication, is of the same kind and is named after its own file. The other issue is named after the files that stay, unless an administrator corrected it, and keeps the reading positions and bookmarks. A rescan leaves the two apart.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The file is an issue of its own |
| 1 | No issue has the public ID, the issue has no such file, or it has no other file |
| 2 | A public ID is malformed |
