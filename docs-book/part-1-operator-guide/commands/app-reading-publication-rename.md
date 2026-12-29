# app:reading:publication:rename

Rename a publication for good. The command does what `PATCH /api/admin/reading/publications/{id}` does.

## Quick start

```bash
make exec cmd="php bin/console app:reading:publication:rename samplePublication0001 'Sample Weekly'"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `publication` | Yes | The public ID of the publication, from [app:reading:list](app-reading-list.md) |
| `title` | Yes | The new title |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the publication as the API's `data` object, in JSON, and nothing else |

## Details

The new title stays when the library is scanned again. Files on disk keep their names, and new files that carry the old title in their name still join this publication.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The publication was renamed |
| 1 | No publication has the public ID |
| 2 | The public ID is malformed or the title is empty |
